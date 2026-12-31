<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Routers\Contracts\HotspotDeploymentBackendInterface;
use App\Modules\Routers\Services\RouterOsHotspotDeploymentTransport;
use App\Modules\Routers\Services\RouterOsHotspotDiscoveryService;
use Tests\TestCase;

final class RouterOsHotspotDeploymentTransportTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir().'/wr-deploy-test-'.uniqid();
        mkdir($this->tmpDir.'/creds', 0700, true);
        mkdir($this->tmpDir.'/locks', 0700, true);
        file_put_contents($this->tmpDir.'/creds/7.json', json_encode([
            'nas_identifier' => 'nas-7',
            'vpn_ip' => '10.250.7.7',
            'identity' => 'mikrotik-7',
            'username' => 'wr-writer',
            'password' => 'synthetic-writer-pw',
            'certificate_sha256' => str_repeat('a', 64),
            'profiles' => ['hsprof1' => 'flash/hotspot'],
        ]));
        chmod($this->tmpDir.'/creds/7.json', 0600);
    }

    protected function tearDown(): void
    {
        foreach ([$this->tmpDir.'/creds/7.json'] as $f) {
            @unlink($f);
        }
        foreach (glob($this->tmpDir.'/locks/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir.'/creds');
        @rmdir($this->tmpDir.'/locks');
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    public function test_default_off_and_full_stage_activate_verify_precondition_and_rollback(): void
    {
        $router = (object) [
            'id' => 7,
            'nas_identifier' => 'nas-7',
            'nas_vpn_ip' => '10.250.7.7',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
        ];
        $profile = (object) [
            'profile_name' => 'hsprof1',
            'persistent_storage_path' => 'flash/hotspot',
        ];

        $validator = new RouterOsHotspotDiscoveryService;

        // 1. Disabled by default -> fail closed
        $disabled = new RouterOsHotspotDeploymentTransport($validator, null, false, false, $this->tmpDir.'/creds', $this->tmpDir.'/locks');
        $resDisabled = $disabled->stageAssets($router, $profile, []);
        $this->assertFalse($resDisabled['staged']);
        $this->assertStringContainsString('HOTSPOT_DEPLOYMENT_DISABLED', (string) $resDisabled['error']);

        // 2. Qualified in-memory test backend for contract verification
        $backend = new class implements HotspotDeploymentBackendInterface
        {
            /** @var array<string, string> */
            public array $fs = ['flash/hotspot/login.html' => '<html>orig</html>', 'flash/hotspot/local.css' => 'body{}'];

            public bool $unreachable = false;

            public function readFile(array $enrollment, string $fullRouterPath): array
            {
                if ($this->unreachable) {
                    return ['status' => 'ERROR', 'error' => 'TIMEOUT'];
                }

                return array_key_exists($fullRouterPath, $this->fs)
                    ? ['status' => 'FOUND', 'content' => $this->fs[$fullRouterPath]]
                    : ['status' => 'ABSENT'];
            }

            public function writeFile(array $enrollment, string $fullRouterPath, string $bytes): array
            {
                $this->fs[$fullRouterPath] = $bytes;

                return ['ok' => true, 'error' => null];
            }

            public function deleteFile(array $enrollment, string $fullRouterPath): array
            {
                unset($this->fs[$fullRouterPath]);

                return ['ok' => true, 'error' => null];
            }
        };

        $transport = new RouterOsHotspotDeploymentTransport($validator, $backend, true, true, $this->tmpDir.'/creds', $this->tmpDir.'/locks');

        $newLogin = '<html>patched</html>';
        $newAsset = 'svg-bytes';
        $targets = [
            ['relative_path' => 'login.html', 'content' => $newLogin, 'sha256' => hash('sha256', $newLogin)],
            ['relative_path' => 'wr-badge.svg', 'content' => $newAsset, 'sha256' => hash('sha256', $newAsset)],
        ];

        $staged = $transport->stageAssets($router, $profile, $targets);
        $this->assertTrue($staged['staged']);

        // 3. Stale precondition -> aborts with precondition_failed=true, zero mutations
        $badPre = $transport->activateStagedAssets(
            $router,
            $profile,
            (string) $staged['stage_ref'],
            $targets,
            [],
            ['login.html' => str_repeat('0', 64)],
            ['wr-badge.svg'],
        );
        $this->assertFalse($badPre['activated']);
        $this->assertTrue($badPre['precondition_failed'] ?? false);
        $this->assertSame('<html>orig</html>', $backend->fs['flash/hotspot/login.html']);

        // 4. Valid precondition -> activates, readBackVerify confirms hashes, local.css untouched
        $okAct = $transport->activateStagedAssets(
            $router,
            $profile,
            (string) $staged['stage_ref'],
            $targets,
            [],
            ['login.html' => hash('sha256', '<html>orig</html>')],
            ['wr-badge.svg'],
        );
        $this->assertTrue($okAct['activated']);
        $rb = $transport->readBackVerify($router, $profile, ['login.html', 'wr-badge.svg', 'nonexistent.png']);
        $this->assertTrue($rb['reachable']);
        $this->assertSame(hash('sha256', $newLogin), $rb['observed_files']['login.html']['sha256']);
        $this->assertSame(['nonexistent.png'], $rb['missing_paths']);

        // 5. Rollback restores exact prior login.html & removes wr-badge.svg, leaving local.css untouched
        $rolled = $transport->rollbackStagedOrRestore(
            $router,
            $profile,
            [['relative_path' => 'login.html', 'content' => '<html>orig</html>', 'sha256' => hash('sha256', '<html>orig</html>')]],
            ['wr-badge.svg'],
        );
        $this->assertTrue($rolled['restored']);
        $this->assertSame('<html>orig</html>', $backend->fs['flash/hotspot/login.html']);
        $this->assertArrayNotHasKey('flash/hotspot/wr-badge.svg', $backend->fs);
        $this->assertSame('body{}', $backend->fs['flash/hotspot/local.css']);

        // 6. Unreachable readback returns reachable=false (not missing_paths)
        $backend->unreachable = true;
        $unreach = $transport->readBackVerify($router, $profile, ['login.html']);
        $this->assertFalse($unreach['reachable']);
        $this->assertSame([], $unreach['missing_paths']);
    }
}
