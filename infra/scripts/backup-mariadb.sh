#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=infra/scripts/lib-backup-crypto.sh
source "${SCRIPT_DIR}/lib-backup-crypto.sh"

# Wi-Fi Roam | تجوال واي فاي — Encrypted Transactional MariaDB Backup (Phase 24.5 & 24.7 / ADR-013)
# - Overlap lock via flock
# - Transactional consistency via mariadb-dump --single-transaction --routines --triggers --events --hex-blob
# - Mandatory AES-256-CBC + PBKDF2 (600,000 iterations) encryption (refuses unencrypted output)
# - Post-write SHA-256 + decrypt/gzip integrity verification before marking green
# - ADR-013 filename: Asia/Aden weekday/date/time + UTC reference + English digits (0-9)
# - ADR-013 hard retention cap <= 20 verified full snapshots; oldest pruned ONLY AFTER replacement verified
# - Independent off-server destination sync (Google Drive via rclone, Restic, or mirror dir)
# - Never reports local-only backup as external off-server success

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-wifi_roam}"
DB_USER="${DB_USER:-wifi_roam}"
DB_PASS="${DB_PASS:-}"

BACKUP_DIR="${BACKUP_DIR:-/var/backups/wifi-roam/db}"
OFF_SERVER_BACKUP_DIR="${OFF_SERVER_BACKUP_DIR:-}"
RESTIC_REPOSITORY="${RESTIC_REPOSITORY:-}"
GDRIVE_RCLONE_REMOTE="${GDRIVE_RCLONE_REMOTE:-}"
BACKUP_TZ="${BACKUP_TZ:-Asia/Aden}"
BACKUP_STATUS_FILE="${BACKUP_STATUS_FILE:-/var/www/wifi-roam/backend/storage/app/backup_status.json}"
LOCK_FILE="${LOCK_FILE:-${BACKUP_DIR}/.wifi_roam_backup.lock}"
MAX_RETAIN_COUNT="${MAX_RETAIN_COUNT:-20}"
BACKUP_ENCRYPTION_KEY_FILE="${BACKUP_ENCRYPTION_KEY_FILE:-}"
BACKUP_ENCRYPTION_PASSPHRASE="${BACKUP_ENCRYPTION_PASSPHRASE:-}"
# Opt in on binlog-enabled servers with backup-user replication/flush privileges.
# The coordinates must be captured by the dump itself, never queried later.
BACKUP_REQUIRE_BINLOG_COORDINATES="${BACKUP_REQUIRE_BINLOG_COORDINATES:-false}"

# Enforce ADR-013 hard cap of 20 retained full snapshots
if ! [[ "${MAX_RETAIN_COUNT}" =~ ^[0-9]+$ ]] || (( MAX_RETAIN_COUNT < 1 )); then
  MAX_RETAIN_COUNT=20
elif (( MAX_RETAIN_COUNT > 20 )); then
  MAX_RETAIN_COUNT=20
fi

umask 077
mkdir -p "${BACKUP_DIR}" "$(dirname "${BACKUP_STATUS_FILE}")"

