#!/usr/bin/env bash
set -euo pipefail

# Wi-Fi Roam | تجوال واي فاي — Phase 26 VPS Preflight & Security Readiness Check
# Read-only verification script to run on target Ubuntu 24.04 LTS server before Phase 27 deployment.

PASS=0
WARN=0
FAIL=0

check_ok()   { echo "[PASS] $1"; PASS=$((PASS + 1)); }
check_warn() { echo "[WARN] $1"; WARN=$((WARN + 1)); }
check_fail() { echo "[FAIL] $1"; FAIL=$((FAIL + 1)); }

echo "=== Wi-Fi Roam Phase 26 VPS Preflight Check ==="

# 1. CPU & RAM
CORES="$(nproc 2>/dev/null || echo 0)"
MEM_MB="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo 2>/dev/null || echo 0)"
if (( CORES >= 2 )); then check_ok "CPU cores: ${CORES}"; else check_fail "CPU cores too low (${CORES} < 2)"; fi
if (( MEM_MB >= 3500 )); then check_ok "RAM: ${MEM_MB} MB"; else check_warn "RAM below 4 GB recommended (${MEM_MB} MB)"; fi

# 2. Disk free space
FREE_GB="$(df -BG / | awk 'NR==2 {gsub("G","",$4); print $4}')"
if (( FREE_GB >= 20 )); then check_ok "Root disk free: ${FREE_GB} GB"; else check_warn "Root disk free below 20 GB (${FREE_GB} GB)"; fi

# 3. Required runtimes
for bin in php node npm mariadb mariadb-dump openssl freeradius radclient; do
  if command -v "${bin}" >/dev/null 2>&1; then
    check_ok "Binary present: ${bin}"
  else
    check_warn "Binary missing (will be installed in Phase 27): ${bin}"
  fi
done

# 4. Time synchronization
if command -v timedatectl >/dev/null 2>&1; then
  if timedatectl show -p NTPSynchronized --value 2>/dev/null | grep -q "yes"; then
    check_ok "NTP time synchronization active"
  else
    check_warn "NTP time synchronization not confirmed"
  fi
fi

# 5. Firewall check
if command -v ufw >/dev/null 2>&1; then
  if ufw status 2>/dev/null | grep -qi "Status: active"; then
    check_ok "UFW firewall is active"
  else
    check_warn "UFW firewall is not active yet"
  fi
fi

# 6. Email OTP / SMTP readiness (ADR-015 — read-only, never prints credentials)
ENV_FILE="${WIFI_ROAM_APP_ENV_FILE:-/var/www/wifi-roam/backend/.env}"
if [[ ! -f "${ENV_FILE}" && -f "./backend/.env" ]]; then
  ENV_FILE="./backend/.env"
fi

read_env_key() {
  local key="$1"
  local file="$2"
  awk -F= -v k="${key}" '
    $0 ~ "^[[:space:]]*" k "=" {
      val = substr($0, index($0, "=") + 1)
      gsub(/^[[:space:]]*"?|"?[[:space:]]*$/, "", val)
      gsub(/^[[:space:]]*'\''?|'\''?[[:space:]]*$/, "", val)
      print val
      exit
    }
  ' "${file}" 2>/dev/null || true
}

if [[ -f "${ENV_FILE}" ]]; then
  ENV_PERM="$(stat -c '%a' "${ENV_FILE}" 2>/dev/null || echo 'unknown')"
  if [[ "${ENV_PERM}" == "600" || "${ENV_PERM}" == "640" ]]; then
    check_ok "Backend .env file permissions hardened (${ENV_PERM})"
  else
    check_warn "Backend .env permissions are ${ENV_PERM} (recommended: 600)"
  fi

  MAIL_MAILER="$(read_env_key MAIL_MAILER "${ENV_FILE}")"
  MAIL_HOST="$(read_env_key MAIL_HOST "${ENV_FILE}")"
  MAIL_PORT="$(read_env_key MAIL_PORT "${ENV_FILE}")"
  MAIL_FROM_ADDRESS="$(read_env_key MAIL_FROM_ADDRESS "${ENV_FILE}")"
  MAIL_USERNAME_SET="$(read_env_key MAIL_USERNAME "${ENV_FILE}")"
  MAIL_PASSWORD_SET="$(read_env_key MAIL_PASSWORD "${ENV_FILE}")"

  if [[ "${MAIL_MAILER}" == "smtp" ]]; then
    check_ok "MAIL_MAILER is set to smtp"
  else
    check_warn "MAIL_MAILER is '${MAIL_MAILER:-unset}' (production Email OTP requires smtp)"
  fi

  if [[ -n "${MAIL_HOST}" && "${MAIL_HOST}" != "127.0.0.1" && "${MAIL_HOST}" != "localhost" && "${MAIL_HOST}" != "mailpit" ]]; then
    check_ok "MAIL_HOST configured (${MAIL_HOST}:${MAIL_PORT:-unset})"
  else
    check_warn "MAIL_HOST is missing or local placeholder ('${MAIL_HOST:-unset}')"
  fi

  if [[ -n "${MAIL_FROM_ADDRESS}" && "${MAIL_FROM_ADDRESS}" != *"example.com"* && "${MAIL_FROM_ADDRESS}" != *"example.org"* ]]; then
    check_ok "MAIL_FROM_ADDRESS configured (${MAIL_FROM_ADDRESS})"
  else
    check_warn "MAIL_FROM_ADDRESS is missing or placeholder ('${MAIL_FROM_ADDRESS:-unset}')"
  fi

  if [[ -n "${MAIL_USERNAME_SET}" && "${MAIL_USERNAME_SET}" != "null" && -n "${MAIL_PASSWORD_SET}" && "${MAIL_PASSWORD_SET}" != "null" ]]; then
    check_ok "SMTP credentials (MAIL_USERNAME & MAIL_PASSWORD) are populated [REDACTED]"
  else
    check_warn "SMTP credentials (MAIL_USERNAME / MAIL_PASSWORD) are not populated yet"
  fi
  unset MAIL_USERNAME_SET MAIL_PASSWORD_SET
else
  check_warn "Backend .env not found at ${ENV_FILE} (SMTP readiness will be checked once provisioned in Phase 27)"
fi

echo "=== Summary: PASS=${PASS} WARN=${WARN} FAIL=${FAIL} ==="
if (( FAIL > 0 )); then
  exit 1
fi
