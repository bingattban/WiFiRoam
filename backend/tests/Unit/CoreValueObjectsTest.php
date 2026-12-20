<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Core\Support\SecretRedactor;
use App\Modules\Core\ValueObjects\ByteQuantity;
use App\Modules\Core\ValueObjects\DurationSeconds;
use App\Modules\Core\ValueObjects\MoneyAmount;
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

    public function test_duration_seconds_clamps_at_zero(): void
    {
        $d = new DurationSeconds(120);
        $this->assertSame(0, $d->subtractClamped(new DurationSeconds(500))->seconds);
    }

    public function test_money_amount_exact_decimal_arithmetic_and_currency_guard(): void
    {
        $a = new MoneyAmount('480', 'YER');
        $b = new MoneyAmount('320.0000', 'YER');
        $c = new MoneyAmount('200', 'YER');

        $total = $a->add($b)->add($c);
        $this->assertSame('1000.0000', $total->amount);
        $this->assertSame('YER', $total->currency);

        $this->expectException(InvalidArgumentException::class);
        $a->add(new MoneyAmount('10', 'USD'));
    }

    public function test_secret_redactor_strips_nested_sensitive_keys(): void
    {
        $clean = SecretRedactor::redact([
            'username' => 'admin',
            'password' => 'SuperSecret123',
            'nested' => [
                'radius_secret' => 's3cr3t',
                'safe_field' => 'ok',
            ],
        ]);

        $this->assertSame('admin', $clean['username']);
        $this->assertSame('[REDACTED]', $clean['password']);
        $this->assertSame('[REDACTED]', $clean['nested']['radius_secret']);
        $this->assertSame('ok', $clean['nested']['safe_field']);
    }
}
