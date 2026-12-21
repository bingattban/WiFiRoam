#!/usr/bin/env bash
set -euo pipefail

# This test is deliberately restricted to the disposable CI MariaDB service.
# The two randomly named databases are owned only by this test.
[[ "${GITHUB_ACTIONS:-}" == 'true' && "${WR_RUN_DISPOSABLE_RESTORE_TEST:-}" == 'true' ]] || {
  echo 'Refusing restore test without explicit disposable-CI opt-in.' >&2
  exit 1
}
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
suffix="$(openssl rand -hex 6)"
source_db="wr_restore_src_${suffix}"
target_db="wr_restore_dst_${suffix}"
export DB_HOST=127.0.0.1 DB_PORT=3307 DB_USER=root DB_PASS=root
MYSQL_BIN="$(command -v mariadb || command -v mysql)"
sql() {
  MYSQL_PWD="$DB_PASS" "$MYSQL_BIN" --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" -N -B "$@"
}
source_created=false
target_created=false
cleanup() {
  if [[ "$source_created" == 'true' ]]; then sql -e "DROP DATABASE \`${source_db}\`;" >/dev/null || true; fi
  if [[ "$target_created" == 'true' ]]; then sql -e "DROP DATABASE \`${target_db}\`;" >/dev/null || true; fi
  rm -rf "$TMP"
}
trap cleanup EXIT

sql -e "CREATE DATABASE \`${source_db}\`;"
source_created=true
sql -e "CREATE DATABASE \`${target_db}\`;"
target_created=true
export APP_ENV=testing DB_CONNECTION=mariadb DB_USERNAME="$DB_USER" DB_PASSWORD="$DB_PASS"
export DB_URL='' DB_SOCKET='' CACHE_STORE=array QUEUE_CONNECTION=sync SESSION_DRIVER=array
export WIFI_ROAM_REQUIRE_LEDGER_BACKED_FUNDING=true
export WR_RESTORE_FIXTURE_PATH="$TMP/application-fixture.json"
fixture() {
  local database="$1"
  shift
  DB_DATABASE="$database" php "$ROOT/infra/tests/backup-restore-application.php" "$@"
}
fixture "$source_db" prepare
export DB_NAME="$source_db" BACKUP_DIR="$TMP/local" OFF_SERVER_BACKUP_DIR="$TMP/mirror"
export BACKUP_STATUS_FILE="$TMP/status.json" LOCK_FILE="$TMP/lock"
export BACKUP_ENCRYPTION_KEY_FILE="$TMP/key" BACKUP_ENCRYPTION_PASSPHRASE=''
export RESTIC_REPOSITORY='' GDRIVE_RCLONE_REMOTE='' MAX_RETAIN_COUNT=1
export ALLOW_LEGACY_UNAUTHENTICATED_BACKUP=false
openssl rand -hex 32 > "$BACKUP_ENCRYPTION_KEY_FILE"
chmod 600 "$BACKUP_ENCRYPTION_KEY_FILE"
bash "$ROOT/infra/scripts/backup-mariadb.sh"
backup="$(find "$OFF_SERVER_BACKUP_DIR" -maxdepth 1 -name '*.sql.gz.enc' -print -quit)"
[[ -n "$backup" && -f "$backup.sha256" && -f "$backup.hmac" ]]
VERIFY_STATUS_PATH="$TMP/verify.json" bash "$ROOT/infra/scripts/verify-backup.sh" "$backup"

# Change the live test fixture after snapshot to distinguish source from restore.
fixture "$source_db" advance
DB_NAME="$target_db" bash "$ROOT/infra/scripts/restore-mariadb.sh" "$backup"
fixture "$target_db" verify
fixture "$source_db" source-check

# A checksum/HMAC failure must not modify the existing target database.
cp "$backup" "$TMP/tampered.sql.gz.enc"
cp "$backup.hmac" "$TMP/tampered.sql.gz.enc.hmac"
printf 'tampered' >> "$TMP/tampered.sql.gz.enc"
# Recompute the unkeyed digest to show HMAC independently rejects tampering.
sha256sum "$TMP/tampered.sql.gz.enc" > "$TMP/tampered.sql.gz.enc.sha256"
if DB_NAME="$target_db" bash "$ROOT/infra/scripts/restore-mariadb.sh" "$TMP/tampered.sql.gz.enc"; then
  echo 'FAIL: tampered ciphertext restored' >&2
  exit 1
fi
fixture "$target_db" held
echo 'MARIADB_ISOLATED_APPLICATION_RESTORE_PASS (separate disposable CI schemas; post-snapshot replay and external recovery pending)'
