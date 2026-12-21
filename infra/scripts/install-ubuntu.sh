#!/usr/bin/env bash
set -euo pipefail

# Wi-Fi Roam | تجوال واي فاي — Idempotent Linux Installer (Phase 25.3)
# Supports:
#   --dry-run        Run full preflight, env validation, and FreeRADIUS config checks without mutating host state
#   --admin-email=   Initial super_admin email for first-time protected bootstrap (never uses static password)
#   --env-file=      Path to backend .env file (default: <repo>/backend/.env)

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
DRY_RUN="false"
ADMIN_EMAIL=""
ENV_FILE="${REPO_ROOT}/backend/.env"
SECRETS_DIR="${WIFI_ROAM_SECRETS_DIR:-/etc/wifi-roam}"

for arg in "$@"; do
  case "${arg}" in
    --dry-run) DRY_RUN="true" ;;
    --admin-email=*) ADMIN_EMAIL="${arg#*=}" ;;
    --env-file=*) ENV_FILE="${arg#*=}" ;;
    *) echo "ERROR: Unknown argument: ${arg}" >&2; exit 2 ;;
  esac
done

echo "==> Wi-Fi Roam Installer (dry_run=${DRY_RUN}) root=${REPO_ROOT}"

# 1. Host OS, RAM, Disk, and Tool Preflight
MIN_RAM_MB=1024
MIN_DISK_MB=2048
AVAIL_RAM_MB="$(awk '/MemTotal/ {printf "%d", $2/1024}' /proc/meminfo 2>/dev/null || echo 0)"
AVAIL_DISK_MB="$(df -m "${REPO_ROOT}" | awk 'NR==2 {print $4}')"

if (( AVAIL_RAM_MB < MIN_RAM_MB )); then
  echo "PREFLIGHT_FAILED: RAM ${AVAIL_RAM_MB}MB is below minimum ${MIN_RAM_MB}MB." >&2
  exit 1
fi
if (( AVAIL_DISK_MB < MIN_DISK_MB )); then
  echo "PREFLIGHT_FAILED: Free disk ${AVAIL_DISK_MB}MB is below minimum ${MIN_DISK_MB}MB." >&2
  exit 1
fi

for cmd in php openssl sha256sum; do
  if ! command -v "${cmd}" >/dev/null 2>&1; then
    echo "PREFLIGHT_FAILED: Required command '${cmd}' not found." >&2
    exit 1
  fi
done

echo "==> Preflight OK (RAM=${AVAIL_RAM_MB}MB, FreeDisk=${AVAIL_DISK_MB}MB)"

# 2. Verify required FreeRADIUS configuration files exist
for f in infra/freeradius/radiusd.conf infra/freeradius/mods-enabled/rest infra/freeradius/sites-enabled/wifi-roam; do
  if [[ ! -f "${REPO_ROOT}/${f}" ]]; then
    echo "PREFLIGHT_FAILED: Missing FreeRADIUS configuration file: ${f}" >&2
    exit 1
  fi
done
echo "==> FreeRADIUS configuration templates verified."

# 3. Safe non-destructive .env initialization (never overwrites existing .env)
if [[ ! -f "${ENV_FILE}" ]]; then
  if [[ "${DRY_RUN}" == "true" ]]; then
    echo "==> [DRY-RUN] Would generate ${ENV_FILE} (chmod 0600) with cryptographically random secrets."
  else
    umask 077
    mkdir -p "$(dirname "${ENV_FILE}")"
    cp "${REPO_ROOT}/.env.example" "${ENV_FILE}"
    GEN_APP_KEY="base64:$(openssl rand -base64 32)"
    GEN_DB_PASS="$(openssl rand -hex 24)"
    GEN_RADIUS_TOKEN="$(openssl rand -hex 32)"
    GEN_METRICS_TOKEN="$(openssl rand -hex 32)"
    sed -i "s|^APP_KEY=.*|APP_KEY=${GEN_APP_KEY}|" "${ENV_FILE}"
    sed -i "s|^DB_PASSWORD=.*|DB_PASSWORD=${GEN_DB_PASS}|" "${ENV_FILE}"
    sed -i "s|^RADIUS_REST_INTERNAL_TOKEN=.*|RADIUS_REST_INTERNAL_TOKEN=${GEN_RADIUS_TOKEN}|" "${ENV_FILE}"
    sed -i "s|^WIFI_ROAM_METRICS_SCRAPE_TOKEN=.*|WIFI_ROAM_METRICS_SCRAPE_TOKEN=${GEN_METRICS_TOKEN}|" "${ENV_FILE}"
    chmod 0600 "${ENV_FILE}"
    echo "==> Generated protected ${ENV_FILE} (0600); secrets not logged."
  fi
else
  echo "==> Preserving existing ${ENV_FILE} (non-destructive)."
  bash "${REPO_ROOT}/infra/scripts/validate-env.sh" "${ENV_FILE}"
fi

if [[ "${DRY_RUN}" == "true" ]]; then
  echo "INSTALLER_DRY_RUN_OK"
  exit 0
fi

# 4. Validate generated/existing .env before touching database or containers
bash "${REPO_ROOT}/infra/scripts/validate-env.sh" "${ENV_FILE}"

# 5. Install backend & frontend production artifacts when tools are present
if command -v composer >/dev/null 2>&1; then
  (cd "${REPO_ROOT}/backend" && composer install --no-dev --optimize-autoloader --no-interaction)
fi
if command -v npm >/dev/null 2>&1; then
  (cd "${REPO_ROOT}/frontend" && npm ci --no-audit --no-fund && npm run build)
fi

# 6. Run non-destructive migrations & idempotent role seeder (NEVER migrate:fresh!)
(cd "${REPO_ROOT}/backend" && php artisan migrate --force)
(cd "${REPO_ROOT}/backend" && php artisan db:seed --class=RoleAndPermissionSeeder --force)

# 7. Protected first-time super_admin bootstrap (refuses overwrite if already initialized)
if [[ -n "${ADMIN_EMAIL}" ]]; then
  mkdir -p "${SECRETS_DIR}"
  chmod 0700 "${SECRETS_DIR}"
  PASS_OUT="${SECRETS_DIR}/initial_super_admin.pass"
  set +e
  BOOT_OUT="$(cd "${REPO_ROOT}/backend" && php artisan wifi-roam:bootstrap-admin --email="${ADMIN_EMAIL}" --password-file="${PASS_OUT}" 2>&1)"
  BOOT_RC=$?
  set -e
  if [[ ${BOOT_RC} -ne 0 ]]; then
    if [[ "${BOOT_OUT}" == *"already"* || "${BOOT_OUT}" == *"ALREADY"* ]]; then
      echo "INFO: Super admin already initialized; preserving existing credentials."
    else
      echo "ERROR: Admin bootstrap failed (exit ${BOOT_RC}): ${BOOT_OUT}" >&2
      exit "${BOOT_RC}"
    fi
  fi
fi

# 8. Cache Laravel production config/routes cleanly
(cd "${REPO_ROOT}/backend" && php artisan config:cache && php artisan route:cache)

echo "INSTALLER_OK: Verify live readiness via GET /api/v1/health/ready after starting docker-compose.prod.yml."
