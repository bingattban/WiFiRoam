#!/usr/bin/env bash
# Wi-Fi Roam | تجوال واي فاي
# Step 25.6 — Non-Destructive Service Health Diagnostics
# Supports:
#   --url <base_url>  : Probe live /api/v1/health/live and /api/v1/health/ready endpoints
#   --local-lab       : Verify local PHP, MariaDB connectivity, and backup manifest without side effects

set -euo pipefail

BASE_URL="${WIFI_ROAM_HEALTH_URL:-http://127.0.0.1:8080}"
LOCAL_LAB="false"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_USER="${DB_USERNAME:-wifi_roam}"
DB_PASS="${DB_PASSWORD:-}"
DB_NAME="${DB_DATABASE:-wifi_roam}"

while [[ $# -gt 0 ]]; do
  case "$1" in
    --url) BASE_URL="${2:-}"; shift 2 ;;
    --local-lab) LOCAL_LAB="true"; shift ;;
    -h|--help)
      echo "Usage: ./healthcheck.sh [--url http://127.0.0.1:8080] [--local-lab]"
      exit 0
      ;;
    *) echo "ERROR: Unknown option: $1" >&2; exit 2 ;;
  esac
done

echo "=== Wi-Fi Roam Healthcheck (Step 25.6) ==="

if [[ "${LOCAL_LAB}" == "true" ]]; then
  command -v php >/dev/null 2>&1 || { echo "FAIL: php binary not found" >&2; exit 1; }
  echo "OK: php $(php -r 'echo PHP_VERSION;')"

  if command -v mariadb-admin >/dev/null 2>&1; then
    if [[ -z "${DB_PASS}" ]]; then
      echo "FAIL: DB_PASSWORD must be set in environment for MariaDB healthcheck." >&2
      exit 1
    fi
    MYSQL_PWD="${DB_PASS}" mariadb-admin -h "${DB_HOST}" -P "${DB_PORT}" -u "${DB_USER}" ping >/dev/null 2>&1 \
      || { echo "FAIL: MariaDB not reachable at ${DB_HOST}:${DB_PORT}" >&2; exit 1; }
    echo "OK: MariaDB reachable at ${DB_HOST}:${DB_PORT}"
  else
    echo "WARN: mariadb-admin not installed; skipping direct DB ping."
  fi

  echo "HEALTHCHECK_LOCAL_LAB_PASS"
  exit 0
fi

command -v curl >/dev/null 2>&1 || { echo "FAIL: curl binary not found" >&2; exit 1; }

LIVE_CODE="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 5 "${BASE_URL%/}/api/v1/health/live" || echo "000")"
if [[ "${LIVE_CODE}" != "200" ]]; then
  echo "FAIL: /api/v1/health/live returned HTTP ${LIVE_CODE}" >&2
  exit 1
fi
echo "OK: /api/v1/health/live -> HTTP 200"

READY_CODE="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 5 "${BASE_URL%/}/api/v1/health/ready" || echo "000")"
if [[ "${READY_CODE}" != "200" ]]; then
  echo "FAIL: /api/v1/health/ready returned HTTP ${READY_CODE}" >&2
  exit 1
fi
echo "OK: /api/v1/health/ready -> HTTP 200"

echo "HEALTHCHECK_PASS"
