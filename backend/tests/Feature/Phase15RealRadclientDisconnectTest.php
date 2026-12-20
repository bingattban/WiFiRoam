<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\RadiusGateway\Services\MikrotikAttributeMapper;
use App\Modules\RadiusGateway\Services\RadiusDisconnectAdapter;
use Tests\TestCase;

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
