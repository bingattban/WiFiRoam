<?php

declare(strict_types=1);

namespace Tests\Feature\Lifecycle;

use App\Models\User;
use App\Modules\Customers\Services\CustomerCardPurchaseService;
use App\Modules\Customers\Services\CustomerWalletService;
use App\Modules\Packages\Services\PackageManagerService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Roaming\Services\SessionStateMachine;
use App\Modules\Sales\Services\AgentInventoryService;
use App\Modules\Sales\Services\VoucherSalesService;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use App\Modules\Vouchers\Services\VoucherLifecycleService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Stage 09 — Voucher Lifecycle, Ownership, Activation, and Resale Prevention Verification Suite.
 *
 * Covers all 15 mandatory test areas on live MariaDB 10.11 InnoDB:
 *  1. Generation and approval
 *  2. Allocation without activation
 *  3. First successful authentication
 *  4. Failed authentication without activation
 *  5. Concurrent first authentication (real parallel MariaDB worker processes)
 *  6. Roaming between networks
 *  7. Continuous validity
 *  8. Data exhaustion
 *  9. Expiration
 * 10. Suspension and revocation (including FreeRADIUS CoA consistency)
 * 11. Device / simultaneous-session limits
 * 12. Unauthorized resale attempts
 * 13. Approved non-commercial gifting
 * 14. Repeated accounting events
 * 15. Lifecycle regression tests
 */
#[Group('serial')]
final class Stage09VoucherLifecycleAndResalePreventionTest extends TestCase
{
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]);
        $this->seed(RoleAndPermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            foreach ([
                'voucher_gift_transfers',
                'voucher_customer_links',
                'customer_purchase_order_items',
                'customer_purchase_orders',
                'customer_card_purchases',
                'customer_wallet_transactions',
                'customer_wallets',
                'agent_voucher_inventory',
                'agents',
                'sales_orders',
                'coa_requests',
                'outbox_events',
                'accepted_usage_records',
                'raw_accounting_observations',
                'quota_ledger_entries',
                'session_state_transitions',
                'roaming_sessions',
                'quota_reservations',
                'voucher_quotas',
                'vouchers',
                'voucher_batches',
                'package_versions',
                'packages',
                'routers',
                'networks',
                'partners',
                'journal_lines',
                'journal_entries',
                'ledger_accounts',
                'accounting_periods',
                'audit_logs',
                'role_user',
                'users',
            ] as $tbl) {
                if (DB::getSchemaBuilder()->hasTable($tbl)) {
                    DB::table($tbl)->truncate();
                }
            }
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
        parent::tearDown();
    }

    public function test_01_generation_and_approval_controls_customer_inventory(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's09_admin01');
        $customer = $this->createUserWithRole('customer_account', 's09_cust01');
        $this->fundCustomerWallet((int) $customer->id, (int) $admin->id, '5000.0000');

        $pkg = $this->createCommercialPackage((int) $admin->id, '500.0000', 1_000_000_000, 86400);
        $batch = app(VoucherGeneratorService::class)->generateBatch(
            packageVersionId: $pkg['version_id'],
            quantity: 3,
            fundingType: 'COMMERCIAL_PREPAID',
            actorUserId: (int) $admin->id,
        );

        // Unapproved GENERATED cards must NOT enter customer purchasing catalog or be purchasable
        $purchaseService = app(CustomerCardPurchaseService::class);
        $this->assertSame([], $purchaseService->listAvailableCards());

        try {
            $purchaseService->purchaseCard((int) $customer->id, $pkg['package_id'], 's09-unapproved-1', 1);
            $this->fail('Expected unapproved batch purchase to fail.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('CARD_INVENTORY_UNAVAILABLE', $e->getMessage());
        }

        // Approve batch -> cards enter customer purchasing inventory in GENERATED status with approval timestamp
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase(
            (int) $batch['batch_id'],
            (int) $admin->id,
        );

        $catalog = $purchaseService->listAvailableCards();
        $this->assertCount(1, $catalog);
        $this->assertSame(3, $catalog[0]['available_inventory_count']);

        $vouchers = DB::table('vouchers')->where('batch_id', $batch['batch_id'])->get();
        foreach ($vouchers as $v) {
            $this->assertSame('GENERATED', (string) $v->status);
            $this->assertTrue((bool) $v->customer_purchase_approved);
            $this->assertNotNull($v->customer_inventory_available_at_utc);
            $this->assertNull($v->activated_at_utc);
            $this->assertNull($v->expires_at_utc);
        }
    }

    public function test_02_allocation_without_activation_preserves_null_activation_and_expiry(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's09_admin02');
        $customer = $this->createUserWithRole('customer_account', 's09_cust02');
        $this->fundCustomerWallet((int) $customer->id, (int) $admin->id, '2000.0000');

        $seeded = $this->seedApprovedInventory((int) $admin->id, '500.0000', 2, 1_000_000_000, 86400);
        $res = app(CustomerCardPurchaseService::class)->purchaseCard(
            (int) $customer->id,
            $seeded['package_id'],
            's09-alloc-02',
            1,
        );

        $voucherId = (int) $res['card']['voucher_id'];
        $voucher = DB::table('vouchers')->where('id', $voucherId)->first();

        $this->assertSame('SOLD', (string) $voucher->status);
        $this->assertNotNull($voucher->customer_allocated_at_utc);
        $this->assertNull($voucher->activated_at_utc, 'Purchasing/allocating a card must NEVER activate it.');
        $this->assertNull($voucher->expires_at_utc, 'Validity must NOT start until first successful authentication.');

        // Ownership assigned strictly to purchasing customer
        $this->assertDatabaseHas('customer_card_purchases', [
            'voucher_id' => $voucherId,
            'user_id' => $customer->id,
        ]);
        $this->assertDatabaseHas('voucher_customer_links', [
            'voucher_id' => $voucherId,
            'customer_user_id' => $customer->id,
        ]);
    }

    public function test_03_first_successful_authentication_activates_once_with_audit_trail(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:00', 'UTC'));
        $admin = $this->createUserWithRole('super_admin', 's09_admin03');
        $customer = $this->createUserWithRole('customer_account', 's09_cust03');
        $this->fundCustomerWallet((int) $customer->id, (int) $admin->id, '2000.0000');

        $routerA = $this->seedPartnerNetworkRouter('P03', 'NET-03', 'NAS-03A', '10.90.3.1');
        $seeded = $this->seedApprovedInventory((int) $admin->id, '500.0000', 1, 1_000_000_000, 86400);
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard(
            (int) $customer->id,
            $seeded['package_id'],
            's09-first-auth-03',
            1,
        );

        $voucherId = (int) $purchase['card']['voucher_id'];
        $username = (string) $purchase['card']['username'];
        $password = (string) $purchase['card']['password'];

        $auth = app(QuotaRoamingEngine::class)->authorize(
            nasIdentifier: $routerA['nas_identifier'],
            username: $username,
            password: $password,
            acctSessionId: 'sess-03-1',
            callingStationId: 'AA:BB:CC:03:00:01',
            nasSourceIp: $routerA['nas_vpn_ip'],
        );

        $this->assertSame('ACCEPT', $auth['decision']);
        $this->assertSame('AUTHORIZED', $auth['reason_code']);

        $voucher = DB::table('vouchers')->where('id', $voucherId)->first();
        $this->assertSame('ACTIVE', (string) $voucher->status);
        $this->assertSame('2026-12-25 10:00:00', Carbon::parse($voucher->activated_at_utc, 'UTC')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-26 10:00:00', Carbon::parse($voucher->expires_at_utc, 'UTC')->format('Y-m-d H:i:s'));

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'voucher.activated',
            'target_type' => 'voucher',
            'target_id' => (string) $voucherId,
            'reason_code' => 'FIRST_VERIFIED_AUTH_ACCEPT',
        ]);
    }

    public function test_04_failed_authentication_does_not_activate_card(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's09_admin04');
        $customer = $this->createUserWithRole('customer_account', 's09_cust04');
        $this->fundCustomerWallet((int) $customer->id, (int) $admin->id, '2000.0000');

        $routerA = $this->seedPartnerNetworkRouter('P04', 'NET-04', 'NAS-04A', '10.90.4.1');
        $seeded = $this->seedApprovedInventory((int) $admin->id, '500.0000', 1, 1_000_000_000, 86400);
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard(
            (int) $customer->id,
            $seeded['package_id'],
            's09-fail-auth-04',
            1,
        );

        $voucherId = (int) $purchase['card']['voucher_id'];
        $username = (string) $purchase['card']['username'];

        // Wrong password
        $resWrongPwd = app(QuotaRoamingEngine::class)->authorize(
            nasIdentifier: $routerA['nas_identifier'],
            username: $username,
            password: 'WRONG-PASSWORD',
            acctSessionId: 'sess-04-bad1',
            nasSourceIp: $routerA['nas_vpn_ip'],
        );
        $this->assertSame('REJECT', $resWrongPwd['decision']);
        $this->assertSame('INVALID_CREDENTIALS', $resWrongPwd['reason_code']);

        // Unknown NAS
        $resBadNas = app(QuotaRoamingEngine::class)->authorize(
            nasIdentifier: 'UNKNOWN-NAS-999',
            username: $username,
            password: (string) $purchase['card']['password'],
            acctSessionId: 'sess-04-bad2',
        );
        $this->assertSame('REJECT', $resBadNas['decision']);
        $this->assertSame('UNKNOWN_OR_INACTIVE_NAS', $resBadNas['reason_code']);

        // Voucher MUST remain SOLD with NULL activation/expiry and zero activation audits
        $voucher = DB::table('vouchers')->where('id', $voucherId)->first();
        $this->assertSame('SOLD', (string) $voucher->status);
        $this->assertNull($voucher->activated_at_utc);
        $this->assertNull($voucher->expires_at_utc);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'voucher.activated')->where('target_id', (string) $voucherId)->count());
    }

    public function test_05_concurrent_first_authentication_with_parallel_mariadb_workers(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('MariaDB InnoDB parallel worker test required.');
        }

        $admin = $this->createUserWithRole('super_admin', 's09_admin05');
        $customer = $this->createUserWithRole('customer_account', 's09_cust05');
        $this->fundCustomerWallet((int) $customer->id, (int) $admin->id, '2000.0000');

        $routerA = $this->seedPartnerNetworkRouter('P05A', 'NET-05A', 'NAS-05A', '10.90.5.1');
        $routerB = $this->seedPartnerNetworkRouter('P05B', 'NET-05B', 'NAS-05B', '10.90.5.2');
        $seeded = $this->seedApprovedInventory((int) $admin->id, '500.0000', 1, 1_000_000_000, 86400);
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard(
            (int) $customer->id,
            $seeded['package_id'],
            's09-concurrent-05',
            1,
        );

        $voucherId = (int) $purchase['card']['voucher_id'];
        $username = (string) $purchase['card']['username'];
        $password = (string) $purchase['card']['password'];

        $workerBody = <<<'PHP'
