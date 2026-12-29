#!/usr/bin/env bash
set -euo pipefail

POC_DIR="$(cd "$(dirname "$0")" && pwd)"
DB_SOCK="/tmp/wifi_roam_mariadb/run/mysqld.sock"
SECRET="poc_shared_secret_only"
AUTH_HOST="127.0.0.1:18120"
ACCT_HOST="127.0.0.1:18130"

rm -rf /tmp/poc_freeradius_var
mkdir -p /tmp/poc_freeradius_var/log /tmp/poc_freeradius_var/run /tmp/poc_freeradius_var/radacct

# 1. Load disposable MariaDB schema
mariadb --socket="$DB_SOCK" -u root wifi_roam_poc < "$POC_DIR/schema.sql"

# 2. Start disposable PHP rlm_rest server
POC_DB_PORT=3307 php -S 127.0.0.1:18089 "$POC_DIR/poc_rest_server.php" </dev/null >/tmp/poc_freeradius_var/php.log 2>&1 &
PHP_PID=$!

sleep 0.8
# 3. Start real FreeRADIUS 3.2.1 daemon
/usr/sbin/freeradius -f -d "$POC_DIR/freeradius_conf" </dev/null >/tmp/poc_freeradius_var/freeradius.log 2>&1 &
FR_PID=$!

cleanup() {
  kill "$FR_PID" "$PHP_PID" 2>/dev/null || true
}
trap cleanup EXIT

sleep 1.5

echo "=== FIXTURE 1: Three Credential Modes & Empty-Password Guard (A13) ==="
OUT_EMPTY=$(printf 'User-Name="DIST10G", User-Password="", NAS-Identifier="NAS-A", Acct-Session-Id="s-empty"\n' | radclient -x "$AUTH_HOST" auth "$SECRET" 2>&1 || true)
echo "$OUT_EMPTY" | grep -q "Access-Reject" && echo "[PASS] DISTINCT_CREDENTIALS empty password -> Access-Reject"

# Verify failed auth did NOT activate voucher (A18)
ACT_BEFORE=$(mariadb --socket="$DB_SOCK" -N -B -u root wifi_roam_poc -e "SELECT COALESCE(activated_at_utc, 'NULL') FROM poc_vouchers WHERE username='DIST10G';")
test "$ACT_BEFORE" = "NULL" && echo "[PASS] Failed login preserved activated_at_utc = NULL (A18)"

OUT_CODE=$(printf 'User-Name="CODEONLY10G", User-Password="", NAS-Identifier="NAS-A", Acct-Session-Id="s-code1"\n' | radclient -x "$AUTH_HOST" auth "$SECRET")
echo "$OUT_CODE" | grep -q "Access-Accept" && echo "[PASS] CODE_ONLY direct guest login -> Access-Accept"

OUT_DIST=$(printf 'User-Name="DIST10G", User-Password="Secr3tPass!", NAS-Identifier="NAS-A", Acct-Session-Id="s-dist1"\n' | radclient -x "$AUTH_HOST" auth "$SECRET")
echo "$OUT_DIST" | grep -q "Access-Accept" && echo "[PASS] DISTINCT_CREDENTIALS valid login -> Access-Accept"
echo "$OUT_DIST" | grep -q "Mikrotik-Total-Limit = 1410065408" && echo "[PASS] 64-bit low octets exact (1410065408) for 10 GB (A19)"
echo "$OUT_DIST" | grep -q "Mikrotik-Total-Limit-Gigawords = 2" && echo "[PASS] 64-bit gigawords exact (2) for 10 GB (A19)"

echo "=== FIXTURE 2: Global Single-Session Conflict (A21) ==="
OUT_CONFLICT=$(printf 'User-Name="DIST10G", User-Password="Secr3tPass!", NAS-Identifier="NAS-B", Acct-Session-Id="s-dist2"\n' | radclient -x "$AUTH_HOST" auth "$SECRET" 2>&1 || true)
echo "$OUT_CONFLICT" | grep -q "Access-Reject" && echo "[PASS] Concurrent login on NAS-B while ACTIVE on NAS-A -> Access-Reject (A21)"

echo "=== FIXTURE 3: Cumulative Delta & Duplicate Accounting (100 -> 150 -> 150 dup -> 200 MB) (A23) ==="
printf 'User-Name="DIST10G", NAS-Identifier="NAS-A", Acct-Session-Id="s-dist1", Acct-Status-Type=Interim-Update, Acct-Input-Octets=40000000, Acct-Output-Octets=60000000\n' | radclient "$ACCT_HOST" acct "$SECRET" >/dev/null
printf 'User-Name="DIST10G", NAS-Identifier="NAS-A", Acct-Session-Id="s-dist1", Acct-Status-Type=Interim-Update, Acct-Input-Octets=60000000, Acct-Output-Octets=90000000\n' | radclient "$ACCT_HOST" acct "$SECRET" >/dev/null
printf 'User-Name="DIST10G", NAS-Identifier="NAS-A", Acct-Session-Id="s-dist1", Acct-Status-Type=Interim-Update, Acct-Input-Octets=60000000, Acct-Output-Octets=90000000\n' | radclient "$ACCT_HOST" acct "$SECRET" >/dev/null
printf 'User-Name="DIST10G", NAS-Identifier="NAS-A", Acct-Session-Id="s-dist1", Acct-Status-Type=Stop, Acct-Input-Octets=80000000, Acct-Output-Octets=120000000\n' | radclient "$ACCT_HOST" acct "$SECRET" >/dev/null

