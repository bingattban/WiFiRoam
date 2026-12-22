#!/usr/bin/env bash
set -euo pipefail
umask 077

# Operator-only recovery to a fresh, isolated, loopback MariaDB lab.
# Never use this script against a live application database.
[[ "${WR_ISOLATED_RECOVERY_TARGET:-}" == true && $# -eq 5 ]] || {
  echo "Usage (isolated target only): $0 SNAPSHOT ARCHIVE_DIR NEXT_ACTIVE MANIFEST EXPECTED_SHA256" >&2
  exit 1
}
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
snapshot="$1"
archive_dir="$2"
next_active="$3"
manifest="$4"
expected_sha="$5"

: "${DB_HOST:?Explicit loopback DB_HOST required}"
: "${DB_PORT:?Explicit isolated DB_PORT required}"
: "${DB_NAME:?Explicit original database name required}"
: "${DB_USER:?Explicit isolated DB_USER required}"
: "${WR_RECOVERY_TARGET_SERVER_ID:?Explicit isolated server ID required}"
: "${BACKUP_ENCRYPTION_KEY_FILE:?Independent backup key file required}"
[[ "$DB_HOST" == 127.0.0.1 && "$DB_PORT" =~ ^[1-9][0-9]{0,4}$ && "$DB_PORT" != 3306 &&
   "$DB_NAME" =~ ^[A-Za-z0-9_]+$ && "$WR_RECOVERY_TARGET_SERVER_ID" =~ ^[1-9][0-9]{0,9}$ &&
   "$expected_sha" =~ ^[a-f0-9]{64}$ && -r "$BACKUP_ENCRYPTION_KEY_FILE" ]] || {
  echo 'Invalid or non-isolated recovery target/configuration.' >&2
  exit 1
}
case "${DB_NAME,,}" in mysql|information_schema|performance_schema|sys) exit 1 ;; esac
export DB_HOST DB_PORT DB_NAME DB_USER BACKUP_ENCRYPTION_KEY_FILE
export DB_PASS="${DB_PASS:-}"
export ALLOW_LEGACY_UNAUTHENTICATED_BACKUP=false

# Stage only the authenticated catalog members in an owner-only workspace.
# All later reads use these private copies, not the download directory.
tmp="$(mktemp -d /tmp/wr-pitr.XXXXXXXX)"
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp/archives" "$tmp/replay"
copy_regular() {
  [[ -f "$1" && ! -L "$1" ]] || { echo 'Missing or non-regular recovery file.' >&2; return 1; }
  cp -- "$1" "$2"
}
staged_manifest="$tmp/manifest.json"
copy_regular "$manifest" "$staged_manifest"
copy_regular "$manifest.hmac" "$staged_manifest.hmac"
[[ "$(sha256sum "$staged_manifest" | cut -d' ' -f1)" == "$expected_sha" ]] || {
  echo 'Recovery manifest digest mismatch.' >&2
  exit 1
}
# Reject path traversal, unexpected names and ambiguous coordinates before copying.
python3 - "$staged_manifest" "$tmp/segments" "$tmp/position" <<'PYTHON'
import json, re, sys
from pathlib import Path
data = json.loads(Path(sys.argv[1]).read_text())
names = [segment["name"] for segment in data["segments"]]
if not names or len(names) != len(set(names)) or any(
    not isinstance(name, str) or not re.fullmatch(r"[A-Za-z0-9_.-]+bin\.[0-9]{1,18}", name) for name in names
):
    raise SystemExit("Invalid manifest segment names")
position = data["snapshot"]["checkpoint"]["position"]
if type(position) is not int or position < 4 or data["snapshot"]["checkpoint"]["file"] != names[0]:
    raise SystemExit("Invalid manifest checkpoint")
Path(sys.argv[2]).write_text("\n".join(names) + "\n")
Path(sys.argv[3]).write_text(str(position))
PYTHON
mapfile -t segments < "$tmp/segments"
position="$(cat "$tmp/position")"
[[ "$snapshot" == *.sql.gz.enc ]] || { echo 'Expected encrypted SQL snapshot.' >&2; exit 1; }
staged_snapshot="$tmp/$(basename "$snapshot")"
for suffix in '' .sha256 .hmac; do
  copy_regular "$snapshot$suffix" "$staged_snapshot$suffix"
done
for name in "${segments[@]}"; do
  for suffix in '' .sha256 .hmac; do
    copy_regular "$archive_dir/$name.gz.enc$suffix" "$tmp/archives/$name.gz.enc$suffix"
  done
done
python3 "$ROOT/recovery-binlog-chain.py" verify "$staged_snapshot" "$tmp/archives" \
  "$next_active" "$staged_manifest" "$expected_sha"

MYSQL_BIN="$(command -v mariadb || command -v mysql)"
sql() {
  MYSQL_PWD="$DB_PASS" "$MYSQL_BIN" --protocol=TCP --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" -N -B "$@"
}
identity="$(sql -e "SELECT CONCAT(@@server_id, '|', VERSION());")"
[[ "$identity" == "$WR_RECOVERY_TARGET_SERVER_ID|10.11.19-MariaDB"* ]] || {
  echo 'Isolated recovery target identity/version mismatch.' >&2
  exit 1
}
[[ "$(sql -e "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$DB_NAME';")" == 0 ]] || {
  echo 'Refusing to overwrite an existing recovery database.' >&2
  exit 1
}

# Decode the entire authenticated chain before any SQL writes. Use exactly the
# pinned MariaDB reader already qualified by the disposable CI recovery lab.
binlog_args=()
for name in "${segments[@]}"; do
  openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass "file:$BACKUP_ENCRYPTION_KEY_FILE" \
    -in "$tmp/archives/$name.gz.enc" | gzip -dc > "$tmp/replay/$name"
  binlog_args+=("/replay/$name")
done
docker run --rm --pull=never --network none --mount "type=bind,src=$tmp/replay,dst=/replay,readonly" \
  mariadb:10.11.19 mariadb-binlog --verify-binlog-checksum --database="$DB_NAME" \
  --start-position="$position" "${binlog_args[@]}" > "$tmp/replay.sql"

# CREATE DATABASE without IF NOT EXISTS also closes the concurrent creation gap.
WR_RESTORE_REQUIRE_NEW_DATABASE=true bash "$ROOT/restore-mariadb.sh" "$staged_snapshot"
sql "$DB_NAME" < "$tmp/replay.sql"
echo "PITR_REPLAY_OK segments=${#segments[@]} (isolated replay only; application reconciliation and grant hold remain mandatory)"
