<?php

declare(strict_types=1);

namespace App\Modules\Exports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Exports\Services\ScopedReportExportService;
use App\Modules\Exports\Services\VoucherPrintService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use RuntimeException;

final class ExportsPrintController extends Controller
{
    public function __construct(
        private readonly ScopedReportExportService $reportExports,
        private readonly VoucherPrintService $voucherPrint,
    ) {}

    public function exportReport(Request $request, string $reportType): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'format' => ['required', 'in:pdf,csv,xlsx,PDF,CSV,XLSX'],
            'ttl_minutes' => ['sometimes', 'integer', 'min:1', 'max:60'],
        ]);

        $filters = array_diff_key($request->all(), array_flip(['format', 'ttl_minutes']));

        try {
            $result = $this->reportExports->createReportExport(
                user: $user,
                reportType: $reportType,
                format: (string) $validated['format'],
                filters: $filters,
                ttlMinutes: (int) ($validated['ttl_minutes'] ?? ScopedReportExportService::DEFAULT_LINK_TTL_MINUTES),
            );
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', $e->getMessage(), 403, [], $request);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error('INVALID_EXPORT_REQUEST', $e->getMessage(), 422, [], $request);
        } catch (RuntimeException $e) {
            return $this->pdfRuntimeErrorResponse($e, $request);
        }

        return ApiResponse::ok($result, 201, $request);
    }

    public function downloadExport(Request $request, string $jobUuid): Response|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        // Prefer a header so current clients do not put secrets in URL/access logs.
        // Retain the legacy query parameter for existing authorized integrations.
        $headerTokens = $request->headers->all('X-Export-Download-Token');
        $headerToken = $request->headers->get('X-Export-Download-Token');
        $queryToken = $request->query('token');
        if (count($headerTokens) > 1 || ($queryToken !== null && ! is_string($queryToken))
            || ($headerToken !== null && $queryToken !== null)) {
            return ApiResponse::error('INVALID_DOWNLOAD_TOKEN', 'Provide exactly one signed download token.', 403, [], $request);
        }
        $token = $headerToken ?? $queryToken ?? '';
        if ($token === '' || strlen($token) > 128) {
            return ApiResponse::error('MISSING_DOWNLOAD_TOKEN', 'Signed download token is required.', 403, [], $request);
        }

        try {
            $file = $this->reportExports->retrieveForDownload($user, $jobUuid, $token);
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN_CROSS_TENANT', $e->getMessage(), 403, [], $request);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'EXPORT_LINK_EXPIRED') {
                return ApiResponse::error('EXPORT_LINK_EXPIRED', 'Export download link has expired.', 410, [], $request);
            }

            $safeMessage = $e->getMessage() === 'EXPORT_INTEGRITY_MISMATCH'
                ? 'Export artifact integrity verification failed.'
                : 'Export download could not be completed.';

            return ApiResponse::error('EXPORT_ERROR', $safeMessage, 500, [], $request);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error('NOT_FOUND', $e->getMessage(), 404, [], $request);
        }

        return response($file['binary'], 200, [
            'Content-Type' => $file['mime_type'],
            'Content-Disposition' => 'attachment; filename="'.$file['file_name'].'"',
            'X-Content-SHA256' => $file['content_sha256'],
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function printVouchers(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'batch_id' => ['required', 'integer', 'min:1'],
            'template' => ['sometimes', 'in:STANDARD_GRID_A4,THERMAL_80MM,COMPACT_CARD'],
            'include_pdf' => ['sometimes', 'boolean'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        try {
            $result = $this->voucherPrint->renderBatchPrint(
                actor: $user,
                batchId: (int) $validated['batch_id'],
                template: (string) ($validated['template'] ?? 'STANDARD_GRID_A4'),
                includePdf: (bool) ($validated['include_pdf'] ?? true),
                limit: (int) ($validated['limit'] ?? 50),
            );
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN_VOUCHER_PRINT', $e->getMessage(), 403, [], $request);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error('INVALID_PRINT_REQUEST', $e->getMessage(), 422, [], $request);
        } catch (RuntimeException $e) {
            return $this->pdfRuntimeErrorResponse($e, $request);
        }

        return ApiResponse::ok($result, 200, $request)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0')
            ->header('Referrer-Policy', 'no-referrer');
    }

    private function pdfRuntimeErrorResponse(RuntimeException $e, Request $request): JsonResponse
    {
        $msg = $e->getMessage();
        if (str_starts_with($msg, 'PDF_RENDERER_UNAVAILABLE:')) {
            return ApiResponse::error('PDF_RENDERER_UNAVAILABLE', $msg, 503, [], $request);
        }
        if (str_starts_with($msg, 'PDF_RENDERING_FAILED:')) {
            return ApiResponse::error('PDF_RENDERING_FAILED', $msg, 503, [], $request);
        }

        return ApiResponse::error('EXPORT_RENDER_ERROR', $msg, 500, [], $request);
    }
}
