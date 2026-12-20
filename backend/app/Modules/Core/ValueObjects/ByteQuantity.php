<?php

declare(strict_types=1);

namespace App\Modules\Core\ValueObjects;

use InvalidArgumentException;

final readonly class ByteQuantity
{
    public const DECIMAL_GIGABYTE = 1_000_000_000;

    public const UINT32_MODULO = 4_294_967_296;

    public function __construct(public int $bytes)
    {
        if ($bytes < 0) {
            throw new InvalidArgumentException('ByteQuantity cannot be negative.');
        }
    }

    public static function fromDecimalGigabytes(int $gigabytes): self
    {
        if ($gigabytes < 0) {
            throw new InvalidArgumentException('Gigabytes cannot be negative.');
        }

        return new self($gigabytes * self::DECIMAL_GIGABYTE);
    }

    public function add(self $other): self
    {
        return new self($this->bytes + $other->bytes);
    }

    public function subtractClamped(self $other): self
    {
        return new self(max(0, $this->bytes - $other->bytes));
    }

    /**
     * Split 64-bit byte quantity into MikroTik 32-bit low octets and gigawords (A19).
     *
     * @return array{low_octets: int, gigawords: int}
     */
    public function splitForMikrotik64Bit(): array
    {
        return [
            'low_octets' => $this->bytes % self::UINT32_MODULO,
            'gigawords' => intdiv($this->bytes, self::UINT32_MODULO),
        ];
    }
}
