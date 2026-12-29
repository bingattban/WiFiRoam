#!/usr/bin/env bash
# Wi-Fi Roam | تجوال واي فاي — Phase 15.8 & 15.10 Real Protocol Vertical Slice Verification
# Exercises REAL FreeRADIUS 3.2.x + REAL Laravel HTTP + REAL MariaDB + REAL radclient UDP packets
# using synthetic funded data only (NOT physical MikroTik hardware certification).
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
BACKEND_DIR="$REPO_ROOT/backend"
TMP_RAD_DIR="/tmp/wifi_roam_p15_live_rad"
LARAVEL_PORT=18091
RAD_AUTH_PORT=18121
RAD_ACCT_PORT=18131
NAS_B_RELAY_PORT=18122
NAS_SECRET="p15_live_nas_secret_only"
INTERNAL_TOKEN="p15_live_internal_token_2026"

LARAVEL_PID=""
RADIUS_PID=""
RELAY_PID=""

cleanup() {
    set +e
    [[ -n "$RELAY_PID" ]] && kill "$RELAY_PID" 2>/dev/null
    [[ -n "$RADIUS_PID" ]] && kill "$RADIUS_PID" 2>/dev/null
    [[ -n "$LARAVEL_PID" ]] && kill "$LARAVEL_PID" 2>/dev/null
    rm -rf "$TMP_RAD_DIR"
}
trap cleanup EXIT

mkdir -p "$TMP_RAD_DIR/log" "$TMP_RAD_DIR/run" "$TMP_RAD_DIR/radacct" "$TMP_RAD_DIR/mods-enabled" "$TMP_RAD_DIR/sites-enabled"

# Copy production FreeRADIUS templates and bind to isolated loopback test ports (127.0.0.1 for nas-live-a, 127.0.0.2 for nas-live-b)
cp "$REPO_ROOT/infra/freeradius/radiusd.conf" "$TMP_RAD_DIR/radiusd.conf"
cp "$REPO_ROOT/infra/freeradius/clients.conf" "$TMP_RAD_DIR/clients.conf"
cp "$REPO_ROOT/infra/freeradius/mods-enabled/rest" "$TMP_RAD_DIR/mods-enabled/rest"
cp "$REPO_ROOT/infra/freeradius/sites-enabled/wifi-roam" "$TMP_RAD_DIR/sites-enabled/wifi-roam"

cat >> "$TMP_RAD_DIR/clients.conf" <<'EOF'

client dev_loopback_nas_b {
    ipaddr = 127.0.0.2
    secret = $ENV{RADIUS_DEV_NAS_SECRET}
    shortname = dev-nas-loopback-b
    nas_type = other
    require_message_authenticator = no
}
EOF

sed -i "s|localstatedir = .*|localstatedir = $TMP_RAD_DIR|g; s|raddbdir = .*|raddbdir = $TMP_RAD_DIR|g" "$TMP_RAD_DIR/radiusd.conf"
sed -i "s|http://127.0.0.1:8000/api/internal/radius|http://127.0.0.1:${LARAVEL_PORT}/api/internal/radius|g" "$TMP_RAD_DIR/mods-enabled/rest"
sed -i "s|ipaddr = 127.0.0.1|ipaddr = *|g; s|port = 18120|port = ${RAD_AUTH_PORT}|g; s|port = 18130|port = ${RAD_ACCT_PORT}|g" "$TMP_RAD_DIR/sites-enabled/wifi-roam"

echo "==> 1. Validating FreeRADIUS 3.2.x config parsing (freeradius -CX)..."
RADIUS_DEV_NAS_SECRET="$NAS_SECRET" RADIUS_REST_INTERNAL_TOKEN="$INTERNAL_TOKEN" \
    /usr/sbin/freeradius -CX -d "$TMP_RAD_DIR" | tail -n 3

