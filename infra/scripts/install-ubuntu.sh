#!/usr/bin/env bash
# Steps 25.2/25.3: Docker-native, fail-closed first installation.
set -Eeuo pipefail
umask 077
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
cd "$ROOT"
SECRETS_DIR="${WIFI_ROAM_SECRETS_DIR:-/etc/wifi-roam}"
APP_ENV_FILE="${WIFI_ROAM_APP_ENV_FILE:-$SECRETS_DIR/app.env}"
DB_ENV_FILE="${WIFI_ROAM_DB_ENV_FILE:-$SECRETS_DIR/mariadb.env}"
BACKUP_KEY_FILE="${WIFI_ROAM_BACKUP_KEY_FILE:-$SECRETS_DIR/backup.key}"
PROJECT="${WIFI_ROAM_COMPOSE_PROJECT:-wifi-roam}"
ADMIN_EMAIL=""
ADMIN_USERNAME=""
DRY=false
RESUME=false
STAGE=preflight
fail() { printf 'INSTALLER_FAILED [%s]: %s\n' "$STAGE" "$1" >&2; exit 1; }
trap 'code=$?; printf "INSTALLER_FAILED [%s]: exit %s; existing state preserved.\n" "$STAGE" "$code" >&2; exit "$code"' ERR
for arg in "$@"; do
  case "$arg" in
    --dry-run) DRY=true ;;
    --resume) RESUME=true ;;
    --admin-email=*) ADMIN_EMAIL="${arg#*=}" ;;
    --admin-username=*) ADMIN_USERNAME="${arg#*=}" ;;
    --env-file=*) APP_ENV_FILE="${arg#*=}" ;;
    *) fail 'Unknown argument.' ;;
  esac
