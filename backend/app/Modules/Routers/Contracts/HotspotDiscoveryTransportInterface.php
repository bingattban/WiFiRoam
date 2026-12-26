<?php

declare(strict_types=1);

namespace App\Modules\Routers\Contracts;

/**
 * Authorized read-only MikroTik RouterOS HotSpot discovery transport boundary (LP-01, LP-03).
 *
 * Implementations MUST be strictly read-only (never mutate router configuration or files).
 * Production deployments bind a real RouterOS API/REST/SFTP read-only transport over the
 * authorized management tunnel; labeled automated tests may bind a simulated read-only transport.
 */
interface HotspotDiscoveryTransportInterface
{
    /**
     * Perform authorized read-only discovery of a router's HotSpot profile, RouterOS version,
     * persistent storage directory, and complete original file listing + file contents.
     *
     * Returned array structure:
     * - observed_router_identity: non-empty string (e.g. RouterOS system identity / NAS identifier)
     * - observed_routeros_version: non-empty semver string (e.g. "7.16.2" or "6.49.17")
     * - observed_storage_path: router-local HotSpot directory (e.g. "flash/hotspot" or "hotspot")
     * - local_auth_mode: HOTSPOT_USERS | USER_MANAGER | LOCAL_RADIUS
     * - enumeration_complete: bool (must be true for baseline qualification)
     * - observed_at_utc: ISO-8601 UTC timestamp string
     * - transport_mode: string (e.g. "ROUTEROS_READ_ONLY_API", "LABELED_SIMULATED_TEST_TRANSPORT")
     * - files: list<array{path: string, content: string, sha256: string, size_bytes?: int}>
     *
     * @return array<string, mixed>
     */
    public function discoverReadOnly(
        object $router,
        string $profileName,
        ?string $requestedStoragePath = null,
    ): array;
}
