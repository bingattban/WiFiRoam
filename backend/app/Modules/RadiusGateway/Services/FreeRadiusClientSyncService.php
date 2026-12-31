<?php

declare(strict_types=1);

namespace App\Modules\RadiusGateway\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Routers\Services\RouterAdmissionPolicy;
use App\Modules\Routers\Services\RouterOsConnectorService;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Atomically synchronizes per-NAS /32 FreeRADIUS clients from MariaDB into an isolated
 * runtime clients.d file (chmod 0600, outside Git), with rollback backup and zero secret logging.
 *
 * File 007 Remediation (Canonical Steps 15.1, 15.6, 15.8, 10.4–10.6, 23.4–23.5).
 */
final class FreeRadiusClientSyncService
{
    public const MANAGED_FILENAME = 'per-nas-clients.conf';

    public const BACKUP_FILENAME = 'per-nas-clients.conf.bak';

    public function __construct(
        private readonly RouterOsConnectorService $connector,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Synchronize all ACTIVE routers belonging to ACTIVE networks and ACTIVE partners into
     * `{clientsDir}/per-nas-clients.conf` with 0600 permissions, atomic rename, and rollback backup.
     *
     * @return array{
     *   synced_clients: int,
     *   excluded_inactive_or_revoked: int,
     *   target_file: string,
     *   backup_file: ?string,
     *   config_sha256: string,
     *   binary_validated: bool,
     *   changed: bool,
     *   runtime_verified: false
     * }
     */
    public function syncFromDatabase(
        ?string $clientsDir = null,
        ?string $backupDir = null,
        bool $validateWithBinary = false,
        ?int $actorUserId = null,
    ): array {
        $resolvedClientsDir = $clientsDir ?? (string) config('wifi_roam.radius.clients_d_dir', storage_path('app/freeradius/clients.d'));
        $resolvedBackupDir = $backupDir ?? (string) config('wifi_roam.radius.clients_backup_dir', storage_path('app/freeradius/backups'));

        return $this->reconcileFromDatabase($resolvedClientsDir, $resolvedBackupDir, $validateWithBinary, $actorUserId, false);
    }

    /**
     * Periodic reconciliation stages a desired generation in private storage.
     * Never points at the daemon's live include or its rollback directory.
     * No runtime approval is implied by a successful stage.
     *
     * @return array{synced_clients:int,excluded_inactive_or_revoked:int,target_file:string,backup_file:?string,config_sha256:string,binary_validated:bool,changed:bool,runtime_verified:false}
     */
    public function stageFromDatabase(?string $clientsDir = null, ?string $backupDir = null): array
    {
        $clientsDir ??= storage_path('app/freeradius/desired/clients.d');
        $backupDir ??= storage_path('app/freeradius/desired/backups');
        $livePaths = [
            (string) config('wifi_roam.radius.clients_d_dir', storage_path('app/freeradius/clients.d')),
            (string) config('wifi_roam.radius.clients_backup_dir', storage_path('app/freeradius/backups')),
        ];

        foreach ([$clientsDir, $backupDir] as $desiredPath) {
            $desired = $this->canonicalDirectory($desiredPath);
            foreach ($livePaths as $livePath) {
                $live = $this->canonicalDirectory($livePath);
                if ($desired === $live
                    || str_starts_with($desired, rtrim($live, '/').'/')
                    || str_starts_with($live, rtrim($desired, '/').'/')) {
                    throw new DomainException('FreeRADIUS desired staging directories must be isolated from the live clients and rollback trees.');
                }
            }
        }

        return $this->reconcileFromDatabase($clientsDir, $backupDir, false, null, true);
    }

    /**
     * @return array{synced_clients:int,excluded_inactive_or_revoked:int,target_file:string,backup_file:?string,config_sha256:string,binary_validated:bool,changed:bool,runtime_verified:false}
     */
    private function reconcileFromDatabase(string $resolvedClientsDir, string $resolvedBackupDir, bool $validateWithBinary, ?int $actorUserId, bool $desiredOnly): array
    {
        // The inventory read and publication share the same lock so an older concurrent
        // generation cannot publish after a later one solely because rendering took longer.
        $result = $this->withSyncLock($resolvedClientsDir, $resolvedBackupDir, function () use ($resolvedClientsDir, $resolvedBackupDir, $validateWithBinary): array {
            $rows = DB::table('routers')
                ->join('networks', 'routers.network_id', '=', 'networks.id')
                ->join('partners', 'routers.partner_id', '=', 'partners.id')
                ->leftJoin('vpn_tunnels', 'vpn_tunnels.router_id', '=', 'routers.id')
                ->select(
                    'routers.id',
                    'routers.nas_identifier',
                    'routers.nas_vpn_ip',
                    'routers.routeros_generation',
                    'routers.vpn_transport_type',
                    'routers.radius_secret_encrypted',
                    'routers.status as router_status',
                    'routers.partner_id as router_partner_id',
                    'networks.partner_id as network_partner_id',
                    'networks.status as network_status',
                    'partners.status as partner_status',
                    'vpn_tunnels.status as vpn_status',
                    'vpn_tunnels.tunnel_subnet_ip',
                )
                ->orderBy('routers.id')
                ->get();

            $normalizedRows = [];
            foreach ($rows as $row) {
                $admission = RouterAdmissionPolicy::evaluate(
                    routerStatus: (string) $row->router_status,
                    networkStatus: (string) $row->network_status,
                    partnerStatus: (string) $row->partner_status,
                    routerPartnerId: (int) $row->router_partner_id,
                    networkPartnerId: (int) $row->network_partner_id,
                    nasVpnIp: (string) $row->nas_vpn_ip,
                    routerosGeneration: (string) $row->routeros_generation,
                    vpnTransportType: (string) $row->vpn_transport_type,
                    tunnelStatus: $row->vpn_status !== null ? (string) $row->vpn_status : null,
                    tunnelSubnetIp: $row->tunnel_subnet_ip !== null ? (string) $row->tunnel_subnet_ip : null,
                );
                $isActive = $admission['admitted'];

                $secret = '';
                if ($isActive) {
                    try {
                        $secret = Crypt::decryptString((string) $row->radius_secret_encrypted);
                    } catch (\Throwable) {
                        // Never treat damaged ciphertext or plaintext fixtures as admitted secrets.
                        throw new DomainException("Failed to decrypt RADIUS secret for router #{$row->id}.");
                    }
                }

                $normalizedRows[] = [
                    'id' => (int) $row->id,
                    'nas_identifier' => (string) $row->nas_identifier,
                    'nas_vpn_ip' => (string) $row->nas_vpn_ip,
                    'routeros_generation' => (string) $row->routeros_generation,
                    'radius_secret' => $secret,
                    'active' => $isActive,
                ];
            }

            return $this->syncNormalizedRowsLocked($normalizedRows, $resolvedClientsDir, $resolvedBackupDir, $validateWithBinary);
        });

        // Healthy periodic no-op staging must not create an unbounded audit stream.
        if ($desiredOnly && ! $result['changed']) {
            return $result;
        }

        $this->audit->record(
            action: $desiredOnly ? 'radius.freeradius_desired_staged' : 'radius.freeradius_clients_synced',
            actorUserId: $actorUserId,
            targetType: 'freeradius_clients',
            targetId: self::MANAGED_FILENAME,
            reasonCode: $desiredOnly ? 'DESIRED_FILE_STAGED' : ($result['changed'] ? 'CLIENT_FILE_PUBLISHED' : 'CLIENT_FILE_UNCHANGED'),
            metadata: [
                'synced_clients' => $result['synced_clients'],
                'excluded_inactive_or_revoked' => $result['excluded_inactive_or_revoked'],
                'config_sha256' => $result['config_sha256'],
                'binary_validated' => $result['binary_validated'],
                'changed' => $result['changed'],
                'runtime_verified' => false,
                'desired_only' => $desiredOnly,
            ],
        );

        return $result;
    }

    /**
     * Render, validate, back up, and atomically swap per-NAS FreeRADIUS client stanzas.
     *
     * @param  iterable<int, array{
     *   id: int,
     *   nas_identifier: string,
     *   nas_vpn_ip: string,
     *   routeros_generation: string,
     *   radius_secret: string,
     *   active?: bool
     * }>  $rows
     * @return array{
     *   synced_clients: int,
     *   excluded_inactive_or_revoked: int,
     *   target_file: string,
     *   backup_file: ?string,
     *   config_sha256: string,
     *   binary_validated: bool,
     *   changed: bool,
     *   runtime_verified: false
     * }
     */
    public function syncNormalizedRows(
        iterable $rows,
        string $clientsDir,
        string $backupDir,
        bool $validateWithBinary = false,
    ): array {
        return $this->withSyncLock($clientsDir, $backupDir, fn (): array => $this->syncNormalizedRowsLocked($rows, $clientsDir, $backupDir, $validateWithBinary));
    }

    /**
     * @param  iterable<int, array{id:int,nas_identifier:string,nas_vpn_ip:string,routeros_generation:string,radius_secret:string,active?:bool}>  $rows
     * @return array{synced_clients:int,excluded_inactive_or_revoked:int,target_file:string,backup_file:?string,config_sha256:string,binary_validated:bool,changed:bool,runtime_verified:false}
     */
    private function syncNormalizedRowsLocked(iterable $rows, string $clientsDir, string $backupDir, bool $validateWithBinary): array
    {
        $rendered = $this->renderActiveClients($rows);
        $this->assertSafeRenderedConfig($rendered['content']);

        $this->ensureDirectory($clientsDir);
        $this->ensureDirectory($backupDir);

        $targetFile = rtrim($clientsDir, '/').'/'.self::MANAGED_FILENAME;
        $backupFile = rtrim($backupDir, '/').'/'.self::BACKUP_FILENAME;
        if (is_link($targetFile) || is_link($backupFile)) {
            throw new DomainException('Unsafe symbolic link in FreeRADIUS runtime files.');
        }
        $previous = null;
        $backupWritten = null;
        if (is_file($targetFile)) {
            $previous = @file_get_contents($targetFile);
            if ($previous === false) {
                throw new DomainException('Failed to read existing FreeRADIUS clients file.');
            }
            if (! hash_equals(hash('sha256', $previous), hash('sha256', $rendered['content']))) {
                $this->writePrivateAtomically($backupFile, $previous);
                $backupWritten = $backupFile;
            }
        }

        $changed = $previous === null || ! hash_equals(hash('sha256', $previous), hash('sha256', $rendered['content']));
        $binaryValidated = false;
        if ($validateWithBinary) {
            $binary = (string) config('wifi_roam.radius.freeradius_binary', 'freeradius');
            $configDir = rtrim((string) config('wifi_roam.radius.freeradius_config_dir', '/etc/raddb'), '/');
            // Require an explicit matching directory include in the live clients.conf.
            $mainClientsConfig = @file_get_contents($configDir.'/clients.conf');
            $actualDir = realpath($clientsDir);
            $matches = [];
            if (! is_string($mainClientsConfig) || $actualDir === false
                || preg_match_all('/^\s*\$INCLUDE\s+([^\s#]+)\/\s*$/m', $mainClientsConfig, $matches) === false
                || ! array_filter($matches[1], static fn (string $directory): bool => realpath($directory) === $actualDir)) {
                throw new DomainException('FreeRADIUS configuration must include the synchronized clients directory.');
            }

            // Stage candidate file in an isolated temp directory and run `freeradius -CX` BEFORE touching live targetFile.
            $stageRoot = rtrim(sys_get_temp_dir(), '/').'/wr-freeradius-stage-'.bin2hex(random_bytes(8));
            $stageClientsDir = $stageRoot.'/clients.d';
            $stageConfigDir = $stageRoot.'/raddb';
            try {
                if (! @mkdir($stageClientsDir, 0700, true) || ! @mkdir($stageConfigDir, 0700, true)) {
                    throw new DomainException('Failed to create FreeRADIUS staging directory.');
                }
                $this->writePrivateAtomically($stageClientsDir.'/per-nas-clients.conf', $rendered['content']);

                $entries = @scandir($configDir);
                if (is_array($entries)) {
                    foreach ($entries as $entry) {
                        if ($entry === '.' || $entry === '..' || $entry === 'clients.conf') {
                            continue;
                        }
                        @symlink($configDir.'/'.$entry, $stageConfigDir.'/'.$entry);
                    }
                }
                $stagedClientsConf = preg_replace_callback(
                    '/^(\s*\$INCLUDE\s+)([^\s#]+)(\/\s*)$/m',
                    static function (array $m) use ($actualDir, $stageClientsDir): string {
                        return realpath($m[2]) === $actualDir ? $m[1].$stageClientsDir.$m[3] : $m[0];
                    },
                    $mainClientsConfig,
                );
                $this->writePrivateAtomically(
                    $stageConfigDir.'/clients.conf',
                    is_string($stagedClientsConf) ? $stagedClientsConf : $mainClientsConfig,
                );

                $proc = new Process([$binary, '-CX', '-d', $stageConfigDir]);
                $proc->setTimeout(15.0);
                $proc->run();
                if (! $proc->isSuccessful()) {
                    throw new DomainException('FreeRADIUS syntax check failed.');
                }
                $binaryValidated = true;
            } catch (\Throwable) {
                // Live targetFile was never modified; never disclose shared secrets from parser output.
                throw new DomainException('FreeRADIUS config validation (-CX) failed; live clients snapshot untouched.');
            } finally {
                @unlink($stageClientsDir.'/per-nas-clients.conf');
                @rmdir($stageClientsDir);
                if (is_dir($stageConfigDir)) {
                    $stageEntries = @scandir($stageConfigDir);
                    if (is_array($stageEntries)) {
                        foreach ($stageEntries as $se) {
                            if ($se !== '.' && $se !== '..') {
                                @unlink($stageConfigDir.'/'.$se);
                            }
                        }
                    }
                    @rmdir($stageConfigDir);
                }
                @rmdir($stageRoot);
            }
        }

        if ($changed) {
            $this->writePrivateAtomically($targetFile, $rendered['content']);
        } else {
            // Even an unchanged file must not retain excessive permissions.
            if (! @chmod($targetFile, 0600)) {
                throw new DomainException('Failed to enforce private FreeRADIUS clients file permissions.');
            }
        }

        return [
            'synced_clients' => $rendered['active_count'],
            'excluded_inactive_or_revoked' => $rendered['excluded_count'],
            'target_file' => $targetFile,
            'backup_file' => $backupWritten,
            'config_sha256' => hash('sha256', $rendered['content']),
            'binary_validated' => $binaryValidated,
            'changed' => $changed,
            'runtime_verified' => false,
        ];
    }

    /**
     * Atomically restore the previous per-NAS clients snapshot from backups/per-nas-clients.conf.bak.
     *
     * @return array{restored: bool, target_file: string, config_sha256: string, runtime_verified: false}
     */
    public function rollback(
        ?string $clientsDir = null,
        ?string $backupDir = null,
        ?int $actorUserId = null,
    ): array {
        $resolvedClientsDir = $clientsDir ?? (string) config('wifi_roam.radius.clients_d_dir', storage_path('app/freeradius/clients.d'));
        $resolvedBackupDir = $backupDir ?? (string) config('wifi_roam.radius.clients_backup_dir', storage_path('app/freeradius/backups'));

        $restored = $this->withSyncLock($resolvedClientsDir, $resolvedBackupDir, function () use ($resolvedClientsDir, $resolvedBackupDir): array {
            $targetFile = rtrim($resolvedClientsDir, '/').'/'.self::MANAGED_FILENAME;
            $backupFile = rtrim($resolvedBackupDir, '/').'/'.self::BACKUP_FILENAME;

            if (is_link($targetFile) || is_link($backupFile)) {
                throw new DomainException('Unsafe symbolic link in FreeRADIUS runtime files.');
            }
            if (! is_file($backupFile)) {
                throw new DomainException('No FreeRADIUS clients rollback backup snapshot found.');
            }

            $backupContent = @file_get_contents($backupFile);
            if ($backupContent === false) {
                throw new DomainException('Failed to read FreeRADIUS clients rollback backup snapshot.');
            }
            $this->assertSafeRenderedConfig($backupContent);

            $this->ensureDirectory($resolvedClientsDir);
            $this->writePrivateAtomically($targetFile, $backupContent);

            return ['target_file' => $targetFile, 'config_sha256' => hash('sha256', $backupContent)];
        });
        $sha256 = $restored['config_sha256'];

        if (function_exists('app') && app()->bound(AuditLogger::class)) {
            $this->audit->record(
                action: 'radius.freeradius_clients_rolled_back',
                actorUserId: $actorUserId,
                targetType: 'freeradius_clients',
                targetId: self::MANAGED_FILENAME,
                reasonCode: 'CLIENT_FILE_ROLLBACK',
                metadata: [
                    'config_sha256' => $sha256,
                    'runtime_verified' => false,
                ],
            );
        }

        return [
            'restored' => true,
            'target_file' => $restored['target_file'],
            'config_sha256' => $sha256,
            'runtime_verified' => false,
        ];
    }

    /**
     * Render deterministic per-NAS /32 FreeRADIUS client stanzas for active routers only.
     *
     * @param  iterable<int, array{
     *   id: int,
     *   nas_identifier: string,
     *   nas_vpn_ip: string,
     *   routeros_generation: string,
     *   radius_secret: string,
     *   active?: bool
     * }>  $rows
     * @return array{content: string, active_count: int, excluded_count: int}
     */
    public function renderActiveClients(iterable $rows): array
    {
        $stanzas = [];
        $seenIps = [];
        $seenNasIds = [];
        $activeCount = 0;
        $excludedCount = 0;

        foreach ($rows as $row) {
            if (! ($row['active'] ?? false)) {
                $excludedCount++;

                continue;
            }

            $ip = trim((string) $row['nas_vpn_ip']);
            $nasId = trim((string) $row['nas_identifier']);
            $nasKey = strtolower($nasId);

            if (isset($seenIps[$ip])) {
                throw new DomainException("Duplicate active NAS VPN IP detected during FreeRADIUS sync: {$ip}");
            }
            if (isset($seenNasIds[$nasKey])) {
                throw new DomainException("Duplicate active NAS-Identifier detected during FreeRADIUS sync: {$nasId}");
            }

            $seenIps[$ip] = true;
            $seenNasIds[$nasKey] = true;

            $stanzas[$nasKey] = $this->connector->renderFreeRadiusClientStanza([
                'nas_identifier' => $nasId,
                'nas_vpn_ip' => $ip,
                'routeros_generation' => (string) $row['routeros_generation'],
                'radius_secret' => (string) $row['radius_secret'],
            ], includeSecret: true);
            $activeCount++;
        }

        ksort($stanzas, SORT_STRING);
        $header = implode("\n", [
            '# Wi-Fi Roam — Managed Per-NAS FreeRADIUS Clients (AUTO-GENERATED; DO NOT COMMIT TO GIT)',
            '# Every active router is bound 1:1 to its unique /32 VPN IP and per-router shared secret.',
            '# Inactive, suspended, and revoked routers are excluded automatically.',
        ]);

        $body = $stanzas === []
            ? "# (0 active NAS clients currently synchronized)\n"
            : implode("\n\n", $stanzas)."\n";

        return [
            'content' => $header."\n\n".$body,
            'active_count' => $activeCount,
            'excluded_count' => $excludedCount,
        ];
    }

    private function assertSafeRenderedConfig(string $content): void
    {
        if (str_contains($content, 'WIFI_ROAM_RADIUS_CLIENT_SECRET') || str_contains($content, 'WIFI_ROAM_WG_SUBNET')) {
            throw new DomainException('Managed per-NAS clients file must never reference shared-secret subnet environment variables.');
        }

        if (preg_match('/^\s*ipaddr\s*=\s*.*\/(?!32\b)\d+/m', $content) === 1) {
            throw new DomainException('Managed per-NAS clients file must bind strictly to /32 host addresses, never broad subnets.');
        }

        if (substr_count($content, '{') !== substr_count($content, '}')) {
            throw new DomainException('Rendered FreeRADIUS clients configuration has unbalanced braces.');
        }
    }

    /**
     * Write secrets only into owner-private files, then publish via same-directory rename.
     * Hidden staging files are ignored by FreeRADIUS clients.d includes.
     */
    private function writePrivateAtomically(string $target, string $content): void
    {
        $staging = dirname($target).'/.'.basename($target).'.tmp.'.bin2hex(random_bytes(8));
        $previousMask = umask(0077);
        try {
            $handle = @fopen($staging, 'xb');
        } finally {
            umask($previousMask);
        }
        if ($handle === false) {
            throw new DomainException('Failed to create private FreeRADIUS staging file.');
        }
        try {
            if (! @chmod($staging, 0600) || @fwrite($handle, $content) !== strlen($content) || ! @fflush($handle)) {
                throw new DomainException('Failed to write private FreeRADIUS staging file.');
            }
            fclose($handle);
            if (! @rename($staging, $target)) {
                throw new DomainException('Atomic FreeRADIUS clients file swap failed.');
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($staging)) {
                @unlink($staging);
            }
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withSyncLock(string $clientsDir, string $backupDir, callable $callback): mixed
    {
        $this->ensureDirectory($clientsDir);
        $this->ensureDirectory($backupDir);
        $clientsPath = realpath($clientsDir);
        $backupPath = realpath($backupDir);
        if ($clientsPath === false || $backupPath === false
            || $clientsPath === $backupPath || str_starts_with($backupPath, rtrim($clientsPath, '/').'/')) {
            throw new DomainException('FreeRADIUS backup directory must be separate from the clients include tree.');
        }
        // Use a private sidecar outside the FreeRADIUS include directory; never unlink
        // the lock file while another process might hold its inode.
        $lockPath = rtrim($backupDir, '/').'/.per-nas-clients.lock';
        if (is_link($lockPath)) {
            throw new DomainException('Unsafe FreeRADIUS synchronization lock path.');
        }
        $previousMask = umask(0077);
        try {
            $lock = @fopen($lockPath, 'c+b');
        } finally {
            umask($previousMask);
        }
        if ($lock === false) {
            throw new DomainException('Unable to acquire FreeRADIUS configuration publication lock.');
        }
        try {
            if (! @chmod($lockPath, 0600) || ! flock($lock, LOCK_EX | LOCK_NB)) {
                // Fail closed instead of blocking an application worker indefinitely.
                throw new DomainException('FreeRADIUS configuration synchronization already in progress or lock unavailable.');
            }

            return $callback();
        } finally {
            fclose($lock);
        }
    }

    /**
     * Resolve existing ancestors even when the final directory is absent.
     * Unlike mkdir, this does not alter live paths from the staging container.
     */
    private function canonicalDirectory(string $path): string
    {
        if (! str_starts_with($path, '/') || preg_match('~/(?:\.|\.\.)(?:/|$)~', $path) === 1) {
            throw new DomainException('FreeRADIUS reconciliation directories require an absolute, normalized path.');
        }

        $current = rtrim($path, '/') ?: '/';
        $suffix = [];
        while (($resolved = realpath($current)) === false) {
            if (is_link($current) || file_exists($current)) {
                throw new DomainException('FreeRADIUS reconciliation directory cannot be resolved safely.');
            }
            $suffix[] = basename($current);
            $parent = dirname($current);
            if ($parent === $current) {
                throw new DomainException('FreeRADIUS reconciliation directory cannot be resolved safely.');
            }
            $current = $parent;
        }
        if (! is_dir($resolved)) {
            throw new DomainException('FreeRADIUS reconciliation path must identify a directory.');
        }

        return (rtrim($resolved, '/').($suffix === [] ? '' : '/'.implode('/', array_reverse($suffix)))) ?: '/';
    }

    private function ensureDirectory(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new DomainException("Unable to create FreeRADIUS runtime directory: {$dir}");
        }
    }
}
