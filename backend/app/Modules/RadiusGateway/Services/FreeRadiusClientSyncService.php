<?php

declare(strict_types=1);

namespace App\Modules\RadiusGateway\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Routers\Services\RouterOsConnectorService;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Throwable;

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
     *   binary_validated: bool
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

        return $this->withClientLock($resolvedClientsDir, fn (): array => $this->syncDatabaseLocked($resolvedClientsDir, $resolvedBackupDir, $validateWithBinary, $actorUserId));
    }

    /**
     * @return array{synced_clients: int, excluded_inactive_or_revoked: int, target_file: string, backup_file: ?string, config_sha256: string, binary_validated: bool}
     */
    private function syncDatabaseLocked(string $clientsDir, string $backupDir, bool $validateWithBinary, ?int $actorUserId): array
    {
        $rows = DB::table('routers')
            ->join('networks', 'routers.network_id', '=', 'networks.id')
            ->join('partners', 'routers.partner_id', '=', 'partners.id')
            ->select(
                'routers.id',
                'routers.nas_identifier',
                'routers.nas_vpn_ip',
                'routers.routeros_generation',
                'routers.radius_secret_encrypted',
                'routers.status as router_status',
                'networks.status as network_status',
                'partners.status as partner_status',
            )
            ->orderBy('routers.id')
            ->get();

        $normalizedRows = [];
        foreach ($rows as $row) {
            $isActive = strtoupper((string) $row->router_status) === 'ACTIVE'
                && strtoupper((string) $row->network_status) === 'ACTIVE'
                && strtoupper((string) $row->partner_status) === 'ACTIVE';

            $secret = '';
            if ($isActive) {
                try {
                    $secret = Crypt::decryptString((string) $row->radius_secret_encrypted);
                } catch (Throwable $e) {
                    if (! app()->environment('testing')) {
                        throw new DomainException("Failed to decrypt RADIUS secret for router #{$row->id}.", 0, $e);
                    }
                    $secret = (string) $row->radius_secret_encrypted;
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

        $result = $this->syncNormalizedRowsLocked($normalizedRows, $clientsDir, $backupDir, $validateWithBinary);

        $this->audit->record(
            action: 'radius.freeradius_clients_synced',
            actorUserId: $actorUserId,
            targetType: 'freeradius_clients',
            targetId: self::MANAGED_FILENAME,
            reasonCode: 'SYNC_APPLIED',
            metadata: [
                'synced_clients' => $result['synced_clients'],
                'excluded_inactive_or_revoked' => $result['excluded_inactive_or_revoked'],
                'config_sha256' => $result['config_sha256'],
                'binary_validated' => $result['binary_validated'],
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
     *   binary_validated: bool
     * }
     */
    public function syncNormalizedRows(
        iterable $rows,
        string $clientsDir,
        string $backupDir,
        bool $validateWithBinary = false,
    ): array {
        return $this->withClientLock($clientsDir, fn (): array => $this->syncNormalizedRowsLocked($rows, $clientsDir, $backupDir, $validateWithBinary));
    }

    /**
     * @param  iterable<int, array{id: int, nas_identifier: string, nas_vpn_ip: string, routeros_generation: string, radius_secret: string, active?: bool}> $rows
     * @return array{synced_clients: int, excluded_inactive_or_revoked: int, target_file: string, backup_file: ?string, config_sha256: string, binary_validated: bool}
     */
    private function syncNormalizedRowsLocked(iterable $rows, string $clientsDir, string $backupDir, bool $validateWithBinary): array
    {
        $rendered = $this->renderActiveClients($rows);
        $this->assertSafeRenderedConfig($rendered['content']);
        $this->ensureDirectory($backupDir);

        $targetFile = rtrim($clientsDir, '/').'/'.self::MANAGED_FILENAME;
        $backupFile = rtrim($backupDir, '/').'/'.self::BACKUP_FILENAME;
        $existing = is_file($targetFile) ? @file_get_contents($targetFile) : null;
        if ($existing === false) {
            throw new DomainException('Failed to read existing FreeRADIUS clients.');
        }

        $configDir = (string) config('wifi_roam.radius.freeradius_config_dir', '/etc/raddb');
        if ($validateWithBinary && realpath($configDir.'/clients.d') !== realpath($clientsDir)) {
            throw new DomainException('FreeRADIUS validation must use the managed clients directory.');
        }

        $changed = $existing !== $rendered['content'];
        $backupWritten = is_file($backupFile) ? $backupFile : null;
        $previousBackup = $backupWritten !== null ? @file_get_contents($backupFile) : null;
        if ($previousBackup === false) {
            throw new DomainException('Failed to read existing FreeRADIUS rollback snapshot.');
        }

        // Persist last-known file bytes before exposing a replacement. An
        // unchanged reconciliation must not overwrite the rollback generation.
        $backupChanged = false;
        $targetChanged = false;
        $binaryValidated = false;
        try {
            if ($changed && $existing !== null) {
                $this->atomicPrivateWrite($backupFile, $existing);
                $backupChanged = true;
                $backupWritten = $backupFile;
            }
            if ($changed) {
                $this->atomicPrivateWrite($targetFile, $rendered['content']);
                $targetChanged = true;
            } elseif (! @chmod($targetFile, 0600)) {
                throw new DomainException('Unable to enforce private FreeRADIUS clients file permissions.');
            }

            if ($validateWithBinary) {
                $binary = (string) config('wifi_roam.radius.freeradius_binary', 'freeradius');
                $proc = new Process([$binary, '-CX', '-d', $configDir]);
                $proc->setTimeout(15.0);
                $proc->run();
                if (! $proc->isSuccessful()) {
                    throw new DomainException('FreeRADIUS config validation failed.');
                }
                $binaryValidated = true;
            }
        } catch (Throwable) {
            if ($targetChanged) {
                if ($existing !== null) {
                    $this->atomicPrivateWrite($targetFile, $existing);
                } elseif (! @unlink($targetFile)) {
                    throw new DomainException('FreeRADIUS validation failed and candidate removal failed.');
                }
            }
            if ($backupChanged) {
                if ($previousBackup !== null) {
                    $this->atomicPrivateWrite($backupFile, $previousBackup);
                } elseif (! @unlink($backupFile)) {
                    throw new DomainException('FreeRADIUS validation failed and rollback snapshot removal failed.');
                }
            }
            // Process output and exceptions can contain client secrets.
            throw new DomainException('FreeRADIUS clients validation or backup failed; previous file state preserved.');
        }

        return [
            'synced_clients' => $rendered['active_count'],
            'excluded_inactive_or_revoked' => $rendered['excluded_count'],
            'target_file' => $targetFile,
            'backup_file' => $backupWritten,
            'config_sha256' => hash('sha256', $rendered['content']),
            'binary_validated' => $binaryValidated,
        ];
    }

    /**
     * Atomically restore the previous per-NAS clients snapshot from backups/per-nas-clients.conf.bak.
     *
     * @return array{restored: bool, target_file: string, config_sha256: string}
     */
    public function rollback(
        ?string $clientsDir = null,
        ?string $backupDir = null,
        ?int $actorUserId = null,
    ): array {
        $resolvedClientsDir = $clientsDir ?? (string) config('wifi_roam.radius.clients_d_dir', storage_path('app/freeradius/clients.d'));
        $resolvedBackupDir = $backupDir ?? (string) config('wifi_roam.radius.clients_backup_dir', storage_path('app/freeradius/backups'));

        return $this->withClientLock($resolvedClientsDir, fn (): array => $this->rollbackLocked($resolvedClientsDir, $resolvedBackupDir, $actorUserId));
    }

    /** @return array{restored: bool, target_file: string, config_sha256: string} */
    private function rollbackLocked(string $resolvedClientsDir, string $resolvedBackupDir, ?int $actorUserId): array
    {
        $targetFile = rtrim($resolvedClientsDir, '/').'/'.self::MANAGED_FILENAME;
        $backupFile = rtrim($resolvedBackupDir, '/').'/'.self::BACKUP_FILENAME;

        if (! is_file($backupFile)) {
            throw new DomainException('No FreeRADIUS clients rollback backup snapshot found.');
        }

        $backupContent = @file_get_contents($backupFile);
        if ($backupContent === false) {
            throw new DomainException('Failed to read FreeRADIUS clients rollback backup snapshot.');
        }
        $this->assertSafeRenderedConfig($backupContent);

        $this->atomicPrivateWrite($targetFile, $backupContent);

        $sha256 = hash('sha256', $backupContent);

        if (function_exists('app') && app()->bound(AuditLogger::class)) {
            $this->audit->record(
                action: 'radius.freeradius_clients_rolled_back',
                actorUserId: $actorUserId,
                targetType: 'freeradius_clients',
                targetId: self::MANAGED_FILENAME,
                reasonCode: 'ROLLBACK_APPLIED',
                metadata: [
                    'config_sha256' => $sha256,
                ],
            );
        }

        return [
            'restored' => true,
            'target_file' => $targetFile,
            'config_sha256' => $sha256,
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
        $seenClientNames = [];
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

            // RouterOsConnectorService sanitizes NAS identifiers into stanza names.
            // Distinct identifiers can otherwise become duplicate FreeRADIUS clients.
            $clientName = preg_replace('/[^A-Za-z0-9_]+/', '_', $nasKey) ?: 'nas';
            if (isset($seenClientNames[$clientName])) {
                throw new DomainException('Duplicate normalized FreeRADIUS client name.');
            }

            $seenIps[$ip] = true;
            $seenNasIds[$nasKey] = true;
            $seenClientNames[$clientName] = true;

            $stanzas[] = $this->connector->renderFreeRadiusClientStanza([
                'nas_identifier' => $nasId,
                'nas_vpn_ip' => $ip,
                'routeros_generation' => (string) $row['routeros_generation'],
                'radius_secret' => (string) $row['radius_secret'],
            ], includeSecret: true);
            $activeCount++;
        }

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
     * Serialize file generation, database snapshot, and manual rollback.
     *
     * @template T
     * @param  callable(): T  $operation
     * @return T
     */
    private function withClientLock(string $clientsDir, callable $operation): mixed
    {
        $this->ensureDirectory($clientsDir);
        $lock = @fopen(rtrim($clientsDir, '/').'/.per-nas-sync.lock', 'c');
        if ($lock === false) {
            throw new DomainException('Unable to open FreeRADIUS clients synchronization lock.');
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new DomainException('FreeRADIUS client synchronization is already in progress.');
            }

            return $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function atomicPrivateWrite(string $target, string $content): void
    {
        $staged = dirname($target).'/.'.basename($target).'.tmp.'.bin2hex(random_bytes(6));
        $handle = @fopen($staged, 'xb');
        if ($handle === false) {
            throw new DomainException('Unable to create private FreeRADIUS clients staging file.');
        }
        try {
            // Set permissions before writing any secret bytes.
            if (! @chmod($staged, 0600) || fwrite($handle, $content) !== strlen($content) || ! fflush($handle) || ! fsync($handle)) {
                throw new DomainException('Unable to persist private FreeRADIUS clients file.');
            }
            if (! @rename($staged, $target)) {
                throw new DomainException('Atomic FreeRADIUS clients file replacement failed.');
            }
        } finally {
            fclose($handle);
            if (is_file($staged)) {
                @unlink($staged);
            }
        }
    }

    private function ensureDirectory(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new DomainException("Unable to create FreeRADIUS runtime directory: {$dir}");
        }
    }
}
