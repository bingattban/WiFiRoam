<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Modules\Core\ValueObjects\MoneyAmount;
use InvalidArgumentException;

/**
 * Centralized exact fixed-point monetary calculator and rounding service (Phase 16.3 / A36).
 * Strictly string/BCMath decimal arithmetic — never uses PHP floats.
 */
final class MoneyCalculatorService
{
    public const ROUND_HALF_UP = 'HALF_UP';

    public const ROUND_HALF_EVEN = 'HALF_EVEN';

    /** @var array<string, int> */
    private const CURRENCY_DISPLAY_SCALES = [
        'YER' => 2,
        'SAR' => 2,
        'USD' => 2,
    ];

    public function displayScaleFor(string $currencyCode): int
    {
        $code = strtoupper(trim($currencyCode));

        return self::CURRENCY_DISPLAY_SCALES[$code] ?? 2;
    }

    /**
     * Exact string decimal rounding without floating-point conversion.
     */
    public function roundDecimal(string $value, int $scale = MoneyAmount::SCALE, string $mode = self::ROUND_HALF_UP): string
    {
        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', trim($value), $m)) {
            throw new InvalidArgumentException("Invalid decimal value for rounding: {$value}");
        }
        if ($scale < 0 || $scale > 8) {
            throw new InvalidArgumentException("Unsupported rounding scale: {$scale}");
        }
        if (! in_array($mode, [self::ROUND_HALF_UP, self::ROUND_HALF_EVEN], true)) {
            throw new InvalidArgumentException("Unsupported rounding mode: {$mode}");
        }

        $sign = $m[1];
        $intPart = ltrim($m[2], '0');
        if ($intPart === '') {
            $intPart = '0';
        }
        $fracPart = $m[3] ?? '';

        if (strlen($fracPart) <= $scale) {
            $padded = str_pad($fracPart, $scale, '0');
            $res = $scale === 0 ? $intPart : "{$intPart}.{$padded}";

            return $this->normalizeZeroSign($sign === '-' ? "-{$res}" : $res, $scale);
        }

        $kept = substr($fracPart, 0, $scale);
        $nextDigit = (int) $fracPart[$scale];
        $rest = substr($fracPart, $scale + 1);
        $hasTrailingNonZero = preg_match('/[1-9]/', $rest) === 1;

        $roundUp = false;
        if ($nextDigit > 5) {
            $roundUp = true;
        } elseif ($nextDigit === 5) {
            if ($mode === self::ROUND_HALF_UP || $hasTrailingNonZero) {
                $roundUp = true;
            } else {
                // HALF_EVEN: round to nearest even last kept digit
                $lastKeptDigit = $scale > 0 ? (int) $kept[$scale - 1] : (int) substr($intPart, -1);
                $roundUp = ($lastKeptDigit % 2) === 1;
            }
        }

        $truncated = $scale === 0 ? $intPart : "{$intPart}.{$kept}";
        if ($roundUp) {
            $increment = $scale === 0 ? '1' : '0.'.str_repeat('0', $scale - 1).'1';
            $truncated = bcadd($truncated, $increment, $scale);
        } else {
            $truncated = bcadd($truncated, '0', $scale);
        }

