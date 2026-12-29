<?php

declare(strict_types=1);

namespace App\Modules\Vouchers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Services\MoneyCalculatorService;
use App\Modules\Core\ValueObjects\MoneyAmount;
use App\Modules\Packages\Services\PackageManagerService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use App\Modules\Vouchers\Services\VoucherLifecycleService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PackageVoucherController extends Controller
{
    public function __construct(
        private readonly PackageManagerService $packages,
        private readonly VoucherGeneratorService $vouchers,
        private readonly VoucherLifecycleService $lifecycle,
        private readonly AuditLogger $audit,
        private readonly MoneyCalculatorService $money,
    ) {}

    public function indexPackages(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasGlobalTenantAccess()) {
            return ApiResponse::error('FORBIDDEN', 'Global read role required.', 403, [], $request);
        }

        $items = DB::table('packages')->orderBy('id')->get()->map(function (object $pkg): array {
            $versions = DB::table('package_versions')
                ->where('package_id', $pkg->id)
                ->orderByDesc('version_number')
                ->get()
                ->all();

            return [
                'id' => (int) $pkg->id,
                'code' => (string) $pkg->code,
                'name_ar' => (string) $pkg->name_ar,
                'name_en' => (string) $pkg->name_en,
                'visual_tier' => (string) ($pkg->visual_tier ?? 'generic'),
                'status' => (string) $pkg->status,
                'versions' => $versions,
            ];
        })->all();

        return ApiResponse::ok(['packages' => $items], 200, $request);
    }

    public function storePackage(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Super admin or finance admin role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64', 'unique:packages,code'],
            'name_ar' => ['required', 'string', 'max:160'],
            'name_en' => ['required', 'string', 'max:160'],
            'visual_tier' => ['sometimes', 'nullable', 'in:economy_daily,economy_weekly,economy_monthly,standard_daily,standard_weekly,standard_monthly,generic'],
            'package_model' => ['sometimes', 'nullable', 'in:DATA_ONLY,TIME_ONLY,COMBINED,DATA_UNLIMITED'],
            'data_limit_bytes' => ['nullable', 'integer', 'min:0'],
            'time_limit_seconds' => ['nullable', 'integer', 'min:1'],
            'validity_duration_seconds' => ['required', 'integer', 'min:60'],
            'unlimited_speed' => ['sometimes', 'boolean'],
            'rate_limit_up_kbps' => ['required_unless:unlimited_speed,true,1', 'nullable', 'integer', 'min:0'],
            'rate_limit_down_kbps' => ['required_unless:unlimited_speed,true,1', 'nullable', 'integer', 'min:0'],
            'credential_mode' => ['required', 'in:CODE_ONLY,EQUAL_CREDENTIALS,DISTINCT_CREDENTIALS'],
            'list_price' => ['required', 'numeric', 'min:0'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'is_open_plan' => ['sometimes', 'boolean'],
            'max_financial_exposure' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);

        try {
            $result = $this->packages->createPackageWithInitialVersion(
                input: [
                    'code' => $validated['code'],
                    'name_ar' => $validated['name_ar'],
                    'name_en' => $validated['name_en'],
                    'visual_tier' => $validated['visual_tier'] ?? 'generic',
                    'package_model' => $validated['package_model'] ?? null,
                    'data_limit_bytes' => isset($validated['data_limit_bytes']) ? (int) $validated['data_limit_bytes'] : null,
                    'time_limit_seconds' => isset($validated['time_limit_seconds']) ? (int) $validated['time_limit_seconds'] : null,
                    'validity_duration_seconds' => (int) $validated['validity_duration_seconds'],
                    'unlimited_speed' => (bool) ($validated['unlimited_speed'] ?? false),
                    'rate_limit_up_kbps' => isset($validated['rate_limit_up_kbps']) ? (int) $validated['rate_limit_up_kbps'] : 0,
                    'rate_limit_down_kbps' => isset($validated['rate_limit_down_kbps']) ? (int) $validated['rate_limit_down_kbps'] : 0,
                    'credential_mode' => $validated['credential_mode'],
                    'list_price' => $this->money->roundDecimal((string) $validated['list_price'], MoneyAmount::SCALE),
                    'currency_code' => $validated['currency_code'] ?? null,
                    'is_open_plan' => (bool) ($validated['is_open_plan'] ?? false),
                    'max_financial_exposure' => isset($validated['max_financial_exposure'])
                        ? $this->money->roundDecimal((string) $validated['max_financial_exposure'], MoneyAmount::SCALE)
                        : null,
                ],
                actorUserId: (int) $user->id,
                actorRole: $user->roleSlugs()[0] ?? null,
                request: $request,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('PACKAGE_POLICY_VIOLATION', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, 201, $request);
    }

    public function publishPackageVersion(Request $request, int $packageId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Super admin or finance admin role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'package_model' => ['sometimes', 'nullable', 'in:DATA_ONLY,TIME_ONLY,COMBINED,DATA_UNLIMITED'],
            'data_limit_bytes' => ['nullable', 'integer', 'min:0'],
            'time_limit_seconds' => ['nullable', 'integer', 'min:1'],
            'validity_duration_seconds' => ['required', 'integer', 'min:60'],
            'unlimited_speed' => ['sometimes', 'boolean'],
            'rate_limit_up_kbps' => ['required_unless:unlimited_speed,true,1', 'nullable', 'integer', 'min:0'],
            'rate_limit_down_kbps' => ['required_unless:unlimited_speed,true,1', 'nullable', 'integer', 'min:0'],
            'credential_mode' => ['required', 'in:CODE_ONLY,EQUAL_CREDENTIALS,DISTINCT_CREDENTIALS'],
            'list_price' => ['required', 'numeric', 'min:0'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'is_open_plan' => ['sometimes', 'boolean'],
            'max_financial_exposure' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);

        try {
            $result = $this->packages->publishNewVersion(
                packageId: $packageId,
                input: [
                    'package_model' => $validated['package_model'] ?? null,
                    'data_limit_bytes' => isset($validated['data_limit_bytes']) ? (int) $validated['data_limit_bytes'] : null,
                    'time_limit_seconds' => isset($validated['time_limit_seconds']) ? (int) $validated['time_limit_seconds'] : null,
                    'validity_duration_seconds' => (int) $validated['validity_duration_seconds'],
                    'unlimited_speed' => (bool) ($validated['unlimited_speed'] ?? false),
                    'rate_limit_up_kbps' => isset($validated['rate_limit_up_kbps']) ? (int) $validated['rate_limit_up_kbps'] : 0,
                    'rate_limit_down_kbps' => isset($validated['rate_limit_down_kbps']) ? (int) $validated['rate_limit_down_kbps'] : 0,
                    'credential_mode' => $validated['credential_mode'],
                    'list_price' => $this->money->roundDecimal((string) $validated['list_price'], MoneyAmount::SCALE),
                    'currency_code' => $validated['currency_code'] ?? null,
                    'is_open_plan' => (bool) ($validated['is_open_plan'] ?? false),
                    'max_financial_exposure' => isset($validated['max_financial_exposure'])
                        ? $this->money->roundDecimal((string) $validated['max_financial_exposure'], MoneyAmount::SCALE)
                        : null,
                ],
                actorUserId: (int) $user->id,
                actorRole: $user->roleSlugs()[0] ?? null,
                request: $request,
            );
        } catch (DomainException $e) {
            $status = str_contains($e->getMessage(), 'not found') ? 404 : 422;

            return ApiResponse::error('PACKAGE_POLICY_VIOLATION', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::ok($result, 201, $request);
    }

    public function storeVoucherBatch(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Super admin or finance admin role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'package_version_id' => ['required', 'integer', 'exists:package_versions,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'funding_type' => ['required', 'in:COMMERCIAL_PREPAID,PROMO_PLATFORM,PROMO_PARTNER'],
            'promotional_budget_id' => ['nullable', 'integer', 'exists:promotional_budgets,id'],
            'mark_as_sold' => ['sometimes', 'boolean'],
            'funding_reference' => ['nullable', 'string', 'max:128'],
        ]);

        if (($validated['mark_as_sold'] ?? false) && $validated['funding_type'] === 'COMMERCIAL_PREPAID'
            && ! config('wifi_roam.release_access.agent_sales_enabled', false)) {
            return ApiResponse::error('STOCK_APPROVAL_REQUIRED', 'Generate stock, then approve verified batch funding without recording a sale.', 422, [], $request);
        }

        try {
            $batch = $this->vouchers->generateBatch(
                packageVersionId: (int) $validated['package_version_id'],
                quantity: (int) $validated['quantity'],
                fundingType: $validated['funding_type'],
                promotionalBudgetId: isset($validated['promotional_budget_id']) ? (int) $validated['promotional_budget_id'] : null,
                actorUserId: (int) $user->id,
                markAsSold: (bool) ($validated['mark_as_sold'] ?? false),
                fundingReference: $validated['funding_reference'] ?? null,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('VOUCHER_BATCH_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($batch, 201, $request)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function updatePackageStatus(Request $request, int $packageId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Super admin or finance admin role required.', 403, [], $request);
        }

        $pkg = DB::table('packages')->where('id', $packageId)->first();
        if (! $pkg) {
            return ApiResponse::error('NOT_FOUND', 'Package not found.', 404, [], $request);
        }

        $validated = $request->validate([
            'status' => ['required_without:visual_tier', 'in:ACTIVE,DISABLED'],
            'visual_tier' => ['sometimes', 'in:economy_daily,economy_weekly,economy_monthly,standard_daily,standard_weekly,standard_monthly,generic'],
        ]);

        $updates = ['updated_at' => now('UTC')];
        if (isset($validated['status'])) {
            $updates['status'] = $validated['status'];
        }
        if (isset($validated['visual_tier'])) {
            $updates['visual_tier'] = $validated['visual_tier'];
        }

        DB::table('packages')->where('id', $packageId)->update($updates);

        $action = isset($validated['status']) ? 'package.status_changed' : 'package.visual_tier_updated';
        $this->audit->record($action, $user->id, $user->roleSlugs()[0] ?? null, null, 'package', (string) $packageId, null, $validated, $request);

        return ApiResponse::ok([
            'id' => $packageId,
            'status' => (string) ($validated['status'] ?? $pkg->status),
            'visual_tier' => (string) ($validated['visual_tier'] ?? ($pkg->visual_tier ?? 'generic')),
        ], 200, $request);
    }

    public function indexVoucherBatches(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasGlobalTenantAccess()) {
            return ApiResponse::error('FORBIDDEN', 'Global read role required.', 403, [], $request);
        }

        $batches = DB::table('voucher_batches')
            ->select('id', 'batch_code', 'package_version_id', 'funding_type', 'promotional_budget_id', 'quantity', 'created_by_user_id', 'created_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->all();

        return ApiResponse::ok(['batches' => $batches], 200, $request);
    }

    public function indexVouchers(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasGlobalTenantAccess()) {
            return ApiResponse::error('FORBIDDEN', 'Global read role required.', 403, [], $request);
        }

        // Never expose secret_verifier or code_lookup_hash in bulk listings (11.6)
        $query = DB::table('vouchers')
            ->select('id', 'uuid', 'batch_id', 'package_version_id', 'username_display', 'credential_mode', 'funding_type', 'funding_reference', 'status', 'sold_at_utc', 'activated_at_utc', 'expires_at_utc', 'created_at')
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('batch_id')) {
            $query->where('batch_id', (int) $request->input('batch_id'));
        }
        if ($request->filled('credential_mode')) {
            $query->where('credential_mode', (string) $request->input('credential_mode'));
        }
        if ($request->filled('funding_type')) {
            $query->where('funding_type', (string) $request->input('funding_type'));
        }
        if ($request->filled('search')) {
            $term = strtoupper(trim((string) $request->input('search')));
            if ($term !== '') {
                $query->where('username_display', 'like', $term.'%');
            }
        }

        return ApiResponse::ok(['vouchers' => $query->limit(100)->get()->all()], 200, $request);
    }

    public function transitionVoucherStatus(Request $request, int $voucherId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Super admin or finance admin role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'target_status' => ['required', 'in:SUSPENDED,CANCELLED,REVOKED,EXPIRED,REACTIVATE'],
            'reason_code' => ['required', 'string', 'max:64'],
        ]);

        try {
            $result = $this->lifecycle->transitionStatus(
                voucherId: $voucherId,
                targetStatus: $validated['target_status'],
                actorUserId: (int) $user->id,
                reasonCode: $validated['reason_code'],
                actorRole: $user->roleSlugs()[0] ?? null,
                request: $request,
            );
        } catch (DomainException $e) {
            $status = str_contains($e->getMessage(), 'not found') ? 404 : 422;

            return ApiResponse::error('VOUCHER_TRANSITION_REJECTED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }
}
