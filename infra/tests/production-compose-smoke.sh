#!/usr/bin/env bash
# Step 25.1: actual production-image startup on an isolated GitHub Linux runner only.
set -euo pipefail
umask 077
[[ "${GITHUB_ACTIONS:-}" == true && "${WR_RUN_DISPOSABLE_COMPOSE_TEST:-}" == true ]] || {
  echo 'Refusing to run outside explicitly opted-in disposable CI.' >&2; exit 1;
}
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
lab="$(mktemp -d)"
project="wr25_${GITHUB_RUN_ID}_${GITHUB_RUN_ATTEMPT}_$(openssl rand -hex 4)"
export WIFI_ROAM_APP_ENV_FILE="$lab/app.env"
export WIFI_ROAM_DB_ENV_FILE="$lab/db.env"
export RADIUS_REST_INTERNAL_TOKEN="$(openssl rand -hex 32)"
export WIFI_ROAM_RADIUS_CLIENT_SECRET="$(openssl rand -hex 32)"
export WG_BIND_IP=127.0.0.1
dbpass="$(openssl rand -hex 24)"
cp .env.example "$WIFI_ROAM_APP_ENV_FILE"
sed -i \
  -e "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" \
  -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$dbpass|" \
  -e "s|^RADIUS_REST_INTERNAL_TOKEN=.*|RADIUS_REST_INTERNAL_TOKEN=$RADIUS_REST_INTERNAL_TOKEN|" \
  -e "s|^WIFI_ROAM_RADIUS_CLIENT_SECRET=.*|WIFI_ROAM_RADIUS_CLIENT_SECRET=$WIFI_ROAM_RADIUS_CLIENT_SECRET|" \
  -e "s|^WIFI_ROAM_METRICS_SCRAPE_TOKEN=.*|WIFI_ROAM_METRICS_SCRAPE_TOKEN=$(openssl rand -hex 32)|" "$WIFI_ROAM_APP_ENV_FILE"
printf 'MARIADB_ROOT_PASSWORD=%s\nMARIADB_ROOT_HOST=localhost\nMARIADB_DATABASE=wifi_roam\nMARIADB_USER=wifi_roam_app\nMARIADB_PASSWORD=%s\n' "$(openssl rand -hex 32)" "$dbpass" > "$WIFI_ROAM_DB_ENV_FILE"
cat > "$lab/images.yaml" <<'YAML'
services:
  app:
    image: wifi-roam-php:candidate
  worker:
    image: wifi-roam-php:candidate
  queue-reports:
    image: wifi-roam-php:candidate
  scheduler:
    image: wifi-roam-php:candidate
  nginx:
    image: wifi-roam-nginx:candidate
YAML
dc() { docker compose -p "$project" -f compose.yaml -f "$lab/images.yaml" "$@"; }
source infra/scripts/migrate-with-binlog.sh
cleanup() {
  code=$?
  if (( code != 0 )); then dc ps -a || true; fi
  # Only the randomly named disposable CI project, never a production project.
  dc down -v --remove-orphans >/dev/null 2>&1 || true
  rm -rf "$lab"
  exit "$code"
}
trap cleanup EXIT
trap 'echo "PRODUCTION_COMPOSE_SMOKE_FAILED line=$LINENO" >&2' ERR
cmp compose.yaml docker-compose.prod.yml
dc config --quiet
docker compose -p "$project" -f docker-compose.prod.yml -f "$lab/images.yaml" config --quiet
dc up -d --wait --wait-timeout 120 mariadb
wr_migrate_with_binlog dc run --rm --no-deps app php artisan migrate --force
[[ "$(wr_trigger_ddl_policy)" == CLOSED ]]
[[ "$(wr_db_root_sql "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='wifi_roam' AND TRIGGER_NAME IN ('trg_statement_archives_no_update','trg_statement_archives_no_delete');")" == 2 ]]
dc run --rm --no-deps app php artisan db:seed --class=RoleAndPermissionSeeder --force
dc up -d --no-build --wait --wait-timeout 180
bash healthcheck.sh
curl -fsS --max-time 10 http://127.0.0.1:8080/ | grep -q '<div id="app"'
for service in mariadb app worker queue-reports scheduler nginx freeradius; do
  dc ps --status running --services | grep -Fxq "$service"
done
if dc ps --status running --services | grep -Fxq valkey; then
  echo 'Optional Valkey started unexpectedly.' >&2; exit 1
fi
dc exec -T app php artisan migrate --force
dc exec -T app sh -c 'command -v radclient >/dev/null'
bash healthcheck.sh
# One browser suite against the very same disposable production-image stack.
dc exec -T -e WR_RUN_DISPOSABLE_COMPOSE_TEST=true -e GITHUB_ACTIONS=true app php < infra/tests/real-browser-ci-fixtures.php > "$lab/browser-fixtures.json"
export PLAYWRIGHT_CHROMIUM_PATH="$(command -v google-chrome || command -v chromium)"
export E2E_BASE_URL=http://127.0.0.1:8080
export E2E_ARTIFACTS_DIR="$lab/browser-artifacts"
# Export fixture variables only to the test child; never echo JSON or secrets.
python3 - "$lab/browser-fixtures.json" <<'BROWSER'
import json, os, subprocess, sys
with open(sys.argv[1], encoding="utf-8") as f:
    fixtures = json.load(f)
env = dict(os.environ, **fixtures)
subprocess.run(["bash", "infra/scripts/run-real-browser-e2e.sh"], env=env, check=True)
BROWSER
# Execute the existing post-load read-only verifier against the actual migrated
# MariaDB schema and purchased fictional voucher, not a mocked SQL schema.
# Use the container's client and restricted application DB identity. No new
# service, host port, credentials in argv, or production network access.
cat > "$lab/mariadb" <<'CLIENT'
#!/usr/bin/env bash
set -euo pipefail
exec docker exec -i "$WR_VERIFY_DB_CONTAINER" sh -c 'export MYSQL_PWD="$MARIADB_PASSWORD"; exec mariadb "$@"' sh "$@"
CLIENT
chmod 700 "$lab/mariadb"
WR_VERIFY_DB_CONTAINER="$(dc ps -q mariadb)" PATH="$lab:$PATH" \
  python3 infra/loadtest/verify_post_load_invariants.py --host 127.0.0.1 --user wifi_roam_app --db wifi_roam
echo 'PRODUCTION_COMPOSE_SMOKE_PASS (disposable CI; no VPS/device/provider qualification)'
