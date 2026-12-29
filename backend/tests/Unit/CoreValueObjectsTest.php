<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Core\Jobs\DurableJobContract;
use App\Modules\Core\Support\SecretRedactor;
use App\Modules\Core\ValueObjects\ByteQuantity;
use App\Modules\Core\ValueObjects\DurationSeconds;
use App\Modules\Core\ValueObjects\MoneyAmount;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class CoreValueObjectsTest extends TestCase
{
    public function test_byte_quantity_decimal_gb_and_mikrotik_64bit_split(): void
    {
        $tenGb = ByteQuantity::fromDecimalGigabytes(10);
        $this->assertSame(10_000_000_000, $tenGb->bytes);

        $split = $tenGb->splitForMikrotik64Bit();
        $this->assertSame(1_410_065_408, $split['low_octets']);
        $this->assertSame(2, $split['gigawords']);

        $remaining = $tenGb->subtractClamped(ByteQuantity::fromDecimalGigabytes(3));
        $this->assertSame(7_000_000_000, $remaining->bytes);
    }

    public function test_byte_quantity_32bit_unsigned_boundaries(): void
    {
        $maxUint32 = new ByteQuantity(4_294_967_295);
        $this->assertSame(['low_octets' => 4_294_967_295, 'gigawords' => 0], $maxUint32->splitForMikrotik64Bit());

        $firstGigaword = new ByteQuantity(4_294_967_296);
        $this->assertSame(['low_octets' => 0, 'gigawords' => 1], $firstGigaword->splitForMikrotik64Bit());
    }

    public function test_duration_seconds_clamps_at_zero(): void
    {
        $d = new DurationSeconds(120);
        $this->assertSame(0, $d->subtractClamped(new DurationSeconds(500))->seconds);
    }

    public function test_money_amount_exact_decimal_arithmetic_display_and_currency_guard(): void
    {
        $a = new MoneyAmount('480', 'YER');
        $b = new MoneyAmount('320.0000', 'YER');
        $c = new MoneyAmount('200.1256', 'YER');

        $total = $a->add($b)->add($c);
        $this->assertSame('1000.1256', $total->amount);
        $this->assertSame('1000.13', $total->formatForDisplay(MoneyAmount::DISPLAY_SCALE_YER));
        $this->assertSame('YER', $total->currency);

        $this->expectException(InvalidArgumentException::class);
        $a->add(new MoneyAmount('10', 'USD'));
    }

    public function test_utc_to_asia_aden_month_boundary_conversion(): void
    {
        $utcInstant = new DateTimeImmutable('2026-11-30 21:00:00', new DateTimeZone('UTC'));
        $adenLocal = $utcInstant->setTimezone(new DateTimeZone('Asia/Aden'));

        $this->assertSame('2026-12-01 00:00:00', $adenLocal->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12', $adenLocal->format('Y-m'));
    }

    public function test_durable_job_contract_enforces_scope_bounded_retry_and_failure_states(): void
    {
        $job = new DurableJobContract(
            jobUuid: 'job-001',
            idempotencyKey: 'backup:2026-12-20T00:00:00Z',
            workerScope: 'backup_snapshot',
            correlationId: 'corr-123',
            attempt: 1,
            maxAttempts: 2,
        );

        $this->assertFalse($job->canRetry());
        $failed = $job->markFailed('GDRIVE_UPLOAD_TIMEOUT');
        $this->assertTrue($failed->canRetry());

        $retry = $failed->withNextAttempt();
        $this->assertSame(2, $retry->attempt);
        $this->assertSame(DurableJobContract::STATUS_PENDING, $retry->status);
        $this->assertFalse($retry->markFailed('GDRIVE_UPLOAD_TIMEOUT')->canRetry());

        $this->expectException(InvalidArgumentException::class);
        new DurableJobContract('job-002', 'key-2', 'arbitrary_shell_exec');
    }

    public function test_secret_redactor_strips_nested_sensitive_keys_including_backup_and_oauth(): void
    {
        $clean = SecretRedactor::redact([
            'username' => 'admin',
            'password' => 'SuperSecret123',
            'encryption_key' => 'aes-key-material',
            'recovery_key' => 'owner-recovery-key',
            'oauth_state' => 'state-xyz',
            'refresh_token' => 'rt-123',
            'nested' => [
                'radius_secret' => 's3cr3t',
                'client_secret' => 'google-cs',
                'safe_field' => 'ok',
            ],
        ]);

        $this->assertSame('admin', $clean['username']);
        $this->assertSame('[REDACTED]', $clean['password']);
        $this->assertSame('[REDACTED]', $clean['encryption_key']);
        $this->assertSame('[REDACTED]', $clean['recovery_key']);
        $this->assertSame('[REDACTED]', $clean['oauth_state']);
        $this->assertSame('[REDACTED]', $clean['refresh_token']);
        $this->assertSame('[REDACTED]', $clean['nested']['radius_secret']);
        $this->assertSame('[REDACTED]', $clean['nested']['client_secret']);
        $this->assertSame('ok', $clean['nested']['safe_field']);
    }
}