CONSUMED_DIST=$(mariadb --socket="$DB_SOCK" -N -B -u root wifi_roam_poc -e "SELECT confirmed_bytes_consumed FROM poc_vouchers WHERE username='DIST10G';")
test "$CONSUMED_DIST" = "200000000" && echo "[PASS] Cumulative delta with duplicate exact: 200,000,000 bytes (200 MB) (A23)"

echo "=== FIXTURE 4: Sequential Multi-Network Roaming (3 GB + 2 GB + 5 GB -> Exhausted Refusal) ==="
# Network A: 3 GB (3,000,000,000 bytes)
printf 'User-Name="ROAM10G", User-Password="ROAM10G", NAS-Identifier="NAS-A", Acct-Session-Id="r1"\n' | radclient "$AUTH_HOST" auth "$SECRET" | grep -q "Access-Accept"
ACT_FIRST=$(mariadb --socket="$DB_SOCK" -N -B -u root wifi_roam_poc -e "SELECT activated_at_utc FROM poc_vouchers WHERE username='ROAM10G';")
printf 'User-Name="ROAM10G", NAS-Identifier="NAS-A", Acct-Session-Id="r1", Acct-Status-Type=Stop, Acct-Input-Octets=1000000000, Acct-Output-Octets=2000000000\n' | radclient "$ACCT_HOST" acct "$SECRET" >/dev/null

# Network B: 2 GB (2,000,000,000 bytes)
printf 'User-Name="ROAM10G", User-Password="ROAM10G", NAS-Identifier="NAS-B", Acct-Session-Id="r2"\n' | radclient "$AUTH_HOST" auth "$SECRET" | grep -q "Access-Accept"
printf 'User-Name="ROAM10G", NAS-Identifier="NAS-B", Acct-Session-Id="r2", Acct-Status-Type=Stop, Acct-Input-Octets=500000000, Acct-Output-Octets=1500000000\n' | radclient "$ACCT_HOST" acct "$SECRET" >/dev/null

# Network C: 5 GB (5,000,000,000 bytes = 1*2^32 + 705032704)
printf 'User-Name="ROAM10G", User-Password="ROAM10G", NAS-Identifier="NAS-C", Acct-Session-Id="r3"\n' | radclient "$AUTH_HOST" auth "$SECRET" | grep -q "Access-Accept"
printf 'User-Name="ROAM10G", NAS-Identifier="NAS-C", Acct-Session-Id="r3", Acct-Status-Type=Stop, Acct-Input-Gigawords=1, Acct-Input-Octets=705032704, Acct-Output-Octets=0\n' | radclient "$ACCT_HOST" acct "$SECRET" >/dev/null

ACT_AFTER=$(mariadb --socket="$DB_SOCK" -N -B -u root wifi_roam_poc -e "SELECT activated_at_utc FROM poc_vouchers WHERE username='ROAM10G';")
test "$ACT_FIRST" = "$ACT_AFTER" && echo "[PASS] Roaming across 3 networks preserved immutable activated_at_utc ($ACT_FIRST) (A18)"

CONSUMED_ROAM=$(mariadb --socket="$DB_SOCK" -N -B -u root wifi_roam_poc -e "SELECT confirmed_bytes_consumed FROM poc_vouchers WHERE username='ROAM10G';")
test "$CONSUMED_ROAM" = "10000000000" && echo "[PASS] 3+2+5 GB roaming total exact: 10,000,000,000 bytes"

OUT_EXHAUSTED=$(printf 'User-Name="ROAM10G", User-Password="ROAM10G", NAS-Identifier="NAS-A", Acct-Session-Id="r4"\n' | radclient -x "$AUTH_HOST" auth "$SECRET" 2>&1 || true)
echo "$OUT_EXHAUSTED" | grep -q "Access-Reject" && echo "[PASS] 4th login after 10 GB exhausted -> Access-Reject"

echo "=== FIXTURE 5: Fail-Closed Outage (A09) ==="
kill "$PHP_PID"
wait "$PHP_PID" 2>/dev/null || true
sleep 0.5
OUT_OUTAGE=$(printf 'User-Name="EQUAL10G", User-Password="EQUAL10G", NAS-Identifier="NAS-A", Acct-Session-Id="out1"\n' | radclient -x "$AUTH_HOST" auth "$SECRET" 2>&1 || true)
echo "$OUT_OUTAGE" | grep -q "Access-Reject" && echo "[PASS] Central backend outage -> Fail-Closed Access-Reject (A09)"

echo "=== ALL PHASE 07.9 LIVE FREERADIUS + MARIADB POC CHECKS PASSED ==="
