#!/usr/bin/env bash
set -euo pipefail

# Wi-Fi Roam | تجوال واي فاي — Production Environment Validator (Phase 25.2)
# Validates required secrets and flags without printing any secret value.

ENV_FILE="${1:-/var/www/wifi-roam/backend/.env}"

if [[ ! -f "${ENV_FILE}" ]]; then
  echo "ENV_INVALID: File not found: ${ENV_FILE}" >&2
  exit 1
fi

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

APP_ENV_VAL="$(get_val "APP_ENV")"
APP_DEBUG_VAL="$(get_val "APP_DEBUG")"
if [[ "${APP_ENV_VAL}" == "production" && "${APP_DEBUG_VAL}" == "true" ]]; then
  echo "ENV_INVALID: APP_DEBUG cannot be true when APP_ENV=production." >&2
  ERRORS=$((ERRORS + 1))
fi

DB_CONN_VAL="$(get_val "DB_CONNECTION")"
if [[ "${APP_ENV_VAL}" == "production" && "${DB_CONN_VAL}" != "mariadb" ]]; then
  echo "ENV_INVALID: DB_CONNECTION must be mariadb in production (found '${DB_CONN_VAL}')." >&2
  ERRORS=$((ERRORS + 1))
fi

if (( ERRORS > 0 )); then
  echo "ENV_VALIDATION_FAILED errors=${ERRORS}" >&2
  exit 1
fi

echo "ENV_VALIDATION_OK file=${ENV_FILE}"
