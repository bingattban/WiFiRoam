<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class OperationsMetricsService
{
    public function __construct(
        private readonly ServiceHealthService $healthService,
    ) {}

    /**
     * Collect real operational metrics from live MariaDB, filesystem, and backup status (Phase 24.3 / A39).
     * Never returns hard-coded healthy values; missing telemetry is reported explicitly as unknown.
     *
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        $observedAt = now('UTC')->toIso8601String();
        $dbHealth = $this->healthService->probeDatabase();

        $routers = $this->collectRouterConnectivity();
        $authorization = $this->collectAuthorizationResults();
        $accounting = $this->collectAccountingProcessing();
        $sessions = $this->collectSessionIndicators();
        $queue = $this->collectQueueIndicators();
        $resources = $this->collectResourceIndicators();
        $backup = $this->collectBackupStatus();
        $loginPages = $this->collectLoginPageIndicators();

        $alerts = $this->evaluateAlerts($dbHealth, $sessions, $queue, $resources, $backup, $accounting, $loginPages);

        return [
            'observed_at_utc' => $observedAt,
            'source' => 'mariadb_and_runtime_live',
            'database' => $dbHealth,
            'routers' => $routers,
            'authorization' => $authorization,
            'accounting' => $accounting,
            'sessions' => $sessions,
            'queue' => $queue,
            'resources' => $resources,
            'backup' => $backup,
            'login_pages' => $loginPages,
            'alerts' => $alerts,
        ];
    }

    /**
     * Render Prometheus text exposition format (version 0.0.4) for protected loopback scraping (Phase 24.4).
     */
    public function toPrometheusText(): string
    {
        $m = $this->collect();
        $dbUp = $m['database']['status'] === 'healthy' ? 1 : 0;
        $backupOk = $m['backup']['status'] === 'verified' ? 1 : 0;

        $lines = [
            '# HELP wifi_roam_database_up Whether authoritative MariaDB responds to SELECT 1 (1=up, 0=down).',
            '# TYPE wifi_roam_database_up gauge',
            "wifi_roam_database_up {$dbUp}",
            '# HELP wifi_roam_database_probe_latency_ms MariaDB SELECT 1 probe latency in milliseconds.',
            '# TYPE wifi_roam_database_probe_latency_ms gauge',
            'wifi_roam_database_probe_latency_ms '.(float) ($m['database']['latency_ms'] ?? 0),
            '# HELP wifi_roam_routers_total Registered routers by status.',
            '# TYPE wifi_roam_routers_total gauge',
            'wifi_roam_routers_total{status="active"} '.(int) $m['routers']['active'],
            'wifi_roam_routers_total{status="non_active"} '.(int) $m['routers']['non_active'],
            '# HELP wifi_roam_sessions_total Roaming sessions by operational state.',
            '# TYPE wifi_roam_sessions_total gauge',
            'wifi_roam_sessions_total{state="active"} '.(int) $m['sessions']['active'],
            'wifi_roam_sessions_total{state="uncertain"} '.(int) $m['sessions']['uncertain'],
            'wifi_roam_sessions_total{state="stopped"} '.(int) $m['sessions']['stopped'],
            '# HELP wifi_roam_accounting_observations_total Raw accounting observations by anomaly state.',
            '# TYPE wifi_roam_accounting_observations_total counter',
            'wifi_roam_accounting_observations_total{type="accepted"} '.(int) $m['accounting']['accepted_observations'],
            'wifi_roam_accounting_observations_total{type="anomaly"} '.(int) $m['accounting']['anomaly_observations'],
            '# HELP wifi_roam_queue_pending_jobs Pending jobs in queue.',
            '# TYPE wifi_roam_queue_pending_jobs gauge',
            'wifi_roam_queue_pending_jobs '.(int) $m['queue']['pending_jobs'],
            '# HELP wifi_roam_queue_failed_jobs Failed jobs recorded in failed_jobs.',
            '# TYPE wifi_roam_queue_failed_jobs gauge',
            'wifi_roam_queue_failed_jobs '.(int) $m['queue']['failed_jobs'],
            '# HELP wifi_roam_backup_verified Whether the latest encrypted backup is verified and fresh (1=yes, 0=no/unknown).',
            '# TYPE wifi_roam_backup_verified gauge',
            "wifi_roam_backup_verified {$backupOk}",
            '# HELP wifi_roam_active_alerts Active evaluated operational alerts.',
            '# TYPE wifi_roam_active_alerts gauge',
            'wifi_roam_active_alerts '.count($m['alerts']),
            '# HELP wifi_roam_login_pages_profiles_total HotSpot login page profiles by observed deployment state (LP-04).',
            '# TYPE wifi_roam_login_pages_profiles_total gauge',
            'wifi_roam_login_pages_profiles_total{state="verified"} '.(int) ($m['login_pages']['verified_profiles'] ?? 0),
            'wifi_roam_login_pages_profiles_total{state="failed"} '.(int) ($m['login_pages']['failed_profiles'] ?? 0),
            'wifi_roam_login_pages_profiles_total{state="drift"} '.(int) ($m['login_pages']['drift_detected_profiles'] ?? 0),
            'wifi_roam_login_pages_profiles_total{state="missing_baseline"} '.(int) ($m['login_pages']['missing_baseline_profiles'] ?? 0),
            '# HELP wifi_roam_php_memory_bytes Current PHP worker memory usage in bytes.',
            '# TYPE wifi_roam_php_memory_bytes gauge',
            'wifi_roam_php_memory_bytes '.(int) $m['resources']['php_memory_bytes'],
        ];

        return implode("\n", $lines)."\n";
    }

    /**
     * @return array<string, mixed>
     */
    private function collectRouterConnectivity(): array
    {
        try {
            $total = (int) DB::table('routers')->count();
            $active = (int) DB::table('routers')->where('status', 'ACTIVE')->count();
            $recentlySeen = Schema::hasTable('raw_accounting_observations')
                ? (int) DB::table('raw_accounting_observations')
                    ->where('received_at_utc', '>=', now('UTC')->subMinutes(15))
                    ->distinct('router_id')
                    ->count('router_id')
                : 0;

            return [
                'total' => $total,
                'active' => $active,
                'non_active' => max(0, $total - $active),
                'reporting_last_15m' => $recentlySeen,
                'source' => 'mariadb_routers_and_observations',
            ];
        } catch (Throwable) {
            return ['status' => 'unknown', 'total' => 0, 'active' => 0, 'non_active' => 0, 'reporting_last_15m' => 0];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function collectAuthorizationResults(): array
    {
        try {
            $window = now('UTC')->subHour();
            $sessionsStarted = (int) DB::table('roaming_sessions')
                ->where('started_at_utc', '>=', $window)
                ->count();
            $rejectedAudits = Schema::hasTable('audit_logs')
                ? (int) DB::table('audit_logs')
                    ->where('created_at_utc', '>=', $window)
                    ->where('action', 'like', '%REJECT%')
                    ->count()
                : 0;

            return [
                'window_minutes' => 60,
                'accepted_sessions_started' => $sessionsStarted,
                'rejected_events' => $rejectedAudits,
                'source' => 'mariadb_sessions_and_audit_logs',
            ];
        } catch (Throwable) {
            return ['status' => 'unknown', 'window_minutes' => 60, 'accepted_sessions_started' => 0, 'rejected_events' => 0];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function collectAccountingProcessing(): array
    {
        try {
            $totalRaw = (int) DB::table('raw_accounting_observations')->count();
            $anomalies = (int) DB::table('raw_accounting_observations')
                ->whereNotNull('anomaly_flag')
                ->where('anomaly_flag', '!=', '')
                ->count();
            $accepted = (int) DB::table('accepted_usage_records')->count();
            $openHolds = Schema::hasTable('billing_anomaly_holds')
                ? (int) DB::table('billing_anomaly_holds')->whereIn('status', ['OPEN', 'HELD'])->count()
                : 0;
            $lastReceived = DB::table('raw_accounting_observations')->max('received_at_utc');

            return [
                'total_raw_observations' => $totalRaw,
                'accepted_usage_records' => $accepted,
                'accepted_observations' => max(0, $totalRaw - $anomalies),
                'anomaly_observations' => $anomalies,
                'open_billing_anomaly_holds' => $openHolds,
                'last_received_at_utc' => $lastReceived,
                'source' => 'mariadb_accounting_tables',
            ];
        } catch (Throwable) {
            return [
                'status' => 'unknown',
                'total_raw_observations' => 0,
                'accepted_usage_records' => 0,
                'accepted_observations' => 0,
                'anomaly_observations' => 0,
                'open_billing_anomaly_holds' => 0,
                'last_received_at_utc' => null,
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function collectSessionIndicators(): array
    {
        try {
            $active = (int) DB::table('roaming_sessions')->where('state', 'ACTIVE')->count();
            $uncertain = (int) DB::table('roaming_sessions')->where('state', 'UNCERTAIN')->count();
            $stopped = (int) DB::table('roaming_sessions')->where('state', 'STOPPED')->count();
            $staleNoInterim = (int) DB::table('roaming_sessions')
                ->where('state', 'ACTIVE')
                ->where(function ($q): void {
                    $cutoff = now('UTC')->subMinutes(30);
                    $q->where('last_interim_at_utc', '<', $cutoff)
                        ->orWhere(function ($q2) use ($cutoff): void {
                            $q2->whereNull('last_interim_at_utc')
                                ->where('started_at_utc', '<', $cutoff);
                        });
                })
                ->count();

            return [
                'active' => $active,
                'uncertain' => $uncertain,
                'stopped' => $stopped,
                'stale_active_over_30m' => $staleNoInterim,
                'source' => 'mariadb_roaming_sessions',
            ];
        } catch (Throwable) {
            return ['status' => 'unknown', 'active' => 0, 'uncertain' => 0, 'stopped' => 0, 'stale_active_over_30m' => 0];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function collectQueueIndicators(): array
    {
        try {
            $pending = Schema::hasTable('jobs') ? (int) DB::table('jobs')->count() : 0;
            $failed = Schema::hasTable('failed_jobs') ? (int) DB::table('failed_jobs')->count() : 0;
            $oldest = Schema::hasTable('jobs') ? DB::table('jobs')->min('created_at') : null;
            $oldestAge = is_numeric($oldest) ? max(0, time() - (int) $oldest) : 0;

            return [
                'driver' => (string) config('queue.default', 'database'),
                'pending_jobs' => $pending,
                'failed_jobs' => $failed,
                'oldest_pending_seconds' => $oldestAge,
                'source' => 'mariadb_queue_tables',
            ];
        } catch (Throwable) {
            return ['status' => 'unknown', 'pending_jobs' => 0, 'failed_jobs' => 0, 'oldest_pending_seconds' => 0];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function collectResourceIndicators(): array
    {
        $storageDir = storage_path();
        $diskFree = @disk_free_space($storageDir);
        $diskTotal = @disk_total_space($storageDir);
        $usedPercent = ($diskFree !== false && $diskTotal !== false && $diskTotal > 0)
            ? round((($diskTotal - $diskFree) / $diskTotal) * 100, 2)
            : null;

        return [
            'php_memory_bytes' => memory_get_usage(true),
            'php_peak_memory_bytes' => memory_get_peak_usage(true),
            'disk_free_bytes' => $diskFree !== false ? (int) $diskFree : null,
            'disk_total_bytes' => $diskTotal !== false ? (int) $diskTotal : null,
            'disk_used_percent' => $usedPercent,
            'source' => 'php_runtime_and_os_fs',
        ];
    }

    /**
     * Read verified backup status from the backup status manifest written by backup scripts.
     * Returns explicit unknown if no verified backup manifest exists.
     *
     * @return array<string, mixed>
     */
    private function collectBackupStatus(): array
    {
        $statusPath = (string) config('wifi_roam.backup_status_path', storage_path('app/backup_status.json'));
        $maxAgeHours = (int) config('wifi_roam.monitoring.backup_max_age_hours', 26);

        if (! is_file($statusPath) || ! is_readable($statusPath)) {
            return [
                'status' => 'unknown',
                'last_backup_at_utc' => null,
                'encrypted' => null,
                'age_hours' => null,
                'source' => 'backup_status_manifest_missing',
            ];
        }

        $raw = file_get_contents($statusPath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($decoded) || empty($decoded['completed_at_utc'])) {
            return [
                'status' => 'unknown',
                'last_backup_at_utc' => null,
                'encrypted' => null,
                'age_hours' => null,
                'source' => 'backup_status_manifest_invalid',
            ];
        }

        try {
            $nowUtc = now('UTC');
            $completedAt = Carbon::parse((string) $decoded['completed_at_utc'], 'UTC');
            $isFutureTimestamp = $completedAt->greaterThan($nowUtc);
            $ageHours = $isFutureTimestamp ? -1.0 : round($completedAt->diffInMinutes($nowUtc, true) / 60, 2);
            $encrypted = (bool) ($decoded['encrypted'] ?? false);
            $statusRaw = strtolower((string) ($decoded['status'] ?? ''));
            $succeeded = in_array($statusRaw, ['success', 'ok'], true);
            $hasSha256 = ! empty($decoded['sha256']);
            $fresh = ! $isFutureTimestamp && $ageHours <= $maxAgeHours;

            $computedStatus = match (true) {
                ! $succeeded => 'failed',
                ! $encrypted => 'unencrypted_violation',
                $isFutureTimestamp => 'invalid_timestamp',
                ! $hasSha256 => 'checksum_missing',
                ! $fresh => 'stale',
                default => 'verified',
            };

            return [
                'status' => $computedStatus,
                'last_backup_at_utc' => $completedAt->toIso8601String(),
                'encrypted' => $encrypted,
                'age_hours' => $ageHours,
                'checksum_sha256_present' => ! empty($decoded['sha256']),
                'off_server_synced' => (bool) ($decoded['off_server_synced'] ?? false),
                'source' => 'backup_status_manifest',
            ];
        } catch (Throwable) {
            return [
                'status' => 'unknown',
                'last_backup_at_utc' => null,
                'encrypted' => null,
                'age_hours' => null,
                'source' => 'backup_status_manifest_parse_error',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $dbHealth
     * @param  array<string, mixed>  $sessions
     * @param  array<string, mixed>  $queue
     * @param  array<string, mixed>  $resources
     * @param  array<string, mixed>  $backup
     * @param  array<string, mixed>  $accounting
     * @return list<array{code: string, severity: string, message: string}>
     */
    /**
     * Collect HotSpot Login Page Management operational indicators (Step 24.3 / LP-04).
     *
     * @return array<string, mixed>
     */
    private function collectLoginPageIndicators(): array
    {
        try {
            if (! Schema::hasTable('router_hotspot_profiles')) {
                return [
                    'status' => 'unknown',
                    'total_profiles' => 0,
                    'eligible_profiles' => 0,
                    'verified_profiles' => 0,
                    'pending_or_unverified_profiles' => 0,
                    'failed_profiles' => 0,
                    'drift_detected_profiles' => 0,
                    'missing_baseline_profiles' => 0,
                    'partial_batches_24h' => 0,
                    'source' => 'login_pages_table_missing',
                ];
            }

            $total = (int) DB::table('router_hotspot_profiles')->count();
            $eligible = (int) DB::table('router_hotspot_profiles')
                ->where('consent_recorded', true)
                ->where('compatibility_status', 'QUALIFIED')
                ->count();
            $verified = (int) DB::table('router_hotspot_profiles')
                ->where('deployment_status', 'INSTALLED_AND_VERIFIED')
                ->count();
            $pending = (int) DB::table('router_hotspot_profiles')
                ->whereIn('deployment_status', ['PENDING', 'AWAITING_VERIFICATION', 'UNVERIFIED'])
                ->count();
            $failed = (int) DB::table('router_hotspot_profiles')
                ->whereIn('deployment_status', ['FAILED', 'UNRECOVERED', 'ROLLBACK_FAILED'])
                ->count();
            $drift = (int) DB::table('router_hotspot_profiles')
                ->where('external_drift_detected', true)
                ->count();
            $missingBaseline = (int) DB::table('router_hotspot_profiles')
                ->whereNull('original_baseline_snapshot_id')
                ->count();

            $partialBatches = Schema::hasTable('login_page_deployment_jobs')
                ? (int) DB::table('login_page_deployment_jobs')
                    ->whereNotNull('batch_uuid')
                    ->where('started_at_utc', '>=', now('UTC')->subHours(24))
                    ->whereIn('status', ['FAILED', 'AWAITING_VERIFICATION', 'PARTIAL'])
                    ->distinct('batch_uuid')
                    ->count('batch_uuid')
                : 0;

            return [
                'status' => $failed > 0 ? 'degraded' : ($drift > 0 ? 'warning' : 'observed'),
                'total_profiles' => $total,
                'eligible_profiles' => $eligible,
                'verified_profiles' => $verified,
                'pending_or_unverified_profiles' => $pending,
                'failed_profiles' => $failed,
                'drift_detected_profiles' => $drift,
                'missing_baseline_profiles' => $missingBaseline,
                'partial_batches_24h' => $partialBatches,
                'source' => 'mariadb_router_hotspot_profiles',
            ];
        } catch (Throwable) {
            return [
                'status' => 'unknown',
                'total_profiles' => 0,
                'eligible_profiles' => 0,
                'verified_profiles' => 0,
                'pending_or_unverified_profiles' => 0,
                'failed_profiles' => 0,
                'drift_detected_profiles' => 0,
                'missing_baseline_profiles' => 0,
                'partial_batches_24h' => 0,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $loginPages
     */
    private function evaluateAlerts(
        array $dbHealth,
        array $sessions,
        array $queue,
        array $resources,
        array $backup,
        array $accounting,
        array $loginPages = [],
    ): array {
        $alerts = [];
        $warnDepth = (int) config('wifi_roam.monitoring.queue_backlog_warn_threshold', 50);
        $warnDisk = (float) config('wifi_roam.monitoring.disk_usage_warn_percent', 85.0);

        if (($dbHealth['status'] ?? 'unhealthy') !== 'healthy') {
            $alerts[] = [
                'code' => 'DATABASE_UNAVAILABLE',
                'severity' => 'critical',
                'message' => 'Authoritative MariaDB database probe failed.',
            ];
        }

        if ((int) ($queue['failed_jobs'] ?? 0) > 0) {
            $alerts[] = [
                'code' => 'QUEUE_FAILED_JOBS',
                'severity' => 'warning',
                'message' => sprintf('%d failed queue job(s) require inspection.', (int) $queue['failed_jobs']),
            ];
        }

        if ((int) ($queue['pending_jobs'] ?? 0) >= $warnDepth) {
            $alerts[] = [
                'code' => 'QUEUE_BACKLOG_HIGH',
                'severity' => 'warning',
                'message' => sprintf('Pending queue depth (%d) exceeds threshold (%d).', (int) $queue['pending_jobs'], $warnDepth),
            ];
        }

        if ((int) ($sessions['uncertain'] ?? 0) > 0) {
            $alerts[] = [
                'code' => 'UNRESOLVED_UNCERTAIN_SESSIONS',
                'severity' => 'warning',
                'message' => sprintf('%d session(s) are locked in UNCERTAIN state awaiting reconciliation.', (int) $sessions['uncertain']),
            ];
        }

        if ((int) ($accounting['open_billing_anomaly_holds'] ?? 0) > 0) {
            $alerts[] = [
                'code' => 'OPEN_BILLING_ANOMALY_HOLDS',
                'severity' => 'warning',
                'message' => sprintf('%d open billing anomaly hold(s) require finance review.', (int) $accounting['open_billing_anomaly_holds']),
            ];
        }

        $backupStatus = (string) ($backup['status'] ?? 'unknown');
        if ($backupStatus !== 'verified') {
            $alerts[] = [
                'code' => 'BACKUP_NOT_VERIFIED',
                'severity' => $backupStatus === 'failed' ? 'critical' : 'warning',
                'message' => "Latest encrypted backup status is '{$backupStatus}'.",
            ];
        }

        if (is_float($resources['disk_used_percent'] ?? null) && $resources['disk_used_percent'] >= $warnDisk) {
            $alerts[] = [
                'code' => 'DISK_USAGE_HIGH',
                'severity' => 'warning',
                'message' => sprintf('Storage disk usage (%.2f%%) exceeds threshold (%.1f%%).', $resources['disk_used_percent'], $warnDisk),
            ];
        }

        if ((int) ($loginPages['failed_profiles'] ?? 0) > 0) {
            $alerts[] = [
                'code' => 'LOGIN_PAGE_DEPLOYMENT_FAILED',
                'severity' => 'critical',
                'message' => sprintf('%d HotSpot login page profile(s) are in failed or unrecovered state (LP-04).', (int) $loginPages['failed_profiles']),
            ];
        }

        if ((int) ($loginPages['drift_detected_profiles'] ?? 0) > 0) {
            $alerts[] = [
                'code' => 'LOGIN_PAGE_DRIFT_DETECTED',
                'severity' => 'warning',
                'message' => sprintf('%d HotSpot login page profile(s) show external drift requiring review (LP-04).', (int) $loginPages['drift_detected_profiles']),
            ];
        }

        return $alerts;
    }
}
