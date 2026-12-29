#!/usr/bin/env bash
# Step 25.3: actual installation, guarded repeat and interrupted recoverable setup.
set -Eeuo pipefail
umask 077
[[ "${GITHUB_ACTIONS:-}" == true && "${WR_RUN_DISPOSABLE_INSTALLER_TEST:-}" == true ]] || {
  echo 'Refusing to run outside explicitly opted-in disposable CI.' >&2; exit 1;
}
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
lab="$(mktemp -d)"
project=""
listener=""
cleanup_project() {
  if [[ -n "$listener" ]]; then kill "$listener" 2>/dev/null || true; wait "$listener" 2>/dev/null || true; listener=""; fi
  if [[ -n "$project" && -f "$WIFI_ROAM_APP_ENV_FILE" && -f "$WIFI_ROAM_DB_ENV_FILE" ]]; then
    dc down -v --remove-orphans >/dev/null 2>&1 || true
  fi
}
cleanup() { rc=$?; cleanup_project; rm -rf "$lab"; exit "$rc"; }
trap cleanup EXIT
trap 'printf "INSTALLER_TEST_FAILED line=%s\n" "$LINENO" >&2' ERR
email=installer@wifi-roam.test
username=Installer.Admin
dc() { docker compose -p "$project" --env-file "$WIFI_ROAM_APP_ENV_FILE" -f compose.yaml "$@"; }
setup_project() {
  project="wrinst_${GITHUB_RUN_ID}_${GITHUB_RUN_ATTEMPT}_$(openssl rand -hex 4)"
  export WIFI_ROAM_COMPOSE_PROJECT="$project"
  export WIFI_ROAM_SECRETS_DIR="$lab/$project"
  mkdir "$WIFI_ROAM_SECRETS_DIR"
  export WIFI_ROAM_APP_ENV_FILE="$WIFI_ROAM_SECRETS_DIR/app.env"
  export WIFI_ROAM_DB_ENV_FILE="$WIFI_ROAM_SECRETS_DIR/mariadb.env"
  pass="$WIFI_ROAM_SECRETS_DIR/initial_super_admin.pass"
}
run_install() { bash install.sh --admin-email="$email" --admin-username="$username" "$@"; }
assert_no_leak() {
  [[ -f "$pass" && "$(stat -c '%a' "$pass")" == 600 ]] || { echo "Expected protected credential file missing or invalid."; exit 1; }
  if grep -Fq -f "$pass" "$1"; then echo 'Credential printed by installer.' >&2; exit 1; fi
}
setup_project
run_install --dry-run
[[ ! -e "$WIFI_ROAM_APP_ENV_FILE" && ! -e "$WIFI_ROAM_DB_ENV_FILE" ]]
existing="$(docker volume create --label "com.docker.compose.project=$project" "${project}_mariadb_prod_data")"
if run_install > "$lab/refuse.log" 2>&1; then echo 'Existing volume unexpectedly accepted.' >&2; exit 1; fi
grep -q 'Existing project/volume' "$lab/refuse.log"
docker volume inspect "$existing" >/dev/null
[[ ! -e "$WIFI_ROAM_APP_ENV_FILE" && ! -e "$WIFI_ROAM_DB_ENV_FILE" ]]
docker volume rm "$existing" >/dev/null
run_install > "$lab/clean.log" 2>&1 || { echo 'Clean installation failed:'; grep -E "^INSTALLER_FAILED" "$lab/clean.log" || true; exit 1; }
grep -q '^INSTALLER_OK' "$lab/clean.log"
# The installer must bind the normalized username to the same existing account.
dc exec -T app php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$user = App\Models\User::where("username", "installer.admin")->where("email", "installer@wifi-roam.test")->first();
exit($user && in_array("super_admin", $user->roleSlugs(), true) ? 0 : 1);
'
assert_no_leak "$lab/clean.log"
before="$(sha256sum "$WIFI_ROAM_APP_ENV_FILE" "$WIFI_ROAM_DB_ENV_FILE" "$pass")"
if run_install --admin-username=changed.admin > "$lab/refuse-identity.log" 2>&1; then echo 'Changed administrator identity unexpectedly accepted.' >&2; exit 1; fi
grep -q 'Existing installation identity differs' "$lab/refuse-identity.log"
run_install > "$lab/repeat.log" 2>&1
grep -q '^INSTALLER_ALREADY_RUNNING' "$lab/repeat.log"
[[ "$before" == "$(sha256sum "$WIFI_ROAM_APP_ENV_FILE" "$WIFI_ROAM_DB_ENV_FILE" "$pass")" ]]
assert_no_leak "$lab/repeat.log"
dc exec -T app test ! -e /var/www/html/storage/app/initial_super_admin.pass
cleanup_project
echo 'INSTALLER_CLEAN_AND_REPEAT_PASS'
setup_project
# Occupy the actual HTTP port; Compose must fail rather than declare success.
python3 -m http.server 8080 --bind 127.0.0.1 > "$lab/listener.log" 2>&1 &
listener=$!
for attempt in {1..20}; do
  if curl -fsS --max-time 2 http://127.0.0.1:8080/ >/dev/null 2>&1; then break; fi
  sleep 1
done
kill -0 "$listener"
curl -fsS --max-time 2 http://127.0.0.1:8080/ >/dev/null
if run_install > "$lab/interrupted.log" 2>&1; then echo 'Port collision unexpectedly accepted.' >&2; exit 1; fi
grep -E '^INSTALLER_FAILED' "$lab/interrupted.log" || true
grep -q 'INSTALLER_FAILED \[services\]' "$lab/interrupted.log" || { echo 'Expected explicit service failure diagnostic not found.'; exit 1; }
assert_no_leak "$lab/interrupted.log"
echo "INSTALLER_PORT_COLLISION_REJECTED"
before="$(sha256sum "$WIFI_ROAM_APP_ENV_FILE" "$WIFI_ROAM_DB_ENV_FILE" "$pass")"
kill "$listener"; wait "$listener" 2>/dev/null || true; listener=""
if run_install > "$lab/refuse-resume.log" 2>&1; then echo 'Incomplete state silently accepted.' >&2; exit 1; fi
grep -q 'Interrupted initialization' "$lab/refuse-resume.log"
run_install --resume > "$lab/resume.log" 2>&1 || { echo 'Resume failed:'; grep -E "^INSTALLER_FAILED" "$lab/resume.log" || true; exit 1; }
grep -q '^INSTALLER_OK' "$lab/resume.log"
[[ "$before" == "$(sha256sum "$WIFI_ROAM_APP_ENV_FILE" "$WIFI_ROAM_DB_ENV_FILE" "$pass")" ]]
assert_no_leak "$lab/resume.log"
echo 'INSTALLER_INTERRUPTED_RESUME_PASS (actual disposable Compose; no external qualification)'
