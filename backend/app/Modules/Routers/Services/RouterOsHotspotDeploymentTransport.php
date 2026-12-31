<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use App\Modules\Routers\Contracts\HotspotDeploymentBackendInterface;
use App\Modules\Routers\Contracts\HotspotDeploymentTransportInterface;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use JsonException;

/**
 * Production opt-in HotSpot deployment transport (Step 012, LP-02..LP-07).
 *
 * Security invariants:
 * - Default OFF: requires BOTH deployment_enabled=true AND deployment_field_qualified=true.
 * - Separate least-privilege writer enrollment dir (0027/0037 perms, non-webroot, lstat/fstat TOCTOU check).
 * - Strict /32 10.250.0.0/16 VPN IP, RouterOS v6/v7 capability, pinned cert SHA-256, per-profile root path.
 * - Exclusive per-(router,profile) file lock before precondition check and first write (never under DB tx).
 * - Precondition mismatch aborts with zero mutations (precondition_failed=true).
 * - Independent read-back hashes actual bytes and distinguishes ABSENT from ERROR/unreachable.
 * - Never claims multi-file atomicity on RouterOS; never uses FTP/Telnet/arbitrary CLI.
 */
final class RouterOsHotspotDeploymentTransport implements HotspotDeploymentTransportInterface
{
    public const TRANSPORT_MODE = 'ROUTEROS_QUALIFIED_VPN_DEPLOYMENT';

    /** @var array<string, array{router_id:int,profile_name:string,storage_path:string,files:array<string,array{content:string,sha256:string}>}> */
    private array $stagedRefs = [];

    public function __construct(
        private readonly RouterOsHotspotDiscoveryService $validator,
        private readonly ?HotspotDeploymentBackendInterface $backend = null,
        private readonly ?bool $enabledOverride = null,
        private readonly ?bool $qualifiedOverride = null,
        private readonly ?string $credentialDirOverride = null,
        private readonly ?string $lockDirOverride = null,
    ) {}

