<?php

declare(strict_types=1);

namespace App\Modules\Core\Jobs;

use InvalidArgumentException;

/**
 * Shared durable job contract for outbox relays, Login Page deployments (Phase 10),
 * Backup & Recovery runs (Phases 21/24), and scoped background exports (Step 08.5 v1.4).
 *
 * Enforces job identity, idempotency, bounded retry, narrow worker privilege,
 * correlation propagation, and explicit durable failure states (never marking pending work successful).
 */
final readonly class DurableJobContract
{
    public const STATUS_PENDING = 'PENDING';

    public const STATUS_RUNNING = 'RUNNING';

    public const STATUS_SUCCEEDED = 'SUCCEEDED';

    public const STATUS_FAILED = 'FAILED';

    public const STATUS_DEGRADED_LOCAL_ONLY = 'DEGRADED_LOCAL_ONLY';

    public const MAX_ALLOWED_ATTEMPTS = 5;

    /** @var list<string> */
    public const ALLOWED_WORKER_SCOPES = [
        'outbox_relay',
        'login_page_deploy',
        'backup_snapshot',
        'backup_binlog_ship',
        'scoped_export',
        'session_recovery',
    ];

    /** @var list<string> */
    public const ALLOWED_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_RUNNING,
        self::STATUS_SUCCEEDED,
        self::STATUS_FAILED,
        self::STATUS_DEGRADED_LOCAL_ONLY,
    ];

    public function __construct(
        public string $jobUuid,
        public string $idempotencyKey,
        public string $workerScope,
        public ?string $correlationId = null,
        public int $attempt = 1,
        public int $maxAttempts = 3,
        public string $status = self::STATUS_PENDING,
        public ?string $failureCode = null,
    ) {
        if (trim($jobUuid) === '') {
            throw new InvalidArgumentException('jobUuid cannot be empty.');
        }

        if (trim($idempotencyKey) === '') {
            throw new InvalidArgumentException('idempotencyKey cannot be empty.');
        }

        if (! in_array($workerScope, self::ALLOWED_WORKER_SCOPES, true)) {
            throw new InvalidArgumentException("Unsupported worker scope: {$workerScope}");
        }

        if ($maxAttempts < 1 || $maxAttempts > self::MAX_ALLOWED_ATTEMPTS) {
            throw new InvalidArgumentException('maxAttempts must be between 1 and '.self::MAX_ALLOWED_ATTEMPTS.'.');
        }

        if ($attempt < 1 || $attempt > $maxAttempts) {
            throw new InvalidArgumentException('attempt must be between 1 and maxAttempts.');
        }

        if (! in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new InvalidArgumentException("Unsupported durable job status: {$status}");
        }
    }

    public function canRetry(): bool
    {
        return $this->status === self::STATUS_FAILED && $this->attempt < $this->maxAttempts;
    }

    public function withNextAttempt(): self
    {
        if (! $this->canRetry()) {
            throw new InvalidArgumentException('Job cannot be retried in its current state or attempt count.');
        }

        return new self(
            jobUuid: $this->jobUuid,
            idempotencyKey: $this->idempotencyKey,
            workerScope: $this->workerScope,
            correlationId: $this->correlationId,
            attempt: $this->attempt + 1,
            maxAttempts: $this->maxAttempts,
            status: self::STATUS_PENDING,
            failureCode: null,
        );
    }

    public function markFailed(string $failureCode): self
    {
        if (trim($failureCode) === '') {
            throw new InvalidArgumentException('failureCode cannot be empty when marking a durable job failed.');
        }

        return new self(
            jobUuid: $this->jobUuid,
            idempotencyKey: $this->idempotencyKey,
            workerScope: $this->workerScope,
            correlationId: $this->correlationId,
            attempt: $this->attempt,
            maxAttempts: $this->maxAttempts,
            status: self::STATUS_FAILED,
            failureCode: $failureCode,
        );
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toAuditMetadata(): array
    {
        return [
            'job_uuid' => $this->jobUuid,
            'idempotency_key' => $this->idempotencyKey,
            'worker_scope' => $this->workerScope,
            'correlation_id' => $this->correlationId,
            'attempt' => $this->attempt,
            'max_attempts' => $this->maxAttempts,
            'status' => $this->status,
            'failure_code' => $this->failureCode,
        ];
    }
}
