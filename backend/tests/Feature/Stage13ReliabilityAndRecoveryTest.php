<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Core\Support\SecretRedactor;
use App\Modules\Customers\Services\CustomerCardPurchaseService;
use App\Modules\Customers\Services\CustomerWalletService;
use App\Modules\Customers\Services\RechargeEvidenceService;
use App\Modules\Finance\Services\IndependentFinancialReconciliationService;
use App\Modules\Packages\Services\PackageManagerService;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

/**
 * Stage 13 — Performance, Failure Recovery, Backup, and Operational Reliability Suite.
 *
 * Verifies:
 * 1. Stale/poisoned cache cannot authorize card purchases or RADIUS auth (DB is always authoritative).
 * 2. Disk/storage write failures during private payment evidence upload leave zero orphan DB or wallet mutations.
 * 3. Queue/outbox worker interruption & retry recovery processes delayed/repeated RADIUS accounting exactly once.
 * 4. Health checks and operational SecretRedactor sanitize secrets, tokens, and voucher credentials.
 */
final class Stage13ReliabilityAndRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private string $radiusToken = 's13-phpunit-radius-token';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config([
            'wifi_roam.release_access.customer_accounts_enabled' => true,
            'wifi_roam.radius_internal_token' => $this->radiusToken,
        ]);
    }

    public function test_01_stale_cache_never_authorizes_purchase_or_revoked_voucher_authentication(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's13-adm1@example.test', 'S13 Admin 1');
        $customer = $this->createUserWithRole('customer_account', 's13-cust1@example.test', 'S13 Customer 1');

        $partnerId = SyntheticRoamingFixtures::createPartner('S13-CACHE-P');
        $networkId = SyntheticRoamingFixtures::createNetwork($partnerId, 'NET-S13-CACHE');
        SyntheticRoamingFixtures::createRouter($partnerId, $networkId, 'nas-s13-cache', '10.250.0.41', 'V7');

        $pkg = app(PackageManagerService::class)->createPackageWithInitialVersion([
            'code' => 'PKG-S13-CACHE',
            'name_en' => 'Stage 13 Cache Safety 5GB',
            'name_ar' => 'باقة 5 جيجا',
            'data_limit_bytes' => 5_000_000_000,
            'time_limit_seconds' => 86400,
            'validity_duration_seconds' => 86400,
            'rate_limit_up_kbps' => 4096,
            'rate_limit_down_kbps' => 10240,
            'credential_mode' => 'EQUAL_CREDENTIALS',
            'list_price' => '2000.0000',
            'currency_code' => 'YER',
        ], (int) $admin->id);

        $batch = app(VoucherGeneratorService::class)->generateBatch((int) $pkg['version_id'], 2, 'COMMERCIAL_PREPAID', actorUserId: (int) $admin->id);
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase((int) $batch['batch_id'], (int) $admin->id);

        // Poison application cache with inflated wallet balances while authoritative DB balance is 500 YER (< 2000 YER)
        app(CustomerWalletService::class)->fundWalletByAdmin((int) $customer->id, '500.0000', 'S13-C-REF', 's13-c-fund-1', (int) $admin->id);
        Cache::put("customer_wallet_balance:{$customer->id}", '999999.0000', 600);
        Cache::put("wallet:{$customer->id}", ['balance' => '999999.0000'], 600);

        $caughtInsufficient = false;
        try {
            app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, (int) $pkg['package_id'], 's13-cache-buy-fail', 1);
        } catch (DomainException $e) {
            $caughtInsufficient = true;
            $this->assertStringContainsStringIgnoringCase('insufficient', $e->getMessage());
        }
        $this->assertTrue($caughtInsufficient, 'Purchase must reject using authoritative DB wallet balance despite poisoned cache.');
        $this->assertSame(0, DB::table('customer_card_purchases')->count());

        // Fund enough to purchase 1 card, then revoke voucher in DB while poisoning cache with ACTIVE state
        app(CustomerWalletService::class)->fundWalletByAdmin((int) $customer->id, '2000.0000', 'S13-C-REF2', 's13-c-fund-2', (int) $admin->id);
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, (int) $pkg['package_id'], 's13-cache-buy-ok', 1);
        $voucherId = (int) $purchase['cards'][0]['voucher_id'];
        $username = (string) $purchase['cards'][0]['username'];

        DB::table('vouchers')->where('id', $voucherId)->update(['status' => 'REVOKED']);
        Cache::put("voucher:{$username}", ['status' => 'ACTIVE', 'eligible' => true], 600);

        // RADIUS authorize MUST reject revoked voucher from authoritative DB
        $this->withHeaders(['X-Radius-Internal-Token' => $this->radiusToken])
            ->postJson('/api/internal/radius/authorize', [
                'username' => $username,
                'password' => $username,
                'nas_id' => 'nas-s13-cache',
                'nas_src_ip' => '10.250.0.41',
                'acct_session_id' => 's13-revoked-sess',
            ])->assertStatus(401);
    }

    public function test_02_storage_write_failure_during_evidence_upload_leaves_zero_orphan_records(): void
    {
        $customer = $this->createUserWithRole('customer_account', 's13-cust2@example.test', 'S13 Customer 2');

        $req = app(CustomerWalletService::class)->submitRechargeRequest(
            customerUserId: (int) $customer->id,
            requestedAmount: '10000.0000',
            paymentMethod: 'BANK_TRANSFER',
            paymentReference: 'S13-DISK-FAIL-REF',
            customerNotes: 'Disk failure test',
        );
        $requestId = (int) ($req['recharge_request']['id'] ?? $req['id']);

        // Simulate disk/storage failure when writing private payment evidence
        $failingDisk = \Mockery::mock(Filesystem::class);
        $failingDisk->shouldReceive('put')->andThrow(new RuntimeException('Simulated ENOSPC disk full error'));
        $failingDisk->shouldReceive('putFileAs')->andThrow(new RuntimeException('Simulated ENOSPC disk full error'));
        $failingDisk->shouldReceive('delete')->andReturn(true);
        Storage::shouldReceive('disk')->andReturn($failingDisk);

        $pdfBytes = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF";
        $file = UploadedFile::fake()->createWithContent('receipt.pdf', $pdfBytes);

        $failed = false;
        try {
            app(RechargeEvidenceService::class)->storeAttachments(
                rechargeRequestId: $requestId,
                customerUserId: (int) $customer->id,
                uploadedFiles: [$file],
            );
        } catch (RuntimeException $e) {
            $failed = true;
            $this->assertStringContainsString('ENOSPC', $e->getMessage());
        }

        $this->assertTrue($failed, 'Storage failure must surface rather than silently succeed.');
        $this->assertSame(0, DB::table('customer_wallet_recharge_evidences')->where('recharge_request_id', $requestId)->count());
        $this->assertSame('0.0000', (string) DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
    }

    public function test_03_outbox_worker_interruption_and_delayed_repeated_radius_accounting_recover_exactly_once(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's13-adm3@example.test', 'S13 Admin 3');
        $customer = $this->createUserWithRole('customer_account', 's13-cust3@example.test', 'S13 Customer 3');

        $partnerId = SyntheticRoamingFixtures::createPartner('S13-RETRY-P');
        $networkId = SyntheticRoamingFixtures::createNetwork($partnerId, 'NET-S13-RETRY');
        SyntheticRoamingFixtures::createRouter($partnerId, $networkId, 'nas-s13-retry', '10.250.0.42', 'V7');

        $now = Carbon::now('UTC');
        app(TariffManagerService::class)->publishTariffVersion($partnerId, null, '100.0000', 'YER', $now->copy()->subDay(), (int) $admin->id);
        app(TariffManagerService::class)->publishPlatformCommissionRule('20.0000', '0.0000', 'YER', $now->copy()->subDay(), $partnerId);

        $pkg = app(PackageManagerService::class)->createPackageWithInitialVersion([
            'code' => 'PKG-S13-RETRY',
            'name_en' => 'Stage 13 Retry 10GB',
            'name_ar' => 'تجوال 10 جيجا',
            'data_limit_bytes' => 10_000_000_000,
            'time_limit_seconds' => 86400,
            'validity_duration_seconds' => 86400,
            'rate_limit_up_kbps' => 4096,
            'rate_limit_down_kbps' => 10240,
            'credential_mode' => 'EQUAL_CREDENTIALS',
            'list_price' => '1500.0000',
            'currency_code' => 'YER',
        ], (int) $admin->id);

        $batch = app(VoucherGeneratorService::class)->generateBatch((int) $pkg['version_id'], 1, 'COMMERCIAL_PREPAID', actorUserId: (int) $admin->id);
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase((int) $batch['batch_id'], (int) $admin->id);
        app(CustomerWalletService::class)->fundWalletByAdmin((int) $customer->id, '3000.0000', 'S13-R-REF', 's13-r-fund-1', (int) $admin->id);
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, (int) $pkg['package_id'], 's13-r-buy-1', 1);
        $username = (string) $purchase['cards'][0]['username'];

        // Authorize & send Start + Interim + duplicate Interim + delayed Stop
        $this->withHeaders(['X-Radius-Internal-Token' => $this->radiusToken])
            ->postJson('/api/internal/radius/authorize', [
                'username' => $username,
                'password' => $username,
                'nas_id' => 'nas-s13-retry',
                'nas_src_ip' => '10.250.0.42',
                'acct_session_id' => 's13-retry-sess-1',
            ])->assertOk();

        foreach ([
            ['Start', 0, 0, 0],
            ['Interim-Update', 500_000_000, 500_000_000, 120],
            ['Interim-Update', 500_000_000, 500_000_000, 120], // exact duplicate
            ['Stop', 1_000_000_000, 1_000_000_000, 300],
            ['Stop', 1_000_000_000, 1_000_000_000, 300], // delayed repeated Stop
        ] as [$statusType, $inOctets, $outOctets, $sessTime]) {
            $this->withHeaders(['X-Radius-Internal-Token' => $this->radiusToken])
                ->postJson('/api/internal/radius/accounting', [
                    'username' => $username,
                    'nas_id' => 'nas-s13-retry',
                    'nas_src_ip' => '10.250.0.42',
                    'acct_session_id' => 's13-retry-sess-1',
                    'status_type' => $statusType,
                    'in_octets' => $inOctets,
                    'in_gigawords' => 0,
                    'out_octets' => $outOctets,
                    'out_gigawords' => 0,
                    'session_time' => $sessTime,
                ])->assertOk();
        }

        // Simulate interrupted worker leaving outbox events in PENDING with attempts=1
        DB::table('outbox_events')
            ->where('status', 'PENDING')
            ->update(['attempts' => 1, 'last_error' => 'Simulated worker SIGTERM']);

        $billing = app(UsageBillingService::class);
        $firstRun = $billing->processPendingOutbox(100);
        $secondRun = $billing->processPendingOutbox(100);

        $this->assertGreaterThanOrEqual(1, $firstRun);
        $this->assertSame(0, $secondRun, 'Re-running outbox worker after recovery must be idempotent (0 duplicate billing).');

        $totalBillableBytes = (int) DB::table('partner_entitlements')->where('partner_id', $partnerId)->sum('billable_bytes');
        $this->assertSame(2_000_000_000, $totalBillableBytes, 'Total billed bytes must equal exactly 2,000,000,000 across repeated/delayed packets.');

        $recon = app(IndependentFinancialReconciliationService::class)->runFullReconciliation();
        $this->assertSame('RECONCILED', $recon['status']);
        $this->assertSame(0, (int) $recon['discrepancy_count']);
    }

    public function test_04_health_endpoints_and_operational_log_redaction_protect_secrets_and_voucher_credentials(): void
    {
        $this->getJson('/api/v1/health/live')->assertOk();
        $ready = $this->getJson('/api/v1/health/ready')->assertOk();
        $body = (string) $ready->getContent();
        $this->assertStringNotContainsString($this->radiusToken, $body);
        $this->assertStringNotContainsString('DB_PASSWORD', $body);

        // Verify SecretRedactor scrubs secrets, backup passphrases, Bearer tokens, and voucher credentials
        $redacted = SecretRedactor::redact([
            'radius_secret' => 'super-secret-nas-key',
            'voucher_code' => 'WR99887766',
            'voucher_secret' => 'VOUCHER_PASS_123',
            'secret_verifier' => '$2y$12$fakehash',
            'backup_key' => 'aes-256-cbc-passphrase',
            'authorization' => 'Bearer eyJhbGciOiJIUzI1NiJ9.secret.sig',
            'safe_metric' => 'ok',
        ]);

        $this->assertSame('[REDACTED]', $redacted['radius_secret']);
        $this->assertSame('[REDACTED]', $redacted['voucher_code']);
        $this->assertSame('[REDACTED]', $redacted['voucher_secret']);
        $this->assertSame('[REDACTED]', $redacted['secret_verifier']);
        $this->assertSame('[REDACTED]', $redacted['backup_key']);
        $this->assertSame('[REDACTED]', $redacted['authorization']);
        $this->assertSame('ok', $redacted['safe_metric']);

        $sanitizedText = SecretRedactor::redactText(
            'Auth failed radius_secret=mySecret123 Bearer abc.def.ghi passphrase=vaultKey99'
        );
        $this->assertIsString($sanitizedText);
        $this->assertStringNotContainsString('mySecret123', $sanitizedText);
        $this->assertStringNotContainsString('abc.def.ghi', $sanitizedText);
        $this->assertStringNotContainsString('vaultKey99', $sanitizedText);
    }

    private function createUserWithRole(string $roleSlug, string $email, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'email' => $email,
            'status' => 'ACTIVE',
        ]);
        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }
}
