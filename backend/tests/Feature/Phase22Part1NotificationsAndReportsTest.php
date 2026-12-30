<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Operations\Services\NotificationDispatchService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class Phase22Part1NotificationsAndReportsTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $email, string $roleSlug): User
    {
        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        if ($roleId === null) {
            $roleId = DB::table('roles')->insertGetId([
                'slug' => $roleSlug,
                'name_en' => ucfirst(str_replace('_', ' ', $roleSlug)),
                'name_ar' => $roleSlug,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }

        $user = User::factory()->create([
            'email' => $email,
            'status' => 'ACTIVE',
        ]);

        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }

    public function test_notifications_dispatch_idempotency_retry_privacy_redaction_and_user_isolation(): void
    {
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]); // Retained future notification contract.
        $admin = $this->createUserWithRole('admin22@wifiroam.test', 'super_admin');
        $userA = $this->createUserWithRole('usera22@wifiroam.test', 'customer');
        $userB = $this->createUserWithRole('userb22@wifiroam.test', 'customer');

        Sanctum::actingAs($admin);

        // 1. Dispatch notification with sensitive credential material — must be redacted
        $payload = [
            'recipient_user_id' => $userA->id,
            'category' => 'FINANCIAL',
            'event_type' => 'statement.reconciled',
            'dedup_key' => 'stmt:reconciled:2026-12:userA',
            'title_ar' => 'اعتماد كشف الحساب الشهري',
            'title_en' => 'Monthly Statement Reconciled',
            'body_ar' => 'تم اعتماد الكشف. token=super-secret-token-999',
            'body_en' => 'Statement reconciled. password=DoNotLeakMe123',
            'payload' => [
                'statement_uuid' => 'stmt-001',
                'secret_verifier' => 'RAW-SECRET-VERIFIER',
                'nested' => ['voucher_password' => 'PLAIN-PASS'],
            ],
        ];

        $first = $this->postJson('/api/v1/admin/notifications/dispatch', $payload);
        $first->assertStatus(201)
            ->assertJsonPath('data.delivery_status', 'SENT')
            ->assertJsonPath('data.attempt_count', 1)
            ->assertJsonPath('data.deduplicated', false);

        $notificationId = (int) $first->json('data.notification_id');

        // Verify redaction in DB
        $row = DB::table('notifications')->where('id', $notificationId)->first();
        $this->assertNotNull($row);
        $this->assertStringNotContainsString('DoNotLeakMe123', (string) $row->body_en);
        $this->assertStringContainsString('password=[REDACTED]', (string) $row->body_en);
        $this->assertStringNotContainsString('super-secret-token-999', (string) $row->body_ar);
        $this->assertStringNotContainsString('RAW-SECRET-VERIFIER', (string) $row->payload_json);
        $this->assertStringNotContainsString('PLAIN-PASS', (string) $row->payload_json);

        // 2. Retry dispatch with identical dedup_key — notifies authorized recipient ONCE
        $retry = $this->postJson('/api/v1/admin/notifications/dispatch', $payload);
        $retry->assertStatus(200)
            ->assertJsonPath('data.notification_id', $notificationId)
            ->assertJsonPath('data.deduplicated', true)
            ->assertJsonPath('data.attempt_count', 1);

        $this->assertSame(1, DB::table('notifications')->where('user_id', $userA->id)->count());

        // 3. Delivery failure & safe in-place retry
        $failed = $this->postJson('/api/v1/admin/notifications/dispatch', [
            'recipient_user_id' => $userA->id,
            'channel' => 'WEBHOOK',
            'category' => 'OPERATIONAL',
            'event_type' => 'router.offline',
            'dedup_key' => 'router:offline:r1',
            'title_ar' => 'انقطاع جهاز توجيه',
            'title_en' => 'Router Offline',
            'body_ar' => 'انقطع الاتصال بجهاز التوجيه.',
            'body_en' => 'Router connectivity lost.',
        ]);
        $failed->assertStatus(201)
            ->assertJsonPath('data.delivery_status', 'FAILED')
            ->assertJsonPath('data.attempt_count', 1);

        $failedId = (int) $failed->json('data.notification_id');

        // Approval alone cannot prove delivery without a real transport. Retry in place.
        config()->set('wifi_roam.notifications.approved_external_channels', ['WEBHOOK']);
        $retried = $this->postJson("/api/v1/admin/notifications/{$failedId}/retry");
        $retried->assertStatus(200)
            ->assertJsonPath('data.notification_id', $failedId)
            ->assertJsonPath('data.delivery_status', 'FAILED')
            ->assertJsonPath('data.attempt_count', 2);

        $this->assertSame(2, DB::table('notifications')->where('user_id', $userA->id)->count());

        // 4. Zero cross-user leakage
        Sanctum::actingAs($userB);
        $this->getJson('/api/v1/notifications')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.notifications')
            ->assertJsonPath('data.unread_count', 0);

        $this->postJson("/api/v1/notifications/{$notificationId}/read")
            ->assertStatus(404);
    }

    public function test_usage_threshold_and_expiry_alerts_trigger_once_across_repeated_interim_evaluations(): void
    {
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]); // Retained future notification contract.
        $admin = $this->createUserWithRole('ops22@wifiroam.test', 'network_ops');
        $customer = $this->createUserWithRole('cust22@wifiroam.test', 'customer');

        // Seed package + batch + voucher + quota (85% data used, expires in 12 hours)
        $pkgId = DB::table('packages')->insertGetId([
            'code' => 'PKG-22-ALERT',
            'name_ar' => 'باقة تنبيهات',
            'name_en' => 'Alert Package',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $pvId = DB::table('package_versions')->insertGetId([
            'package_id' => $pkgId,
            'version_number' => 1,
            'data_limit_bytes' => 1000,
            'time_limit_seconds' => 3600,
            'validity_duration_seconds' => 86400,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => '500.0000',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $batchId = DB::table('voucher_batches')->insertGetId([
            'batch_code' => 'BATCH-22-A',
            'package_version_id' => $pvId,
            'funding_type' => 'COMMERCIAL_PREPAID',
            'quantity' => 1,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $asOf = Carbon::parse('2026-12-19 12:00:00', 'UTC');
        $voucherId = DB::table('vouchers')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'batch_id' => $batchId,
            'package_version_id' => $pvId,
            'code_lookup_hash' => hash('sha256', 'ALERT-CODE-22'),
            'username_display' => 'ALERT-CODE-22',
            'secret_verifier' => 'enc',
            'credential_mode' => 'CODE_ONLY',
            'funding_type' => 'COMMERCIAL_PREPAID',
            'status' => 'ACTIVE',
            'activated_at_utc' => $asOf->copy()->subHours(12)->format('Y-m-d H:i:s.u'),
            'expires_at_utc' => $asOf->copy()->addHours(12)->format('Y-m-d H:i:s.u'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('voucher_quotas')->insert([
            'voucher_id' => $voucherId,
            'total_bytes_granted' => 1000,
            'confirmed_bytes_consumed' => 850, // 85%
            'active_bytes_reserved' => 50,
            'uncertain_bytes_locked' => 0,
            'total_seconds_granted' => 3600,
            'confirmed_seconds_consumed' => 1000, // 27.7%
            'active_seconds_reserved' => 0,
            'uncertain_seconds_locked' => 0,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('voucher_customer_links')->insert([
            'voucher_id' => $voucherId,
            'customer_user_id' => $customer->id,
            'linked_at_utc' => now('UTC'),
        ]);

        // Customer configures rules (unapproved email_enabled must be forced false)
        Sanctum::actingAs($customer);
        $this->putJson('/api/v1/notifications/rules', [
            'rule_type' => 'QUOTA_DATA_PERCENT',
            'threshold_value' => 80,
            'in_app_enabled' => true,
            'email_enabled' => true,
        ])->assertStatus(200)
            ->assertJsonPath('data.rule.threshold_value', 80)
            ->assertJsonPath('data.rule.in_app_enabled', true)
            ->assertJsonPath('data.rule.email_enabled', false);

        $this->putJson('/api/v1/notifications/rules', [
            'rule_type' => 'EXPIRY_HOURS_BEFORE',
            'threshold_value' => 24,
            'in_app_enabled' => true,
        ])->assertStatus(200);

        $this->getJson('/api/v1/notifications/rules')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data.user_rules');

        // Evaluate 3 times (simulating repeated Interim packets)
        Sanctum::actingAs($admin);
        $eval1 = $this->postJson('/api/v1/admin/notifications/evaluate-alerts', [
            'voucher_id' => $voucherId,
            'as_of_utc' => $asOf->toIso8601String(),
        ]);
        $eval1->assertStatus(200)
            ->assertJsonPath('data.triggered_count', 2)
            ->assertJsonPath('data.deduplicated_count', 0);

        $eval2 = $this->postJson('/api/v1/admin/notifications/evaluate-alerts', [
            'voucher_id' => $voucherId,
            'as_of_utc' => $asOf->copy()->addMinutes(5)->toIso8601String(),
        ]);
        $eval2->assertStatus(200)
            ->assertJsonPath('data.triggered_count', 0)
            ->assertJsonPath('data.deduplicated_count', 2);

        $eval3 = $this->postJson('/api/v1/admin/notifications/evaluate-alerts', [
            'voucher_id' => $voucherId,
            'as_of_utc' => $asOf->copy()->addMinutes(10)->toIso8601String(),
        ]);
        $eval3->assertStatus(200)
            ->assertJsonPath('data.triggered_count', 0)
            ->assertJsonPath('data.deduplicated_count', 2);

        // Customer sees exactly 2 deduplicated alerts (1 QUOTA + 1 EXPIRY)
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/notifications')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data.notifications');
    }

    public function test_authoritative_reports_and_unified_scoped_filters_enforce_isolation_and_reconcile_totals(): void
    {
        config(['wifi_roam.release_access.agent_sales_enabled' => true]); // Retained deferred agent reports.
        $financeAdmin = $this->createUserWithRole('fin22@wifiroam.test', 'finance_admin');
        $supportAgent = $this->createUserWithRole('sup22@wifiroam.test', 'support_agent');
        $partnerUserA = $this->createUserWithRole('pa22@wifiroam.test', 'partner_owner');
        $partnerUserB = $this->createUserWithRole('pb22@wifiroam.test', 'partner_owner');
        $agentUser1 = $this->createUserWithRole('ag1_22@wifiroam.test', 'sales_agent');
        $agentUser2 = $this->createUserWithRole('ag2_22@wifiroam.test', 'sales_agent');

        // Seed Partners, Networks, Routers
        $partnerA = DB::table('partners')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'legal_name' => 'Partner Alpha LLC',
            'display_name_ar' => 'شريك ألفا',
            'display_name_en' => 'Partner Alpha',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $partnerB = DB::table('partners')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'legal_name' => 'Partner Beta LLC',
            'display_name_ar' => 'شريك بيتا',
            'display_name_en' => 'Partner Beta',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $partnerRoleId = DB::table('roles')->where('slug', 'partner_owner')->value('id');
        DB::table('tenant_memberships')->insert([
            ['user_id' => $partnerUserA->id, 'partner_id' => $partnerA, 'role_id' => $partnerRoleId, 'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC')],
            ['user_id' => $partnerUserB->id, 'partner_id' => $partnerB, 'role_id' => $partnerRoleId, 'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC')],
        ]);

        $netA = DB::table('networks')->insertGetId([
            'partner_id' => $partnerA,
            'code' => 'NET-A-22',
            'name' => 'Alpha Net',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $netB = DB::table('networks')->insertGetId([
            'partner_id' => $partnerB,
            'code' => 'NET-B-22',
            'name' => 'Beta Net',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $routerA = DB::table('routers')->insertGetId([
            'partner_id' => $partnerA,
            'network_id' => $netA,
            'nas_identifier' => 'NAS-A-22',
            'nas_vpn_ip' => '10.99.22.1',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => 'enc-secret-a',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $routerB = DB::table('routers')->insertGetId([
            'partner_id' => $partnerB,
            'network_id' => $netB,
            'nas_identifier' => 'NAS-B-22',
            'nas_vpn_ip' => '10.99.22.2',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => 'enc-secret-b',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        // Seed Package, Batch, Vouchers, Quotas
        $pkgId = DB::table('packages')->insertGetId([
            'code' => 'PKG-22-RPT',
            'name_ar' => 'باقة تقارير',
            'name_en' => 'Report Package',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $pvId = DB::table('package_versions')->insertGetId([
            'package_id' => $pkgId,
            'version_number' => 1,
            'data_limit_bytes' => 100000,
            'time_limit_seconds' => 7200,
            'validity_duration_seconds' => 86400,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => '1000.0000',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $batchId = DB::table('voucher_batches')->insertGetId([
            'batch_code' => 'BATCH-22-RPT',
            'package_version_id' => $pvId,
            'funding_type' => 'COMMERCIAL_PREPAID',
            'quantity' => 2,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $v1 = DB::table('vouchers')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'batch_id' => $batchId,
            'package_version_id' => $pvId,
            'code_lookup_hash' => hash('sha256', 'RPT-V1'),
            'username_display' => 'RPT-V1',
            'secret_verifier' => 'enc1',
            'credential_mode' => 'CODE_ONLY',
            'funding_type' => 'COMMERCIAL_PREPAID',
            'status' => 'ACTIVE',
            'created_at' => '2026-12-10 10:00:00',
            'updated_at' => '2026-12-10 10:00:00',
        ]);
        $v2 = DB::table('vouchers')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'batch_id' => $batchId,
            'package_version_id' => $pvId,
            'code_lookup_hash' => hash('sha256', 'RPT-V2'),
            'username_display' => 'RPT-V2',
            'secret_verifier' => 'enc2',
            'credential_mode' => 'CODE_ONLY',
            'funding_type' => 'COMMERCIAL_PREPAID',
            'status' => 'EXHAUSTED',
            'created_at' => '2026-12-15 10:00:00',
            'updated_at' => '2026-12-15 10:00:00',
        ]);

        DB::table('voucher_quotas')->insert([
            [
                'voucher_id' => $v1,
                'total_bytes_granted' => 100000,
                'confirmed_bytes_consumed' => 5000,
                'active_bytes_reserved' => 1200,
                'uncertain_bytes_locked' => 300,
                'total_seconds_granted' => 7200,
                'confirmed_seconds_consumed' => 600,
                'active_seconds_reserved' => 0,
                'uncertain_seconds_locked' => 0,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ],
            [
                'voucher_id' => $v2,
                'total_bytes_granted' => 100000,
                'confirmed_bytes_consumed' => 3000,
                'active_bytes_reserved' => 0,
                'uncertain_bytes_locked' => 0,
                'total_seconds_granted' => 7200,
                'confirmed_seconds_consumed' => 400,
                'active_seconds_reserved' => 0,
                'uncertain_seconds_locked' => 0,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ],
        ]);

        // Reservations + Sessions + Raw observations (with inflated duplicates!) + Accepted usage
        $res1 = DB::table('quota_reservations')->insertGetId([
            'reservation_uuid' => (string) Str::uuid(),
            'voucher_id' => $v1,
            'partner_id' => $partnerA,
            'router_id' => $routerA,
            'reserved_bytes' => 5000,
            'reserved_seconds' => 600,
            'state' => 'RELEASED_VERIFIED',
        ]);
        $res2 = DB::table('quota_reservations')->insertGetId([
            'reservation_uuid' => (string) Str::uuid(),
            'voucher_id' => $v2,
            'partner_id' => $partnerB,
            'router_id' => $routerB,
            'reserved_bytes' => 3000,
            'reserved_seconds' => 400,
            'state' => 'ACTIVE',
        ]);

        $sess1 = DB::table('roaming_sessions')->insertGetId([
            'session_uuid' => (string) Str::uuid(),
            'voucher_id' => $v1,
            'reservation_id' => $res1,
            'partner_id' => $partnerA,
            'network_id' => $netA,
            'router_id' => $routerA,
            'nas_identifier' => 'NAS-A-22',
            'acct_session_id' => 'ACCT-A-01',
            'class_token' => 'CLS-A-01',
            'state' => 'CLOSED_VERIFIED',
            'last_accepted_octets' => 5000,
            'last_accepted_seconds' => 600,
            'started_at_utc' => '2026-12-10 10:00:00.000000',
            'stopped_at_utc' => '2026-12-10 10:10:00.000000',
        ]);
        $sess2 = DB::table('roaming_sessions')->insertGetId([
            'session_uuid' => (string) Str::uuid(),
            'voucher_id' => $v2,
            'reservation_id' => $res2,
            'partner_id' => $partnerB,
            'network_id' => $netB,
            'router_id' => $routerB,
            'nas_identifier' => 'NAS-B-22',
            'acct_session_id' => 'ACCT-B-01',
            'class_token' => 'CLS-B-01',
            'state' => 'UNCERTAIN',
            'last_accepted_octets' => 3000,
            'last_accepted_seconds' => 400,
            'started_at_utc' => '2026-12-15 10:00:00.000000',
        ]);

        // Raw accounting observations include massive duplicate/inflated packets that MUST NOT appear in reports
        $raw1 = DB::table('raw_accounting_observations')->insertGetId([
            'dedup_hash' => hash('sha256', 'raw-a-1'),
            'router_id' => $routerA,
            'roaming_session_id' => $sess1,
            'status_type' => 'Stop',
            'input_octets_64' => 500000,
            'output_octets_64' => 499999,
            'session_time_seconds' => 600,
        ]);
        $raw2 = DB::table('raw_accounting_observations')->insertGetId([
            'dedup_hash' => hash('sha256', 'raw-b-1'),
            'router_id' => $routerB,
            'roaming_session_id' => $sess2,
            'status_type' => 'Interim-Update',
            'input_octets_64' => 300000,
            'output_octets_64' => 300000,
            'session_time_seconds' => 400,
        ]);

        // Authoritative accepted usage
        $acc1 = DB::table('accepted_usage_records')->insertGetId([
            'idempotency_key' => 'acc-a-22-1',
            'raw_observation_id' => $raw1,
            'roaming_session_id' => $sess1,
            'voucher_id' => $v1,
            'partner_id' => $partnerA,
            'network_id' => $netA,
            'router_id' => $routerA,
            'delta_bytes' => 5000,
            'delta_seconds' => 600,
            'observed_at_utc' => '2026-12-10 10:10:00.000000',
        ]);
        $acc2 = DB::table('accepted_usage_records')->insertGetId([
            'idempotency_key' => 'acc-b-22-1',
            'raw_observation_id' => $raw2,
            'roaming_session_id' => $sess2,
            'voucher_id' => $v2,
            'partner_id' => $partnerB,
            'network_id' => $netB,
            'router_id' => $routerB,
            'delta_bytes' => 3000,
            'delta_seconds' => 400,
            'observed_at_utc' => '2026-12-15 10:10:00.000000',
        ]);

        // Ledger, Period, Tariff, Entitlements, Statements
        $periodId = DB::table('accounting_periods')->insertGetId([
            'period_code' => '2026-12',
            'period_start_utc' => '2026-12-01 00:00:00.000000',
            'period_end_utc' => '2026-12-31 23:59:59.000000',
            'status' => 'OPEN',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $journalId = DB::table('journal_entries')->insertGetId([
            'entry_uuid' => (string) Str::uuid(),
            'idempotency_key' => 'je-22-1',
            'event_type' => 'ENTITLEMENT_ACCRUAL',
            'reference_type' => 'test_seed',
            'reference_id' => '22-1',
            'accounting_period_id' => $periodId,
            'currency_code' => 'YER',
            'description' => 'Phase 22 report test entry',
            'posted_at_utc' => '2026-12-10 10:15:00.000000',
        ]);
        $tariffId = DB::table('tariff_versions')->insertGetId([
            'partner_id' => $partnerA,
            'package_id' => $pkgId,
            'version_number' => 1,
            'rate_per_gb' => '200.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => '2026-01-01 00:00:00.000000',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('partner_entitlements')->insert([
            [
                'idempotency_key' => 'ent-a-22',
                'partner_id' => $partnerA,
                'accepted_usage_id' => $acc1,
                'tariff_version_id' => $tariffId,
                'accounting_period_id' => $periodId,
                'billable_bytes' => 5000,
                'gross_amount' => '1250.5000',
                'currency_code' => 'YER',
                'journal_entry_id' => $journalId,
                'status' => 'CONFIRMED',
                'created_at' => '2026-12-10 10:15:00',
                'updated_at' => '2026-12-10 10:15:00',
            ],
            [
                'idempotency_key' => 'ent-b-22',
                'partner_id' => $partnerB,
                'accepted_usage_id' => $acc2,
                'tariff_version_id' => $tariffId,
                'accounting_period_id' => $periodId,
                'billable_bytes' => 3000,
                'gross_amount' => '750.2500',
                'currency_code' => 'YER',
                'journal_entry_id' => $journalId,
                'status' => 'ADJUSTED',
                'created_at' => '2026-12-15 10:15:00',
                'updated_at' => '2026-12-15 10:15:00',
            ],
        ]);

        DB::table('monthly_statements')->insert([
            [
                'statement_uuid' => (string) Str::uuid(),
                'partner_id' => $partnerA,
                'accounting_period_id' => $periodId,
                'lifecycle_status' => 'RECONCILED',
                'payment_status' => 'PARTIAL',
                'total_confirmed_bytes' => 5000,
                'gross_entitlement_amount' => '1250.5000',
                'adjustments_amount' => '0.0000',
                'holds_amount' => '100.0000',
                'net_payable_amount' => '1150.5000',
                'paid_amount' => '500.0000',
                'currency_code' => 'YER',
                'created_at' => '2026-12-11 00:00:00',
                'updated_at' => '2026-12-11 00:00:00',
            ],
            [
                'statement_uuid' => (string) Str::uuid(),
                'partner_id' => $partnerB,
                'accounting_period_id' => $periodId,
                'lifecycle_status' => 'OPEN',
                'payment_status' => 'UNPAID',
                'total_confirmed_bytes' => 3000,
                'gross_entitlement_amount' => '750.2500',
                'adjustments_amount' => '0.0000',
                'holds_amount' => '0.0000',
                'net_payable_amount' => '750.2500',
                'paid_amount' => '0.0000',
                'currency_code' => 'YER',
                'created_at' => '2026-12-16 00:00:00',
                'updated_at' => '2026-12-16 00:00:00',
            ],
        ]);

        // Agents, Sales Orders, Commissions
        $agent1 = DB::table('agents')->insertGetId([
            'agent_code' => 'AG-01-22',
            'user_id' => $agentUser1->id,
            'display_name' => 'Agent One',
            'status' => 'ACTIVE',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $agent2 = DB::table('agents')->insertGetId([
            'agent_code' => 'AG-02-22',
            'user_id' => $agentUser2->id,
            'display_name' => 'Agent Two',
            'status' => 'ACTIVE',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $order1 = DB::table('sales_orders')->insertGetId([
            'idempotency_key' => 'so-22-1',
            'sale_reference' => 'SALE-22-001',
            'agent_id' => $agent1,
            'voucher_id' => $v1,
            'gross_amount' => '1000.0000',
            'commission_amount' => '100.0000',
            'currency_code' => 'YER',
            'journal_entry_id' => $journalId,
            'sold_at_utc' => '2026-12-10 08:00:00.000000',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $order2 = DB::table('sales_orders')->insertGetId([
            'idempotency_key' => 'so-22-2',
            'sale_reference' => 'SALE-22-002',
            'agent_id' => $agent2,
            'voucher_id' => $v2,
            'gross_amount' => '1500.0000',
            'commission_amount' => '150.0000',
            'currency_code' => 'YER',
            'journal_entry_id' => $journalId,
            'sold_at_utc' => '2026-12-15 08:00:00.000000',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('agent_commission_records')->insert([
            [
                'sales_order_id' => $order1,
                'agent_id' => $agent1,
                'gross_sale_amount' => '1000.0000',
                'commission_amount' => '100.0000',
                'currency_code' => 'YER',
                'status' => 'EARNED',
                'journal_entry_id' => $journalId,
                'created_at' => '2026-12-10 08:00:00',
                'updated_at' => '2026-12-10 08:00:00',
            ],
            [
                'sales_order_id' => $order2,
                'agent_id' => $agent2,
                'gross_sale_amount' => '1500.0000',
                'commission_amount' => '150.0000',
                'currency_code' => 'YER',
                'status' => 'PAID',
                'journal_entry_id' => $journalId,
                'created_at' => '2026-12-15 08:00:00',
                'updated_at' => '2026-12-15 08:00:00',
            ],
        ]);

        // === VERIFY 22.3: Finance Admin sees authoritative totals (raw packets excluded!) ===
        Sanctum::actingAs($financeAdmin);

        $this->getJson('/api/v1/reports/consumption')
            ->assertStatus(200)
            ->assertJsonPath('data.raw_packet_sums_excluded', true)
            ->assertJsonPath('data.totals.confirmed_bytes', 8000) // NOT 1,599,999 raw!
            ->assertJsonPath('data.totals.accepted_records_count', 2);

        $this->getJson('/api/v1/reports/user_activity')
            ->assertStatus(200)
            ->assertJsonPath('data.totals.confirmed_bytes', 8000)
            ->assertJsonPath('data.totals.pending_reserved_bytes', 1200)
            ->assertJsonPath('data.totals.estimated_uncertain_bytes', 300);

        $this->getJson('/api/v1/reports/sessions')
            ->assertStatus(200)
            ->assertJsonPath('data.totals.total_sessions', 2)
            ->assertJsonPath('data.totals.confirmed_closed_count', 1)
            ->assertJsonPath('data.totals.estimated_uncertain_count', 1);

        $this->getJson('/api/v1/reports/sales')
            ->assertStatus(200)
            ->assertJsonPath('data.totals.confirmed_gross_amount', '2500.0000')
            ->assertJsonPath('data.totals.confirmed_commission_amount', '250.0000');

        $this->getJson('/api/v1/reports/commissions')
            ->assertStatus(200)
            ->assertJsonPath('data.totals.earned_pending_payout_amount', '100.0000')
            ->assertJsonPath('data.totals.paid_amount', '150.0000')
            ->assertJsonPath('data.totals.reversed_amount', '0.0000');

        $this->getJson('/api/v1/reports/entitlements')
            ->assertStatus(200)
            ->assertJsonPath('data.totals.confirmed_amount', '1250.5000')
            ->assertJsonPath('data.totals.adjusted_amount', '750.2500');

        $this->getJson('/api/v1/reports/statements')
            ->assertStatus(200)
            ->assertJsonPath('data.totals.confirmed_net_payable_amount', '1150.5000')
            ->assertJsonPath('data.totals.pending_review_payable_amount', '750.2500')
            ->assertJsonPath('data.totals.paid_amount', '500.0000')
            ->assertJsonPath('data.totals.unpaid_balance_amount', '1400.7500')
            ->assertJsonPath('data.totals.holds_amount', '100.0000');

        // === VERIFY 22.4: Date range, search, pagination, sort & validation ===
        $this->getJson('/api/v1/reports/consumption?date_from=2026-12-09&date_to=2026-12-12&per_page=1&page=1')
            ->assertStatus(200)
            ->assertJsonPath('data.totals.confirmed_bytes', 5000)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonCount(1, 'data.rows');

        $this->getJson('/api/v1/reports/consumption?date_from=2026-12-20&date_to=2026-12-10')
            ->assertStatus(422);

        $this->getJson('/api/v1/reports/consumption?per_page=500')
            ->assertStatus(422);

        $this->getJson('/api/v1/reports/consumption?sort_by=nonexistent_col')
            ->assertStatus(422);

        // === VERIFY 22.3 + 22.4: Strict Partner Isolation & Client Parameter Bypass Denial ===
        Sanctum::actingAs($partnerUserA);
        $this->getJson('/api/v1/reports/consumption')
            ->assertStatus(200)
            ->assertJsonPath('data.totals.confirmed_bytes', 5000)
            ->assertJsonCount(1, 'data.rows');

        $this->getJson('/api/v1/reports/statements')
            ->assertStatus(200)
            ->assertJsonPath('data.totals.confirmed_net_payable_amount', '1150.5000')
            ->assertJsonPath('data.totals.pending_review_payable_amount', '0.0000');

        // Client partner_id & network_id parameters CANNOT bypass tenant scope!
        $this->getJson("/api/v1/reports/consumption?partner_id={$partnerB}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_SCOPE');

        $this->getJson("/api/v1/reports/consumption?network_id={$netB}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_SCOPE');

        // Partner cannot access agent sales/commissions
        $this->getJson('/api/v1/reports/sales')->assertStatus(403);

        // === VERIFY Agent Isolation & Client Parameter Bypass Denial ===
        Sanctum::actingAs($agentUser1);
        $this->getJson('/api/v1/reports/sales')
            ->assertStatus(200)
            ->assertJsonPath('data.totals.confirmed_gross_amount', '1000.0000')
            ->assertJsonCount(1, 'data.rows');

        $this->getJson('/api/v1/reports/commissions')
            ->assertStatus(200)
            ->assertJsonPath('data.totals.earned_pending_payout_amount', '100.0000')
            ->assertJsonPath('data.totals.paid_amount', '0.0000');

        // Agent 1 cannot bypass scope with Agent 2's ID
        $this->getJson("/api/v1/reports/sales?agent_id={$agent2}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_SCOPE');

        // Agent cannot access partner/platform consumption or statements
        $this->getJson('/api/v1/reports/consumption')->assertStatus(403);
        $this->getJson('/api/v1/reports/statements')->assertStatus(403);

        // === VERIFY Support Agent RBAC boundary (ops allowed, finance denied) ===
        Sanctum::actingAs($supportAgent);
        $this->getJson('/api/v1/reports/sessions')->assertStatus(200);
        $this->getJson('/api/v1/reports/statements')->assertStatus(403);
        $this->getJson('/api/v1/reports/sales')->assertStatus(403);

        // Direct unit check on NotificationDispatchService::sanitizePayload
        $svc = app(NotificationDispatchService::class);
        $sanitized = $svc->sanitizePayload(['voucher_pin' => '9999', 'ok' => 'value']);
        $this->assertSame('[REDACTED]', $sanitized['voucher_pin']);
        $this->assertSame('value', $sanitized['ok']);
    }

    public function test_user_activity_never_aggregates_a_roaming_vouchers_other_networks_or_searches_its_credentials(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
        $finance = $this->createUserWithRole('activity-finance@wifiroam.test', 'finance_admin');
        $ownerA = $this->createUserWithRole('activity-owner-a@wifiroam.test', 'partner_owner');
        $ownerB = $this->createUserWithRole('activity-owner-b@wifiroam.test', 'partner_owner');
        $partnerA = SyntheticRoamingFixtures::createPartner('ACTIVITY-A');
        $partnerB = SyntheticRoamingFixtures::createPartner('ACTIVITY-B');
        $netA1 = SyntheticRoamingFixtures::createNetwork($partnerA, 'ACTIVITY-A1');
        $netA2 = SyntheticRoamingFixtures::createNetwork($partnerA, 'ACTIVITY-A2');
        $netB = SyntheticRoamingFixtures::createNetwork($partnerB, 'ACTIVITY-B1');
        SyntheticRoamingFixtures::createRouter($partnerA, $netA1, 'nas-activity-a1', '10.99.22.11');
        SyntheticRoamingFixtures::createRouter($partnerA, $netA2, 'nas-activity-a2', '10.99.22.12');
        SyntheticRoamingFixtures::createRouter($partnerB, $netB, 'nas-activity-b', '10.99.22.13');

        $roleId = DB::table('roles')->where('slug', 'partner_owner')->value('id');
        DB::table('tenant_memberships')->insert([
            ['user_id' => $ownerA->id, 'partner_id' => $partnerA, 'role_id' => $roleId, 'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC')],
            ['user_id' => $ownerB->id, 'partner_id' => $partnerB, 'role_id' => $roleId, 'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC')],
        ]);

        $version = SyntheticRoamingFixtures::createPackageVariant('ACTIVITY-CODE-ONLY', validityDurationSeconds: 604800);
        $vouchers = app(VoucherGeneratorService::class)->generateBatch($version, 2, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'];
        $shared = $vouchers[0];
        $local = $vouchers[1];
        $sharedUuid = (string) DB::table('vouchers')->where('id', $shared['id'])->value('uuid');
        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);

        // One voucher visits two networks of A and one network of B; multiple accepted deltas on A1.
        $first = $roaming->authorize('nas-activity-a1', $shared['username'], '', 'activity-a1', null, '10.99.22.11');
        $this->assertSame('ACCEPT', $first['decision']);
        $accounting->ingest('nas-activity-a1', 'activity-a1', 'Start', 0, 0, 0, 0, 0, $first['reply_attributes']['Class'], null, null, '10.99.22.11');
        $accounting->ingest('nas-activity-a1', 'activity-a1', 'Interim-Update', 100, 0, 0, 0, 60, $first['reply_attributes']['Class'], null, null, '10.99.22.11');
        $accounting->ingest('nas-activity-a1', 'activity-a1', 'Stop', 300, 0, 0, 0, 120, $first['reply_attributes']['Class'], 'User-Request', null, '10.99.22.11');

        $this->travelTo(Carbon::parse('2026-12-11 10:00:00', 'UTC'));
        $second = $roaming->authorize('nas-activity-a2', $shared['username'], '', 'activity-a2', null, '10.99.22.12');
        $this->assertSame('ACCEPT', $second['decision']);
        $accounting->ingest('nas-activity-a2', 'activity-a2', 'Start', 0, 0, 0, 0, 0, $second['reply_attributes']['Class'], null, null, '10.99.22.12');
        $accounting->ingest('nas-activity-a2', 'activity-a2', 'Stop', 500, 0, 0, 0, 60, $second['reply_attributes']['Class'], 'User-Request', null, '10.99.22.12');

        $this->travelTo(Carbon::parse('2026-12-12 10:00:00', 'UTC'));
        $third = $roaming->authorize('nas-activity-b', $shared['username'], '', 'activity-b', null, '10.99.22.13');
        $this->assertSame('ACCEPT', $third['decision']);
        $accounting->ingest('nas-activity-b', 'activity-b', 'Start', 0, 0, 0, 0, 0, $third['reply_attributes']['Class'], null, null, '10.99.22.13');
        $accounting->ingest('nas-activity-b', 'activity-b', 'Interim-Update', 1000, 0, 0, 0, 200, $third['reply_attributes']['Class'], null, null, '10.99.22.13');
        $roaming->markSessionUncertain($third['session_id']);

        // A newly authorized local session with no usage must not be omitted from the activity list.
        $this->assertSame('ACCEPT', $roaming->authorize('nas-activity-a1', $local['username'], '', 'activity-local', null, '10.99.22.11')['decision']);

        $route = '/api/v1/reports/user_activity';
        Sanctum::actingAs($ownerA);
        $this->getJson($route.'?sort_by=confirmed_bytes_consumed&sort_dir=desc&per_page=1')->assertOk()
            ->assertJsonPath('data.totals.voucher_count', 2)
            ->assertJsonPath('data.totals.confirmed_bytes', 800)
            ->assertJsonPath('data.totals.confirmed_seconds', 180)
            ->assertJsonPath('data.totals.active_session_count', 1)
            ->assertJsonPath('data.totals.uncertain_session_count', 0)
            ->assertJsonPath('data.totals.pending_reserved_bytes', null)
            ->assertJsonPath('data.totals.estimated_uncertain_bytes', null)
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.voucher_uuid', $sharedUuid)
            ->assertJsonPath('data.rows.0.confirmed_bytes_consumed', 800)
            ->assertJsonPath('data.rows.0.confirmed_seconds_consumed', 180)
            ->assertJsonPath('data.rows.0.status', 'HISTORICAL')
            ->assertJsonPath('data.rows.0.total_bytes_granted', null)
            ->assertJsonPath('data.rows.0.total_seconds_granted', null)
            ->assertJsonPath('data.rows.0.active_bytes_reserved', null)
            ->assertJsonPath('data.rows.0.uncertain_bytes_locked', null)
            ->assertJsonPath('data.rows.0.activated_at_utc', null)
            ->assertJsonPath('data.rows.0.expires_at_utc', null)
            ->assertJsonMissingPath('data.rows.0.username_display')
            ->assertDontSee($shared['username'], false);

        $export = $this->postJson('/api/v1/exports/reports/user_activity', ['format' => 'csv'])
            ->assertCreated()
            ->assertJsonPath('data.row_count', 2)
            ->assertJsonPath('data.totals.confirmed_bytes', 800)
            ->assertJsonPath('data.totals.pending_reserved_bytes', null);
        $csv = $this->get((string) $export->json('data.download_path'))->assertOk()->getContent();
        $this->assertIsString($csv);
        $this->assertStringContainsString('N/A', $csv);
        $this->assertStringNotContainsString($shared['username'], $csv);
        $this->assertStringNotContainsString('2000000000', $csv);

        $this->getJson($route.'?network_id='.$netA1)->assertOk()
            ->assertJsonPath('data.totals.confirmed_bytes', 300)
            ->assertJsonPath('data.totals.confirmed_seconds', 120)
            ->assertJsonPath('data.totals.voucher_count', 2);
        $this->getJson($route.'?network_id='.$netA2)->assertOk()
            ->assertJsonPath('data.totals.confirmed_bytes', 500)
            ->assertJsonPath('data.totals.voucher_count', 1);
        $this->getJson($route.'?date_from=2026-12-11&date_to=2026-12-11')->assertOk()
            ->assertJsonPath('data.totals.confirmed_bytes', 500)
            ->assertJsonPath('data.totals.voucher_count', 1);
        $this->getJson($route.'?status=ACTIVE')->assertOk()
            ->assertJsonPath('data.totals.voucher_count', 1)
            ->assertJsonPath('data.rows.0.voucher_id', $local['id'])
            ->assertJsonPath('data.rows.0.active_session_count', 1);
        $this->getJson($route.'?status=UNCERTAIN')->assertOk()->assertJsonPath('data.pagination.total', 0);
        $this->getJson($route.'?search='.$sharedUuid)->assertOk()->assertJsonPath('data.pagination.total', 1);
        $this->getJson($route.'?search='.urlencode($shared['username']))->assertOk()->assertJsonPath('data.pagination.total', 0);
        $this->getJson($route.'?search='.urlencode(substr($shared['username'], 0, 2)))->assertOk()->assertJsonPath('data.pagination.total', 0);
        $this->getJson($route.'?network_id='.$netB)->assertForbidden();
        $this->getJson($route.'?partner_id='.$partnerB)->assertForbidden();

        Sanctum::actingAs($ownerB);
        $this->getJson($route)->assertOk()
            ->assertJsonPath('data.totals.confirmed_bytes', 1000)
            ->assertJsonPath('data.totals.confirmed_seconds', 200)
            ->assertJsonPath('data.totals.voucher_count', 1)
            ->assertJsonPath('data.totals.active_session_count', 0)
            ->assertJsonPath('data.totals.uncertain_session_count', 1)
            ->assertJsonPath('data.rows.0.voucher_uuid', $sharedUuid)
            ->assertJsonPath('data.rows.0.status', 'UNCERTAIN')
            ->assertJsonPath('data.rows.0.uncertain_bytes_locked', null);

        Sanctum::actingAs($finance);
        $this->getJson($route)->assertOk()
            ->assertJsonPath('data.authoritative_source', 'voucher_quotas')
            ->assertJsonPath('data.totals.confirmed_bytes', 1800)
            ->assertJsonPath('data.totals.pending_reserved_bytes', 2000000000)
            ->assertJsonPath('data.totals.estimated_uncertain_bytes', 1999998200);
        $this->getJson($route.'?network_id='.$netA1)->assertOk()
            ->assertJsonPath('data.totals.confirmed_bytes', 300)
            ->assertJsonPath('data.totals.estimated_uncertain_bytes', null);
        $this->getJson($route.'?search='.urlencode($shared['username']))->assertOk()->assertJsonPath('data.pagination.total', 0);
        $this->travelBack();
    }
}
