<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Support\SecretRedactor;
use App\Modules\Notifications\Services\NotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * ADR-013 Backup & Recovery Service.
 *
 * Enforces:
 * - Default 6h full backup schedule (4/day), configurable 1..24h
 * - Hard maximum retention cap of 20 verified full snapshots; oldest pruned ONLY AFTER replacement verified
 * - Asia/Aden weekday/date/time + UTC reference + English digits (0-9) filename convention
 * - Real AES-256-CBC (PBKDF2) encryption & post-write integrity verification
 * - Independent MariaDB binlog checkpoint shipping (<=15m target, excluded from 20 full-snapshot cap)
 * - Separate local vs external (Google Drive OAuth 2.0) verification states; local-only never reported as external success
 * - Disconnecting or changing Google Drive account NEVER deletes existing backups
 * - Router original baseline backups live in hotspot_login_page_backups and are protected from DB retention pruning
 */
final class BackupAndRecoveryService
{
    public const MAX_RETAINED_CAP = 20;

    public const MAX_BINLOG_INTERVAL_MINUTES = 15;

    public function __construct(
        private readonly GoogleDriveOAuthAdapter $googleDrive,
        private readonly AuditLogger $auditLogger,
        private readonly ?NotificationService $notifications = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getStatus(): array
    {
        $policy = $this->ensurePolicy();
        $connection = $this->ensureGoogleDriveConnection();

        $snapshots = DB::table('backup_snapshots')
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'snapshot_uuid' => (string) $row->snapshot_uuid,
                'scope' => (string) $row->scope,
                'filename' => (string) $row->filename,
                'local_status' => ! $row->is_retained && $row->pruned_at_utc !== null ? 'PRUNED' : (string) $row->local_status,
                'local_sha256' => $row->local_sha256 !== null ? (string) $row->local_sha256 : null,
                'local_verified_at_utc' => $row->local_verified_at_utc !== null ? (string) $row->local_verified_at_utc : null,
                'external_provider' => $row->external_provider !== null ? (string) $row->external_provider : null,
                'external_file_id' => $row->external_file_id !== null ? (string) $row->external_file_id : null,
                'external_status' => (string) $row->external_status,
                'external_verified_at_utc' => $row->external_verified_at_utc !== null ? (string) $row->external_verified_at_utc : null,
                'encryption_cipher' => (string) $row->encryption_cipher,
                'size_bytes' => (int) $row->size_bytes,
                'is_retained' => (bool) $row->is_retained,
                'pruned_at_utc' => $row->pruned_at_utc !== null ? (string) $row->pruned_at_utc : null,
                'trigger_source' => (string) $row->trigger_source,
                'failure_reason' => $row->failure_reason !== null ? (string) $row->failure_reason : null,
                'started_at_utc' => (string) $row->started_at_utc,
                'completed_at_utc' => $row->completed_at_utc !== null ? (string) $row->completed_at_utc : null,
            ])
            ->all();

