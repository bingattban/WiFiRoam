<?php

declare(strict_types=1);

namespace App\Modules\Operations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Services\CurrentIdentityAccessGate;
use App\Modules\Identity\Services\IdentityReadiness;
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
        private readonly CurrentIdentityAccessGate $identityGate,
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
        if (! $user instanceof User || ! $user->canReadOperationsMetrics()) {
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
        // 1. Dedicated read-only machine scrape token (strictly separated from human user tokens).
        $configuredToken = trim((string) config('wifi_roam.metrics_scrape_token', ''));
        $scrapeHeader = (string) $request->header('X-Metrics-Scrape-Token', '');

        if ($scrapeHeader !== '') {
            if ($configuredToken !== '' && hash_equals($configuredToken, $scrapeHeader)) {
                return $this->prometheusResponse();
            }

            return $this->unauthorizedMetricsScrape();
        }

        $bearerToken = (string) ($request->bearerToken() ?? '');
        if ($configuredToken !== '' && $bearerToken !== '' && hash_equals($configuredToken, $bearerToken)) {
            return $this->prometheusResponse();
        }

        // 2. Human Sanctum bearer path: enforce identical release, MFA, readiness, ability, and role gates.
        $user = $request->user('sanctum');
        if (! $user instanceof User) {
            return $this->unauthorizedMetricsScrape();
        }

        $layer = $user->isActiveAccount() ? $user->portalLayer() : null;
        if ($layer === null) {
            return response()->json([
                'error' => [
                    'code' => 'PORTAL_ACCESS_DISABLED',
                    'message' => 'Account access is disabled in this release.',
                ],
            ], 403);
        }

        if ($layer !== 'ADMINISTRATION') {
            return response()->json([
                'error' => [
                    'code' => 'FORBIDDEN_MONITORING_ACCESS',
                    'message' => 'Authorized operations role required to scrape metrics.',
                ],
            ], 403);
        }

        $violation = $this->identityGate->violation($user);
        if ($violation !== null) {
            return response()->json(['error' => $violation], 403);
        }

        if (IdentityReadiness::enforced()) {
            $state = IdentityReadiness::state($user);
            if ($state['email_required'] || $state['terms_required']) {
                return response()->json([
                    'error' => [
                        'code' => 'IDENTITY_READINESS_REQUIRED',
                        'message' => 'Complete the server-required identity checks.',
                    ],
                ], 403);
            }
        }

        $hasAllowedRole = $user->hasAnyRole(['super_admin', 'network_ops']);
        $hasAllowedAbility = $user->tokenCan('*') || $user->tokenCan('super_admin') || $user->tokenCan('network_ops');

        if (! $hasAllowedRole || ! $hasAllowedAbility) {
            return response()->json([
                'error' => [
                    'code' => 'FORBIDDEN_MONITORING_ACCESS',
                    'message' => 'Authorized operations role required to scrape metrics.',
                ],
            ], 403);
        }

        return $this->prometheusResponse();
    }

    private function prometheusResponse(): Response
    {
        return response($this->metricsService->toPrometheusText(), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
        ]);
    }

    private function unauthorizedMetricsScrape(): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => 'UNAUTHORIZED_METRICS_SCRAPE',
                'message' => 'Protected monitoring credentials required.',
            ],
        ], 401);
    }
}
