#!/usr/bin/env bash
set -euo pipefail

# Real disposable MariaDB 10.11.19 integrity test for Prompt 004 (G-000004):
# - Verifies dry-run default, opt-in gates, host-id/expiry/HMAC/readback/held-catalog/
#   concurrent-rotation fail-closed refusal, and safe native PURGE BINARY LOGS TO
#   followed by real snapshot + binlog PITR replay with zero data loss.

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
MARIADBD_BIN="$(command -v mariadbd || command -v mysqld || true)"
MARIADB_BIN="$(command -v mariadb || command -v mysql || true)"
DUMP_BIN="$(command -v mariadb-dump || command -v mysqldump || true)"
BINLOG_BIN="$(command -v mariadb-binlog || command -v mysqlbinlog || true)"
INIT_DB_BIN="$(command -v mariadb-install-db || command -v mysql_install_db || true)"

if [[ -z "${MARIADBD_BIN}" || -z "${MARIADB_BIN}" || -z "${DUMP_BIN}" || -z "${BINLOG_BIN}" || -z "${INIT_DB_BIN}" ]]; then
  echo "SKIP: Real disposable MariaDB binaries not installed on this runner." >&2
  exit 0
fi

TMP="$(mktemp -d)"
MARIADBD_PID=""
cleanup() {
  if [[ -n "${MARIADBD_PID}" ]] && kill -0 "${MARIADBD_PID}" 2>/dev/null; then
    kill "${MARIADBD_PID}" 2>/dev/null || true
    wait "${MARIADBD_PID}" 2>/dev/null || true
  fi
  rm -rf "${TMP}"
}
trap cleanup EXIT

mkdir -p "${TMP}/datadir" "${TMP}/binlogs" "${TMP}/archive" "${TMP}/remote" "${TMP}/bin"

# Minimal local rclone shim with fault-injection flags for readback failure testing.
cat > "${TMP}/bin/rclone" <<'RCLONE'
#!/usr/bin/env bash
set -euo pipefail
case "$1" in
  copyto)
    if [[ "${*:4}" == *--ignore-existing* && -e "$3" ]]; then exit 0; fi
    cp "$2" "$3"
    ;;
  cat)
    if [[ "${TEST_REMOTE_OUTAGE:-}" == "true" ]]; then exit 1; fi
    cat "$2"
    if [[ "${TEST_REMOTE_CORRUPT:-}" == "true" && "$2" == *.gz.enc ]]; then printf 'corrupt'; fi
    ;;
  *) exit 99 ;;
esac
RCLONE
chmod +x "${TMP}/bin/rclone"
export PATH="${TMP}/bin:${PATH}"

# Initialize disposable MariaDB 10.11.19 instance.
"${INIT_DB_BIN}" --no-defaults --auth-root-authentication-method=normal \
  --datadir="${TMP}/datadir" >/dev/null 2>&1

SOCK="${TMP}/mariadb.sock"
"${MARIADBD_BIN}" --no-defaults \
  --datadir="${TMP}/datadir" \
  --socket="${SOCK}" \
  --skip-networking \
  --server-id=1 \
  --log-bin="${TMP}/binlogs/wifi-roam-bin" \
  --binlog-format=ROW \
  --binlog-row-image=FULL \
  --sync-binlog=1 \
  --binlog-expire-logs-seconds=0 \
  --max-binlog-size=104857600 \
  --log-error="${TMP}/mariadb.err" &
MARIADBD_PID=$!

for _ in $(seq 1 40); do
  if "${MARIADB_BIN}" --socket="${SOCK}" -u root -e "SELECT 1;" >/dev/null 2>&1; then
    break
  fi
  sleep 0.25
done
"${MARIADB_BIN}" --socket="${SOCK}" -u root -e "SELECT 1;" >/dev/null

db() {
  "${MARIADB_BIN}" --socket="${SOCK}" -u root -N -B -e "$1"
}

db "CREATE DATABASE pitr_src; CREATE TABLE pitr_src.ledger (id INT PRIMARY KEY, note VARCHAR(64));"
db "INSERT INTO pitr_src.ledger VALUES (1, 'before-anchor-log1');"
db "FLUSH BINARY LOGS;"
db "INSERT INTO pitr_src.ledger VALUES (2, 'before-anchor-log2');"
db "FLUSH BINARY LOGS;"

# Take an authenticated full snapshot anchored at wifi-roam-bin.000003.
export BACKUP_ENCRYPTION_KEY_FILE="${TMP}/backup.key"
export BACKUP_ENCRYPTION_PASSPHRASE=""
openssl rand -hex 32 > "${BACKUP_ENCRYPTION_KEY_FILE}"
chmod 600 "${BACKUP_ENCRYPTION_KEY_FILE}"
source "${ROOT}/infra/scripts/lib-backup-crypto.sh"

SNAPSHOT="${TMP}/anchor-000003.sql.gz.enc"
"${DUMP_BIN}" --socket="${SOCK}" -u root --single-transaction --master-data=2 --databases pitr_src \
  | gzip -c \
  | openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt -pass "file:${BACKUP_ENCRYPTION_KEY_FILE}" -out "${SNAPSHOT}"
