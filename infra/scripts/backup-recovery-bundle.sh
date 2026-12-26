#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=infra/scripts/lib-backup-crypto.sh
source "${SCRIPT_DIR}/lib-backup-crypto.sh"

# Wi-Fi Roam | تجوال واي فاي — Separate Encrypted Recovery Material & Private Evidence Bundle (Phase 24.6 / Stage 13 / Phase VIS-05)
# Packages deployment metadata, restricted host secret files (.env, WireGuard, FreeRADIUS),
# private payment evidence files (wallet recharge receipts), and approved branding asset overrides
# into a separate AES-256-CBC encrypted vault archive OUTSIDE the Git repo and DB backup directory.
# Never prints secret contents to stdout/stderr.

VAULT_OUT_DIR="${VAULT_OUT_DIR:-/var/backups/wifi-roam/recovery-vault}"
RECOVERY_ENCRYPTION_KEY_FILE="${RECOVERY_ENCRYPTION_KEY_FILE:-}"
APP_ROOT="${APP_ROOT:-/var/www/wifi-roam}"
PRIVATE_EVIDENCE_DIR="${PRIVATE_EVIDENCE_DIR:-${APP_ROOT}/backend/storage/app/private/wallet_recharge_evidence}"
BRANDING_OVERRIDES_DIR="${BRANDING_OVERRIDES_DIR:-${APP_ROOT}/backend/storage/app/branding/overrides}"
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
  echo "private_evidence_dir=${PRIVATE_EVIDENCE_DIR}"
  echo "branding_overrides_dir=${BRANDING_OVERRIDES_DIR}"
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

# 3. Collect private payment evidence files (wallet recharge receipts) if directory exists
EVIDENCE_COLLECTED=0
if [[ -n "${PRIVATE_EVIDENCE_DIR}" && -d "${PRIVATE_EVIDENCE_DIR}" && -r "${PRIVATE_EVIDENCE_DIR}" ]]; then
  mkdir -p "${STAGE_DIR}/private_evidence"
  while IFS= read -r -d '' ev_file; do
    rel_path="${ev_file#"${PRIVATE_EVIDENCE_DIR}/"}"
    mkdir -p "${STAGE_DIR}/private_evidence/$(dirname "${rel_path}")"
    cp -p "${ev_file}" "${STAGE_DIR}/private_evidence/${rel_path}"
    EVIDENCE_COLLECTED=$((EVIDENCE_COLLECTED + 1))
  done < <(find "${PRIVATE_EVIDENCE_DIR}" -type f -print0)

  if [[ "${EVIDENCE_COLLECTED}" -gt 0 ]]; then
    (cd "${STAGE_DIR}/private_evidence" && find . -type f -print0 | sort -z | xargs -0 sha256sum) > "${STAGE_DIR}/private_evidence_manifest.sha256"
  fi
fi

# 4. Collect approved branding asset overrides (Phase VIS-01 / VIS-05) if directory exists
BRANDING_COLLECTED=0
if [[ -n "${BRANDING_OVERRIDES_DIR}" && -d "${BRANDING_OVERRIDES_DIR}" && -r "${BRANDING_OVERRIDES_DIR}" ]]; then
  mkdir -p "${STAGE_DIR}/branding_overrides"
  while IFS= read -r -d '' br_file; do
    rel_path="${br_file#"${BRANDING_OVERRIDES_DIR}/"}"
    mkdir -p "${STAGE_DIR}/branding_overrides/$(dirname "${rel_path}")"
    cp -p "${br_file}" "${STAGE_DIR}/branding_overrides/${rel_path}"
    BRANDING_COLLECTED=$((BRANDING_COLLECTED + 1))
  done < <(find "${BRANDING_OVERRIDES_DIR}" -type f -print0)

  if [[ "${BRANDING_COLLECTED}" -gt 0 ]]; then
    (cd "${STAGE_DIR}/branding_overrides" && find . -type f -print0 | sort -z | xargs -0 sha256sum) > "${STAGE_DIR}/branding_overrides_manifest.sha256"
  fi
fi

tar -czf - -C "${STAGE_DIR}" . \
  | openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt -pass "file:${RECOVERY_ENCRYPTION_KEY_FILE}" -out "${OUT_FILE}"

chmod 0600 "${OUT_FILE}"
sha256sum "${OUT_FILE}" > "${SHA_FILE}"
chmod 0600 "${SHA_FILE}"
wifi_roam_compute_hmac_file "${OUT_FILE}" "${HMAC_FILE}" "${RECOVERY_ENCRYPTION_KEY_FILE}" "RECOVERY_ENCRYPTION_PASSPHRASE"

echo "RECOVERY_BUNDLE_OK file=${OUT_FILE} collected_files=${COLLECTED} evidence_files=${EVIDENCE_COLLECTED} branding_override_files=${BRANDING_COLLECTED} sha256=$(awk '{print $1}' "${SHA_FILE}")"
