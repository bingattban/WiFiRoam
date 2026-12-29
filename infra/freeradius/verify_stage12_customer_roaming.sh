#!/usr/bin/env bash
# Wi-Fi Roam | تجوال واي فاي — Stage 12 Live FreeRADIUS 3.2.x + Customer Wallet Purchasing + Multi-Network Roaming Qualification
# Exercises REAL FreeRADIUS 3.2.x + REAL Laravel rlm_rest HTTP gateway + REAL MariaDB 10.11 + REAL radclient UDP 1812/1813 packets
# with per-device distinct RADIUS secrets across two independent participating networks (RouterOS v7 & v6 simulated NAS peers).
# NOTE: This certifies the real FreeRADIUS/Laravel/MariaDB protocol stack in an isolated Linux environment.
# Physical MikroTik RouterOS v6/v7 hardware & live Starlink/CGNAT WAN qualification remain separate field gates (BLOCKED here).
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
BACKEND_DIR="${WIFI_ROAM_BACKEND_DIR:-$REPO_ROOT/backend}"
TMP_RAD_DIR="/tmp/wifi_roam_s12_live_rad"
LARAVEL_PORT=18092
RAD_AUTH_PORT=18125
RAD_ACCT_PORT=18135
NAS_B_AUTH_RELAY_PORT=18126
NAS_B_ACCT_RELAY_PORT=18136

# Ephemeral synthetic secrets (never real production credentials)
NAS_SECRET_A="s12_ephemeral_nas_v7_secret_only"
NAS_SECRET_B="s12_ephemeral_nas_v6_secret_only"
INTERNAL_TOKEN="s12_ephemeral_internal_rest_token"

LARAVEL_PID=""
RADIUS_PID=""
RELAY_AUTH_PID=""
RELAY_ACCT_PID=""

cleanup() {
    set +e
    [[ -n "$RELAY_AUTH_PID" ]] && kill "$RELAY_AUTH_PID" 2>/dev/null
    [[ -n "$RELAY_ACCT_PID" ]] && kill "$RELAY_ACCT_PID" 2>/dev/null
    [[ -n "$RADIUS_PID" ]] && kill "$RADIUS_PID" 2>/dev/null
    [[ -n "$LARAVEL_PID" ]] && kill "$LARAVEL_PID" 2>/dev/null
    rm -rf "$TMP_RAD_DIR"
}
trap cleanup EXIT

mkdir -p "$TMP_RAD_DIR/log" "$TMP_RAD_DIR/run" "$TMP_RAD_DIR/radacct" "$TMP_RAD_DIR/mods-enabled" "$TMP_RAD_DIR/sites-enabled"

cp "$REPO_ROOT/infra/freeradius/radiusd.conf" "$TMP_RAD_DIR/radiusd.conf"
cp "$REPO_ROOT/infra/freeradius/mods-enabled/rest" "$TMP_RAD_DIR/mods-enabled/rest"
cp "$REPO_ROOT/infra/freeradius/sites-enabled/wifi-roam" "$TMP_RAD_DIR/sites-enabled/wifi-roam"

# Per-device /32 clients with DISTINCT per-router RADIUS secrets (zero shared subnet secret)
cat > "$TMP_RAD_DIR/clients.conf" <<'EOF'
client nas_s12_v7_net_a {
    ipaddr = 127.0.0.1
    secret = $ENV{RADIUS_S12_SECRET_A}
    shortname = nas-s12-v7
    nas_type = other
    require_message_authenticator = no
}

client nas_s12_v6_net_b {
    ipaddr = 127.0.0.2
    secret = $ENV{RADIUS_S12_SECRET_B}
    shortname = nas-s12-v6
    nas_type = other
    require_message_authenticator = no
}
EOF

sed -i "s|localstatedir = .*|localstatedir = $TMP_RAD_DIR|g; s|raddbdir = .*|raddbdir = $TMP_RAD_DIR|g" "$TMP_RAD_DIR/radiusd.conf"
sed -i "s|http://127.0.0.1:8000/api/internal/radius|http://127.0.0.1:${LARAVEL_PORT}/api/internal/radius|g" "$TMP_RAD_DIR/mods-enabled/rest"
sed -i "s|ipaddr = 127.0.0.1|ipaddr = *|g; s|port = 18120|port = ${RAD_AUTH_PORT}|g; s|port = 18130|port = ${RAD_ACCT_PORT}|g" "$TMP_RAD_DIR/sites-enabled/wifi-roam"