sha256sum "${SNAPSHOT}" > "${SNAPSHOT}.sha256"
wifi_roam_compute_hmac_file "${SNAPSHOT}" "${SNAPSHOT}.hmac" "${BACKUP_ENCRYPTION_KEY_FILE}"

# Write post-snapshot data in log 000003 and log 000004, leaving 000005 active after ship.
db "INSERT INTO pitr_src.ledger VALUES (3, 'after-anchor-log3');"
db "FLUSH BINARY LOGS;"
db "INSERT INTO pitr_src.ledger VALUES (4, 'after-anchor-log4');"

# Socket-routed mariadb wrapper for ship-mariadb-binlogs.sh & rotation fault injection.
ROTATION_COUNTER="${TMP}/rotation.counter"
cat > "${TMP}/bin/mariadb" <<DBWRAP
#!/usr/bin/env bash
set -euo pipefail
filtered=()
for arg in "\$@"; do
  case "\$arg" in
    --host=*|--port=*) ;;
    *) filtered+=("\$arg") ;;
  esac
done
if [[ "\${TEST_INJECT_ROTATION:-}" == "true" && "\$*" == *"SHOW MASTER STATUS"* ]]; then
  c=0
  [[ -f "${ROTATION_COUNTER}" ]] && c="\$(cat "${ROTATION_COUNTER}")"
  c=\$((c + 1))
  printf '%s' "\$c" > "${ROTATION_COUNTER}"
  if (( c == 2 )); then
    "${MARIADB_BIN}" --protocol=socket --socket="${SOCK}" -u root -e "FLUSH BINARY LOGS;" >/dev/null
  fi
fi
exec "${MARIADB_BIN}" --protocol=socket --socket="${SOCK}" -u root "\${filtered[@]}"
DBWRAP
chmod +x "${TMP}/bin/mariadb"

export DB_SOCKET="${SOCK}"
export DB_USER="root"
export DB_PASS=""
export BINLOG_SOURCE_DIR="${TMP}/binlogs"
export BINLOG_ARCHIVE_DIR="${TMP}/archive"
export GDRIVE_BINLOG_REMOTE="${TMP}/remote"
export LOCK_FILE="${TMP}/binlog.lock"
export BINLOG_RECEIPT_FILE="${TMP}/archive/latest-host-receipt.json"
export BINLOG_HOST_ID="disposable-mariadb.test"
export BINLOG_RECOVERY_SNAPSHOT="${SNAPSHOT}"

# Ship logs 000001..000004 (shipper flushes 000004 -> 000005 becomes active) and emit signed receipt.
bash "${ROOT}/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null
unset BINLOG_RECOVERY_SNAPSHOT

# Backdate archives 000001 and 000002 to 10 days ago to satisfy the 7-day OD-20270102-BINLOG-RETENTION rule.
touch -d "10 days ago" "${TMP}/archive/wifi-roam-bin.000001.gz.enc" "${TMP}/archive/wifi-roam-bin.000002.gz.enc"

# 1. Default dry-run must NOT purge anything and must report cutoff=wifi-roam-bin.000003, eligible_count=2.
out="$(bash "${ROOT}/infra/scripts/purge-mariadb-binlogs-guarded.sh")"
[[ "${out}" == *"BINLOG_NATIVE_PURGE_DRY_RUN cutoff=wifi-roam-bin.000003 eligible_count=2 active=wifi-roam-bin.000005"* ]]
[[ "$(db 'SHOW BINARY LOGS;' | wc -l)" -eq 5 ]]

# 2. --execute without explicit opt-in gates must refuse with zero side effects.
if bash "${ROOT}/infra/scripts/purge-mariadb-binlogs-guarded.sh" --execute >/dev/null 2>&1; then
  echo "FAIL: --execute succeeded without opt-in env gates" >&2
  exit 1
fi
[[ "$(db 'SHOW BINARY LOGS;' | wc -l)" -eq 5 ]]

# 3. Stale/mismatched host_id must refuse.
if BINLOG_HOST_ID="wrong-host.test" bash "${ROOT}/infra/scripts/purge-mariadb-binlogs-guarded.sh" >/dev/null 2>&1; then
  echo "FAIL: mismatched host_id accepted" >&2
  exit 1
fi

# 4. Simulated remote outage and corrupt remote readback must refuse.
if TEST_REMOTE_OUTAGE=true bash "${ROOT}/infra/scripts/purge-mariadb-binlogs-guarded.sh" >/dev/null 2>&1; then
  echo "FAIL: remote outage accepted" >&2
  exit 1
fi
if TEST_REMOTE_CORRUPT=true bash "${ROOT}/infra/scripts/purge-mariadb-binlogs-guarded.sh" >/dev/null 2>&1; then
  echo "FAIL: corrupt remote readback accepted" >&2
  exit 1
fi

