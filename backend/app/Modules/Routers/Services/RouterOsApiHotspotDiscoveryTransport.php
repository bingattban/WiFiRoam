<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use App\Modules\Routers\Contracts\HotspotDiscoveryTransportInterface;
use App\Modules\Routers\Contracts\RouterOsReadOnlyApiSession;
use DomainException;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Opt-in read-only discovery. Missing or ambiguous device evidence never qualifies
 * a profile. An operator must enroll the device identity and persistent directory
 * and enforce VPN-only egress before enabling this connector.
 */
final class RouterOsApiHotspotDiscoveryTransport implements HotspotDiscoveryTransportInterface
{
    public const TRANSPORT_MODE = 'ROUTEROS_READ_ONLY_API_SSL';

    public function __construct(
        private readonly RouterOsReadOnlyApiClient $client,
        private readonly RouterOsHotspotDiscoveryService $validator,
    ) {}

    public function discoverReadOnly(object $router, string $profileName, ?string $requestedStoragePath = null): array
    {
        if (config('wifi_roam.hotspot_management.discovery_enabled') !== true) {
            throw new DomainException('HOTSPOT_MANAGEMENT_DISABLED: Read-only discovery is disabled.');
        }

        $this->assertAdmittedRouter($router);
        $credential = $this->readEnrollment((int) $router->id);
        $ip = (string) $router->nas_vpn_ip;
        $path = $credential['profiles'][$profileName] ?? null;
        if ($credential['nas_identifier'] !== $router->nas_identifier
            || $credential['vpn_ip'] !== $ip
            || ! is_string($path)
            || $this->validator->validateRouterLocalStoragePath($path) !== $path
            || ($requestedStoragePath !== null && $requestedStoragePath !== $path)) {
            throw new DomainException('HOTSPOT_MANAGEMENT_SCOPE_DENIED: Device or profile enrollment does not match the request.');
        }

        $session = $this->client->connect($ip, $credential['certificate_sha256'], $credential['username'], $credential['password']);
        try {
            $first = $this->observeProfile($session, $profileName, $path);
            if ($first['identity'] !== $credential['identity']
                || $this->validator->evaluateVersionCompatibility($first['version'], (string) $router->routeros_generation)['status'] !== 'QUALIFIED') {
                throw new DomainException('HOTSPOT_MANAGEMENT_IDENTITY_MISMATCH: Device identity or generation is unqualified.');
            }

            // Read twice from the same verified device. Metadata alone cannot
            // detect same-size edits. Neither observation is a device-side lock.
            $files = $this->readCompleteInventory($session, $path);
            $second = $this->readCompleteInventory($session, $path);
            if ($files !== $second || $first !== $this->observeProfile($session, $profileName, $path)) {
                throw new DomainException('HOTSPOT_MANAGEMENT_DRIFT: Device inventory changed during discovery.');
            }
            $this->assertAdmittedRouter($router);

            return [
                'observed_router_identity' => $first['identity'],
                'observed_routeros_version' => $first['version'],
                'observed_storage_path' => $path,
                'local_auth_mode' => 'HOTSPOT_USERS',
                'enumeration_complete' => true,
                'observed_at_utc' => now('UTC')->toIso8601String(),
                'transport_mode' => self::TRANSPORT_MODE,
                'files' => $files,
            ];
        } finally {
            $session->close();
        }
    }

