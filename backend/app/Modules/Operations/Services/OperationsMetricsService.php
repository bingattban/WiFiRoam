<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use App\Modules\Billing\Services\BillingAnomalyHoldService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class OperationsMetricsService
{
    public const STATE_HEALTHY = 'healthy';

    public const STATE_DEGRADED = 'degraded';

    public const STATE_UNKNOWN = 'unknown';

    public const STATE_PENDING = 'pending';

    public const STATE_FAILED = 'failed';

    public function __construct(
        private readonly ServiceHealthService $healthService,
    ) {}

    /**
     * Collect real operational metrics from live MariaDB, filesystem, and backup/binlog status (Phase 24.3 / A39).
     * Never returns hard-coded healthy values; missing/stale/unverified telemetry is reported explicitly.
     *
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        $observedAt = now('UTC')->toIso8601String();
        $dbHealth = $this->healthService->probeDatabase();
        $radiusHealth = $this->healthService->probeFreeRadiusBoundary();

        $routers = $this->collectRouterConnectivity();
        $authorization = $this->collectAuthorizationResults();
        $accounting = $this->collectAccountingProcessing();
        $sessions = $this->collectSessionIndicators();
        $queue = $this->collectQueueIndicators();
        $resources = $this->collectResourceIndicators();
        $backup = $this->collectBackupStatus();
        $loginPages = $this->collectLoginPageIndicators();

        $alerts = $this->evaluateAlerts(
            $dbHealth,
            $radiusHealth,
            $routers,
            $sessions,
            $queue,
            $resources,
            $backup,
            $accounting,
            $loginPages,
        );

        return [
            'observed_at_utc' => $observedAt,
            'source' => 'mariadb_and_runtime_live',
            'database' => $dbHealth,
            'freeradius' => $radiusHealth,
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
        $dbUp = ($m['database']['status'] ?? '') === self::STATE_HEALTHY ? 1 : 0;
        $radiusUp = ($m['freeradius']['status'] ?? '') === self::STATE_HEALTHY ? 1 : 0;
        $backupOk = ($m['backup']['status'] ?? '') === 'verified' ? 1 : 0;
        $backupOffHostOk = ($m['backup']['external_status'] ?? '') === 'verified' ? 1 : 0;
        $binlogRpoBreach = ($m['backup']['binlog_rpo_state'] ?? '') === 'RPO_BREACHED' ? 1 : 0;
        $binlogChainBroken = (int) ($m['backup']['binlog_chain_broken_count'] ?? 0);

        $lines = [
            '# HELP wifi_roam_database_up Whether authoritative MariaDB responds to SELECT 1 (1=up, 0=down).',
            '# TYPE wifi_roam_database_up gauge',
            "wifi_roam_database_up {$dbUp}",
            '# HELP wifi_roam_database_probe_latency_ms MariaDB SELECT 1 probe latency in milliseconds.',
            '# TYPE wifi_roam_database_probe_latency_ms gauge',
            'wifi_roam_database_probe_latency_ms '.(float) ($m['database']['latency_ms'] ?? 0),
            '# HELP wifi_roam_radius_gateway_healthy Whether the FreeRADIUS gateway boundary is healthy (1=healthy, 0=degraded/unknown).',
            '# TYPE wifi_roam_radius_gateway_healthy gauge',
            "wifi_roam_radius_gateway_healthy {$radiusUp}",
            '# HELP wifi_roam_routers_total Registered routers by status.',
            '# TYPE wifi_roam_routers_total gauge',
            'wifi_roam_routers_total{status="active"} '.(int) ($m['routers']['active'] ?? 0),
            'wifi_roam_routers_total{status="non_active"} '.(int) ($m['routers']['non_active'] ?? 0),
            '# HELP wifi_roam_sessions_total Roaming sessions by operational state.',
            '# TYPE wifi_roam_sessions_total gauge',
            'wifi_roam_sessions_total{state="active"} '.(int) ($m['sessions']['active'] ?? 0),
            'wifi_roam_sessions_total{state="uncertain"} '.(int) ($m['sessions']['uncertain'] ?? 0),
            'wifi_roam_sessions_total{state="stopped"} '.(int) ($m['sessions']['stopped'] ?? 0),
            '# HELP wifi_roam_coa_pending Pending disconnect requests.',
            '# TYPE wifi_roam_coa_pending gauge',
            'wifi_roam_coa_pending '.(int) ($m['sessions']['coa_pending'] ?? 0),
            '# HELP wifi_roam_coa_oldest_pending_seconds Age of oldest pending disconnect request.',
            '# TYPE wifi_roam_coa_oldest_pending_seconds gauge',
            'wifi_roam_coa_oldest_pending_seconds '.(int) ($m['sessions']['coa_oldest_pending_seconds'] ?? 0),
            '# HELP wifi_roam_unresolved_grants Total unresolved (UNCERTAIN) quota reservation grants.',
            '# TYPE wifi_roam_unresolved_grants gauge',
            'wifi_roam_unresolved_grants '.(int) ($m['sessions']['unresolved_grants'] ?? 0),
            '# HELP wifi_roam_accounting_observations_total Raw accounting observations by anomaly state.',
            '# TYPE wifi_roam_accounting_observations_total counter',
            'wifi_roam_accounting_observations_total{type="accepted"} '.(int) ($m['accounting']['accepted_observations'] ?? 0),
            'wifi_roam_accounting_observations_total{type="anomaly"} '.(int) ($m['accounting']['anomaly_observations'] ?? 0),
            '# HELP wifi_roam_billing_anomaly_holds_active Active billing anomaly holds (status=ACTIVE_HOLD).',
            '# TYPE wifi_roam_billing_anomaly_holds_active gauge',
            'wifi_roam_billing_anomaly_holds_active '.(int) ($m['accounting']['open_billing_anomaly_holds'] ?? 0),
            '# HELP wifi_roam_outbox_pending Pending transactional outbox events.',
            '# TYPE wifi_roam_outbox_pending gauge',
            'wifi_roam_outbox_pending '.(int) ($m['accounting']['outbox_pending'] ?? 0),
            '# HELP wifi_roam_outbox_failed Failed transactional outbox events.',
            '# TYPE wifi_roam_outbox_failed gauge',
            'wifi_roam_outbox_failed '.(int) ($m['accounting']['outbox_failed'] ?? 0),
            '# HELP wifi_roam_queue_pending_jobs Pending jobs in queue.',
            '# TYPE wifi_roam_queue_pending_jobs gauge',
            'wifi_roam_queue_pending_jobs '.(int) ($m['queue']['pending_jobs'] ?? 0),
            '# HELP wifi_roam_queue_failed_jobs Failed jobs recorded in failed_jobs.',
            '# TYPE wifi_roam_queue_failed_jobs gauge',
            'wifi_roam_queue_failed_jobs '.(int) ($m['queue']['failed_jobs'] ?? 0),
            '# HELP wifi_roam_backup_verified Whether the latest encrypted backup is verified and fresh locally and off-host (1=yes, 0=no/unknown).',
            '# TYPE wifi_roam_backup_verified gauge',
            "wifi_roam_backup_verified {$backupOk}",
            '# HELP wifi_roam_backup_off_host_verified Whether the latest encrypted backup has verified off-host evidence (1=yes, 0=no/unknown).',
            '# TYPE wifi_roam_backup_off_host_verified gauge',
            "wifi_roam_backup_off_host_verified {$backupOffHostOk}",
            '# HELP wifi_roam_backup_binlog_rpo_breach Whether verified off-host MariaDB binlog lag breached the 15-minute RPO target (1=breach, 0=ok/unknown).',
            '# TYPE wifi_roam_backup_binlog_rpo_breach gauge',
            "wifi_roam_backup_binlog_rpo_breach {$binlogRpoBreach}",
            '# HELP wifi_roam_backup_binlog_chain_broken Number of MariaDB binlog checkpoints failing chain integrity verification.',
            '# TYPE wifi_roam_backup_binlog_chain_broken gauge',
            "wifi_roam_backup_binlog_chain_broken {$binlogChainBroken}",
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
            'wifi_roam_php_memory_bytes '.(int) ($m['resources']['php_memory_bytes'] ?? 0),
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

            $status = match (true) {
                $active === 0 => self::STATE_UNKNOWN,
                $recentlySeen === 0 => self::STATE_DEGRADED,
                default => self::STATE_HEALTHY,
            };

            return [
                'status' => $status,
                'total' => $total,
                'active' => $active,
                'non_active' => max(0, $total - $active),
                'reporting_last_15m' => $recentlySeen,
                'source' => 'mariadb_routers_and_observations',
            ];
        } catch (Throwable) {
            return ['status' => self::STATE_UNKNOWN, 'total' => 0, 'active' => 0, 'non_active' => 0, 'reporting_last_15m' => 0];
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
                'status' => ($sessionsStarted > 0 || $rejectedAudits > 0) ? self::STATE_HEALTHY : self::STATE_UNKNOWN,
                'window_minutes' => 60,
                'accepted_sessions_started' => $sessionsStarted,
                'rejected_events' => $rejectedAudits,
                'source' => 'mariadb_sessions_and_audit_logs',
            ];
        } catch (Throwable) {
            return ['status' => self::STATE_UNKNOWN, 'window_minutes' => 60, 'accepted_sessions_started' => 0, 'rejected_events' => 0];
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

            // Use authoritative ACTIVE_HOLD state from BillingAnomalyHoldService (fixes historical OPEN/HELD mismatch).
            $openHolds = Schema::hasTable('billing_anomaly_holds')
                ? (int) DB::table('billing_anomaly_holds')
                    ->where('status', BillingAnomalyHoldService::STATUS_ACTIVE_HOLD)
                    ->count()
                : 0;

            $lastReceived = DB::table('raw_accounting_observations')->max('received_at_utc');

            $outboxPending = 0;
            $outboxFailed = 0;
            $outboxOldestPendingSeconds = 0;
            if (Schema::hasTable('outbox_events')) {
                $outboxPending = (int) DB::table('outbox_events')
                    ->where('status', 'PENDING')
                    ->count();
                $outboxFailed = (int) DB::table('outbox_events')
                    ->whereIn('status', ['FAILED', 'DEAD_LETTER', 'NEEDS_REVIEW'])
                    ->count();
                $oldestOutbox = DB::table('outbox_events')
                    ->where('status', 'PENDING')
                    ->min('created_at_utc');
                if (is_string($oldestOutbox) && $oldestOutbox !== '') {
                    $outboxOldestPendingSeconds = max(0, (int) Carbon::parse($oldestOutbox, 'UTC')->diffInSeconds(now('UTC')));
                }
            }

            $status = match (true) {
                $outboxFailed > 0 => self::STATE_FAILED,
                $openHolds > 0 || $outboxPending > 0 => self::STATE_DEGRADED,
                $totalRaw === 0 => self::STATE_UNKNOWN,
                default => self::STATE_HEALTHY,
            };

            return [
                'status' => $status,
                'total_raw_observations' => $totalRaw,
                'accepted_usage_records' => $accepted,
                'accepted_observations' => max(0, $totalRaw - $anomalies),
                'anomaly_observations' => $anomalies,
                'open_billing_anomaly_holds' => $openHolds,
                'outbox_pending' => $outboxPending,
                'outbox_failed' => $outboxFailed,
                'outbox_oldest_pending_seconds' => $outboxOldestPendingSeconds,
                'last_received_at_utc' => $lastReceived,
                'source' => 'mariadb_accounting_and_outbox_tables',
            ];
        } catch (Throwable) {
            return [
                'status' => self::STATE_UNKNOWN,
                'total_raw_observations' => 0,
                'accepted_usage_records' => 0,
                'accepted_observations' => 0,
                'anomaly_observations' => 0,
                'open_billing_anomaly_holds' => 0,
                'outbox_pending' => 0,
                'outbox_failed' => 0,
                'outbox_oldest_pending_seconds' => 0,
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

            $activeGrants = Schema::hasTable('quota_reservations')
                ? (int) DB::table('quota_reservations')->where('state', 'ACTIVE')->count()
                : 0;
            $unresolvedGrants = Schema::hasTable('quota_reservations')
                ? (int) DB::table('quota_reservations')->where('state', 'UNCERTAIN')->count()
                : 0;

            $pendingCoa = DB::table('coa_requests')->where('status', 'PENDING')->count();
            $oldestCoa = DB::table('coa_requests')->where('status', 'PENDING')->min('created_at_utc');
            $oldestCoaAge = is_string($oldestCoa) ? max(0, (int) Carbon::parse($oldestCoa, 'UTC')->diffInSeconds(now('UTC'))) : 0;

            $status = match (true) {
                $oldestCoaAge > 120 || $uncertain > 0 || $unresolvedGrants > 0 || $staleNoInterim > 0 => self::STATE_DEGRADED,
                ($active + $stopped) === 0 => self::STATE_UNKNOWN,
                default => self::STATE_HEALTHY,
            };

            return [
                'status' => $status,
                'active' => $active,
                'uncertain' => $uncertain,
                'stopped' => $stopped,
                'stale_active_over_30m' => $staleNoInterim,
                'coa_pending' => $pendingCoa,
                'coa_oldest_pending_seconds' => $oldestCoaAge,
                'active_grants' => $activeGrants,
                'unresolved_grants' => $unresolvedGrants,
                'source' => 'mariadb_roaming_sessions_and_reservations',
            ];
        } catch (Throwable) {
            return [
                'status' => self::STATE_UNKNOWN,
                'active' => 0,
                'uncertain' => 0,
                'stopped' => 0,
                'stale_active_over_30m' => 0,
                'active_grants' => 0,
                'unresolved_grants' => 0,
            ];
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
            $warnDepth = (int) config('wifi_roam.monitoring.queue_backlog_warn_threshold', 50);
            $warnAge = (int) config('wifi_roam.monitoring.queue_oldest_job_warn_seconds', 300);

            $status = match (true) {
                $failed > 0 => self::STATE_FAILED,
                $pending >= $warnDepth || $oldestAge >= $warnAge => self::STATE_DEGRADED,
                default => self::STATE_HEALTHY,
            };

            return [
                'status' => $status,
                'driver' => (string) config('queue.default', 'database'),
                'pending_jobs' => $pending,
                'failed_jobs' => $failed,
                'oldest_pending_seconds' => $oldestAge,
                'source' => 'mariadb_queue_tables',
            ];
        } catch (Throwable) {
            return ['status' => self::STATE_UNKNOWN, 'pending_jobs' => 0, 'failed_jobs' => 0, 'oldest_pending_seconds' => 0];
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
        $warnDisk = (float) config('wifi_roam.monitoring.disk_usage_warn_percent', 85.0);
        $critDisk = (float) config('wifi_roam.monitoring.disk_usage_critical_percent', 95.0);

        $status = match (true) {
            $usedPercent === null => self::STATE_UNKNOWN,
            $usedPercent >= $critDisk => self::STATE_FAILED,
            $usedPercent >= $warnDisk => self::STATE_DEGRADED,
            default => self::STATE_HEALTHY,
        };

        return [
            'status' => $status,
            'php_memory_bytes' => memory_get_usage(true),
            'php_peak_memory_bytes' => memory_get_peak_usage(true),
            'disk_free_bytes' => $diskFree !== false ? (int) $diskFree : null,
            'disk_total_bytes' => $diskTotal !== false ? (int) $diskTotal : null,
            'disk_used_percent' => $usedPercent,
            'source' => 'php_runtime_and_os_fs',
        ];
    }

    /**
     * Collect backup & binlog recovery evidence from authoritative MariaDB backup tables
     * (when present) and/or backup status manifest, keeping local vs. external statuses
     * and timestamps strictly separate. Never reports green from empty or unverified data.
     *
     * @return array<string, mixed>
     */
    private function collectBackupStatus(): array
    {
        $maxAgeHours = (int) config('wifi_roam.monitoring.backup_max_age_hours', 26);
        $binlogSummary = $this->collectBinlogChainIndicators();

        // 1. Prefer authoritative MariaDB backup_snapshots when snapshots exist.
        try {
            if (Schema::hasTable('backup_snapshots')) {
                $latestSnapshot = DB::table('backup_snapshots')
                    ->where('scope', 'FULL_DATABASE')
                    ->orderByDesc('id')
                    ->first();

                if ($latestSnapshot !== null) {
                    $localRaw = strtoupper((string) ($latestSnapshot->local_status ?? 'UNKNOWN'));
                    $externalRaw = strtoupper((string) ($latestSnapshot->external_status ?? 'UNKNOWN'));
                    $completedStr = $latestSnapshot->completed_at_utc !== null
                        ? (string) $latestSnapshot->completed_at_utc
                        : ($latestSnapshot->local_verified_at_utc !== null ? (string) $latestSnapshot->local_verified_at_utc : null);

                    $ageHours = null;
                    $fresh = false;
                    $completedIso = null;
                    if ($completedStr !== null && $completedStr !== '') {
                        $completedAt = Carbon::parse($completedStr, 'UTC');
                        $completedIso = $completedAt->toIso8601String();
                        $ageHours = round($completedAt->diffInMinutes(now('UTC')) / 60, 2);
                        $fresh = ! $completedAt->isFuture() && $ageHours <= $maxAgeHours;
                    }

                    $encrypted = str_contains(strtoupper((string) ($latestSnapshot->encryption_cipher ?? '')), 'AES-256');
                    $localSha = strtolower((string) ($latestSnapshot->local_sha256 ?? ''));
                    $externalSha = strtolower((string) ($latestSnapshot->external_sha256 ?? ''));
                    $checksumValid = preg_match('/^[a-f0-9]{64}$/D', $localSha) === 1;
                    $localEvidence = $checksumValid
                        && (int) ($latestSnapshot->size_bytes ?? 0) > 0
                        && (bool) ($latestSnapshot->is_retained ?? false)
                        && ! empty($latestSnapshot->local_path)
                        && $this->isFreshBackupEvidence($latestSnapshot->local_verified_at_utc, $maxAgeHours);
                    $externalEvidence = $localEvidence
                        && ! empty($latestSnapshot->external_file_id)
                        && ! empty($latestSnapshot->external_provider)
                        && preg_match('/^[a-f0-9]{64}$/D', $externalSha) === 1
                        && hash_equals($localSha, $externalSha)
                        && $this->isFreshBackupEvidence($latestSnapshot->external_verified_at_utc, $maxAgeHours);
                    $localStatus = match ($localRaw) {
                        'VERIFIED' => ! $fresh ? 'stale' : ($localEvidence ? 'verified' : 'unknown'),
                        'FAILED' => 'failed',
                        'PENDING' => 'pending',
                        default => 'unknown',
                    };
                    $externalStatus = match ($externalRaw) {
                        'VERIFIED' => ! $fresh ? 'stale' : ($externalEvidence ? 'verified' : 'unverified'),
                        'FAILED' => 'failed',
                        'PENDING' => 'pending',
                        'NOT_CONFIGURED', 'LOCAL_ONLY' => 'unverified',
                        default => 'unknown',
                    };

                    $computedStatus = match (true) {
                        $localStatus === 'failed' => 'failed',
                        ! $encrypted => 'unencrypted_violation',
                        $localStatus === 'stale' => 'stale',
                        $localStatus === 'verified' && $externalStatus === 'verified' => 'verified',
                        $localStatus === 'verified' => 'local_only',
                        $localStatus === 'pending' => 'pending',
                        default => 'unknown',
                    };

                    return [
                        'status' => $computedStatus,
                        'local_status' => $localStatus,
                        'local_verified_at_utc' => $latestSnapshot->local_verified_at_utc !== null ? (string) $latestSnapshot->local_verified_at_utc : null,
                        'external_status' => $externalStatus,
                        'external_verified_at_utc' => $latestSnapshot->external_verified_at_utc !== null ? (string) $latestSnapshot->external_verified_at_utc : null,
                        'last_backup_at_utc' => $completedIso,
                        'encrypted' => $encrypted,
                        'age_hours' => $ageHours,
                        'checksum_sha256_present' => $checksumValid,
                        'off_server_synced' => $externalStatus === 'verified',
                        'binlog_rpo_state' => $binlogSummary['state'],
                        'binlog_latest_age_minutes' => $binlogSummary['latest_age_minutes'],
                        'binlog_chain_broken_count' => $binlogSummary['chain_broken_count'],
                        'binlog_alert_required' => $binlogSummary['alert_required'],
                        'rpo_rto_certified' => false,
                        'source' => 'mariadb_backup_snapshots',
                    ];
                }
            }
        } catch (Throwable) {
            // Fall through to status manifest check below.
        }

        // 2. Fallback to backup status manifest written by backup scripts.
        $statusPath = (string) config('wifi_roam.backup_status_path', storage_path('app/backup_status.json'));

        if (! is_file($statusPath) || ! is_readable($statusPath)) {
            return [
                'status' => self::STATE_UNKNOWN,
                'local_status' => self::STATE_UNKNOWN,
                'local_verified_at_utc' => null,
                'external_status' => self::STATE_UNKNOWN,
                'external_verified_at_utc' => null,
                'last_backup_at_utc' => null,
                'encrypted' => null,
                'age_hours' => null,
                'off_server_synced' => false,
                'binlog_rpo_state' => $binlogSummary['state'],
                'binlog_latest_age_minutes' => $binlogSummary['latest_age_minutes'],
                'binlog_chain_broken_count' => $binlogSummary['chain_broken_count'],
                'binlog_alert_required' => $binlogSummary['alert_required'],
                'rpo_rto_certified' => false,
                'source' => 'backup_status_manifest_missing',
            ];
        }

        $raw = file_get_contents($statusPath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $completedTimestamp = is_array($decoded)
            ? ($decoded['completed_at_utc'] ?? $decoded['last_success_utc'] ?? null)
            : null;
        if (! is_array($decoded) || ! is_string($completedTimestamp) || trim($completedTimestamp) === '') {
            return [
                'status' => self::STATE_UNKNOWN,
                'local_status' => self::STATE_UNKNOWN,
                'local_verified_at_utc' => null,
                'external_status' => self::STATE_UNKNOWN,
                'external_verified_at_utc' => null,
                'last_backup_at_utc' => null,
                'encrypted' => null,
                'age_hours' => null,
                'off_server_synced' => false,
                'binlog_rpo_state' => $binlogSummary['state'],
                'binlog_latest_age_minutes' => $binlogSummary['latest_age_minutes'],
                'binlog_chain_broken_count' => $binlogSummary['chain_broken_count'],
                'binlog_alert_required' => $binlogSummary['alert_required'],
                'rpo_rto_certified' => false,
                'source' => 'backup_status_manifest_invalid',
            ];
        }

        try {
            $completedAt = Carbon::parse($completedTimestamp, 'UTC');
            $ageHours = round($completedAt->diffInMinutes(now('UTC')) / 60, 2);
            $encrypted = ($decoded['encrypted'] ?? null) === true;
            $rawStatus = strtolower((string) ($decoded['status'] ?? ''));
            $succeeded = in_array($rawStatus, ['success', 'ok'], true);
            $fresh = ! $completedAt->isFuture() && $ageHours <= $maxAgeHours;
            // A local status JSON is informational, not authenticated snapshot/readback evidence.
            // In particular, never make database failure look healthy by trusting this file.
            $localStatus = match (true) {
                ! $succeeded => 'failed',
                ! $encrypted => 'unencrypted_violation',
                ! $fresh => 'stale',
                default => self::STATE_UNKNOWN,
            };
            $externalStatus = $succeeded ? 'unverified' : 'failed';
            $computedStatus = $localStatus;

            return [
                'status' => $computedStatus,
                'local_status' => $localStatus,
                'local_verified_at_utc' => null,
                'external_status' => $externalStatus,
                'external_verified_at_utc' => null,
                'last_backup_at_utc' => $completedAt->toIso8601String(),
                'encrypted' => $encrypted,
                'age_hours' => $ageHours,
                'checksum_sha256_present' => preg_match('/^[a-f0-9]{64}$/Di', (string) ($decoded['sha256'] ?? $decoded['local_sha256'] ?? '')) === 1,
                'off_server_synced' => false,
                'binlog_rpo_state' => $binlogSummary['state'],
                'binlog_latest_age_minutes' => $binlogSummary['latest_age_minutes'],
                'binlog_chain_broken_count' => $binlogSummary['chain_broken_count'],
                'binlog_alert_required' => $binlogSummary['alert_required'],
                'rpo_rto_certified' => false,
                'source' => 'backup_status_manifest',
            ];
        } catch (Throwable) {
            return [
                'status' => self::STATE_UNKNOWN,
                'local_status' => self::STATE_UNKNOWN,
                'local_verified_at_utc' => null,
                'external_status' => self::STATE_UNKNOWN,
                'external_verified_at_utc' => null,
                'last_backup_at_utc' => null,
                'encrypted' => null,
                'age_hours' => null,
                'off_server_synced' => false,
                'binlog_rpo_state' => $binlogSummary['state'],
                'binlog_latest_age_minutes' => $binlogSummary['latest_age_minutes'],
                'binlog_chain_broken_count' => $binlogSummary['chain_broken_count'],
                'binlog_alert_required' => $binlogSummary['alert_required'],
                'rpo_rto_certified' => false,
                'source' => 'backup_status_manifest_parse_error',
            ];
        }
    }

    private function isFreshBackupEvidence(mixed $timestamp, int $maxAgeHours): bool
    {
        if (! is_string($timestamp) || trim($timestamp) === '') {
            return false;
        }
        try {
            $verifiedAt = Carbon::parse($timestamp, 'UTC');

            return ! $verifiedAt->isFuture() && $verifiedAt->diffInSeconds(now('UTC')) <= $maxAgeHours * 3600;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Collect MariaDB binlog checkpoint chain health & off-host verification status.
     *
     * @return array{state: string, latest_age_minutes: int|null, chain_broken_count: int, alert_required: bool}
     */
    private function collectBinlogChainIndicators(): array
    {
        try {
            if (! Schema::hasTable('backup_binlog_checkpoints')) {
                return [
                    'state' => 'UNKNOWN',
                    'latest_age_minutes' => null,
                    'chain_broken_count' => 0,
                    'alert_required' => false,
                ];
            }

            $rows = DB::table('backup_binlog_checkpoints')
                ->orderByDesc('id')
                ->limit(15)
                ->get();

            if ($rows->isEmpty()) {
                return [
                    'state' => 'NO_CHECKPOINTS_YET',
                    'latest_age_minutes' => null,
                    'chain_broken_count' => 0,
                    'alert_required' => false,
                ];
            }

            $brokenCount = $rows->filter(static fn (object $r): bool => ! (bool) $r->chain_valid)->count();
            $verified = $rows->filter(static fn (object $r): bool => strtoupper((string) $r->external_status) === 'VERIFIED' && (bool) $r->chain_valid)->values();

            if ($verified->isEmpty()) {
                return [
                    'state' => $brokenCount > 0 ? 'OFF_HOST_CHAIN_UNVERIFIED' : 'OFF_HOST_CHAIN_UNVERIFIED',
                    'latest_age_minutes' => null,
                    'chain_broken_count' => $brokenCount,
                    'alert_required' => true,
                ];
            }

            $targetMinutes = Schema::hasTable('backup_policies')
                ? (int) (DB::table('backup_policies')->value('rpo_target_minutes') ?? BackupAndRecoveryService::MAX_BINLOG_INTERVAL_MINUTES)
                : BackupAndRecoveryService::MAX_BINLOG_INTERVAL_MINUTES;

            $latestShipped = (string) ($verified[0]->shipped_at_utc ?? '');
            if ($latestShipped === '') {
                return [
                    'state' => 'UNKNOWN',
                    'latest_age_minutes' => null,
                    'chain_broken_count' => $brokenCount,
                    'alert_required' => true,
                ];
            }

            $ageMinutes = (int) Carbon::parse($latestShipped, 'UTC')->diffInMinutes(now('UTC'));
            $breached = $ageMinutes > $targetMinutes;

            return [
                'state' => $breached ? 'RPO_BREACHED' : ($brokenCount > 0 ? 'CHAIN_BROKEN' : 'WITHIN_TARGET'),
                'latest_age_minutes' => $ageMinutes,
                'chain_broken_count' => $brokenCount,
                'alert_required' => $breached || $brokenCount > 0,
            ];
        } catch (Throwable) {
            return [
                'state' => 'UNKNOWN',
                'latest_age_minutes' => null,
                'chain_broken_count' => 0,
                'alert_required' => true,
            ];
        }
    }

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
                    'status' => self::STATE_UNKNOWN,
                    'total_profiles' => 0,
                    'eligible_profiles' => 0,
                    'verified_profiles' => 0,
                    'pending_or_unverified_profiles' => 0,
                    'verification_error_profiles' => 0,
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
                ->whereIn('deployment_status', ['PENDING', 'STAGING', 'AWAITING_VERIFICATION', 'UNVERIFIED', 'RESTORE_PENDING'])
                ->count();
            $verificationErrors = (int) DB::table('router_hotspot_profiles')
                ->whereIn('deployment_status', ['AWAITING_VERIFICATION', 'UNVERIFIED', 'QUARANTINED'])
                ->count();
            $failed = (int) DB::table('router_hotspot_profiles')
                ->whereIn('deployment_status', ['FAILED', 'UNRECOVERED', 'ROLLBACK_FAILED', 'HALTED_CANARY_FAILED', 'QUARANTINED'])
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
                    ->whereIn('status', ['FAILED', 'AWAITING_VERIFICATION', 'PARTIAL', 'HALTED_CANARY_FAILED', 'ROLLBACK_FAILED'])
                    ->distinct('batch_uuid')
                    ->count('batch_uuid')
                : 0;

            $status = match (true) {
                $failed > 0 => self::STATE_FAILED,
                $drift > 0 || $verificationErrors > 0 || $missingBaseline > 0 => self::STATE_DEGRADED,
                $pending > 0 => self::STATE_PENDING,
                $total === 0 => self::STATE_UNKNOWN,
                default => self::STATE_HEALTHY,
            };

            return [
                'status' => $status,
                'total_profiles' => $total,
                'eligible_profiles' => $eligible,
                'verified_profiles' => $verified,
                'pending_or_unverified_profiles' => $pending,
                'verification_error_profiles' => $verificationErrors,
                'failed_profiles' => $failed,
                'drift_detected_profiles' => $drift,
                'missing_baseline_profiles' => $missingBaseline,
                'partial_batches_24h' => $partialBatches,
                'source' => 'mariadb_router_hotspot_profiles',
            ];
        } catch (Throwable) {
            return [
                'status' => self::STATE_UNKNOWN,
                'total_profiles' => 0,
                'eligible_profiles' => 0,
                'verified_profiles' => 0,
                'pending_or_unverified_profiles' => 0,
                'verification_error_profiles' => 0,
                'failed_profiles' => 0,
                'drift_detected_profiles' => 0,
                'missing_baseline_profiles' => 0,
                'partial_batches_24h' => 0,
            ];
        }
    }

    /**
     * Evaluate bounded, actionable, deduplicated operational alerts across all critical failure domains.
     *
     * @param  array<string, mixed>  $dbHealth
     * @param  array<string, mixed>  $radiusHealth
     * @param  array<string, mixed>  $routers
     * @param  array<string, mixed>  $sessions
     * @param  array<string, mixed>  $queue
     * @param  array<string, mixed>  $resources
     * @param  array<string, mixed>  $backup
     * @param  array<string, mixed>  $accounting
     * @param  array<string, mixed>  $loginPages
     * @return list<array{code: string, severity: string, category: string, state: string, message: string, message_ar: string, dedup_key: string}>
     */
    private function evaluateAlerts(
        array $dbHealth,
        array $radiusHealth,
        array $routers,
        array $sessions,
        array $queue,
        array $resources,
        array $backup,
        array $accounting,
        array $loginPages = [],
    ): array {
        $alerts = [];
        $warnDepth = (int) config('wifi_roam.monitoring.queue_backlog_warn_threshold', 50);
        $warnQueueAge = (int) config('wifi_roam.monitoring.queue_oldest_job_warn_seconds', 300);
        $warnOutboxAge = (int) config('wifi_roam.monitoring.outbox_oldest_warn_seconds', 300);
        $warnDisk = (float) config('wifi_roam.monitoring.disk_usage_warn_percent', 85.0);
        $critDisk = (float) config('wifi_roam.monitoring.disk_usage_critical_percent', 95.0);

        $push = static function (string $code, string $severity, string $category, string $state, string $message, string $messageAr) use (&$alerts): void {
            $alerts[$code] = [
                'code' => $code,
                'severity' => $severity,
                'category' => $category,
                'state' => $state,
                'message' => $message,
                'message_ar' => $messageAr,
                'dedup_key' => 'ops-alert:'.strtolower($code),
            ];
        };

        // 1. Database availability
        if (($dbHealth['status'] ?? 'unhealthy') !== self::STATE_HEALTHY) {
            $push(
                'DATABASE_UNAVAILABLE',
                'critical',
                'database',
                self::STATE_FAILED,
                'Authoritative MariaDB database probe failed.',
                'فشل فحص قاعدة البيانات الرئيسية MariaDB.',
            );
        }

        // 2. FreeRADIUS gateway failure / silent active routers
        $radiusStatus = (string) ($radiusHealth['status'] ?? self::STATE_UNKNOWN);
        $radiusTokenConfigured = (bool) ($radiusHealth['token_configured'] ?? false);
        if (! $radiusTokenConfigured) {
            $push(
                'RADIUS_GATEWAY_DEGRADED',
                'critical',
                'radius',
                self::STATE_DEGRADED,
                'FreeRADIUS internal gateway token is not configured; RADIUS authentication/accounting calls cannot be verified.',
                'رمز بوابة FreeRADIUS الداخلية غير مهيأ؛ تعذّر التحقق من طلبات المصادقة والمحاسبة.',
            );
        } elseif ($radiusStatus === self::STATE_DEGRADED || $radiusStatus === self::STATE_FAILED) {
            $push(
                'RADIUS_GATEWAY_DEGRADED',
                'critical',
                'radius',
                $radiusStatus,
                'FreeRADIUS gateway boundary reported degraded or failed status.',
                'أبلغت بوابة FreeRADIUS عن حالة متدهورة أو فاشلة.',
            );
        } elseif ((int) ($routers['active'] ?? 0) > 0 && (int) ($routers['reporting_last_15m'] ?? 0) === 0) {
            $push(
                'RADIUS_NO_RECENT_TRAFFIC',
                'warning',
                'radius',
                self::STATE_DEGRADED,
                sprintf('%d active router(s) registered with zero RADIUS accounting packets observed in the last 15 minutes.', (int) $routers['active']),
                sprintf('يوجد %d موجّه نشط دون أي حزم محاسبة RADIUS خلال آخر 15 دقيقة.', (int) $routers['active']),
            );
        }

        // 3. Queue failures & backlog delays
        if ((int) ($queue['failed_jobs'] ?? 0) > 0) {
            $count = (int) $queue['failed_jobs'];
            $push(
                'QUEUE_FAILED_JOBS',
                'warning',
                'queue',
                self::STATE_FAILED,
                sprintf('%d failed queue job(s) require inspection.', $count),
                sprintf('توجد %d مهمة فاشلة في طابور المعالجة تتطلب الفحص.', $count),
            );
        }

        if ((int) ($queue['pending_jobs'] ?? 0) >= $warnDepth) {
            $count = (int) $queue['pending_jobs'];
            $push(
                'QUEUE_BACKLOG_HIGH',
                'warning',
                'queue',
                self::STATE_DEGRADED,
                sprintf('Pending queue depth (%d) exceeds threshold (%d).', $count, $warnDepth),
                sprintf('تراكم المهام المعلقة (%d) تجاوز الحد المسموح (%d).', $count, $warnDepth),
            );
        }

        if ((int) ($queue['oldest_pending_seconds'] ?? 0) >= $warnQueueAge) {
            $age = (int) $queue['oldest_pending_seconds'];
            $push(
                'QUEUE_OLDEST_JOB_STALE',
                'warning',
                'queue',
                self::STATE_DEGRADED,
                sprintf('Oldest pending queue job has been waiting %d seconds (threshold %d s).', $age, $warnQueueAge),
                sprintf('أقدم مهمة معلقة في الطابور تنتظر منذ %d ثانية (الحد %d ثانية).', $age, $warnQueueAge),
            );
        }

        // 4. Unresolved grants & uncertain / stale sessions
        if ((int) ($sessions['uncertain'] ?? 0) > 0) {
            $count = (int) $sessions['uncertain'];
            $push(
                'UNRESOLVED_UNCERTAIN_SESSIONS',
                'warning',
                'roaming',
                self::STATE_DEGRADED,
                sprintf('%d session(s) are locked in UNCERTAIN state awaiting reconciliation.', $count),
                sprintf('توجد %d جلسة مقفلة بحالة UNCERTAIN بانتظار التسوية.', $count),
            );
        }

        if ((int) ($sessions['unresolved_grants'] ?? 0) > 0) {
            $count = (int) $sessions['unresolved_grants'];
            $push(
                'UNRESOLVED_QUOTA_RESERVATIONS',
                'warning',
                'roaming',
                self::STATE_DEGRADED,
                sprintf('%d global quota grant reservation(s) remain UNCERTAIN.', $count),
                sprintf('توجد %d حصة محجوزة بحالة غير محسومة UNCERTAIN.', $count),
            );
        }

        if ((int) ($sessions['stale_active_over_30m'] ?? 0) > 0) {
            $count = (int) $sessions['stale_active_over_30m'];
            $push(
                'ACCOUNTING_STALE_ACTIVE_SESSIONS',
                'warning',
                'accounting',
                self::STATE_DEGRADED,
                sprintf('%d active session(s) have received no Interim-Update for over 30 minutes.', $count),
                sprintf('توجد %d جلسة نشطة دون تحديث محاسبي Interim منذ أكثر من 30 دقيقة.', $count),
            );
        }

        // 5. Outbox delays / failures & financial anomaly holds (ACTIVE_HOLD)
        if ((int) ($accounting['outbox_failed'] ?? 0) > 0) {
            $count = (int) $accounting['outbox_failed'];
            $push(
                'OUTBOX_FAILED_EVENTS',
                'critical',
                'accounting',
                self::STATE_FAILED,
                sprintf('%d transactional outbox event(s) failed delivery.', $count),
                sprintf('فشل تسليم %d حدثًا في جدول outbox التبادلي.', $count),
            );
        }

        if ((int) ($accounting['outbox_oldest_pending_seconds'] ?? 0) >= $warnOutboxAge) {
            $age = (int) $accounting['outbox_oldest_pending_seconds'];
            $push(
                'OUTBOX_BACKLOG_DELAYED',
                'warning',
                'accounting',
                self::STATE_DEGRADED,
                sprintf('Oldest pending outbox event is delayed by %d seconds.', $age),
                sprintf('تأخر معالجة أقدم حدث معلق في outbox بمقدار %d ثانية.', $age),
            );
        }

        if ((int) ($accounting['open_billing_anomaly_holds'] ?? 0) > 0) {
            $count = (int) $accounting['open_billing_anomaly_holds'];
            $push(
                'OPEN_BILLING_ANOMALY_HOLDS',
                'warning',
                'finance',
                self::STATE_DEGRADED,
                sprintf('%d active billing anomaly hold(s) (ACTIVE_HOLD) require finance review.', $count),
                sprintf('يوجد %d تعليق شذوذ مالي نشط (ACTIVE_HOLD) يتطلب المراجعة المالية.', $count),
            );
        }

        // 6. Backup & off-host verification + binlog chain
        $backupStatus = (string) ($backup['status'] ?? self::STATE_UNKNOWN);
        $externalStatus = (string) ($backup['external_status'] ?? self::STATE_UNKNOWN);
        if ($backupStatus !== 'verified') {
            $push(
                'BACKUP_NOT_VERIFIED',
                in_array($backupStatus, ['failed', 'unencrypted_violation'], true) ? 'critical' : 'warning',
                'backup',
                in_array($backupStatus, ['failed', 'unencrypted_violation'], true) ? self::STATE_FAILED : self::STATE_DEGRADED,
                "Latest encrypted backup status is '{$backupStatus}' (local='".(string) ($backup['local_status'] ?? 'unknown')."', external='{$externalStatus}').",
                "حالة آخر نسخة احتياطية مشفرة هي '{$backupStatus}' (محلي: ".(string) ($backup['local_status'] ?? 'unknown')."، خارجي: {$externalStatus}).",
            );
        }

        if ($backupStatus === 'local_only' || ($externalStatus !== 'verified' && ($backup['local_status'] ?? '') === 'verified')) {
            $push(
                'BACKUP_OFF_HOST_UNVERIFIED',
                'warning',
                'backup',
                self::STATE_DEGRADED,
                "Local backup is verified but off-host backup evidence is '{$externalStatus}'; local-only copies do not prove off-host recoverability.",
                "النسخة المحلية موثّقة لكن دليل النسخ الخارجي بحالة '{$externalStatus}'؛ النسخة المحلية وحدها لا تُثبت قابلية الاسترداد خارج الخادم.",
            );
        }

        $binlogState = (string) ($backup['binlog_rpo_state'] ?? 'UNKNOWN');
        $binlogBroken = (int) ($backup['binlog_chain_broken_count'] ?? 0);
        if ($binlogBroken > 0) {
            $push(
                'BACKUP_BINLOG_CHAIN_BROKEN',
                'critical',
                'backup',
                self::STATE_FAILED,
                sprintf('%d MariaDB binlog checkpoint(s) have invalid chain integrity.', $binlogBroken),
                sprintf('توجد %d نقطة سجل ثنائي MariaDB بسلسلة تالفة أو غير صالحة.', $binlogBroken),
            );
        }
        if ($binlogState === 'RPO_BREACHED') {
            $push(
                'BACKUP_BINLOG_RPO_BREACH',
                'critical',
                'backup',
                self::STATE_FAILED,
                sprintf('Latest verified off-host binlog checkpoint age (%s min) exceeds RPO target.', (string) ($backup['binlog_latest_age_minutes'] ?? 'unknown')),
                sprintf('عمر آخر نقطة binlog خارجية موثقة (%s دقيقة) تجاوز هدف RPO.', (string) ($backup['binlog_latest_age_minutes'] ?? 'unknown')),
            );
        } elseif ($binlogState === 'OFF_HOST_CHAIN_UNVERIFIED') {
            $push(
                'BACKUP_BINLOG_OFF_HOST_UNVERIFIED',
                'warning',
                'backup',
                self::STATE_DEGRADED,
                'MariaDB binlog checkpoints exist locally but none have verified off-host chain integrity.',
                'توجد نقاط binlog محليًا فقط دون أي نقطة خارجية موثّقة السلسلة.',
            );
        }

        // 7. Storage pressure
        if (is_float($resources['disk_used_percent'] ?? null)) {
            $pct = $resources['disk_used_percent'];
            if ($pct >= $critDisk) {
                $push(
                    'DISK_USAGE_CRITICAL',
                    'critical',
                    'storage',
                    self::STATE_FAILED,
                    sprintf('Storage disk usage (%.2f%%) exceeds critical threshold (%.1f%%).', $pct, $critDisk),
                    sprintf('استهلاك مساحة التخزين (%.2f%%) تجاوز الحد الحرج (%.1f%%).', $pct, $critDisk),
                );
            } elseif ($pct >= $warnDisk) {
                $push(
                    'DISK_USAGE_HIGH',
                    'warning',
                    'storage',
                    self::STATE_DEGRADED,
                    sprintf('Storage disk usage (%.2f%%) exceeds warning threshold (%.1f%%).', $pct, $warnDisk),
                    sprintf('استهلاك مساحة التخزين (%.2f%%) تجاوز حد التحذير (%.1f%%).', $pct, $warnDisk),
                );
            }
        }

        // 8. HotSpot Login Page deployments, verification errors, drift, and missing baselines
        if ((int) ($loginPages['failed_profiles'] ?? 0) > 0) {
            $count = (int) $loginPages['failed_profiles'];
            $push(
                'LOGIN_PAGE_DEPLOYMENT_FAILED',
                'critical',
                'login_pages',
                self::STATE_FAILED,
                sprintf('%d HotSpot login page profile(s) are in failed, halted, or unrecovered state (LP-04).', $count),
                sprintf('توجد %d صفحة دخول HotSpot بحالة فشل أو توقف غير مستعاد (LP-04).', $count),
            );
        }

        if ((int) ($loginPages['verification_error_profiles'] ?? 0) > 0) {
            $count = (int) $loginPages['verification_error_profiles'];
            $push(
                'LOGIN_PAGE_VERIFICATION_ERROR',
                'warning',
                'login_pages',
                self::STATE_DEGRADED,
                sprintf('%d HotSpot login page profile(s) are unverified or quarantined pending read-back verification.', $count),
                sprintf('توجد %d صفحة دخول HotSpot غير موثّقة أو معزولة بانتظار التحقق القرائي.', $count),
            );
        }

        if ((int) ($loginPages['drift_detected_profiles'] ?? 0) > 0) {
            $count = (int) $loginPages['drift_detected_profiles'];
            $push(
                'LOGIN_PAGE_DRIFT_DETECTED',
                'warning',
                'login_pages',
                self::STATE_DEGRADED,
                sprintf('%d HotSpot login page profile(s) show external drift requiring review (LP-04).', $count),
                sprintf('توجد %d صفحة دخول HotSpot تُظهر انحرافًا خارجيًا يتطلب المراجعة (LP-04).', $count),
            );
        }

        if ((int) ($loginPages['missing_baseline_profiles'] ?? 0) > 0) {
            $count = (int) $loginPages['missing_baseline_profiles'];
            $push(
                'LOGIN_PAGE_MISSING_BASELINE',
                'warning',
                'login_pages',
                self::STATE_DEGRADED,
                sprintf('%d HotSpot login page profile(s) lack an encrypted original baseline snapshot.', $count),
                sprintf('توجد %d صفحة دخول HotSpot تفتقر إلى لقطة أساسية أصلية مشفّرة.', $count),
            );
        }

        return array_values($alerts);
    }
}
