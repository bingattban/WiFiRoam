#!/usr/bin/env bash
set -euo pipefail

# Disposable CI only: use separate MariaDB containers and data volumes.
[[ "${GITHUB_ACTIONS:-}" == 'true' && "${WR_RUN_DISPOSABLE_RESTORE_TEST:-}" == 'true' ]] || {
  echo 'Refusing restore test without explicit disposable-CI opt-in.' >&2
  exit 1
}
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
umask 077
TMP="$(mktemp -d)"
suffix="$(openssl rand -hex 6)"
database="wr_restore_${suffix}"
source_name="wr-restore-source-${suffix}"
target_name="wr-restore-target-${suffix}"
source_id='' target_id=''
image='mariadb:10.11.19'
cleanup() {
  [[ -z "$source_id" ]] || docker rm -fv "$source_id" >/dev/null 2>&1 || true
  [[ -z "$target_id" ]] || docker rm -fv "$target_id" >/dev/null 2>&1 || true
  rm -rf "$TMP"
}
trap cleanup EXIT

export DB_HOST=127.0.0.1 DB_USER=root
DB_PASS="$(openssl rand -hex 24)"
export DB_PASS MARIADB_ROOT_PASSWORD="$DB_PASS"
export APP_ENV=testing DB_CONNECTION=mariadb DB_USERNAME="$DB_USER" DB_PASSWORD="$DB_PASS"
export DB_URL='' DB_SOCKET='' CACHE_STORE=array QUEUE_CONNECTION=sync SESSION_DRIVER=array
export WIFI_ROAM_REQUIRE_LEDGER_BACKED_FUNDING=true
export WR_RESTORE_FIXTURE_PATH="$TMP/application-fixture.json"
MYSQL_BIN="$(command -v mariadb || command -v mysql)"
sql() {
  MYSQL_PWD="$DB_PASS" "$MYSQL_BIN" --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" -N -B "$@"
}
connect_container() {
  local id="$1" server_id="$2"
  DB_PORT="$(docker port "$id" 3306/tcp | awk -F: 'NR == 1 {print $NF}')"
  [[ "$DB_PORT" =~ ^[1-9][0-9]{3,4}$ && "$DB_PORT" != '3307' ]]
  export DB_PORT
  local tries
  for tries in {1..60}; do
    if [[ "$(sql -e 'SELECT @@server_id;' 2>/dev/null || true)" == "$server_id" ]]; then
      return 0
    fi
    sleep 1
  done
  echo 'Disposable MariaDB did not become ready.' >&2
  return 1
}
fixture() {
  DB_DATABASE="$database" php "$ROOT/infra/tests/backup-restore-application.php" "$@"
}

# Use the same pinned MariaDB image already used by CI. A separate volume prevents
# the recovery container from reading any database or log file from the source.
source_id="$(docker run -d --name "$source_name" -p 127.0.0.1::3306 -e MARIADB_ROOT_PASSWORD "$image"   --server-id=90241 --log-bin=wr-ci-bin --binlog-format=ROW --binlog-row-image=FULL)"
connect_container "$source_id" 90241
sql -e "CREATE DATABASE \`$database\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
fixture prepare
export DB_NAME="$database" BACKUP_DIR="$TMP/local" OFF_SERVER_BACKUP_DIR="$TMP/mirror/snapshots"
export BACKUP_STATUS_FILE="$TMP/status.json" LOCK_FILE="$TMP/lock"
export BACKUP_ENCRYPTION_KEY_FILE="$TMP/independent.key" BACKUP_ENCRYPTION_PASSPHRASE=''
export RESTIC_REPOSITORY='' GDRIVE_RCLONE_REMOTE='' MAX_RETAIN_COUNT=1
export ALLOW_LEGACY_UNAUTHENTICATED_BACKUP=false BACKUP_REQUIRE_BINLOG_COORDINATES=true
openssl rand -hex 32 > "$BACKUP_ENCRYPTION_KEY_FILE"
chmod 600 "$BACKUP_ENCRYPTION_KEY_FILE"
# Exercise the canonical CLI independently from the Laravel-managed snapshot.
DB_DATABASE="$database" DB_PASSWORD="$DB_PASS" bash "$ROOT/healthcheck.sh" --local-lab
if DB_DATABASE="$database" DB_PASSWORD="wrong-$DB_PASS" bash "$ROOT/healthcheck.sh" --local-lab; then
  echo 'FAIL: healthcheck accepted invalid database credentials' >&2; exit 1
fi
BACKUP_DIR="$TMP/cli" OFF_SERVER_BACKUP_DIR="" BACKUP_STATUS_FILE="$TMP/cli-status.json" \
  LOCK_FILE="$TMP/cli.lock" bash "$ROOT/backup.sh"
