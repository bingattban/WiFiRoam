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
export DB_PASS='' TEST_ACTIVE_BINLOG='wifi-bin.000002'
openssl rand -hex 32 > "$BACKUP_ENCRYPTION_KEY_FILE"
chmod 600 "$BACKUP_ENCRYPTION_KEY_FILE"
printf 'closed log payload' > "$TMP/source/wifi-bin.000001"
printf 'active log payload' > "$TMP/source/wifi-bin.000002"
printf 'subsequent rotation payload' > "$TMP/source/wifi-bin.000003"
dest="$TMP/archive/wifi-bin.000001.gz.enc"
remote="$TMP/remote/wifi-bin.000001.gz.enc"
export TEST_UPLOAD_FAIL=true
if bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null 2>&1; then
  echo 'FAIL: partial binlog transfer reported success' >&2
  exit 1
fi
[[ -f "$dest" && -f "$dest.hmac" && ! -e "$remote.hmac" ]]
# Source may have been rotated out after its local archive was created.
rm "$TMP/source/wifi-bin.000001"
export TEST_UPLOAD_FAIL=false
bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null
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
printf 'original closed log payload' > "$TMP/source/wifi-bin.000002"
printf 'changed closed log payload' > "$TMP/source/wifi-bin.000001"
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
# A repaired sequence is retryable.
bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null
[[ -f "$TMP/remote/wifi-bin.000002.gz.enc" && -f "$TMP/remote/wifi-bin.000003.gz.enc" ]]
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
