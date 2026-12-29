<?php

declare(strict_types=1);

namespace App\Modules\Core\ValueObjects;

use InvalidArgumentException;

final readonly class DurationSeconds
{
    public function __construct(public int $seconds)
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('DurationSeconds cannot be negative.');
        }
    }

    public function add(self $other): self
    {
        return new self($this->seconds + $other->seconds);
    }

    public function subtractClamped(self $other): self
    {
        return new self(max(0, $this->seconds - $other->seconds));
    }
}
