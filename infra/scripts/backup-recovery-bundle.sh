#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=infra/scripts/lib-backup-crypto.sh
source "${SCRIPT_DIR}/lib-backup-crypto.sh"

# Wi-Fi Roam | تجوال واي فاي — Separate Encrypted Recovery Material Bundle (Phase 24.6 / A40)
# Packages deployment metadata + restricted host secret files (.env, WireGuard, FreeRADIUS)
# into a separate AES-256 encrypted vault archive OUTSIDE the Git repo and DB backup directory.
# Never prints secret contents to stdout/stderr.

VAULT_OUT_DIR="${VAULT_OUT_DIR:-/var/backups/wifi-roam/recovery-vault}"
RECOVERY_ENCRYPTION_KEY_FILE="${RECOVERY_ENCRYPTION_KEY_FILE:-}"
APP_ROOT="${APP_ROOT:-/var/www/wifi-roam}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
OUT_FILE="${VAULT_OUT_DIR}/wifi_roam_recovery_material_${STAMP}.tar.gz.enc"
SHA_FILE="${OUT_FILE}.sha256"
HMAC_FILE="${OUT_FILE}.hmac"

umask 077
mkdir -p "${VAULT_OUT_DIR}"

if [[ -z "${RECOVERY_ENCRYPTION_KEY_FILE}" || ! -r "${RECOVERY_ENCRYPTION_KEY_FILE}" ]]; then
  echo "ERROR: RECOVERY_ENCRYPTION_KEY_FILE must point to a readable 0600 keyfile stored separately from DB backups." >&2
  exit 1
fi

STAGE_DIR="$(mktemp -d)"
trap 'rm -rf "${STAGE_DIR}"' EXIT

# 1. Capture non-secret deployment metadata
{
  echo "captured_at_utc=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  echo "hostname=$(hostname -f 2>/dev/null || hostname)"
  echo "php_version=$(php -r 'echo PHP_VERSION;' 2>/dev/null || echo unknown)"
  echo "git_sha=$(git -C "${APP_ROOT}" rev-parse --short HEAD 2>/dev/null || echo unknown)"
} > "${STAGE_DIR}/deployment_metadata.txt"

# 2. Collect configured secret paths if present on host (comma-separated RECOVERY_SECRET_PATHS)
IFS=',' read -r -a PATHS <<< "${RECOVERY_SECRET_PATHS:-${APP_ROOT}/backend/.env,/etc/wireguard/wg0.conf,/etc/freeradius/3.0/clients.conf}"
COLLECTED=0
for p in "${PATHS[@]}"; do
  p="$(echo "${p}" | xargs)"
  if [[ -n "${p}" && -f "${p}" && -r "${p}" ]]; then
    mkdir -p "${STAGE_DIR}/files$(dirname "${p}")"
    cp -p "${p}" "${STAGE_DIR}/files${p}"
    COLLECTED=$((COLLECTED + 1))
  fi
done

tar -czf - -C "${STAGE_DIR}" . \
  | openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt -pass "file:${RECOVERY_ENCRYPTION_KEY_FILE}" -out "${OUT_FILE}"

chmod 0600 "${OUT_FILE}"
sha256sum "${OUT_FILE}" > "${SHA_FILE}"
chmod 0600 "${SHA_FILE}"
wifi_roam_compute_hmac_file "${OUT_FILE}" "${HMAC_FILE}" "${RECOVERY_ENCRYPTION_KEY_FILE}" "RECOVERY_ENCRYPTION_PASSPHRASE"

echo "RECOVERY_BUNDLE_OK file=${OUT_FILE} collected_files=${COLLECTED} sha256=$(awk '{print $1}' "${SHA_FILE}")"
