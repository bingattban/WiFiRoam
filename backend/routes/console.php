<?php

use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Core\Services\ProductionBootstrapService;
use App\Modules\Customers\Services\CustomerStatusEmailService;
use App\Modules\Exports\Services\BackgroundReportSchedulerService;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Finance\Services\IndependentFinancialReconciliationService;
use App\Modules\Identity\Services\IdentityReadiness;
use App\Modules\Operations\Services\BackupAndRecoveryService;
use App\Modules\Operations\Services\HostUpdateCoordinator;
use App\Modules\Operations\Services\RecoveryReconciliationService;
use App\Modules\RadiusGateway\Services\FreeRadiusClientSyncService;
use App\Modules\RadiusGateway\Services\RadiusDisconnectDispatcher;
use App\Modules\Roaming\Services\SessionLifecycleRecoveryService;
use App\Modules\Routers\Jobs\ReconcileTrustedDeviceReturnJob;
use App\Modules\Routers\Services\CredentialReconciliationCoordinator;
use App\Modules\Routers\Services\HotspotJobCrashRecoveryService;
use App\Modules\Routers\Services\TrustedDeviceReturnService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('wifi-roam:outbox-relay', function (UsageBillingService $billing): int {
    $processed = $billing->processPendingOutbox();
    $this->info("Outbox relay processed {$processed} pending usage event(s).");

    return 0;
})->purpose('Process durable pending outbox events idempotently (Step 08.5)');

Artisan::command('wifi-roam:sweep-stale-sessions', function (SessionLifecycleRecoveryService $recovery): int {
    $result = $recovery->sweepExpiredAndStaleSessions();
    $this->info("Session sweep marked {$result['marked_stale']} stale and locked {$result['locked_uncertain']} uncertain.");

    return 0;
})->purpose('Detect expired/stale roaming sessions and lock unconfirmed reservations conservatively (Step 13.6)');

Artisan::command('wifi-roam:sync-freeradius-clients {--rollback : Restore previous per-NAS clients snapshot} {--validate : Run freeradius -CX syntax validation}', function (FreeRadiusClientSyncService $sync): int {
    try {
        if ((bool) $this->option('rollback')) {
            $res = $sync->rollback();
            $this->info("FREERADIUS_CLIENTS_ROLLBACK_OK sha256={$res['config_sha256']} runtime_verified=false");

            return 0;
        }

        $res = $sync->syncFromDatabase(validateWithBinary: (bool) $this->option('validate'));
        $this->info("FREERADIUS_CLIENTS_SYNC_OK active={$res['synced_clients']} excluded={$res['excluded_inactive_or_revoked']} sha256={$res['config_sha256']} runtime_verified=false");

        return 0;
    } catch (Throwable $e) {
        $this->error('FREERADIUS_CLIENTS_SYNC_FAILED: '.$e->getMessage());

        return 1;
    }
})->purpose('Atomically synchronize per-NAS /32 FreeRADIUS clients (0600) outside Git with rollback support (Steps 15.1, 15.6, 15.8)');

Artisan::command('wifi-roam:stage-freeradius-desired', function (FreeRadiusClientSyncService $sync): int {
    try {
        $res = $sync->stageFromDatabase();
        $this->info("FREERADIUS_DESIRED_STAGED active={$res['synced_clients']} excluded={$res['excluded_inactive_or_revoked']} sha256={$res['config_sha256']} runtime_verified=false");

        return 0;
    } catch (Throwable) {
        // Never expose config or process output containing per-device secrets.
        $this->error('FREERADIUS_DESIRED_STAGE_FAILED');

        return 1;
    }
})->purpose('Reconcile isolated desired FreeRADIUS clients without publishing to the daemon or claiming live verification');

Schedule::command('wifi-roam:stage-freeradius-desired')
    ->everyMinute()
    ->environments('production')
    ->withoutOverlapping(2)
    ->runInBackground();

Artisan::command('wifi-roam:open-monthly-period', function (AccountingPeriodService $periods): int {
    $result = $periods->openCurrentPeriod();
    $period = $result['current_period'];
    $this->info("Accounting period {$period->period_code} ({$period->timezone}) is OPEN. Total open periods: {$result['open_periods_count']}.");

    return 0;
})->purpose('Idempotently open the current monthly accounting period at month boundaries without closing earlier periods (Step 19.1)');

Artisan::command('wifi-roam:deliver-customer-status-emails', function (CustomerStatusEmailService $emails): int {
    $sent = $emails->deliverPending();
    $this->info("Customer status emails sent: {$sent}.");

    return 0;
})->purpose('Deliver committed customer status notifications through secure SMTP');

Schedule::command('wifi-roam:deliver-customer-status-emails')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground();

