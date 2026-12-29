<?php

declare(strict_types=1);

namespace App\Modules\Exports\Services;

use InvalidArgumentException;

/**
 * Phase 22.6: Zero-dependency ISO/IEC 18004 QR Code encoder (Byte mode, ECC Level M, Versions 1-6)
 * producing crisp scalable SVG for voucher card printing.
 */
final class QrCodeSvgGenerator
{
    /**
     * Version parameters for ECC Level M: [totalCodewords, dataCodewords, ecCodewordsPerBlock, numBlocks, alignmentCoords].
     *
     * @var array<int, array{0: int, 1: int, 2: int, 3: int, 4: list<int>}>
     */
    private const VERSION_SPEC_M = [
        1 => [26, 16, 10, 1, []],
        2 => [44, 28, 16, 1, [6, 18]],
        3 => [70, 44, 26, 1, [6, 22]],
        4 => [100, 64, 18, 2, [6, 26]],
        5 => [134, 86, 24, 2, [6, 30]],
        6 => [172, 108, 16, 4, [6, 34]],
    ];

    /**
     * Precomputed 15-bit format info for ECC Level M (00) + Mask 0 (000) -> 00000 XOR 101010000010010 = 101010000010010.
     */
    private const FORMAT_INFO_M_MASK0 = 0b101010000010010;

