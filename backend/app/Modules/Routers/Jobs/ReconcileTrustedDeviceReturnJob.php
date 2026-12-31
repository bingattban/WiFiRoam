<?php

declare(strict_types=1);

namespace App\Modules\Routers\Jobs;

use App\Modules\Core\Jobs\DurableJobContract;
use App\Modules\Roaming\Services\SessionLifecycleRecoveryService;
use App\Modules\Routers\Services\TrustedDeviceReturnService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

/**
 * Durable queued job for reconciling an HMAC-SHA256 authenticated trusted host
 * VPN/device-return observation (Step 008).
 *
 * Guarantees:
 * - Bounded retry (max 3 attempts, progressive backoff) and explicit session_recovery scope.
 * - Re-verifies HMAC signature, peer generation, monotonic sequence, and router admission on execution.
 * - Never frees uncertain quota or implies subscriber connectivity from a tunnel handshake.
 */
final class ReconcileTrustedDeviceReturnJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    /** @var list<int> */
    public array $backoff = [5, 15, 30];

    public readonly string $jobUuid;

    public readonly string $idempotencyKey;

    /**
     * @param  array<string, mixed>  $observation
     */
    public function __construct(
        public readonly array $observation,
        ?string $jobUuid = null,
    ) {
        $this->jobUuid = ($jobUuid !== null && trim($jobUuid) !== '') ? $jobUuid : (string) Str::uuid();
        $routerId = (int) ($observation['router_id'] ?? 0);
        $peerGen = substr((string) ($observation['peer_generation_sha256'] ?? ''), 0, 16);
        $seq = (int) ($observation['monotonic_sequence'] ?? 0);
        $this->idempotencyKey = sprintf('device-return:%d:%s:%d', $routerId, $peerGen, $seq);
    }

    public function uniqueId(): string
    {
        return $this->idempotencyKey;
    }

    public function durableContract(int $attempt = 1, string $status = DurableJobContract::STATUS_PENDING, ?string $failureCode = null): DurableJobContract
    {
        return new DurableJobContract(
            jobUuid: $this->jobUuid,
            idempotencyKey: $this->idempotencyKey,
            workerScope: 'session_recovery',
            attempt: max(1, min($this->tries, $attempt)),
            maxAttempts: $this->tries,
            status: $status,
            failureCode: $failureCode,
        );
    }

    public function handle(
        TrustedDeviceReturnService $trustedReturn,
        SessionLifecycleRecoveryService $recovery,
    ): void {
        $trustedReturn->ingestObservationAndReconcile($this->observation, $recovery);
    }
}