# 5. Tampered receipt must refuse.
cp "${BINLOG_RECEIPT_FILE}" "${TMP}/receipt.bak"
sed -i 's/disposable-mariadb.test/tampered-host.test/' "${BINLOG_RECEIPT_FILE}"
if bash "${ROOT}/infra/scripts/purge-mariadb-binlogs-guarded.sh" >/dev/null 2>&1; then
  echo "FAIL: tampered receipt accepted" >&2
  exit 1
fi
mv "${TMP}/receipt.bak" "${BINLOG_RECEIPT_FILE}"
chmod 600 "${BINLOG_RECEIPT_FILE}"

# 6. Held earlier snapshot catalog anchored at 000001 must prevent purging 000001..000005 (NOOP).
SNAP_EARLY="${TMP}/anchor-000001.sql.gz.enc"
printf "%s\n" "-- CHANGE MASTER TO MASTER_LOG_FILE='wifi-roam-bin.000001', MASTER_LOG_POS=4;" \
  | gzip -c \
  | openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt -pass "file:${BACKUP_ENCRYPTION_KEY_FILE}" -out "${SNAP_EARLY}"
sha256sum "${SNAP_EARLY}" > "${SNAP_EARLY}.sha256"
wifi_roam_compute_hmac_file "${SNAP_EARLY}" "${SNAP_EARLY}.hmac" "${BACKUP_ENCRYPTION_KEY_FILE}"
EARLY_CAT="$(python3 "${ROOT}/infra/scripts/recovery-binlog-chain.py" create "${SNAP_EARLY}" "${TMP}/archive" "wifi-roam-bin.000005")"
noop_out="$(bash "${ROOT}/infra/scripts/purge-mariadb-binlogs-guarded.sh")"
[[ "${noop_out}" == *"BINLOG_NATIVE_PURGE_NOOP"* ]]
rm -f "${EARLY_CAT}" "${EARLY_CAT}.hmac"

# 7. Concurrent rotation right before PURGE must refuse safely without purging.
rm -f "${ROTATION_COUNTER}"
if WR_ALLOW_NATIVE_BINLOG_PURGE=true \
   WR_BINLOG_RETENTION_POLICY_ID=OD-20270102-BINLOG-RETENTION \
   WR_EXTERNAL_PITR_VERIFIED=true \
   TEST_INJECT_ROTATION=true \
   bash "${ROOT}/infra/scripts/purge-mariadb-binlogs-guarded.sh" --execute >/dev/null 2>&1; then
  echo "FAIL: concurrent rotation did not abort native purge" >&2
  exit 1
fi
# 000001 and 000002 must still be present (now 6 logs including newly rotated 000006).
[[ "$(db 'SHOW BINARY LOGS;' | head -n 1 | awk '{print $1}')" == "wifi-roam-bin.000001" ]]

# Re-ship 000005..000006 so receipt/catalog align with active 000007, then execute guarded native purge!
BINLOG_RECOVERY_SNAPSHOT="${SNAPSHOT}" bash "${ROOT}/infra/scripts/ship-mariadb-binlogs.sh" >/dev/null
purge_out="$(
  WR_ALLOW_NATIVE_BINLOG_PURGE=true \
  WR_BINLOG_RETENTION_POLICY_ID=OD-20270102-BINLOG-RETENTION \
  WR_EXTERNAL_PITR_VERIFIED=true \
  bash "${ROOT}/infra/scripts/purge-mariadb-binlogs-guarded.sh" --execute
)"
[[ "${purge_out}" == *"BINLOG_NATIVE_PURGE_OK cutoff=wifi-roam-bin.000003 purged_count=2"* ]]

# Verify 000001 and 000002 are gone from MariaDB, while 000003..active remain intact.
remaining="$(db 'SHOW BINARY LOGS;' | awk '{print $1}')"
[[ "${remaining}" != *"wifi-roam-bin.000001"* && "${remaining}" != *"wifi-roam-bin.000002"* ]]
[[ "${remaining}" == *"wifi-roam-bin.000003"* && "${remaining}" == *"wifi-roam-bin.000004"* ]]

# Verify archived manifests and encrypted archives remain completely intact.
[[ -f "${TMP}/archive/wifi-roam-bin.000001.gz.enc" && -f "${TMP}/archive/wifi-roam-bin.000002.gz.enc" ]]

# 8. Real PITR anchor + binlog replay into a clean database after purge proves zero data loss.
db "DROP DATABASE pitr_src;"
openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass "file:${BACKUP_ENCRYPTION_KEY_FILE}" -in "${SNAPSHOT}" \
  | gzip -dc \
  | "${MARIADB_BIN}" --socket="${SOCK}" -u root
"${BINLOG_BIN}" "${TMP}/binlogs/wifi-roam-bin.000003" "${TMP}/binlogs/wifi-roam-bin.000004" \
  | "${MARIADB_BIN}" --socket="${SOCK}" -u root
row_count="$(db 'SELECT COUNT(*) FROM pitr_src.ledger;')"
[[ "${row_count}" -eq 4 ]]

echo "BINLOG_NATIVE_PURGE_INTEGRITY_PASS (real disposable MariaDB 10.11.19 + PITR replay verified)"
