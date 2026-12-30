<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Exports\Jobs\GenerateScopedReportJob;
use App\Modules\Exports\Services\BackgroundReportSchedulerService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class Phase22Part3DiscoveryAndScheduledReportsTest extends TestCase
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

    public function test_public_discovery_shows_only_active_approved_networks_and_anomaly_visibility_respects_review_authority(): void
    {
        $financeAdmin = $this->createUserWithRole('fin_228@wifiroam.test', 'finance_admin');
        $supportAgent = $this->createUserWithRole('sup_228@wifiroam.test', 'support_agent');
        $partnerUserA = $this->createUserWithRole('pa_228@wifiroam.test', 'partner_owner');
        $partnerUserB = $this->createUserWithRole('pb_228@wifiroam.test', 'partner_owner');
        $partnerRoleId = DB::table('roles')->where('slug', 'partner_owner')->value('id');

        $partnerActive = DB::table('partners')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'legal_name' => 'Active Partner LLC',
            'display_name_ar' => 'الشريك النشط',
            'display_name_en' => 'Active Partner',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $partnerSuspended = DB::table('partners')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'legal_name' => 'Suspended Partner LLC',
            'display_name_ar' => 'الشريك الموقوف',
            'display_name_en' => 'Suspended Partner',
            'status' => 'SUSPENDED',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('tenant_memberships')->insert([
            ['user_id' => $partnerUserA->id, 'partner_id' => $partnerActive, 'role_id' => $partnerRoleId, 'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC')],
            ['user_id' => $partnerUserB->id, 'partner_id' => $partnerSuspended, 'role_id' => $partnerRoleId, 'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC')],
        ]);

        $netActive = DB::table('networks')->insertGetId([
            'partner_id' => $partnerActive,
            'code' => 'NET-PUB-01',
            'name' => 'Ghayl Center Wi-Fi',
            'location_label' => 'Ghayl Bawazir',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        DB::table('networks')->insertGetId([
            'partner_id' => $partnerActive,
            'code' => 'NET-SUSP-02',
            'name' => 'Hidden Suspended Net',
            'location_label' => 'Hidden',
            'status' => 'SUSPENDED',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $netSuspendedPartner = DB::table('networks')->insertGetId([
            'partner_id' => $partnerSuspended,
            'code' => 'NET-SUSP-03',
            'name' => 'Suspended Partner Net',
            'location_label' => 'Suspended',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        // 1. Public Discovery: ONLY active network of active partner, no secrets/internal IDs
        $disc = $this->getJson('/api/v1/public/discovery');
        $disc->assertStatus(200)
            ->assertJsonPath('data.networks_count', 1)
            ->assertJsonPath('data.networks.0.network_code', 'NET-PUB-01')
            ->assertJsonPath('data.future_optional_features.live_gps_coverage_map', 'FUTURE_OPTIONAL_NOT_ENABLED');

        $discJson = (string) $disc->getContent();
        $this->assertStringNotContainsString('Hidden Suspended Net', $discJson);
        $this->assertStringNotContainsString('Suspended Partner Net', $discJson);
        $this->assertStringNotContainsString('radius_secret', $discJson);

        // 2. Seed existing Phase 17.9 billing_anomaly_holds for both partners
        $routerA = DB::table('routers')->insertGetId([
            'partner_id' => $partnerActive,
            'network_id' => $netActive,
            'nas_identifier' => 'NAS-228-A',
            'nas_vpn_ip' => '10.88.22.1',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => 'enc-228-a',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $routerB = DB::table('routers')->insertGetId([
            'partner_id' => $partnerSuspended,
            'network_id' => $netSuspendedPartner,
            'nas_identifier' => 'NAS-228-B',
            'nas_vpn_ip' => '10.88.22.2',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => 'enc-228-b',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $pkgId = DB::table('packages')->insertGetId([
            'code' => 'PKG-228',
            'name_ar' => 'باقة 228',
            'name_en' => 'Pack 228',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $pvId = DB::table('package_versions')->insertGetId([
            'package_id' => $pkgId,
            'version_number' => 1,
            'data_limit_bytes' => 100000,
            'validity_duration_seconds' => 86400,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => '500.0000',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $batchId = DB::table('voucher_batches')->insertGetId([
            'batch_code' => 'B-228',
            'package_version_id' => $pvId,
            'funding_type' => 'COMMERCIAL_PREPAID',
            'quantity' => 1,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $vId = DB::table('vouchers')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'batch_id' => $batchId,
            'package_version_id' => $pvId,
            'code_lookup_hash' => hash('sha256', 'V228'),
            'username_display' => 'V228',
            'secret_verifier' => 'enc',
            'credential_mode' => 'CODE_ONLY',
            'funding_type' => 'COMMERCIAL_PREPAID',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $resId = DB::table('quota_reservations')->insertGetId([
            'reservation_uuid' => (string) Str::uuid(),
            'voucher_id' => $vId,
            'partner_id' => $partnerActive,
            'router_id' => $routerA,
            'reserved_bytes' => 1000,
            'reserved_seconds' => 60,
            'state' => 'RELEASED_VERIFIED',
        ]);
        $sessId = DB::table('roaming_sessions')->insertGetId([
            'session_uuid' => (string) Str::uuid(),
            'voucher_id' => $vId,
            'reservation_id' => $resId,
            'partner_id' => $partnerActive,
            'network_id' => $netActive,
            'router_id' => $routerA,
            'nas_identifier' => 'NAS-228-A',
            'acct_session_id' => 'ACCT-228',
            'class_token' => 'CLS-228',
            'state' => 'CLOSED_VERIFIED',
            'started_at_utc' => '2026-12-19 10:00:00.000000',
        ]);
        $raw1 = DB::table('raw_accounting_observations')->insertGetId([
            'dedup_hash' => hash('sha256', 'raw-228-1'),
            'router_id' => $routerA,
            'roaming_session_id' => $sessId,
            'status_type' => 'Interim-Update',
            'anomaly_flag' => 'COUNTER_RESET_DETECTED',
        ]);
        $raw2 = DB::table('raw_accounting_observations')->insertGetId([
            'dedup_hash' => hash('sha256', 'raw-228-2'),
            'router_id' => $routerB,
            'roaming_session_id' => $sessId,
            'status_type' => 'Interim-Update',
            'anomaly_flag' => 'OUT_OF_ORDER_PACKET',
        ]);
        $acc1 = DB::table('accepted_usage_records')->insertGetId([
            'idempotency_key' => 'acc-228-1',
            'raw_observation_id' => $raw1,
            'roaming_session_id' => $sessId,
            'voucher_id' => $vId,
            'partner_id' => $partnerActive,
            'network_id' => $netActive,
            'router_id' => $routerA,
            'delta_bytes' => 2000,
            'delta_seconds' => 120,
            'observed_at_utc' => '2026-12-19 10:05:00.000000',
        ]);
        $acc2 = DB::table('accepted_usage_records')->insertGetId([
            'idempotency_key' => 'acc-228-2',
            'raw_observation_id' => $raw2,
            'roaming_session_id' => $sessId,
            'voucher_id' => $vId,
            'partner_id' => $partnerSuspended,
            'network_id' => $netSuspendedPartner,
            'router_id' => $routerB,
            'delta_bytes' => 3000,
            'delta_seconds' => 180,
            'observed_at_utc' => '2026-12-19 10:06:00.000000',
        ]);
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
            'idempotency_key' => 'je-228',
            'event_type' => 'ENTITLEMENT_ACCRUAL',
            'reference_type' => 'seed',
            'reference_id' => '228',
            'accounting_period_id' => $periodId,
            'currency_code' => 'YER',
            'description' => 'Seed 228',
            'posted_at_utc' => '2026-12-19 10:10:00.000000',
        ]);
        $tariffId = DB::table('tariff_versions')->insertGetId([
            'partner_id' => $partnerActive,
            'package_id' => $pkgId,
            'version_number' => 1,
            'rate_per_gb' => '100.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => '2026-01-01 00:00:00.000000',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $ent1 = DB::table('partner_entitlements')->insertGetId([
            'idempotency_key' => 'ent-228-1',
            'partner_id' => $partnerActive,
            'accepted_usage_id' => $acc1,
            'tariff_version_id' => $tariffId,
            'accounting_period_id' => $periodId,
            'billable_bytes' => 2000,
            'gross_amount' => '400.0000',
            'currency_code' => 'YER',
            'journal_entry_id' => $journalId,
            'status' => 'CONFIRMED',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $ent2 = DB::table('partner_entitlements')->insertGetId([
            'idempotency_key' => 'ent-228-2',
            'partner_id' => $partnerSuspended,
            'accepted_usage_id' => $acc2,
            'tariff_version_id' => $tariffId,
            'accounting_period_id' => $periodId,
            'billable_bytes' => 3000,
            'gross_amount' => '600.0000',
            'currency_code' => 'YER',
            'journal_entry_id' => $journalId,
            'status' => 'CONFIRMED',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('billing_anomaly_holds')->insert([
            [
                'idempotency_key' => 'hold-228-a',
                'partner_entitlement_id' => $ent1,
                'accepted_usage_id' => $acc1,
                'partner_id' => $partnerActive,
                'classification' => 'COUNTER_INCONSISTENCY',
                'status' => 'ACTIVE_HOLD',
                'held_gross_amount' => '400.0000',
                'held_net_partner_amount' => '320.0000',
                'currency_code' => 'YER',
                'reason_code' => 'COUNTER_RESET',
                'neutral_summary' => 'Pending finance verification of router counter reset.',
                'evidence_snapshot_json' => json_encode(['raw_observation_id' => $raw1], JSON_THROW_ON_ERROR),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ],
            [
                'idempotency_key' => 'hold-228-b',
                'partner_entitlement_id' => $ent2,
                'accepted_usage_id' => $acc2,
                'partner_id' => $partnerSuspended,
                'classification' => 'DISCREPANCY_REVIEW',
                'status' => 'ACTIVE_HOLD',
                'held_gross_amount' => '600.0000',
                'held_net_partner_amount' => '480.0000',
                'currency_code' => 'YER',
                'reason_code' => 'OUT_OF_ORDER',
                'neutral_summary' => 'Pending reconciliation of out-of-order accounting packet.',
                'evidence_snapshot_json' => json_encode(['raw_observation_id' => $raw2], JSON_THROW_ON_ERROR),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ],
        ]);

        // Finance admin: full visibility + can_review_and_release = true, automatic release = false
        Sanctum::actingAs($financeAdmin);
        $this->getJson('/api/v1/operations/anomalies')
            ->assertStatus(200)
            ->assertJsonPath('data.duplicate_engine_created', false)
            ->assertJsonPath('data.automatic_payout_release_permitted', false)
            ->assertJsonPath('data.can_review_and_release', true)
            ->assertJsonPath('data.summary.active_holds_count', 2)
            ->assertJsonPath('data.summary.active_held_partner_amount', '800.0000')
            ->assertJsonPath('data.summary.operational_flagged_signals_count', 2);

        // Support agent: read-only operational visibility, cannot release holds!
        Sanctum::actingAs($supportAgent);
        $this->getJson('/api/v1/operations/anomalies')
            ->assertStatus(200)
            ->assertJsonPath('data.can_review_and_release', false)
            ->assertJsonPath('data.summary.active_holds_count', 2);

        // Partner A: strictly own holds, cannot release, cannot query Partner B!
        Sanctum::actingAs($partnerUserA);
        $this->getJson('/api/v1/operations/anomalies')
            ->assertStatus(200)
            ->assertJsonPath('data.can_review_and_release', false)
            ->assertJsonPath('data.summary.active_holds_count', 1)
            ->assertJsonPath('data.summary.active_held_partner_amount', '320.0000')
            ->assertJsonPath('data.summary.operational_flagged_signals_count', 1);

        $this->getJson("/api/v1/operations/anomalies?partner_id={$partnerSuspended}")
            ->assertStatus(403);
    }

    public function test_database_report_queue_and_export_record_commit_or_roll_back_together(): void
    {
        $finance = $this->createUserWithRole('atomic-export@wifiroam.test', 'finance_admin');
        $scheduler = app(BackgroundReportSchedulerService::class);
        $before = DB::table('jobs')->where('queue', 'reports')->count();
        $key = 'u'.$finance->id.':statements:XLSX:atomic-report';

        try {
            DB::transaction(function () use ($scheduler, $finance, $before, $key): void {
                $scheduler->enqueue($finance, 'statements', 'XLSX', [], 'atomic-report');
                $this->assertDatabaseHas('export_jobs', ['idempotency_key' => $key, 'status' => 'QUEUED']);
                $this->assertSame($before + 1, DB::table('jobs')->where('queue', 'reports')->count());

                throw new \RuntimeException('TEST_ROLLBACK');
            });
            $this->fail('The transaction must roll back.');
        } catch (\RuntimeException $e) {
            $this->assertSame('TEST_ROLLBACK', $e->getMessage());
        }
        $this->assertDatabaseMissing('export_jobs', ['idempotency_key' => $key]);
        $this->assertSame($before, DB::table('jobs')->where('queue', 'reports')->count());

        $enqueued = $scheduler->enqueue($finance, 'statements', 'XLSX', [], 'atomic-report');
        $this->assertSame('QUEUED', $enqueued['status']);
        $this->assertDatabaseHas('export_jobs', ['idempotency_key' => $key, 'status' => 'QUEUED']);
        $this->assertSame($before + 1, DB::table('jobs')->where('queue', 'reports')->count());
    }

    public function test_background_scheduled_reports_are_idempotent_under_retry_enforce_scope_and_purge_expired(): void
    {
        Queue::fake();

        $partnerUserA = $this->createUserWithRole('bg_pa@wifiroam.test', 'partner_owner');
        $partnerUserB = $this->createUserWithRole('bg_pb@wifiroam.test', 'partner_owner');
        $partnerRoleId = DB::table('roles')->where('slug', 'partner_owner')->value('id');

        $partnerA = DB::table('partners')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'legal_name' => 'BG Partner A LLC',
            'display_name_ar' => 'شريك الخلفية أ',
            'display_name_en' => 'BG Partner A',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $partnerB = DB::table('partners')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'legal_name' => 'BG Partner B LLC',
            'display_name_ar' => 'شريك الخلفية ب',
            'display_name_en' => 'BG Partner B',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('tenant_memberships')->insert([
            ['user_id' => $partnerUserA->id, 'partner_id' => $partnerA, 'role_id' => $partnerRoleId, 'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC')],
            ['user_id' => $partnerUserB->id, 'partner_id' => $partnerB, 'role_id' => $partnerRoleId, 'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC')],
        ]);

        $periodId = DB::table('accounting_periods')->insertGetId([
            'period_code' => '2026-12',
            'period_start_utc' => '2026-12-01 00:00:00.000000',
            'period_end_utc' => '2026-12-31 23:59:59.000000',
            'status' => 'OPEN',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('monthly_statements')->insert([
            'statement_uuid' => (string) Str::uuid(),
            'partner_id' => $partnerA,
            'accounting_period_id' => $periodId,
            'lifecycle_status' => 'RECONCILED',
            'payment_status' => 'UNPAID',
            'total_confirmed_bytes' => 10000,
            'gross_entitlement_amount' => '2500.0000',
            'adjustments_amount' => '0.0000',
            'holds_amount' => '0.0000',
            'net_payable_amount' => '2500.0000',
            'paid_amount' => '0.0000',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        // 1. Cross-tenant enqueue attempt rejected BEFORE hitting queue
        Sanctum::actingAs($partnerUserA);
        $this->postJson('/api/v1/exports/reports/statements/async', [
            'format' => 'xlsx',
            'idempotency_key' => 'stmt-2026-12-bad',
            'partner_id' => $partnerB,
        ])->assertStatus(403);

        // 2. Valid enqueue pushes job onto dedicated 'reports' queue
        $enq1 = $this->postJson('/api/v1/exports/reports/statements/async', [
            'format' => 'xlsx',
            'idempotency_key' => 'stmt-2026-12-run1',
        ]);
        $enq1->assertStatus(202)
            ->assertJsonPath('data.status', 'QUEUED')
            ->assertJsonPath('data.queue_name', 'reports')
            ->assertJsonPath('data.deduplicated', false);

        $jobId = (int) $enq1->json('data.job_id');
        $jobUuid = (string) $enq1->json('data.job_uuid');

        Queue::assertPushedOn('reports', GenerateScopedReportJob::class);
        $this->postJson("/api/v1/exports/jobs/{$jobUuid}/download-ticket")->assertStatus(422);

        // 3. Re-enqueue with identical idempotency_key -> deduplicated, no second job!
        $enq2 = $this->postJson('/api/v1/exports/reports/statements/async', [
            'format' => 'xlsx',
            'idempotency_key' => 'stmt-2026-12-run1',
        ]);
        $enq2->assertStatus(200)
            ->assertJsonPath('data.job_id', $jobId)
            ->assertJsonPath('data.deduplicated', true);

        $this->postJson('/api/v1/exports/reports/statements/async', [
            'format' => 'xlsx',
            'idempotency_key' => 'stmt-2026-12-run1',
            'currency_code' => 'SAR',
        ])->assertUnprocessable();
        $this->postJson('/api/v1/exports/reports/statements/async', [
            'format' => 'xlsx',
            'idempotency_key' => 'stmt-2026-12-run1',
            'retention_days' => 14,
        ])->assertUnprocessable();
        Queue::assertPushed(GenerateScopedReportJob::class, 1);

        // 4. Execute job & simulate worker crash/retry redelivery -> idempotent, zero duplicate/corrupted report!
        /** @var BackgroundReportSchedulerService $scheduler */
        $scheduler = app(BackgroundReportSchedulerService::class);
        $exec1 = $scheduler->executeQueuedJob($jobId);
        $this->assertSame('COMPLETED', $exec1['status']);
        $this->assertSame(1, $exec1['attempt_count']);
        $this->assertFalse($exec1['skipped_already_completed']);
        $this->assertNotNull($exec1['content_sha256']);

        $exec2 = $scheduler->executeQueuedJob($jobId);
        $this->assertSame('COMPLETED', $exec2['status']);
        $this->assertSame(1, $exec2['attempt_count']);
        $this->assertTrue($exec2['skipped_already_completed']);
        $this->assertSame($exec1['content_sha256'], $exec2['content_sha256']);

        // 5. Access checked at retrieval: Partner A allowed, Partner B denied (403)!
        Sanctum::actingAs($partnerUserA);
        $this->getJson("/api/v1/exports/jobs/{$jobUuid}")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'COMPLETED')
            ->assertJsonPath('data.content_sha256', $exec1['content_sha256'])
            ->assertJsonMissingPath('data.download_token');

        $expiresBefore = DB::table('export_jobs')->where('id', $jobId)->value('expires_at_utc');
        $ticket = $this->postJson("/api/v1/exports/jobs/{$jobUuid}/download-ticket")->assertOk();
        $token = (string) $ticket->json('data.download_token');
        $this->assertNotSame('', $token);
        $this->assertSame($exec1['content_sha256'], $ticket->json('data.content_sha256'));
        $this->get("/api/v1/exports/jobs/{$jobUuid}/download?token={$token}")->assertOk();
        $newToken = (string) $this->postJson("/api/v1/exports/jobs/{$jobUuid}/download-ticket")->assertOk()->json('data.download_token');
        $this->assertNotSame($token, $newToken);
        $this->get("/api/v1/exports/jobs/{$jobUuid}/download?token={$token}")->assertForbidden();
        $this->get("/api/v1/exports/jobs/{$jobUuid}/download?token={$newToken}")->assertOk();
        $this->get("/api/v1/exports/jobs/{$jobUuid}/download", ['X-Export-Download-Token' => $newToken])->assertOk();
        $this->get("/api/v1/exports/jobs/{$jobUuid}/download?token={$newToken}", ['X-Export-Download-Token' => $newToken])->assertForbidden();
        $this->assertSame($expiresBefore, DB::table('export_jobs')->where('id', $jobId)->value('expires_at_utc'));

        Sanctum::actingAs($partnerUserB);
        $this->postJson("/api/v1/exports/jobs/{$jobUuid}/download-ticket")->assertForbidden();
        $this->getJson("/api/v1/exports/jobs/{$jobUuid}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_CROSS_TENANT');

        // A queued report must not expand to a newly granted partner or execute after losing one.
        Sanctum::actingAs($partnerUserA);
        $changedJobId = (int) $this->postJson('/api/v1/exports/reports/statements/async', [
            'format' => 'xlsx',
            'idempotency_key' => 'stmt-scope-expansion',
        ])->assertAccepted()->json('data.job_id');
        DB::table('tenant_memberships')->insert([
            'user_id' => $partnerUserA->id,
            'partner_id' => $partnerB,
            'role_id' => $partnerRoleId,
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $revokedJobId = (int) $this->postJson('/api/v1/exports/reports/statements/async', [
            'format' => 'xlsx',
            'idempotency_key' => 'stmt-scope-revocation',
        ])->assertAccepted()->json('data.job_id');

        try {
            $scheduler->executeQueuedJob($changedJobId);
            $this->fail('A queued export must not expand its recorded scope.');
        } catch (AuthorizationException) {
            $this->assertDatabaseHas('export_jobs', ['id' => $changedJobId, 'status' => 'FAILED', 'storage_path' => null]);
        }

        DB::table('tenant_memberships')->where('user_id', $partnerUserA->id)
            ->where('partner_id', $partnerB)->update(['status' => 'SUSPENDED']);
        try {
            $scheduler->executeQueuedJob($revokedJobId);
            $this->fail('A queued export must not run after its scope was revoked.');
        } catch (AuthorizationException) {
            $this->assertDatabaseHas('export_jobs', ['id' => $revokedJobId, 'status' => 'FAILED', 'storage_path' => null]);
        }

        Sanctum::actingAs($partnerUserA);
        DB::table('export_jobs')->where('id', $jobId)->update(['expires_at_utc' => now('UTC')->subMinute()]);
        $this->postJson("/api/v1/exports/jobs/{$jobUuid}/download-ticket")->assertStatus(410);
        $this->get("/api/v1/exports/jobs/{$jobUuid}/download?token={$newToken}")->assertStatus(410);

        // 6. Retention purge deletes expired files and marks job EXPIRED
        $storagePath = (string) DB::table('export_jobs')->where('id', $jobId)->value('storage_path');
        $this->assertTrue(Storage::disk('local')->exists($storagePath));

        DB::table('export_jobs')
            ->where('id', $jobId)
            ->update(['retention_until_utc' => Carbon::now('UTC')->subHour()->format('Y-m-d H:i:s.u')]);

        $this->artisan('wifi-roam:purge-expired-exports')->assertExitCode(0);

        $this->assertFalse(Storage::disk('local')->exists($storagePath));
        $this->assertSame('EXPIRED', DB::table('export_jobs')->where('id', $jobId)->value('status'));
        $expiredDelivery = $scheduler->executeQueuedJob($jobId);
        $this->assertSame('EXPIRED', $expiredDelivery['status']);
        $this->assertSame(1, $expiredDelivery['attempt_count']);
        $this->assertFalse(Storage::disk('local')->exists($storagePath));

        $recoverId = (int) $this->postJson('/api/v1/exports/reports/statements/async', [
            'format' => 'xlsx',
            'idempotency_key' => 'stmt-crash-recovery',
        ])->assertAccepted()->json('data.job_id');
        DB::table('export_jobs')->where('id', $recoverId)->update([
            'status' => 'RUNNING',
            'attempt_count' => 1,
            'started_at_utc' => now('UTC')->subMinutes(2),
        ]);
        $recovered = $scheduler->executeQueuedJob($recoverId);
        $this->assertSame('COMPLETED', $recovered['status']);
        $this->assertSame(2, $recovered['attempt_count']);
        $this->assertStringContainsString('-attempt-2.xlsx', (string) DB::table('export_jobs')->where('id', $recoverId)->value('storage_path'));
        $recoverJob = DB::table('export_jobs')->where('id', $recoverId)->first();
        $orphan = 'exports/'.$recoverJob->job_uuid.'-attempt-1.xlsx';
        Storage::disk('local')->put($orphan, 'unpublished attempt');
        $scheduler->purgeExpiredArtifacts(Carbon::now('UTC'));
        $this->assertTrue(Storage::disk('local')->exists($orphan));
        $scheduler->purgeExpiredArtifacts(Carbon::now('UTC')->addHours(2));
        $this->assertFalse(Storage::disk('local')->exists($orphan));
        $this->assertTrue(Storage::disk('local')->exists((string) $recoverJob->storage_path));

        $runningJob = $scheduler->enqueue($partnerUserA, 'statements', 'XLSX', [], 'stmt-running-retention');
        $runningPath = 'exports/'.$runningJob['job_uuid'].'-attempt-1.xlsx';
        DB::table('export_jobs')->where('id', $runningJob['job_id'])->update([
            'status' => 'RUNNING',
            'attempt_count' => 1,
        ]);
        Storage::disk('local')->put($runningPath, 'current attempt');
        $scheduler->purgeExpiredArtifacts(Carbon::now('UTC')->addHours(2));
        $this->assertTrue(Storage::disk('local')->exists($runningPath));
        DB::table('export_jobs')->where('id', $runningJob['job_id'])->update([
            'retention_until_utc' => now('UTC')->subMinute(),
        ]);
        $scheduler->purgeExpiredArtifacts(Carbon::now('UTC')->addHours(2));
        $this->assertDatabaseHas('export_jobs', ['id' => $runningJob['job_id'], 'status' => 'EXPIRED']);
        $this->assertFalse(Storage::disk('local')->exists($runningPath));



    }
}