        return $this->normalizeZeroSign($sign === '-' ? "-{$truncated}" : $truncated, $scale);
    }

    public function roundMoney(MoneyAmount $money, ?int $scale = null, string $mode = self::ROUND_HALF_UP): MoneyAmount
    {
        $targetScale = $scale ?? $this->displayScaleFor($money->currency);
        $rounded = $this->roundDecimal($money->amount, $targetScale, $mode);

        return new MoneyAmount($rounded, $money->currency);
    }

    /**
     * @param  array<int, MoneyAmount>  $amounts
     */
    public function sum(array $amounts, string $currencyCode = 'YER'): MoneyAmount
    {
        $currency = strtoupper(trim($currencyCode));
        $total = '0.0000';

        foreach ($amounts as $item) {
            if ($item->currency !== $currency) {
                throw new InvalidArgumentException("Currency mismatch in sum: expected {$currency}, got {$item->currency}.");
            }
            $total = bcadd($total, $item->amount, MoneyAmount::SCALE);
        }

        return new MoneyAmount($total, $currency);
    }

    public function multiply(
        MoneyAmount $money,
        string $factor,
        int $scale = MoneyAmount::SCALE,
        string $mode = self::ROUND_HALF_UP,
    ): MoneyAmount {
        if (! preg_match('/^-?\d+(\.\d{1,8})?$/', trim($factor))) {
            throw new InvalidArgumentException("Invalid decimal factor: {$factor}");
        }

        $raw = bcmul($money->amount, trim($factor), $scale + 4);
        $rounded = $this->roundDecimal($raw, $scale, $mode);

        return new MoneyAmount($rounded, $money->currency);
    }

    public function divide(
        MoneyAmount $money,
        string $divisor,
        int $scale = MoneyAmount::SCALE,
        string $mode = self::ROUND_HALF_UP,
    ): MoneyAmount {
        if (! preg_match('/^-?\d+(\.\d{1,8})?$/', trim($divisor)) || bccomp(trim($divisor), '0', 8) === 0) {
            throw new InvalidArgumentException("Invalid or zero decimal divisor: {$divisor}");
        }

        $raw = bcdiv($money->amount, trim($divisor), $scale + 4);
        $rounded = $this->roundDecimal($raw, $scale, $mode);

        return new MoneyAmount($rounded, $money->currency);
    }

    /**
     * Proportionally allocate a total amount across integer/decimal weights with ZERO rounding drift.
     * Any remainder is assigned deterministically to the largest-remainder buckets so sum(parts) === total.
     *
     * @param  array<string|int, string>  $weights
     * @return array<string|int, MoneyAmount>
     */
    public function allocate(MoneyAmount $total, array $weights, int $scale = MoneyAmount::SCALE): array
    {
        if ($weights === []) {
            throw new InvalidArgumentException('Allocation requires at least one weight.');
        }

        $weightSum = '0';
        foreach ($weights as $w) {
            if (! preg_match('/^\d+(\.\d{1,6})?$/', trim($w)) || bccomp($w, '0', 6) < 0) {
                throw new InvalidArgumentException("Invalid allocation weight: {$w}");
            }
            $weightSum = bcadd($weightSum, $w, 6);
        }

        if (bccomp($weightSum, '0', 6) <= 0) {
            throw new InvalidArgumentException('Allocation weights must sum to a positive value.');
        }

        $step = $scale === 0 ? '1' : '0.'.str_repeat('0', $scale - 1).'1';
        $allocations = [];
        $remainders = [];
        $allocatedSum = bcadd('0', '0', $scale);

        foreach ($weights as $key => $w) {
            $exact = bcdiv(bcmul($total->amount, $w, $scale + 8), $weightSum, $scale + 8);
            $floored = bcadd($exact, '0', $scale);
            $allocations[$key] = $floored;
            $remainders[$key] = bcsub($exact, $floored, $scale + 8);
            $allocatedSum = bcadd($allocatedSum, $floored, $scale);
        }

        $diff = bcsub(bcadd($total->amount, '0', $scale), $allocatedSum, $scale);
        if (bccomp($diff, '0', $scale) !== 0) {
            $keys = array_keys($remainders);
            usort($keys, static fn ($a, $b): int => bccomp($remainders[$b], $remainders[$a], $scale + 8));

            $isPositive = bccomp($diff, '0', $scale) > 0;
            $remainingUnits = abs((int) bcdiv($diff, $step, 0));

            for ($i = 0; $i < $remainingUnits; $i++) {
                $targetKey = $keys[$i % count($keys)];
                $allocations[$targetKey] = $isPositive
                    ? bcadd($allocations[$targetKey], $step, $scale)
                    : bcsub($allocations[$targetKey], $step, $scale);
            }
        }

        $result = [];
        foreach ($allocations as $key => $amt) {
            $result[$key] = new MoneyAmount($amt, $total->currency);
        }

        return $result;
    }

    private function normalizeZeroSign(string $value, int $scale): string
    {
        if (bccomp($value, '0', $scale) === 0) {
            return bcadd('0', '0', $scale);
        }

        return $value;
    }
}
