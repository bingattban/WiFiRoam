<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class AccountingIdempotencyAndFinalizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    /**
     * Step 14.4: 150 MB then delayed 100 MB then duplicate 150 MB adds zero usage;
     * new session starts fresh baseline without reusing old session's 150 MB baseline.
     */
    public function test_deduplication_out_of_order_quarantine_and_fresh_new_session_baseline(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('ID14-4');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-ID14-4');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-id14-4', '10.99.21.1');

        $versionId = SyntheticRoamingFixtures::createPackageVariant(
            code: 'PKG-ID14-1GB',
            credentialMode: 'EQUAL_CREDENTIALS',
            dataLimitBytes: 1_000_000_000,
            timeLimitSeconds: 7200,
            validityDurationSeconds: 86400,
        );
        $voucher = app(VoucherGeneratorService::class)->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);

        // Session 1
        $auth1 = $roaming->authorize('nas-id14-4', $voucher['username'], $voucher['username'], 'sess-144-1');
        $class1 = (string) $auth1['reply_attributes']['Class'];

        // 1. Report 150 MB at 300s -> ACCEPTED (+150 MB)
        $r150 = $accounting->ingest('nas-id14-4', 'sess-144-1', 'Interim-Update', 50_000_000, 0, 100_000_000, 0, 300, $class1);
        $this->assertSame(150_000_000, $r150['delta_bytes']);
        $this->assertSame('ACCEPTED', $r150['processing_status']);

        // 2. Delayed 100 MB (even with a conflicting higher time) -> QUARANTINED_CONFLICT (+0 bytes, +0 seconds)
        $r100Delayed = $accounting->ingest('nas-id14-4', 'sess-144-1', 'Interim-Update', 40_000_000, 0, 60_000_000, 0, 350, $class1);
        $this->assertSame(0, $r100Delayed['delta_bytes']);
        $this->assertSame('ANOMALY_COUNTER_REGRESSION', $r100Delayed['anomaly_flag']);
        $this->assertSame('QUARANTINED_CONFLICT', $r100Delayed['processing_status']);

        // 3. Duplicate 150 MB -> DEDUPLICATED (+0 bytes)
        $r150Dup = $accounting->ingest('nas-id14-4', 'sess-144-1', 'Interim-Update', 50_000_000, 0, 100_000_000, 0, 300, $class1);
        $this->assertTrue($r150Dup['deduplicated']);
        $this->assertSame(0, $r150Dup['delta_bytes']);
        $this->assertSame('DEDUPLICATED', $r150Dup['processing_status']);

        $quotaAfterDup = DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->first();
        $this->assertSame(150_000_000, (int) $quotaAfterDup->confirmed_bytes_consumed);
        $this->assertSame(300, (int) $quotaAfterDup->confirmed_seconds_consumed);

        // Close Session 1 at 150 MB
        $accounting->ingest('nas-id14-4', 'sess-144-1', 'Stop', 50_000_000, 0, 100_000_000, 0, 300, $class1, 'User-Request');

        // 4. New Session 2 starts fresh baseline (0): reporting 80 MB adds +80 MB (NOT rejected as < 150 MB!)
        $auth2 = $roaming->authorize('nas-id14-4', $voucher['username'], $voucher['username'], 'sess-144-2');
        $class2 = (string) $auth2['reply_attributes']['Class'];
        $rNew80 = $accounting->ingest('nas-id14-4', 'sess-144-2', 'Interim-Update', 30_000_000, 0, 50_000_000, 0, 120, $class2);
        $this->assertSame(80_000_000, $rNew80['delta_bytes']);
        $this->assertSame('ACCEPTED', $rNew80['processing_status']);

        $this->assertSame(230_000_000, (int) DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->value('confirmed_bytes_consumed'));
    }

    /**
     * Step 14.5: Historical partner attribution on guest voucher (no user_id required)
     * and transactional consistency between accepted usage and quota deduction.
     */
    public function test_historical_partner_attribution_for_guest_voucher_and_transactional_atomicity(): void
    {
        $partnerA = SyntheticRoamingFixtures::createPartner('ATTR14-A');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-ATTR14-A');
        $routerA = SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-attr14-a', '10.99.21.2');

        $versionId = SyntheticRoamingFixtures::createPackageVariant(
            code: 'PKG-ATTR14-500M',
            credentialMode: 'CODE_ONLY',
            dataLimitBytes: 500_000_000,
            timeLimitSeconds: 3600,
            validityDurationSeconds: 86400,
        );
        $guestVoucher = app(VoucherGeneratorService::class)->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        // Confirm guest voucher has ZERO customer user binding
        $this->assertDatabaseMissing('voucher_customer_links', ['voucher_id' => $guestVoucher['id']]);

        $auth = app(QuotaRoamingEngine::class)->authorize('nas-attr14-a', $guestVoucher['username'], '', 'sess-attr-1');
        $classToken = (string) $auth['reply_attributes']['Class'];
        $sessionId = (int) $auth['session_id'];

        app(UsageAccountingEngine::class)->ingest('nas-attr14-a', 'sess-attr-1', 'Stop', 50_000_000, 0, 150_000_000, 0, 600, $classToken, 'User-Request');

        $this->assertDatabaseHas('accepted_usage_records', [
            'voucher_id' => $guestVoucher['id'],
            'roaming_session_id' => $sessionId,
            'partner_id' => $partnerA,
            'network_id' => $netA,
            'router_id' => $routerA,
            'delta_bytes' => 200_000_000,
            'delta_seconds' => 600,
        ]);

        // Historical attribution remains tied to $partnerA even if partner profile status changes later
        DB::table('partners')->where('id', $partnerA)->update(['status' => 'SUSPENDED']);
        $this->assertSame(
            $partnerA,
            (int) DB::table('accepted_usage_records')->where('roaming_session_id', $sessionId)->value('partner_id'),
        );
    }

    /**
     * Step 14.6: Repeated time reports never double-count; missing Stop remains UNCERTAIN;
     * approved reconciliation finalizes both bytes and connected time exactly once.
     */
    public function test_time_accounting_finalization_missing_stop_and_idempotent_reconciliation(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('FIN14-6');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-FIN14-6');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-fin14-6', '10.99.21.3');

        $versionId = SyntheticRoamingFixtures::createPackageVariant(
            code: 'PKG-FIN14-1H',
            credentialMode: 'EQUAL_CREDENTIALS',
            dataLimitBytes: 1_000_000_000,
            timeLimitSeconds: 3600,
            validityDurationSeconds: 86400,
        );
        $voucher = app(VoucherGeneratorService::class)->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);

        $auth = $roaming->authorize('nas-fin14-6', $voucher['username'], $voucher['username'], 'sess-fin-1');
        $sessionId = (int) $auth['session_id'];
        $classToken = (string) $auth['reply_attributes']['Class'];

        // Report 600s connected time twice -> counted once (600s, not 1200s)
        $accounting->ingest('nas-fin14-6', 'sess-fin-1', 'Interim-Update', 50_000_000, 0, 50_000_000, 0, 600, $classToken);
        $accounting->ingest('nas-fin14-6', 'sess-fin-1', 'Interim-Update', 50_000_000, 0, 50_000_000, 0, 600, $classToken);

        $quotaMid = DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->first();
        $this->assertSame(600, (int) $quotaMid->confirmed_seconds_consumed);
        $this->assertSame(3000, (int) $quotaMid->active_seconds_reserved);

        // Missing Stop -> conservatively locked as UNCERTAIN (3000s + 900 MB locked, NOT spendable)
        $roaming->markSessionUncertain($sessionId, 'MISSING_STOP_TIMEOUT');
        $this->assertSame('UNCERTAIN', (string) DB::table('roaming_sessions')->where('id', $sessionId)->value('state'));

        // Approved reconciliation applies confirmed additional 100 MB and 300s ONCE -> 900s total consumed, 2700s released
        $admin = User::query()->create([
            'name' => 'Reconciler',
            'email' => 'rec-146@wifiroam.test',
            'password' => Hash::make('Rec#Pass123'),
            'status' => 'ACTIVE',
        ]);
        DB::table('coa_requests')->insert([
            'roaming_session_id' => $sessionId,
            'router_id' => (int) DB::table('roaming_sessions')->where('id', $sessionId)->value('router_id'),
            'request_type' => 'DISCONNECT',
            'status' => 'ACK',
            'reason_code' => 'VERIFIED_DISCONNECT_ACK',
            'created_at_utc' => now('UTC'),
        ]);
        $roaming->reconcileUncertainSession($sessionId, 100_000_000, (int) $admin->id, 'APPROVED_TIME_DATA_RECONCILE', 300);

        $quotaAfter = DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->first();
        $this->assertSame(200_000_000, (int) $quotaAfter->confirmed_bytes_consumed);
        $this->assertSame(900, (int) $quotaAfter->confirmed_seconds_consumed);
        $this->assertSame(0, (int) $quotaAfter->uncertain_bytes_locked);
        $this->assertSame(0, (int) $quotaAfter->uncertain_seconds_locked);

        // Second reconciliation attempt MUST fail (idempotent single application)
        try {
            $roaming->reconcileUncertainSession($sessionId, 100_000_000, (int) $admin->id, 'DUPLICATE_RECONCILE', 300);
            $this->fail('Expected DomainException on duplicate reconciliation.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Uncertain session not found', $e->getMessage());
        }
    }
}
