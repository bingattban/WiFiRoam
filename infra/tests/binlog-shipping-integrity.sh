#!/usr/bin/env bash
set -euo pipefail
# Simulated MariaDB metadata and injected faults; optionally use real rclone local storage.
if [[ "${1:-}" == --real ]]; then
  export WR_TEST_REAL_RCLONE="$(command -v rclone)"
  [[ -x "$WR_TEST_REAL_RCLONE" ]]
else
  export WR_TEST_REAL_RCLONE=""
fi
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/bin" "$TMP/source" "$TMP/archive" "$TMP/remote"
cat > "$TMP/bin/mariadb" <<'DB'
#!/usr/bin/env bash
if [[ "$*" == *'SHOW MASTER STATUS'* ]]; then
  printf '%s\n' "${TEST_ACTIVE_BINLOG:-}"
elif [[ "$*" == *'PURGE BINARY LOGS'* && -n "${TEST_PURGE_LOG:-}" ]]; then
  printf '%s\n' "$*" >> "$TEST_PURGE_LOG"
fi
DB
cat > "$TMP/bin/rclone" <<'RCLONE'
#!/usr/bin/env bash
set -euo pipefail
case "$1" in
  copyto)
    if [[ "${TEST_UPLOAD_FAIL:-}" == 'true' && "$2" == *.hmac ]]; then exit 1; fi
    if [[ -n "$WR_TEST_REAL_RCLONE" ]]; then exec "$WR_TEST_REAL_RCLONE" "$@"; fi
    if [[ "${*:4}" == *--ignore-existing* && -e "$3" ]]; then exit 0; fi
    cp "$2" "$3"
    ;;
  cat)
    if [[ -n "$WR_TEST_REAL_RCLONE" ]]; then "$WR_TEST_REAL_RCLONE" "$@"; else cat "$2"; fi
    if [[ "${TEST_READBACK_FAIL:-}" == 'true' && "$2" == *.hmac ]]; then printf 'corrupt'; fi
    ;;
  *) exit 99 ;;
esac
RCLONE
chmod +x "$TMP/bin/"*
export PATH="$TMP/bin:$PATH" RCLONE_CONFIG="$TMP/rclone.conf"
touch "$RCLONE_CONFIG"
export BINLOG_SOURCE_DIR="$TMP/source" BINLOG_ARCHIVE_DIR="$TMP/archive"
export GDRIVE_BINLOG_REMOTE="$TMP/remote" LOCK_FILE="$TMP/lock"
export BACKUP_ENCRYPTION_KEY_FILE="$TMP/key" BACKUP_ENCRYPTION_PASSPHRASE=''
export DB_PASS='' TEST_ACTIVE_BINLOG='wifi-bin.000002' BINLOG_HOST_ID='isolated-recovery.test'
receipt="$TMP/archive/latest-host-receipt.json"
openssl rand -hex 32 > "$BACKUP_ENCRYPTION_KEY_FILE"
chmod 600 "$BACKUP_ENCRYPTION_KEY_FILE"
printf '\376binclosed log payload' > "$TMP/source/wifi-bin.000001"
printf '\376binactive log payload' > "$TMP/source/wifi-bin.000002"
printf '\376binsubsequent rotation payload' > "$TMP/source/wifi-bin.000003"
dest="$TMP/archive/wifi-bin.000001.gz.enc"
remote="$TMP/remote/wifi-bin.000001.gz.enc"
export TEST_UPLOAD_FAIL=true
if bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null 2>&1; then
  echo 'FAIL: partial binlog transfer reported success' >&2
  exit 1
fi
[[ -f "$dest" && -f "$dest.hmac" && ! -e "$remote.hmac" && ! -e "$receipt" ]]
# Source may have been rotated out after its local archive was created.
rm "$TMP/source/wifi-bin.000001"
export TEST_UPLOAD_FAIL=false
bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null
[[ ! -e "$receipt" ]] || { echo "FAIL: unanchored shipment published recovery receipt" >&2; exit 1; }
[[ -f "$remote.hmac" ]] || { echo 'FAIL: retry omitted existing archive' >&2; exit 1; }
cmp "$dest" "$remote"
cmp "$dest.sha256" "$remote.sha256"
cmp "$dest.hmac" "$remote.hmac"
[[ ! -e "$TMP/archive/wifi-bin.000002.gz.enc" && ! -e "$TMP/archive/wifi-bin.000003.gz.enc" ]]
touch -d "10 days ago" "$dest" "$dest.sha256" "$dest.hmac"
export TEST_READBACK_FAIL=true
if bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null 2>&1; then
  echo 'FAIL: corrupted readback reported success' >&2
  exit 1
