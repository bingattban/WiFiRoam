<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Routers\Services\TrustedDeviceReturnService;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;

final class TrustedDeviceReturnServiceTest extends TestCase
{
    private const SECRET = 'synthetic_hmac_secret_32_bytes_ok';

    private function signedPayload(array $overrides = []): array
    {
        $base = array_merge([
            'source' => TrustedDeviceReturnService::TRUSTED_SOURCE,
            'router_id' => 7,
            'nas_vpn_ip' => '10.250.5.10',
            'peer_generation_sha256' => str_repeat('a', 64),
            'monotonic_sequence' => 42,
            'observed_at_utc' => '2026-12-31T12:00:00Z',
            'snapshot_at_utc' => '2026-12-31T11:59:55Z',
            'inventory_complete' => true,
            'active_acct_session_ids' => ['sess-1', 'sess-2'],
        ], $overrides);
        $base['hmac_sha256'] = hash_hmac(
            'sha256',
            TrustedDeviceReturnService::canonicalSigningString($base),
            self::SECRET,
        );

        return $base;
    }

    public function test_valid_signed_observation_passes_and_never_implies_subscriber_connectivity(): void
    {
        $svc = new TrustedDeviceReturnService;
        $res = $svc->verifySignedObservation(
            $this->signedPayload(),
            self::SECRET,
            new DateTimeImmutable('2026-12-31T12:00:02Z'),
            lastSequence: 41,
            expectedPeerGeneration: str_repeat('a', 64),
        );
        $this->assertTrue($res['vpn_handshake_observed']);
        $this->assertFalse($res['subscriber_connectivity_implied']);
        $this->assertSame(['sess-1', 'sess-2'], $res['active_acct_session_ids']);
    }

    public function test_rejects_forged_future_stale_replayed_and_manual_observations(): void
    {
        $svc = new TrustedDeviceReturnService;
        $now = new DateTimeImmutable('2026-12-31T12:00:02Z');

        $badCases = [
            ['forged', array_merge($this->signedPayload(), ['hmac_sha256' => str_repeat('0', 64)]), 41, str_repeat('a', 64)],
            ['manual', $this->signedPayload(['source' => 'MANUAL_OPERATOR']), 41, str_repeat('a', 64)],
            ['future', $this->signedPayload(['observed_at_utc' => '2026-12-31T12:05:00Z']), 41, str_repeat('a', 64)],
            ['stale_ts', $this->signedPayload(['observed_at_utc' => '2026-12-31T11:50:00Z', 'snapshot_at_utc' => '2026-12-31T11:49:50Z']), 41, str_repeat('a', 64)],
            ['stale_peer', $this->signedPayload(), 41, str_repeat('b', 64)],
            ['replay_seq', $this->signedPayload(['monotonic_sequence' => 41]), 41, str_repeat('a', 64)],
        ];

        foreach ($badCases as [$label, $payload, $lastSeq, $expectedGen]) {
            try {
                $svc->verifySignedObservation($payload, self::SECRET, $now, $lastSeq, $expectedGen);
                $this->fail("Expected rejection for {$label}");
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
