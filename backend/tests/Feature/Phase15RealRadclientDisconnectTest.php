<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\RadiusGateway\Services\FreeRadiusClientSyncService;
use App\Modules\RadiusGateway\Services\MikrotikAttributeMapper;
use App\Modules\RadiusGateway\Services\RadiusDisconnectAdapter;
use DomainException;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
final class Phase15RealRadclientDisconnectTest extends TestCase
{
    public function test_mikrotik_attribute_mapper_emits_300s_interim_and_unlimited_speed_separation(): void
    {
        $mapper = app(MikrotikAttributeMapper::class);

        $attrs = $mapper->mapGrant(
            routerOsGeneration: 'V7',
            allocatedBytes: 5_000_000_000,
            sessionTimeoutSeconds: 3600,
            rateLimitUpKbps: 2048,
            rateLimitDownKbps: 10240,
            classToken: 'WR-CLS-001',
            unlimitedSpeed: true,
        );

        $this->assertSame(300, $attrs['Acct-Interim-Interval']);
        $this->assertArrayNotHasKey('Mikrotik-Rate-Limit', $attrs);
        $this->assertSame(5_000_000_000 % 4_294_967_296, $attrs['Mikrotik-Total-Limit']);
        $this->assertSame(1, $attrs['Mikrotik-Total-Limit-Gigawords']);
    }

    public function test_prod_clients_conf_eliminates_shared_subnet_secret_and_uses_clients_d_include(): void
    {
        $clientsConfPath = dirname(base_path()).'/infra/freeradius/prod/clients.conf';
        $this->assertFileExists($clientsConfPath);
        $contents = (string) file_get_contents($clientsConfPath);

        $this->assertDoesNotMatchRegularExpression('/^\s*client\s+wireguard_routers\s*\{/m', $contents);
        $this->assertStringNotContainsString('WIFI_ROAM_WG_SUBNET', $contents);
        $this->assertStringContainsString('$INCLUDE /etc/raddb/clients.d/', $contents);
        $this->assertStringContainsString('require_message_authenticator = yes', $contents);
    }

