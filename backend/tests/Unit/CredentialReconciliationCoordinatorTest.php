<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\RadiusGateway\Services\FreeRadiusRuntimeStatusService;
use App\Modules\Routers\Services\CredentialReconciliationCoordinator;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class CredentialReconciliationCoordinatorTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir().'/wr-cred-coord-'.uniqid();
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    public function test_partial_success_holds_new_grants_and_alerts(): void
    {
        $vpnState = $this->tmpDir.'/vpn.json';
        $radState = $this->tmpDir.'/radius.json';
        file_put_contents($vpnState, json_encode([
            'apply_state' => 'VERIFIED',
            'runtime_verified' => true,
            'applied_generation_sha256' => 'vpn_gen_1',
            'verified_at_utc' => '2026-12-31T11:59:00Z',
        ]));
        file_put_contents($radState, json_encode([
            'apply_state' => 'VERIFIED',
            'runtime_verified' => true,
            'applied_generation_sha256' => 'rad_gen_old',
            'verified_at_utc' => '2026-12-31T11:59:00Z',
        ]));

        $coord = new CredentialReconciliationCoordinator(new FreeRadiusRuntimeStatusService);
        $res = $coord->evaluateCrossLayer(
            'ROTATE',
            'vpn_gen_1',
            'rad_gen_new',
            $vpnState,
            $radState,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        );

        $this->assertSame('PARTIAL_SUCCESS_HOLD', $res['overall_state']);
        $this->assertFalse($res['runtime_verified']);
        $this->assertTrue($res['new_grants_held']);
        $this->assertTrue($res['alert_required']);
        $this->assertSame('VERIFIED', $res['vpn_layer']['status']);
        $this->assertSame('GENERATION_DRIFT', $res['radius_layer']['status']);
    }

    public function test_stale_generation_job_is_rejected_and_revoke_keeps_grants_held(): void
    {
        $vpnState = $this->tmpDir.'/vpn.json';
        $radState = $this->tmpDir.'/radius.json';
        file_put_contents($vpnState, json_encode([
            'apply_state' => 'VERIFIED',
            'runtime_verified' => true,
            'applied_generation_sha256' => 'vpn_gen_2',
            'verified_at_utc' => '2026-12-31T11:59:00Z',
        ]));
        file_put_contents($radState, json_encode([
            'apply_state' => 'VERIFIED',
            'runtime_verified' => true,
            'applied_generation_sha256' => 'rad_gen_2',
            'verified_at_utc' => '2026-12-31T11:59:00Z',
        ]));

        $coord = new CredentialReconciliationCoordinator(new FreeRadiusRuntimeStatusService);
        $stale = $coord->evaluateCrossLayer(
            'ROTATE',
            'vpn_gen_2',
            'rad_gen_2',
            $vpnState,
            $radState,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
            jobFencedGeneration: 'stale_job_hash',
        );
        $this->assertSame('STALE_GENERATION_REJECTED', $stale['overall_state']);
        $this->assertFalse($stale['runtime_verified']);
        $this->assertTrue($stale['new_grants_held']);

        $revoked = $coord->evaluateCrossLayer(
            'REVOKE',
            'vpn_gen_2',
            'rad_gen_2',
            $vpnState,
            $radState,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        );
        $this->assertSame('REVOKED_VERIFIED', $revoked['overall_state']);
        $this->assertTrue($revoked['runtime_verified']);
        $this->assertTrue($revoked['new_grants_held']);
    }
}
