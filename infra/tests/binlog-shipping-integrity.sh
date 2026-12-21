#!/usr/bin/env bash
set -euo pipefail
# Simulated MariaDB metadata and rclone transport; actual cryptography and readback.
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
    cp "$2" "$3"
    ;;
  cat)
    cat "$2"
    if [[ "${TEST_READBACK_FAIL:-}" == 'true' && "$2" == *.hmac ]]; then printf 'corrupt'; fi
    ;;
  *) exit 99 ;;
esac
RCLONE
chmod +x "$TMP/bin/"*
export PATH="$TMP/bin:$PATH"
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
export TEST_ACTIVE_BINLOG=''
if bash "$ROOT/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null 2>&1; then
  echo 'FAIL: missing active binlog identity accepted' >&2
  exit 1
fi
[[ ! -e "$TMP/archive/wifi-bin.000002.gz.enc" && ! -e "$TMP/archive/wifi-bin.000003.gz.enc" ]]
echo 'BINLOG_SHIPPING_INTEGRITY_PASS (simulated transport)'
