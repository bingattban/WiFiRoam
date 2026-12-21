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
  -e "FLUSH BINARY LOGS;" >/dev/null 2>&1 || true

ACTIVE_BINLOG="$(MYSQL_PWD="${DB_PASS}" "${MARIADB_BIN}" --host="${DB_HOST}" --port="${DB_PORT}" --user="${DB_USER}" \
  -N -B -e "SHOW MASTER STATUS;" | awk '{print $1}' | head -n1)"

SHIPPED_COUNT=0
shopt -s nullglob
for src in "${BINLOG_SOURCE_DIR}"/*bin.[0-9]*; do
  base="$(basename "${src}")"
  if [[ -n "${ACTIVE_BINLOG}" && "${base}" == "${ACTIVE_BINLOG}" ]]; then
    continue
  fi
  dest="${BINLOG_ARCHIVE_DIR}/${base}.gz.enc"
  if [[ -f "${dest}" ]]; then
    continue
  fi
  gzip -c "${src}" | openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt "${PASS_ARG[@]}" -out "${dest}"
  chmod 0600 "${dest}"
  sha256sum "${dest}" > "${dest}.sha256"
  chmod 0600 "${dest}.sha256"
  wifi_roam_compute_hmac_file "${dest}" "${dest}.hmac" "${BACKUP_ENCRYPTION_KEY_FILE}" "BACKUP_ENCRYPTION_PASSPHRASE"
  if [[ -n "${GDRIVE_BINLOG_REMOTE}" ]] && command -v rclone >/dev/null 2>&1; then
    rclone copyto "${dest}" "${GDRIVE_BINLOG_REMOTE}/$(basename "${dest}")"
    rclone copyto "${dest}.sha256" "${GDRIVE_BINLOG_REMOTE}/$(basename "${dest}.sha256")"
    rclone copyto "${dest}.hmac" "${GDRIVE_BINLOG_REMOTE}/$(basename "${dest}.hmac")"
  fi
  SHIPPED_COUNT=$((SHIPPED_COUNT + 1))
done
shopt -u nullglob

# Prune old binlog archives by age (independent of the 20 full-snapshot cap)
find "${BINLOG_ARCHIVE_DIR}" -type f -name '*.gz.enc*' -mtime +"${BINLOG_RETENTION_DAYS}" -delete 2>/dev/null || true

echo "BINLOG_SHIP_OK active=${ACTIVE_BINLOG:-unknown} shipped=${SHIPPED_COUNT}"