echo "==> 1. Validating FreeRADIUS 3.2.x configuration (freeradius -CX)..."
RADIUS_S12_SECRET_A="$NAS_SECRET_A" RADIUS_S12_SECRET_B="$NAS_SECRET_B" RADIUS_REST_INTERNAL_TOKEN="$INTERNAL_TOKEN" \
    /usr/sbin/freeradius -CX -d "$TMP_RAD_DIR" | tail -n 3

echo "==> 2. Seeding Stage 12 Customer Wallet -> FIFO Purchase -> 2-Network Fixtures in Live MariaDB..."
FIXTURE_JSON=$(cd "$BACKEND_DIR" && DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=wifi_roam_test DB_USERNAME=root DB_PASSWORD="" \
    RADIUS_REST_INTERNAL_TOKEN="$INTERNAL_TOKEN" php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

Illuminate\Support\Facades\Artisan::call("migrate:fresh", ["--force" => true]);
Illuminate\Support\Facades\Artisan::call("db:seed", ["--class" => "Database\\Seeders\\RoleAndPermissionSeeder", "--force" => true]);
config(["wifi_roam.release_access.customer_accounts_enabled" => true]);

$admin = App\Models\User::factory()->create(["name" => "S12 Admin", "email" => "s12-admin@example.test", "status" => "ACTIVE"]);
$adminRole = Illuminate\Support\Facades\DB::table("roles")->where("slug", "super_admin")->value("id");
Illuminate\Support\Facades\DB::table("role_user")->insert(["user_id" => $admin->id, "role_id" => $adminRole]);

$customer = App\Models\User::factory()->create(["name" => "S12 Customer", "email" => "s12-cust@example.test", "status" => "ACTIVE"]);
$custRole = Illuminate\Support\Facades\DB::table("roles")->where("slug", "customer_account")->value("id");
Illuminate\Support\Facades\DB::table("role_user")->insert(["user_id" => $customer->id, "role_id" => $custRole]);

$pA = Tests\Support\SyntheticRoamingFixtures::createPartner("S12-NET-A");
$pB = Tests\Support\SyntheticRoamingFixtures::createPartner("S12-NET-B");
$nA = Tests\Support\SyntheticRoamingFixtures::createNetwork($pA, "NET-S12-A");
$nB = Tests\Support\SyntheticRoamingFixtures::createNetwork($pB, "NET-S12-B");
Tests\Support\SyntheticRoamingFixtures::createRouter($pA, $nA, "nas-s12-v7", "127.0.0.1", "V7");
Tests\Support\SyntheticRoamingFixtures::createRouter($pB, $nB, "nas-s12-v6", "127.0.0.2", "V6");

// Configure tariffs & 20% platform commission for both partners
$tariffs = app(App\Modules\Billing\Services\TariffManagerService::class);
$now = Illuminate\Support\Carbon::now("UTC");
$tariffs->publishTariffVersion($pA, null, "100.0000", "YER", $now->copy()->subDay(), (int) $admin->id);
$tariffs->publishPlatformCommissionRule("20.0000", "0.0000", "YER", $now->copy()->subDay(), $pA);
$tariffs->publishTariffVersion($pB, null, "100.0000", "YER", $now->copy()->subDay(), (int) $admin->id);
$tariffs->publishPlatformCommissionRule("20.0000", "0.0000", "YER", $now->copy()->subDay(), $pB);

// Create 10 GB commercial package (10,000,000,000 bytes -> exercises 64-bit Mikrotik-Total-Limit-Gigawords = 2!)
$pkgMgr = app(App\Modules\Packages\Services\PackageManagerService::class);
$pkg = $pkgMgr->createPackageWithInitialVersion([
    "code" => "PKG-S12-10GB",
    "name_en" => "Stage 12 10GB Roaming Card",
    "name_ar" => "بطاقة تجوال 10 جيجابايت",
    "data_limit_bytes" => 10_000_000_000,
    "time_limit_seconds" => 86400,
    "validity_duration_seconds" => 86400,
    "rate_limit_up_kbps" => 4096,
    "rate_limit_down_kbps" => 10240,
    "credential_mode" => "EQUAL_CREDENTIALS",
    "list_price" => "1000.0000",
    "currency_code" => "YER",
], (int) $admin->id);

$gen = app(App\Modules\Vouchers\Services\VoucherGeneratorService::class);
// Batch 1: UNAPPROVED (must be rejected on auth)
$unapprovedBatch = $gen->generateBatch((int) $pkg["version_id"], 1, "COMMERCIAL_PREPAID", actorUserId: (int) $admin->id);
$unapprovedCard = $unapprovedBatch["vouchers"][0];

// Batch 2: APPROVED (6 cards: 1 purchased by customer, 1 unallocated, 1 suspended, 1 revoked, 1 expired, 1 exhausted)
$approvedBatch = $gen->generateBatch((int) $pkg["version_id"], 6, "COMMERCIAL_PREPAID", actorUserId: (int) $admin->id);
app(App\Modules\Vouchers\Services\CustomerInventoryApprovalService::class)
    ->approveBatchForCustomerPurchase((int) $approvedBatch["batch_id"], (int) $admin->id);

// Customer funds wallet & purchases 1 card via FIFO
app(App\Modules\Customers\Services\CustomerWalletService::class)
    ->fundWalletByAdmin((int) $customer->id, "5000.0000", "S12-FUND-01", "s12-fund-idem-01", (int) $admin->id);
$purchase = app(App\Modules\Customers\Services\CustomerCardPurchaseService::class)
    ->purchaseCard((int) $customer->id, (int) $pkg["package_id"], "s12-buy-idem-01", 1);

$purchasedCard = $purchase["cards"][0];
$unallocatedCard = $approvedBatch["vouchers"][1];
$suspendedCard = $approvedBatch["vouchers"][2];
$revokedCard = $approvedBatch["vouchers"][3];
$expiredCard = $approvedBatch["vouchers"][4];
$exhaustedCard = $approvedBatch["vouchers"][5];

Illuminate\Support\Facades\DB::table("vouchers")->where("id", $suspendedCard["id"])->update(["status" => "SUSPENDED"]);
Illuminate\Support\Facades\DB::table("vouchers")->where("id", $revokedCard["id"])->update(["status" => "REVOKED"]);
Illuminate\Support\Facades\DB::table("vouchers")->where("id", $expiredCard["id"])->update([
    "status" => "EXPIRED",
    "activated_at_utc" => $now->copy()->subDays(2)->format("Y-m-d H:i:s.u"),
    "expires_at_utc" => $now->copy()->subHour()->format("Y-m-d H:i:s.u"),
]);
Illuminate\Support\Facades\DB::table("vouchers")->where("id", $exhaustedCard["id"])->update(["status" => "EXHAUSTED"]);
Illuminate\Support\Facades\DB::table("voucher_quotas")->where("voucher_id", $exhaustedCard["id"])->update(["confirmed_bytes_consumed" => 10_000_000_000]);

echo json_encode([
    "purchased_user" => $purchasedCard["username"],
    "purchased_id" => $purchasedCard["voucher_id"],
    "unapproved_user" => $unapprovedCard["username"],
    "unallocated_user" => $unallocatedCard["username"],
    "suspended_user" => $suspendedCard["username"],
    "revoked_user" => $revokedCard["username"],
    "expired_user" => $expiredCard["username"],
    "exhausted_user" => $exhaustedCard["username"],
    "partner_a_id" => $pA,
    "partner_b_id" => $pB,
    "network_a_id" => $nA,
    "network_b_id" => $nB,
]);
')

json_get() { echo "$FIXTURE_JSON" | php -r "\$d=json_decode(stream_get_contents(STDIN),true); echo \$d['$1'];"; }
P_USER=$(json_get purchased_user)
P_ID=$(json_get purchased_id)
U_UNAPP=$(json_get unapproved_user)
U_UNALLOC=$(json_get unallocated_user)
U_SUSP=$(json_get suspended_user)
U_REV=$(json_get revoked_user)
U_EXP=$(json_get expired_user)
U_EXH=$(json_get exhausted_user)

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

echo "==> 4. Starting real FreeRADIUS 3.2.x daemon + 127.0.0.2 NAS-B Auth/Acct UDP relays..."
RADIUS_S12_SECRET_A="$NAS_SECRET_A" RADIUS_S12_SECRET_B="$NAS_SECRET_B" RADIUS_REST_INTERNAL_TOKEN="$INTERNAL_TOKEN" \
    /usr/sbin/freeradius -f -d "$TMP_RAD_DIR" >"$TMP_RAD_DIR/freeradius.log" 2>&1 &
RADIUS_PID=$!

start_relay() {
    local in_port=$1 out_port=$2
    python3 - "$in_port" "$out_port" >/dev/null 2>&1 <<'PY' &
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
    echo $!
}
RELAY_AUTH_PID=$(start_relay "$NAS_B_AUTH_RELAY_PORT" "$RAD_AUTH_PORT")
RELAY_ACCT_PID=$(start_relay "$NAS_B_ACCT_RELAY_PORT" "$RAD_ACCT_PORT")
sleep 1

echo "==> 5. Verifying rejection of ineligible cards (unapproved, unallocated, suspended, revoked, expired, exhausted)..."
for pair in "unapproved:$U_UNAPP" "unallocated:$U_UNALLOC" "suspended:$U_SUSP" "revoked:$U_REV" "expired:$U_EXP" "exhausted:$U_EXH"; do
    label="${pair%%:*}"
    code="${pair#*:}"
    OUT=$(printf 'User-Name = "%s"\nUser-Password = "%s"\nNAS-Identifier = "nas-s12-v7"\nAcct-Session-Id = "s12-rej-%s"\n' "$code" "$code" "$label" \
        | /usr/bin/radclient -x "127.0.0.1:${RAD_AUTH_PORT}" auth "$NAS_SECRET_A" || true)
    echo "$OUT" | grep -q "Received Access-Reject"
    echo "  [OK] Ineligible card ($label) rejected via FreeRADIUS UDP (Access-Reject)"
done

echo "==> 6. Verifying spoofed NAS source IP is rejected..."
OUT_SPOOF=$(printf 'User-Name = "%s"\nUser-Password = "%s"\nNAS-Identifier = "nas-s12-v6"\nAcct-Session-Id = "s12-spoof"\n' "$P_USER" "$P_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_AUTH_PORT}" auth "$NAS_SECRET_A" || true)
echo "$OUT_SPOOF" | grep -q "Received Access-Reject"
echo "  [OK] Spoofed NAS source IP rejected (Access-Reject)"

echo "==> 7. First successful authorized auth of purchased 10 GB card on Network A (nas-s12-v7, RouterOS v7)..."
OUT_A=$(printf 'User-Name = "%s"\nUser-Password = "%s"\nNAS-Identifier = "nas-s12-v7"\nAcct-Session-Id = "s12-sess-a"\n' "$P_USER" "$P_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_AUTH_PORT}" auth "$NAS_SECRET_A")
echo "$OUT_A" | grep -q "Received Access-Accept"
echo "$OUT_A" | grep -q "Mikrotik-Total-Limit-Gigawords = 2"
echo "$OUT_A" | grep -q "Mikrotik-Total-Limit = 1410065408"
echo "$OUT_A" | grep -q "Acct-Interim-Interval = 300"
echo "  [OK] Network A Access-Accept received with 64-bit 10 GB split (Gigawords=2, Limit=1410065408, Interim=300)"

echo "==> 8. Verifying simultaneous-device restriction on Network B while Network A is active..."
OUT_SIM=$(printf 'User-Name = "%s"\nUser-Password = "%s"\nNAS-Identifier = "nas-s12-v6"\nAcct-Session-Id = "s12-sess-compete"\n' "$P_USER" "$P_USER" \
    | /usr/bin/radclient -x "127.0.0.2:${NAS_B_AUTH_RELAY_PORT}" auth "$NAS_SECRET_B" || true)
echo "$OUT_SIM" | grep -q "Received Access-Reject"
echo "  [OK] Competing simultaneous session on Network B rejected (Access-Reject)"

echo "==> 9. Sending REAL UDP Accounting on Network A (Start -> Interim 5GB w/ Gigawords -> Duplicate 5GB -> Out-of-order 2GB -> Stop 6GB)..."
printf 'User-Name = "%s"\nNAS-Identifier = "nas-s12-v7"\nAcct-Session-Id = "s12-sess-a"\nAcct-Status-Type = Start\n' "$P_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_ACCT_PORT}" acct "$NAS_SECRET_A" | grep -q "Received Accounting-Response"

# 5,000,000,000 bytes: In=1,000,000,000 (GW=0), Out=4,000,000,000 -> let's use GW=1 + 705,032,704 = 5,000,000,000 total!
# 1 * 4294967296 = 4,294,967,296; + 705,032,704 = 5,000,000,000 (In=0, Out=5GB) -> split: In=1,000,000,000 (GW=0), Out=4,000,000,000 (GW=0) or In=500,000,000 + Out=(GW=1, Oct=205032704 -> 4,500,000,000) = 5,000,000,000!
printf 'User-Name = "%s"\nNAS-Identifier = "nas-s12-v7"\nAcct-Session-Id = "s12-sess-a"\nAcct-Status-Type = Interim-Update\nAcct-Input-Octets = 500000000\nAcct-Input-Gigawords = 0\nAcct-Output-Octets = 205032704\nAcct-Output-Gigawords = 1\nAcct-Session-Time = 300\n' "$P_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_ACCT_PORT}" acct "$NAS_SECRET_A" | grep -q "Received Accounting-Response"

# Duplicate 5.0 GB packet (must be idempotent)
printf 'User-Name = "%s"\nNAS-Identifier = "nas-s12-v7"\nAcct-Session-Id = "s12-sess-a"\nAcct-Status-Type = Interim-Update\nAcct-Input-Octets = 500000000\nAcct-Input-Gigawords = 0\nAcct-Output-Octets = 205032704\nAcct-Output-Gigawords = 1\nAcct-Session-Time = 300\n' "$P_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_ACCT_PORT}" acct "$NAS_SECRET_A" | grep -q "Received Accounting-Response"

# Out-of-order lower packet (2.0 GB < 5.0 GB — must not lose or regress consumption)
printf 'User-Name = "%s"\nNAS-Identifier = "nas-s12-v7"\nAcct-Session-Id = "s12-sess-a"\nAcct-Status-Type = Interim-Update\nAcct-Input-Octets = 500000000\nAcct-Input-Gigawords = 0\nAcct-Output-Octets = 1500000000\nAcct-Output-Gigawords = 0\nAcct-Session-Time = 120\n' "$P_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_ACCT_PORT}" acct "$NAS_SECRET_A" | grep -q "Received Accounting-Response"

# Stop at 6.0 GB (In=1,500,000,000 GW=0; Out=205,032,704 GW=1 -> 4,500,000,000; Total=6,000,000,000)
printf 'User-Name = "%s"\nNAS-Identifier = "nas-s12-v7"\nAcct-Session-Id = "s12-sess-a"\nAcct-Status-Type = Stop\nAcct-Input-Octets = 1500000000\nAcct-Input-Gigawords = 0\nAcct-Output-Octets = 205032704\nAcct-Output-Gigawords = 1\nAcct-Session-Time = 600\nAcct-Terminate-Cause = User-Request\n' "$P_USER" \
    | /usr/bin/radclient -x "127.0.0.1:${RAD_ACCT_PORT}" acct "$NAS_SECRET_A" | grep -q "Received Accounting-Response"
echo "  [OK] Network A 64-bit Gigawords accounting (5GB Interim -> Duplicate -> Out-of-Order -> 6GB Stop) acknowledged"

echo "==> 10. Roaming handover to Network B (nas-s12-v6, RouterOS v6 on 127.0.0.2 with distinct secret)..."
OUT_B=$(printf 'User-Name = "%s"\nUser-Password = "%s"\nNAS-Identifier = "nas-s12-v6"\nAcct-Session-Id = "s12-sess-b"\n' "$P_USER" "$P_USER" \
    | /usr/bin/radclient -x "127.0.0.2:${NAS_B_AUTH_RELAY_PORT}" auth "$NAS_SECRET_B")
echo "$OUT_B" | grep -q "Received Access-Accept"
echo "$OUT_B" | grep -q "Mikrotik-Total-Limit = 4000000000"
echo "  [OK] Network B Access-Accept received with exact remaining 4.0 GB (4000000000 bytes)"

# Accounting Start + Stop (2.0 GB) on Network B via 127.0.0.2 relay
printf 'User-Name = "%s"\nNAS-Identifier = "nas-s12-v6"\nAcct-Session-Id = "s12-sess-b"\nAcct-Status-Type = Start\n' "$P_USER" \
    | /usr/bin/radclient -x "127.0.0.2:${NAS_B_ACCT_RELAY_PORT}" acct "$NAS_SECRET_B" | grep -q "Received Accounting-Response"
printf 'User-Name = "%s"\nNAS-Identifier = "nas-s12-v6"\nAcct-Session-Id = "s12-sess-b"\nAcct-Status-Type = Stop\nAcct-Input-Octets = 500000000\nAcct-Output-Octets = 1500000000\nAcct-Session-Time = 300\nAcct-Terminate-Cause = User-Request\n' "$P_USER" \
    | /usr/bin/radclient -x "127.0.0.2:${NAS_B_ACCT_RELAY_PORT}" acct "$NAS_SECRET_B" | grep -q "Received Accounting-Response"
echo "  [OK] Network B 2.0 GB Accounting Start & Stop acknowledged"

echo "==> 11. Verifying unified balance, activation immutability, and financial attribution in live MariaDB..."
cd "$BACKEND_DIR" && DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=wifi_roam_test DB_USERNAME=root DB_PASSWORD="" \
    RADIUS_REST_INTERNAL_TOKEN="$INTERNAL_TOKEN" php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$f = json_decode($argv[1], true);
app(App\Modules\Billing\Services\UsageBillingService::class)->processPendingOutbox(50);

$voucher = Illuminate\Support\Facades\DB::table("vouchers")->where("id", $f["purchased_id"])->first();
$quota = Illuminate\Support\Facades\DB::table("voucher_quotas")->where("voucher_id", $f["purchased_id"])->first();

$remainingBytes = (int) $quota->total_bytes_granted - (int) $quota->confirmed_bytes_consumed;
if ($remainingBytes !== 2_000_000_000) {
    fwrite(STDERR, "FAIL: expected remaining_bytes=2000000000, got {$remainingBytes}\n");
    exit(1);
}
if ($voucher->activated_at_utc === null || $voucher->expires_at_utc === null) {
    fwrite(STDERR, "FAIL: activated_at_utc / expires_at_utc must be populated after first auth\n");
    exit(1);
}

$entA = Illuminate\Support\Facades\DB::table("partner_entitlements")->where("partner_id", $f["partner_a_id"])->selectRaw("COALESCE(SUM(gross_amount),0) AS g, COALESCE(SUM(platform_commission_amount),0) AS c, COALESCE(SUM(net_partner_amount),0) AS n")->first();
$entB = Illuminate\Support\Facades\DB::table("partner_entitlements")->where("partner_id", $f["partner_b_id"])->selectRaw("COALESCE(SUM(gross_amount),0) AS g, COALESCE(SUM(platform_commission_amount),0) AS c, COALESCE(SUM(net_partner_amount),0) AS n")->first();

// 6 GB * 100 YER = 600 YER gross, 120 YER commission (20%), 480 YER net for Network A
// 2 GB * 100 YER = 200 YER gross, 40 YER commission (20%), 160 YER net for Network B
if (bccomp((string) $entA->g, "600.0000", 4) !== 0 || bccomp((string) $entA->c, "120.0000", 4) !== 0 || bccomp((string) $entA->n, "480.0000", 4) !== 0) {
    fwrite(STDERR, "FAIL: Network A entitlement mismatch: " . json_encode($entA) . "\n");
    exit(1);
}
if (bccomp((string) $entB->g, "200.0000", 4) !== 0 || bccomp((string) $entB->c, "40.0000", 4) !== 0 || bccomp((string) $entB->n, "160.0000", 4) !== 0) {
    fwrite(STDERR, "FAIL: Network B entitlement mismatch: " . json_encode($entB) . "\n");
    exit(1);
}

$unbalanced = Illuminate\Support\Facades\DB::table("journal_lines")
    ->selectRaw("journal_entry_id, SUM(debit_amount) AS d, SUM(credit_amount) AS c")
    ->groupBy("journal_entry_id")
    ->havingRaw("SUM(debit_amount) <> SUM(credit_amount)")
    ->count();
if ($unbalanced !== 0) {
    fwrite(STDERR, "FAIL: unbalanced journal entries detected\n");
    exit(1);
}

echo "  [OK] Remaining balance = 2,000,000,000 bytes (2.0 GB)\n";
echo "  [OK] Network A (6.0 GB): gross=600.0000 YER, commission=120.0000 YER, net=480.0000 YER\n";
echo "  [OK] Network B (2.0 GB): gross=200.0000 YER, commission=40.0000 YER, net=160.0000 YER\n";
echo "  [OK] All double-entry financial journals strictly balanced (0 discrepancies)\n";
' "$FIXTURE_JSON"

echo "==> STAGE 12 LIVE FREERADIUS 3.2.x + CUSTOMER WALLET + MULTI-NETWORK QUALIFICATION PASSED!"