    /**
     * Generate a crisp SVG QR code for the given payload string (up to 106 bytes).
     */
    public function generateSvg(string $payload, int $moduleSize = 4, int $quietZone = 4): string
    {
        $matrix = $this->encodeMatrix($payload);
        $size = count($matrix);
        $svgSize = ($size + 2 * $quietZone) * $moduleSize;

        $paths = [];
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($matrix[$y][$x] === 1) {
                    $px = ($x + $quietZone) * $moduleSize;
                    $py = ($y + $quietZone) * $moduleSize;
                    $paths[] = "M{$px},{$py}h{$moduleSize}v{$moduleSize}h-{$moduleSize}z";
                }
            }
        }

        $d = implode('', $paths);

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$svgSize.' '.$svgSize.'" width="'.$svgSize.'" height="'.$svgSize.'" shape-rendering="crispEdges" role="img" aria-label="QR Code">'
            .'<rect width="100%" height="100%" fill="#ffffff"/>'
            .'<path d="'.$d.'" fill="#0f172a"/>'
            .'</svg>';
    }

    /**
     * @return array<int, array<int, int>>
     */
    public function encodeMatrix(string $payload): array
    {
        $bytes = array_values(unpack('C*', $payload) ?: []);
        $byteLen = count($bytes);

        $version = null;
        foreach (self::VERSION_SPEC_M as $v => $spec) {
            // Byte mode overhead: 4 bits mode + 8 bits length + 4 bits terminator = 16 bits (2 bytes)
            if ($byteLen + 2 <= $spec[1]) {
                $version = $v;
                break;
            }
        }

        if ($version === null) {
            throw new InvalidArgumentException('QR payload exceeds supported Version 6 ECC-M capacity (106 bytes).');
        }

        [$totalCw, $dataCw, $ecPerBlock, $numBlocks, $alignCoords] = self::VERSION_SPEC_M[$version];

        // 1. Build bit stream (Mode 0100 = Byte, 8-bit length, payload bytes, terminator, pad bytes)
        $bits = '0100'.str_pad(decbin($byteLen), 8, '0', STR_PAD_LEFT);
        foreach ($bytes as $b) {
            $bits .= str_pad(decbin($b), 8, '0', STR_PAD_LEFT);
        }

        $maxBits = $dataCw * 8;
        $bits .= str_repeat('0', min(4, $maxBits - strlen($bits)));
        while (strlen($bits) % 8 !== 0) {
            $bits .= '0';
        }

        $dataCodewords = [];
        for ($i = 0; $i < strlen($bits); $i += 8) {
            $dataCodewords[] = (int) bindec(substr($bits, $i, 8));
        }

        $padBytes = [0xEC, 0x11];
        $padIdx = 0;
        while (count($dataCodewords) < $dataCw) {
            $dataCodewords[] = $padBytes[$padIdx % 2];
            $padIdx++;
        }

        // 2. Split into blocks & compute Reed-Solomon ECC codewords
        $blockDataSize = intdiv($dataCw, $numBlocks);
        $dataBlocks = [];
        $ecBlocks = [];
        $offset = 0;
        for ($b = 0; $b < $numBlocks; $b++) {
            $block = array_slice($dataCodewords, $offset, $blockDataSize);
            $offset += $blockDataSize;
            $dataBlocks[] = $block;
            $ecBlocks[] = $this->reedSolomonEncode($block, $ecPerBlock);
        }

        // 3. Interleave data & EC codewords
        $finalCodewords = [];
        for ($i = 0; $i < $blockDataSize; $i++) {
            for ($b = 0; $b < $numBlocks; $b++) {
                $finalCodewords[] = $dataBlocks[$b][$i];
            }
        }
        for ($i = 0; $i < $ecPerBlock; $i++) {
            for ($b = 0; $b < $numBlocks; $b++) {
                $finalCodewords[] = $ecBlocks[$b][$i];
            }
        }

        $finalBits = '';
        foreach ($finalCodewords as $cw) {
            $finalBits .= str_pad(decbin($cw), 8, '0', STR_PAD_LEFT);
        }

        // 4. Construct QR matrix with function patterns
        $size = 17 + 4 * $version;
        /** @var array<int, array<int, int>> $matrix */
        $matrix = array_fill(0, $size, array_fill(0, $size, 0));
        /** @var array<int, array<int, bool>> $reserved */
        $reserved = array_fill(0, $size, array_fill(0, $size, false));

        $this->placeFinder($matrix, $reserved, 0, 0);
        $this->placeFinder($matrix, $reserved, $size - 7, 0);
        $this->placeFinder($matrix, $reserved, 0, $size - 7);

        // Timing patterns
        for ($i = 8; $i < $size - 8; $i++) {
            $val = ($i % 2 === 0) ? 1 : 0;
            $matrix[6][$i] = $val;
            $reserved[6][$i] = true;
            $matrix[$i][6] = $val;
            $reserved[$i][6] = true;
        }

        // Alignment patterns
        foreach ($alignCoords as $ay) {
            foreach ($alignCoords as $ax) {
                if ($reserved[$ay][$ax]) {
                    continue;
                }
                $this->placeAlignment($matrix, $reserved, $ax, $ay);
            }
        }

        // Dark module
        $matrix[4 * $version + 9][8] = 1;
        $reserved[4 * $version + 9][8] = true;

        // Reserve format info areas
        for ($i = 0; $i < 9; $i++) {
            $reserved[8][$i] = true;
            $reserved[$i][8] = true;
        }
        for ($i = 0; $i < 8; $i++) {
            $reserved[8][$size - 1 - $i] = true;
            $reserved[$size - 1 - $i][8] = true;
        }

        // 5. Place data bits (zigzag) + apply Mask 0 ((row + col) % 2 == 0)
        $bitIdx = 0;
        $bitLen = strlen($finalBits);
        $up = true;
        for ($col = $size - 1; $col > 0; $col -= 2) {
            if ($col === 6) {
                $col--;
            }
            for ($step = 0; $step < $size; $step++) {
                $row = $up ? ($size - 1 - $step) : $step;
                for ($cOffset = 0; $cOffset < 2; $cOffset++) {
                    $c = $col - $cOffset;
                    if ($reserved[$row][$c]) {
                        continue;
                    }
                    $bit = $bitIdx < $bitLen ? (int) $finalBits[$bitIdx] : 0;
                    $bitIdx++;
                    if (($row + $c) % 2 === 0) {
                        $bit ^= 1;
                    }
                    $matrix[$row][$c] = $bit;
                }
            }
            $up = ! $up;
        }

        // 6. Write format info (ECC M + Mask 0)
        $this->placeFormatInfo($matrix, self::FORMAT_INFO_M_MASK0);

        return $matrix;
    }

    /**
     * @param  array<int, array<int, int>>  $matrix
     * @param  array<int, array<int, bool>>  $reserved
     */
    private function placeFinder(array &$matrix, array &$reserved, int $x, int $y): void
    {
        $size = count($matrix);
        for ($dy = -1; $dy <= 7; $dy++) {
            for ($dx = -1; $dx <= 7; $dx++) {
                $px = $x + $dx;
                $py = $y + $dy;
                if ($px < 0 || $py < 0 || $px >= $size || $py >= $size) {
                    continue;
                }
                $inBorder = ($dx >= 0 && $dx <= 6 && $dy >= 0 && $dy <= 6);
                $dark = $inBorder && (
                    $dx === 0 || $dx === 6 || $dy === 0 || $dy === 6
                    || ($dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4)
                );
                $matrix[$py][$px] = $dark ? 1 : 0;
                $reserved[$py][$px] = true;
            }
        }
    }

    /**
     * @param  array<int, array<int, int>>  $matrix
     * @param  array<int, array<int, bool>>  $reserved
     */
    private function placeAlignment(array &$matrix, array &$reserved, int $cx, int $cy): void
    {
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $dark = max(abs($dx), abs($dy)) !== 1;
                $matrix[$cy + $dy][$cx + $dx] = $dark ? 1 : 0;
                $reserved[$cy + $dy][$cx + $dx] = true;
            }
        }
    }

    /**
     * @param  array<int, array<int, int>>  $matrix
     */
    private function placeFormatInfo(array &$matrix, int $format): void
    {
        $size = count($matrix);
        $bits = [];
        for ($i = 0; $i < 15; $i++) {
            $bits[$i] = ($format >> $i) & 1;
        }

        // First copy around top-left finder
        $coords1 = [
            [8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8],
            [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8],
        ];
        foreach ($coords1 as $idx => [$r, $c]) {
            $matrix[$r][$c] = $bits[14 - $idx];
        }

        // Second copy along bottom-left & top-right
        for ($i = 0; $i < 7; $i++) {
            $matrix[$size - 1 - $i][8] = $bits[$i];
        }
        for ($i = 0; $i < 8; $i++) {
            $matrix[8][$size - 8 + $i] = $bits[7 + $i];
        }
    }

    /**
     * Reed-Solomon over GF(256) with primitive polynomial 0x11D.
     *
     * @param  list<int>  $data
     * @return list<int>
     */
    private function reedSolomonEncode(array $data, int $ecCount): array
    {
        $gen = [1];
        for ($i = 0; $i < $ecCount; $i++) {
            $gen = $this->polyMul($gen, [1, $this->gfPow(2, $i)]);
        }

        $msg = array_merge($data, array_fill(0, $ecCount, 0));
        $dataLen = count($data);
        for ($i = 0; $i < $dataLen; $i++) {
            $coef = $msg[$i];
            if ($coef !== 0) {
                for ($j = 0; $j < count($gen); $j++) {
                    $msg[$i + $j] ^= $this->gfMul($gen[$j], $coef);
                }
            }
        }

        return array_slice($msg, $dataLen);
    }

    /**
     * @param  list<int>  $a
     * @param  list<int>  $b
     * @return list<int>
     */
    private function polyMul(array $a, array $b): array
    {
        $res = array_fill(0, count($a) + count($b) - 1, 0);
        foreach ($a as $i => $va) {
            foreach ($b as $j => $vb) {
                $res[$i + $j] ^= $this->gfMul($va, $vb);
            }
        }

        return $res;
    }

    private function gfMul(int $a, int $b): int
    {
        $p = 0;
        for ($i = 0; $i < 8; $i++) {
            if (($b & 1) !== 0) {
                $p ^= $a;
            }
            $hi = ($a & 0x80) !== 0;
            $a = ($a << 1) & 0xFF;
            if ($hi) {
                $a ^= 0x1D;
            }
            $b >>= 1;
        }

        return $p;
    }

    private function gfPow(int $base, int $exp): int
    {
        $result = 1;
        for ($i = 0; $i < $exp; $i++) {
            $result = $this->gfMul($result, $base);
        }

        return $result;
    }
}