    public function stageAssets(object $router, object $profile, array $stagedFiles): array
    {
        try {
            $ctx = $this->resolveAuthorizedContext($router, $profile);
            $validated = $this->validateTargetFiles($stagedFiles);
        } catch (DomainException $e) {
            return [
                'staged' => false,
                'stage_ref' => null,
                'staged_hashes' => [],
                'error' => $e->getMessage(),
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        }

        if ($this->backend === null) {
            return [
                'staged' => false,
                'stage_ref' => null,
                'staged_hashes' => [],
                'error' => 'HOTSPOT_DEPLOYMENT_BACKEND_UNQUALIFIED: No field-qualified RouterOS write backend bound.',
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        }

        $stageRef = 'wr-stage-'.bin2hex(random_bytes(12));
        $stagedHashes = [];
        $stagedMap = [];
        $writtenStagedPaths = [];
        foreach ($validated as $file) {
            $stagedPath = $ctx['storage_path'].'/.wr-stage-'.$stageRef.'/'.$file['relative_path'];
            $write = $this->backend->writeFile($ctx['enrollment'], $stagedPath, $file['content']);
            if (! $write['ok']) {
                $this->cleanupStagedPaths($ctx['enrollment'], $writtenStagedPaths);

                return [
                    'staged' => false,
                    'stage_ref' => null,
                    'staged_hashes' => [],
                    'error' => $write['error'] ?? 'HOTSPOT_DEPLOYMENT_STAGE_WRITE_FAILED',
                    'transport_mode' => self::TRANSPORT_MODE,
                ];
            }
            $writtenStagedPaths[] = $stagedPath;
            $readBack = $this->backend->readFile($ctx['enrollment'], $stagedPath);
            if ($readBack['status'] !== 'FOUND' || ! isset($readBack['content'])
                || ! hash_equals($file['sha256'], hash('sha256', $readBack['content']))) {
                $this->cleanupStagedPaths($ctx['enrollment'], $writtenStagedPaths);

                return [
                    'staged' => false,
                    'stage_ref' => null,
                    'staged_hashes' => [],
                    'error' => 'HOTSPOT_DEPLOYMENT_STAGE_VERIFY_MISMATCH',
                    'transport_mode' => self::TRANSPORT_MODE,
                ];
            }
            $stagedHashes[$file['relative_path']] = $file['sha256'];
            $stagedMap[$file['relative_path']] = ['content' => $file['content'], 'sha256' => $file['sha256']];
        }

        $this->stagedRefs[$stageRef] = [
            'router_id' => (int) $router->id,
            'profile_name' => (string) $profile->profile_name,
            'storage_path' => $ctx['storage_path'],
            'files' => $stagedMap,
        ];

        return [
            'staged' => true,
            'stage_ref' => $stageRef,
            'staged_hashes' => $stagedHashes,
            'error' => null,
            'transport_mode' => self::TRANSPORT_MODE,
        ];
    }

    public function activateStagedAssets(
        object $router,
        object $profile,
        string $stageRef,
        array $targetFiles,
        array $removeRelativePaths,
        array $expectedLiveHashes,
        array $expectedMissingPaths,
    ): array {
        try {
            $ctx = $this->resolveAuthorizedContext($router, $profile);
            $validatedTargets = $this->validateTargetFiles($targetFiles);
            $validatedRemovals = $this->validateRelativePathList($removeRelativePaths);
            $validatedMissing = $this->validateRelativePathList($expectedMissingPaths);
            foreach (array_keys($expectedLiveHashes) as $rel) {
                $this->validator->validateRelativeHotspotFilePath((string) $rel);
            }
        } catch (DomainException $e) {
            return [
                'activated' => false,
                'error' => $e->getMessage(),
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        }

        if ($this->backend === null) {
            return [
                'activated' => false,
                'error' => 'HOTSPOT_DEPLOYMENT_BACKEND_UNQUALIFIED: No field-qualified RouterOS write backend bound.',
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        }

        $staged = $this->stagedRefs[$stageRef] ?? null;
        if ($staged === null || $staged['router_id'] !== (int) $router->id || $staged['profile_name'] !== (string) $profile->profile_name) {
            return [
                'activated' => false,
                'error' => 'HOTSPOT_DEPLOYMENT_INVALID_STAGE_REF',
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        }

        return $this->withExclusiveLock((int) $router->id, (string) $profile->profile_name, function () use ($ctx, $validatedTargets, $validatedRemovals, $expectedLiveHashes, $validatedMissing, $stageRef): array {
            // 1. Strict precondition verification BEFORE any live write or delete
            foreach ($expectedLiveHashes as $rel => $expectedHash) {
                $live = $this->backend->readFile($ctx['enrollment'], $ctx['storage_path'].'/'.$rel);
                if ($live['status'] !== 'FOUND' || ! isset($live['content'])
                    || ! hash_equals((string) $expectedHash, hash('sha256', $live['content']))) {
                    return [
                        'activated' => false,
                        'precondition_failed' => true,
                        'error' => "HOTSPOT_DEPLOYMENT_PRECONDITION_FAILED: Live hash mismatch for {$rel}.",
                        'transport_mode' => self::TRANSPORT_MODE,
                    ];
                }
            }
            foreach ($validatedMissing as $rel) {
                $live = $this->backend->readFile($ctx['enrollment'], $ctx['storage_path'].'/'.$rel);
                if ($live['status'] !== 'ABSENT') {
                    return [
                        'activated' => false,
                        'precondition_failed' => true,
                        'error' => "HOTSPOT_DEPLOYMENT_PRECONDITION_FAILED: Expected missing path {$rel} is present or unreadable.",
                        'transport_mode' => self::TRANSPORT_MODE,
                    ];
                }
            }

            // 2. Write target assets sequentially (non-atomic on RouterOS; inverse retained by caller)
            foreach ($validatedTargets as $file) {
                $res = $this->backend->writeFile($ctx['enrollment'], $ctx['storage_path'].'/'.$file['relative_path'], $file['content']);
                if (! $res['ok']) {
                    return [
                        'activated' => false,
                        'error' => $res['error'] ?? "HOTSPOT_DEPLOYMENT_WRITE_FAILED: {$file['relative_path']}",
                        'transport_mode' => self::TRANSPORT_MODE,
                    ];
                }
            }

            // 3. Remove only explicitly listed paths
            foreach ($validatedRemovals as $rel) {
                $res = $this->backend->deleteFile($ctx['enrollment'], $ctx['storage_path'].'/'.$rel);
                if (! $res['ok']) {
                    return [
                        'activated' => false,
                        'error' => $res['error'] ?? "HOTSPOT_DEPLOYMENT_DELETE_FAILED: {$rel}",
                        'transport_mode' => self::TRANSPORT_MODE,
                    ];
                }
            }

            unset($this->stagedRefs[$stageRef]);

            return [
                'activated' => true,
                'error' => null,
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        });
    }

    public function readBackVerify(object $router, object $profile, array $expectedRelativePaths): array
    {
        $nowUtc = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        try {
            $ctx = $this->resolveAuthorizedContext($router, $profile);
            $paths = $this->validateRelativePathList($expectedRelativePaths);
        } catch (DomainException $e) {
            return [
                'reachable' => false,
                'observed_files' => [],
                'missing_paths' => [],
                'observed_at_utc' => $nowUtc,
                'error' => $e->getMessage(),
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        }

        if ($this->backend === null) {
            return [
                'reachable' => false,
                'observed_files' => [],
                'missing_paths' => [],
                'observed_at_utc' => $nowUtc,
                'error' => 'HOTSPOT_DEPLOYMENT_BACKEND_UNQUALIFIED',
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        }

        $observed = [];
        $missing = [];
        foreach ($paths as $rel) {
            $read = $this->backend->readFile($ctx['enrollment'], $ctx['storage_path'].'/'.$rel);
            if ($read['status'] === 'ERROR') {
                return [
                    'reachable' => false,
                    'observed_files' => [],
                    'missing_paths' => [],
                    'observed_at_utc' => $nowUtc,
                    'error' => $read['error'] ?? "HOTSPOT_DEPLOYMENT_READBACK_UNREACHABLE: {$rel}",
                    'transport_mode' => self::TRANSPORT_MODE,
                ];
            }
            if ($read['status'] === 'ABSENT') {
                $missing[] = $rel;

                continue;
            }
            $content = (string) ($read['content'] ?? '');
            $observed[$rel] = [
                'content' => $content,
                'sha256' => hash('sha256', $content),
            ];
        }

        return [
            'reachable' => true,
            'observed_files' => $observed,
            'missing_paths' => $missing,
            'observed_at_utc' => $nowUtc,
            'error' => null,
            'transport_mode' => self::TRANSPORT_MODE,
        ];
    }

    public function rollbackStagedOrRestore(object $router, object $profile, array $restoreFiles, array $removeRelativePaths): array
    {
        try {
            $ctx = $this->resolveAuthorizedContext($router, $profile);
            $validatedRestore = $this->validateTargetFiles($restoreFiles);
            $validatedRemovals = $this->validateRelativePathList($removeRelativePaths);
        } catch (DomainException $e) {
            return [
                'restored' => false,
                'error' => $e->getMessage(),
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        }

        if ($this->backend === null) {
            return [
                'restored' => false,
                'error' => 'HOTSPOT_DEPLOYMENT_BACKEND_UNQUALIFIED',
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        }

        return $this->withExclusiveLock((int) $router->id, (string) $profile->profile_name, function () use ($ctx, $validatedRestore, $validatedRemovals): array {
            foreach ($validatedRestore as $file) {
                $res = $this->backend->writeFile($ctx['enrollment'], $ctx['storage_path'].'/'.$file['relative_path'], $file['content']);
                if (! $res['ok']) {
                    return [
                        'restored' => false,
                        'error' => $res['error'] ?? "HOTSPOT_DEPLOYMENT_ROLLBACK_WRITE_FAILED: {$file['relative_path']}",
                        'transport_mode' => self::TRANSPORT_MODE,
                    ];
                }
            }
            foreach ($validatedRemovals as $rel) {
                $res = $this->backend->deleteFile($ctx['enrollment'], $ctx['storage_path'].'/'.$rel);
                if (! $res['ok']) {
                    return [
                        'restored' => false,
                        'error' => $res['error'] ?? "HOTSPOT_DEPLOYMENT_ROLLBACK_DELETE_FAILED: {$rel}",
                        'transport_mode' => self::TRANSPORT_MODE,
                    ];
                }
            }

            return [
                'restored' => true,
                'error' => null,
                'transport_mode' => self::TRANSPORT_MODE,
            ];
        });
    }

    /**
     * @return array{storage_path:string,enrollment:array{vpn_ip:string,certificate_sha256:string,username:string,password:string,identity:string}}
     */
    private function resolveAuthorizedContext(object $router, object $profile): array
    {
        $enabled = $this->enabledOverride ?? (function_exists('config') && config('wifi_roam.hotspot_management.deployment_enabled') === true);
        $qualified = $this->qualifiedOverride ?? (function_exists('config') && config('wifi_roam.hotspot_management.deployment_field_qualified') === true);
        if (! $enabled || ! $qualified) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_DISABLED: Live HotSpot deployment is disabled or not field-qualified.');
        }

        $ip = (string) ($router->nas_vpn_ip ?? '');
        if (! RouterAdmissionPolicy::isAssignableVpnIp($ip)
            || ! RouterAdmissionPolicy::supportsCapability((string) ($router->routeros_generation ?? ''), (string) ($router->vpn_transport_type ?? ''))) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_SCOPE_DENIED: Router VPN IP or generation/transport is not admitted.');
        }

        $storagePath = $this->validator->validateRouterLocalStoragePath((string) ($profile->persistent_storage_path ?? ''));
        $profileName = (string) ($profile->profile_name ?? '');
        $enrollment = $this->readWriterEnrollment((int) $router->id);

        $enrolledPath = $enrollment['profiles'][$profileName] ?? null;
        if ($enrollment['nas_identifier'] !== (string) ($router->nas_identifier ?? '')
            || $enrollment['vpn_ip'] !== $ip
            || ! is_string($enrolledPath)
            || $enrolledPath !== $storagePath) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_SCOPE_DENIED: Writer enrollment does not match router/profile/storage path.');
        }

        return [
            'storage_path' => $storagePath,
            'enrollment' => [
                'vpn_ip' => $enrollment['vpn_ip'],
                'certificate_sha256' => $enrollment['certificate_sha256'],
                'username' => $enrollment['username'],
                'password' => $enrollment['password'],
                'identity' => $enrollment['identity'],
            ],
        ];
    }

    /**
     * @return array{nas_identifier:string,vpn_ip:string,identity:string,username:string,password:string,certificate_sha256:string,profiles:array<array-key,mixed>}
     */
    private function readWriterEnrollment(int $routerId): array
    {
        $configuredDir = $this->credentialDirOverride ?? (function_exists('config') ? (string) config('wifi_roam.hotspot_management.deployment_credential_dir', '') : '');
        $dir = $configuredDir !== '' ? realpath($configuredDir) : false;
        $dirMode = $dir !== false && is_dir($dir) ? @fileperms($dir) : false;
        if ($dir === false || $dirMode === false || ($dirMode & 0027) !== 0) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_CONFIG_INVALID: Private writer credential directory is unavailable or unsafe.');
        }
        if (function_exists('public_path')) {
            $publicDir = realpath(public_path());
            if ($publicDir !== false && ($dir === $publicDir || str_starts_with($dir, $publicDir.'/'))) {
                throw new DomainException('HOTSPOT_DEPLOYMENT_CONFIG_INVALID: Writer credential directory cannot reside in webroot.');
            }
        }

        $file = $dir.'/'.$routerId.'.json';
        $before = @lstat($file);
        if ($before === false || ($before['mode'] & 0170000) !== 0100000 || ($before['mode'] & 0037) !== 0 || realpath($file) !== $file) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_CONFIG_INVALID: Private writer enrollment file is unavailable or unsafe.');
        }
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_CONFIG_INVALID: Unable to open writer enrollment.');
        }
        try {
            $opened = fstat($handle);
            if ($opened === false || $opened['dev'] !== $before['dev'] || $opened['ino'] !== $before['ino']
                || ($opened['mode'] & 0170000) !== 0100000 || ($opened['mode'] & 0037) !== 0) {
                throw new DomainException('HOTSPOT_DEPLOYMENT_CONFIG_INVALID: Writer enrollment changed while opening.');
            }
            $raw = stream_get_contents($handle, 16385);
        } finally {
            fclose($handle);
        }
        if ($raw === false || strlen($raw) > 16384) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_CONFIG_INVALID: Writer enrollment exceeds size bound.');
        }
        try {
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_CONFIG_INVALID: Malformed writer enrollment JSON.');
        }
        if (! is_array($data)) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_CONFIG_INVALID: Malformed writer enrollment.');
        }
        foreach (['nas_identifier', 'vpn_ip', 'identity', 'username', 'password', 'certificate_sha256'] as $key) {
            if (! is_string($data[$key] ?? null) || $data[$key] === '') {
                throw new DomainException('HOTSPOT_DEPLOYMENT_CONFIG_INVALID: Missing required writer enrollment field.');
            }
        }
        if (preg_match('/^[a-f0-9]{64}$/', $data['certificate_sha256']) !== 1) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_CONFIG_INVALID: Invalid pinned certificate SHA-256.');
        }
        if (! is_array($data['profiles'] ?? null)) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_CONFIG_INVALID: Missing writer profile mapping.');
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

    /**
     * @param  list<array<string, mixed>>  $files
     * @return list<array{relative_path:string,content:string,sha256:string}>
     */
    private function validateTargetFiles(array $files): array
    {
        if (count($files) > RouterOsHotspotDiscoveryService::MAX_BASELINE_FILES) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_LIMIT_EXCEEDED: File count exceeds bound.');
        }
        $total = 0;
        $seen = [];
        $out = [];
        foreach ($files as $file) {
            if (! is_string($file['relative_path'] ?? null) || ! is_string($file['content'] ?? null) || ! is_string($file['sha256'] ?? null)) {
                throw new DomainException('HOTSPOT_DEPLOYMENT_INVALID_FILE_PAYLOAD');
            }
            $rel = $this->validator->validateRelativeHotspotFilePath($file['relative_path']);
            $lower = strtolower($rel);
            if (isset($seen[$lower])) {
                throw new DomainException("HOTSPOT_DEPLOYMENT_DUPLICATE_PATH: {$rel}");
            }
            $seen[$lower] = true;
            $content = $file['content'];
            $size = strlen($content);
            if ($size > RouterOsHotspotDiscoveryService::MAX_SINGLE_FILE_BYTES) {
                throw new DomainException("HOTSPOT_DEPLOYMENT_LIMIT_EXCEEDED: {$rel} exceeds single file limit.");
            }
            $total += $size;
            if ($total > RouterOsHotspotDiscoveryService::MAX_BASELINE_TOTAL_BYTES) {
                throw new DomainException('HOTSPOT_DEPLOYMENT_LIMIT_EXCEEDED: Total payload exceeds bound.');
            }
            $computed = hash('sha256', $content);
            $declared = strtolower($file['sha256']);
            if ($declared === '' || ! hash_equals($computed, $declared)) {
                throw new DomainException("HOTSPOT_DEPLOYMENT_HASH_MISMATCH: Declared SHA-256 mismatch for {$rel}.");
            }
            $out[] = ['relative_path' => $rel, 'content' => $content, 'sha256' => $computed];
        }

        return $out;
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function validateRelativePathList(array $paths): array
    {
        $out = [];
        foreach ($paths as $p) {
            $out[] = $this->validator->validateRelativeHotspotFilePath((string) $p);
        }

        return array_values(array_unique($out));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    /**
     * Best-effort cleanup of partially staged router flash files on stage failure.
     *
     * @param  array<string, mixed>  $enrollment
     * @param  list<string>  $stagedPaths
     */
    private function cleanupStagedPaths(array $enrollment, array $stagedPaths): void
    {
        if ($this->backend === null) {
            return;
        }
        foreach (array_reverse($stagedPaths) as $path) {
            try {
                $this->backend->deleteFile($enrollment, $path);
            } catch (\Throwable) {
                // Best-effort cleanup; original staging error remains authoritative.
            }
        }
    }

    private function withExclusiveLock(int $routerId, string $profileName, callable $callback): mixed
    {
        $baseDir = $this->lockDirOverride
            ?? (function_exists('storage_path')
                ? storage_path('framework/locks/hotspot')
                : sys_get_temp_dir().'/wifi-roam-hotspot-locks');
        if (is_link($baseDir)) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_LOCK_UNSAFE_SYMLINK');
        }
        if (! is_dir($baseDir)) {
            @mkdir($baseDir, 0700, true);
        }
        @chmod($baseDir, 0700);
        if (function_exists('posix_geteuid') && @fileowner($baseDir) !== posix_geteuid()) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_LOCK_UNTRUSTED_OWNER');
        }
        $lockFile = $baseDir.'/'.hash('sha256', $routerId.':'.$profileName).'.lock';
        if (is_link($lockFile)) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_LOCK_UNSAFE_SYMLINK');
        }
        $fh = @fopen($lockFile, 'c+');
        if ($fh === false) {
            throw new DomainException('HOTSPOT_DEPLOYMENT_LOCK_FAILED');
        }
        $st = fstat($fh);
        if (! is_array($st) || ($st['mode'] & 0170000) !== 0100000
            || (function_exists('posix_geteuid') && $st['uid'] !== posix_geteuid())) {
            fclose($fh);
            throw new DomainException('HOTSPOT_DEPLOYMENT_LOCK_UNTRUSTED_OWNER');
        }
        @chmod($lockFile, 0600);
        try {
            if (! flock($fh, LOCK_EX)) {
                throw new DomainException('HOTSPOT_DEPLOYMENT_LOCK_FAILED');
            }

            return $callback();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