Schedule::command('wifi-roam:outbox-relay')
    ->everyMinute()
    ->withoutOverlapping();

Artisan::command('wifi-roam:dispatch-disconnects', function (RadiusDisconnectDispatcher $dispatcher): int {
    $processed = $dispatcher->dispatchPending();
    $this->info("Disconnect requests processed: {$processed}.");

    return 0;
})->purpose('Dispatch pending authenticated RADIUS Disconnect requests with durable bounded leases');

Schedule::command('wifi-roam:dispatch-disconnects')
    ->everyMinute()
    ->withoutOverlapping(2)
    ->runInBackground();

Schedule::command('wifi-roam:sweep-stale-sessions')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('wifi-roam:open-monthly-period')
    ->hourly()
    ->withoutOverlapping();

Artisan::command('wifi-roam:purge-expired-exports', function (BackgroundReportSchedulerService $scheduler): int {
    $purged = $scheduler->purgeExpiredArtifacts();
    $this->info("Purged {$purged} expired export artifact(s).");

    return 0;
})->purpose('Purge expired background report artifacts per retention policy (Step 22.9)');

Schedule::command('wifi-roam:purge-expired-exports')
    ->daily()
    ->withoutOverlapping();

Artisan::command('wifi-roam:run-scheduled-backup', function (BackupAndRecoveryService $backups): int {
    try {
        $result = $backups->runScheduledBackup();
        $this->info('BACKUP_SCHEDULE '.$result);

        return $result === 'EXTERNAL_FAILED' ? 1 : 0;
    } catch (Throwable) {
        // Detailed redacted failure is kept in the backup record, never printed with credentials.
        $this->error('BACKUP_SCHEDULE_FAILED');

        return 1;
    }
})->purpose('Run the due encrypted full backup according to the administration policy (Step 24.7)');

Schedule::command('wifi-roam:run-scheduled-backup')
    ->everyFiveMinutes()
    ->withoutOverlapping(120)
    ->runInBackground();

Artisan::command('wifi-roam:verify-recovery-state {--lock-open-sessions : Lock ACTIVE sessions from restored snapshot into UNCERTAIN state before traffic resumes}', function (RecoveryReconciliationService $reconciler): int {
    $lock = (bool) $this->option('lock-open-sessions');
    $result = $reconciler->verifyAndReconcile($lock);

    $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    if (! $result['passed']) {
        $this->error('RECOVERY_INTEGRITY_FAILED: Quota, ledger, or archive invariant violation detected.');

        return 1;
    }

    $this->info('RECOVERY_INTEGRITY_PASS');

    return 0;
})->purpose('Verify quota, double-entry ledger, and immutable archive integrity after database restore (Step 24.8)');

Artisan::command('wifi-roam:bootstrap-admin {--email= : Super admin email} {--username= : Unique super admin username} {--name=Wi-Fi Roam Super Admin : Display name} {--password-file= : Path to write generated 0600 password file (never printed to stdout)}', function (ProductionBootstrapService $bootstrap): int {
    $errors = $bootstrap->validateEnvironmentConfig();
    if ($errors !== []) {
        foreach ($errors as $err) {
            $this->error("CONFIG_INVALID: {$err}");
        }

        return 1;
    }

    $email = (string) ($this->option('email') ?? '');
    $username = (string) ($this->option('username') ?? '');
    $name = (string) ($this->option('name') ?? 'Wi-Fi Roam Super Admin');
    $passwordFile = $this->option('password-file');
    $passwordFileStr = is_string($passwordFile) && $passwordFile !== '' ? $passwordFile : null;

    try {
        $res = $bootstrap->initializeFirstSuperAdmin($name, $email, $username, null, $passwordFileStr);
    } catch (DomainException $e) {
        $this->error($e->getMessage());

        return 1;
    }

    $this->info("BOOTSTRAP_ADMIN_OK username={$res['username']} email={$res['email']} password_file={$res['password_written_to']}");

    return 0;
})->purpose('Validate production config and initialize first super_admin without static passwords or overwriting existing state (Step 25.2)');