$nasId = $argv[2];
$nasIp = $argv[3];
$user = $argv[4];
$pass = $argv[5];
$acctSess = $argv[6];
$mac = $argv[7];

/** @var \App\Modules\Roaming\Services\QuotaRoamingEngine $engine */
$engine = app(\App\Modules\Roaming\Services\QuotaRoamingEngine::class);
$res = $engine->authorize($nasId, $user, $pass, $acctSess, $mac, $nasIp);
echo json_encode([
    'decision' => $res['decision'],
    'reason_code' => $res['reason_code'],
    'session_id' => $res['session_id'] ?? null,
]);
PHP;

        $workerArgs = [
            [$routerA['nas_identifier'], $routerA['nas_vpn_ip'], $username, $password, 'conc-sess-1', 'AA:00:00:00:00:01'],
            [$routerB['nas_identifier'], $routerB['nas_vpn_ip'], $username, $password, 'conc-sess-2', 'AA:00:00:00:00:02'],
            [$routerA['nas_identifier'], $routerA['nas_vpn_ip'], $username, $password, 'conc-sess-3', 'AA:00:00:00:00:03'],
            [$routerB['nas_identifier'], $routerB['nas_vpn_ip'], $username, $password, 'conc-sess-4', 'AA:00:00:00:00:04'],
            [$routerA['nas_identifier'], $routerA['nas_vpn_ip'], $username, $password, 'conc-sess-5', 'AA:00:00:00:00:05'],
            [$routerB['nas_identifier'], $routerB['nas_vpn_ip'], $username, $password, 'conc-sess-6', 'AA:00:00:00:00:06'],
        ];

        $results = $this->runConcurrentWorkers($workerBody, $workerArgs);

        $accepts = array_values(array_filter($results, static fn (array $r): bool => $r['decision'] === 'ACCEPT'));
        $rejects = array_values(array_filter($results, static fn (array $r): bool => $r['decision'] === 'REJECT'));

        $this->assertCount(1, $accepts, 'Exactly ONE concurrent first-auth request must ACCEPT.');
        $this->assertCount(5, $rejects, 'All other 5 concurrent auth requests must REJECT.');
        foreach ($rejects as $rej) {
            $this->assertSame('GLOBAL_SINGLE_SESSION_CONFLICT', $rej['reason_code']);
        }

        // Verify strictly 1 activation timestamp, 1 session, 1 active reservation, 1 activation audit
        $voucher = DB::table('vouchers')->where('id', $voucherId)->first();
        $this->assertSame('ACTIVE', (string) $voucher->status);
        $this->assertNotNull($voucher->activated_at_utc);
        $this->assertNotNull($voucher->expires_at_utc);
        $this->assertSame(1, DB::table('roaming_sessions')->where('voucher_id', $voucherId)->count());
        $this->assertSame(1, DB::table('quota_reservations')->where('voucher_id', $voucherId)->where('state', 'ACTIVE')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'voucher.activated')->where('target_id', (string) $voucherId)->count());
    }

    public function test_06_roaming_between_networks_preserves_unified_balance_and_validity(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:00', 'UTC'));
        $admin = $this->createUserWithRole('super_admin', 's09_admin06');
        $customer = $this->createUserWithRole('customer_account', 's09_cust06');
        $this->fundCustomerWallet((int) $customer->id, (int) $admin->id, '2000.0000');

        $routerA = $this->seedPartnerNetworkRouter('P06A', 'NET-06A', 'NAS-06A', '10.90.6.1');
        $routerB = $this->seedPartnerNetworkRouter('P06B', 'NET-06B', 'NAS-06B', '10.90.6.2');
        $seeded = $this->seedApprovedInventory((int) $admin->id, '500.0000', 1, 1_000_000_000, 86400);
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $seeded['package_id'], 's09-roam-06', 1);

        $voucherId = (int) $purchase['card']['voucher_id'];
        $username = (string) $purchase['card']['username'];
        $password = (string) $purchase['card']['password'];

        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);

        // Session 1 on Partner A consumes 300 MB
        $authA = $roaming->authorize($routerA['nas_identifier'], $username, $password, 'roam-a-1', 'AA:06:00:00:00:01', $routerA['nas_vpn_ip']);
        $this->assertSame('ACCEPT', $authA['decision']);
        $vAfterFirst = DB::table('vouchers')->where('id', $voucherId)->first();
        $firstActivatedAt = (string) $vAfterFirst->activated_at_utc;
        $firstExpiresAt = (string) $vAfterFirst->expires_at_utc;

        $acct->ingest($routerA['nas_identifier'], 'roam-a-1', 'Stop', 100_000_000, 0, 200_000_000, 0, 600, $authA['reply_attributes']['Class'], 'User-Request', null, $routerA['nas_vpn_ip']);

        // 2 hours later, customer roams to Partner B
        Carbon::setTestNow(Carbon::parse('2026-12-25 12:00:00', 'UTC'));
        $authB = $roaming->authorize($routerB['nas_identifier'], $username, $password, 'roam-b-1', 'AA:06:00:00:00:01', $routerB['nas_vpn_ip']);
        $this->assertSame('ACCEPT', $authB['decision']);

        // Partner B receives remaining 700 MB (NOT reset to 1 GB)
        $this->assertSame(700_000_000, $authB['reply_attributes']['Mikrotik-Total-Limit']);

        // Activation and expiration timestamps MUST remain identical (never reset on network change)
        $vAfterRoam = DB::table('vouchers')->where('id', $voucherId)->first();
        $this->assertSame($firstActivatedAt, (string) $vAfterRoam->activated_at_utc);
        $this->assertSame($firstExpiresAt, (string) $vAfterRoam->expires_at_utc);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'voucher.activated')->where('target_id', (string) $voucherId)->count());

        // Consume 200 MB on Partner B -> unified consumption = 500 MB
        $acct->ingest($routerB['nas_identifier'], 'roam-b-1', 'Stop', 50_000_000, 0, 150_000_000, 0, 400, $authB['reply_attributes']['Class'], 'User-Request', null, $routerB['nas_vpn_ip']);
        $quota = DB::table('voucher_quotas')->where('voucher_id', $voucherId)->first();
        $this->assertSame(500_000_000, (int) $quota->confirmed_bytes_consumed);
        $this->assertSame(1000, (int) $quota->confirmed_seconds_consumed);
    }

    public function test_07_continuous_validity_never_pauses_or_resets_across_idle_suspension_or_roaming(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-25 08:00:00', 'UTC'));
        $admin = $this->createUserWithRole('super_admin', 's09_admin07');
        $customer = $this->createUserWithRole('customer_account', 's09_cust07');
        $this->fundCustomerWallet((int) $customer->id, (int) $admin->id, '2000.0000');

        $routerA = $this->seedPartnerNetworkRouter('P07', 'NET-07', 'NAS-07', '10.90.7.1');
        $seeded = $this->seedApprovedInventory((int) $admin->id, '500.0000', 1, 1_000_000_000, 3600); // 1 hour validity
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $seeded['package_id'], 's09-valid-07', 1);

        $voucherId = (int) $purchase['card']['voucher_id'];
        $username = (string) $purchase['card']['username'];
        $password = (string) $purchase['card']['password'];

        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $lifecycle = app(VoucherLifecycleService::class);

        // Activate at 08:00 -> expires_at_utc = 09:00
        $auth1 = $roaming->authorize($routerA['nas_identifier'], $username, $password, 'val-s1', null, $routerA['nas_vpn_ip']);
        $this->assertSame('ACCEPT', $auth1['decision']);
        $acct->ingest($routerA['nas_identifier'], 'val-s1', 'Stop', 10_000_000, 0, 10_000_000, 0, 300, $auth1['reply_attributes']['Class'], 'User-Request', null, $routerA['nas_vpn_ip']);

        $v1 = DB::table('vouchers')->where('id', $voucherId)->first();
        $expectedExpiry = (string) $v1->expires_at_utc;

        // Suspend at 08:15, reactivate at 08:40 -> expiry stays 09:00 (not paused!)
        Carbon::setTestNow(Carbon::parse('2026-12-25 08:15:00', 'UTC'));
        $lifecycle->transitionStatus($voucherId, 'SUSPENDED', (int) $admin->id, 'TEMP_HOLD');

        Carbon::setTestNow(Carbon::parse('2026-12-25 08:40:00', 'UTC'));
        $react = $lifecycle->transitionStatus($voucherId, 'REACTIVATE', (int) $admin->id, 'HOLD_LIFTED');
        $this->assertSame('ACTIVE', $react['status']);
        $this->assertSame($expectedExpiry, $react['expires_at_utc']);

        // At 08:40, remaining calendar timeout is strictly 1200 seconds (20 minutes)
        $auth2 = $roaming->authorize($routerA['nas_identifier'], $username, $password, 'val-s2', null, $routerA['nas_vpn_ip']);
        $this->assertSame('ACCEPT', $auth2['decision']);
        $this->assertSame(1200, $auth2['reply_attributes']['Session-Timeout']);
        $acct->ingest($routerA['nas_identifier'], 'val-s2', 'Stop', 5_000_000, 0, 5_000_000, 0, 60, $auth2['reply_attributes']['Class'], 'User-Request', null, $routerA['nas_vpn_ip']);

        // Suspend again at 08:50, then try reactivating at 09:05 (after continuous expiry) -> transitions to EXPIRED!
        Carbon::setTestNow(Carbon::parse('2026-12-25 08:50:00', 'UTC'));
        $lifecycle->transitionStatus($voucherId, 'SUSPENDED', (int) $admin->id, 'TEMP_HOLD_2');

        Carbon::setTestNow(Carbon::parse('2026-12-25 09:05:00', 'UTC'));
        $reactLate = $lifecycle->transitionStatus($voucherId, 'REACTIVATE', (int) $admin->id, 'LATE_REACTIVATE');
        $this->assertSame('EXPIRED', $reactLate['status']);
    }

    public function test_08_data_exhaustion_transitions_to_terminal_exhausted_and_denies_access(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's09_admin08');
        $customer = $this->createUserWithRole('customer_account', 's09_cust08');
        $this->fundCustomerWallet((int) $customer->id, (int) $admin->id, '2000.0000');

        $routerA = $this->seedPartnerNetworkRouter('P08', 'NET-08', 'NAS-08', '10.90.8.1');
        $seeded = $this->seedApprovedInventory((int) $admin->id, '500.0000', 1, 500_000_000, 86400); // 500 MB
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $seeded['package_id'], 's09-exh-08', 1);

        $voucherId = (int) $purchase['card']['voucher_id'];
        $username = (string) $purchase['card']['username'];
        $password = (string) $purchase['card']['password'];

        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);

        $auth = $roaming->authorize($routerA['nas_identifier'], $username, $password, 'exh-s1', null, $routerA['nas_vpn_ip']);
        $this->assertSame('ACCEPT', $auth['decision']);

        // Consume all 500 MB
        $acct->ingest($routerA['nas_identifier'], 'exh-s1', 'Stop', 200_000_000, 0, 300_000_000, 0, 1200, $auth['reply_attributes']['Class'], 'Session-Timeout', null, $routerA['nas_vpn_ip']);

        $this->assertSame('EXHAUSTED', DB::table('vouchers')->where('id', $voucherId)->value('status'));

        // Subsequent authentication MUST be rejected
        $auth2 = $roaming->authorize($routerA['nas_identifier'], $username, $password, 'exh-s2', null, $routerA['nas_vpn_ip']);
        $this->assertSame('REJECT', $auth2['decision']);
        $this->assertSame('VOUCHER_NOT_ELIGIBLE_EXHAUSTED', $auth2['reason_code']);

        // EXHAUSTED is terminal
        $this->expectException(DomainException::class);
        app(VoucherLifecycleService::class)->transitionStatus($voucherId, 'SUSPENDED', (int) $admin->id, 'ILLEGAL');
    }

    public function test_09_expiration_transitions_to_terminal_expired_and_denies_access(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:00', 'UTC'));
        $admin = $this->createUserWithRole('super_admin', 's09_admin09');
        $customer = $this->createUserWithRole('customer_account', 's09_cust09');
        $this->fundCustomerWallet((int) $customer->id, (int) $admin->id, '2000.0000');

        $routerA = $this->seedPartnerNetworkRouter('P09', 'NET-09', 'NAS-09', '10.90.9.1');
        $seeded = $this->seedApprovedInventory((int) $admin->id, '500.0000', 1, 1_000_000_000, 1800); // 30 min
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $seeded['package_id'], 's09-exp-09', 1);

        $voucherId = (int) $purchase['card']['voucher_id'];
        $username = (string) $purchase['card']['username'];
        $password = (string) $purchase['card']['password'];

        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);

        $auth = $roaming->authorize($routerA['nas_identifier'], $username, $password, 'exp-s1', null, $routerA['nas_vpn_ip']);
        $this->assertSame('ACCEPT', $auth['decision']);
        $acct->ingest($routerA['nas_identifier'], 'exp-s1', 'Stop', 10_000_000, 0, 10_000_000, 0, 120, $auth['reply_attributes']['Class'], 'User-Request', null, $routerA['nas_vpn_ip']);

        // Advance past expires_at_utc (10:30 -> 10:31)
        Carbon::setTestNow(Carbon::parse('2026-12-25 10:31:00', 'UTC'));
        $authExpired = $roaming->authorize($routerA['nas_identifier'], $username, $password, 'exp-s2', null, $routerA['nas_vpn_ip']);
        $this->assertSame('REJECT', $authExpired['decision']);
        $this->assertSame('VOUCHER_EXPIRED', $authExpired['reason_code']);

        $this->assertSame('EXPIRED', DB::table('vouchers')->where('id', $voucherId)->value('status'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'voucher.expired',
            'target_type' => 'voucher',
            'target_id' => (string) $voucherId,
        ]);

        // EXPIRED is terminal — cannot transition
        $this->expectException(DomainException::class);
        app(VoucherLifecycleService::class)->transitionStatus($voucherId, 'SUSPENDED', (int) $admin->id, 'ILLEGAL_EXPIRED');
    }

    public function test_10_suspension_reactivation_and_revocation_with_freeradius_coa_consistency(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's09_admin10');
        $customer = $this->createUserWithRole('customer_account', 's09_cust10');
        $this->fundCustomerWallet((int) $customer->id, (int) $admin->id, '2000.0000');

        $routerA = $this->seedPartnerNetworkRouter('P10', 'NET-10', 'NAS-10', '10.90.10.1');
        $seeded = $this->seedApprovedInventory((int) $admin->id, '500.0000', 1, 1_000_000_000, 86400);
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $seeded['package_id'], 's09-rev-10', 1);

        $voucherId = (int) $purchase['card']['voucher_id'];
        $username = (string) $purchase['card']['username'];
        $password = (string) $purchase['card']['password'];

        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $lifecycle = app(VoucherLifecycleService::class);

        // Start active session
        $auth = $roaming->authorize($routerA['nas_identifier'], $username, $password, 'rev-s1', null, $routerA['nas_vpn_ip']);
        $this->assertSame('ACCEPT', $auth['decision']);
        $sessionId = (int) $auth['session_id'];

        // Suspend while session is active -> queues FreeRADIUS CoA DISCONNECT & moves session to DISCONNECT_REQUESTED
        $suspended = $lifecycle->transitionStatus($voucherId, 'SUSPENDED', (int) $admin->id, 'FRAUD_CHECK');
        $this->assertSame('SUSPENDED', $suspended['status']);
        $this->assertNotNull($suspended['coa_disconnect_request_id']);

        $this->assertDatabaseHas('coa_requests', [
            'id' => $suspended['coa_disconnect_request_id'],
            'roaming_session_id' => $sessionId,
            'request_type' => 'DISCONNECT',
            'status' => 'PENDING',
        ]);
        $this->assertSame(SessionStateMachine::STATE_DISCONNECT_REQUESTED, DB::table('roaming_sessions')->where('id', $sessionId)->value('state'));

        // Simulate NAS Stop after CoA disconnect
        $acct->ingest($routerA['nas_identifier'], 'rev-s1', 'Stop', 10_000_000, 0, 10_000_000, 0, 60, $auth['reply_attributes']['Class'], 'Admin-Reset', null, $routerA['nas_vpn_ip']);

        // While suspended, new auth is denied
        $authWhileSuspended = $roaming->authorize($routerA['nas_identifier'], $username, $password, 'rev-s2', null, $routerA['nas_vpn_ip']);
        $this->assertSame('REJECT', $authWhileSuspended['decision']);
        $this->assertSame('VOUCHER_NOT_ELIGIBLE_SUSPENDED', $authWhileSuspended['reason_code']);

        // Reactivate -> ACTIVE, can authenticate again
        $react = $lifecycle->transitionStatus($voucherId, 'REACTIVATE', (int) $admin->id, 'CLEARED');
        $this->assertSame('ACTIVE', $react['status']);
        $authAfterReact = $roaming->authorize($routerA['nas_identifier'], $username, $password, 'rev-s3', null, $routerA['nas_vpn_ip']);
        $this->assertSame('ACCEPT', $authAfterReact['decision']);

        // Revoke active card using REVOKED alias -> maps to canonical CANCELLED & queues CoA disconnect
        $revoked = $lifecycle->transitionStatus($voucherId, 'REVOKED', (int) $admin->id, 'ADMIN_REVOKE');
        $this->assertSame('CANCELLED', $revoked['status']);
        $this->assertNotNull($revoked['coa_disconnect_request_id']);

        // Simulate NAS Stop & verify subsequent auth is denied and CANCELLED is terminal
        $acct->ingest($routerA['nas_identifier'], 'rev-s3', 'Stop', 5_000_000, 0, 5_000_000, 0, 30, $authAfterReact['reply_attributes']['Class'], 'Admin-Reset', null, $routerA['nas_vpn_ip']);
        $authRevoked = $roaming->authorize($routerA['nas_identifier'], $username, $password, 'rev-s4', null, $routerA['nas_vpn_ip']);
        $this->assertSame('REJECT', $authRevoked['decision']);
        $this->assertSame('VOUCHER_NOT_ELIGIBLE_CANCELLED', $authRevoked['reason_code']);

        $this->expectException(DomainException::class);
        $lifecycle->transitionStatus($voucherId, 'REACTIVATE', (int) $admin->id, 'ILLEGAL_REVOKE_UNDO');
    }

    public function test_11_device_and_simultaneous_session_limits_reject_second_device(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's09_admin11');
        $customer = $this->createUserWithRole('customer_account', 's09_cust11');
        $this->fundCustomerWallet((int) $customer->id, (int) $admin->id, '2000.0000');

        $routerA = $this->seedPartnerNetworkRouter('P11', 'NET-11', 'NAS-11', '10.90.11.1');
        $seeded = $this->seedApprovedInventory((int) $admin->id, '500.0000', 1, 1_000_000_000, 86400);
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $seeded['package_id'], 's09-dev-11', 1);

        $roaming = app(QuotaRoamingEngine::class);

        // Device 1 connects
        $dev1 = $roaming->authorize(
            $routerA['nas_identifier'],
            (string) $purchase['card']['username'],
            (string) $purchase['card']['password'],
            'dev-sess-1',
            '11:22:33:44:55:01',
            $routerA['nas_vpn_ip'],
        );
        $this->assertSame('ACCEPT', $dev1['decision']);

        // Device 2 tries simultaneous login with same card -> strictly rejected
        $dev2 = $roaming->authorize(
            $routerA['nas_identifier'],
            (string) $purchase['card']['username'],
            (string) $purchase['card']['password'],
            'dev-sess-2',
            '11:22:33:44:55:02',
            $routerA['nas_vpn_ip'],
        );
        $this->assertSame('REJECT', $dev2['decision']);
        $this->assertSame('GLOBAL_SINGLE_SESSION_CONFLICT', $dev2['reason_code']);
    }

    public function test_12_unauthorized_commercial_resale_attempts_are_blocked_across_all_channels(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's09_admin12');
        $customerA = $this->createUserWithRole('customer_account', 's09_cust12a');
        $customerB = $this->createUserWithRole('customer_account', 's09_cust12b');
        $customerC = $this->createUserWithRole('customer_account', 's09_cust12c');
        $this->fundCustomerWallet((int) $customerA->id, (int) $admin->id, '2000.0000');

        $seeded = $this->seedApprovedInventory((int) $admin->id, '500.0000', 1, 1_000_000_000, 86400);
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customerA->id, $seeded['package_id'], 's09-resale-12', 1);

        $voucherId = (int) $purchase['card']['voucher_id'];
        $purchaseId = (int) $purchase['purchase']['id'];

        // 1. Commercial VoucherSalesService cannot resell a customer-purchased card
        try {
            app(VoucherSalesService::class)->sellVoucher($voucherId, null, 'RESALE-TRY-1', (int) $admin->id, externalSourceReference: 'EXT-RESALE-TEST-1');
            $this->fail('Commercial resale via VoucherSalesService must be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('SOLD', $e->getMessage());
        }

        // 2. AgentInventoryService cannot allocate a customer-purchased batch to an agent
        $agentId = DB::table('agents')->insertGetId([
            'agent_code' => 'AG-S09-12',
            'user_id' => $admin->id,
            'display_name' => 'Resale Test Agent',
            'status' => 'ACTIVE',
            'credit_limit' => '10000.0000',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        try {
            app(AgentInventoryService::class)->allocateBatchToAgent($agentId, $seeded['batch_id'], 'ALLOC-RESALE-12', (int) $admin->id);
            $this->fail('Agent inventory allocation of customer-purchased cards must be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('No unassigned GENERATED', $e->getMessage());
        }

        // 3. Commercial resale parameters on gift API endpoint are explicitly rejected (422 COMMERCIAL_RESALE_PROHIBITED)
        $resCommercialGift = $this->actingAs($customerA)->postJson("/api/v1/customer/purchases/{$purchaseId}/gift", [
            'recipient_email' => $customerB->email,
            'price' => '600.0000',
        ]);
        $resCommercialGift->assertStatus(422)
            ->assertJsonPath('error.code', 'COMMERCIAL_RESALE_PROHIBITED');

        // 4. Approved first personal gift succeeds, but second re-gift (resale chain) is blocked
        $resGift1 = $this->actingAs($customerA)->postJson("/api/v1/customer/purchases/{$purchaseId}/gift", [
            'recipient_email' => $customerB->email,
            'gift_note' => 'Enjoy!',
        ]);
        $resGift1->assertStatus(200);

        $resGiftChain = $this->actingAs($customerB)->postJson("/api/v1/customer/purchases/{$purchaseId}/gift", [
            'recipient_email' => $customerC->email,
        ]);
        $resGiftChain->assertStatus(422)
            ->assertJsonPath('error.code', 'CARD_GIFT_FAILED');
        $this->assertStringContainsString('GIFT_RESALE_CHAIN_BLOCKED', (string) $resGiftChain->json('error.message'));
    }

    public function test_13_approved_non_commercial_gifting_transfers_ownership_without_resetting_lifecycle_or_balance(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:00', 'UTC'));
        $admin = $this->createUserWithRole('super_admin', 's09_admin13');
        $customerA = $this->createUserWithRole('customer_account', 's09_cust13a');
        $customerB = $this->createUserWithRole('customer_account', 's09_cust13b');
        $customerB->forceFill(['username' => 'gift.recipient', 'email' => null])->save();
        $this->fundCustomerWallet((int) $customerA->id, (int) $admin->id, '2000.0000');

        $routerA = $this->seedPartnerNetworkRouter('P13', 'NET-13', 'NAS-13', '10.90.13.1');
        $seeded = $this->seedApprovedInventory((int) $admin->id, '500.0000', 1, 1_000_000_000, 86400);
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customerA->id, $seeded['package_id'], 's09-gift-13', 1);

        $voucherId = (int) $purchase['card']['voucher_id'];
        $purchaseId = (int) $purchase['purchase']['id'];
        $username = (string) $purchase['card']['username'];
        $password = (string) $purchase['card']['password'];

        // Customer A activates and consumes 250 MB, then disconnects
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $authA = $roaming->authorize($routerA['nas_identifier'], $username, $password, 'gift-s1', null, $routerA['nas_vpn_ip']);
        $this->assertSame('ACCEPT', $authA['decision']);
        $acct->ingest($routerA['nas_identifier'], 'gift-s1', 'Stop', 100_000_000, 0, 150_000_000, 0, 300, $authA['reply_attributes']['Class'], 'User-Request', null, $routerA['nas_vpn_ip']);

        $vBefore = DB::table('vouchers')->where('id', $voucherId)->first();
        $qBefore = DB::table('voucher_quotas')->where('voucher_id', $voucherId)->first();
        $journalCountBefore = DB::table('journal_entries')->count();
        $walletTxCountBefore = DB::table('customer_wallet_transactions')->count();

        // A non-owner must not be able to probe whether a recipient exists.
        foreach (['gift.recipient', 'nonexistent.gift.recipient'] as $identifier) {
            $this->actingAs($customerB)->postJson("/api/v1/customer/purchases/{$purchaseId}/gift", [
                'recipient_username' => $identifier,
            ])->assertNotFound();
        }

        // 1 hour later, Customer A gifts the card to Customer B
        Carbon::setTestNow(Carbon::parse('2026-12-25 11:00:00', 'UTC'));
        $giftResp = $this->actingAs($customerA)->postJson("/api/v1/customer/purchases/{$purchaseId}/gift", [
            'recipient_username' => 'GIFT.RECIPIENT',
            'gift_note' => 'Personal gift for family',
        ]);
        $this->assertSame(200, $giftResp->getStatusCode(), $giftResp->getContent());
        $giftResp->assertStatus(200)
            ->assertJsonPath('data.gift.to_user_id', $customerB->id)
            ->assertJsonPath('data.gift.recipient_username', 'gift.recipient')
            ->assertJsonPath('data.gift.recipient_email', null)
            ->assertJsonPath('data.gift.confirmed_bytes_consumed', 250_000_000);

        // Zero financial movement (non-commercial gift)
        $this->assertSame($journalCountBefore, DB::table('journal_entries')->count());
        $this->assertSame($walletTxCountBefore, DB::table('customer_wallet_transactions')->count());

        // Lifecycle, activation time, expiry, and consumption MUST NOT be reset
        $vAfter = DB::table('vouchers')->where('id', $voucherId)->first();
        $qAfter = DB::table('voucher_quotas')->where('voucher_id', $voucherId)->first();
        $this->assertSame((string) $vBefore->status, (string) $vAfter->status);
        $this->assertSame((string) $vBefore->activated_at_utc, (string) $vAfter->activated_at_utc);
        $this->assertSame((string) $vBefore->expires_at_utc, (string) $vAfter->expires_at_utc);
        $this->assertSame((int) $qBefore->confirmed_bytes_consumed, (int) $qAfter->confirmed_bytes_consumed);
        $this->assertSame((int) $qBefore->total_bytes_granted, (int) $qAfter->total_bytes_granted);

        // Sender loses credential access; recipient gains credential access
        $this->actingAs($customerA)->getJson("/api/v1/customer/purchases/{$purchaseId}")->assertStatus(404);
        $this->actingAs($customerB)->getJson("/api/v1/customer/purchases/{$purchaseId}")
            ->assertStatus(200)
            ->assertJsonPath('data.purchase.card.username', $username)
            ->assertJsonPath('data.purchase.card.remaining_bytes', 750_000_000);

        // Recipient sees current card credentials and quota, not the original payer's
        // financial identifiers, price or purchase date, in all customer views.
        foreach ([
            "/api/v1/customer/purchases/{$purchaseId}" => 'data.purchase',
            '/api/v1/customer/purchases' => 'data.purchases.0',
            '/api/v1/customer/dashboard' => 'data.recent_purchases.0',
        ] as $url => $path) {
            $response = $this->actingAs($customerB)->getJson($url)
                ->assertOk()
                ->assertJsonPath($path.'.id', $purchaseId)
                ->assertJsonPath($path.'.received_as_gift', true)
                ->assertJsonPath($path.'.card.username', $username);
            foreach (['purchase_order_id', 'line_number', 'price_amount', 'wallet_transaction_id', 'journal_entry_id', 'idempotency_key', 'purchased_at_utc'] as $field) {
                $this->assertArrayHasKey($field, (array) $response->json($path));
                $response->assertJsonPath($path.'.'.$field, null);
            }
        }

        // Recipient can authenticate and only receives remaining 750 MB
        $authB = $roaming->authorize($routerA['nas_identifier'], $username, $password, 'gift-s2', null, $routerA['nas_vpn_ip']);
        $this->assertSame('ACCEPT', $authB['decision']);
        $this->assertSame(750_000_000, $authB['reply_attributes']['Mikrotik-Total-Limit']);

        // Ownership & gifting audit trail persisted
        $this->assertDatabaseHas('voucher_gift_transfers', [
            'voucher_id' => $voucherId,
            'from_user_id' => $customerA->id,
            'to_user_id' => $customerB->id,
            'confirmed_bytes_consumed_at_gift' => 250_000_000,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'voucher.gifted',
            'target_type' => 'voucher',
            'target_id' => (string) $voucherId,
            'actor_user_id' => $customerA->id,
        ]);
    }

    public function test_14_repeated_accounting_events_are_idempotent_without_double_deduction(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's09_admin14');
        $customer = $this->createUserWithRole('customer_account', 's09_cust14');
        $this->fundCustomerWallet((int) $customer->id, (int) $admin->id, '2000.0000');

        $routerA = $this->seedPartnerNetworkRouter('P14', 'NET-14', 'NAS-14', '10.90.14.1');
        $seeded = $this->seedApprovedInventory((int) $admin->id, '500.0000', 1, 1_000_000_000, 86400);
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $seeded['package_id'], 's09-acct-14', 1);

        $voucherId = (int) $purchase['card']['voucher_id'];
        $auth = app(QuotaRoamingEngine::class)->authorize(
            $routerA['nas_identifier'],
            (string) $purchase['card']['username'],
            (string) $purchase['card']['password'],
            'idem-s1',
            null,
            $routerA['nas_vpn_ip'],
        );
        $classToken = $auth['reply_attributes']['Class'];
        $acct = app(UsageAccountingEngine::class);

        // Interim #1: 100 MB
        $r1 = $acct->ingest($routerA['nas_identifier'], 'idem-s1', 'Interim-Update', 40_000_000, 0, 60_000_000, 0, 300, $classToken, null, null, $routerA['nas_vpn_ip']);
        $this->assertFalse($r1['deduplicated']);
        $this->assertSame(100_000_000, $r1['delta_bytes']);

        // Repeated identical Interim #1 -> deduplicated, 0 delta
        $r1Dup = $acct->ingest($routerA['nas_identifier'], 'idem-s1', 'Interim-Update', 40_000_000, 0, 60_000_000, 0, 300, $classToken, null, null, $routerA['nas_vpn_ip']);
        $this->assertTrue($r1Dup['deduplicated']);
        $this->assertSame(0, $r1Dup['delta_bytes']);

        // Stop at 150 MB -> +50 MB delta
        $rStop = $acct->ingest($routerA['nas_identifier'], 'idem-s1', 'Stop', 60_000_000, 0, 90_000_000, 0, 450, $classToken, 'User-Request', null, $routerA['nas_vpn_ip']);
        $this->assertFalse($rStop['deduplicated']);
        $this->assertSame(50_000_000, $rStop['delta_bytes']);

        // Repeated Stop -> deduplicated, 0 delta
        $rStopDup = $acct->ingest($routerA['nas_identifier'], 'idem-s1', 'Stop', 60_000_000, 0, 90_000_000, 0, 450, $classToken, 'User-Request', null, $routerA['nas_vpn_ip']);
        $this->assertTrue($rStopDup['deduplicated']);
        $this->assertSame(0, $rStopDup['delta_bytes']);

        $quota = DB::table('voucher_quotas')->where('voucher_id', $voucherId)->first();
        $this->assertSame(150_000_000, (int) $quota->confirmed_bytes_consumed);
        $this->assertSame(450, (int) $quota->confirmed_seconds_consumed);
        $this->assertSame(0, (int) $quota->active_bytes_reserved);
    }

    public function test_15_lifecycle_regression_illegal_transitions_and_unallocated_auth_denied(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's09_admin15');
        $routerA = $this->seedPartnerNetworkRouter('P15', 'NET-15', 'NAS-15', '10.90.15.1');

        $pkg = $this->createCommercialPackage((int) $admin->id, '500.0000', 1_000_000_000, 86400);
        $batch = app(VoucherGeneratorService::class)->generateBatch(
            packageVersionId: $pkg['version_id'],
            quantity: 1,
            fundingType: 'COMMERCIAL_PREPAID',
            actorUserId: (int) $admin->id,
        );

        $voucher = DB::table('vouchers')->where('batch_id', $batch['batch_id'])->first();
        $secret = Crypt::decryptString((string) $voucher->secret_verifier);

        // 1. Unallocated GENERATED card without batch funding approval MUST be denied auth
        $authUnalloc = app(QuotaRoamingEngine::class)->authorize(
            $routerA['nas_identifier'],
            (string) $voucher->username_display,
            $secret,
            'unalloc-s1',
            null,
            $routerA['nas_vpn_ip'],
        );
        $this->assertSame('REJECT', $authUnalloc['decision']);
        $this->assertSame('VOUCHER_NOT_ELIGIBLE_GENERATED', $authUnalloc['reason_code']);

        // 2. Illegal direct transitions (GENERATED -> REACTIVATE, GENERATED -> EXPIRED, GENERATED -> UNKNOWN) rejected
        $lifecycle = app(VoucherLifecycleService::class);
        foreach (['REACTIVATE', 'EXPIRED', 'ACTIVE', 'SOLD', 'UNKNOWN_STATE'] as $illegalTarget) {
            try {
                $lifecycle->transitionStatus((int) $voucher->id, $illegalTarget, (int) $admin->id, 'REGRESSION_CHECK');
                $this->fail("Illegal transition GENERATED -> {$illegalTarget} must be rejected.");
            } catch (DomainException $e) {
                $this->assertStringContainsString('Invalid voucher status transition', $e->getMessage());
            }
        }

        // 3. Even if approved for customer purchase inventory, still GENERATED/unallocated -> auth MUST still be denied!
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase((int) $batch['batch_id'], (int) $admin->id);
        $authStillUnalloc = app(QuotaRoamingEngine::class)->authorize(
            $routerA['nas_identifier'],
            (string) $voucher->username_display,
            $secret,
            'unalloc-s2',
            null,
            $routerA['nas_vpn_ip'],
        );
        $this->assertSame('REJECT', $authStillUnalloc['decision']);
        $this->assertSame('VOUCHER_NOT_ELIGIBLE_GENERATED', $authStillUnalloc['reason_code']);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function createUserWithRole(string $roleSlug, string $username): User
    {
        $user = User::query()->create([
            'name' => strtoupper($username),
            'email' => $username.'@example.test',
            'password' => 'StrongPass!1234',
            'status' => 'ACTIVE',
            'preferred_locale' => 'en',
        ]);

        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'role_id' => $roleId,
            'user_id' => $user->id,
        ]);

        return $user->fresh();
    }

    private function fundCustomerWallet(int $customerId, int $adminId, string $amount): void
    {
        app(CustomerWalletService::class)->fundWalletByAdmin(
            customerUserId: $customerId,
            amount: $amount,
            reference: 'S09-FUND-'.Str::upper(Str::random(6)),
            idempotencyKey: 's09-fund-'.Str::uuid()->toString(),
            actorUserId: $adminId,
        );
    }

    /**
     * @return array{package_id: int, version_id: int}
     */
    private function createCommercialPackage(int $adminId, string $price, int $bytes, int $validitySeconds): array
    {
        $res = app(PackageManagerService::class)->createPackageWithInitialVersion([
            'code' => 'PKG-S09-'.strtoupper(Str::random(6)),
            'name_en' => 'Stage 09 Roaming Pack',
            'name_ar' => 'باقة تجوال 09',
            'data_limit_bytes' => $bytes,
            'time_limit_seconds' => $validitySeconds,
            'validity_duration_seconds' => $validitySeconds,
            'rate_limit_up_kbps' => 4096,
            'rate_limit_down_kbps' => 10240,
            'credential_mode' => 'EQUAL_CREDENTIALS',
            'list_price' => $price,
            'currency_code' => 'YER',
        ], $adminId);

        return [
            'package_id' => (int) $res['package_id'],
            'version_id' => (int) $res['version_id'],
        ];
    }

    /**
     * @return array{package_id: int, version_id: int, batch_id: int}
     */
    private function seedApprovedInventory(int $adminId, string $price, int $qty, int $bytes, int $validitySeconds): array
    {
        $pkg = $this->createCommercialPackage($adminId, $price, $bytes, $validitySeconds);
        $batch = app(VoucherGeneratorService::class)->generateBatch(
            packageVersionId: $pkg['version_id'],
            quantity: $qty,
            fundingType: 'COMMERCIAL_PREPAID',
            actorUserId: $adminId,
        );
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase((int) $batch['batch_id'], $adminId);

        return [
            'package_id' => $pkg['package_id'],
            'version_id' => $pkg['version_id'],
            'batch_id' => (int) $batch['batch_id'],
        ];
    }

    /**
     * @return array{partner_id: int, network_id: int, router_id: int, nas_identifier: string, nas_vpn_ip: string}
     */
    private function seedPartnerNetworkRouter(string $partnerCode, string $netCode, string $nasId, string $nasIp): array
    {
        $now = Carbon::now('UTC');
        $partnerId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Partner '.$partnerCode,
            'display_name_ar' => 'شريك '.$partnerCode,
            'display_name_en' => 'Partner '.$partnerCode,
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $networkId = DB::table('networks')->insertGetId([
            'partner_id' => $partnerId,
            'code' => $netCode,
            'name' => 'Network '.$netCode,
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $routerId = DB::table('routers')->insertGetId([
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'nas_identifier' => $nasId,
            'nas_vpn_ip' => $nasIp,
            'coa_port' => 3799,
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => encrypt('radius-secret-s09'),
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'router_id' => $routerId,
            'nas_identifier' => $nasId,
            'nas_vpn_ip' => $nasIp,
        ];
    }

    /**
     * @param  list<list<string>>  $workerArgsList
     * @return list<array<string, mixed>>
     */
    private function runConcurrentWorkers(string $phpBody, array $workerArgsList): array
    {
        $basePath = base_path();
        $scriptPath = sys_get_temp_dir().'/s09_worker_'.Str::uuid()->toString().'.php';
        $barrierPath = sys_get_temp_dir().'/s09_barrier_'.Str::uuid()->toString();

        $fullScript = <<<PHP
<?php
require '{$basePath}/vendor/autoload.php';
\$app = require '{$basePath}/bootstrap/app.php';
\$app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();

\$barrier = \$argv[1];
while (! file_exists(\$barrier)) {
    usleep(5000);
}

try {
{$phpBody}
} catch (\\Throwable \$e) {
    echo json_encode(['error' => \$e->getMessage(), 'class' => get_class(\$e)]);
}
PHP;
        file_put_contents($scriptPath, $fullScript);

        $conn = (string) config('database.default');
        $env = array_merge($_ENV, [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => $conn,
            'DB_HOST' => (string) config("database.connections.{$conn}.host"),
            'DB_PORT' => (string) config("database.connections.{$conn}.port"),
            'DB_DATABASE' => (string) config("database.connections.{$conn}.database"),
            'DB_USERNAME' => (string) config("database.connections.{$conn}.username"),
            'DB_PASSWORD' => (string) config("database.connections.{$conn}.password"),
        ]);

        $procs = [];
        $pipesList = [];
        foreach ($workerArgsList as $args) {
            $cmd = array_merge([PHP_BINARY, $scriptPath, $barrierPath], $args);
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $basePath, $env);
            $this->assertIsResource($p);
            $procs[] = $p;
            $pipesList[] = $pipes;
        }

        usleep(220_000);
        file_put_contents($barrierPath, 'GO');

        $results = [];
        foreach ($procs as $idx => $p) {
            $stdout = (string) stream_get_contents($pipesList[$idx][1]);
            $stderr = (string) stream_get_contents($pipesList[$idx][2]);
            fclose($pipesList[$idx][1]);
            fclose($pipesList[$idx][2]);
            proc_close($p);
            $decoded = json_decode(trim($stdout), true);
            $this->assertIsArray($decoded, "Worker {$idx} invalid JSON. stdout={$stdout} stderr={$stderr}");
            $results[] = $decoded;
        }

        @unlink($scriptPath);
        @unlink($barrierPath);

        return $results;
    }
}
