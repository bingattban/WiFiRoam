#!/usr/bin/env bash
set -euo pipefail
# Synthetic dump and isolated provider; no production repository or database.
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/bin" "$TMP/local" "$TMP/repo"
cat > "$TMP/bin/mariadb-dump" <<'DUMP'
#!/usr/bin/env bash
printf 'CREATE TABLE synthetic_backup (id INT);\n'
DUMP
chmod +x "$TMP/bin/mariadb-dump"
export BACKUP_DIR="$TMP/local" BACKUP_STATUS_FILE="$TMP/status.json" LOCK_FILE="$TMP/lock"
export BACKUP_ENCRYPTION_KEY_FILE="$TMP/key" BACKUP_ENCRYPTION_PASSPHRASE=''
export OFF_SERVER_BACKUP_DIR='' GDRIVE_RCLONE_REMOTE='' MAX_RETAIN_COUNT=1
export DB_NAME=synthetic DB_USER=synthetic DB_PASS=''
export RESTIC_REPOSITORY="$TMP/repo" RESTIC_PASSWORD_FILE="$TMP/restic-key"
openssl rand -hex 32 > "$BACKUP_ENCRYPTION_KEY_FILE"
openssl rand -hex 32 > "$RESTIC_PASSWORD_FILE"
chmod 600 "$BACKUP_ENCRYPTION_KEY_FILE" "$RESTIC_PASSWORD_FILE"

unset REAL_RESTIC
export RESTIC_TEST_TAMPER=false
if [[ "${1:-}" == '--real' ]]; then
  REAL_RESTIC="$(command -v restic)"
  export REAL_RESTIC
  "$REAL_RESTIC" init >/dev/null
fi
# Provider test double in default mode; real local Restic in --real mode.
# The shim injects readback corruption even in real mode.
cat > "$TMP/bin/restic" <<'RESTIC'
#!/usr/bin/env bash
set -euo pipefail
case "$1" in
  backup)
    if [[ -n "${REAL_RESTIC:-}" ]]; then
      exec "$REAL_RESTIC" "$@"
    fi
    # A successful backup without a trustworthy readback must not suffice.
    for path in "$@"; do
      if [[ -f "$path" ]]; then
        mkdir -p "$RESTIC_REPOSITORY/snapshot$(dirname "$path")"
        cp "$path" "$RESTIC_REPOSITORY/snapshot$path"
      fi
    done
    printf '{"message_type":"summary","snapshot_id":"12345678"}\n'
    ;;
  dump)
    if [[ -n "${REAL_RESTIC:-}" ]]; then
      "$REAL_RESTIC" "$@"
    else
      cat "$RESTIC_REPOSITORY/snapshot$3"
    fi
    if [[ "${RESTIC_TEST_TAMPER:-}" == 'true' && "$3" == *.hmac ]]; then
      printf 'corruption'
    fi
    ;;
  *) exit 99 ;;
esac
RESTIC
chmod +x "$TMP/bin/restic"
export PATH="$TMP/bin:$PATH"
bash "$ROOT/infra/scripts/backup-mariadb.sh" >/dev/null
first="$(find "$BACKUP_DIR" -maxdepth 1 -name '*.sql.gz.enc' -print -quit)"
[[ -f "$first" && -f "$first.sha256" && -f "$first.hmac" ]]
grep -q '"off_server_synced": true' "$BACKUP_STATUS_FILE"
sleep 1
export RESTIC_TEST_TAMPER=true
if bash "$ROOT/infra/scripts/backup-mariadb.sh" >/dev/null 2>&1; then
  echo 'FAIL: Restic corrupted sidecar reported success' >&2
  exit 1
fi
[[ -f "$first" && -f "$first.sha256" && -f "$first.hmac" ]]
grep -q 'restic_remote_verification_failed' "$BACKUP_STATUS_FILE"
grep -q '"off_server_synced": false' "$BACKUP_STATUS_FILE"
echo "BACKUP_RESTIC_INTEGRITY_PASS (${1:-simulated provider})"