// The fixed host runner invokes this command inside the local app container; no HTTP shell bridge.
Artisan::command('wifi-roam:host-update {action} {--run=}', function (HostUpdateCoordinator $host): int {
    $action = (string) $this->argument('action');
    $uuid = (string) $this->option('run');
    try {
        $result = [];
        if ($action === 'publish' || $action === 'finish') {
            $payload = json_decode((string) stream_get_contents(STDIN, 32768), true, 16, JSON_THROW_ON_ERROR);
            if (is_array($payload) === false) {
                throw new RuntimeException('INVALID_HOST_MESSAGE');
            }
            if ($action === 'publish') {
                $host->publish($payload);
            } else {
                $host->finish($uuid, $payload);
            }
        } elseif ($action === 'claim') {
            $result = $host->claim();
        } elseif ($action === 'engage') {
            $host->engage($uuid);
        } elseif ($action === 'schema-failed') {
            $host->recordSchemaFailure($uuid);
        } elseif ($action === 'backup') {
            $result = $host->backup($uuid, rtrim((string) stream_get_contents(STDIN, 8192), "\r\n"));
        } else {
            throw new RuntimeException('INVALID_HOST_ACTION');
        }
        $this->line((string) json_encode($result, JSON_THROW_ON_ERROR));

        return 0;
    } catch (Throwable) {
        $this->error('HOST_UPDATE_COMMAND_FAILED');

        return 1;
    }
})->purpose('Bounded local host update coordination; no arbitrary commands or paths');

