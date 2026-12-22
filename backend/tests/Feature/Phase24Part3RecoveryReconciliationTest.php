<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Operations\Services\RecoveryReconciliationService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class Phase24Part3RecoveryReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private string $gatewayToken = 'p24_recovery_token';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config()->set('wifi_roam.radius_internal_token', $this->gatewayToken);
    }

    public function test_post_restore_reconciliation_locks_open_sessions_preserves_spent_quota_and_prevents_revival(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('REC-24');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-REC-24');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-rec-24', '10.240.0.1', 'V7');

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-REC-10G', 'CODE_ONLY', 10_000_000_000, 7200, 86400);
        $voucher = app(VoucherGeneratorService::class)
            ->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        // Authorize + consume 3 GB before snapshot
        $auth = $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-rec-24',
                'nas_src_ip' => '10.240.0.1',
                'username' => $voucher['username'],
                'password' => '',
                'acct_session_id' => 'sess-rec-24',
            ])
            ->assertOk();

        $classToken = (string) $auth->json('reply:Class');

        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => 'nas-rec-24',
                'nas_src_ip' => '10.240.0.1',
                'acct_session_id' => 'sess-rec-24',
                'status_type' => 'Interim-Update',
                'in_octets' => 3_000_000_000,
                'out_octets' => 0,
                'session_time' => 600,
                'class_token' => $classToken,
            ])
            ->assertOk()
            ->assertJsonPath('accepted', true)
            ->assertJsonPath('delta_bytes', 3_000_000_000);

        // Simulate post-restore reconciliation command with --lock-open-sessions
        $exitCode = Artisan::call('wifi-roam:verify-recovery-state', ['--lock-open-sessions' => true]);
        $this->assertSame(0, $exitCode);

        $service = app(RecoveryReconciliationService::class);
        $audit = $service->verifyAndReconcile(false);

        $this->assertTrue($audit['passed']);
        $this->assertSame(0, $audit['ledger']['imbalanced_entries']);
        $this->assertSame(0, $audit['quotas']['invariant_violations']);
        $this->assertSame(0, $audit['statement_archives']['sha256_mismatches']);
        $this->assertSame(3_000_000_000, $audit['quotas']['total_confirmed_bytes_consumed']);
        $this->assertSame(0, $audit['sessions']['active_remaining']);
        $this->assertSame(1, $audit['sessions']['uncertain_pending_reconciliation']);
        $reservationId = DB::table('roaming_sessions')->where('voucher_id', $voucher['id'])->value('reservation_id');
        $this->assertNotNull($reservationId);
        $this->assertSame('UNCERTAIN', DB::table('quota_reservations')->where('id', $reservationId)->value('state'));
        $this->assertDatabaseHas('quota_ledger_entries', [
            'voucher_id' => $voucher['id'],
            'reservation_id' => $reservationId,
            'entry_type' => 'LOCK_UNCERTAIN',
            'reason' => 'POST_RESTORE_RECONCILIATION_LOCK',
        ]);

        // Attempt to authorize the same voucher before reconciling UNCERTAIN lock -> MUST BE DENIED (no quota revival!)
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-rec-24',
                'nas_src_ip' => '10.240.0.1',
                'username' => $voucher['username'],
                'password' => '',
                'acct_session_id' => 'sess-rec-24-revival-attempt',
            ])
            ->assertStatus(401);

        // Verify spent quota was NOT revived
        $confirmed = (int) DB::table('voucher_quotas')
            ->where('voucher_id', $voucher['id'])
            ->value('confirmed_bytes_consumed');
        $this->assertSame(3_000_000_000, $confirmed);
    }
}