        $binlogs = DB::table('backup_binlog_checkpoints')
            ->orderByDesc('id')
            ->limit(15)
            ->get()
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'checkpoint_uuid' => (string) $row->checkpoint_uuid,
                'binlog_file' => (string) $row->binlog_file,
                'binlog_position' => (int) $row->binlog_position,
                'gtid_position' => $row->gtid_position !== null ? (string) $row->gtid_position : null,
                'sha256' => (string) $row->sha256,
                'external_status' => (string) $row->external_status,
                'chain_valid' => (bool) $row->chain_valid,
                'shipped_at_utc' => (string) $row->shipped_at_utc,
            ])
            ->all();

        $drills = DB::table('backup_recovery_drills')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'drill_uuid' => (string) $row->drill_uuid,
                'backup_snapshot_id' => $row->backup_snapshot_id !== null ? (int) $row->backup_snapshot_id : null,
                'environment_type' => (string) $row->environment_type,
                // Historical drill rows were preflight checks, not proof of an isolated restore.
                'status' => $row->status === 'PASSED' ? 'UNVERIFIED_LEGACY' : (string) $row->status,
                'measured_rpo_seconds' => null,
                'measured_rto_seconds' => null,
                'reconciliation_passed' => false,
                'started_at_utc' => (string) $row->started_at_utc,
                'completed_at_utc' => $row->completed_at_utc !== null ? (string) $row->completed_at_utc : null,
            ])
            ->all();

        $retainedVerifiedCount = (int) DB::table('backup_snapshots')
            ->where('is_retained', true)
            ->where('scope', 'FULL_DATABASE')
            ->where('local_status', 'VERIFIED')
            ->count();

        $quotaUnknown = $connection->quota_available_bytes === null;

        return [
            'policy' => [
                'auto_enabled' => (bool) $policy->auto_enabled,
                'interval_hours' => (int) $policy->interval_hours,
                'max_retained_snapshots' => (int) $policy->max_retained_snapshots,
                'hard_max_retained_cap' => self::MAX_RETAINED_CAP,
                'naming_timezone' => (string) $policy->naming_timezone,
                'binlog_shipping_interval_minutes' => (int) $policy->binlog_shipping_interval_minutes,
                'encryption_cipher' => (string) $policy->encryption_cipher,
                'independent_key_ref' => $policy->independent_key_ref !== null ? (string) $policy->independent_key_ref : null,
                'rpo_target_minutes' => (int) $policy->rpo_target_minutes,
                'rto_target_minutes' => (int) $policy->rto_target_minutes,
            ],
            'google_drive' => [
                'provider' => 'google_drive',
                'oauth_app_configured' => $this->googleDrive->isConfigured(),
                'status' => (string) $connection->status,
                'account_email_masked' => $connection->account_email_masked !== null ? (string) $connection->account_email_masked : null,
                'folder_id' => $connection->folder_id !== null ? (string) $connection->folder_id : null,
                'quota_used_bytes' => $connection->quota_used_bytes !== null ? (int) $connection->quota_used_bytes : null,
                'quota_available_bytes' => $connection->quota_available_bytes !== null ? (int) $connection->quota_available_bytes : null,
                'quota_unknown' => $quotaUnknown,
                'quota_observed_at_utc' => $connection->quota_observed_at_utc !== null ? (string) $connection->quota_observed_at_utc : null,
                'last_error' => $connection->last_error !== null ? (string) $connection->last_error : null,
                'connected_at_utc' => $connection->connected_at_utc !== null ? (string) $connection->connected_at_utc : null,
                'disconnected_at_utc' => $connection->disconnected_at_utc !== null ? (string) $connection->disconnected_at_utc : null,
            ],
            'retained_verified_count' => $retainedVerifiedCount,
            'binlog_rpo_status' => $this->computeBinlogRpoStatus($binlogs, (int) $policy->rpo_target_minutes),
            'snapshots' => $snapshots,
            'binlog_checkpoints' => $binlogs,
            'recovery_drills' => $drills,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updatePolicy(array $input, User $actor): array
    {
        return Cache::lock('wifi-roam:backup-operation', 7200)->get(fn (): array => $this->updatePolicyLocked($input, $actor))
            ?: throw new RuntimeException('BACKUP_OPERATION_IN_PROGRESS');
    }

    private function updatePolicyLocked(array $input, User $actor): array
    {
        $policy = $this->ensurePolicy();

        $intervalHours = isset($input['interval_hours']) ? (int) $input['interval_hours'] : (int) $policy->interval_hours;
        if ($intervalHours < 1 || $intervalHours > 24) {
            throw new InvalidArgumentException('interval_hours must be between 1 and 24.');
        }

        $maxRetained = isset($input['max_retained_snapshots'])
            ? (int) $input['max_retained_snapshots']
            : (int) $policy->max_retained_snapshots;
        if ($maxRetained < 1 || $maxRetained > self::MAX_RETAINED_CAP) {
            throw new InvalidArgumentException('max_retained_snapshots must be between 1 and '.self::MAX_RETAINED_CAP.' per ADR-013.');
        }

        $binlogInterval = isset($input['binlog_shipping_interval_minutes'])
            ? (int) $input['binlog_shipping_interval_minutes']
            : (int) $policy->binlog_shipping_interval_minutes;
        if ($binlogInterval < 1 || $binlogInterval > self::MAX_BINLOG_INTERVAL_MINUTES) {
            throw new InvalidArgumentException('binlog_shipping_interval_minutes must be between 1 and '.self::MAX_BINLOG_INTERVAL_MINUTES.' to satisfy RPO <= 15m.');
        }

        $autoEnabled = array_key_exists('auto_enabled', $input) ? (bool) $input['auto_enabled'] : (bool) $policy->auto_enabled;
        $namingTz = isset($input['naming_timezone']) && is_string($input['naming_timezone']) && trim($input['naming_timezone']) !== ''
            ? trim($input['naming_timezone'])
            : (string) $policy->naming_timezone;

        DB::table('backup_policies')->where('id', $policy->id)->update([
            'auto_enabled' => $autoEnabled,
            'interval_hours' => $intervalHours,
            'max_retained_snapshots' => $maxRetained,
            'naming_timezone' => $namingTz,
            'binlog_shipping_interval_minutes' => $binlogInterval,
            'updated_by_user_id' => $actor->id,
            'updated_at' => now(),
        ]);

        $this->recordAudit('BACKUP_POLICY_UPDATED', $actor, 'backup_policy', (int) $policy->id, [
            'auto_enabled' => $autoEnabled,
            'interval_hours' => $intervalHours,
            'max_retained_snapshots' => $maxRetained,
            'binlog_shipping_interval_minutes' => $binlogInterval,
        ]);

        return $this->getStatus()['policy'];
    }

    /**
     * @return array<string, mixed>
     */
    public function initiateGoogleDriveOAuth(User $actor): array
    {
        return Cache::lock('wifi-roam:backup-operation', 7200)->get(fn (): array => $this->initiateGoogleDriveOAuthLocked($actor))
            ?: throw new RuntimeException('BACKUP_OPERATION_IN_PROGRESS');
    }

    private function initiateGoogleDriveOAuthLocked(User $actor): array
    {
        $connection = $this->ensureGoogleDriveConnection();
        $state = bin2hex(random_bytes(24));
        $authData = $this->googleDrive->buildAuthorizationUrl($state);

        DB::table('backup_provider_connections')->where('id', $connection->id)->update([
            'status' => $connection->status === 'CONNECTED' ? 'CONNECTED' : 'PENDING_OAUTH',
            'oauth_state_hash' => hash('sha256', $state),
            'oauth_state_expires_at_utc' => now()->addMinutes(15),
            'last_error' => null,
            'updated_at' => now(),
        ]);

        $this->recordAudit('BACKUP_GOOGLE_DRIVE_OAUTH_INITIATED', $actor, 'backup_provider_connection', (int) $connection->id, [
            'scope' => $authData['scope'],
        ]);

        return [
            'authorization_url' => $authData['authorization_url'],
            'state' => $state,
            'scope' => $authData['scope'],
            'expires_in_seconds' => 900,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function completeGoogleDriveOAuth(string $code, string $state, User $actor, ?string $folderId = null): array
    {
        return Cache::lock('wifi-roam:backup-operation', 7200)->get(fn (): array => $this->completeGoogleDriveOAuthLocked($code, $state, $actor, $folderId))
            ?: throw new RuntimeException('BACKUP_OPERATION_IN_PROGRESS');
    }

    private function completeGoogleDriveOAuthLocked(string $code, string $state, User $actor, ?string $folderId = null): array
    {
        $connection = $this->ensureGoogleDriveConnection();
        if (
            $connection->oauth_state_hash === null
            || ! hash_equals((string) $connection->oauth_state_hash, hash('sha256', $state))
            || $connection->oauth_state_expires_at_utc === null
            || CarbonImmutable::parse((string) $connection->oauth_state_expires_at_utc)->isPast()
        ) {
            throw new InvalidArgumentException('INVALID_OR_EXPIRED_OAUTH_STATE');
        }

        // Consume the one-time state before the network exchange.
        DB::table('backup_provider_connections')->where('id', $connection->id)->update([
            'oauth_state_hash' => null,
            'oauth_state_expires_at_utc' => null,
        ]);
        $tokens = $this->googleDrive->exchangeCode($code);
        $quota = $this->googleDrive->fetchQuotaAndAccount($tokens['access_token']);
        $maskedEmail = $quota !== null ? $this->googleDrive->maskEmail($quota['account_email']) : null;

        DB::table('backup_provider_connections')->where('id', $connection->id)->update([
            'status' => 'CONNECTED',
            'oauth_state_hash' => null,
            'oauth_state_expires_at_utc' => null,
            'account_email_masked' => $maskedEmail,
            'folder_id' => $folderId !== null && trim($folderId) !== '' ? trim($folderId) : null,
            'encrypted_access_token' => Crypt::encryptString($tokens['access_token']),
            'encrypted_refresh_token' => $tokens['refresh_token'] !== null ? Crypt::encryptString($tokens['refresh_token']) : null,
            'token_expires_at_utc' => now()->addSeconds($tokens['expires_in']),
            'quota_used_bytes' => $quota['used_bytes'] ?? null,
            'quota_available_bytes' => $quota['available_bytes'] ?? null,
            'quota_observed_at_utc' => $quota !== null ? now() : null,
            'last_error' => null,
            'connected_by_user_id' => $actor->id,
            'connected_at_utc' => now(),
            'disconnected_at_utc' => null,
            'updated_at' => now(),
        ]);

        $this->recordAudit('BACKUP_GOOGLE_DRIVE_CONNECTED', $actor, 'backup_provider_connection', (int) $connection->id, [
            'account_email_masked' => $maskedEmail,
            'quota_available_known' => ($quota['available_bytes'] ?? null) !== null,
        ]);

        return $this->getStatus()['google_drive'];
    }

    /**
     * Disconnect Google Drive without deleting any previously stored backups.
     *
     * @return array<string, mixed>
     */
    public function disconnectGoogleDrive(User $actor): array
    {
        return Cache::lock('wifi-roam:backup-operation', 7200)->get(fn (): array => $this->disconnectGoogleDriveLocked($actor))
            ?: throw new RuntimeException('BACKUP_OPERATION_IN_PROGRESS');
    }

    private function disconnectGoogleDriveLocked(User $actor): array
    {
        $connection = $this->ensureGoogleDriveConnection();

        if ($connection->encrypted_refresh_token !== null || $connection->encrypted_access_token !== null) {
            try {
                $plainToken = Crypt::decryptString((string) ($connection->encrypted_refresh_token ?? $connection->encrypted_access_token));
                $this->googleDrive->revokeToken($plainToken);
            } catch (\Throwable $e) {
                Log::warning('Google Drive remote token revoke failed during disconnect', [
                    'error' => SecretRedactor::redactText($e->getMessage()),
                ]);
            }
        }

        DB::table('backup_provider_connections')->where('id', $connection->id)->update([
            'status' => 'DISCONNECTED',
            'oauth_state_hash' => null,
            'oauth_state_expires_at_utc' => null,
            'encrypted_access_token' => null,
            'encrypted_refresh_token' => null,
            'token_expires_at_utc' => null,
            'quota_used_bytes' => null,
            'quota_available_bytes' => null,
            'quota_observed_at_utc' => null,
            'last_error' => null,
            'disconnected_at_utc' => now(),
            'updated_at' => now(),
        ]);

        $this->recordAudit('BACKUP_GOOGLE_DRIVE_DISCONNECTED', $actor, 'backup_provider_connection', (int) $connection->id, [
            'existing_backups_preserved' => true,
        ]);

        return $this->getStatus()['google_drive'];
    }

    /**
     * @return array<string, mixed>
     */
    public function refreshGoogleDriveQuota(User $actor): array
    {
        return Cache::lock('wifi-roam:backup-operation', 7200)->get(fn (): array => $this->refreshGoogleDriveQuotaLocked($actor))
            ?: throw new RuntimeException('BACKUP_OPERATION_IN_PROGRESS');
    }

    private function refreshGoogleDriveQuotaLocked(User $actor): array
    {
        $connection = $this->ensureGoogleDriveConnection();
        if ($connection->status !== 'CONNECTED') {
            return $this->getStatus()['google_drive'];
        }

        try {
            $accessToken = $this->getAccessToken($connection);
            $quota = $this->googleDrive->fetchQuotaAndAccount($accessToken);
        } catch (\Throwable) {
            $quota = null;
        }

        DB::table('backup_provider_connections')->where('id', $connection->id)->update([
            'quota_used_bytes' => $quota['used_bytes'] ?? null,
            'quota_available_bytes' => $quota['available_bytes'] ?? null,
            'quota_observed_at_utc' => $quota !== null ? now() : null,
            'last_error' => $quota === null ? 'QUOTA_UNAVAILABLE_FROM_PROVIDER' : null,
            'updated_at' => now(),
        ]);

        if ($quota === null) {
            $this->notifyBackupOperators(
                eventType: 'BACKUP_GOOGLE_DRIVE_AUTH_OR_QUOTA_ERROR',
                titleAr: 'تنبيه: تعذر التحقق من اتصال Google Drive للنسخ الاحتياطي',
                titleEn: 'Alert: Google Drive backup connection or OAuth token check failed',
                bodyAr: 'تعذر قراءة مساحة التخزين من Google Drive. يرجى التحقق من صلاحية ربط OAuth دون حذف النسخ السابقة.',
                bodyEn: 'Unable to fetch quota from Google Drive. Please verify OAuth token validity (existing backups remain untouched).',
                fallbackActor: $actor,
            );
        }

        $this->recordAudit('BACKUP_GOOGLE_DRIVE_QUOTA_CHECKED', $actor, 'backup_provider_connection', (int) $connection->id, [
            'quota_known' => ($quota['available_bytes'] ?? null) !== null,
        ]);

        return $this->getStatus()['google_drive'];
    }

    /**
     * Build ADR-013 backup filename: Asia/Aden weekday, date, time + UTC ref, English digits (0-9).
     */
    public function buildSnapshotFilename(?CarbonImmutable $nowUtc = null, string $timezone = 'Asia/Aden'): string
    {
        $utc = ($nowUtc ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');
        $local = $utc->setTimezone($timezone);

        $weekday = $local->format('l'); // English weekday (Monday..Sunday)
        $localDate = $local->format('Y-m-d');
        $localTime = $local->format('H-i-s');
        $tzSlug = str_replace('/', '-', $timezone);
        $utcRef = $utc->format('Ymd\THis\Z');

        return sprintf('WiFiRoam_DB_%s_%s_%s_%s__UTC-%s.sql.gz.enc', $weekday, $localDate, $localTime, $tzSlug, $utcRef);
    }

    /**
     * Create a real encrypted full database backup snapshot, verify local decryptability,
     * optionally upload & verify on Google Drive, and prune oldest excess ONLY AFTER verification.
     *
     * @return array<string, mixed>
     */
    public function createBackupSnapshot(
        User $actor,
        string $triggerSource = 'MANUAL',
        ?string $encryptionKeyOverride = null
    ): array {
        return Cache::lock('wifi-roam:backup-operation', 7200)->get(
            fn (): array => $this->createBackupSnapshotLocked($actor, $triggerSource, $encryptionKeyOverride)
        ) ?: throw new RuntimeException('BACKUP_OPERATION_IN_PROGRESS');
    }

    /** Run only when due, with the same exclusion as a manual snapshot. */
    public function runScheduledBackup(): string
    {
        $result = Cache::lock('wifi-roam:backup-operation', 7200)->get(function (): string {
            $policy = $this->ensurePolicy();
            if (! $policy->auto_enabled) {
                return 'DISABLED';
            }
            $latest = DB::table('backup_snapshots')->where('scope', 'FULL_DATABASE')
                ->where('local_status', 'VERIFIED')->max('completed_at_utc');
            if ($latest !== null && CarbonImmutable::parse((string) $latest, 'UTC')->addHours((int) $policy->interval_hours)->isFuture()) {
                return 'NOT_DUE';
            }
            // Bound failed-attempt frequency; do not hammer a failed disk or provider each minute.
            $attempt = DB::table('backup_snapshots')->where('trigger_source', 'SCHEDULED')->max('started_at_utc');
            if ($attempt !== null && CarbonImmutable::parse((string) $attempt, 'UTC')->addMinutes(15)->isFuture()) {
                return 'RETRY_NOT_DUE';
            }
            $snapshot = $this->createBackupSnapshotLocked(null, 'SCHEDULED');

            return $snapshot['external_status'] === 'FAILED' ? 'EXTERNAL_FAILED' : 'LOCAL_VERIFIED';
        });

        return is_string($result) ? $result : 'BUSY';
    }

    private function createBackupSnapshotLocked(
        ?User $actor,
        string $triggerSource,
        ?string $encryptionKeyOverride = null,
    ): array {
        $policy = $this->ensurePolicy();
        $connection = $this->ensureGoogleDriveConnection();
        $startedAt = CarbonImmutable::now('UTC');
        $snapshotUuid = (string) Str::uuid();
        $filename = str_replace('.sql.gz.enc', '_'.$snapshotUuid.'.sql.gz.enc', $this->buildSnapshotFilename($startedAt, (string) $policy->naming_timezone));

        $backupDir = (string) config('wifi_roam.backup_policy.local_backup_dir', storage_path('app/backups/db'));
        File::ensureDirectoryExists($backupDir, 0750, true);
        $localPath = rtrim($backupDir, '/').'/'.$filename;

        $snapshotId = DB::table('backup_snapshots')->insertGetId([
            'snapshot_uuid' => $snapshotUuid,
            'scope' => 'FULL_DATABASE',
            'filename' => $filename,
            'local_path' => $localPath,
            'local_status' => 'PENDING',
            'external_provider' => $connection->status === 'CONNECTED' ? 'google_drive' : null,
            'external_status' => $connection->status === 'CONNECTED' ? 'PENDING' : 'NOT_CONFIGURED',
            'encryption_cipher' => (string) $policy->encryption_cipher,
            'key_ref' => (string) ($policy->independent_key_ref ?? config('wifi_roam.backup_policy.encryption_key_ref', 'external-owner-vault:key-v1')),
            'size_bytes' => 0,
            'is_retained' => true,
            'trigger_source' => strtoupper($triggerSource) === 'SCHEDULED' ? 'SCHEDULED' : 'MANUAL',
            'initiated_by_user_id' => $actor?->id,
            'started_at_utc' => $startedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $requireCoordinates = (bool) config('wifi_roam.backup_policy.require_binlog_coordinates', false);
        $tmpSql = $localPath.'.tmp.sql';
        $tmpGz = $localPath.'.tmp.sql.gz';

        $previousUmask = umask(0077);
        try {
            $encKey = $this->resolveEncryptionKey($encryptionKeyOverride);
            $this->dumpDatabaseToFile($tmpSql, $requireCoordinates);
            @chmod($tmpSql, 0600);

            // Stream gzip compression in 64KB chunks to avoid loading large dumps into memory
            $srcFp = @fopen($tmpSql, 'rb');
            $gzFp = @gzopen($tmpGz, 'wb6');
            if ($srcFp === false || $gzFp === false) {
                if (is_resource($srcFp)) {
                    fclose($srcFp);
                }
                if (is_resource($gzFp)) {
                    gzclose($gzFp);
                }
                throw new RuntimeException('BACKUP_GZIP_COMPRESSION_FAILED');
            }
            try {
                while (! feof($srcFp)) {
                    $chunk = fread($srcFp, 65536);
                    if ($chunk === false || ($chunk !== '' && gzwrite($gzFp, $chunk) !== strlen($chunk))) {
                        throw new RuntimeException('BACKUP_GZIP_COMPRESSION_FAILED');
                    }
                }
            } finally {
                fclose($srcFp);
                gzclose($gzFp);
            }
            @chmod($tmpGz, 0600);

            $encryptProcess = new Process([
                'openssl', 'enc', '-aes-256-cbc', '-pbkdf2', '-iter', '600000', '-salt',
                '-in', $tmpGz,
                '-out', $localPath,
                '-pass', 'env:BACKUP_ENC_KEY',
            ]);
            $encryptProcess->setTimeout(120);
            $encryptProcess->run(null, ['BACKUP_ENC_KEY' => $encKey]);
            if (! $encryptProcess->isSuccessful() || ! is_file($localPath)) {
                throw new RuntimeException('BACKUP_ENCRYPTION_FAILED: '.trim($encryptProcess->getErrorOutput()));
            }
            @chmod($localPath, 0600);

            // Encrypt-then-MAC: compute domain-separated HMAC-SHA256 tag over ciphertext
            $hmacTag = $this->computeBackupHmac($localPath, $encKey);
            if (file_put_contents($localPath.'.hmac', $hmacTag.'  '.basename($localPath)."\n") === false) {
                throw new RuntimeException('BACKUP_HMAC_WRITE_FAILED');
            }
            @chmod($localPath.'.hmac', 0600);

            $localSha256 = hash_file('sha256', $localPath);
            $sizeBytes = (int) filesize($localPath);
            if ($localSha256 === false || $sizeBytes <= 0) {
                throw new RuntimeException('BACKUP_LOCAL_HASH_FAILED');
            }

            if (file_put_contents($localPath.'.sha256', $localSha256.'  '.basename($localPath)."\n") === false) {
                throw new RuntimeException('BACKUP_CHECKSUM_WRITE_FAILED');
            }
            @chmod($localPath.'.sha256', 0600);

            // Independent local decrypt + gzip integrity verification
            $snapshotCheckpoint = $this->inspectAuthenticatedSnapshot($localPath, $encKey);
            if ($requireCoordinates && $snapshotCheckpoint === null) {
                throw new RuntimeException('BACKUP_SNAPSHOT_COORDINATE_MISSING');
            }

            $localVerifiedAt = CarbonImmutable::now('UTC');
            $externalStatus = 'NOT_CONFIGURED';
            $externalFileId = null;
            $externalSha256 = null;
            $externalVerifiedAt = null;
            $externalRecoveryFiles = [];
            $externalCatalog = [];
            $externalScope = null;
            $accessToken = null;
            $failureReason = null;

            if ($connection->status === 'CONNECTED') {
                try {
                    $accessToken = $this->getAccessToken($connection);
                    $uploaded = $this->googleDrive->uploadEncryptedBackup(
                        $accessToken,
                        $localPath,
                        $filename,
                        $connection->folder_id !== null ? (string) $connection->folder_id : null
                    );
                    if ($uploaded['sha256'] === null) {
                        throw new RuntimeException('GOOGLE_DRIVE_CHECKSUM_MISSING');
                    }
                    if (! hash_equals($localSha256, $uploaded['sha256'])) {
                        throw new RuntimeException('GOOGLE_DRIVE_CHECKSUM_MISMATCH');
                    }
                    $externalRecoveryFiles['ciphertext'] = $uploaded['file_id'];
                    $externalCatalog['ciphertext'] = ['id' => $uploaded['file_id'], 'name' => $filename, 'sha256' => $localSha256];
                    foreach (['sha256', 'hmac'] as $suffix) {
                        $companionPath = $localPath.'.'.$suffix;
                        $companionDigest = hash_file('sha256', $companionPath);
                        if ($companionDigest === false) {
                            throw new RuntimeException('BACKUP_RECOVERY_COMPANION_UNREADABLE');
                        }
                        $companion = $this->googleDrive->uploadEncryptedBackup(
                            $accessToken,
                            $companionPath,
                            $filename.'.'.$suffix,
                            $connection->folder_id !== null ? (string) $connection->folder_id : null
                        );
                        $externalRecoveryFiles[$suffix] = $companion['file_id'];
                        $externalCatalog[$suffix] = ['id' => $companion['file_id'], 'name' => $filename.'.'.$suffix, 'sha256' => $companionDigest];
                        if ($companion['sha256'] === null || ! hash_equals($companionDigest, $companion['sha256'])) {
                            throw new RuntimeException('GOOGLE_DRIVE_RECOVERY_COMPANION_CHECKSUM_FAILED');
                        }
                    }
                    if (count(array_unique($externalRecoveryFiles)) !== 3) {
                        throw new RuntimeException('GOOGLE_DRIVE_RECOVERY_COMPANION_ID_CONFLICT');
                    }
                    try {
                        $externalScope = $this->scopeVerifiedCatalog($accessToken, $externalCatalog);
                    } catch (\Throwable) {
                        // A transport error during catalog lookup prevents retention, not checksum evidence.
                    }
                    $externalFileId = $uploaded['file_id'];
                    $externalSha256 = $uploaded['sha256'];
                    $externalStatus = 'VERIFIED';
                    $externalVerifiedAt = CarbonImmutable::now('UTC');
                } catch (\Throwable $e) {
                    // Local backup succeeded, external failed — NEVER report local-only as external success!
                    $externalStatus = 'FAILED';
                    $failureReason = substr(SecretRedactor::redactText($e->getMessage()), 0, 500);
                    $this->notifyBackupOperators(
                        eventType: 'BACKUP_EXTERNAL_UPLOAD_FAILED',
                        titleAr: 'تنبيه: فشل رفع النسخة الاحتياطية إلى Google Drive',
                        titleEn: 'Alert: External backup upload to Google Drive failed',
                        bodyAr: "تم حفظ النسخة المحلية ({$filename}) والتحقق منها، لكن تعذر رفعها إلى Google Drive. يرجى مراجعة الاتصال.",
                        bodyEn: "Local snapshot ({$filename}) was verified, but external upload to Google Drive failed. Please inspect the connection.",
                        fallbackActor: $actor,
                    );
                }
            }

            DB::table('backup_snapshots')->where('id', $snapshotId)->update([
                'local_sha256' => $localSha256,
                'local_status' => 'VERIFIED',
                'local_verified_at_utc' => $localVerifiedAt,
                'external_file_id' => $externalFileId,
                'external_scope_hash' => $externalScope,
                'external_catalog' => $externalScope !== null && $externalStatus === 'VERIFIED' ? json_encode($externalCatalog, JSON_THROW_ON_ERROR) : null,
                'external_sha256' => $externalSha256,
                'external_status' => $externalStatus,
                'external_verified_at_utc' => $externalVerifiedAt,
                'size_bytes' => $sizeBytes,
                'failure_reason' => $failureReason,
                'completed_at_utc' => CarbonImmutable::now('UTC'),
                'updated_at' => now(),
            ]);

            // Safe pruning: ONLY AFTER new replacement is verified
            $prunedCount = $this->pruneExcessSnapshots(
                (int) $policy->max_retained_snapshots
            );

            $remotePruned = 0;
            if ($externalStatus === 'VERIFIED' && $externalScope === null) {
                DB::table('backup_provider_connections')->where('id', $connection->id)->update([
                    'last_error' => 'GOOGLE_DRIVE_RETENTION_SCOPE_UNVERIFIED',
                ]);
            }
            if ($externalStatus === 'VERIFIED' && $externalScope !== null) {
                try {
                    $remotePruned = $this->pruneExternalSnapshots($accessToken, $externalScope, (int) $policy->max_retained_snapshots);
                    DB::table('backup_provider_connections')->where('id', $connection->id)->update(['last_error' => null]);
                } catch (\Throwable) {
                    // Retention failure must not misclassify a verified snapshot or trigger unsafe deletion.
                    DB::table('backup_provider_connections')->where('id', $connection->id)->update([
                        'last_error' => 'GOOGLE_DRIVE_RETENTION_UNVERIFIED',
                    ]);
                }
            }
            $this->writeHealthStatusMarker($filename, $localSha256, $externalStatus);

            $this->recordAudit('BACKUP_SNAPSHOT_CREATED', $actor, 'backup_snapshot', (int) $snapshotId, [
                'filename' => $filename,
                'local_status' => 'VERIFIED',
                'external_status' => $externalStatus,
                'size_bytes' => $sizeBytes,
                'pruned_old_count' => $prunedCount,
                'external_pruned_count' => $remotePruned,
                'external_recovery_file_ids' => $externalRecoveryFiles,
                'snapshot_binlog_checkpoint' => $snapshotCheckpoint,
            ]);
        } catch (\Throwable $e) {
            DB::table('backup_snapshots')->where('id', $snapshotId)->update([
                'local_status' => 'FAILED',
                'external_status' => $connection->status === 'CONNECTED' ? 'FAILED' : 'NOT_CONFIGURED',
                'failure_reason' => substr($e->getMessage(), 0, 500),
                'completed_at_utc' => CarbonImmutable::now('UTC'),
                'updated_at' => now(),
            ]);
            throw $e;
        } finally {
            @unlink($tmpSql);
            @unlink($tmpGz);
            umask($previousUmask);
        }

        $row = DB::table('backup_snapshots')->where('id', $snapshotId)->first();

        $publicRow = (array) $row;
        unset($publicRow['external_catalog'], $publicRow['external_scope_hash']);

        return [...$publicRow, 'snapshot_binlog_checkpoint' => $snapshotCheckpoint];
    }

    /**
     * Record & verify a MariaDB binary-log checkpoint (excluded from 20 full-snapshot retention cap).
     *
     * @return array<string, mixed>
     */
    public function shipBinlogCheckpoint(User $actor): array
    {
        $statusRow = DB::selectOne('SHOW MASTER STATUS');
        if ($statusRow === null || ! isset($statusRow->File, $statusRow->Position)) {
            throw new RuntimeException('MARIADB_BINLOG_NOT_ENABLED');
        }

        $binlogFile = (string) $statusRow->File;
        $binlogPosition = (int) $statusRow->Position;
        $gtidRow = DB::selectOne('SELECT @@global.gtid_current_pos AS gtid_pos');
        $gtidPosition = ($gtidRow !== null && isset($gtidRow->gtid_pos)) ? (string) $gtidRow->gtid_pos : null;

        $archiveDir = (string) config('wifi_roam.backup_policy.binlog_archive_dir', storage_path('app/backups/binlog'));
        File::ensureDirectoryExists($archiveDir, 0750, true);

        $checkpointUuid = (string) Str::uuid();
        $manifestPath = rtrim($archiveDir, '/').'/checkpoint_'.$checkpointUuid.'.json';
        $payload = json_encode([
            'checkpoint_uuid' => $checkpointUuid,
            'binlog_file' => $binlogFile,
            'binlog_position' => $binlogPosition,
            'gtid_position' => $gtidPosition,
            'captured_at_utc' => CarbonImmutable::now('UTC')->toIso8601String(),
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        file_put_contents($manifestPath, $payload);
        $sha256 = hash('sha256', $payload);

        $id = DB::table('backup_binlog_checkpoints')->insertGetId([
            'checkpoint_uuid' => $checkpointUuid,
            'binlog_file' => $binlogFile,
            'binlog_position' => $binlogPosition,
            'gtid_position' => $gtidPosition,
            'local_path' => $manifestPath,
            'sha256' => $sha256,
            'external_status' => 'LOCAL_ONLY',
            'chain_valid' => false,
            'shipped_at_utc' => CarbonImmutable::now('UTC'),
            'verified_at_utc' => CarbonImmutable::now('UTC'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->recordAudit('BACKUP_BINLOG_CHECKPOINT_RECORDED', $actor, 'backup_binlog_checkpoint', (int) $id, [
            'binlog_file' => $binlogFile,
            'binlog_position' => $binlogPosition,
        ]);

        return (array) DB::table('backup_binlog_checkpoints')->where('id', $id)->first();
    }

    /**
     * Verify local encrypted backup integrity (SHA-256 + AES-256-CBC decrypt + gzip header).
     *
     * @return array<string, mixed>
     */
    public function verifySnapshotIntegrity(int $snapshotId, User $actor, ?string $encryptionKeyOverride = null): array
    {
        $snapshot = DB::table('backup_snapshots')->where('id', $snapshotId)->first();
        if ($snapshot === null) {
            throw new InvalidArgumentException('BACKUP_SNAPSHOT_NOT_FOUND');
        }

        try {
            $localPath = (string) ($snapshot->local_path ?? '');
            if ($localPath === '' || ! is_file($localPath)) {
                throw new RuntimeException('BACKUP_LOCAL_FILE_MISSING');
            }

            $actualSha256 = hash_file('sha256', $localPath);
            if ($actualSha256 === false || ! hash_equals((string) $snapshot->local_sha256, $actualSha256)) {
                throw new RuntimeException('BACKUP_LOCAL_CHECKSUM_MISMATCH');
            }

            $shaPath = $localPath.'.sha256';
            if (! is_file($shaPath)) {
                throw new RuntimeException('BACKUP_CHECKSUM_SIDECAR_MISSING');
            }
            $sidecar = trim((string) file_get_contents($shaPath));
            if ($sidecar !== $actualSha256.'  '.basename($localPath)) {
                throw new RuntimeException('BACKUP_CHECKSUM_SIDECAR_MISMATCH');
            }

            $encKey = $this->resolveEncryptionKey($encryptionKeyOverride);
            // Existing snapshot-only backups retain integrity-verification support.
            // The authenticated coordinate, if present, is distinct from external chain proof.
            $snapshotCheckpoint = $this->inspectAuthenticatedSnapshot($localPath, $encKey);
        } catch (RuntimeException $e) {
            DB::table('backup_snapshots')->where('id', $snapshotId)->update([
                'local_status' => 'FAILED',
                'local_verified_at_utc' => null,
                'failure_reason' => substr($e->getMessage(), 0, 500),
                'updated_at' => now(),
            ]);
            $this->recordAudit('BACKUP_SNAPSHOT_VERIFICATION_FAILED', $actor, 'backup_snapshot', $snapshotId, [
                'reason' => $e->getMessage(),
            ]);
            throw $e;
        }

        DB::table('backup_snapshots')->where('id', $snapshotId)->update([
            'local_status' => 'VERIFIED',
            'local_verified_at_utc' => CarbonImmutable::now('UTC'),
            'updated_at' => now(),
        ]);

        $this->recordAudit('BACKUP_SNAPSHOT_VERIFIED', $actor, 'backup_snapshot', $snapshotId, [
            'local_sha256' => $actualSha256,
            'snapshot_binlog_checkpoint' => $snapshotCheckpoint,
        ]);

        return [
            'snapshot_id' => $snapshotId,
            'filename' => (string) $snapshot->filename,
            'sha256_verified' => true,
            'decrypt_and_gzip_verified' => true,
            'snapshot_binlog_checkpoint' => $snapshotCheckpoint,
            'local_sha256' => $actualSha256,
            'external_status' => (string) $snapshot->external_status,
        ];
    }

    /**
     * Verify recovery prerequisites only. Never run reconciliation against the live database
     * or infer recovery objectives from checkpoint/verification timestamps (A40 / 24.8).
     *
     * @return array<string, mixed>
     */
    public function runIsolatedRecoveryDrill(int $snapshotId, User $actor, ?string $encryptionKeyOverride = null): array
    {
        $startedAt = CarbonImmutable::now('UTC');
        $integrity = $this->verifySnapshotIntegrity($snapshotId, $actor, $encryptionKeyOverride);
        $drillUuid = (string) Str::uuid();
        $evidence = [
            'snapshot_integrity_verified' => true,
            'local_sha256' => $integrity['local_sha256'],
            'snapshot_binlog_checkpoint' => $integrity['snapshot_binlog_checkpoint'],
            'database_restored' => false,
            'binlogs_replayed' => false,
            'reason' => 'ISOLATED_RECOVERY_RUNNER_REQUIRED',
            'rpo_target_seconds' => 900,
            'rto_target_seconds' => 3600,
        ];
        $drillId = DB::table('backup_recovery_drills')->insertGetId([
            'drill_uuid' => $drillUuid,
            'backup_snapshot_id' => $snapshotId,
            'environment_type' => 'PREFLIGHT_ONLY',
            'status' => 'BLOCKED',
            'measured_rpo_seconds' => null,
            'measured_rto_seconds' => null,
            'reconciliation_passed' => false,
            'evidence_json' => json_encode($evidence, JSON_THROW_ON_ERROR),
            'executed_by_user_id' => $actor->id,
            'started_at_utc' => $startedAt,
            'completed_at_utc' => CarbonImmutable::now('UTC'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->recordAudit('BACKUP_RECOVERY_PREFLIGHT_BLOCKED', $actor, 'backup_recovery_drill', (int) $drillId, $evidence);

        return [
            'drill_id' => (int) $drillId,
            'drill_uuid' => $drillUuid,
            'status' => 'BLOCKED',
            'environment_type' => 'PREFLIGHT_ONLY',
            'measured_rpo_seconds' => null,
            'measured_rto_seconds' => null,
            'reconciliation_passed' => false,
            'evidence' => $evidence,
        ];
    }

    private function ensurePolicy(): object
    {
        $row = DB::table('backup_policies')->orderBy('id')->first();
        if ($row !== null) {
            return $row;
        }

        $id = DB::table('backup_policies')->insertGetId([
            'auto_enabled' => true,
            'interval_hours' => max(1, min(24, (int) config('wifi_roam.backup_policy.interval_hours', 6))),
            'max_retained_snapshots' => min(self::MAX_RETAINED_CAP, (int) config('wifi_roam.backup_policy.max_retained_copies', 20)),
            'naming_timezone' => (string) config('wifi_roam.backup_policy.naming_timezone', 'Asia/Aden'),
            'binlog_shipping_interval_minutes' => min(self::MAX_BINLOG_INTERVAL_MINUTES, (int) config('wifi_roam.backup_policy.binlog_shipping_interval_minutes', 15)),
            'encryption_cipher' => 'aes-256-cbc-pbkdf2',
            'independent_key_ref' => (string) config('wifi_roam.backup_policy.encryption_key_ref', 'external-owner-vault:key-v1'),
            'rpo_target_minutes' => 15,
            'rto_target_minutes' => 60,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (object) DB::table('backup_policies')->where('id', $id)->first();
    }

    private function ensureGoogleDriveConnection(): object
    {
        $row = DB::table('backup_provider_connections')->where('provider', 'google_drive')->first();
        if ($row !== null) {
            return $row;
        }

        $id = DB::table('backup_provider_connections')->insertGetId([
            'provider' => 'google_drive',
            'status' => 'DISCONNECTED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (object) DB::table('backup_provider_connections')->where('id', $id)->first();
    }

    private function resolveEncryptionKey(?string $override): string
    {
        if ($override !== null && trim($override) !== '') {
            return trim($override);
        }

        $keyFile = trim((string) config('wifi_roam.backup_policy.encryption_key_file', ''));
        if ($keyFile !== '' && is_file($keyFile) && is_readable($keyFile)) {
            $contents = trim((string) file_get_contents($keyFile));
            if ($contents !== '') {
                return $contents;
            }
        }

        $envKey = trim((string) config('wifi_roam.backup_policy.encryption_key', ''));
        if ($envKey !== '') {
            return $envKey;
        }

        // Derive isolated local fallback key in testing environments only; production MUST provide independent key file/env.
        if (app()->environment('testing')) {
            return hash('sha256', (string) config('app.key', 'wifi-roam-testing-backup-key'));
        }

        throw new RuntimeException('BACKUP_ENCRYPTION_KEY_NOT_CONFIGURED');
    }

    private function dumpDatabaseToFile(string $targetSqlPath, bool $requireCoordinates): void
    {
        $connName = (string) config('database.default', 'mysql');
        $cfg = (array) config("database.connections.{$connName}", []);
        $host = (string) ($cfg['host'] ?? '127.0.0.1');
        $port = (string) ($cfg['port'] ?? '3306');
        $database = (string) ($cfg['database'] ?? '');
        $username = (string) ($cfg['username'] ?? '');
        $password = (string) ($cfg['password'] ?? '');

        $dumpUsername = (string) config('wifi_roam.backup_policy.dump_username', '');
        $dumpPassword = (string) config('wifi_roam.backup_policy.dump_password', '');
        if ($dumpUsername !== '' || $dumpPassword !== '') {
            if ($dumpUsername === '' || $dumpPassword === '' || $dumpUsername === $username || strtolower($dumpUsername) === 'root') {
                throw new RuntimeException('BACKUP_DUMP_IDENTITY_INVALID');
            }
            $username = $dumpUsername;
            $password = $dumpPassword;
        } elseif ($requireCoordinates && ! app()->environment('testing')) {
            throw new RuntimeException('SCOPED_BACKUP_DUMP_IDENTITY_REQUIRED');
        }

        if ($database === '' || $username === '') {
            throw new RuntimeException('DATABASE_DUMP_CONFIG_INCOMPLETE');
        }

        $dumpBin = is_executable('/usr/bin/mariadb-dump') ? '/usr/bin/mariadb-dump' : 'mysqldump';
        $args = [
            $dumpBin,
            '--host='.$host,
            '--port='.$port,
            '--user='.$username,
            '--single-transaction',
            '--quick',
            '--skip-lock-tables',
            '--hex-blob',
            '--result-file='.$targetSqlPath,
        ];
        if ($requireCoordinates) {
            // Record the coordinate inside the consistent dump, not via a later query.
            array_push($args, '--routines', '--triggers', '--events', '--master-data=2');
        }
        $args[] = $database;
        $process = new Process($args);
        $process->setTimeout(180);
        $process->run(null, ['MYSQL_PWD' => $password]);

        if (! $process->isSuccessful() || ! is_file($targetSqlPath) || filesize($targetSqlPath) === 0) {
            throw new RuntimeException('MARIADB_DUMP_FAILED: '.trim($process->getErrorOutput()));
        }
    }

    private function computeBackupHmac(string $ciphertextPath, string $encKey): string
    {
        $macKey = hash('sha256', "wifi-roam:backup-hmac-v1\0".$encKey, true);
        $ctx = hash_init('sha256', HASH_HMAC, $macKey);
        $fp = @fopen($ciphertextPath, 'rb');
        if ($fp === false) {
            throw new RuntimeException('BACKUP_HMAC_READ_FAILED');
        }
        try {
            while (! feof($fp)) {
                $chunk = fread($fp, 65536);
                if ($chunk !== false && $chunk !== '') {
                    hash_update($ctx, $chunk);
                }
            }
        } finally {
            fclose($fp);
        }

        return hash_final($ctx);
    }

    /**
     * Verify the authenticated ciphertext and inspect the dump-embedded coordinate.
     * The coordinate describes the base snapshot, never a verified off-host chain.
     *
     * @return array{file: string, position: int}|null
     */
    private function inspectAuthenticatedSnapshot(string $encryptedPath, string $encKey): ?array
    {
        $hmacPath = $encryptedPath.'.hmac';
        $iterations = '600000';
        if (is_file($hmacPath)) {
            $expectedRaw = trim((string) file_get_contents($hmacPath));
            $expectedTag = strtolower((string) strtok($expectedRaw, " \t\r\n"));
            $actualTag = $this->computeBackupHmac($encryptedPath, $encKey);
            if ($expectedTag === '' || ! hash_equals($expectedTag, $actualTag)) {
                throw new RuntimeException('BACKUP_HMAC_VERIFICATION_FAILED');
            }
        } else {
            // Legacy unauthenticated archives require a separately authorized offline recovery procedure.
            throw new RuntimeException('BACKUP_HMAC_SIDECAR_MISSING');
        }

        $tmpGz = @tempnam(dirname($encryptedPath), '.verify-');
        if ($tmpGz === false) {
            throw new RuntimeException('BACKUP_VERIFY_TEMPFILE_FAILED');
        }
        try {
            if (! @chmod($tmpGz, 0600)) {
                throw new RuntimeException('BACKUP_VERIFY_TEMPFILE_PERMISSIONS_FAILED');
            }
            $decrypt = new Process([
                'openssl', 'enc', '-d', '-aes-256-cbc', '-pbkdf2', '-iter', $iterations,
                '-in', $encryptedPath,
                '-out', $tmpGz,
                '-pass', 'env:BACKUP_ENC_KEY',
            ]);
            $decrypt->setTimeout(120);
            $decrypt->run(null, ['BACKUP_ENC_KEY' => $encKey]);
            if (! $decrypt->isSuccessful() || ! is_file($tmpGz)) {
                throw new RuntimeException('BACKUP_DECRYPT_VERIFICATION_FAILED');
            }
            @chmod($tmpGz, 0600);

            $gzFp = @gzopen($tmpGz, 'rb');
            if ($gzFp === false) {
                throw new RuntimeException('BACKUP_GZIP_INTEGRITY_FAILED');
            }
            $checkpoint = null;
            $hasSql = false;
            $atLineStart = true;
            try {
                // Bound memory even when a dump contains enormous extended INSERT lines.
                while (! gzeof($gzFp)) {
                    $line = gzgets($gzFp, 65536);
                    if ($line === false) {
                        if (gzeof($gzFp)) {
                            break;
                        }
                        throw new RuntimeException('BACKUP_GZIP_INTEGRITY_FAILED');
                    }
                    $hasSql = $hasSql || trim($line) !== '';
                    if ($atLineStart && preg_match('/^-- CHANGE (?:MASTER TO MASTER_LOG_FILE|REPLICATION SOURCE TO SOURCE_LOG_FILE)\s*=/', $line) === 1) {
                        $pattern = "/^-- CHANGE (?:MASTER TO MASTER_LOG_FILE|REPLICATION SOURCE TO SOURCE_LOG_FILE)\s*=\s*'([A-Za-z0-9_.-]+\.[0-9]+)',\s*(?:MASTER_LOG_POS|SOURCE_LOG_POS)\s*=\s*([0-9]+);\s*$/D";
                        if ($checkpoint !== null || preg_match($pattern, $line, $matches) !== 1) {
                            throw new RuntimeException('BACKUP_SNAPSHOT_COORDINATE_INVALID');
                        }
                        $position = filter_var($matches[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 4]]);
                        if ($position === false) {
                            throw new RuntimeException('BACKUP_SNAPSHOT_COORDINATE_INVALID');
                        }
                        $checkpoint = ['file' => $matches[1], 'position' => $position];
                    }
                    $atLineStart = str_ends_with($line, "\n");
                }
            } finally {
                gzclose($gzFp);
            }
            if (! $hasSql) {
                throw new RuntimeException('BACKUP_DECRYPTED_SQL_EMPTY');
            }

            return $checkpoint;
        } finally {
            @unlink($tmpGz);
        }
    }

    private function getAccessToken(object $connection): string
    {
        if ($connection->encrypted_access_token !== null && $connection->token_expires_at_utc !== null
            && CarbonImmutable::parse((string) $connection->token_expires_at_utc, 'UTC')->isAfter(CarbonImmutable::now('UTC')->addMinutes(5))) {
            return Crypt::decryptString((string) $connection->encrypted_access_token);
        }
        if ($connection->encrypted_refresh_token === null) {
            throw new RuntimeException('GOOGLE_DRIVE_OAUTH_RECONNECT_REQUIRED');
        }
        $refreshed = $this->googleDrive->refreshAccessToken(Crypt::decryptString((string) $connection->encrypted_refresh_token));
        DB::table('backup_provider_connections')->where('id', $connection->id)->update([
            'encrypted_access_token' => Crypt::encryptString($refreshed['access_token']),
            'token_expires_at_utc' => now()->addSeconds($refreshed['expires_in']),
            'last_error' => null,
            'updated_at' => now(),
        ]);

        return $refreshed['access_token'];
    }

    /** Scope a complete triplet to the provider's stable user ID and actual parent folder. */
    private function scopeVerifiedCatalog(string $token, array $catalog): ?string
    {
        if (count($catalog) !== 3) {
            return null;
        }
        $account = $this->googleDrive->fetchQuotaAndAccount($token)['account_id'] ?? null;
        if (! is_string($account) || $account === '') {
            return null;
        }
        $parent = null;
        foreach ($catalog as $entry) {
            $file = $this->googleDrive->getOwnedFile($token, $entry['id']);
            if ($file === null || ($file['id'] ?? null) !== $entry['id']
                || ($file['name'] ?? null) !== $entry['name']
                || ($file['sha256Checksum'] ?? null) !== $entry['sha256']
                || ! is_array($file['parents'] ?? null) || count($file['parents']) !== 1
                || ! is_string($file['parents'][0]) || $file['parents'][0] === ''
                || ($parent !== null && $parent !== $file['parents'][0])) {
                return null;
            }
            $parent = $file['parents'][0];
        }

        return hash('sha256', json_encode([$account, $parent], JSON_THROW_ON_ERROR));
    }

    /** Never prune unknown legacy copies or copies belonging to a different account/folder. */
    private function pruneExternalSnapshots(string $token, string $scope, int $cap): int
    {
        $rows = DB::table('backup_snapshots')->where('scope', 'FULL_DATABASE')
            ->where('external_scope_hash', $scope)->where('external_status', 'VERIFIED')
            ->whereNull('external_pruned_at_utc')->orderByDesc('id')->get();
        if ($rows->count() <= $cap) {
            return 0;
        }
        // Re-read every replacement from the provider before deleting anything.
        foreach ($rows->take($cap) as $keep) {
            $catalog = json_decode((string) $keep->external_catalog, true, 512, JSON_THROW_ON_ERROR);
            if ($this->scopeVerifiedCatalog($token, $catalog) !== $scope) {
                throw new RuntimeException('GOOGLE_DRIVE_RETENTION_REPLACEMENT_UNVERIFIED');
            }
        }
        $pruned = 0;
        foreach ($rows->slice($cap) as $old) {
            $catalog = json_decode((string) $old->external_catalog, true, 512, JSON_THROW_ON_ERROR);
            if ($this->scopeVerifiedCatalog($token, $catalog) !== $scope) {
                throw new RuntimeException('GOOGLE_DRIVE_RETENTION_OLD_SCOPE_UNVERIFIED');
            }
            // Mark degraded before deletion so partial removal cannot remain reported as verified.
            DB::table('backup_snapshots')->where('id', $old->id)->update(['external_status' => 'DEGRADED']);
            foreach ($catalog as $entry) {
                if (! $this->googleDrive->deleteFile($token, $entry['id'])) {
                    throw new RuntimeException('GOOGLE_DRIVE_RETENTION_DELETE_FAILED');
                }
            }
            DB::table('backup_snapshots')->where('id', $old->id)->update([
                'external_status' => 'PRUNED',
                'external_pruned_at_utc' => now('UTC'),
                'updated_at' => now(),
            ]);
            $pruned++;
        }

        return $pruned;
    }

    private function pruneExcessSnapshots(int $maxRetained): int
    {
        $retained = DB::table('backup_snapshots')
            ->where('is_retained', true)
            ->where('scope', 'FULL_DATABASE')
            ->where('local_status', 'VERIFIED')
            ->orderByDesc('id')
            ->get();

        if ($retained->count() <= $maxRetained) {
            return 0;
        }

        $excess = $retained->slice($maxRetained);
        $pruned = 0;

        // The current catalog cannot prove provider/account ownership of older remote recovery material.
        // Preserve remote copies rather than deleting a potentially unrelated or last recoverable backup.
        foreach ($excess as $old) {
            if ($old->local_path !== null) {
                $oldPath = (string) $old->local_path;
                if (is_file($oldPath) && ! @unlink($oldPath)) {
                    continue;
                }
                @unlink($oldPath.'.sha256');
                @unlink($oldPath.'.hmac');
            }

            DB::table('backup_snapshots')->where('id', $old->id)->update([
                'is_retained' => false,
                'pruned_at_utc' => CarbonImmutable::now('UTC'),
                'updated_at' => now(),
            ]);
            $pruned++;
        }

        return $pruned;
    }

    private function writeHealthStatusMarker(string $filename, string $localSha256, string $externalStatus): void
    {
        $statusPath = (string) config('wifi_roam.backup_status_path', storage_path('app/backup_status.json'));
        File::ensureDirectoryExists(dirname($statusPath), 0750, true);

        $payload = [
            'status' => 'ok',
            'last_success_utc' => CarbonImmutable::now('UTC')->toIso8601String(),
            'filename' => $filename,
            'local_sha256' => $localSha256,
            'external_status' => $externalStatus,
        ];
        file_put_contents($statusPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordAudit(string $action, ?User $actor, string $targetType, int $targetId, array $metadata = []): void
    {
        $this->auditLogger->record(
            action: $action,
            actorUserId: $actor === null ? null : (int) $actor->id,
            actorRole: $actor === null ? 'system' : ($actor->roleSlugs()[0] ?? 'admin'),
            targetType: $targetType,
            targetId: (string) $targetId,
            metadata: $metadata,
        );
    }

    /**
     * Evaluate RPO binlog lag (>15m) and Google Drive OAuth token health, emitting proactive operator alerts.
     *
     * @return array<string, mixed>
     */
    public function evaluateRpoAndHealthAlerts(?User $actor = null): array
    {
        $status = $this->getStatus();
        $rpo = $status['binlog_rpo_status'];
        $alertsEmitted = [];

        if (($rpo['breach_detected'] ?? false) === true) {
            $age = (string) ($rpo['latest_age_minutes'] ?? 'unknown');
            $target = (string) ($rpo['target_minutes'] ?? self::MAX_BINLOG_INTERVAL_MINUTES);
            $this->notifyBackupOperators(
                eventType: 'BACKUP_BINLOG_RPO_BREACH',
                titleAr: 'تنبيه RPO: تأخر شحن سجلات MariaDB binlog عن 15 دقيقة',
                titleEn: 'RPO Alert: MariaDB binlog checkpoint exceeded 15-minute target',
                bodyAr: "آخر نقطة binlog عمرها {$age} دقيقة (الحد المستهدف {$target} دقيقة). يرجى فحص ship-mariadb-binlogs.sh.",
                bodyEn: "Latest binlog checkpoint age is {$age} minutes (target {$target} minutes). Please inspect ship-mariadb-binlogs.sh.",
                fallbackActor: $actor,
            );
            $alertsEmitted[] = 'BACKUP_BINLOG_RPO_BREACH';
        }

        $connection = $this->ensureGoogleDriveConnection();
        if ($connection->status === 'CONNECTED' && $connection->token_expires_at_utc !== null) {
            $expiresAt = CarbonImmutable::parse((string) $connection->token_expires_at_utc, 'UTC');
            if ($connection->encrypted_refresh_token === null && $expiresAt->lessThanOrEqualTo(CarbonImmutable::now('UTC')->addHours(24))) {
                $this->notifyBackupOperators(
                    eventType: 'BACKUP_GOOGLE_DRIVE_TOKEN_EXPIRING',
                    titleAr: 'تنبيه: قرب انتهاء صلاحية ربط Google Drive للنسخ الاحتياطي',
                    titleEn: 'Alert: Google Drive OAuth backup token is expiring soon',
                    bodyAr: 'ستنتهي صلاحية توكن Google Drive خلال أقل من 24 ساعة. يرجى تجديد الربط لضمان استمرار النسخ الخارجي.',
                    bodyEn: 'Google Drive OAuth token expires within 24 hours. Please refresh or reconnect to maintain external backups.',
                    fallbackActor: $actor,
                );
                $alertsEmitted[] = 'BACKUP_GOOGLE_DRIVE_TOKEN_EXPIRING';
            }
        }

        return [
            'binlog_rpo_status' => $rpo,
            'alerts_emitted' => $alertsEmitted,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $binlogs
     * @return array<string, mixed>
     */
    private function computeBinlogRpoStatus(array $binlogs, int $targetMinutes): array
    {
        if ($binlogs === []) {
            return [
                'target_minutes' => $targetMinutes,
                'latest_age_minutes' => null,
                'breach_detected' => false,
                'state' => 'NO_CHECKPOINTS_YET',
            ];
        }

        // A locally captured coordinate does not establish an independently recoverable binlog.
        $verified = array_values(array_filter($binlogs, static fn (array $row): bool => $row['external_status'] === 'VERIFIED' && $row['chain_valid']));
        if ($verified === []) {
            return [
                'target_minutes' => $targetMinutes,
                'latest_age_minutes' => null,
                'breach_detected' => false,
                'state' => 'OFF_HOST_CHAIN_UNVERIFIED',
            ];
        }

        $latestShipped = (string) ($verified[0]['shipped_at_utc'] ?? '');
        if ($latestShipped === '') {
            return [
                'target_minutes' => $targetMinutes,
                'latest_age_minutes' => null,
                'breach_detected' => false,
                'state' => 'UNKNOWN',
            ];
        }

        $ageMinutes = (int) CarbonImmutable::parse($latestShipped, 'UTC')->diffInMinutes(CarbonImmutable::now('UTC'));
        $breached = $ageMinutes > $targetMinutes;

        return [
            'target_minutes' => $targetMinutes,
            'latest_age_minutes' => $ageMinutes,
            'breach_detected' => $breached,
            'state' => $breached ? 'RPO_BREACHED' : 'WITHIN_TARGET',
        ];
    }

    private function notifyBackupOperators(
        string $eventType,
        string $titleAr,
        string $titleEn,
        string $bodyAr,
        string $bodyEn,
        ?User $fallbackActor = null,
    ): void {
        if ($this->notifications === null) {
            return;
        }

        try {
            $recipientIds = DB::table('users')
                ->join('role_user', 'role_user.user_id', '=', 'users.id')
                ->join('roles', 'roles.id', '=', 'role_user.role_id')
                ->where('users.status', 'ACTIVE')
                ->whereIn('roles.slug', ['super_admin', 'network_ops'])
                ->distinct()
                ->pluck('users.id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($recipientIds === [] && $fallbackActor !== null) {
                $recipientIds = [(int) $fallbackActor->id];
            }

            foreach ($recipientIds as $userId) {
                $this->notifications->send(
                    userId: $userId,
                    eventType: $eventType,
                    titleAr: $titleAr,
                    titleEn: $titleEn,
                    bodyAr: $bodyAr,
                    bodyEn: $bodyEn,
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Backup proactive notification dispatch skipped.', [
                'event_type' => $eventType,
                'reason' => SecretRedactor::redactText($e->getMessage()),
            ]);
        }
    }
}
