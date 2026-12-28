<?php

declare(strict_types=1);

namespace App\Modules\Operations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Exports\Services\StatementExportService;
use App\Modules\Operations\Services\NotificationDispatchService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class PlatformServicesController extends Controller
{
    public function __construct(
        private readonly StatementExportService $exports,
        private readonly AuditLogger $audit,
        private readonly NotificationDispatchService $notifications,
    ) {}

    /**
     * Optional voluntary voucher binding for authenticated customers (A13 — never mandatory).
     * Requires password proof for DISTINCT_CREDENTIALS vouchers to prevent voucher takeover (09.9).
     */
    public function bindVoucher(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'voucher_code' => ['required', 'string', 'min:4', 'max:64'],
            'voucher_password' => ['nullable', 'string', 'max:64'],
        ]);

        $lookupHash = VoucherGeneratorService::lookupHash($validated['voucher_code']);
        $voucher = DB::table('vouchers')->where('code_lookup_hash', $lookupHash)->first();

        if (! $voucher) {
            return ApiResponse::error('VOUCHER_NOT_FOUND', 'Voucher code not found.', 404, [], $request);
        }

        $credentialMode = (string) $voucher->credential_mode;
        $providedPassword = isset($validated['voucher_password']) ? trim($validated['voucher_password']) : '';
        if ($credentialMode === 'DISTINCT_CREDENTIALS') {
            $expected = Crypt::decryptString((string) $voucher->secret_verifier);
            if ($providedPassword === '' || ! hash_equals($expected, $providedPassword)) {
                return ApiResponse::error('INVALID_VOUCHER_PROOF', 'Valid voucher password proof is required to bind this voucher.', 403, [], $request);
            }
        } elseif ($credentialMode === 'EQUAL_CREDENTIALS' && $providedPassword !== '') {
            $expected = Crypt::decryptString((string) $voucher->secret_verifier);
            if (! hash_equals($expected, $providedPassword)) {
                return ApiResponse::error('INVALID_VOUCHER_PROOF', 'Valid voucher password proof is required to bind this voucher.', 403, [], $request);
            }
        }

        return DB::transaction(function () use ($user, $voucher, $request): JsonResponse {
            $customer = User::query()->where('id', $user->id)->sharedLock()->first();
            if (! $customer || ! $customer->isActiveAccount()) {
                return ApiResponse::error('ACCOUNT_INACTIVE', 'Account is inactive.', 403, [], $request);
            }

            $purchasedOwner = DB::table('customer_card_purchases')
                ->where('voucher_id', $voucher->id)
                ->value('user_id');
            if ($purchasedOwner !== null && (int) $purchasedOwner !== (int) $user->id) {
                return ApiResponse::error('VOUCHER_ALREADY_LINKED', 'Voucher is already linked to another account.', 409, [], $request);
            }

            $existing = DB::table('voucher_customer_links')->where('voucher_id', $voucher->id)->first();
            if ($existing && (int) $existing->customer_user_id !== (int) $user->id) {
                return ApiResponse::error('VOUCHER_ALREADY_LINKED', 'Voucher is already linked to another account.', 409, [], $request);
            }

            if (! $existing) {
                DB::table('voucher_customer_links')->insert([
                    'voucher_id' => $voucher->id,
                    'customer_user_id' => $user->id,
                    'linked_at_utc' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'),
                ]);
            }

            return ApiResponse::ok([
                'voucher_uuid' => $voucher->uuid,
                'status' => $voucher->status,
                'linked' => true,
            ], 200, $request);
        }, 3);
    }

    public function listBoundVouchers(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $vouchers = DB::table('voucher_customer_links')
            ->join('vouchers', 'voucher_customer_links.voucher_id', '=', 'vouchers.id')
            ->where('voucher_customer_links.customer_user_id', $user->id)
            ->select(
                'vouchers.uuid',
                'vouchers.status',
                'vouchers.credential_mode',
                'vouchers.activated_at_utc',
                'vouchers.expires_at_utc',
                'voucher_customer_links.linked_at_utc',
            )
            ->orderByDesc('voucher_customer_links.id')
            ->get()
            ->all();

        return ApiResponse::ok(['vouchers' => $vouchers], 200, $request);
    }

    public function listNotifications(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $result = $this->notifications->listForUser($user, $request->query());

        return ApiResponse::ok($result, 200, $request);
    }

    public function markNotificationRead(Request $request, int $notificationId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $updated = DB::table('notifications')
            ->where('id', $notificationId)
            ->where('user_id', $user->id)
            ->update([
                'read_at_utc' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'),
                'updated_at' => now('UTC'),
            ]);

        if ($updated === 0) {
            return ApiResponse::error('NOT_FOUND', 'Notification not found.', 404, [], $request);
        }

        return ApiResponse::ok(['id' => $notificationId, 'read' => true], 200, $request);
    }

    public function exportStatements(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'partner_id' => ['nullable', 'integer'],
        ]);

        $requestedPartnerId = isset($validated['partner_id']) ? (int) $validated['partner_id'] : null;
        $allowedPartnerIds = null;

        if (! $user->hasGlobalTenantAccess()) {
            $allowedPartnerIds = $user->authorizedPartnerIds();
            if ($allowedPartnerIds === []) {
                return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'No partner scope assigned.', 403, [], $request);
            }
            if ($requestedPartnerId !== null && ! in_array($requestedPartnerId, $allowedPartnerIds, true)) {
                return ApiResponse::error('FORBIDDEN_CROSS_TENANT', 'Cannot export statements for another partner.', 403, [], $request);
            }
        }

        $result = $this->exports->exportMonthlyStatementsCsv(
            actorUserId: (int) $user->id,
            allowedPartnerIds: $allowedPartnerIds,
            filterPartnerId: $requestedPartnerId,
        );

        return ApiResponse::ok($result, 200, $request);
    }

    public function recordMaintenanceAction(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageMaintenance()) {
            return ApiResponse::error('FORBIDDEN', 'Platform or network operations administrator role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'action' => ['required', 'in:ENABLE_MAINTENANCE,DISABLE_MAINTENANCE,CACHE_CLEAR,OUTBOX_RETRY'],
            'reason_code' => ['required', 'string', 'max:64'],
            'notes' => ['required', 'string', 'max:1000'],
        ]);

        $nowUtc = Carbon::now('UTC');
        $refId = DB::table('maintenance_audit_refs')->insertGetId([
            'action' => $validated['action'],
            'actor_user_id' => $user->id,
            'reason_code' => $validated['reason_code'],
            'notes' => $validated['notes'],
            'executed_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
        ]);

        $this->audit->record(
            action: 'maintenance.'.$validated['action'],
            actorUserId: (int) $user->id,
            partnerId: null,
            targetType: 'maintenance_audit_ref',
            targetId: (string) $refId,
            reasonCode: $validated['reason_code'],
            metadata: ['notes' => $validated['notes']],
        );

        return ApiResponse::ok([
            'id' => $refId,
            'action' => $validated['action'],
            'executed_at_utc' => $nowUtc->toIso8601String(),
        ], 201, $request);
    }
}