    public function test_freeradius_per_nas_client_sync_isolates_active_routers_excludes_revoked_and_rolls_back(): void
    {
        $sync = app(FreeRadiusClientSyncService::class);
        $baseDir = sys_get_temp_dir().'/wr_f007_sync_'.bin2hex(random_bytes(4));
        $clientsDir = $baseDir.'/clients.d';
        $backupDir = $baseDir.'/backups';

        try {
            $first = $sync->syncNormalizedRows([
                [
                    'id' => 1,
                    'nas_identifier' => 'nas-partner-a-v7',
                    'nas_vpn_ip' => '10.250.1.10',
                    'routeros_generation' => 'V7',
                    'radius_secret' => 'UniqueSecretAlpha123456',
                    'active' => true,
                ],
                [
                    'id' => 2,
                    'nas_identifier' => 'nas-revoked-v6',
                    'nas_vpn_ip' => '10.250.1.11',
                    'routeros_generation' => 'V6',
                    'radius_secret' => 'RevokedSecretNeverWrite',
                    'active' => false,
                ],
            ], $clientsDir, $backupDir);

            $this->assertSame(1, $first['synced_clients']);
            $this->assertSame(1, $first['excluded_inactive_or_revoked']);
            $this->assertFileExists($first['target_file']);
            $this->assertSame(0600, fileperms($first['target_file']) & 0777);

            $firstContent = (string) file_get_contents($first['target_file']);
            $this->assertStringContainsString('ipaddr = 10.250.1.10/32', $firstContent);
            $this->assertStringContainsString('secret = "UniqueSecretAlpha123456"', $firstContent);
            $this->assertStringContainsString('require_message_authenticator = yes', $firstContent);
            $this->assertStringNotContainsString('nas-revoked-v6', $firstContent);
            $this->assertStringNotContainsString('RevokedSecretNeverWrite', $firstContent);

            // Second sync rotates secret & adds V6 router; first snapshot is backed up
            $rotatedRows = [
                [
                    'id' => 1,
                    'nas_identifier' => 'nas-partner-a-v7',
                    'nas_vpn_ip' => '10.250.1.10',
                    'routeros_generation' => 'V7',
                    'radius_secret' => 'RotatedSecretAlpha999999',
                    'active' => true,
                ],
                [
                    'id' => 3,
                    'nas_identifier' => 'nas-partner-b-v6',
                    'nas_vpn_ip' => '10.250.2.20',
                    'routeros_generation' => 'V6',
                    'radius_secret' => 'UniqueSecretBeta654321',
                    'active' => true,
                ],
            ];
            $second = $sync->syncNormalizedRows($rotatedRows, $clientsDir, $backupDir);

            $this->assertSame(2, $second['synced_clients']);
            $this->assertNotNull($second['backup_file']);
            $this->assertFileExists((string) $second['backup_file']);
            $this->assertNotSame($first['config_sha256'], $second['config_sha256']);

            // Idempotent replay must preserve the previous generation rather
            // than overwriting the only rollback snapshot with the current file.
            $repeat = $sync->syncNormalizedRows($rotatedRows, $clientsDir, $backupDir);
            $this->assertSame($second['config_sha256'], $repeat['config_sha256']);
            $this->assertSame($firstContent, file_get_contents((string) $second['backup_file']));

            // A failing validator (including missing executable) must restore
            // identical bytes and preserve the older rollback snapshot.
            config()->set('wifi_roam.radius.freeradius_config_dir', $baseDir);
            config()->set('wifi_roam.radius.freeradius_binary', $baseDir.'/missing-radius-binary');
            $revokedRows = $rotatedRows;
            $revokedRows[0]['active'] = false;
            try {
                $sync->syncNormalizedRows($revokedRows, $clientsDir, $backupDir, true);
                $this->fail('Expected validator failure.');
            } catch (DomainException $e) {
                $this->assertStringContainsString('previous file state preserved', $e->getMessage());
            }
            $this->assertSame($second['config_sha256'], hash_file('sha256', $second['target_file']));
            $this->assertSame($firstContent, file_get_contents((string) $second['backup_file']));

            // A competing writer cannot replace the current or rollback file.
            $lock = fopen($clientsDir.'/.per-nas-sync.lock', 'c');
            $this->assertIsResource($lock);
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            try {
                $sync->syncNormalizedRows($revokedRows, $clientsDir, $backupDir);
                $this->fail('Expected competing sync rejection.');
            } catch (DomainException $e) {
                $this->assertStringContainsString('already in progress', $e->getMessage());
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            $this->assertSame($second['config_sha256'], hash_file('sha256', $second['target_file']));

            // Atomic rollback restores first snapshot exactly
            $rolledBack = $sync->rollback($clientsDir, $backupDir);
            $this->assertTrue($rolledBack['restored']);
            $this->assertSame($first['config_sha256'], $rolledBack['config_sha256']);
            $this->assertSame(0600, fileperms($rolledBack['target_file']) & 0777);
        } finally {
            @unlink($clientsDir.'/'.FreeRadiusClientSyncService::MANAGED_FILENAME);
            @unlink($clientsDir.'/.per-nas-sync.lock');
            @unlink($backupDir.'/'.FreeRadiusClientSyncService::BACKUP_FILENAME);
            @rmdir($clientsDir);
            @rmdir($backupDir);
            @rmdir($baseDir);
        }
    }

    public function test_real_radclient_binary_sends_rfc5176_disconnect_and_parses_ack_and_nak(): void
    {
        $radclientBin = trim((string) shell_exec('command -v radclient 2>/dev/null'));
        if ($radclientBin === '') {
            $this->markTestSkipped('radclient binary not installed in environment');
        }

        $secret = 'WiFiRoamTestCoASecret2026';
        $responderScript = <<<'PY'
import socket, struct, hashlib, sys

port = int(sys.argv[1])
secret = sys.argv[2].encode('utf-8')
reply_code = int(sys.argv[3])

sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
sock.bind(('127.0.0.1', port))
sock.settimeout(5.0)
data, addr = sock.recvfrom(4096)
req_code, req_id, req_len = struct.unpack('!BBH', data[:4])
req_auth = data[4:20]
resp_len = 20
header = struct.pack('!BBH', reply_code, req_id, resp_len)
resp_auth = hashlib.md5(header + req_auth + secret).digest()
sock.sendto(header + resp_auth, addr)
sock.close()
PY;

        $adapter = app(RadiusDisconnectAdapter::class);

        // 1. Disconnect-ACK (code 41)
        $ackPort = random_int(38100, 38499);
        $ackProc = proc_open(
            ['python3', '-c', $responderScript, (string) $ackPort, $secret, '41'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $ackPipes
        );
        $this->assertIsResource($ackProc);
        usleep(150_000);

        try {
            $ackStatus = $adapter->sendViaRadclient([
                'target_endpoint' => '127.0.0.1:'.$ackPort,
                'secret' => $secret,
                'attributes' => [
                    'User-Name' => 'WR-TEST-001',
                    'Acct-Session-Id' => 'sess-real-ack-1',
                ],
            ]);
            $this->assertSame('ACK', $ackStatus);
        } finally {
            foreach ($ackPipes as $p) {
                fclose($p);
            }
            proc_close($ackProc);
        }

        // 2. Disconnect-NAK (code 42)
        $nakPort = random_int(38500, 38899);
        $nakProc = proc_open(
            ['python3', '-c', $responderScript, (string) $nakPort, $secret, '42'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $nakPipes
        );
        $this->assertIsResource($nakProc);
        usleep(150_000);

        try {
            $nakStatus = $adapter->sendViaRadclient([
                'target_endpoint' => '127.0.0.1:'.$nakPort,
                'secret' => $secret,
                'attributes' => [
                    'User-Name' => 'WR-TEST-002',
                    'Acct-Session-Id' => 'sess-real-nak-1',
                ],
            ]);
            $this->assertSame('NAK', $nakStatus);
        } finally {
            foreach ($nakPipes as $p) {
                fclose($p);
            }
            proc_close($nakProc);
        }
    }
}