done
[[ "$PROJECT" =~ ^[a-z0-9][a-z0-9_-]{0,63}$ ]] || fail 'Invalid Compose project name.'
for path in "$SECRETS_DIR" "$APP_ENV_FILE" "$DB_ENV_FILE" "$BACKUP_KEY_FILE"; do
  [[ "$path" == /* && "$path" != *$'\n'* ]] || fail 'Protected paths must be absolute.'
  [[ ! -L "$path" ]] || fail 'Symbolic link is not allowed for protected paths.'
done
[[ "$APP_ENV_FILE" != "$DB_ENV_FILE" ]] || fail 'Distinct application and database files required.'
for cmd in docker openssl curl flock sha256sum stat awk; do
  command -v "$cmd" >/dev/null || fail "Missing required command: $cmd."
done
. /etc/os-release
[[ "$ID" == ubuntu && ( "$VERSION_ID" == 22.04 || "$VERSION_ID" == 24.04 ) ]] || fail 'Supported hosts: Ubuntu 22.04/24.04.'
[[ "$(uname -m)" == x86_64 ]] || fail 'Unsupported CPU architecture.'
(( $(nproc) >= 2 )) || fail 'At least 2 CPUs required.'
(( $(awk '/MemTotal/ {printf "%d", $2/1024}' /proc/meminfo) >= 1900 )) || fail 'At least 2 GB RAM required.'
(( $(df -m "$ROOT" | awk 'NR==2 {print $4}') >= 4096 )) || fail 'At least 4 GB free disk required.'
docker compose version >/dev/null
docker info >/dev/null 2>&1 || fail 'Docker Engine unavailable.'
# Do not operate a remote Docker endpoint with local secret paths.
endpoint="$(docker context inspect --format '{{.Endpoints.docker.Host}}')"
[[ "$endpoint" == unix://* && "${DOCKER_HOST:-$endpoint}" == unix://* ]] || fail 'Local Unix-socket Docker Engine required.'
cmp compose.yaml docker-compose.prod.yml
for f in infra/freeradius/prod/clients.conf infra/freeradius/prod/mods-enabled/rest infra/freeradius/prod/sites-enabled/wifi-roam; do
  [[ -f "$f" ]] || fail "Missing required configuration: $f."
done
# Prevent ambient shell variables from overriding the protected Compose file.
unset RADIUS_REST_INTERNAL_TOKEN WIFI_ROAM_RADIUS_CLIENT_SECRET WIFI_ROAM_WG_SUBNET WG_BIND_IP COMPOSE_PROFILES
export WIFI_ROAM_APP_ENV_FILE="$APP_ENV_FILE" WIFI_ROAM_DB_ENV_FILE="$DB_ENV_FILE" WIFI_ROAM_BACKUP_KEY_FILE="$BACKUP_KEY_FILE"
dc() { docker compose -p "$PROJECT" --env-file "$APP_ENV_FILE" -f compose.yaml "$@"; }
# shellcheck source=infra/scripts/migrate-with-binlog.sh
source "$ROOT/infra/scripts/migrate-with-binlog.sh"
get_val() { grep -E "^$1=" "$2" | tail -1 | cut -d= -f2- | sed 's/^"//; s/"$//' || true; }
protected_file() { [[ -f "$1" && ! -L "$1" && "$(stat -c '%a:%u' "$1")" == "600:$(id -u)" ]]; }
protected_dir() { [[ -d "$1" && ! -L "$1" && "$(stat -c '%a:%u' "$1")" == "700:$(id -u)" ]]; }
verify_files() {
  protected_file "$APP_ENV_FILE" && protected_file "$DB_ENV_FILE" || fail 'Both environment files must be owned regular 0600 files.'
  for f in "$APP_ENV_FILE" "$DB_ENV_FILE"; do
    protected_dir "$(dirname "$f")" || fail 'Environment files require an owned 0700 directory.'
  done
  bash "$ROOT/infra/scripts/validate-env.sh" "$APP_ENV_FILE"
  [[ "$(get_val APP_KEY "$APP_ENV_FILE")" =~ ^base64:[A-Za-z0-9+/]{43}=$ &&
     "$(get_val DB_HOST "$APP_ENV_FILE")" == mariadb &&
     "$(get_val DB_PORT "$APP_ENV_FILE")" == 3306 &&
     "$(get_val APP_ENV "$APP_ENV_FILE")" == production &&
     "$(get_val APP_DEBUG "$APP_ENV_FILE")" == false &&
     "$(get_val DB_DATABASE "$APP_ENV_FILE")" == wifi_roam &&
     "$(get_val DB_USERNAME "$APP_ENV_FILE")" == wifi_roam_app &&
     "$(get_val DB_DATABASE "$APP_ENV_FILE")" == "$(get_val MARIADB_DATABASE "$DB_ENV_FILE")" &&
     "$(get_val DB_USERNAME "$APP_ENV_FILE")" == "$(get_val MARIADB_USER "$DB_ENV_FILE")" &&
     "$(get_val DB_PASSWORD "$APP_ENV_FILE")" == "$(get_val MARIADB_PASSWORD "$DB_ENV_FILE")" &&
     "$(get_val MARIADB_ROOT_HOST "$DB_ENV_FILE")" == localhost &&
     "$(get_val DB_BACKUP_USERNAME "$APP_ENV_FILE")" == wifi_roam_backup &&
     "$(get_val DB_BACKUP_PASSWORD "$APP_ENV_FILE")" =~ ^[A-Fa-f0-9]{48,}$ &&
     "$(get_val DB_BACKUP_PASSWORD "$APP_ENV_FILE")" != "$(get_val DB_PASSWORD "$APP_ENV_FILE")" &&
     "$(get_val BACKUP_REQUIRE_BINLOG_COORDINATES "$APP_ENV_FILE")" == true &&
     "$(get_val MARIADB_ROOT_PASSWORD "$DB_ENV_FILE")" =~ ^[A-Fa-f0-9]{48,}$ &&
     "$(get_val WIFI_ROAM_RADIUS_CLIENT_SECRET "$APP_ENV_FILE")" =~ ^[A-Fa-f0-9]{48,}$ ]] || fail 'Invalid or mismatched application/database configuration.'
  dc config --quiet >/dev/null 2>&1 || fail 'Compose environment validation failed.'
}
resources_exist() {
  [[ -n "$(docker ps -aq --filter "label=com.docker.compose.project=$PROJECT")" ||
     -n "$(docker volume ls -q --filter "label=com.docker.compose.project=$PROJECT")" ||
     -n "$(docker network ls -q --filter "label=com.docker.compose.project=$PROJECT")" ]] ||
     docker volume inspect "${PROJECT}_mariadb_prod_data" >/dev/null 2>&1
}
marker="$SECRETS_DIR/install.state"
host_pass="$SECRETS_DIR/initial_super_admin.pass"
container_pass=/var/www/html/storage/app/initial_super_admin.pass
if [[ "$DRY" == true ]]; then
  if [[ -e "$APP_ENV_FILE" || -e "$DB_ENV_FILE" ]]; then verify_files; fi
  if resources_exist && [[ ! -f "$marker" ]]; then fail 'Existing project without installer state; use recovery/upgrade, not clean install.'; fi
  echo 'INSTALLER_DRY_RUN_OK (preflight only; no installation or service health claimed)'
  exit 0
fi
[[ "$ADMIN_EMAIL" =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ && ${#ADMIN_EMAIL} -le 254 ]] || fail 'Valid initial administrator email required.'
[[ "$ADMIN_USERNAME" =~ ^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$ ]] || fail 'Valid initial administrator username required (3-64 ASCII characters).'
ADMIN_USERNAME="${ADMIN_USERNAME,,}"
mkdir -p "$SECRETS_DIR"
protected_dir "$SECRETS_DIR" || fail 'Secrets directory must be owned and mode 0700.'
[[ ! -L "$SECRETS_DIR/install.lock" ]] || fail 'Invalid lock path.'
exec 9>"$SECRETS_DIR/install.lock"
flock -n 9 || fail 'Another installer is running.'
[[ ! -L "$marker" && ! -L "$host_pass" ]] || fail 'Invalid installer state path.'
STAGE=configuration
if [[ ! -e "$marker" ]]; then
  resources_exist && fail 'Existing project/volume: clean initialization prohibited.'
  [[ ! -e "$host_pass" ]] || fail 'Existing first-admin credential; recovery required.'
fi
if [[ ! -e "$APP_ENV_FILE" && ! -e "$DB_ENV_FILE" ]]; then
  [[ ! -e "$marker" ]] || fail 'Missing existing configuration; restore protected files.'
  protected_dir "$(dirname "$APP_ENV_FILE")" && protected_dir "$(dirname "$DB_ENV_FILE")" || fail 'Create owned 0700 configuration directories first.'
  app_tmp="$(mktemp "$(dirname "$APP_ENV_FILE")/.wr-app-XXXXXX")"
  db_tmp="$(mktemp "$(dirname "$DB_ENV_FILE")/.wr-db-XXXXXX")"
  trap 'rm -f "$app_tmp" "$db_tmp"' EXIT
  pass="$(openssl rand -hex 24)"
  dump_pass="$(openssl rand -hex 32)"
  app_key="$(openssl rand -base64 32)"
  radius_token="$(openssl rand -hex 32)"
  radius_secret="$(openssl rand -hex 32)"
  metrics_token="$(openssl rand -hex 32)"
  while IFS= read -r line || [[ -n "$line" ]]; do
    case "$line" in
      APP_KEY=*) printf 'APP_KEY=base64:%s\n' "$app_key" ;;
      DB_PASSWORD=*) printf 'DB_PASSWORD=%s\n' "$pass" ;;
      DB_BACKUP_PASSWORD=*) printf 'DB_BACKUP_PASSWORD=%s\n' "$dump_pass" ;;
      RADIUS_REST_INTERNAL_TOKEN=*) printf 'RADIUS_REST_INTERNAL_TOKEN=%s\n' "$radius_token" ;;
      WIFI_ROAM_RADIUS_CLIENT_SECRET=*) printf 'WIFI_ROAM_RADIUS_CLIENT_SECRET=%s\n' "$radius_secret" ;;
      WIFI_ROAM_METRICS_SCRAPE_TOKEN=*) printf 'WIFI_ROAM_METRICS_SCRAPE_TOKEN=%s\n' "$metrics_token" ;;
      *) printf '%s\n' "$line" ;;
    esac
  done < .env.example > "$app_tmp"
  printf 'MARIADB_ROOT_PASSWORD=%s\nMARIADB_ROOT_HOST=localhost\nMARIADB_DATABASE=wifi_roam\nMARIADB_USER=wifi_roam_app\nMARIADB_PASSWORD=%s\n' "$(openssl rand -hex 32)" "$pass" > "$db_tmp"
  ln "$app_tmp" "$APP_ENV_FILE"
  ln "$db_tmp" "$DB_ENV_FILE"
  if [[ ! -e "$BACKUP_KEY_FILE" ]]; then
    protected_dir "$(dirname "$BACKUP_KEY_FILE")" || fail 'Create owned 0700 backup key directory first.'
    key_tmp="$(mktemp "$(dirname "$BACKUP_KEY_FILE")/.wr-backup-key-XXXXXX")"
    openssl rand -hex 32 > "$key_tmp"
    if [[ "$(id -u)" -eq 0 ]]; then
      chown 0:33 "$key_tmp" && chmod 0640 "$key_tmp"
    else
      chmod 0600 "$key_tmp"
    fi
    ln "$key_tmp" "$BACKUP_KEY_FILE"
    rm -f "$key_tmp"
  fi
  unset pass dump_pass app_key radius_token radius_secret metrics_token
fi
verify_files
# Bind partial installation to its exact project, source files, administrator and secret pair.
identity="$( {
  printf '%s\n' "$PROJECT" "$ROOT" "${ADMIN_EMAIL,,}" "$ADMIN_USERNAME"
  sha256sum "$APP_ENV_FILE" "$DB_ENV_FILE" compose.yaml Dockerfile infra/scripts/install-ubuntu.sh infra/scripts/migrate-with-binlog.sh backend/composer.lock frontend/package-lock.json
  find backend/app backend/config backend/database backend/routes frontend/src infra/docker infra/freeradius/prod -type f -print0 | sort -z | xargs -0 sha256sum
} | sha256sum | cut -d' ' -f1)"
write_state() {
  local tmp
  tmp="$(mktemp "$SECRETS_DIR/.state-XXXXXX")"
  printf '%s\n%s\n' "$identity" "$1" > "$tmp"
  mv -f "$tmp" "$marker"
}
verify_health() {
  local running
  running="$(dc ps --status running --services)"
  [[ "$(wr_trigger_ddl_policy)" == CLOSED ]] || fail 'Migration privilege window remains open.'
  for service in mariadb app worker queue-reports scheduler nginx freeradius; do
    grep -Fxq "$service" <<< "$running" || fail "Service not running: $service."
  done
  bash "$ROOT/healthcheck.sh" --url http://127.0.0.1:8080
  curl -fsS --max-time 10 http://127.0.0.1:8080/ | grep -q '<div id="app"'
}
if [[ -e "$marker" ]]; then
  protected_file "$marker" || fail 'Invalid protected installer state.'
  [[ "$(sed -n '1p' "$marker")" == "$identity" ]] || fail 'Existing installation identity differs; use reviewed update/recovery.'
  case "$(sed -n '2p' "$marker")" in
    complete)
      STAGE=health
      verify_health
      echo 'INSTALLER_ALREADY_RUNNING (no migration or credential change)'
      exit 0 ;;
    initializing) [[ "$RESUME" == true ]] || fail 'Interrupted initialization; inspect state then use --resume with the same inputs.' ;;
    *) fail 'Unknown installation state.' ;;
  esac
else
  [[ "$RESUME" == false ]] || fail 'No interrupted installation to resume.'
  write_state initializing
fi
# An incomplete installer must not migrate a publicly started stack. If the last
# attempt got as far as service startup, only verify credential and health below.
STAGE=deployment
running="$(dc ps --status running --services)"
if ! grep -Eq '^(nginx|freeradius|worker|scheduler|queue-reports)$' <<< "$running"; then
  dc up -d --no-recreate --wait --wait-timeout 120 mariadb
  # The protected database root is used only over its local socket during
  # installer initialization. Neither the root password nor privileges are
  # exposed to the application. The named dump identity is distinct from DB_USER.
  dump_pass="$(get_val DB_BACKUP_PASSWORD "$APP_ENV_FILE")"
  [[ "$dump_pass" =~ ^[A-Fa-f0-9]{48,}$ ]] || fail 'Invalid scoped dump credential.'
  {
    printf "CREATE USER IF NOT EXISTS 'wifi_roam_backup'@'%%' IDENTIFIED BY '%s';\n" "$dump_pass"
    printf "%s\n" \
      "GRANT SELECT, SHOW VIEW, TRIGGER, EVENT, LOCK TABLES ON wifi_roam.* TO 'wifi_roam_backup'@'%';" \
      "GRANT RELOAD, BINLOG MONITOR ON *.* TO 'wifi_roam_backup'@'%';" \
      "GRANT SELECT ON mysql.proc TO 'wifi_roam_backup'@'%';"
  } | dc exec -T mariadb sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb --protocol=socket --user=root' >/dev/null 2>&1 || fail 'Scoped backup database identity provisioning failed.'
  unset dump_pass
  dc build app nginx worker queue-reports scheduler
  wr_migrate_with_binlog dc run --rm --no-deps app php artisan migrate --force
  dc run --rm --no-deps app php artisan db:seed --class=RoleAndPermissionSeeder --force
  dc up -d --no-build --no-recreate --wait --wait-timeout 120 app
fi
STAGE=administrator
# Never ignore bootstrap errors. Recover only the credential from our own incomplete installation.
if [[ ! -e "$host_pass" ]]; then
  if ! dc exec -T app test -f "$container_pass"; then
    dc exec -T app php artisan wifi-roam:bootstrap-admin --email="$ADMIN_EMAIL" --username="$ADMIN_USERNAME" --password-file="$container_pass" >/dev/null || fail 'Protected administrator bootstrap failed; inspect installation before resume.'
  fi
  tmp="$(mktemp "$SECRETS_DIR/.wr-admin-XXXXXX")"
  dc cp "app:$container_pass" "$tmp"
  chmod 600 "$tmp"
  ln "$tmp" "$host_pass"
  rm -f "$tmp"
fi
protected_file "$host_pass" || fail 'Protected administrator credential is missing or invalid.'
# Verify actual administrator role and hash using stdin; no credentials in argv or logs.
dc exec -T app php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$user = App\Models\User::where("username", $argv[2])->where("email", strtolower($argv[1]))->first();
$valid = $user && $user->status === "ACTIVE" && in_array("super_admin", $user->roleSlugs(), true)
    && Illuminate\Support\Facades\Hash::check(rtrim(stream_get_contents(STDIN), "\r\n"), $user->password);
exit($valid ? 0 : 1);
' "$ADMIN_EMAIL" "$ADMIN_USERNAME" < "$host_pass" >/dev/null || fail 'Administrator credential could not be verified; recovery required.'
dc exec -T app rm -f "$container_pass"
STAGE=services
dc up -d --no-build --no-recreate --wait --wait-timeout 180 || fail 'Service startup failed; preserve state, inspect the Compose failure, then resume.'
verify_health
write_state complete
echo 'INSTALLER_OK (isolated application readiness; backup/provider/network field qualification separate)'
