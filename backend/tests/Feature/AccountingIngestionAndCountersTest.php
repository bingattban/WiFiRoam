<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\UsageAccounting\Services\CounterNormalizer;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class AccountingIngestionAndCountersTest extends TestCase
{
    use RefreshDatabase;

    private string $gatewayToken = 'test_radius_acct_token_14';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config()->set('wifi_roam.radius_internal_token', $this->gatewayToken);
    }

    public function test_accounting_ingestion_validates_auth_malformed_unknown_nas_and_nas_lifecycle_without_quota_deduction(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('A14-1');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-A14-1');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-a14-1', '10.99.20.1');

        $versionId = SyntheticRoamingFixtures::createPackageVariant(
            code: 'PKG-A14-10GB',
            credentialMode: 'EQUAL_CREDENTIALS',
            dataLimitBytes: 10_000_000_000,
            timeLimitSeconds: 36_000,
            validityDurationSeconds: 86_400,
        );

        $batch = app(VoucherGeneratorService::class)->generateBatch(
            packageVersionId: $versionId,
            quantity: 1,
            fundingType: 'COMMERCIAL_PREPAID',
            markAsSold: true,
        );
        $voucher = $batch['vouchers'][0];

        $auth = app(QuotaRoamingEngine::class)->authorize('nas-a14-1', $voucher['username'], $voucher['username'], 'sess-a14-1');
        $this->assertSame('ACCEPT', $auth['decision']);
        $sessionId = (int) $auth['session_id'];
        $classToken = (string) $auth['reply_attributes']['Class'];

        // 1. Unauthorized gateway call -> 401, zero quota change
        $this->postJson('/api/internal/radius/accounting', [
            'nas_id' => 'nas-a14-1',
            'acct_session_id' => 'sess-a14-1',
            'status_type' => 'Interim-Update',
            'in_octets' => 10_000_000,
        ])->assertStatus(401);

        // 2. Malformed status_type -> 422 MALFORMED_PACKET, zero quota change
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => 'nas-a14-1',
                'acct_session_id' => 'sess-a14-1',
                'status_type' => 'Invalid-Status',
                'in_octets' => 10_000_000,
                'class_token' => $classToken,
            ])
            ->assertStatus(422)
            ->assertJsonPath('anomaly_flag', 'MALFORMED_PACKET')
            ->assertJsonPath('processing_status', 'REJECTED_MALFORMED');

        // 3. Out-of-bounds low octets (>= 2^32) or negative gigawords -> 422 MALFORMED_PACKET
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => 'nas-a14-1',
                'acct_session_id' => 'sess-a14-1',
                'status_type' => 'Interim-Update',
                'in_octets' => 4_294_967_296,
                'class_token' => $classToken,
            ])
            ->assertStatus(422)
            ->assertJsonPath('anomaly_flag', 'MALFORMED_PACKET');

        // Malformed supplied counters must not silently become zero, especially on Stop.
        foreach (['garbage', 1.5, ['unexpected']] as $counter) {
            $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
                ->postJson('/api/internal/radius/accounting', [
                    'nas_id' => 'nas-a14-1',
                    'acct_session_id' => 'sess-a14-1',
                    'status_type' => 'Stop',
                    'in_octets' => $counter,
                    'class_token' => $classToken,
                ])
                ->assertStatus(422)
                ->assertJsonPath('anomaly_flag', 'MALFORMED_PACKET');
        }
        $this->assertDatabaseHas('roaming_sessions', ['id' => $sessionId, 'state' => 'ACTIVE']);

        // 4. Unknown NAS -> rejected with UNKNOWN_NAS, zero quota change
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => 'nas-does-not-exist',
                'acct_session_id' => 'sess-a14-1',
                'status_type' => 'Interim-Update',
                'in_octets' => 10_000_000,
            ])
            ->assertOk()
            ->assertJsonPath('accepted', false)
            ->assertJsonPath('anomaly_flag', 'UNKNOWN_NAS');

        // Verify zero quota was consumed by any of the above rejected packets
        $quotaBefore = DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->first();
        $this->assertSame(0, (int) $quotaBefore->confirmed_bytes_consumed);

        // 5. NAS Lifecycle event (Accounting-On after router reboot) -> durable receipt, zero deduction, locks open session UNCERTAIN
        $nasOn = $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => 'nas-a14-1',
                'acct_session_id' => 'nas-boot-01',
                'status_type' => 'Accounting-On',
                'event_timestamp_epoch' => now('UTC')->addSecond()->timestamp,
                'acct_delay_time' => '2',
            ])
            ->assertOk()
            ->assertJsonPath('accepted', true)
            ->assertJsonPath('delta_bytes', 0)
            ->assertJsonPath('processing_status', 'NAS_LIFECYCLE');

        $receiptUuid = (string) $nasOn->json('receipt_uuid');
        $this->assertNotSame('', $receiptUuid);
        $this->assertDatabaseHas('raw_accounting_observations', [
            'receipt_uuid' => $receiptUuid,
            'status_type' => 'Accounting-On',
            'processing_status' => 'NAS_LIFECYCLE',
            'acct_delay_time_seconds' => 2,
        ]);
        $this->assertSame('UNCERTAIN', (string) DB::table('roaming_sessions')->where('id', $sessionId)->value('state'));
        $this->assertSame(0, (int) DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->value('confirmed_bytes_consumed'));
    }

    public function test_durable_raw_receipt_64bit_gigawords_rollover_and_non_negative_reset_handling(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('A14-2');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-A14-2');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-a14-2', '10.99.20.2');

        $versionId = SyntheticRoamingFixtures::createPackageVariant(
            code: 'PKG-A14-20GB',
            credentialMode: 'EQUAL_CREDENTIALS',
            dataLimitBytes: 20_000_000_000,
            timeLimitSeconds: 36_000,
            validityDurationSeconds: 86_400,
        );

        $batch = app(VoucherGeneratorService::class)->generateBatch(
            packageVersionId: $versionId,
            quantity: 1,
            fundingType: 'COMMERCIAL_PREPAID',
            markAsSold: true,
        );
        $voucher = $batch['vouchers'][0];

        $auth = app(QuotaRoamingEngine::class)->authorize('nas-a14-2', $voucher['username'], $voucher['username'], 'sess-a14-64b');
        $classToken = (string) $auth['reply_attributes']['Class'];
        $accounting = app(UsageAccountingEngine::class);

        // 1. Report 64-bit counters exceeding 32-bit range in BOTH directions:
        // Input: 1 gigaword (4,294,967,296) + 500,000,000 = 4,794,967,296
        // Output: 1 gigaword (4,294,967,296) + 200,000,000 = 4,494,967,296
        // Total: 9,289,934,592 bytes
        $first = $accounting->ingest(
            nasIdentifier: 'nas-a14-2',
            acctSessionId: 'sess-a14-64b',
            statusType: 'Interim-Update',
            inputOctets: 500_000_000,
            inputGigawords: 1,
            outputOctets: 200_000_000,
            outputGigawords: 1,
            sessionTimeSeconds: 900,
            classToken: $classToken,
            eventTimestampUtc: '2026-12-19T16:15:00Z',
        );

        $this->assertTrue($first['accepted']);
        $this->assertFalse($first['deduplicated']);
        $this->assertSame(9_289_934_592, $first['delta_bytes']);
        $this->assertSame('ACCEPTED', $first['processing_status']);
        $this->assertNotEmpty($first['receipt_uuid']);

        // 2. Duplicate re-delivery returns original receipt_uuid, zero repeat deduction
        $dup = $accounting->ingest(
            nasIdentifier: 'nas-a14-2',
            acctSessionId: 'sess-a14-64b',
            statusType: 'Interim-Update',
            inputOctets: 500_000_000,
            inputGigawords: 1,
            outputOctets: 200_000_000,
            outputGigawords: 1,
            sessionTimeSeconds: 900,
            classToken: $classToken,
            eventTimestampUtc: '2026-12-19T16:15:00Z',
        );

        $this->assertTrue($dup['deduplicated']);
        $this->assertSame(0, $dup['delta_bytes']);
        $this->assertSame($first['receipt_uuid'], $dup['receipt_uuid']);
        $this->assertSame('DEDUPLICATED', $dup['processing_status']);

        // 3. Counter reset/regression (drops back to 100,000 bytes) -> NEVER treated as negative consumption
        $reset = $accounting->ingest(
            nasIdentifier: 'nas-a14-2',
            acctSessionId: 'sess-a14-64b',
            statusType: 'Interim-Update',
            inputOctets: 50_000,
            inputGigawords: 0,
            outputOctets: 50_000,
            outputGigawords: 0,
            sessionTimeSeconds: 960,
            classToken: $classToken,
        );

        $this->assertTrue($reset['accepted']);
        $this->assertSame(0, $reset['delta_bytes']);
        $this->assertSame('ANOMALY_COUNTER_REGRESSION', $reset['anomaly_flag']);

        // Confirmed consumption remains strictly 9,289,934,592 bytes
        $this->assertSame(
            9_289_934_592,
            (int) DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->value('confirmed_bytes_consumed'),
        );
    }

    public function test_class_cannot_bind_a_stop_to_a_different_nas_session_identity(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('QA-CLASS-ID');
        $network = SyntheticRoamingFixtures::createNetwork($partner, 'QA-CLASS-ID-NET');
        SyntheticRoamingFixtures::createRouter($partner, $network, 'qa-class-nas', '10.99.26.13');
        $version = SyntheticRoamingFixtures::createPackageVariant('QA-CLASS-PKG', 'CODE_ONLY', 1_000_000_000, 3600);
        $voucher = app(VoucherGeneratorService::class)->generateBatch($version, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];
        $auth = app(QuotaRoamingEngine::class)->authorize('qa-class-nas', $voucher['username'], '', 'class-original');
        $class = (string) $auth['reply_attributes']['Class'];

        $payload = [
            'nas_id' => 'qa-class-nas',
            'acct_session_id' => 'class-different',
            'status_type' => 'Stop',
            'class_token' => $class,
            'in_octets' => 100,
            'session_time' => 60,
        ];
        $first = $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', $payload)
            ->assertOk()->assertJsonPath('accepted', false)
            ->assertJsonPath('anomaly_flag', 'CLASS_SESSION_ID_MISMATCH');
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', $payload)
            ->assertOk()->assertJsonPath('accepted', false)
            ->assertJsonPath('deduplicated', true)
            ->assertJsonPath('anomaly_flag', 'CLASS_SESSION_ID_MISMATCH')
            ->assertJsonPath('receipt_uuid', $first->json('receipt_uuid'));

        $this->assertDatabaseHas('roaming_sessions', ['id' => $auth['session_id'], 'state' => 'ACTIVE']);
        $this->assertSame(0, (int) DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->value('confirmed_bytes_consumed'));
        $this->assertDatabaseCount('accepted_usage_records', 0);

        $payload['acct_session_id'] = 'class-original';
        $payload['class_token'] = ['invalid'];
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', $payload)
            ->assertStatus(422)->assertJsonPath('anomaly_flag', 'MALFORMED_PACKET');
        $payload['class_token'] = ' '.$class;
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', $payload)
            ->assertStatus(422)->assertJsonPath('anomaly_flag', 'MALFORMED_PACKET');
        $payload['class_token'] = $class;
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', $payload)
            ->assertOk()->assertJsonPath('accepted', true)->assertJsonPath('delta_bytes', 100);
        $this->assertDatabaseHas('roaming_sessions', ['id' => $auth['session_id'], 'state' => 'CLOSED_VERIFIED']);
    }

    public function test_regressing_time_or_direction_cannot_release_quota_even_with_increasing_total_octets(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('QA-RESET');
        $network = SyntheticRoamingFixtures::createNetwork($partner, 'QA-RESET-NET');
        SyntheticRoamingFixtures::createRouter($partner, $network, 'qa-reset-nas', '10.99.26.14');
        $version = SyntheticRoamingFixtures::createPackageVariant('QA-RESET-PKG', 'CODE_ONLY', 1_000_000_000, 3600);
        $voucher = app(VoucherGeneratorService::class)->generateBatch($version, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];
        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);
        $auth = $roaming->authorize('qa-reset-nas', $voucher['username'], '', 'reset-before-stop');
        $class = (string) $auth['reply_attributes']['Class'];

        $accounting->ingest('qa-reset-nas', 'reset-before-stop', 'Interim-Update', 500, 0, 500, 0, 100, $class);

        // Total is higher, but elapsed time decreased. No closure may occur.
        $regressedTime = $accounting->ingest('qa-reset-nas', 'reset-before-stop', 'Stop', 600, 0, 600, 0, 10, $class);
        $this->assertSame('ANOMALY_COUNTER_REGRESSION', $regressedTime['anomaly_flag']);
        $this->assertSame(0, $regressedTime['delta_bytes']);
        $this->assertDatabaseHas('roaming_sessions', ['id' => $auth['session_id'], 'state' => 'UNCERTAIN']);

        // Download growth cannot mask a reset of upload counters.
        $regressedDirection = $accounting->ingest('qa-reset-nas', 'reset-before-stop', 'Stop', 1, 0, 2000, 0, 110, $class);
        $this->assertSame('ANOMALY_COUNTER_REGRESSION', $regressedDirection['anomaly_flag']);
        $this->assertSame(0, $regressedDirection['delta_bytes']);
        $quota = DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->first();
        $this->assertSame(1000, (int) $quota->confirmed_bytes_consumed);
        $this->assertSame(999_999_000, (int) $quota->uncertain_bytes_locked);
        $this->assertSame(3500, (int) $quota->uncertain_seconds_locked);
        $this->assertSame(1, DB::table('quota_ledger_entries')->where('voucher_id', $voucher['id'])->where('entry_type', 'LOCK_UNCERTAIN')->count());

        // Proper final monotonic evidence can settle the uncertain reservation.
        $validStop = $accounting->ingest('qa-reset-nas', 'reset-before-stop', 'Stop', 700, 0, 800, 0, 120, $class);
        $this->assertSame(500, $validStop['delta_bytes']);
        $this->assertDatabaseHas('roaming_sessions', ['id' => $auth['session_id'], 'state' => 'CLOSED_VERIFIED']);
        $this->assertSame(0, (int) DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->value('uncertain_bytes_locked'));
    }

    public function test_counter_normalizer_rejects_signed_integer_overflow_without_float_coercion(): void
    {
        $normalizer = new CounterNormalizer;
        $valid = $normalizer->normalize(4_294_967_295, 2_147_483_647, 0, 0);
        $this->assertSame(PHP_INT_MAX, $valid['total_octets_64']);

        foreach ([[0, 2_147_483_648, 0, 0], [4_294_967_295, 2_147_483_647, 1, 0]] as $counters) {
            try {
                $normalizer->normalize(...$counters);
                $this->fail('Expected unrepresentable counters to be rejected.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('range', $e->getMessage());
            }
        }
    }

    public function test_distinct_nas_restarts_with_same_session_identity_are_not_deduplicated_when_timestamps_differ(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('QA-BOOT');
        $network = SyntheticRoamingFixtures::createNetwork($partner, 'QA-BOOT-NET');
        SyntheticRoamingFixtures::createRouter($partner, $network, 'qa-boot-router', '10.99.26.11');
        $accounting = app(UsageAccountingEngine::class);

        $first = $accounting->ingest('qa-boot-router', '', 'Accounting-On', 0, 0, 0, 0, eventTimestampUtc: '2026-12-01T10:00:00Z');
        $second = $accounting->ingest('qa-boot-router', '', 'Accounting-On', 0, 0, 0, 0, eventTimestampUtc: '2026-12-01T11:00:00Z');
        $replay = $accounting->ingest('qa-boot-router', '', 'Accounting-On', 0, 0, 0, 0, eventTimestampUtc: '2026-12-01T11:00:00Z');
        $this->assertFalse($first['deduplicated']);
        $this->assertFalse($second['deduplicated']);
        $this->assertTrue($replay['deduplicated']);
        $this->assertNotSame($first['receipt_uuid'], $second['receipt_uuid']);
        $this->assertSame($second['receipt_uuid'], $replay['receipt_uuid']);
        $this->assertDatabaseCount('raw_accounting_observations', 2);
    }

    public function test_late_boot_cannot_hold_newer_session_and_missing_timestamp_is_quarantined(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('QA-BOOT-LATE');
        $network = SyntheticRoamingFixtures::createNetwork($partner, 'QA-BOOT-LATE-NET');
        SyntheticRoamingFixtures::createRouter($partner, $network, 'qa-boot-late', '10.99.26.12');
        $versionId = SyntheticRoamingFixtures::createPackageVariant(
            code: 'PKG-BOOT-LATE',
            credentialMode: 'EQUAL_CREDENTIALS',
            dataLimitBytes: 1_000_000_000,
            timeLimitSeconds: 3600,
            validityDurationSeconds: 86400,
        );
        $voucher = app(VoucherGeneratorService::class)->generateBatch(
            packageVersionId: $versionId,
            quantity: 1,
            fundingType: 'COMMERCIAL_PREPAID',
            markAsSold: true,
        )['vouchers'][0];
        $accounting = app(UsageAccountingEngine::class);
        $boot = now('UTC')->subMinute();
        $accounting->ingest('qa-boot-late', '', 'Accounting-On', 0, 0, 0, 0, eventTimestampUtc: $boot->toIso8601String());
        $auth = app(QuotaRoamingEngine::class)->authorize('qa-boot-late', $voucher['username'], $voucher['username'], 'reused');
        $this->assertSame('ACCEPT', $auth['decision']);

        $late = $accounting->ingest('qa-boot-late', '', 'Accounting-On', 0, 0, 0, 0, eventTimestampUtc: $boot->copy()->subMinute()->toIso8601String());
        $this->assertSame('LATE_NAS_LIFECYCLE', $late['anomaly_flag']);
        $this->assertDatabaseHas('roaming_sessions', ['id' => $auth['session_id'], 'state' => 'ACTIVE']);

        $unknown = $accounting->ingest('qa-boot-late', '', 'Accounting-On', 0, 0, 0, 0, acctDelayTimeSeconds: 8);
        $this->assertSame('QUARANTINED_CONFLICT', $unknown['processing_status']);
        $this->assertSame('NAS_EVENT_TIME_UNVERIFIED', $unknown['anomaly_flag']);
        $this->assertDatabaseHas('raw_accounting_observations', [
            'receipt_uuid' => $unknown['receipt_uuid'],
            'event_timestamp_utc' => null,
            'acct_delay_time_seconds' => 8,
        ]);
        $this->assertDatabaseHas('roaming_sessions', ['id' => $auth['session_id'], 'state' => 'UNCERTAIN']);
        $this->assertSame(0, (int) DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->value('confirmed_bytes_consumed'));
    }
}
