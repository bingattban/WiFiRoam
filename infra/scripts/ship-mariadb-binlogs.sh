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
BACKUP_ENCRYPTION_KEY_FILE="${BACKUP_ENCRYPTION_KEY_FILE:-}"
BACKUP_ENCRYPTION_PASSPHRASE="${BACKUP_ENCRYPTION_PASSPHRASE:-}"
LOCK_FILE="${LOCK_FILE:-/tmp/wifi_roam_binlog_ship.lock}"
BINLOG_RETENTION_DAYS="${BINLOG_RETENTION_DAYS:-7}"

umask 077
mkdir -p "${BINLOG_ARCHIVE_DIR}"

exec 9>"${LOCK_FILE}"
if ! flock -n 9; then
  echo "BINLOG_SHIP_SKIPPED reason=overlap_lock_active" >&2
  exit 75
fi

PASS_ARG=()
if [[ -n "${BACKUP_ENCRYPTION_KEY_FILE}" && -r "${BACKUP_ENCRYPTION_KEY_FILE}" ]]; then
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
if [[ ! "${ACTIVE_BINLOG}" =~ ^[^/]*bin\.[0-9]{1,18}$ ]]; then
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

# Retry all locally archived closed segments even if the source has rotated out.
# A transfer failure or missing/corrupt sidecar stops before any retention deletion.
for dest in "${BINLOG_ARCHIVE_DIR}"/*bin.[0-9]*.gz.enc; do
  base="$(basename "${dest}" .gz.enc)"
  [[ "${base}" =~ ^[^/]*bin\.[0-9]+$ && -f "${dest}" ]] || continue
  if ! is_closed_binlog "${base}" || ! verify_archive "${dest}"; then
    echo "ERROR: Unsafe or invalid archived binlog: ${base}" >&2
    exit 1
  fi
  if [[ -n "${GDRIVE_BINLOG_REMOTE}" ]]; then
    remote="${GDRIVE_BINLOG_REMOTE}/$(basename "${dest}")"
    if ! rclone copyto "${dest}" "${remote}" \
      || ! rclone copyto "${dest}.sha256" "${remote}.sha256" \
      || ! rclone copyto "${dest}.hmac" "${remote}.hmac" \
      || ! remote_hash="$(rclone cat "${remote}" | sha256sum | cut -d' ' -f1)" \
      || [[ "${remote_hash}" != "$(sha256sum "${dest}" | cut -d' ' -f1)" ]] \
      || ! rclone cat "${remote}.sha256" | cmp -s "${dest}.sha256" - \
      || ! rclone cat "${remote}.hmac" | cmp -s "${dest}.hmac" -; then
      echo "ERROR: Binlog transfer/readback failed; retaining local archives." >&2
      exit 1
    fi
    SHIPPED_COUNT=$((SHIPPED_COUNT + 1))
  fi
done
shopt -u nullglob

# Retention is independent of full snapshots. Only prune complete local triplets
# after successful off-server readback; leave remote objects untouched.
OFF_SERVER_SYNCED=false
if [[ -n "${GDRIVE_BINLOG_REMOTE}" ]] && (( SHIPPED_COUNT > 0 )); then
  while IFS= read -r -d '' dest; do
    base="$(basename "${dest}" .gz.enc)"
    [[ "${base}" =~ ^[^/]*bin\.[0-9]+$ ]] || continue
    rm -f "${dest}" "${dest}.sha256" "${dest}.hmac"
  done < <(find "${BINLOG_ARCHIVE_DIR}" -maxdepth 1 -type f -name '*bin.[0-9]*.gz.enc' -mtime +"${BINLOG_RETENTION_DAYS}" -print0)
  OFF_SERVER_SYNCED=true
fi
echo "BINLOG_SHIP_OK active=${ACTIVE_BINLOG} archived=${ARCHIVED_COUNT} shipped=${SHIPPED_COUNT} off_server_synced=${OFF_SERVER_SYNCED}"
