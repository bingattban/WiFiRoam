<?php

declare(strict_types=1);

namespace App\Modules\Core\ValueObjects;

use InvalidArgumentException;

final readonly class MoneyAmount
{
    public const SCALE = 4;

    public string $amount;

    public string $currency;

    public function __construct(string $amount, string $currency = 'YER')
    {
        if (! preg_match('/^-?\d+(\.\d{1,4})?$/', $amount)) {
            throw new InvalidArgumentException("Invalid decimal monetary amount: {$amount}");
        }

        $normalizedCurrency = strtoupper(trim($currency));
        if (! preg_match('/^[A-Z]{3}$/', $normalizedCurrency)) {
            throw new InvalidArgumentException("Invalid ISO-4217 currency code: {$currency}");
        }

        $this->amount = bcadd($amount, '0', self::SCALE);
        $this->currency = $normalizedCurrency;
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self(bcadd($this->amount, $other->amount, self::SCALE), $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self(bcsub($this->amount, $other->amount, self::SCALE), $this->currency);
    }

    public function multiply(string $factor): self
    {
        if (! preg_match('/^-?\d+(\.\d{1,6})?$/', $factor)) {
            throw new InvalidArgumentException("Invalid decimal factor: {$factor}");
        }

        return new self(bcmul($this->amount, $factor, self::SCALE), $this->currency);
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException("Currency mismatch: {$this->currency} vs {$other->currency}");
        }
    }
}
