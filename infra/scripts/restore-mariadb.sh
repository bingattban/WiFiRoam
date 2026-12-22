#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=infra/scripts/lib-backup-crypto.sh
source "${SCRIPT_DIR}/lib-backup-crypto.sh"

# Wi-Fi Roam | تجوال واي فاي — Encrypted MariaDB Restore & Integrity Verification (Phase 24.5 & 24.6)

if [[ $# -lt 1 ]]; then
  echo "Usage: $0 <backup.sql.gz.enc>" >&2
  exit 1
fi

BACKUP_FILE="$1"
SHA_FILE="${BACKUP_FILE}.sha256"
HMAC_FILE="${BACKUP_FILE}.hmac"
ALLOW_LEGACY_UNAUTHENTICATED_BACKUP="${ALLOW_LEGACY_UNAUTHENTICATED_BACKUP:-false}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-wifi_roam_restore}"
DB_USER="${DB_USER:-root}"
DB_PASS="${DB_PASS:-}"
BACKUP_ENCRYPTION_KEY_FILE="${BACKUP_ENCRYPTION_KEY_FILE:-}"
BACKUP_ENCRYPTION_PASSPHRASE="${BACKUP_ENCRYPTION_PASSPHRASE:-}"

if [[ ! "${DB_NAME}" =~ ^[A-Za-z0-9_]+$ ]]; then
  echo "ERROR: Invalid DB_NAME identifier '${DB_NAME}' (must match ^[A-Za-z0-9_]+$)." >&2
  exit 1
fi

if [[ ! -f "${BACKUP_FILE}" ]]; then
  echo "ERROR: Backup file not found: ${BACKUP_FILE}" >&2
  exit 1
fi

if [[ ! -f "${SHA_FILE}" ]]; then
  echo "ERROR: Missing checksum file: ${SHA_FILE}" >&2
  exit 1
fi

# Strictly verify SHA-256 digest before decrypting or touching MariaDB
EXPECTED_SHA="$(awk '{print $1}' "${SHA_FILE}")"
ACTUAL_SHA="$(sha256sum "${BACKUP_FILE}" | awk '{print $1}')"
if [[ "${EXPECTED_SHA}" != "${ACTUAL_SHA}" ]]; then
  echo "ERROR: SHA-256 checksum mismatch for ${BACKUP_FILE} (archive corrupted or tampered)." >&2
  exit 1
fi

PASS_ARG=()
if [[ -n "${BACKUP_ENCRYPTION_KEY_FILE}" ]]; then
  if [[ ! -f "${BACKUP_ENCRYPTION_KEY_FILE}" || ! -r "${BACKUP_ENCRYPTION_KEY_FILE}" ]]; then
    echo "ERROR: BACKUP_ENCRYPTION_KEY_FILE is missing or unreadable." >&2
    exit 1
  fi
  PASS_ARG=("-pass" "file:${BACKUP_ENCRYPTION_KEY_FILE}")
elif [[ -n "${BACKUP_ENCRYPTION_PASSPHRASE}" ]]; then
  PASS_ARG=("-pass" "env:BACKUP_ENCRYPTION_PASSPHRASE")
else
  echo "ERROR: Decryption key required (set BACKUP_ENCRYPTION_KEY_FILE or BACKUP_ENCRYPTION_PASSPHRASE)." >&2
  exit 1
fi

# Strictly verify HMAC-SHA256 authentication tag BEFORE decrypting (Encrypt-then-MAC)
if [[ -f "${HMAC_FILE}" ]]; then
  if ! wifi_roam_verify_hmac_file "${BACKUP_FILE}" "${HMAC_FILE}" "${BACKUP_ENCRYPTION_KEY_FILE}" "BACKUP_ENCRYPTION_PASSPHRASE"; then
    echo "ERROR: HMAC-SHA256 authentication failed for ${BACKUP_FILE} (archive tampered or wrong key)." >&2
    exit 1
  fi
elif [[ "${ALLOW_LEGACY_UNAUTHENTICATED_BACKUP}" != "true" ]]; then
  echo "ERROR: Missing HMAC-SHA256 authentication file: ${HMAC_FILE} (set ALLOW_LEGACY_UNAUTHENTICATED_BACKUP=true only for legacy pre-HMAC archives)." >&2
  exit 1
fi

# Verify decryption & gzip integrity before creating or modifying target database
if ! openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 "${PASS_ARG[@]}" -in "${BACKUP_FILE}" | gzip -t; then
  echo "ERROR: Decryption failed (invalid key or corrupted ciphertext)." >&2
  exit 1
fi

MYSQL_BIN="$(command -v mariadb || command -v mysql || true)"
if [[ -z "${MYSQL_BIN}" ]]; then
  echo "ERROR: mariadb / mysql client not found." >&2
  exit 1
fi

MYSQL_ARGS=(
  "--host=${DB_HOST}"
  "--port=${DB_PORT}"
  "--user=${DB_USER}"
)

CREATE_CLAUSE="IF NOT EXISTS "
if [[ "${WR_RESTORE_REQUIRE_NEW_DATABASE:-false}" == true ]]; then
  CREATE_CLAUSE=""
fi
MYSQL_PWD="${DB_PASS}" "${MYSQL_BIN}" "${MYSQL_ARGS[@]}" \
  -e "CREATE DATABASE ${CREATE_CLAUSE}\`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 "${PASS_ARG[@]}" -in "${BACKUP_FILE}" \
  | gunzip -c \
  | MYSQL_PWD="${DB_PASS}" "${MYSQL_BIN}" "${MYSQL_ARGS[@]}" "${DB_NAME}"

echo "RESTORE_OK database=${DB_NAME} source=${BACKUP_FILE} sha256=${ACTUAL_SHA}"
