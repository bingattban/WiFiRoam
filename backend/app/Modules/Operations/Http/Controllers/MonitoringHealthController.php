<?php

declare(strict_types=1);

namespace App\Modules\Operations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Operations\Services\OperationsMetricsService;
use App\Modules\Operations\Services\ServiceHealthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MonitoringHealthController extends Controller
{
    public function __construct(
        private readonly ServiceHealthService $healthService,
        private readonly OperationsMetricsService $metricsService,
    ) {}

    public function health(): JsonResponse
    {
        $result = $this->healthService->readiness();

        return response()->json([
            'data' => $result['data'],
            'meta' => [
                'timestamp_utc' => now('UTC')->toIso8601String(),
            ],
        ], $result['http_status']);
    }

    public function live(): JsonResponse
    {
        return response()->json([
            'data' => $this->healthService->liveness(),
        ]);
    }

    public function ready(): JsonResponse
    {
        $result = $this->healthService->readiness();

        return response()->json([
            'data' => $result['data'],
            'meta' => [
                'timestamp_utc' => now('UTC')->toIso8601String(),
            ],
        ], $result['http_status']);
    }

    public function deepHealth(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->hasAnyRole(['super_admin', 'network_ops'])) {
            return response()->json([
                'error' => [
                    'code' => 'FORBIDDEN_MONITORING_ACCESS',
                    'message' => 'Only super administrators or network operators may access deep service diagnostics.',
                ],
            ], 403);
        }

        $result = $this->healthService->deepDiagnostics();

        return response()->json([
            'data' => [
                'overall_status' => $result['overall_status'],
                'observed_at_utc' => $result['observed_at_utc'],
                'services' => $result['services'],
            ],
        ], $result['http_status']);
    }

    public function metrics(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->hasAnyRole(['super_admin', 'network_ops', 'finance_admin'])) {
            return response()->json([
                'error' => [
                    'code' => 'FORBIDDEN_MONITORING_ACCESS',
                    'message' => 'Authorized operations role required to view operational metrics.',
                ],
            ], 403);
        }

        return response()->json([
            'data' => $this->metricsService->collect(),
        ]);
    }

    public function prometheus(Request $request): Response|JsonResponse
    {
        $authorized = false;
        $user = $request->user('sanctum');
        if ($user instanceof User && $user->hasAnyRole(['super_admin', 'network_ops'])) {
            $authorized = true;
        }

        $configuredToken = trim((string) config('wifi_roam.metrics_scrape_token', ''));
        $providedToken = (string) $request->header('X-Metrics-Scrape-Token', '');
        if (! $authorized && $configuredToken !== '' && $providedToken !== '' && hash_equals($configuredToken, $providedToken)) {
            $authorized = true;
        }

        if (! $authorized) {
            return response()->json([
                'error' => [
                    'code' => 'UNAUTHORIZED_METRICS_SCRAPE',
                    'message' => 'Protected monitoring credentials required.',
                ],
            ], 401);
        }

        return response($this->metricsService->toPrometheusText(), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
        ]);
    }

    public function launchReadiness(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->hasAnyRole(['super_admin', 'network_ops', 'finance_admin'])) {
            return response()->json([
                'error' => [
                    'code' => 'FORBIDDEN_MONITORING_ACCESS',
                    'message' => 'Authorized administrative role required.',
                ],
            ], 403);
        }

        $nowUtc = now('UTC');
        $maxBackupHours = max(1, (int) config('wifi_roam.monitoring.backup_max_age_hours', 8));
        $rpoMinutes = max(1, (int) config('wifi_roam.backup_policy.rpo_target_minutes', 15));

        // 1. Local Encrypted Backup
        $localStatus = 'BLOCKED';
        $localDetailAr = 'لا توجد نسخة احتياطية محلية مشفرة مسجلة بعد.';
        $localDetailEn = 'No verified local encrypted backup recorded yet.';
        if (Schema::hasTable('backup_snapshots')) {
            $latestSnap = DB::table('backup_snapshots')
                ->whereIn('status', ['VERIFIED', 'COMPLETED'])
                ->orderByDesc('id')
                ->first();
            if ($latestSnap && $latestSnap->created_at) {
                $ageHours = Carbon::parse((string) $latestSnap->created_at, 'UTC')->diffInMinutes($nowUtc) / 60;
                $localStatus = $ageHours <= $maxBackupHours ? 'READY' : 'WARN';
                $ageFmt = number_format($ageHours, 1, '.', '');
                $localDetailAr = "آخر نسخة محلية قبل {$ageFmt} ساعة (الحد {$maxBackupHours} ساعات).";
                $localDetailEn = "Latest local backup {$ageFmt}h ago (threshold {$maxBackupHours}h).";
            }
        }

        // 2. Google Drive Off-Site Backup
        $driveStatus = 'WARN';
        $driveDetailAr = 'حساب Google Drive للنسخ الخارجي غير مربوط بعد.';
        $driveDetailEn = 'Google Drive off-site backup is not connected yet.';
        if (Schema::hasTable('backup_provider_connections')) {
            $conn = DB::table('backup_provider_connections')
                ->where('provider', 'google_drive')
                ->orderByDesc('id')
                ->first();
            if ($conn && (string) ($conn->status ?? '') === 'CONNECTED') {
                $driveStatus = 'READY';
                $driveDetailAr = 'Google Drive متصل ومهيأ للنسخ الاحتياطي الخارجي.';
                $driveDetailEn = 'Google Drive is connected for off-site backups.';
            }
        }

        // 3. MariaDB Binlog RPO
        $binlogStatus = 'WARN';
        $binlogDetailAr = 'لم يُسجَّل ترحيل binlog حديث بعد.';
        $binlogDetailEn = 'No recent binlog shipping recorded yet.';
        if (Schema::hasTable('backup_binlog_archives')) {
            $latestBinlog = DB::table('backup_binlog_archives')->orderByDesc('id')->first();
            if ($latestBinlog && ($latestBinlog->shipped_at_utc ?? $latestBinlog->created_at)) {
                $ts = (string) ($latestBinlog->shipped_at_utc ?? $latestBinlog->created_at);
                $ageMin = Carbon::parse($ts, 'UTC')->diffInMinutes($nowUtc);
                $binlogStatus = $ageMin <= $rpoMinutes ? 'READY' : 'WARN';
                $binlogDetailAr = "عمر آخر binlog: {$ageMin} دقيقة (هدف RPO: {$rpoMinutes} دقيقة).";
                $binlogDetailEn = "Latest binlog age: {$ageMin}m (RPO target: {$rpoMinutes}m).";
            }
        }

        // 4. SMTP Mail Readiness (zero secret exposure)
        $mailer = strtolower(trim((string) config('mail.default', 'log')));
        $smtpHost = trim((string) config('mail.mailers.smtp.host', ''));
        $fromAddr = trim((string) config('mail.from.address', ''));
        $isProdMailer = ! in_array($mailer, ['log', 'array', ''], true);
        $smtpReady = $isProdMailer && $fromAddr !== '' && ($mailer !== 'smtp' || ($smtpHost !== '' && $smtpHost !== '127.0.0.1' && $smtpHost !== 'localhost'));
        $smtpStatus = $smtpReady ? 'READY' : 'WARN';
        $smtpDetailAr = $smtpReady
            ? "البريد مهيأ للإنتاج عبر {$mailer}."
            : "المرسل الحالي ({$mailer}) للتطوير/الاختبار؛ اضبط SMTP قبل الإطلاق.";
        $smtpDetailEn = $smtpReady
            ? "Production mailer configured ({$mailer})."
            : "Current mailer ({$mailer}) is non-production; configure SMTP before launch.";

        // 5. Router Heartbeat & Online Status
        $routerStatus = 'WARN';
        $routerDetailAr = 'لا توجد أجهزة MikroTik مسجلة في النظام بعد.';
        $routerDetailEn = 'No MikroTik routers registered yet.';
        if (Schema::hasTable('routers')) {
            $totalRouters = (int) DB::table('routers')->count();
            $onlineRouters = (int) DB::table('routers')
                ->where('availability_state', 'ONLINE')
                ->count();
            if ($totalRouters > 0) {
                $routerStatus = $onlineRouters > 0 ? 'READY' : 'BLOCKED';
                $routerDetailAr = "متصل {$onlineRouters} من أصل {$totalRouters} راوتر MikroTik.";
                $routerDetailEn = "{$onlineRouters} of {$totalRouters} MikroTik routers online.";
            }
        }

        $indicators = [
            [
                'key' => 'local_backup',
                'status' => $localStatus,
                'label_ar' => 'النسخ الاحتياطي المحلي المشفر',
                'label_en' => 'Local Encrypted Backup',
                'detail_ar' => $localDetailAr,
                'detail_en' => $localDetailEn,
            ],
            [
                'key' => 'google_drive_backup',
                'status' => $driveStatus,
                'label_ar' => 'النسخ الخارجي (Google Drive)',
                'label_en' => 'Off-Site Backup (Google Drive)',
                'detail_ar' => $driveDetailAr,
                'detail_en' => $driveDetailEn,
            ],
            [
                'key' => 'binlog_rpo',
                'status' => $binlogStatus,
                'label_ar' => 'عمر سجل التغييرات (Binlog RPO)',
                'label_en' => 'Binlog RPO Age',
                'detail_ar' => $binlogDetailAr,
                'detail_en' => $binlogDetailEn,
            ],
            [
                'key' => 'smtp_readiness',
                'status' => $smtpStatus,
                'label_ar' => 'جاهزية البريد (SMTP / OTP)',
                'label_en' => 'Mail / SMTP Readiness',
                'detail_ar' => $smtpDetailAr,
                'detail_en' => $smtpDetailEn,
            ],
            [
                'key' => 'router_heartbeat',
                'status' => $routerStatus,
                'label_ar' => 'حالة اتصال أجهزة MikroTik',
                'label_en' => 'MikroTik Router Heartbeat',
                'detail_ar' => $routerDetailAr,
                'detail_en' => $routerDetailEn,
            ],
        ];

        $overallReady = collect($indicators)->every(static fn (array $item): bool => $item['status'] === 'READY');

        return response()->json([
            'data' => [
                'overall_ready' => $overallReady,
                'observed_at_utc' => $nowUtc->toIso8601String(),
                'indicators' => $indicators,
            ],
        ]);
    }
}
