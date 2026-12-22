#!/usr/bin/env bash
# Wi-Fi Roam | تجوال واي فاي
# Step 25.6 — Non-Destructive Service Health Diagnostics
# Supports:
#   --url <base_url>  : Probe live /api/v1/health/live and /api/v1/health/ready endpoints
#   --local-lab       : Verify local PHP and authenticated access to the requested MariaDB database

set -euo pipefail

BASE_URL="${WIFI_ROAM_HEALTH_URL:-http://127.0.0.1:8080}"
LOCAL_LAB="false"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_USER="${DB_USERNAME:-${DB_USER:-wifi_roam}}"
DB_PASS="${DB_PASSWORD:-${DB_PASS:-}}"
DB_NAME="${DB_DATABASE:-${DB_NAME:-wifi_roam}}"

while [[ $# -gt 0 ]]; do
  case "$1" in
    --url) [[ $# -ge 2 && "$2" =~ ^https?://[^[:space:]]+$ ]] || { echo "ERROR: Expected HTTP(S) URL" >&2; exit 2; }; BASE_URL="$2"; shift 2 ;;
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

  MYSQL_BIN="$(command -v mariadb || command -v mysql || true)"
  [[ -n "$MYSQL_BIN" ]] || { echo "FAIL: MariaDB client not found." >&2; exit 1; }
  [[ -n "$DB_PASS" ]] || { echo "FAIL: DB_PASSWORD must be set for MariaDB healthcheck." >&2; exit 1; }
  # mysqladmin ping can return success even when the account is denied.
  result="$(MYSQL_PWD="$DB_PASS" "$MYSQL_BIN" --protocol=TCP --connect-timeout=5 \
    --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" --database="$DB_NAME" \
    --batch --skip-column-names --execute='SELECT 1' 2>/dev/null)" || {
      echo "FAIL: Authenticated MariaDB database probe failed." >&2; exit 1;
    }
  [[ "$result" == 1 ]] || { echo "FAIL: Unexpected MariaDB probe result." >&2; exit 1; }
  echo "OK: Authenticated MariaDB query succeeded."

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
