#!/usr/bin/env bash
set -euo pipefail

# Wi-Fi Roam | تجوال واي فاي — Production Environment Validator (Steps 25.2, 26.7)
# Validates required secrets, flags, and file permissions without printing any secret value.

ENV_FILE="${1:-/var/www/wifi-roam/backend/.env}"

if [[ ! -f "${ENV_FILE}" || -L "${ENV_FILE}" ]]; then
  echo "ENV_INVALID: Regular non-symlink file not found: ${ENV_FILE}" >&2
  exit 1
fi

# Restrict secret files to owner read/write, with optional group read only.
# Reject duplicate assignments instead of disagreeing with dotenv/Compose.
python3 - "${ENV_FILE}" <<'PY'
import os, re, stat, sys
path = sys.argv[1]
st = os.lstat(path)
if not stat.S_ISREG(st.st_mode) or stat.S_IMODE(st.st_mode) not in (0o600, 0o640):
    raise SystemExit("ENV_INVALID: Environment file must be a regular file with mode 0600 or 0640.")
seen = set()
with open(path, encoding="utf-8") as stream:
    for line in stream:
        match = re.match(r"^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=", line)
        if match is None:
            continue
        key = match.group(1)
        if key in seen:
            raise SystemExit(f"ENV_INVALID: Duplicate assignment for {key}.")
        seen.add(key)
        if not line.startswith(key + "="):
            raise SystemExit(f"ENV_INVALID: Noncanonical assignment syntax for {key}.")
PY

get_val() {
  local key="$1"
  grep -E "^${key}=" "${ENV_FILE}" | tail -n 1 | cut -d'=' -f2- | sed 's/^"//; s/"$//' || true
}

ERRORS=0
check_required() {
  local key="$1"
  local min_len="${2:-1}"
  local val
  val="$(get_val "${key}")"
  if [[ -z "${val}" || ${#val} -lt ${min_len} ]]; then
    echo "ENV_INVALID: ${key} is missing or shorter than ${min_len} characters." >&2
    ERRORS=$((ERRORS + 1))
  elif echo "${val}" | grep -iqE "change_me|placeholder|example_secret|password123"; then
    echo "ENV_INVALID: ${key} contains an unsafe placeholder value." >&2
    ERRORS=$((ERRORS + 1))
  fi
}

check_required "APP_KEY" 32
check_required "DB_DATABASE" 1
check_required "DB_USERNAME" 1
check_required "DB_PASSWORD" 12
check_required "RADIUS_REST_INTERNAL_TOKEN" 24
check_required "WIFI_ROAM_METRICS_SCRAPE_TOKEN" 24

# This validator is for protected production configuration, not the
# development dotenv. Require exact safe values rather than accepting truthy
# variants, absent switches, or misspelled settings.
check_exact() {
  local key="$1" expected="$2"
  if [[ "$(get_val "$key")" != "$expected" ]]; then
    echo "ENV_INVALID: ${key} does not match the required production policy." >&2
    ERRORS=$((ERRORS + 1))
  fi
}

check_exact APP_ENV production
check_exact APP_DEBUG false
check_exact DB_CONNECTION mariadb
check_exact WIFI_ROAM_ENFORCE_PRIVILEGED_MFA true
check_exact WIFI_ROAM_REQUIRE_LEDGER_BACKED_FUNDING true
check_exact WIFI_ROAM_RADIUS_REQUIRE_NAS_SOURCE_IP true
check_exact WIFI_ROAM_INTERIM_UPDATE_SECONDS 300
check_exact WIFI_ROAM_UPDATER_REQUIRE_DISK_ARTIFACT true
check_exact BACKUP_REQUIRE_BINLOG_COORDINATES true

check_bool() {
  local key="$1"
  local val
  val="$(get_val "${key}")"
  if [[ "${val}" != "true" && "${val}" != "false" ]]; then
    echo "ENV_INVALID: ${key} must be explicitly set to true or false." >&2
    ERRORS=$((ERRORS + 1))
  fi
}

# R-004 / GAP-002: Staged identity rollout flags must be explicitly declared.
# Enabling identity readiness in production fails closed unless encrypted SMTP is configured.
check_bool WIFI_ROAM_REQUIRE_USERNAME_TRANSITION
check_bool WIFI_ROAM_REQUIRE_IDENTITY_READINESS

if [[ "$(get_val WIFI_ROAM_REQUIRE_IDENTITY_READINESS)" == "true" ]]; then
  if [[ "$(get_val MAIL_MAILER)" != "smtp" ]]; then
    echo "ENV_INVALID: WIFI_ROAM_REQUIRE_IDENTITY_READINESS=true requires MAIL_MAILER=smtp." >&2
    ERRORS=$((ERRORS + 1))
  fi
  if [[ "$(get_val MAIL_SCHEME)" != "smtps" ]]; then
    echo "ENV_INVALID: WIFI_ROAM_REQUIRE_IDENTITY_READINESS=true requires MAIL_SCHEME=smtps." >&2
    ERRORS=$((ERRORS + 1))
  fi
  check_required "MAIL_HOST" 3
  check_required "MAIL_FROM_ADDRESS" 5
fi

if (( ERRORS > 0 )); then
  echo "ENV_VALIDATION_FAILED errors=${ERRORS}" >&2
  exit 1
fi

echo "ENV_VALIDATION_OK file=${ENV_FILE}"