fi
[[ -f "$dest" && -f "$dest.sha256" && -f "$dest.hmac" ]]
export TEST_READBACK_FAIL=false
export GDRIVE_BINLOG_REMOTE=''
output="$(bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh")"
[[ "$output" == *'off_server_synced=false'* && -f "$dest" && -f "$dest.hmac" ]]
# A gap between archived segments must stop before any additional upload or pruning.
export TEST_ACTIVE_BINLOG='wifi-bin.000004'
rm "$TMP/source/wifi-bin.000002"
export GDRIVE_BINLOG_REMOTE="$TMP/remote"
if bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null 2>&1; then
  echo 'FAIL: missing middle binlog accepted' >&2
  exit 1
fi
[[ ! -e "$TMP/remote/wifi-bin.000003.gz.enc" && -f "$dest" ]]
# Restore the missing source, then detect reused source filenames (e.g. RESET MASTER).
printf '\376binoriginal closed log payload' > "$TMP/source/wifi-bin.000002"
printf '\376binchanged closed log payload' > "$TMP/source/wifi-bin.000001"
if bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null 2>&1; then
  echo 'FAIL: conflicting source with reused binlog filename accepted' >&2
  exit 1
fi
rm "$TMP/source/wifi-bin.000001"
# A different existing remote object must survive, not be silently overwritten.
printf 'conflicting preexisting remote archive' > "$remote"
if bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null 2>&1; then
  echo 'FAIL: conflicting remote archive overwritten' >&2
  exit 1
fi
[[ "$(cat "$remote")" == 'conflicting preexisting remote archive' && -f "$dest" ]]
cp "$dest" "$remote"
# A repaired sequence is retryable, and opt-in DB binlog purge runs only after verified off-server sync.
export TEST_PURGE_LOG="$TMP/purge.log"
export BINLOG_PURGE_SHIPPED_FROM_DB=true
output="$(bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh")"
[[ -f "$TMP/remote/wifi-bin.000002.gz.enc" && -f "$TMP/remote/wifi-bin.000003.gz.enc" ]]
[[ "$output" == *'db_binlogs_purged=true'* ]]
grep -q "PURGE BINARY LOGS TO 'wifi-bin.000004';" "$TEST_PURGE_LOG"
export BINLOG_PURGE_SHIPPED_FROM_DB=false
# Build a synthetic dump and chain using the actual archive cryptography.
# This isolates catalog integrity and provider readback from real database replay.
source "$ROOT/infra/scripts/lib-backup-crypto.sh"
snapshot="$TMP/anchor.sql.gz.enc"
printf "%s\n" "-- CHANGE MASTER TO MASTER_LOG_FILE='wifi-bin.000002', MASTER_LOG_POS=4;" |
  gzip -c | openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt \
    -pass "file:$BACKUP_ENCRYPTION_KEY_FILE" -out "$snapshot"
