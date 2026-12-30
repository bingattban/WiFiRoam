<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PartnerServicesController extends Controller
{
    public function profile(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->portalLayer() !== 'PARTNER_READ_ONLY') {
            return ApiResponse::error('FORBIDDEN', 'Partner portal required.', 403, [], $request);
        }

        $ids = $user->authorizedPartnerIds();
        $partners = DB::table('partners')
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get(['id', 'uuid', 'legal_name', 'display_name_ar', 'display_name_en', 'default_currency', 'status']);
        $memberships = DB::table('tenant_memberships')
            ->join('roles', 'roles.id', '=', 'tenant_memberships.role_id')
            ->where('tenant_memberships.user_id', $user->id)
            ->where('tenant_memberships.status', 'ACTIVE')
            ->whereIn('roles.slug', User::PARTNER_ROLES)
            ->whereIn('tenant_memberships.partner_id', $ids)
            ->select('tenant_memberships.partner_id', 'roles.slug as role')
            ->distinct()
            ->get();

        return ApiResponse::ok([
            'account' => [
                'name' => $user->name,
                'email' => $user->email,
                'mfa_enabled' => (bool) $user->mfa_enabled,
            ],
            'partners' => $partners,
            'memberships' => $memberships,
        ], 200, $request);
    }

    public function tariffs(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $input = $request->validate([
            'partner_id' => ['required', 'integer', 'min:1'],
            'tariff_page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'commission_page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'period' => ['sometimes', 'in:ALL,CURRENT,HISTORICAL,FUTURE'],
        ]);
        $partnerId = (int) $input['partner_id'];
        if ($user->portalLayer() !== 'PARTNER_READ_ONLY' || ! in_array($partnerId, $user->authorizedPartnerIds(), true)) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Partner is outside the authorized scope.', 403, [], $request);
        }

        if (! DB::table('partners')->where('id', $partnerId)->exists()) {
            return ApiResponse::error('NOT_FOUND', 'Partner not found.', 404, [], $request);
        }

        // Rules apply by partner, network and package. Show approved applicable
        // candidates, not a fabricated applied-price calculation or financial projection.
        $asOf = now('UTC')->format('Y-m-d H:i:s.u');
        $tariff = DB::table('tariff_versions as v')
            ->leftJoin('packages as p', 'p.id', '=', 'v.package_id')
            ->where('v.approval_status', 'APPROVED')
            ->where(static fn ($q) => $q->whereNull('v.partner_id')->orWhere('v.partner_id', $partnerId))
            ->select([
                'v.id', 'v.partner_id', 'v.network_id', 'v.package_id', 'p.code as package_code',
                'p.name_ar as package_name_ar', 'p.name_en as package_name_en',
                'v.version_number', 'v.pricing_basis', 'v.rate_per_gb', 'v.rate_per_hour',
                'v.currency_code', 'v.effective_from_utc', 'v.effective_to_utc',
            ]);
        $commission = DB::table('commission_rule_versions as v')
            ->leftJoin('packages as p', 'p.id', '=', 'v.package_id')
            ->where('v.scope_type', 'PLATFORM_FEE')
            ->whereNull('v.agent_id')
            ->where(static fn ($q) => $q->whereNull('v.partner_id')->orWhere('v.partner_id', $partnerId))
            ->select([
                'v.id', 'v.partner_id', 'v.network_id', 'v.package_id', 'p.code as package_code',
                'p.name_ar as package_name_ar', 'p.name_en as package_name_en',
                'v.commission_basis', 'v.liable_party', 'v.rate_percent', 'v.fixed_amount',
                'v.currency_code', 'v.effective_from_utc', 'v.effective_to_utc',
            ]);
        $period = $input['period'] ?? 'ALL';
        foreach ([$tariff, $commission] as $query) {
            if ($period === 'CURRENT') {
                $query->where('v.effective_from_utc', '<=', $asOf)
                    ->where(static fn ($q) => $q->whereNull('v.effective_to_utc')->orWhere('v.effective_to_utc', '>', $asOf));
            } elseif ($period === 'HISTORICAL') {
                $query->whereNotNull('v.effective_to_utc')->where('v.effective_to_utc', '<=', $asOf);
            } elseif ($period === 'FUTURE') {
                $query->where('v.effective_from_utc', '>', $asOf);
            }
            $query->orderByDesc('v.effective_from_utc')->orderByDesc('v.id');
        }

        $perPage = (int) ($input['per_page'] ?? 25);
        $tariffPage = $tariff->paginate($perPage, ['*'], 'tariff_page', (int) ($input['tariff_page'] ?? 1));
        $commissionPage = $commission->paginate($perPage, ['*'], 'commission_page', (int) ($input['commission_page'] ?? 1));

        return ApiResponse::ok([
            'partner_id' => $partnerId,
            'as_of_utc' => $asOf,
            'tariffs' => $tariffPage->items(),
            'tariff_total' => $tariffPage->total(),
            'commissions' => $commissionPage->items(),
            'commission_total' => $commissionPage->total(),
        ], 200, $request);
    }
}
