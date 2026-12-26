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

# Enforce fail-closed independent key file permissions (never world-readable).
python3 - "$BACKUP_ENCRYPTION_KEY_FILE" <<'PYTHON'
import os, stat, sys
p = sys.argv[1]
st = os.stat(p)
if not stat.S_ISREG(st.st_mode):
    raise SystemExit("BACKUP_ENCRYPTION_KEY_FILE must be a regular file")
if st.st_mode & 0o004:
    raise SystemExit("BACKUP_ENCRYPTION_KEY_FILE must not be world-readable (expected 0600 or 0640)")
PYTHON

export DB_HOST DB_PORT DB_NAME DB_USER BACKUP_ENCRYPTION_KEY_FILE
export DB_PASS="${DB_PASS:-}"
export ALLOW_LEGACY_UNAUTHENTICATED_BACKUP=false

START_EPOCH="$(date -u +%s)"
STARTED_AT_UTC="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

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

snapshot_sha="$(sha256sum "$staged_snapshot" | cut -d' ' -f1)"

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

END_EPOCH="$(date -u +%s)"
COMPLETED_AT_UTC="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
MEASURED_RTO_SECONDS="$((END_EPOCH - START_EPOCH))"

if [[ -n "${WR_RECOVERY_RECEIPT_OUT:-}" ]]; then
  python3 - \
    "$WR_RECOVERY_RECEIPT_OUT" \
    "$BACKUP_ENCRYPTION_KEY_FILE" \
    "$snapshot_sha" \
    "$expected_sha" \
    "${#segments[@]}" \
    "$WR_RECOVERY_TARGET_SERVER_ID" \
    "$MEASURED_RTO_SECONDS" \
    "$STARTED_AT_UTC" \
    "$COMPLETED_AT_UTC" \
    "${WR_RECOVERY_SOURCE_PROVIDER:-ISOLATED_LOCAL}" \
    "${WR_RECOVERY_RECONCILIATION_PASSED:-false}" \
    "${WR_RECOVERY_MEASURED_RPO_SECONDS:-}" <<'PYTHON'
import hashlib, hmac, json, os, sys, uuid
from pathlib import Path

(
    out_path,
    key_file,
    snapshot_sha,
    manifest_sha,
    segments_count,
    server_id,
    rto_sec,
    started_at,
    completed_at,
    env_type,
    recon_raw,
    rpo_raw,
) = sys.argv[1:13]

key_bytes = Path(key_file).read_text(encoding="utf-8").strip().encode("utf-8")
mac_key = hashlib.sha256(b"wifi-roam:recovery-drill-receipt-v1\x00" + key_bytes).digest()

measured_rpo = int(rpo_raw) if rpo_raw.isdigit() else None
payload = {
    "schema": "wifi-roam.recovery-drill-receipt.v1",
    "drill_uuid": str(uuid.uuid4()),
    "environment_type": env_type,
    "isolated_target_verified": True,
    "target_server_id": int(server_id),
    "snapshot_sha256": snapshot_sha.lower(),
    "manifest_sha256": manifest_sha.lower(),
    "segments_replayed": int(segments_count),
    "database_restored": True,
    "binlogs_replayed": True,
    "reconciliation_passed": recon_raw.lower() == "true",
    "measured_rpo_seconds": measured_rpo,
    "measured_rto_seconds": int(rto_sec),
    "started_at_utc": started_at,
    "completed_at_utc": completed_at,
}
canonical = json.dumps(payload, sort_keys=True, separators=(",", ":"), ensure_ascii=False).encode("utf-8")
payload["hmac_sha256"] = hmac.new(mac_key, canonical, hashlib.sha256).hexdigest()

out_p = Path(out_path)
out_p.parent.mkdir(parents=True, exist_ok=True)
fd = os.open(str(out_p), os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
with os.fdopen(fd, "w", encoding="utf-8") as fh:
    fh.write(json.dumps(payload, indent=2, ensure_ascii=False) + "\n")
PYTHON
fi

echo "PITR_REPLAY_OK segments=${#segments[@]} rto_seconds=${MEASURED_RTO_SECONDS} (isolated replay only; application reconciliation and grant hold remain mandatory)"