sha256sum "$snapshot" > "$snapshot.sha256"
wifi_roam_compute_hmac_file "$snapshot" "$snapshot.hmac" "$BACKUP_ENCRYPTION_KEY_FILE"
export BINLOG_RECOVERY_SNAPSHOT="$snapshot"
bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null
mapfile -t manifests < <(find "$TMP/archive" -maxdepth 1 -name 'chain-*.json')
[[ ${#manifests[@]} -eq 1 ]]
manifest="${manifests[0]}"
digest="$(sha256sum "$manifest" | cut -d' ' -f1)"
remote_manifest="$TMP/remote/$(basename "$manifest")"
verify_chain() {
  python3 "$ROOT/infra/scripts/recovery-binlog-chain.py" verify "$snapshot" "$1" "$2" "$3" "$4"
}
verify_chain "$TMP/remote" "$TEST_ACTIVE_BINLOG" "$remote_manifest" "$digest"
# Validate the actual host-produced receipt independently, including the
# terminal coordinate, snapshot-anchored digest, and domain-separated HMAC.
python3 - "$receipt" "$manifest" "$BACKUP_ENCRYPTION_KEY_FILE" <<'CHECK_RECEIPT'
import hashlib, hmac, json, os, stat, sys
from pathlib import Path
receipt, manifest, key_file = map(Path, sys.argv[1:])
payload = json.loads(receipt.read_text())
tag = payload.pop("hmac_sha256")
key = hashlib.sha256(b"wifi-roam:binlog-host-receipt-v1\x00" + key_file.read_bytes().rstrip(b"\r\n")).digest()
canonical = json.dumps(payload, sort_keys=True, separators=(",", ":")).encode()
catalog = json.loads(manifest.read_text())
assert hmac.compare_digest(tag, hmac.new(key, canonical, hashlib.sha256).hexdigest())
assert payload["schema_version"] == "wifi-roam.binlog-receipt.v1"
assert payload["host_id"] == "isolated-recovery.test"
assert payload["manifest_sha256"] == payload["remote_sha256"] == hashlib.sha256(manifest.read_bytes()).hexdigest()
assert payload["destination_readback_verified"] is True
assert (payload["first_sequence"], payload["last_sequence"], payload["shipped_count"]) == (2, 3, 2)
assert payload["binlog_file"] == catalog["segments"][-1]["name"]
assert payload["binlog_position"] == catalog["segments"][-1]["plaintext_bytes"]
assert stat.S_IMODE(receipt.stat().st_mode) == 0o600
CHECK_RECEIPT


# Independently authenticated individual triplets can be relabelled; the
# snapshot-to-name/digest catalog must reject that substitution.
mkdir "$TMP/relabelled"
cp "$TMP/remote/"* "$TMP/relabelled/"
for suffix in '' .sha256 .hmac; do
  cp "$TMP/remote/wifi-bin.000003.gz.enc$suffix" "$TMP/relabelled/wifi-bin.000002.gz.enc$suffix"
done
wifi_roam_verify_hmac_file "$TMP/relabelled/wifi-bin.000002.gz.enc" "$TMP/relabelled/wifi-bin.000002.gz.enc.hmac" "$BACKUP_ENCRYPTION_KEY_FILE"
if verify_chain "$TMP/relabelled" "$TEST_ACTIVE_BINLOG" "$TMP/relabelled/$(basename "$manifest")" "$digest" >/dev/null 2>&1; then
  echo 'FAIL: valid but relabelled triplet accepted' >&2
  exit 1
fi
if verify_chain "$TMP/remote" wifi-bin.000005 "$remote_manifest" "$digest" >/dev/null 2>&1; then
  echo 'FAIL: stale terminal accepted' >&2
  exit 1
fi
bad_manifest="$TMP/relabelled/$(basename "$manifest")"
printf 'tampered manifest' >> "$bad_manifest"
bad_digest="$(sha256sum "$bad_manifest" | cut -d' ' -f1)"
if verify_chain "$TMP/remote" "$TEST_ACTIVE_BINLOG" "$bad_manifest" "$bad_digest" >/dev/null 2>&1; then
  echo 'FAIL: tampered catalog with recomputed digest accepted' >&2
  exit 1
fi
# Retry is idempotent and refuses to overwrite a conflicting manifest.
bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null
receipt_sha="$(sha256sum "$receipt")"
printf 'conflicting remote manifest' > "$remote_manifest"
if bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null 2>&1; then
  echo 'FAIL: conflicting remote manifest accepted' >&2
  exit 1
fi
[[ "$(cat "$remote_manifest")" == 'conflicting remote manifest' && -f "$manifest" ]]
[[ "$(sha256sum "$receipt")" == "$receipt_sha" ]]
cp "$manifest" "$remote_manifest"
verify_chain "$TMP/remote" "$TEST_ACTIVE_BINLOG" "$remote_manifest" "$digest"
unset BINLOG_RECOVERY_SNAPSHOT
receipt_sha="$(sha256sum "$receipt")"
rm "$TMP/source/wifi-bin.000002"
touch -d '10 days ago' "$TMP/archive/wifi-bin.000002.gz.enc"
rm -f "$TEST_PURGE_LOG"
export BINLOG_PURGE_SHIPPED_FROM_DB=true
output="$(bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh")"
[[ "$output" == *'local_prune_held=true'* && "$output" == *'db_binlogs_purged=false'* && ! -e "$TEST_PURGE_LOG" && -f "$TMP/archive/wifi-bin.000002.gz.enc" ]]
export BINLOG_PURGE_SHIPPED_FROM_DB=false
[[ "$output" == *BINLOG_HOST_RECEIPT_WITHHELD* && "$(sha256sum "$receipt")" == "$receipt_sha" ]]
export TEST_ACTIVE_BINLOG=''
if bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null 2>&1; then
  echo 'FAIL: missing active binlog identity accepted' >&2
  exit 1
fi
[[ -f "$TMP/archive/wifi-bin.000002.gz.enc" && -f "$TMP/archive/wifi-bin.000003.gz.enc" ]]
if [[ -n "$WR_TEST_REAL_RCLONE" ]]; then
  echo 'BINLOG_SHIPPING_INTEGRITY_PASS (real rclone local backend; simulated MariaDB metadata and injected faults)'
else
  echo 'BINLOG_SHIPPING_INTEGRITY_PASS (simulated transport)'
fi