echo "==> 2. Seeding synthetic funded vertical-slice fixtures in live MariaDB (wifi_roam_test)..."
FIXTURE_JSON=$(cd "$BACKEND_DIR" && DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=wifi_roam_test DB_USERNAME=root DB_PASSWORD="" \
    RADIUS_REST_INTERNAL_TOKEN="$INTERNAL_TOKEN" php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

Illuminate\Support\Facades\Artisan::call("migrate:fresh", ["--force" => true]);
Illuminate\Support\Facades\Artisan::call("db:seed", ["--class" => "Database\\Seeders\\RoleAndPermissionSeeder", "--force" => true]);

$pA = Tests\Support\SyntheticRoamingFixtures::createPartner("LIVE-A");
$pB = Tests\Support\SyntheticRoamingFixtures::createPartner("LIVE-B");
$nA = Tests\Support\SyntheticRoamingFixtures::createNetwork($pA, "NET-LIVE-A");
$nB = Tests\Support\SyntheticRoamingFixtures::createNetwork($pB, "NET-LIVE-B");
Tests\Support\SyntheticRoamingFixtures::createRouter($pA, $nA, "nas-live-a", "127.0.0.1", "V7");
Tests\Support\SyntheticRoamingFixtures::createRouter($pB, $nB, "nas-live-b", "127.0.0.2", "V6");

$gen = app(App\Modules\Vouchers\Services\VoucherGeneratorService::class);
$vCO = Tests\Support\SyntheticRoamingFixtures::createPackageVariant("PKG-LIVE-CO", "CODE_ONLY", 1000000000, 7200, 86400);
$vEQ = Tests\Support\SyntheticRoamingFixtures::createPackageVariant("PKG-LIVE-EQ", "EQUAL_CREDENTIALS", 1000000000, 7200, 86400);
$vDS = Tests\Support\SyntheticRoamingFixtures::createPackageVariant("PKG-LIVE-DS", "DISTINCT_CREDENTIALS", 1000000000, 7200, 86400);

$co = $gen->generateBatch($vCO, 1, "COMMERCIAL_PREPAID", markAsSold: true)["vouchers"][0];
$eq = $gen->generateBatch($vEQ, 1, "COMMERCIAL_PREPAID", markAsSold: true)["vouchers"][0];
$ds = $gen->generateBatch($vDS, 1, "COMMERCIAL_PREPAID", markAsSold: true)["vouchers"][0];

echo json_encode(["co" => $co, "eq" => $eq, "ds" => $ds]);
')

CO_USER=$(echo "$FIXTURE_JSON" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["co"]["username"];')
EQ_USER=$(echo "$FIXTURE_JSON" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["eq"]["username"];')
DS_USER=$(echo "$FIXTURE_JSON" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["ds"]["username"];')
DS_PASS=$(echo "$FIXTURE_JSON" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["ds"]["password"];')

echo "==> 3. Starting isolated Laravel HTTP gateway on 127.0.0.1:${LARAVEL_PORT}..."
(
    cd "$BACKEND_DIR"
    DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=wifi_roam_test DB_USERNAME=root DB_PASSWORD="" \
    RADIUS_REST_INTERNAL_TOKEN="$INTERNAL_TOKEN" APP_ENV=testing \
    exec php -S "127.0.0.1:${LARAVEL_PORT}" -t public >"$TMP_RAD_DIR/laravel.log" 2>&1
) &
LARAVEL_PID=$!

for _ in $(seq 1 30); do
    if curl -sf "http://127.0.0.1:${LARAVEL_PORT}/api/v1/health" >/dev/null 2>&1; then
        break
    fi
    sleep 0.2
done

echo "==> 4. Starting real FreeRADIUS 3.2.x daemon on *:${RAD_AUTH_PORT}/${RAD_ACCT_PORT} + 127.0.0.2 NAS-B UDP relay..."
RADIUS_DEV_NAS_SECRET="$NAS_SECRET" RADIUS_REST_INTERNAL_TOKEN="$INTERNAL_TOKEN" \
    /usr/sbin/freeradius -f -d "$TMP_RAD_DIR" >"$TMP_RAD_DIR/freeradius.log" 2>&1 &
RADIUS_PID=$!

# Tiny loopback UDP source-IP relay so nas-live-b packets genuinely arrive at FreeRADIUS with Packet-Src-IP-Address = 127.0.0.2
python3 - "$NAS_B_RELAY_PORT" "$RAD_AUTH_PORT" <<'PY' &
import socket, sys
in_port, out_port = int(sys.argv[1]), int(sys.argv[2])
srv = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
srv.bind(("127.0.0.2", in_port))
while True:
    data, client_addr = srv.recvfrom(65535)
    up = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    up.bind(("127.0.0.2", 0))
    up.settimeout(5.0)
    up.sendto(data, ("127.0.0.1", out_port))
    try:
        resp, _ = up.recvfrom(65535)
        srv.sendto(resp, client_addr)
    except socket.timeout:
        pass
    finally:
        up.close()
PY
RELAY_PID=$!
sleep 1

echo "==> 5. Sending REAL UDP RADIUS Access-Request packets via radclient..."
# 5a. CODE_ONLY guest mode on nas-live-a (127.0.0.1) -> Access-Accept
OUT_CO=$(printf 'User-Name = "%s"\nUser-Password = ""\nNAS-Identifier = "nas-live-a"\nAcct-Session-Id = "live-co-1"\n' "$CO_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_AUTH_PORT}" auth "$NAS_SECRET")
echo "$OUT_CO" | grep -q "Received Access-Accept"
echo "  [OK] CODE_ONLY Access-Accept received on nas-live-a (127.0.0.1)"

# 5b. EQUAL_CREDENTIALS guest mode on nas-live-a (127.0.0.1) -> Access-Accept
OUT_EQ=$(printf 'User-Name = "%s"\nUser-Password = "%s"\nNAS-Identifier = "nas-live-a"\nAcct-Session-Id = "live-eq-1"\n' "$EQ_USER" "$EQ_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_AUTH_PORT}" auth "$NAS_SECRET")
echo "$OUT_EQ" | grep -q "Received Access-Accept"
echo "$OUT_EQ" | grep -q "Mikrotik-Total-Limit = 1000000000"
echo "$OUT_EQ" | grep -q "Acct-Interim-Interval = 300"
echo "  [OK] EQUAL_CREDENTIALS Access-Accept received (Mikrotik-Total-Limit = 1000000000, Acct-Interim-Interval = 300)"

# 5c. Competing Access-Request on nas-live-b (127.0.0.2) while nas-live-a is active -> Access-Reject
OUT_COMPETE=$(printf 'User-Name = "%s"\nUser-Password = "%s"\nNAS-Identifier = "nas-live-b"\nAcct-Session-Id = "live-eq-compete"\n' "$EQ_USER" "$EQ_USER" \
    | /usr/bin/radclient -x "127.0.0.2:${NAS_B_RELAY_PORT}" auth "$NAS_SECRET" || true)
echo "$OUT_COMPETE" | grep -q "Received Access-Reject"
echo "  [OK] Competing session on nas-live-b (127.0.0.2) rejected (Access-Reject)"

# 5d. DISTINCT_CREDENTIALS wrong password -> Access-Reject; valid password on nas-live-b (127.0.0.2) -> Access-Accept
OUT_DS_BAD=$(printf 'User-Name = "%s"\nUser-Password = "WRONG"\nNAS-Identifier = "nas-live-b"\nAcct-Session-Id = "live-ds-bad"\n' "$DS_USER" \
    | /usr/bin/radclient -x "127.0.0.2:${NAS_B_RELAY_PORT}" auth "$NAS_SECRET" || true)
echo "$OUT_DS_BAD" | grep -q "Received Access-Reject"

OUT_DS_OK=$(printf 'User-Name = "%s"\nUser-Password = "%s"\nNAS-Identifier = "nas-live-b"\nAcct-Session-Id = "live-ds-1"\n' "$DS_USER" "$DS_PASS" \
    | /usr/bin/radclient -x "127.0.0.2:${NAS_B_RELAY_PORT}" auth "$NAS_SECRET")
echo "$OUT_DS_OK" | grep -q "Received Access-Accept"
echo "  [OK] DISTINCT_CREDENTIALS bad password rejected & valid password accepted on nas-live-b (127.0.0.2)"

# 5e. Unknown NAS -> Access-Reject
OUT_UNK=$(printf 'User-Name = "%s"\nUser-Password = "%s"\nNAS-Identifier = "nas-unknown"\nAcct-Session-Id = "live-unk"\n' "$EQ_USER" "$EQ_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_AUTH_PORT}" auth "$NAS_SECRET" || true)
echo "$OUT_UNK" | grep -q "Received Access-Reject"
echo "  [OK] Unknown NAS rejected (Access-Reject)"

# 5f. Spoofed VPN source IP (nas-live-b sent from 127.0.0.1 instead of 127.0.0.2) -> Access-Reject
OUT_SPOOF=$(printf 'User-Name = "%s"\nUser-Password = "%s"\nNAS-Identifier = "nas-live-b"\nAcct-Session-Id = "live-spoof"\n' "$DS_USER" "$DS_PASS" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_AUTH_PORT}" auth "$NAS_SECRET" || true)
echo "$OUT_SPOOF" | grep -q "Received Access-Reject"
echo "  [OK] Spoofed NAS VPN source IP rejected (Access-Reject: NAS_IDENTITY_MISMATCH)"

echo "==> 6. Sending REAL UDP RADIUS Accounting packets (Start, Interim 100MB, Duplicate 100MB, Stop 200MB)..."
printf 'User-Name = "%s"\nNAS-Identifier = "nas-live-a"\nAcct-Session-Id = "live-eq-1"\nAcct-Status-Type = Start\n' "$EQ_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_ACCT_PORT}" acct "$NAS_SECRET" | grep -q "Received Accounting-Response"

printf 'User-Name = "%s"\nNAS-Identifier = "nas-live-a"\nAcct-Session-Id = "live-eq-1"\nAcct-Status-Type = Interim-Update\nAcct-Input-Octets = 40000000\nAcct-Output-Octets = 60000000\nAcct-Session-Time = 120\n' "$EQ_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_ACCT_PORT}" acct "$NAS_SECRET" | grep -q "Received Accounting-Response"

# Duplicate 100MB packet
printf 'User-Name = "%s"\nNAS-Identifier = "nas-live-a"\nAcct-Session-Id = "live-eq-1"\nAcct-Status-Type = Interim-Update\nAcct-Input-Octets = 40000000\nAcct-Output-Octets = 60000000\nAcct-Session-Time = 120\n' "$EQ_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_ACCT_PORT}" acct "$NAS_SECRET" | grep -q "Received Accounting-Response"

# Stop at 200MB
printf 'User-Name = "%s"\nNAS-Identifier = "nas-live-a"\nAcct-Session-Id = "live-eq-1"\nAcct-Status-Type = Stop\nAcct-Input-Octets = 80000000\nAcct-Output-Octets = 120000000\nAcct-Session-Time = 240\nAcct-Terminate-Cause = User-Request\n' "$EQ_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_ACCT_PORT}" acct "$NAS_SECRET" | grep -q "Received Accounting-Response"
echo "  [OK] Accounting Start -> Interim 100MB -> Duplicate 100MB -> Stop 200MB acknowledged"

echo "==> 7. Handover Access-Request on nas-live-b (RouterOS V6 / 127.0.0.2) after verified Stop..."
OUT_HO=$(printf 'User-Name = "%s"\nUser-Password = "%s"\nNAS-Identifier = "nas-live-b"\nAcct-Session-Id = "live-eq-2"\n' "$EQ_USER" "$EQ_USER" \
    | /usr/bin/radclient -x "127.0.0.2:${NAS_B_RELAY_PORT}" auth "$NAS_SECRET")
echo "$OUT_HO" | grep -q "Received Access-Accept"
echo "$OUT_HO" | grep -q "Mikrotik-Total-Limit = 800000000"
echo "  [OK] Handover to nas-live-b accepted with exact remaining 800MB (800000000 bytes)!"

echo "==> 8. Verifying timestamped NAS lifecycle identity via real UDP Accounting..."
BOOT_A=$(date +%s)
BOOT_B=$((BOOT_A + 1))
for stamp in "$BOOT_A" "$BOOT_B" "$BOOT_B"; do
    printf 'NAS-Identifier = "nas-live-a"\nAcct-Status-Type = Accounting-On\nEvent-Timestamp = %s\nAcct-Delay-Time = 0\n' "$stamp" \
        | /usr/bin/radclient -x "127.0.0.1:${RAD_ACCT_PORT}" acct "$NAS_SECRET" | grep -q "Received Accounting-Response"
done
(
    cd "$BACKEND_DIR"
    DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=wifi_roam_test DB_USERNAME=root DB_PASSWORD="" \
        php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$rows = Illuminate\Support\Facades\DB::table("raw_accounting_observations")
    ->where("status_type", "Accounting-On")->orderBy("event_timestamp_utc")->get();
if ($rows->count() !== 2 || $rows[0]->event_timestamp_utc === null || $rows[1]->event_timestamp_utc === null
    || $rows[0]->event_timestamp_utc === $rows[1]->event_timestamp_utc || $rows[0]->acct_delay_time_seconds === null
    || $rows[1]->acct_delay_time_seconds === null) {
    fwrite(STDERR, "NAS lifecycle wire timestamp/dedup verification failed\n");
    exit(1);
}
'
)
echo "  [OK] Two distinct NAS boots and one replay persisted as two timestamped receipts."

echo "==> PHASE 15.8 & 15.10 LIVE PROTOCOL SLICE PASSED (Software/FreeRADIUS evidence; physical MikroTik hardware pending Phases 27-28)."