Artisan::command('wifi-roam:ingest-binlog-receipt {file? : Path to authenticated host receipt JSON (or stdin)}', function (BackupAndRecoveryService $backups): int {
    $file = $this->argument('file');
    $raw = is_string($file) && trim($file) !== ''
        ? @file_get_contents($file)
        : stream_get_contents(STDIN, 1048577);

    if (is_string($raw) && strlen($raw) > 1048576) {
        $this->error('BINLOG_RECEIPT_INPUT_TOO_LARGE');

        return self::FAILURE;
    }

    if (! is_string($raw) || trim($raw) === '') {
        $this->error('BINLOG_RECEIPT_EMPTY_INPUT');

        return self::FAILURE;
    }

    try {
        $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            $this->error('BINLOG_RECEIPT_INVALID_JSON');

            return self::FAILURE;
        }
        $result = $backups->ingestHostBinlogReceipt($decoded);
        $this->line(json_encode([
            'status' => 'INGESTED',
            'checkpoint_uuid' => $result['checkpoint_uuid'] ?? null,
            'binlog_file' => $result['binlog_file'] ?? null,
            'external_status' => $result['external_status'] ?? null,
            'chain_valid' => (bool) ($result['chain_valid'] ?? false),
            'deduplicated' => (bool) ($result['deduplicated'] ?? false),
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    } catch (Throwable $e) {
        $this->error($e->getMessage());

        return self::FAILURE;
    }
})->purpose('Ingest an HMAC-SHA256 authenticated MariaDB binlog shipping receipt from the host runner (Steps 24.5-24.10)');

Artisan::command('wifi-roam:retrieve-external-backup {snapshot_id : ID of the verified external backup_snapshots row} {staging_dir : Isolated directory to stage retrieved encrypted backup}', function (BackupAndRecoveryService $backups): int {
    try {
        $result = $backups->retrieveVerifiedExternalSnapshot(
            (int) $this->argument('snapshot_id'),
            (string) $this->argument('staging_dir'),
        );
        $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    } catch (Throwable $e) {
        $this->error($e->getMessage());

        return self::FAILURE;
    }
})->purpose('Independently retrieve and verify an encrypted backup snapshot from Google Drive (ADR-013 / File 017)');

Artisan::command('wifi-roam:ingest-recovery-drill-receipt {file? : Path to authenticated isolated PITR recovery drill receipt JSON (or stdin)}', function (BackupAndRecoveryService $backups): int {
    $file = $this->argument('file');
    $raw = is_string($file) && trim($file) !== ''
        ? @file_get_contents($file)
        : stream_get_contents(STDIN, 1048577);

    if (is_string($raw) && strlen($raw) > 1048576) {
        $this->error('RECOVERY_DRILL_RECEIPT_INPUT_TOO_LARGE');

        return self::FAILURE;
    }

    if (! is_string($raw) || trim($raw) === '') {
        $this->error('RECOVERY_DRILL_RECEIPT_EMPTY_INPUT');

        return self::FAILURE;
    }

    try {
        $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            $this->error('RECOVERY_DRILL_RECEIPT_INVALID_JSON');

            return self::FAILURE;
        }
        $result = $backups->ingestIsolatedRecoveryDrillReceipt($decoded);
        $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    } catch (Throwable $e) {
        $this->error($e->getMessage());

        return self::FAILURE;
    }
})->purpose('Ingest an HMAC-SHA256 authenticated isolated PITR recovery drill receipt (Steps 24.8-24.10 / File 018)');

Artisan::command('wifi-roam:ingest-trusted-device-return {file? : Path to HMAC-SHA256 authenticated host VPN/device-return observation JSON (or stdin)} {--async : Verify HMAC signature then enqueue durable ReconcileTrustedDeviceReturnJob}', function (TrustedDeviceReturnService $trustedReturn, SessionLifecycleRecoveryService $recovery): int {
    $file = $this->argument('file');
    $raw = is_string($file) && trim($file) !== ''
        ? @file_get_contents($file)
        : stream_get_contents(STDIN, 1048577);

    if (is_string($raw) && strlen($raw) > 1048576) {
        $this->error('DEVICE_RETURN_INPUT_TOO_LARGE');

        return self::FAILURE;
    }

    if (! is_string($raw) || trim($raw) === '') {
        $this->error('DEVICE_RETURN_EMPTY_INPUT');

        return self::FAILURE;
    }

    try {
        $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            $this->error('DEVICE_RETURN_INVALID_JSON');

            return self::FAILURE;
        }
        if ((bool) $this->option('async')) {
            $secret = (string) config('wifi_roam.vpn.observer_hmac_secret', '');
            $trustedReturn->verifySignedObservation($decoded, $secret);
            $job = new ReconcileTrustedDeviceReturnJob($decoded);
            ReconcileTrustedDeviceReturnJob::dispatch($decoded, $job->jobUuid);
            $this->line(json_encode([
                'queued' => true,
                'job' => $job->durableContract()->toAuditMetadata(),
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $result = $trustedReturn->ingestObservationAndReconcile($decoded, $recovery);
        $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    } catch (Throwable $e) {
        $this->error($e->getMessage());

        return self::FAILURE;
    }
})->purpose('Ingest an HMAC-SHA256 authenticated trusted host VPN/device-return observation and invoke reconcileDeviceReturn (Step 008)');

Artisan::command('wifi-roam:reconcile-orphaned-hotspot-jobs', function (HotspotJobCrashRecoveryService $recovery): int {
    $res = $recovery->reconcileExpiredInProgressJobs();
    $this->info("HotSpot crash-recovery sweep scanned {$res['scanned']} IN_PROGRESS job(s) and fenced {$res['fenced_to_recovery_required']} to RECOVERY_REQUIRED.");

    return self::SUCCESS;
})->purpose('Fence expired orphaned IN_PROGRESS HotSpot deployment jobs to RECOVERY_REQUIRED without assuming success (Step 013)');

Schedule::command('wifi-roam:reconcile-orphaned-hotspot-jobs')
    ->everyFiveMinutes()
    ->withoutOverlapping(2);

Artisan::command('wifi-roam:identity-rollout-preflight', function (): int {
    $checklist = IdentityReadiness::rolloutChecklist();
    $this->line(json_encode($checklist, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Read-only preflight counts for staged identity migration, phone conflicts, SMTP config, and legal consent readiness');

Artisan::command('wifi-roam:reconcile-financials {--period= : Optional accounting_period_id filter} {--partner= : Optional partner_id filter} {--chunk=500 : Keyset chunk size (50-2000)}', function (IndependentFinancialReconciliationService $reconciliation): int {
    $periodOpt = $this->option('period');
    $partnerOpt = $this->option('partner');
    $chunkOpt = $this->option('chunk');

    $periodId = is_numeric($periodOpt) && (int) $periodOpt > 0 ? (int) $periodOpt : null;
    $partnerId = is_numeric($partnerOpt) && (int) $partnerOpt > 0 ? (int) $partnerOpt : null;
    $chunkSize = is_numeric($chunkOpt) ? max(50, min(2000, (int) $chunkOpt)) : 500;

    $result = ($periodId !== null || $partnerId !== null)
        ? $reconciliation->runScopedReconciliation($periodId, $partnerId, $chunkSize)
        : $reconciliation->runFullReconciliation($chunkSize);

    $this->line(json_encode([
        'status' => $result['status'],
        'checked_at_utc' => $result['checked_at_utc'],
        'scope' => $result['scope'],
        'discrepancy_count' => $result['discrepancy_count'],
        'legacy_unassigned_payment_count' => $result['legacy_unassigned_payment_count'],
        'summary' => $result['summary'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

    return $result['status'] === 'RECONCILED' ? 0 : 1;
})->purpose('Run read-only independent full or scoped financial & settlement reconciliation (Step 018)');

Artisan::command('wifi-roam:qualify-reconciled-router {routerId} {vpnGeneration} {radiusGeneration}', function (CredentialReconciliationCoordinator $coordinator): int {
    try {
        $result = $coordinator->qualifyRouter((int) $this->argument('routerId'), (string) $this->argument('vpnGeneration'), (string) $this->argument('radiusGeneration'));
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    } catch (DomainException $e) {
        $this->error($e->getMessage());

        return self::FAILURE;
    }
})->purpose('Lift a credential reconciliation hold only after independently verified host VPN and RADIUS generations');
