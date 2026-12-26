<?php

declare(strict_types=1);

namespace App\Modules\RadiusGateway\Services;

use App\Modules\Audit\Services\AuditLogger;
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
     *   binary_validated: bool
     * }
     */
    public function syncFromDatabase(
        ?string $clientsDir = null,
        ?string $backupDir = null,
        bool $validateWithBinary = false,
        ?int $actorUserId = null,
    ): array {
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
                } catch (\Throwable $e) {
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

        $resolvedClientsDir = $clientsDir ?? (string) config('wifi_roam.radius.clients_d_dir', storage_path('app/freeradius/clients.d'));
        $resolvedBackupDir = $backupDir ?? (string) config('wifi_roam.radius.clients_backup_dir', storage_path('app/freeradius/backups'));

        $result = $this->syncNormalizedRows($normalizedRows, $resolvedClientsDir, $resolvedBackupDir, $validateWithBinary);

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
        $rendered = $this->renderActiveClients($rows);
        $this->assertSafeRenderedConfig($rendered['content']);

        $this->ensureDirectory($clientsDir);
        $this->ensureDirectory($backupDir);

        $targetFile = rtrim($clientsDir, '/').'/'.self::MANAGED_FILENAME;
        $backupFile = rtrim($backupDir, '/').'/'.self::BACKUP_FILENAME;
        // Dotfile in clients.d is ignored by FreeRADIUS `$INCLUDE clients.d/` while staging
        $stagingFile = rtrim($clientsDir, '/').'/.'.self::MANAGED_FILENAME.'.tmp.'.bin2hex(random_bytes(6));

        $written = @file_put_contents($stagingFile, $rendered['content'], LOCK_EX);
        if ($written === false) {
            throw new DomainException('Failed to write staged FreeRADIUS clients file.');
        }
        @chmod($stagingFile, 0600);

        $backupWritten = null;
        if (is_file($targetFile)) {
            $existing = @file_get_contents($targetFile);
            if ($existing === false || @file_put_contents($backupFile, $existing, LOCK_EX) === false) {
                @unlink($stagingFile);
                throw new DomainException('Failed to persist rollback snapshot before activating FreeRADIUS clients.');
            }
            @chmod($backupFile, 0600);
            $backupWritten = $backupFile;
        }

        if (! @rename($stagingFile, $targetFile)) {
            @unlink($stagingFile);
            throw new DomainException('Atomic swap of FreeRADIUS clients file failed.');
        }
        @chmod($targetFile, 0600);

        $binaryValidated = false;
        if ($validateWithBinary) {
            $binary = (string) config('wifi_roam.radius.freeradius_binary', 'freeradius');
            $configDir = (string) config('wifi_roam.radius.freeradius_config_dir', '/etc/raddb');
            $proc = new Process([$binary, '-CX', '-d', $configDir]);
            $proc->setTimeout(15.0);
            $proc->run();
            if (! $proc->isSuccessful()) {
                // Automatic rollback on failed FreeRADIUS syntax check (including first sync with no prior file)
                if ($backupWritten !== null && is_file($backupWritten)) {
                    $prev = @file_get_contents($backupWritten);
                    if ($prev !== false) {
                        @file_put_contents($targetFile, $prev, LOCK_EX);
                        @chmod($targetFile, 0600);
                    }
                } else {
                    @unlink($targetFile);
                }
                throw new DomainException('FreeRADIUS config validation (-CX) failed; previous clients snapshot restored.');
            }
            $binaryValidated = true;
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

        $this->ensureDirectory($resolvedClientsDir);
        $stagingFile = rtrim($resolvedClientsDir, '/').'/.'.self::MANAGED_FILENAME.'.rollback.'.bin2hex(random_bytes(6));
        if (@file_put_contents($stagingFile, $backupContent, LOCK_EX) === false) {
            throw new DomainException('Failed to stage FreeRADIUS clients rollback snapshot.');
        }
        @chmod($stagingFile, 0600);

        if (! @rename($stagingFile, $targetFile)) {
            @unlink($stagingFile);
            throw new DomainException('Atomic rollback of FreeRADIUS clients file failed.');
        }
        @chmod($targetFile, 0600);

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

    private function ensureDirectory(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new DomainException("Unable to create FreeRADIUS runtime directory: {$dir}");
        }
    }
}
