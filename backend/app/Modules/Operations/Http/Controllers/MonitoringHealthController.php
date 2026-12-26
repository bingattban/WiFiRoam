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
        if ($providedToken === '') {
            $providedToken = (string) ($request->bearerToken() ?? '');
        }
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
}
