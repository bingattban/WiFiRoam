<?php

declare(strict_types=1);

namespace App\Modules\UsageAccounting\Services;

use InvalidArgumentException;

final class CounterNormalizer
{
    public const UINT32_MODULO = 4_294_967_296;

    /**
     * Normalize 32-bit octets + Gigawords for both upload (input) and download (output) into exact 64-bit integers (A19, A23).
     *
     * @return array{input_octets_64: int, output_octets_64: int, total_octets_64: int}
     */
    public function normalize(
        int $inputOctets,
        int $inputGigawords,
        int $outputOctets,
        int $outputGigawords,
    ): array {
        if ($inputOctets < 0 || $inputOctets >= self::UINT32_MODULO) {
            throw new InvalidArgumentException('Input octets must be within unsigned 32-bit range.');
        }

        if ($outputOctets < 0 || $outputOctets >= self::UINT32_MODULO) {
            throw new InvalidArgumentException('Output octets must be within unsigned 32-bit range.');
        }

        if ($inputGigawords < 0 || $outputGigawords < 0) {
            throw new InvalidArgumentException('Gigawords counters cannot be negative.');
        }

        // PHP integers are signed. Reject unrepresentable RADIUS counters before
        // multiplication/addition can silently become a floating-point value.
        if ($inputGigawords > intdiv(PHP_INT_MAX - $inputOctets, self::UINT32_MODULO)
            || $outputGigawords > intdiv(PHP_INT_MAX - $outputOctets, self::UINT32_MODULO)) {
            throw new InvalidArgumentException('Gigawords exceed the supported signed integer range.');
        }

        $in64 = ($inputGigawords * self::UINT32_MODULO) + $inputOctets;
        $out64 = ($outputGigawords * self::UINT32_MODULO) + $outputOctets;
        if ($in64 > PHP_INT_MAX - $out64) {
            throw new InvalidArgumentException('Aggregate accounting counters exceed the supported signed integer range.');
        }

        return [
            'input_octets_64' => $in64,
            'output_octets_64' => $out64,
            'total_octets_64' => $in64 + $out64,
        ];
    }

    /**
     * Compute non-negative integer delta against the verified session baseline.
     * Counter reset/regression is never treated as negative consumption.
     *
     * @return array{delta_bytes: int, anomaly_flag: ?string}
     */
    public function computeDelta(int $reportedTotalBytes, int $baselineAcceptedBytes): array
    {
        if ($reportedTotalBytes < $baselineAcceptedBytes) {
            return [
                'delta_bytes' => 0,
                'anomaly_flag' => 'ANOMALY_COUNTER_REGRESSION',
            ];
        }

        return [
            'delta_bytes' => $reportedTotalBytes - $baselineAcceptedBytes,
            'anomaly_flag' => null,
        ];
    }
}