cli_backup="$(find "$TMP/cli" -maxdepth 1 -name '*.sql.gz.enc' -print -quit)"
[[ -n "$cli_backup" && -f "$cli_backup.sha256" && -f "$cli_backup.hmac" ]]
VERIFY_STATUS_PATH="$TMP/cli-verify.json" bash "$ROOT/infra/scripts/verify-backup.sh" "$cli_backup"
python3 - "$TMP/cli-status.json" <<'VERIFY_CLI'
import json, sys
d=json.load(open(sys.argv[1]))
assert d["status"]=="success" and d["encrypted"] and d["authenticated"] and not d["off_server_synced"]
VERIFY_CLI
# Use the same Laravel service used by manual and scheduled administration backups.
fixture backup
local_backup="$(find "$BACKUP_DIR" -maxdepth 1 -name '*.sql.gz.enc' -print -quit)"
[[ -n "$local_backup" && -f "$local_backup.sha256" && -f "$local_backup.hmac" ]]
mkdir -p "$OFF_SERVER_BACKUP_DIR"
cp "$local_backup" "$local_backup.sha256" "$local_backup.hmac" "$OFF_SERVER_BACKUP_DIR/"
backup="$OFF_SERVER_BACKUP_DIR/$(basename "$local_backup")"
[[ -n "$backup" && -f "$backup.sha256" && -f "$backup.hmac" ]]
VERIFY_STATUS_PATH="$TMP/verify.json" bash "$ROOT/infra/scripts/verify-backup.sh" "$backup"

# Extract the position recorded atomically in the authenticated encrypted dump.
# Never infer it from a later SHOW MASTER STATUS.
checkpoint="$(openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass "file:$BACKUP_ENCRYPTION_KEY_FILE" -in "$backup" | gzip -dc |
  python3 -c 'import re,sys
matches = []
for line in sys.stdin:
    m = re.match(r"^-- CHANGE (?:MASTER TO MASTER_LOG_FILE|REPLICATION SOURCE TO SOURCE_LOG_FILE)\s*=\s*\x27(wr-ci-bin\.[0-9]+)\x27,\s*(?:MASTER_LOG_POS|SOURCE_LOG_POS)\s*=\s*([0-9]+);", line)
    if m: matches.append(m.groups())
if len(matches) != 1: sys.exit("Missing or ambiguous authenticated snapshot coordinate")
print(*matches[0])')"
read -r first position <<< "$checkpoint"
[[ "$first" =~ ^wr-ci-bin\.[0-9]{6}$ && "$position" =~ ^[0-9]+$ && "$position" -ge 4 ]]
python3 - "$WR_RESTORE_FIXTURE_PATH" "$first" "$position" <<'PYTHON'
import json, sys
with open(sys.argv[1], encoding="utf-8") as f:
    checkpoint = json.load(f)["snapshot_checkpoint"]
assert checkpoint == {"file": sys.argv[2], "position": int(sys.argv[3])}, "PHP and shell checkpoint mismatch"
PYTHON

