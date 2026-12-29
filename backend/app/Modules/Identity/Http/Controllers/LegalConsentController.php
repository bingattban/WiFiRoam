<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Services\IdentityReadiness;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class LegalConsentController
{
    public function accept(Request $request, AuditLogger $audit): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $data = $request->validate([
            'terms_version_id' => ['required', 'integer', 'min:1'],
            'accepted_terms' => ['required', 'accepted'],
        ]);

        return DB::transaction(function () use ($actor, $data, $request, $audit): JsonResponse {
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            if (! $user || ! $user->isActiveAccount() || ! in_array($user->portalLayer(), ['CUSTOMER', 'PARTNER_READ_ONLY'], true)) {
                return ApiResponse::error('FORBIDDEN', 'Account cannot accept these terms.', 403, [], $request);
            }
            $versionId = (int) $data['terms_version_id'];
            if (! IdentityReadiness::acceptCurrent($user, $versionId)) {
                return ApiResponse::error('LEGAL_VERSION_UNAVAILABLE', 'Accept the current published version.', 409, [], $request);
            }
            $audit->record('auth.legal_terms_accepted', actorUserId: $user->id, targetType: 'public_legal_version', targetId: (string) $versionId, request: $request);

            return ApiResponse::ok(['accepted' => true, 'identity_readiness' => IdentityReadiness::state($user)], 200, $request);
        }, 3);
    }
}
