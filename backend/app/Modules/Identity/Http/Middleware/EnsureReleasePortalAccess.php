<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureReleasePortalAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $path = $request->path();
        $layer = $user instanceof User && $user->isActiveAccount() ? $user->portalLayer() : null;

        if ($path === 'api/v1/auth/logout') {
            return $next($request);
        }

        if ($layer === null) {
            return ApiResponse::error('PORTAL_ACCESS_DISABLED', 'Account access is disabled in this release.', 403, [], $request);
        }

        if ((str_starts_with($path, 'api/v1/agent/') || $path === 'api/v1/admin/sales/agents' || str_starts_with($path, 'api/v1/admin/sales/agents/'))
            && config('wifi_roam.release_access.agent_sales_enabled', false) !== true) {
            return ApiResponse::error('FEATURE_DEFERRED', 'Agent sales are disabled in this release.', 403, [], $request);
        }
        if (str_starts_with($path, 'api/v1/customer/') && config('wifi_roam.release_access.customer_accounts_enabled', true) !== true) {
            return ApiResponse::error('FEATURE_DEFERRED', 'Customer accounts are disabled in this release.', 403, [], $request);
        }

        if ($layer === 'CUSTOMER') {
            $security = ($request->isMethod('GET') && $path === 'api/v1/auth/me')
                || ($request->isMethod('POST') && in_array($path, [
                    'api/v1/auth/password',
                    'api/v1/auth/mfa/enroll',
                    'api/v1/auth/mfa/confirm',
                    'api/v1/auth/email/verification/request',
                    'api/v1/auth/email/verification/confirm',
                    'api/v1/auth/legal/accept',
                ], true));
            $customerApi = str_starts_with($path, 'api/v1/customer/');
            $notifications = ($request->isMethod('GET') && $path === 'api/v1/notifications')
                || (($request->isMethod('GET') || $request->isMethod('PUT')) && $path === 'api/v1/notifications/rules')
                || ($request->isMethod('POST') && (bool) preg_match('#^api/v1/notifications/\d+/read$#', $path));

            if (! $security && ! $customerApi && ! $notifications) {
                return ApiResponse::error('FORBIDDEN', 'Customer accounts are strictly restricted to customer self-service operations.', 403, [], $request);
            }
        }

        if ($layer === 'PARTNER_READ_ONLY') {
            // Scoped reads, self-service account security, report copies, and request intake only.
            $security = ($request->isMethod('GET') && $path === 'api/v1/auth/me')
                || ($request->isMethod('POST') && in_array($path, [
                    'api/v1/auth/password',
                    'api/v1/auth/mfa/enroll',
                    'api/v1/auth/mfa/confirm',
                    'api/v1/auth/email/verification/request',
                    'api/v1/auth/email/verification/confirm',
                    'api/v1/auth/legal/accept',
                ], true));
            $read = ($request->isMethod('GET') || $request->isMethod('HEAD')) && (
                str_starts_with($path, 'api/v1/partner/')
                || str_starts_with($path, 'api/v1/partners/')
                || str_starts_with($path, 'api/v1/reports/')
                || str_starts_with($path, 'api/v1/exports/jobs/')
                || in_array($path, ['api/v1/notifications', 'api/v1/notifications/rules', 'api/v1/operations/anomalies'], true)
            );
            $export = $request->isMethod('POST') && ($path === 'api/v1/exports/statements'
                || str_starts_with($path, 'api/v1/exports/reports/')
                || (bool) preg_match('#^api/v1/exports/jobs/[a-fA-F0-9-]{36}/download-ticket$#D', $path));

            $intake = $request->isMethod('POST') && in_array($path, [
                'api/v1/partner/change-requests', 'api/v1/partner/support-tickets',
            ], true);

            if (! $security && ! $read && ! $export && ! $intake) {
                return ApiResponse::error('FORBIDDEN', 'Partner access is read-only in this release.', 403, [], $request);
            }
        }

        return $next($request);
    }
}