# Rotate once before the late accounting event so replay crosses a segment boundary.
sql -e 'FLUSH BINARY LOGS;'
fixture advance
fixture source-check
terminal="$(sql -e 'SHOW MASTER STATUS;' | awk 'NR == 1 {print $1}')"
[[ "$terminal" =~ ^wr-ci-bin\.[0-9]{6}$ ]]
sql -e 'FLUSH BINARY LOGS;'
# Snapshot and raw binlogs are stored outside the database container.
export BINLOG_SOURCE_DIR="$TMP/raw" BINLOG_ARCHIVE_DIR="$TMP/mirror/binlogs" GDRIVE_BINLOG_REMOTE=''
mkdir -p "$BINLOG_SOURCE_DIR" "$BINLOG_ARCHIVE_DIR"
first_seq=$((10#${first##*.}))
last_seq=$((10#${terminal##*.}))
(( last_seq > first_seq && last_seq - first_seq < 20 ))
# The shipper rotates the source again. Provide an actual closed-log view
# immediately after that real rotation instead of copying an incomplete range
# before it. This test adapter only stages files from the disposable container.
export WR_RESTORE_MARIADB_CLIENT="$MYSQL_BIN" WR_RESTORE_SOURCE_ID="$source_id"
export WR_RESTORE_FIRST_SEQUENCE="$first_seq"
mariadb() {
  "$WR_RESTORE_MARIADB_CLIENT" "$@" || return
  if [[ "$*" == *'FLUSH BINARY LOGS;'* ]]; then
    local current seq i name
    current="$("$WR_RESTORE_MARIADB_CLIENT" --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" -N -B -e 'SHOW MASTER STATUS;' | awk 'NR == 1 {print $1}')" || return
    [[ "$current" =~ ^wr-ci-bin\.[0-9]{6}$ ]] || return 1
    seq=$((10#${current##*.}))
    (( seq > WR_RESTORE_FIRST_SEQUENCE && seq - WR_RESTORE_FIRST_SEQUENCE < 20 )) || return 1
    for ((i=WR_RESTORE_FIRST_SEQUENCE; i<seq; i++)); do
      printf -v name 'wr-ci-bin.%06d' "$i"
      docker cp "$WR_RESTORE_SOURCE_ID:/var/lib/mysql/$name" "$BINLOG_SOURCE_DIR/$name" || return
    done
  fi
}
export -f mariadb
BINLOG_RECOVERY_SNAPSHOT="$backup" LOCK_FILE="$TMP/binlog.lock" bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh"
unset -f mariadb
# Retain the observed terminal and digest independently from the catalog
# before source loss, not from the recovery copy itself.
expected_active="$(sql -e 'SHOW MASTER STATUS;' | awk 'NR == 1 {print $1}')"
mapfile -t manifests < <(find "$BINLOG_ARCHIVE_DIR" -maxdepth 1 -type f -name 'chain-*.json')
[[ ${#manifests[@]} -eq 1 ]]
manifest="${manifests[0]}"
manifest_digest="$(sha256sum "$manifest" | cut -d' ' -f1)"
# Retain only the encrypted snapshot/log mirror and independent key; remove
# the original server and its data volume before recovery starts.
docker rm -fv "$source_id" >/dev/null
source_id=''
rm -rf "$BACKUP_DIR" "$BINLOG_SOURCE_DIR"

start_seconds=$SECONDS
target_id="$(docker run -d --name "$target_name" -p 127.0.0.1::3306 -e MARIADB_ROOT_PASSWORD "$image" --server-id=90242)"
connect_container "$target_id" 90242

# The public operator runner must reject missing authorization and untrusted
# terminal evidence without creating the target database.
runner="$ROOT/restore.sh"
if WR_ISOLATED_RECOVERY_TARGET=false bash "$runner" --isolated-pitr "$backup" "$BINLOG_ARCHIVE_DIR" "$expected_active" "$manifest" "$manifest_digest" > "$TMP/rejected.log" 2>&1; then
  echo 'FAIL: unapproved recovery attempted' >&2
  exit 1
fi
grep -q 'isolated target only' "$TMP/rejected.log"
if bash "$runner" "$backup" > "$TMP/rejected.log" 2>&1; then
  echo 'FAIL: direct snapshot overwrite entry point accepted' >&2; exit 1
fi
grep -q RESTORE_REFUSED "$TMP/rejected.log"
export WR_ISOLATED_RECOVERY_TARGET=true WR_RECOVERY_TARGET_SERVER_ID=90242
if bash "$runner" --isolated-pitr "$backup" "$BINLOG_ARCHIVE_DIR" "$expected_active" "$manifest" "$(printf '%064d' 0)" > "$TMP/rejected.log" 2>&1; then
  echo 'FAIL: untrusted manifest accepted' >&2
  exit 1
fi
grep -q 'Recovery manifest digest mismatch' "$TMP/rejected.log"
if WR_RECOVERY_TARGET_SERVER_ID=90243 bash "$runner" --isolated-pitr "$backup" "$BINLOG_ARCHIVE_DIR" "$expected_active" "$manifest" "$manifest_digest" > "$TMP/rejected.log" 2>&1; then
  echo 'FAIL: wrong target identity accepted' >&2
  exit 1
fi
grep -q 'Isolated recovery target identity/version mismatch' "$TMP/rejected.log"
[[ "$(sql -e "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$database';")" == 0 ]]
bash "$runner" --isolated-pitr "$backup" "$BINLOG_ARCHIVE_DIR" "$expected_active" "$manifest" "$manifest_digest"
fixture verify
# The runner must refuse an existing recovery target, not replay twice.
if bash "$runner" --isolated-pitr "$backup" "$BINLOG_ARCHIVE_DIR" "$expected_active" "$manifest" "$manifest_digest" > "$TMP/rejected.log" 2>&1; then
  echo 'FAIL: duplicate replay into existing database accepted' >&2
  exit 1
fi
grep -q 'Refusing to overwrite an existing recovery database' "$TMP/rejected.log"
fixture held
segments=()
mapfile -t segments < <(python3 - "$manifest" <<'PYTHON'
import json, sys
with open(sys.argv[1], encoding="utf-8") as f:
    for segment in json.load(f)["segments"]:
        print(segment["name"])
PYTHON
)
[[ ${#segments[@]} -ge $((last_seq-first_seq+1)) ]]

# A checksum/HMAC failure must not modify the existing recovered database.
cp "$backup" "$TMP/tampered.sql.gz.enc"
cp "$backup.hmac" "$TMP/tampered.sql.gz.enc.hmac"
printf 'tampered' >> "$TMP/tampered.sql.gz.enc"
sha256sum "$TMP/tampered.sql.gz.enc" > "$TMP/tampered.sql.gz.enc.sha256"
if bash "$ROOT/infra/scripts/restore-mariadb.sh" "$TMP/tampered.sql.gz.enc"; then
  echo 'FAIL: tampered ciphertext restored' >&2
  exit 1
fi
fixture held
echo "MARIADB_ISOLATED_APPLICATION_RESTORE_PASS segments=${#segments[@]} recovery_lab_seconds=$((SECONDS-start_seconds)) (separate disposable containers; external provider, host-loss RPO/RTO qualification pending)"
