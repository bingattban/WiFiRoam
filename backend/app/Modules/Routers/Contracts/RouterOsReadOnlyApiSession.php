<?php

declare(strict_types=1);

namespace App\Modules\Routers\Contracts;

/**
 * Restricted API session, not a general-purpose RouterOS command executor.
 */
interface RouterOsReadOnlyApiSession
{
    /** @return list<array<string, string>> */
    public function readRows(string $resource, ?string $exactName = null): array;

    public function close(): void;
}
