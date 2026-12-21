#!/usr/bin/env bash
set -euo pipefail

# Synthetic dump payload; real OpenSSL, SHA-256, HMAC and independent directories.
# This is not a live MariaDB or external-provider acceptance test.
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/bin" "$TMP/local" "$TMP/mirror"
cat > "$TMP/bin/mariadb-dump" <<'DUMP'
#!/usr/bin/env bash
printf 'CREATE TABLE synthetic_backup (id INT);\n'
DUMP
chmod +x "$TMP/bin/mariadb-dump"
export PATH="$TMP/bin:$PATH"
export BACKUP_DIR="$TMP/local" OFF_SERVER_BACKUP_DIR="$TMP/mirror"
export BACKUP_STATUS_FILE="$TMP/status.json" LOCK_FILE="$TMP/lock"
export BACKUP_ENCRYPTION_KEY_FILE="$TMP/key" BACKUP_ENCRYPTION_PASSPHRASE=''
export RESTIC_REPOSITORY='' GDRIVE_RCLONE_REMOTE='' MAX_RETAIN_COUNT=1
export DB_NAME=synthetic DB_USER=synthetic DB_PASS=''
openssl rand -hex 32 > "$BACKUP_ENCRYPTION_KEY_FILE"
chmod 600 "$BACKUP_ENCRYPTION_KEY_FILE"

bash "$ROOT/infra/scripts/backup-mariadb.sh" >/dev/null
first="$(find "$TMP/mirror" -maxdepth 1 -name '*.sql.gz.enc' -print -quit)"
[[ -n "$first" && -f "$first.sha256" && -f "$first.hmac" ]] || {
  echo 'FAIL: remote backup missing authenticated sidecar' >&2
  exit 1
}
VERIFY_STATUS_PATH="$TMP/verify.json" bash "$ROOT/infra/scripts/verify-backup.sh" "$first"

# Simulate corruption in the destination copy, not in local encryption.
cat > "$TMP/bin/cp" <<'TAMPER'
#!/usr/bin/env bash
/bin/cp "$@"
for arg in "$@"; do
  if [[ "$arg" == *.sql.gz.enc ]]; then
    printf 'tampered' >> "${OFF_SERVER_BACKUP_DIR}/$(basename "$arg")"
  fi
done
TAMPER
chmod +x "$TMP/bin/cp"
sleep 1
if bash "$ROOT/infra/scripts/backup-mariadb.sh" >/dev/null 2>&1; then
  echo 'FAIL: corrupted mirror reported success' >&2
  exit 1
fi
[[ -f "$first" && -f "$first.sha256" && -f "$first.hmac" ]]
VERIFY_STATUS_PATH="$TMP/verify.json" bash "$ROOT/infra/scripts/verify-backup.sh" "$first"
grep -q 'off_server_dir_sync_failed' "$BACKUP_STATUS_FILE"
rm -f "$TMP/bin/cp"

sleep 1
bash "$ROOT/infra/scripts/backup-mariadb.sh" >/dev/null
[[ ! -e "$first" && ! -e "$first.sha256" && ! -e "$first.hmac" ]]
second="$(find "$TMP/mirror" -maxdepth 1 -name '*.sql.gz.enc' -print -quit)"
[[ -n "$second" && -f "$second.sha256" && -f "$second.hmac" ]]
[[ "$(find "$TMP/mirror" -maxdepth 1 -name '*.sql.gz.enc' | wc -l)" -eq 1 ]]
[[ "$(find "$TMP/local" -maxdepth 1 -name '*.hmac' | wc -l)" -eq 1 ]]
VERIFY_STATUS_PATH="$TMP/verify.json" bash "$ROOT/infra/scripts/verify-backup.sh" "$second"

# A missing independent digest sidecar must not be reported as verified.
mv "$second.sha256" "$second.sha256.saved"
if VERIFY_STATUS_PATH="$TMP/verify.json" bash "$ROOT/infra/scripts/verify-backup.sh" "$second"; then
  echo 'FAIL: verifier accepted missing SHA-256 sidecar' >&2
  exit 1
fi
grep -q 'sha256_missing' "$TMP/verify.json"
mv "$second.sha256.saved" "$second.sha256"
echo 'BACKUP_MIRROR_INTEGRITY_PASS (synthetic dump)'
