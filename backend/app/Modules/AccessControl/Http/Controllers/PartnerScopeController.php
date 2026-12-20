<?php

declare(strict_types=1);

namespace App\Modules\AccessControl\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PartnerScopeController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function summary(Request $request, int $partnerId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->canAccessPartner($partnerId)) {
            $this->audit->record(
                action: 'access.cross_tenant_denied',
                actorUserId: $user->id,
                actorRole: $user->roleSlugs()[0] ?? null,
                partnerId: $partnerId,
                reasonCode: 'TENANT_ISOLATION_VIOLATION',
                request: $request,
            );

            return ApiResponse::error(
                'FORBIDDEN_TENANT_SCOPE',
                'You are not authorized to access this partner scope.',
                403,
                [],
                $request,
            );
        }

        return ApiResponse::ok([
            'partner_id' => $partnerId,
            'access_scope' => $user->hasGlobalTenantAccess() ? 'GLOBAL' : 'PARTNER_TENANT',
            'read_only_finance' => ! $user->canManageFinance(),
        ], 200, $request);
    }
}
