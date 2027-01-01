#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=infra/scripts/lib-backup-crypto.sh
source "${SCRIPT_DIR}/lib-backup-crypto.sh"

# Wi-Fi Roam | تجوال واي فاي — MariaDB Binary Log Shipping (ADR-013, RPO <= 15 minutes)
# - Runs every <= 15 minutes via systemd timer or cron
# - Archives closed/flushed ROW binary logs encrypted with AES-256-CBC + SHA-256
# - Stored separately from full snapshots (does NOT count against the 20 full-snapshot retention cap)

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_USER="${DB_USER:-wifi_roam}"
DB_PASS="${DB_PASS:-}"

BINLOG_SOURCE_DIR="${BINLOG_SOURCE_DIR:-/var/log/mysql}"
BINLOG_ARCHIVE_DIR="${BINLOG_ARCHIVE_DIR:-/var/backups/wifi-roam/binlog}"
GDRIVE_BINLOG_REMOTE="${GDRIVE_BINLOG_REMOTE:-}"
BINLOG_RECOVERY_SNAPSHOT="${BINLOG_RECOVERY_SNAPSHOT:-}"
BACKUP_ENCRYPTION_KEY_FILE="${BACKUP_ENCRYPTION_KEY_FILE:-}"
BACKUP_ENCRYPTION_PASSPHRASE="${BACKUP_ENCRYPTION_PASSPHRASE:-}"
LOCK_FILE="${LOCK_FILE:-${BINLOG_ARCHIVE_DIR}/.wifi_roam_binlog_ship.lock}"
BINLOG_RECEIPT_FILE="${BINLOG_RECEIPT_FILE:-${BINLOG_ARCHIVE_DIR}/latest-host-receipt.json}"
BINLOG_HOST_ID="${BINLOG_HOST_ID:-$(hostname -f 2>/dev/null || hostname 2>/dev/null || echo unknown-host)}"
BINLOG_RETENTION_DAYS="${BINLOG_RETENTION_DAYS:-7}"
BINLOG_PURGE_SHIPPED_FROM_DB="${BINLOG_PURGE_SHIPPED_FROM_DB:-false}"

umask 077
mkdir -p "${BINLOG_ARCHIVE_DIR}"

exec 9>"${LOCK_FILE}"
if ! flock -n 9; then
  echo "BINLOG_SHIP_SKIPPED reason=overlap_lock_active" >&2
  exit 75
fi