write_status() {
  local st="$1"
  local enc="$2"
  local sha="$3"
  local size_b="$4"
  local synced="$5"
  local err_msg="$6"
  local completed_utc
  completed_utc="$(LC_ALL=C date -u +%Y-%m-%dT%H:%M:%SZ)"
  local tmp_status="${BACKUP_STATUS_FILE}.tmp.$$"

  if command -v php >/dev/null 2>&1; then
    WR_ST="${st}" WR_ENC="${enc}" WR_SHA="${sha}" WR_SIZE="${size_b}" WR_SYNC="${synced}" WR_UTC="${completed_utc}" WR_ERR="${err_msg}" php -r '
      echo json_encode([
        "status" => getenv("WR_ST"),
        "encrypted" => getenv("WR_ENC") === "true",
        "authenticated" => true,
        "cipher" => "aes-256-cbc-pbkdf2-hmac-sha256",
        "sha256" => getenv("WR_SHA"),
        "size_bytes" => (int) getenv("WR_SIZE"),
        "off_server_synced" => getenv("WR_SYNC") === "true",
        "completed_at_utc" => getenv("WR_UTC"),
        "error" => getenv("WR_ERR"),
      ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    ' > "${tmp_status}"
  else
    WR_ST="${st}" WR_ENC="${enc}" WR_SHA="${sha}" WR_SIZE="${size_b}" WR_SYNC="${synced}" WR_UTC="${completed_utc}" WR_ERR="${err_msg}" python3 -c '
import json, os
print(json.dumps({
  "status": os.environ["WR_ST"],
  "encrypted": os.environ["WR_ENC"] == "true",
  "authenticated": True,
  "cipher": "aes-256-cbc-pbkdf2-hmac-sha256",
  "sha256": os.environ["WR_SHA"],
  "size_bytes": int(os.environ["WR_SIZE"]),
  "off_server_synced": os.environ["WR_SYNC"] == "true",
  "completed_at_utc": os.environ["WR_UTC"],
  "error": os.environ["WR_ERR"],
}, indent=2))
' > "${tmp_status}"
  fi
  mv -f "${tmp_status}" "${BACKUP_STATUS_FILE}"
}

# 1. Enforce overlap lock
exec 9>"${LOCK_FILE}"
if ! flock -n 9; then
  echo "BACKUP_SKIPPED reason=overlap_lock_active lock=${LOCK_FILE}" >&2
  exit 75
fi

# 2. Enforce mandatory encryption key material (fail closed; never log secret values)
PASS_ARG=()
if [[ -n "${BACKUP_ENCRYPTION_KEY_FILE}" ]]; then
  if [[ ! -f "${BACKUP_ENCRYPTION_KEY_FILE}" || ! -r "${BACKUP_ENCRYPTION_KEY_FILE}" ]]; then
    write_status "failed" "false" "" 0 "false" "missing_or_unreadable_key_file"
    echo "ERROR: BACKUP_ENCRYPTION_KEY_FILE is missing or unreadable." >&2
    exit 1
  fi
  key_mode="$(stat -c '%a' "${BACKUP_ENCRYPTION_KEY_FILE}" 2>/dev/null || echo '777')"
  if (( (8#${key_mode} & 0007) != 0 )); then
    write_status "failed" "false" "" 0 "false" "insecure_world_readable_key_file"
    echo "ERROR: BACKUP_ENCRYPTION_KEY_FILE must not be world-readable (mode ${key_mode}; require 0400/0600/0440/0640)." >&2
    exit 1
  fi
  if [[ ! -s "${BACKUP_ENCRYPTION_KEY_FILE}" ]]; then
    write_status "failed" "false" "" 0 "false" "empty_key_file"
    echo "ERROR: BACKUP_ENCRYPTION_KEY_FILE is empty." >&2
    exit 1
  fi
  PASS_ARG=("-pass" "file:${BACKUP_ENCRYPTION_KEY_FILE}")
elif [[ -n "${BACKUP_ENCRYPTION_PASSPHRASE}" ]]; then
  PASS_ARG=("-pass" "env:BACKUP_ENCRYPTION_PASSPHRASE")
else
  write_status "failed" "false" "" 0 "false" "missing_encryption_key_material"
  echo "ERROR: Encryption key required (set BACKUP_ENCRYPTION_KEY_FILE or BACKUP_ENCRYPTION_PASSPHRASE)." >&2
  exit 1
fi

DUMP_BIN="$(command -v mariadb-dump || command -v mysqldump || true)"
if [[ -z "${DUMP_BIN}" ]]; then
  write_status "failed" "false" "" 0 "false" "mariadb_dump_not_found"
  echo "ERROR: mariadb-dump / mysqldump not found." >&2
  exit 1
fi

# ADR-013: Name backup by Asia/Aden weekday, date, time + UTC reference, English digits (0-9)
LOCAL_STAMP="$(LC_ALL=C TZ="${BACKUP_TZ}" date +%A_%Y-%m-%d_%H-%M-%S)"
UTC_STAMP="$(LC_ALL=C date -u +%Y%m%dT%H%M%SZ)"
TZ_SLUG="${BACKUP_TZ//\//-}"
OUT_FILE="${BACKUP_DIR}/${DB_NAME}_${LOCAL_STAMP}_${TZ_SLUG}__UTC-${UTC_STAMP}.sql.gz.enc"
SHA_FILE="${OUT_FILE}.sha256"
HMAC_FILE="${OUT_FILE}.hmac"

DUMP_ARGS=(
  "--host=${DB_HOST}"
  "--port=${DB_PORT}"
  "--user=${DB_USER}"
  "--single-transaction"
  "--quick"
  "--routines"
  "--triggers"
  "--events"
  "--hex-blob"
)
case "${BACKUP_REQUIRE_BINLOG_COORDINATES}" in
  true) DUMP_ARGS+=("--master-data=2") ;;
  false) ;;
  *) write_status "failed" "false" "" 0 "false" "invalid_binlog_coordinate_policy"; exit 1 ;;
esac
DUMP_ARGS+=("${DB_NAME}")

# 3. Stream transactional dump -> gzip -> AES-256 encrypted file
if ! MYSQL_PWD="${DB_PASS}" "${DUMP_BIN}" "${DUMP_ARGS[@]}" \
  | gzip -c \
  | openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt "${PASS_ARG[@]}" -out "${OUT_FILE}"; then
  rm -f "${OUT_FILE}"
  write_status "failed" "false" "" 0 "false" "dump_or_encryption_failed"
  echo "ERROR: Transactional dump or encryption failed." >&2
  exit 1
fi

chmod 0600 "${OUT_FILE}"
sha256sum "${OUT_FILE}" > "${SHA_FILE}"
chmod 0600 "${SHA_FILE}"
SHA_VAL="$(cut -d' ' -f1 "${SHA_FILE}")"
SIZE_BYTES="$(stat -c%s "${OUT_FILE}")"

# 3b. Compute domain-separated HMAC-SHA256 authentication tag (Encrypt-then-MAC)
if ! wifi_roam_compute_hmac_file "${OUT_FILE}" "${HMAC_FILE}" "${BACKUP_ENCRYPTION_KEY_FILE}" "BACKUP_ENCRYPTION_PASSPHRASE"; then
  rm -f "${OUT_FILE}" "${SHA_FILE}" "${HMAC_FILE}"
  write_status "failed" "true" "${SHA_VAL}" "${SIZE_BYTES}" "false" "hmac_generation_failed"
  echo "ERROR: HMAC-SHA256 tag generation failed for ${OUT_FILE}." >&2
  exit 1
fi

# 4. Integrity, authenticity & decrypt-readability verification (corrupted/tampered archive can never be green)
if ! sha256sum -c --status "${SHA_FILE}"; then
  write_status "failed" "true" "${SHA_VAL}" "${SIZE_BYTES}" "false" "sha256_verification_failed"
  echo "ERROR: SHA-256 verification failed for ${OUT_FILE}." >&2
  exit 1
fi

if ! wifi_roam_verify_hmac_file "${OUT_FILE}" "${HMAC_FILE}" "${BACKUP_ENCRYPTION_KEY_FILE}" "BACKUP_ENCRYPTION_PASSPHRASE"; then
  write_status "failed" "true" "${SHA_VAL}" "${SIZE_BYTES}" "false" "hmac_verification_failed"
  echo "ERROR: HMAC-SHA256 verification failed for ${OUT_FILE}." >&2
  exit 1
fi

if ! openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 "${PASS_ARG[@]}" -in "${OUT_FILE}" | gzip -t; then
  write_status "failed" "true" "${SHA_VAL}" "${SIZE_BYTES}" "false" "decrypt_gzip_integrity_failed"
  echo "ERROR: Decryption/gzip integrity test failed for ${OUT_FILE}." >&2
  exit 1
fi

# A replay-capable snapshot must contain a unique commented coordinate.
# Check before mirroring or retention; a successful dump alone is insufficient.
if [[ "${BACKUP_REQUIRE_BINLOG_COORDINATES}" == "true" ]] &&
  ! openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 "${PASS_ARG[@]}" -in "${OUT_FILE}" |
    gzip -dc |
    awk '/^-- CHANGE (MASTER TO MASTER_LOG_FILE|REPLICATION SOURCE TO SOURCE_LOG_FILE)[[:space:]]*=/ { n++ } END { exit n != 1 }'; then
  write_status "failed" "true" "${SHA_VAL}" "${SIZE_BYTES}" "false" "missing_or_ambiguous_dump_coordinate"
  echo "ERROR: Replay-capable snapshot lacks an unambiguous binary log coordinate." >&2
  exit 1
fi

# 5. Off-server independent destination sync (ADR-013: Google Drive via rclone, or Restic/mirror dir)
OFF_SERVER_SYNCED="false"
if [[ -n "${GDRIVE_RCLONE_REMOTE}" ]]; then
  if ! command -v rclone >/dev/null 2>&1; then
    write_status "failed" "true" "${SHA_VAL}" "${SIZE_BYTES}" "false" "rclone_binary_missing"
    echo "ERROR: GDRIVE_RCLONE_REMOTE set but rclone binary is not installed." >&2
    exit 1
  fi
  REMOTE_ENC="${GDRIVE_RCLONE_REMOTE}/$(basename "${OUT_FILE}")"
  REMOTE_SHA="${GDRIVE_RCLONE_REMOTE}/$(basename "${SHA_FILE}")"
  REMOTE_HMAC="${GDRIVE_RCLONE_REMOTE}/$(basename "${HMAC_FILE}")"
  if ! rclone copyto "${OUT_FILE}" "${REMOTE_ENC}" \
    || ! rclone copyto "${SHA_FILE}" "${REMOTE_SHA}" \
    || ! rclone copyto "${HMAC_FILE}" "${REMOTE_HMAC}"; then
    write_status "failed" "true" "${SHA_VAL}" "${SIZE_BYTES}" "false" "gdrive_off_server_transfer_failed"
    echo "ERROR: Google Drive off-server transfer failed." >&2
    exit 1
  fi
  # Verify independently read-back ciphertext and both integrity sidecars before pruning.
  if ! REMOTE_HASH="$(rclone cat "${REMOTE_ENC}" | sha256sum | cut -d' ' -f1)" \
    || [[ "${REMOTE_HASH}" != "${SHA_VAL}" ]] \
    || ! rclone cat "${REMOTE_SHA}" | cmp -s "${SHA_FILE}" - \
    || ! rclone cat "${REMOTE_HMAC}" | cmp -s "${HMAC_FILE}" -; then
    write_status "failed" "true" "${SHA_VAL}" "${SIZE_BYTES}" "false" "gdrive_remote_verification_failed"
    echo "ERROR: Remote ciphertext or integrity sidecar verification failed." >&2
    exit 1
  fi
  # ADR-013: Prune oldest ONLY AFTER new replacement is uploaded and verified
  mapfile -t REMOTE_ARCHIVES < <(
    rclone lsf --format "tp" --files-only --include "${DB_NAME}_*.sql.gz.enc" "${GDRIVE_RCLONE_REMOTE}" 2>/dev/null \
      | sort -r \
      | cut -d';' -f2
  )
  if (( ${#REMOTE_ARCHIVES[@]} > MAX_RETAIN_COUNT )); then
    for (( idx=MAX_RETAIN_COUNT; idx<${#REMOTE_ARCHIVES[@]}; idx++ )); do
      old_remote="${REMOTE_ARCHIVES[$idx]}"
      rclone deletefile "${GDRIVE_RCLONE_REMOTE}/${old_remote}" || true
      rclone deletefile "${GDRIVE_RCLONE_REMOTE}/${old_remote}.sha256" || true
      rclone deletefile "${GDRIVE_RCLONE_REMOTE}/${old_remote}.hmac" || true
    done
  fi
  OFF_SERVER_SYNCED="true"
elif [[ -n "${RESTIC_REPOSITORY}" ]]; then
  if ! command -v restic >/dev/null 2>&1; then
    write_status "failed" "true" "${SHA_VAL}" "${SIZE_BYTES}" "false" "restic_binary_missing"
    echo "ERROR: RESTIC_REPOSITORY set but restic binary is not installed." >&2
    exit 1
  fi
  # Bind verification to the exact newly created snapshot, never to "latest".
  # Absolute paths give restic dump an unambiguous path inside the snapshot.
  RESTIC_OUT="$(realpath "${OUT_FILE}")"
  RESTIC_SHA="$(realpath "${SHA_FILE}")"
  RESTIC_HMAC="$(realpath "${HMAC_FILE}")"
  if ! RESTIC_RESULT="$(restic backup --json "${RESTIC_OUT}" "${RESTIC_SHA}" "${RESTIC_HMAC}" --tag wifi-roam-db)"; then
    write_status "failed" "true" "${SHA_VAL}" "${SIZE_BYTES}" "false" "restic_off_server_transfer_failed"
    echo "ERROR: Restic off-server transfer failed." >&2
    exit 1
  fi
  if ! RESTIC_SNAPSHOT="$(printf '%s\n' "${RESTIC_RESULT}" | python3 -c '
import json, re, sys
ids = [obj.get("snapshot_id", "") for obj in map(json.loads, sys.stdin)
       if obj.get("message_type") == "summary"]
if len(ids) != 1 or not re.fullmatch(r"[0-9a-f]{8,64}", ids[0]):
    sys.exit(1)
print(ids[0])
')"; then
    write_status "failed" "true" "${SHA_VAL}" "${SIZE_BYTES}" "false" "restic_snapshot_identity_missing"
    echo "ERROR: Restic did not return a valid snapshot identity." >&2
    exit 1
  fi
  if ! RESTIC_HASH="$(restic dump "${RESTIC_SNAPSHOT}" "${RESTIC_OUT}" | sha256sum | cut -d' ' -f1)" \
    || [[ "${RESTIC_HASH}" != "${SHA_VAL}" ]] \
    || ! restic dump "${RESTIC_SNAPSHOT}" "${RESTIC_SHA}" | cmp -s "${SHA_FILE}" - \
    || ! restic dump "${RESTIC_SNAPSHOT}" "${RESTIC_HMAC}" | cmp -s "${HMAC_FILE}" -; then
    write_status "failed" "true" "${SHA_VAL}" "${SIZE_BYTES}" "false" "restic_remote_verification_failed"
    echo "ERROR: Restic ciphertext or integrity sidecar readback failed." >&2
    exit 1
  fi
  # Do not forget snapshots in a possibly shared repository. Retention requires
  # separately scoped ownership and verified replacement evidence.
  OFF_SERVER_SYNCED="true"
elif [[ -n "${OFF_SERVER_BACKUP_DIR}" ]]; then
  if ! mkdir -p "${OFF_SERVER_BACKUP_DIR}" \
    || ! cp -p "${OUT_FILE}" "${SHA_FILE}" "${HMAC_FILE}" "${OFF_SERVER_BACKUP_DIR}/" \
    || ! cmp -s "${SHA_FILE}" "${OFF_SERVER_BACKUP_DIR}/$(basename "${SHA_FILE}")" \
    || ! cmp -s "${HMAC_FILE}" "${OFF_SERVER_BACKUP_DIR}/$(basename "${HMAC_FILE}")" \
    || ! MIRROR_HASH="$(sha256sum "${OFF_SERVER_BACKUP_DIR}/$(basename "${OUT_FILE}")" | cut -d' ' -f1)" \
    || [[ "${MIRROR_HASH}" != "${SHA_VAL}" ]] \
    || ! wifi_roam_verify_hmac_file "${OFF_SERVER_BACKUP_DIR}/$(basename "${OUT_FILE}")" "${OFF_SERVER_BACKUP_DIR}/$(basename "${HMAC_FILE}")" "${BACKUP_ENCRYPTION_KEY_FILE}" "BACKUP_ENCRYPTION_PASSPHRASE"; then
    write_status "failed" "true" "${SHA_VAL}" "${SIZE_BYTES}" "false" "off_server_dir_sync_failed"
    echo "ERROR: Off-server directory sync/verification failed." >&2
    exit 1
  fi
  mapfile -t MIRROR_ARCHIVES < <(ls -1t "${OFF_SERVER_BACKUP_DIR}/${DB_NAME}_"*.sql.gz.enc 2>/dev/null || true)
  if (( ${#MIRROR_ARCHIVES[@]} > MAX_RETAIN_COUNT )); then
    for (( idx=MAX_RETAIN_COUNT; idx<${#MIRROR_ARCHIVES[@]}; idx++ )); do
      rm -f "${MIRROR_ARCHIVES[$idx]}" "${MIRROR_ARCHIVES[$idx]}.sha256" "${MIRROR_ARCHIVES[$idx]}.hmac"
    done
  fi
  OFF_SERVER_SYNCED="true"
fi

# 6. Local rolling FIFO retention pruning (ADR-013: keep newest MAX_RETAIN_COUNT<=20 verified archives)
mapfile -t ALL_ARCHIVES < <(ls -1t "${BACKUP_DIR}/${DB_NAME}_"*.sql.gz.enc 2>/dev/null || true)
if (( ${#ALL_ARCHIVES[@]} > MAX_RETAIN_COUNT )); then
  for (( idx=MAX_RETAIN_COUNT; idx<${#ALL_ARCHIVES[@]}; idx++ )); do
    candidate="${ALL_ARCHIVES[$idx]}"
    rm -f "${candidate}" "${candidate}.sha256" "${candidate}.hmac"
  done
fi

write_status "success" "true" "${SHA_VAL}" "${SIZE_BYTES}" "${OFF_SERVER_SYNCED}" ""
echo "BACKUP_OK file=${OUT_FILE} sha256=${SHA_VAL} size_bytes=${SIZE_BYTES} encrypted=true off_server_synced=${OFF_SERVER_SYNCED}"
