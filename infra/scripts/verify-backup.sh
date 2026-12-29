#!/usr/bin/env bash
set -euo pipefail

# Wi-Fi Roam | تجوال واي فاي — Weekly Encrypted Backup Integrity Verifier (ADR-013)
# Verifies Encrypt-then-MAC (HMAC-SHA256) and streams AES-256-CBC decryption directly
# into `gzip -t` in memory without writing plaintext to disk or modifying MariaDB.

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=infra/scripts/lib-backup-crypto.sh
source "${SCRIPT_DIR}/lib-backup-crypto.sh"

BACKUP_DIR="${BACKUP_DIR:-/var/backups/wifi-roam/db}"
BACKUP_ENCRYPTION_KEY_FILE="${BACKUP_ENCRYPTION_KEY_FILE:-}"
BACKUP_ENCRYPTION_PASSPHRASE="${BACKUP_ENCRYPTION_PASSPHRASE:-}"
VERIFY_STATUS_PATH="${VERIFY_STATUS_PATH:-/var/backups/wifi-roam/last_verify_status.json}"

TARGET_FILE="${1:-}"
if [[ -z "${TARGET_FILE}" ]]; then
  TARGET_FILE="$(find "${BACKUP_DIR}" -maxdepth 1 -type f -name '*.sql.gz.enc' -printf '%T@ %p\n' 2>/dev/null | sort -nr | head -n1 | cut -d' ' -f2- || true)"
fi

write_verify_status() {
  local status="$1"
  local file_path="$2"
  local sha_val="$3"
  local hmac_ok="$4"
  local gzip_ok="$5"
  local reason="$6"
  local now_utc
  now_utc="$(date -u +"%Y-%m-%dT%H:%M:%SZ")"
  mkdir -p "$(dirname "${VERIFY_STATUS_PATH}")"
  cat > "${VERIFY_STATUS_PATH}" <<EOF
{
  "status": "${status}",
  "verified_at_utc": "${now_utc}",
  "file": "$(basename "${file_path}")",
  "sha256": "${sha_val}",
  "hmac_verified": ${hmac_ok},
  "gzip_verified": ${gzip_ok},
  "reason": "${reason}"
}
EOF
  chmod 0640 "${VERIFY_STATUS_PATH}" || true
}

if [[ -z "${TARGET_FILE}" || ! -f "${TARGET_FILE}" ]]; then
  echo "ERROR: No encrypted backup file found to verify in ${BACKUP_DIR}." >&2
  write_verify_status "failed" "none" "" "false" "false" "backup_file_not_found"
  exit 1
fi

PASS_ARG=()
if [[ -n "${BACKUP_ENCRYPTION_KEY_FILE}" && -f "${BACKUP_ENCRYPTION_KEY_FILE}" ]]; then
  PASS_ARG=(-pass "file:${BACKUP_ENCRYPTION_KEY_FILE}")
elif [[ -n "${BACKUP_ENCRYPTION_PASSPHRASE}" ]]; then
  export BACKUP_ENCRYPTION_PASSPHRASE
  PASS_ARG=(-pass "env:BACKUP_ENCRYPTION_PASSPHRASE")
else
  echo "ERROR: Set BACKUP_ENCRYPTION_KEY_FILE or BACKUP_ENCRYPTION_PASSPHRASE." >&2
  write_verify_status "failed" "${TARGET_FILE}" "" "false" "false" "missing_encryption_key"
  exit 1
fi

SHA_VAL="$(sha256sum "${TARGET_FILE}" | awk '{print $1}')"
SHA_FILE="${TARGET_FILE}.sha256"
if [[ ! -f "${SHA_FILE}" || ! -r "${SHA_FILE}" ]]; then
  echo "ERROR: Missing or unreadable SHA-256 checksum for ${TARGET_FILE}." >&2
  write_verify_status "failed" "${TARGET_FILE}" "${SHA_VAL}" "false" "false" "sha256_missing"
  exit 1
fi
EXPECTED_SHA="$(awk 'NR == 1 {print $1}' "${SHA_FILE}")"
if [[ "${EXPECTED_SHA,,}" != "${SHA_VAL,,}" ]]; then
  echo "ERROR: SHA-256 checksum mismatch for ${TARGET_FILE}." >&2
  write_verify_status "failed" "${TARGET_FILE}" "${SHA_VAL}" "false" "false" "sha256_mismatch"
  exit 1
fi

HMAC_FILE="${TARGET_FILE}.hmac"
if ! wifi_roam_verify_hmac_file "${TARGET_FILE}" "${HMAC_FILE}" "${BACKUP_ENCRYPTION_KEY_FILE}" "BACKUP_ENCRYPTION_PASSPHRASE"; then
  echo "ERROR: Encrypt-then-MAC HMAC-SHA256 verification FAILED for ${TARGET_FILE}. Aborting before decryption." >&2
  write_verify_status "failed" "${TARGET_FILE}" "${SHA_VAL}" "false" "false" "hmac_verification_failed"
  exit 1
fi

if ! openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 "${PASS_ARG[@]}" -in "${TARGET_FILE}" | gzip -t; then
  echo "ERROR: Decryption or gzip integrity check FAILED for ${TARGET_FILE}." >&2
  write_verify_status "failed" "${TARGET_FILE}" "${SHA_VAL}" "true" "false" "decrypt_or_gzip_failed"
  exit 1
fi

write_verify_status "verified" "${TARGET_FILE}" "${SHA_VAL}" "true" "true" "ok"
echo "BACKUP_VERIFY_PASS: $(basename "${TARGET_FILE}") (sha256=${SHA_VAL}, hmac=ok, gzip=ok)"