    private function assertAdmittedRouter(object $router): void
    {
        $ip = (string) $router->nas_vpn_ip;
        // Accept only enrolled IPv4 private management destinations; never
        // resolve hostnames or follow a device-supplied endpoint.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || preg_match('/^(?:10\.|172\.(?:1[6-9]|2[0-9]|3[01])\.|192\.168\.)/', $ip) !== 1
            || ! DB::table('routers')
                ->join('networks', 'networks.id', '=', 'routers.network_id')
                ->join('partners', 'partners.id', '=', 'routers.partner_id')
                ->join('vpn_tunnels', 'vpn_tunnels.router_id', '=', 'routers.id')
                ->where('routers.id', (int) $router->id)
                ->where('routers.nas_identifier', $router->nas_identifier)
                ->where('routers.nas_vpn_ip', $ip)
                ->where('routers.routeros_generation', $router->routeros_generation)
                ->where('routers.partner_id', (int) $router->partner_id)
                ->where('routers.network_id', (int) $router->network_id)
                ->whereColumn('networks.partner_id', 'routers.partner_id')
                ->where('routers.status', 'ACTIVE')
                ->where('networks.status', 'ACTIVE')
                ->where('partners.status', 'ACTIVE')
                ->where('vpn_tunnels.tunnel_subnet_ip', $ip)
                ->whereIn('vpn_tunnels.status', DeviceAvailabilityService::ADMITTED_TUNNEL_STATES)
                ->exists()) {
            throw new DomainException('HOTSPOT_MANAGEMENT_SCOPE_DENIED: No admitted private management tunnel for this router.');
        }
    }

    /** @return array{nas_identifier:string,vpn_ip:string,identity:string,username:string,password:string,certificate_sha256:string,profiles:array<array-key,mixed>} */
    private function readEnrollment(int $routerId): array
    {
        $configuredDir = (string) config('wifi_roam.hotspot_management.credential_dir', '');
        $dir = $configuredDir !== '' ? realpath($configuredDir) : false;
        $publicDir = realpath(public_path());
        $dirMode = $dir !== false && is_dir($dir) ? @fileperms($dir) : false;
        if ($dir === false || $dirMode === false || ($dirMode & 0027) !== 0
            || ($publicDir !== false && ($dir === $publicDir || str_starts_with($dir, $publicDir.'/')))) {
            throw new DomainException('HOTSPOT_MANAGEMENT_CONFIG_INVALID: Private enrollment directory is unavailable or unsafe.');
        }

        $file = $dir.'/'.$routerId.'.json';
        $before = @lstat($file);
        if ($before === false || ($before['mode'] & 0170000) !== 0100000 || ($before['mode'] & 0037) !== 0 || realpath($file) !== $file) {
            throw new DomainException('HOTSPOT_MANAGEMENT_CONFIG_INVALID: Private device enrollment is unavailable.');
        }
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            throw new DomainException('HOTSPOT_MANAGEMENT_CONFIG_INVALID: Unable to open enrollment.');
        }
        try {
            $opened = fstat($handle);
            if ($opened === false || $opened['dev'] !== $before['dev'] || $opened['ino'] !== $before['ino']
                || ($opened['mode'] & 0170000) !== 0100000 || ($opened['mode'] & 0037) !== 0) {
                throw new DomainException('HOTSPOT_MANAGEMENT_CONFIG_INVALID: Enrollment changed while opening.');
            }
            $raw = stream_get_contents($handle, 16385);
        } finally {
            fclose($handle);
        }
        if ($raw === false || strlen($raw) > 16384) {
            throw new DomainException('HOTSPOT_MANAGEMENT_CONFIG_INVALID: Unable to read bounded enrollment.');
        }
        try {
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException('HOTSPOT_MANAGEMENT_CONFIG_INVALID: Malformed device enrollment.');
        }
        if (! is_array($data)) {
            throw new DomainException('HOTSPOT_MANAGEMENT_CONFIG_INVALID: Malformed device enrollment.');
        }
        foreach (['nas_identifier', 'vpn_ip', 'identity', 'username', 'password', 'certificate_sha256'] as $key) {
            if (! is_string($data[$key] ?? null) || $data[$key] === '') {
                throw new DomainException('HOTSPOT_MANAGEMENT_CONFIG_INVALID: Enrollment identity fields are missing.');
            }
        }
        if (! is_array($data['profiles'] ?? null) || ! is_string($data['nas_identifier']) || ! is_string($data['vpn_ip'])
            || ! is_string($data['identity']) || ! is_string($data['username']) || ! is_string($data['password'])
            || ! is_string($data['certificate_sha256'])) {
            throw new DomainException('HOTSPOT_MANAGEMENT_CONFIG_INVALID: Enrollment profile mapping is missing.');
        }

        return [
            'nas_identifier' => $data['nas_identifier'],
            'vpn_ip' => $data['vpn_ip'],
            'identity' => $data['identity'],
            'username' => $data['username'],
            'password' => $data['password'],
            'certificate_sha256' => $data['certificate_sha256'],
            'profiles' => $data['profiles'],
        ];
    }

    /** @return array{identity:string,version:string} */
    private function observeProfile(RouterOsReadOnlyApiSession $session, string $name, string $path): array
    {
        $identityRows = $session->readRows('identity');
        $versionRows = $session->readRows('version');
        $identity = $identityRows[0]['name'] ?? '';
        $rawVersion = $versionRows[0]['version'] ?? '';
        if (count($identityRows) !== 1 || count($versionRows) !== 1 || $identity === ''
            || preg_match('/^(\d+\.\d+(?:\.\d+)?)(?: \((?:stable|long-term)\))?$/D', $rawVersion, $version) !== 1) {
            throw new DomainException('HOTSPOT_MANAGEMENT_READ_FAILED: Missing or unsupported observed identity/version.');
        }

        $matches = 0;
        foreach ($session->readRows('profiles') as $row) {
            $directory = $row['html-directory'] ?? '';
            $override = $row['html-directory-override'] ?? '';
            if (! isset($row['name'], $row['html-directory-override']) || $directory === ''
                || $this->validator->validateRouterLocalStoragePath($directory) !== $directory
                || ($override !== '' && $this->validator->validateRouterLocalStoragePath($override) !== $override)) {
                throw new DomainException('HOTSPOT_MANAGEMENT_READ_FAILED: Incomplete HotSpot profile listing.');
            }
            if ($row['name'] === $name) {
                $matches++;
                if ($directory !== $path || ($override !== '' && $override !== $path)
                    || ! in_array($row['use-radius'] ?? '', ['false', 'no'], true)) {
                    throw new DomainException('HOTSPOT_MANAGEMENT_PROFILE_UNQUALIFIED: Directory or local authentication is ambiguous.');
                }
            } else {
                foreach ([$directory, $override] as $other) {
                    $other = strtolower($other);
                    $target = strtolower($path);
                    if ($other !== '' && ($target === $other || str_starts_with($target, $other.'/') || str_starts_with($other, $target.'/'))) {
                        throw new DomainException('HOTSPOT_MANAGEMENT_PROFILE_UNQUALIFIED: Shared or overlapping profile directory.');
                    }
                }
            }
        }
        if ($matches !== 1) {
            throw new DomainException('HOTSPOT_MANAGEMENT_PROFILE_UNQUALIFIED: Unable to identify a unique enrolled profile.');
        }

        return ['identity' => $identity, 'version' => $version[1]];
    }

    /** @return list<array{path:string,content:string,sha256:string,size_bytes:int}> */
    private function readCompleteInventory(RouterOsReadOnlyApiSession $session, string $path): array
    {
        $metadata = [];
        $seen = [];
        $rootFound = false;
        $total = 0;
        foreach ($session->readRows('files') as $row) {
            $name = $row['name'] ?? '';
            $type = $row['type'] ?? '';
            if ($name === '' || $type === '') {
                throw new DomainException('HOTSPOT_MANAGEMENT_READ_FAILED: Incomplete file metadata.');
            }
            if ($name === $path) {
                if ($rootFound || $type !== 'directory') {
                    throw new DomainException('HOTSPOT_MANAGEMENT_READ_FAILED: Unconfirmed directory root.');
                }
                $rootFound = true;

                continue;
            }
            if (! str_starts_with($name, $path.'/')) {
                continue;
            }

            $relative = substr($name, strlen($path) + 1);
            if ($this->validator->validateRelativeHotspotFilePath($relative) !== $relative || isset($seen[strtolower($relative)])) {
                throw new DomainException('HOTSPOT_MANAGEMENT_READ_FAILED: Invalid or duplicate inventory path.');
            }
            $seen[strtolower($relative)] = true;
            if ($type === 'directory') {
                continue;
            }
            if ($type !== 'file' && ! str_ends_with($type, ' file')) {
                throw new DomainException('HOTSPOT_MANAGEMENT_READ_FAILED: Unknown file type.');
            }
            $size = $row['size'] ?? '';
            if (preg_match('/^(?:0|[1-9][0-9]{0,6})$/D', $size) !== 1
                || (int) $size > RouterOsHotspotDiscoveryService::MAX_SINGLE_FILE_BYTES) {
                throw new DomainException('HOTSPOT_MANAGEMENT_LIMIT_EXCEEDED: File size is unconfirmed or too large.');
            }
            $total += (int) $size;
            $metadata[$relative] = ['name' => $name, 'type' => $type, 'size' => $size];
            if ($total > RouterOsHotspotDiscoveryService::MAX_BASELINE_TOTAL_BYTES
                || count($metadata) > RouterOsHotspotDiscoveryService::MAX_BASELINE_FILES) {
                throw new DomainException('HOTSPOT_MANAGEMENT_LIMIT_EXCEEDED: Inventory exceeds snapshot limits.');
            }
        }
        if (! $rootFound || ! isset($metadata['login.html'])) {
            throw new DomainException('HOTSPOT_MANAGEMENT_READ_FAILED: Directory root or original login.html not observed.');
        }

        ksort($metadata, SORT_STRING);
        $files = [];
        foreach ($metadata as $relative => $meta) {
            $rows = $session->readRows('file_contents', $meta['name']);
            $row = $rows[0] ?? [];
            if (count($rows) !== 1 || ($row['name'] ?? null) !== $meta['name']
                || ($row['type'] ?? null) !== $meta['type'] || ($row['size'] ?? null) !== $meta['size']
                || ! isset($row['contents']) || strlen($row['contents']) !== (int) $meta['size']) {
                throw new DomainException('HOTSPOT_MANAGEMENT_READ_FAILED: File bytes missing, truncated, or changed.');
            }
            $files[] = [
                'path' => (string) $relative,
                'content' => $row['contents'],
                'sha256' => hash('sha256', $row['contents']),
                'size_bytes' => strlen($row['contents']),
            ];
        }

        return $files;
    }
}
