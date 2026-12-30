<?php

declare(strict_types=1);

namespace App\Modules\Operations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Exports\Services\BackgroundReportSchedulerService;
use App\Modules\Operations\Services\DiscoveryAndAnomalyVisibilityService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class DiscoveryAndAsyncExportsController extends Controller
{
    public function __construct(
        private readonly DiscoveryAndAnomalyVisibilityService $discovery,
        private readonly BackgroundReportSchedulerService $scheduler,
    ) {}

    public function publicDiscovery(Request $request): JsonResponse
    {
        $search = $request->query('search');

        return ApiResponse::ok(
            $this->discovery->publicDiscovery(is_string($search) ? $search : null),
            200,
            $request,
        );
    }

    public function anomalyVisibility(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $result = $this->discovery->anomalyVisibility($user, $request->query());
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', $e->getMessage(), 403, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function enqueueAsyncReport(Request $request, string $reportType): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'format' => ['required', 'in:pdf,xlsx,PDF,XLSX'],
            'idempotency_key' => ['required', 'string', 'max:120'],
            'retention_days' => ['sometimes', 'integer', 'min:1', 'max:90'],
        ]);

        $filters = array_diff_key($request->all(), array_flip(['format', 'idempotency_key', 'retention_days']));

        try {
            $result = $this->scheduler->enqueue(
                user: $user,
                reportType: $reportType,
                format: (string) $validated['format'],
                filters: $filters,
                idempotencyKey: (string) $validated['idempotency_key'],
                retentionDays: (int) ($validated['retention_days'] ?? BackgroundReportSchedulerService::DEFAULT_RETENTION_DAYS),
            );
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', $e->getMessage(), 403, [], $request);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error('INVALID_ASYNC_EXPORT', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, $result['deduplicated'] ? 200 : 202, $request);
    }

    public function issueExportDownloadTicket(Request $request, string $jobUuid): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        try {
            $ticket = $this->scheduler->issueDownloadTicket($user, $jobUuid);
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN_CROSS_TENANT', $e->getMessage(), 403, [], $request);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error('EXPORT_NOT_READY', $e->getMessage(), 422, [], $request);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'EXPORT_LINK_EXPIRED') {
                return ApiResponse::error('EXPORT_LINK_EXPIRED', 'Export download period has expired.', 410, [], $request);
            }
            throw $e;
        }

        return ApiResponse::ok($ticket, 200, $request)
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function showExportJobStatus(Request $request, string $jobUuid): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $status = $this->scheduler->getJobStatus($user, $jobUuid);
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN_CROSS_TENANT', $e->getMessage(), 403, [], $request);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error('NOT_FOUND', $e->getMessage(), 404, [], $request);
        }

        return ApiResponse::ok($status, 200, $request);
    }
}
