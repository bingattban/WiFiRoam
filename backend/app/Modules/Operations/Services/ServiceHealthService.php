<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class ServiceHealthService
{
    /**
     * Minimal process liveness check (no external dependencies, zero secrets).
     *
     * @return array<string, mixed>
     */
    public function liveness(): array
    {
        return [
            'service' => 'wifi-roam',
            'status' => 'alive',
            'timestamp_utc' => now('UTC')->toIso8601String(),
        ];
    }

    /**
     * Public readiness check verifying authoritative MariaDB + storage writability (zero secrets).
     *
     * @return array{http_status: int, data: array<string, mixed>}
     */
    public function readiness(): array
    {
        $dbProbe = $this->probeDatabase();
        $storageWritable = is_writable(storage_path('logs')) && is_writable(storage_path('framework'));
        $ready = $dbProbe['status'] === 'healthy' && $storageWritable;

        return [
            'http_status' => $ready ? 200 : 503,
            'data' => [
                'service' => 'wifi-roam',
                'status' => $ready ? 'ok' : 'degraded',
                'database' => $dbProbe['status'] === 'healthy' ? 'ok' : 'unavailable',
                'storage' => $storageWritable ? 'ok' : 'unavailable',
                'default_currency' => config('wifi_roam.default_currency', 'YER'),
                'accounting_timezone' => config('wifi_roam.accounting_timezone', 'Asia/Aden'),
            ],
        ];
    }

    /**
     * Protected deep service diagnostics for authorized operators (Phase 24.1).
     * Distinguishes running vs. functioning services and reports explicit unknown/disabled states.
     *
     * @return array{http_status: int, overall_status: string, observed_at_utc: string, services: array<string, array<string, mixed>>}
     */
    public function deepDiagnostics(): array
    {
        $observedAt = now('UTC')->toIso8601String();

        $services = [
            'mariadb' => $this->probeDatabase(),
            'laravel_app' => $this->probeLaravelApp(),
            'queue_workers' => $this->probeQueueWorkers(),
            'freeradius' => $this->probeFreeRadiusBoundary(),
            'valkey_cache' => $this->probeOptionalValkey(),
            'nginx_php_fpm' => $this->probeWebRuntime(),
        ];

        $overall = 'healthy';
        foreach (['mariadb', 'laravel_app'] as $critical) {
            if ($services[$critical]['status'] === 'unhealthy') {
                $overall = 'unhealthy';
                break;
            }
        }

        if ($overall === 'healthy') {
            foreach ($services as $svc) {
                if (in_array($svc['status'], ['degraded', 'unhealthy'], true)) {
                    $overall = 'degraded';
                    break;
                }
            }
        }

        return [
            'http_status' => $overall === 'unhealthy' ? 503 : 200,
            'overall_status' => $overall,
            'observed_at_utc' => $observedAt,
            'services' => $services,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function probeDatabase(): array
    {
        $t0 = hrtime(true);

        try {
            DB::select('SELECT 1');
            $latencyMs = round((hrtime(true) - $t0) / 1e6, 2);

            return [
                'status' => 'healthy',
                'driver' => DB::getDriverName(),
                'latency_ms' => $latencyMs,
                'source' => 'live_sql_probe',
                'observed_at_utc' => now('UTC')->toIso8601String(),
            ];
        } catch (Throwable) {
            return [
                'status' => 'unhealthy',
                'driver' => (string) config('database.default', 'unknown'),
                'latency_ms' => round((hrtime(true) - $t0) / 1e6, 2),
                'source' => 'live_sql_probe',
                'observed_at_utc' => now('UTC')->toIso8601String(),
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function probeLaravelApp(): array
    {
        $logsWritable = is_writable(storage_path('logs'));
        $cacheWritable = is_writable(storage_path('framework/cache'));
        $healthy = $logsWritable && $cacheWritable;

        return [
            'status' => $healthy ? 'healthy' : 'unhealthy',
            'php_version' => PHP_VERSION,
            'logs_writable' => $logsWritable,
            'cache_writable' => $cacheWritable,
            'source' => 'runtime_probe',
            'observed_at_utc' => now('UTC')->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function probeQueueWorkers(): array
    {
        $driver = (string) config('queue.default', 'sync');
        $warnDepth = (int) config('wifi_roam.monitoring.queue_backlog_warn_threshold', 50);
        $warnAge = (int) config('wifi_roam.monitoring.queue_oldest_job_warn_seconds', 300);

        try {
            $pending = Schema::hasTable('jobs') ? (int) DB::table('jobs')->count() : 0;
            $failed = Schema::hasTable('failed_jobs') ? (int) DB::table('failed_jobs')->count() : 0;
            $oldestCreatedAt = Schema::hasTable('jobs') ? DB::table('jobs')->min('created_at') : null;
            $oldestAgeSeconds = is_numeric($oldestCreatedAt)
                ? max(0, time() - (int) $oldestCreatedAt)
                : 0;

            $status = 'healthy';
            if ($failed > 0 || $pending >= $warnDepth || $oldestAgeSeconds >= $warnAge) {
                $status = 'degraded';
            }

            return [
                'status' => $status,
                'driver' => $driver,
                'pending_jobs' => $pending,
                'failed_jobs' => $failed,
                'oldest_pending_seconds' => $oldestAgeSeconds,
                'source' => 'mariadb_queue_tables',
                'observed_at_utc' => now('UTC')->toIso8601String(),
            ];
        } catch (Throwable) {
            return [
                'status' => 'unknown',
                'driver' => $driver,
                'source' => 'mariadb_queue_tables',
                'observed_at_utc' => now('UTC')->toIso8601String(),
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function probeFreeRadiusBoundary(): array
    {
        $tokenConfigured = trim((string) config('wifi_roam.radius_internal_token', '')) !== '';

        try {
            $lastObservation = Schema::hasTable('raw_accounting_observations')
                ? DB::table('raw_accounting_observations')->max('received_at_utc')
                : null;

            if (! $tokenConfigured) {
                return [
                    'status' => 'degraded',
                    'token_configured' => false,
                    'last_packet_received_at_utc' => $lastObservation,
                    'source' => 'radius_gateway_boundary',
                    'observed_at_utc' => now('UTC')->toIso8601String(),
                ];
            }

            return [
                'status' => $lastObservation !== null ? 'healthy' : 'unknown',
                'token_configured' => true,
                'last_packet_received_at_utc' => $lastObservation,
                'source' => 'radius_gateway_boundary',
                'observed_at_utc' => now('UTC')->toIso8601String(),
            ];
        } catch (Throwable) {
            return [
                'status' => 'unknown',
                'token_configured' => $tokenConfigured,
                'source' => 'radius_gateway_boundary',
                'observed_at_utc' => now('UTC')->toIso8601String(),
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function probeOptionalValkey(): array
    {
        $cacheDriver = (string) config('cache.default', 'database');
        $queueDriver = (string) config('queue.default', 'database');
        $enabled = $cacheDriver === 'redis' || $queueDriver === 'redis';

        if (! $enabled) {
            return [
                'status' => 'disabled',
                'cache_driver' => $cacheDriver,
                'queue_driver' => $queueDriver,
                'source' => 'config_inspection',
                'observed_at_utc' => now('UTC')->toIso8601String(),
            ];
        }

        $t0 = hrtime(true);

        try {
            Redis::connection()->command('ping');

            return [
                'status' => 'healthy',
                'latency_ms' => round((hrtime(true) - $t0) / 1e6, 2),
                'source' => 'valkey_ping_probe',
                'observed_at_utc' => now('UTC')->toIso8601String(),
            ];
        } catch (Throwable) {
            return [
                'status' => 'unhealthy',
                'latency_ms' => round((hrtime(true) - $t0) / 1e6, 2),
                'source' => 'valkey_ping_probe',
                'observed_at_utc' => now('UTC')->toIso8601String(),
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function probeWebRuntime(): array
    {
        $sapi = PHP_SAPI;
        $isFpm = str_contains($sapi, 'fpm');

        return [
            'status' => $isFpm ? 'healthy' : 'unknown',
            'php_sapi' => $sapi,
            'note' => $isFpm
                ? 'Running under PHP-FPM behind reverse proxy.'
                : 'Not running under PHP-FPM (CLI/test runtime); live Nginx/PHP-FPM verification requires VPS deployment.',
            'source' => 'sapi_inspection',
            'observed_at_utc' => now('UTC')->toIso8601String(),
        ];
    }
}