PASS_ARG=()
if [[ -n "${BACKUP_ENCRYPTION_KEY_FILE}" ]]; then
  if [[ ! -f "${BACKUP_ENCRYPTION_KEY_FILE}" || ! -r "${BACKUP_ENCRYPTION_KEY_FILE}" || ! -s "${BACKUP_ENCRYPTION_KEY_FILE}" ]]; then
    echo "ERROR: BACKUP_ENCRYPTION_KEY_FILE is missing, unreadable, or empty." >&2
    exit 1
  fi
  key_mode="$(stat -c '%a' "${BACKUP_ENCRYPTION_KEY_FILE}" 2>/dev/null || echo '777')"
  if (( (8#${key_mode} & 0007) != 0 )); then
    echo "ERROR: BACKUP_ENCRYPTION_KEY_FILE must not be world-readable (mode ${key_mode})." >&2
    exit 1
  fi
  PASS_ARG=("-pass" "file:${BACKUP_ENCRYPTION_KEY_FILE}")
elif [[ -n "${BACKUP_ENCRYPTION_PASSPHRASE}" ]]; then
  PASS_ARG=("-pass" "env:BACKUP_ENCRYPTION_PASSPHRASE")
else
  echo "ERROR: Encryption key required for binlog shipping." >&2
  exit 1
fi

MARIADB_BIN="$(command -v mariadb || command -v mysql || true)"
if [[ -z "${MARIADB_BIN}" ]]; then
  echo "ERROR: mariadb client not found." >&2
  exit 1
fi

# Flush current binary log so the completed segment can be archived atomically
MYSQL_PWD="${DB_PASS}" "${MARIADB_BIN}" --host="${DB_HOST}" --port="${DB_PORT}" --user="${DB_USER}" \
  -e "FLUSH BINARY LOGS;" >/dev/null

ACTIVE_BINLOG="$(MYSQL_PWD="${DB_PASS}" "${MARIADB_BIN}" --host="${DB_HOST}" --port="${DB_PORT}" --user="${DB_USER}" \
  -N -B -e "SHOW MASTER STATUS;" | awk 'NR == 1 {print $1}')"

# Never archive a potentially active or unidentified log.
if [[ ! "${ACTIVE_BINLOG}" =~ ^[A-Za-z0-9_.-]+bin\.[0-9]{1,18}$ ]]; then
  echo "ERROR: Could not identify the active MariaDB binary log." >&2
  exit 1
fi
if [[ -n "${GDRIVE_BINLOG_REMOTE}" ]] && ! command -v rclone >/dev/null 2>&1; then
  echo "ERROR: Configured binlog destination requires rclone." >&2
  exit 1
fi
if [[ ! "${BINLOG_RETENTION_DAYS}" =~ ^[0-9]+$ ]]; then
  echo "ERROR: Invalid binlog retention days." >&2
  exit 1
fi
if [[ "${BINLOG_PURGE_SHIPPED_FROM_DB}" != "true" && "${BINLOG_PURGE_SHIPPED_FROM_DB}" != "false" ]]; then
  echo "ERROR: BINLOG_PURGE_SHIPPED_FROM_DB must be true or false." >&2
  exit 1
fi

# Only files preceding the observed active sequence can be known closed.
# A subsequent automatic rotation must not cause a newly active file to be copied.
is_closed_binlog() {
  local name="$1" sequence
  [[ "${name%.*}" == "${ACTIVE_BINLOG%.*}" && "${name##*.}" =~ ^[0-9]{1,18}$ ]] || return 1
  sequence="${name##*.}"
  (( 10#${sequence} < 10#${ACTIVE_BINLOG##*.} ))
}

verify_archive() {
  local archive="$1" expected actual
  [[ -f "${archive}.sha256" && -f "${archive}.hmac" ]] || return 1
  expected="$(awk 'NR == 1 {print $1}' "${archive}.sha256")"
  actual="$(sha256sum "${archive}" | cut -d' ' -f1)"
  [[ "${expected}" == "${actual}" ]] || return 1
  wifi_roam_verify_hmac_file "${archive}" "${archive}.hmac" "${BACKUP_ENCRYPTION_KEY_FILE}" "BACKUP_ENCRYPTION_PASSPHRASE"
}

ARCHIVED_COUNT=0
SHIPPED_COUNT=0
shopt -s nullglob
STAGE_DIR="$(mktemp -d "${BINLOG_ARCHIVE_DIR}/.staging.XXXXXXXX")"
trap 'rm -rf "${STAGE_DIR}"' EXIT
for src in "${BINLOG_SOURCE_DIR}"/*bin.[0-9]*; do
  base="$(basename "${src}")"
  [[ "${base}" =~ ^[^/]*bin\.[0-9]+$ && -f "${src}" ]] || continue
  is_closed_binlog "${base}" || continue
  dest="${BINLOG_ARCHIVE_DIR}/${base}.gz.enc"
  # Existing files are verified and shipped in the second pass, including
  # any archives left by a previous transfer failure.
  [[ ! -e "${dest}" ]] || continue
  staged="${STAGE_DIR}/${base}.gz.enc"
  gzip -c "${src}" | openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt "${PASS_ARG[@]}" -out "${staged}"
  chmod 0600 "${staged}"
  printf '%s  %s\n' "$(sha256sum "${staged}" | cut -d' ' -f1)" "$(basename "${dest}")" > "${staged}.sha256"
  wifi_roam_compute_hmac_file "${staged}" "${staged}.hmac" "${BACKUP_ENCRYPTION_KEY_FILE}" "BACKUP_ENCRYPTION_PASSPHRASE"
  verify_archive "${staged}"
  openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 "${PASS_ARG[@]}" -in "${staged}" | gzip -t
  mv "${staged}.sha256" "${dest}.sha256"
  mv "${staged}.hmac" "${dest}.hmac"
  mv "${staged}" "${dest}"
  ARCHIVED_COUNT=$((ARCHIVED_COUNT + 1))
done

# Validate the complete retained range before sending or pruning any segment.
# A verified ciphertext is not proof that an intervening log was captured.
declare -A archives_by_sequence=()
active_sequence=$((10#${ACTIVE_BINLOG##*.}))
first_sequence="$active_sequence"
last_sequence=0
retained_count=0

for dest in "${BINLOG_ARCHIVE_DIR}"/*bin.[0-9]*.gz.enc; do
  base="$(basename "${dest}" .gz.enc)"
  [[ "${base}" =~ ^[^/]*bin\.[0-9]+$ && -f "${dest}" ]] || continue
  if ! is_closed_binlog "${base}" || ! verify_archive "${dest}"; then
    echo "ERROR: Unsafe or invalid archived binlog: ${base}" >&2
    exit 1
  fi
  sequence=$((10#${base##*.}))
  if [[ -n "${archives_by_sequence[$sequence]+present}" ]]; then
    echo "ERROR: Duplicate retained binlog sequence: ${base}" >&2
    exit 1
  fi
  archives_by_sequence[$sequence]="$dest"
  retained_count=$((retained_count + 1))
  if (( sequence < first_sequence )); then first_sequence="$sequence"; fi
  if (( sequence > last_sequence )); then last_sequence="$sequence"; fi

  # A database reset or restored data directory can reuse an older filename.
  # Compare authenticated plaintext to the actual closed source when present.
  src="${BINLOG_SOURCE_DIR}/${base}"
  if [[ -f "$src" ]]; then
    if ! archived_hash="$(openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 "${PASS_ARG[@]}" -in "$dest" | gzip -dc | sha256sum | cut -d' ' -f1)" \
      || [[ "$archived_hash" != "$(sha256sum "$src" | cut -d' ' -f1)" ]]; then
      echo "ERROR: Conflicting source binlog identity: ${base}" >&2
      exit 1
    fi
  fi
done

# Contiguity is scoped to the earliest retained archive, not a certification
# of the independent snapshot-to-terminal recovery chain.
if (( retained_count == 0 || last_sequence != active_sequence - 1 ||
      retained_count != active_sequence - first_sequence )); then
  echo "ERROR: Retained closed binlog range is empty or contains a gap." >&2
  exit 1
fi

# Opt-in snapshot-anchored evidence. Do not sign or transfer a partial
# recovery chain if the selected authenticated snapshot starts before retention.
CHAIN_MANIFEST=""
CHAIN_MANIFEST_SHA=""
CHAIN_MANIFEST_SYNCED=false
LOCAL_PRUNE_HELD=false
if [[ -n "${BINLOG_RECOVERY_SNAPSHOT}" ]]; then
  CHAIN_MANIFEST="$(python3 "${SCRIPT_DIR}/recovery-binlog-chain.py" create \
    "${BINLOG_RECOVERY_SNAPSHOT}" "${BINLOG_ARCHIVE_DIR}" "${ACTIVE_BINLOG}")"
  CHAIN_MANIFEST_SHA="$(sha256sum "${CHAIN_MANIFEST}" | cut -d' ' -f1)"
fi

# Retry all verified archives, including logs already rotated out of MariaDB.
for ((sequence=first_sequence; sequence<=last_sequence; sequence++)); do
  dest="${archives_by_sequence[$sequence]}"
  if [[ -n "${GDRIVE_BINLOG_REMOTE}" ]]; then
    remote="${GDRIVE_BINLOG_REMOTE}/$(basename "${dest}")"
    # copyto overwrites by default; older rclone releases even ignore
    # --immutable for a single-file copy. Skip existing, then verify each
    # object independently before proceeding to its next companion.
    if ! rclone copyto "${dest}" "${remote}" --ignore-existing \
      || ! remote_hash="$(rclone cat "${remote}" | sha256sum | cut -d' ' -f1)" \
      || [[ "${remote_hash}" != "$(sha256sum "${dest}" | cut -d' ' -f1)" ]] \
      || ! rclone copyto "${dest}.sha256" "${remote}.sha256" --ignore-existing \
      || ! rclone cat "${remote}.sha256" | cmp -s "${dest}.sha256" - \
      || ! rclone copyto "${dest}.hmac" "${remote}.hmac" --ignore-existing \
      || ! rclone cat "${remote}.hmac" | cmp -s "${dest}.hmac" -; then
      echo "ERROR: Binlog transfer/readback failed; retaining local archives." >&2
      exit 1
    fi
    SHIPPED_COUNT=$((SHIPPED_COUNT + 1))
  fi
done
# Publish authenticated evidence last, only after the individual log objects
# have been read back. This does not assert that the snapshot itself, or the
# target account/host, was independently qualified.
if [[ -n "${CHAIN_MANIFEST}" && -n "${GDRIVE_BINLOG_REMOTE}" ]]; then
  remote_manifest="${GDRIVE_BINLOG_REMOTE}/$(basename "${CHAIN_MANIFEST}")"
  if ! rclone copyto "${CHAIN_MANIFEST}" "${remote_manifest}" --ignore-existing \
    || ! manifest_hash="$(rclone cat "${remote_manifest}" | sha256sum | cut -d' ' -f1)" \
    || [[ "${manifest_hash}" != "${CHAIN_MANIFEST_SHA}" ]] \
    || ! rclone copyto "${CHAIN_MANIFEST}.hmac" "${remote_manifest}.hmac" --ignore-existing \
    || ! rclone cat "${remote_manifest}.hmac" | cmp -s "${CHAIN_MANIFEST}.hmac" -; then
    echo "ERROR: Recovery chain manifest transfer/readback failed; retaining local archives." >&2
    exit 1
  fi
  CHAIN_MANIFEST_SYNCED=true
fi
# Until retention can independently reconcile all snapshot references,
# retain local logs whenever an anchored catalog exists, including subsequent
# runs without an explicit snapshot argument. Never silently retire evidence.
catalogs=("${BINLOG_ARCHIVE_DIR}"/chain-*.json*)
if (( ${#catalogs[@]} > 0 )); then LOCAL_PRUNE_HELD=true; fi
shopt -u nullglob

# Retention is independent of full snapshots. Only prune complete local triplets
# after successful off-server readback; leave remote objects untouched.
OFF_SERVER_SYNCED=false
if [[ -n "${GDRIVE_BINLOG_REMOTE}" ]] && (( SHIPPED_COUNT > 0 )); then
  # Only prune an old contiguous prefix that MariaDB no longer retains.
  # Removing a later segment while an earlier one remains would create a gap.
  for ((sequence=first_sequence; sequence<=last_sequence; sequence++)); do
    dest="${archives_by_sequence[$sequence]}"
    base="$(basename "${dest}" .gz.enc)"
    [[ "${LOCAL_PRUNE_HELD}" == false ]] || break
    [[ ! -e "${BINLOG_SOURCE_DIR}/${base}" ]] || break
    [[ -n "$(find "$dest" -maxdepth 0 -mtime +"${BINLOG_RETENTION_DAYS}" -print)" ]] || break
    rm -f "${dest}" "${dest}.sha256" "${dest}.hmac"
  done
  OFF_SERVER_SYNCED=true
fi

DB_BINLOGS_PURGED=false
if [[ "${BINLOG_PURGE_SHIPPED_FROM_DB}" == "true" && "${OFF_SERVER_SYNCED}" == "true" && "${LOCAL_PRUNE_HELD}" == "false" ]]; then
  MYSQL_PWD="${DB_PASS}" "${MARIADB_BIN}" --host="${DB_HOST}" --port="${DB_PORT}" --user="${DB_USER}" \
    -e "PURGE BINARY LOGS TO '${ACTIVE_BINLOG}';" >/dev/null
  DB_BINLOGS_PURGED=true
fi

# A remotely verified segment range alone is not a snapshot-to-terminal
# recovery chain. Only publish a fresh signed recovery checkpoint when the
# anchored catalog was itself verified by destination readback.
if [[ "${CHAIN_MANIFEST_SYNCED}" == true ]]; then
  WR_HOST_ID="${BINLOG_HOST_ID}" \
    python3 "${SCRIPT_DIR}/emit-binlog-receipt.py" \
      "${CHAIN_MANIFEST}" "${CHAIN_MANIFEST_SHA}" "${BINLOG_RECEIPT_FILE}"
  echo "BINLOG_HOST_RECEIPT file=$(basename "${BINLOG_RECEIPT_FILE}") sha256=${CHAIN_MANIFEST_SHA}"
elif [[ "${OFF_SERVER_SYNCED}" == true ]]; then
  echo "BINLOG_HOST_RECEIPT_WITHHELD reason=snapshot_anchored_chain_not_verified"
fi

if [[ -n "${CHAIN_MANIFEST}" ]]; then
  echo "BINLOG_CHAIN_MANIFEST file=$(basename "${CHAIN_MANIFEST}") sha256=${CHAIN_MANIFEST_SHA} next_active=${ACTIVE_BINLOG} destination_readback=${CHAIN_MANIFEST_SYNCED}"
fi

echo "BINLOG_SHIP_OK active=${ACTIVE_BINLOG} archived=${ARCHIVED_COUNT} shipped=${SHIPPED_COUNT} retained_first_sequence=${first_sequence} retained_last_sequence=${last_sequence} off_server_synced=${OFF_SERVER_SYNCED} local_prune_held=${LOCAL_PRUNE_HELD} db_binlogs_purged=${DB_BINLOGS_PURGED}"
