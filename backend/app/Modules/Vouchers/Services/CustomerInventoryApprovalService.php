<?php

declare(strict_types=1);

namespace App\Modules\Vouchers\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Services\ChartOfAccountsService;
use App\Modules\Packages\Services\PackageManagerService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Administrative approval of existing GENERATED COMMERCIAL_PREPAID voucher inventory
 * for customer internal-wallet purchasing (FIFO allocation pool).
 *
 * Strictly enforces:
 * - Only existing, unallocated, unused GENERATED COMMERCIAL_PREPAID cards may be approved.
 * - Externally stock-funded batches (voucher_batch_funding_approvals) cannot enter the
 *   customer-wallet purchasing pool to prevent double-crediting Deferred Voucher Liability.
 * - Purchased, sold, activated, or allocated cards can NEVER be returned to available inventory.
 */
final class CustomerInventoryApprovalService
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Approve eligible unallocated GENERATED commercial vouchers in a batch for customer purchasing.
     *
     * @return array{
     *   batch_id: int,
     *   package_version_id: int,
     *   approved_count: int,
     *   already_approved_count: int,
     *   available_at_utc: string
     * }
     */
    public function approveBatchForCustomerPurchase(
        int $batchId,
        int $actorUserId,
        ?Carbon $availableAtUtc = null,
        ?string $actorRole = null,
        ?Request $request = null,
    ): array {
        $nowUtc = Carbon::now('UTC');
        $effectiveAvailableAt = ($availableAtUtc ? $availableAtUtc->copy()->setTimezone('UTC') : $nowUtc);
        $availableAtFormatted = $effectiveAvailableAt->format('Y-m-d H:i:s.u');
        $nowFormatted = $nowUtc->format('Y-m-d H:i:s.u');

        return DB::transaction(function () use (
            $batchId,
            $actorUserId,
            $actorRole,
            $request,
            $nowUtc,
            $nowFormatted,
            $availableAtFormatted
        ): array {
            VoucherBatchFundingService::lockTariffFundingPolicy();
            $batch = DB::table('voucher_batches')
                ->where('id', $batchId)
                ->lockForUpdate()
                ->first();

            if (! $batch) {
                throw new DomainException("VOUCHER_BATCH_NOT_FOUND: Voucher batch #{$batchId} not found.");
            }

            if ((string) $batch->funding_type !== 'COMMERCIAL_PREPAID') {
                throw new DomainException(
                    "INELIGIBLE_BATCH_FUNDING_TYPE: Only COMMERCIAL_PREPAID batches may be approved for customer purchasing (got {$batch->funding_type})."
                );
            }

            if (DB::table('voucher_batch_funding_approvals')->where('batch_id', $batchId)->exists()) {
                throw new DomainException(
                    'BATCH_ALREADY_EXTERNALLY_FUNDED: Externally stock-funded batches cannot be approved for customer wallet purchasing.'
                );
            }

            $version = DB::table('package_versions')
                ->where('id', (int) $batch->package_version_id)
                ->first();

            $this->assertEligiblePackageVersion($version, $nowUtc);

            $vouchers = DB::table('vouchers')
                ->where('batch_id', $batchId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($vouchers->isEmpty()) {
                throw new DomainException("NO_ELIGIBLE_VOUCHERS_FOR_CUSTOMER_APPROVAL: Voucher batch #{$batchId} contains no vouchers.");
            }

            $voucherIds = $vouchers->pluck('id')->map(static fn ($id): int => (int) $id)->all();

            $purchasedIds = DB::table('customer_card_purchases')
                ->whereIn('voucher_id', $voucherIds)
                ->pluck('voucher_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $linkedIds = DB::table('voucher_customer_links')
                ->whereIn('voucher_id', $voucherIds)
                ->pluck('voucher_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $soldOrderIds = DB::table('sales_orders')
                ->whereIn('voucher_id', $voucherIds)
                ->pluck('voucher_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $agentInvIds = DB::table('agent_voucher_inventory')
                ->whereIn('voucher_id', $voucherIds)
                ->whereIn('status', ['ALLOCATED', 'SOLD'])
                ->pluck('voucher_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $reservedIds = DB::table('quota_reservations')
                ->whereIn('voucher_id', $voucherIds)
                ->pluck('voucher_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $excludedLookup = array_flip(array_unique(array_merge(
                $purchasedIds,
                $linkedIds,
                $soldOrderIds,
                $agentInvIds,
                $reservedIds,
            )));

            $quotasByVoucher = DB::table('voucher_quotas')
                ->whereIn('voucher_id', $voucherIds)
                ->get()
                ->keyBy('voucher_id');

            $toApproveIds = [];
            $alreadyApprovedCount = 0;

            foreach ($vouchers as $voucher) {
                $vid = (int) $voucher->id;

                if (isset($excludedLookup[$vid])) {
                    continue;
                }
                if ((string) $voucher->status !== 'GENERATED'
                    || (string) $voucher->funding_type !== 'COMMERCIAL_PREPAID'
                    || $voucher->sold_at_utc !== null
                    || $voucher->activated_at_utc !== null
                    || $voucher->customer_allocated_at_utc !== null) {
                    continue;
                }
                if ($voucher->expires_at_utc !== null && (string) $voucher->expires_at_utc <= $nowFormatted) {
                    continue;
                }

                $quota = $quotasByVoucher->get($vid);
                if (! $quota
                    || (int) $quota->total_bytes_granted <= 0
                    || (int) $quota->total_seconds_granted <= 0
                    || (int) $quota->confirmed_bytes_consumed > 0
                    || (int) $quota->active_bytes_reserved > 0
                    || (int) $quota->uncertain_bytes_locked > 0
                    || (int) $quota->confirmed_seconds_consumed > 0
                    || (int) $quota->active_seconds_reserved > 0
                    || (int) $quota->uncertain_seconds_locked > 0) {
                    continue;
                }

                if ((bool) $voucher->customer_purchase_approved && $voucher->customer_inventory_available_at_utc !== null) {
                    $alreadyApprovedCount++;

                    continue;
                }

                $toApproveIds[] = $vid;
            }

            if ($toApproveIds === [] && $alreadyApprovedCount === 0) {
                throw new DomainException(
                    "NO_ELIGIBLE_VOUCHERS_FOR_CUSTOMER_APPROVAL: Batch #{$batchId} has no eligible unallocated GENERATED commercial vouchers."
                );
            }

            $approvedCount = 0;
            if ($toApproveIds !== []) {
                $approvedCount = DB::table('vouchers')
                    ->whereIn('id', $toApproveIds)
                    ->where('status', 'GENERATED')
                    ->where('funding_type', 'COMMERCIAL_PREPAID')
                    ->whereNull('sold_at_utc')
                    ->whereNull('activated_at_utc')
                    ->whereNull('customer_allocated_at_utc')
                    ->where('customer_purchase_approved', false)
                    ->update([
                        'customer_purchase_approved' => true,
                        'customer_inventory_available_at_utc' => $availableAtFormatted,
                        'customer_purchase_approved_by_user_id' => $actorUserId,
                        'updated_at' => $nowUtc,
                    ]);
            }

            $this->audit->record(
                action: 'voucher.batch_approved_for_customer_purchase',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                targetType: 'voucher_batch',
                targetId: (string) $batchId,
                metadata: [
                    'package_version_id' => (int) $batch->package_version_id,
                    'approved_count' => $approvedCount,
                    'already_approved_count' => $alreadyApprovedCount,
                    'available_at_utc' => $availableAtFormatted,
                ],
                request: $request,
            );

            return [
                'batch_id' => $batchId,
                'package_version_id' => (int) $batch->package_version_id,
                'approved_count' => $approvedCount,
                'already_approved_count' => $alreadyApprovedCount,
                'available_at_utc' => $availableAtFormatted,
            ];
        }, 3);
    }

    /**
     * Explicitly approve a specific set of unallocated GENERATED commercial vouchers for customer purchasing.
     * Rejects any attempt to return a purchased, sold, or allocated card back to available commercial inventory.
     *
     * @param  list<int>  $voucherIds
     * @return array{approved_voucher_ids: list<int>, available_at_utc: string}
     */
    public function approveVouchersForCustomerPurchase(
        array $voucherIds,
        int $actorUserId,
        ?Carbon $availableAtUtc = null,
        ?string $actorRole = null,
        ?Request $request = null,
    ): array {
        $uniqueIds = array_values(array_unique(array_map(static fn (int $id): int => $id, $voucherIds)));
        sort($uniqueIds);
        if ($uniqueIds === []) {
            throw new DomainException('At least one voucher ID is required.');
        }

        $nowUtc = Carbon::now('UTC');
        $effectiveAvailableAt = ($availableAtUtc ? $availableAtUtc->copy()->setTimezone('UTC') : $nowUtc);
        $availableAtFormatted = $effectiveAvailableAt->format('Y-m-d H:i:s.u');
        $nowFormatted = $nowUtc->format('Y-m-d H:i:s.u');

        return DB::transaction(function () use (
            $uniqueIds,
            $actorUserId,
            $actorRole,
            $request,
            $nowUtc,
            $nowFormatted,
            $availableAtFormatted
        ): array {
            VoucherBatchFundingService::lockTariffFundingPolicy();
            $vouchers = DB::table('vouchers')
                ->whereIn('id', $uniqueIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($vouchers->count() !== count($uniqueIds)) {
                throw new DomainException('One or more requested vouchers were not found.');
            }

            $versionsById = DB::table('package_versions')
                ->whereIn('id', $vouchers->pluck('package_version_id')->unique()->all())
                ->get()
                ->keyBy('id');

            foreach ($vouchers as $voucher) {
                $vid = (int) $voucher->id;

                if ($voucher->customer_allocated_at_utc !== null
                    || $voucher->sold_at_utc !== null
                    || DB::table('customer_card_purchases')->where('voucher_id', $vid)->exists()
                    || DB::table('voucher_customer_links')->where('voucher_id', $vid)->exists()
                    || DB::table('sales_orders')->where('voucher_id', $vid)->exists()) {
                    throw new DomainException(
                        "PURCHASED_CARD_IMMUTABLE: Voucher #{$vid} has already been purchased or allocated and cannot return to available commercial inventory."
                    );
                }

                if ((string) $voucher->status !== 'GENERATED'
                    || (string) $voucher->funding_type !== 'COMMERCIAL_PREPAID'
                    || $voucher->activated_at_utc !== null) {
                    throw new DomainException(
                        "VOUCHER_NOT_ELIGIBLE_FOR_CUSTOMER_APPROVAL: Voucher #{$vid} is not an unused GENERATED commercial card."
                    );
                }

                if ($voucher->expires_at_utc !== null && (string) $voucher->expires_at_utc <= $nowFormatted) {
                    throw new DomainException("VOUCHER_EXPIRED: Voucher #{$vid} is expired.");
                }

                if (DB::table('voucher_batch_funding_approvals')->where('batch_id', (int) $voucher->batch_id)->exists()) {
                    throw new DomainException(
                        "BATCH_ALREADY_EXTERNALLY_FUNDED: Voucher #{$vid} belongs to an externally stock-funded batch."
                    );
                }

                if (DB::table('agent_voucher_inventory')
                    ->where('voucher_id', $vid)
                    ->whereIn('status', ['ALLOCATED', 'SOLD'])
                    ->exists()) {
                    throw new DomainException(
                        "VOUCHER_ALLOCATED_TO_AGENT: Voucher #{$vid} is allocated to agent inventory."
                    );
                }

                $this->assertEligiblePackageVersion($versionsById->get((int) $voucher->package_version_id), $nowUtc);
            }

            DB::table('vouchers')
                ->whereIn('id', $uniqueIds)
                ->where('status', 'GENERATED')
                ->whereNull('sold_at_utc')
                ->whereNull('activated_at_utc')
                ->whereNull('customer_allocated_at_utc')
                ->update([
                    'customer_purchase_approved' => true,
                    'customer_inventory_available_at_utc' => $availableAtFormatted,
                    'customer_purchase_approved_by_user_id' => $actorUserId,
                    'updated_at' => $nowUtc,
                ]);

            $this->audit->record(
                action: 'voucher.vouchers_approved_for_customer_purchase',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                targetType: 'voucher',
                targetId: (string) $uniqueIds[0],
                metadata: [
                    'voucher_ids' => $uniqueIds,
                    'available_at_utc' => $availableAtFormatted,
                ],
                request: $request,
            );

            return [
                'approved_voucher_ids' => $uniqueIds,
                'available_at_utc' => $availableAtFormatted,
            ];
        }, 3);
    }

    /**
     * Revoke customer purchasing approval for unallocated GENERATED vouchers in a batch.
     * Already-purchased or allocated cards are never modified or returned to commercial inventory.
     *
     * @return array{batch_id: int, revoked_count: int}
     */
    public function revokeUnallocatedBatchApproval(
        int $batchId,
        int $actorUserId,
        string $reasonCode,
        ?string $actorRole = null,
        ?Request $request = null,
    ): array {
        $nowUtc = Carbon::now('UTC');

        return DB::transaction(function () use ($batchId, $actorUserId, $reasonCode, $actorRole, $request, $nowUtc): array {
            $batch = DB::table('voucher_batches')->where('id', $batchId)->lockForUpdate()->first();
            if (! $batch) {
                throw new DomainException("VOUCHER_BATCH_NOT_FOUND: Voucher batch #{$batchId} not found.");
            }

            $revokedCount = DB::table('vouchers')
                ->where('batch_id', $batchId)
                ->where('status', 'GENERATED')
                ->where('customer_purchase_approved', true)
                ->whereNull('sold_at_utc')
                ->whereNull('activated_at_utc')
                ->whereNull('customer_allocated_at_utc')
                ->whereNotExists(function ($q): void {
                    $q->selectRaw('1')
                        ->from('customer_card_purchases as ccp')
                        ->whereColumn('ccp.voucher_id', 'vouchers.id');
                })
                ->update([
                    'customer_purchase_approved' => false,
                    'customer_inventory_available_at_utc' => null,
                    'updated_at' => $nowUtc,
                ]);

            $this->audit->record(
                action: 'voucher.batch_customer_purchase_approval_revoked',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                targetType: 'voucher_batch',
                targetId: (string) $batchId,
                reasonCode: $reasonCode,
                metadata: ['revoked_count' => $revokedCount],
                request: $request,
            );

            return [
                'batch_id' => $batchId,
                'revoked_count' => $revokedCount,
            ];
        }, 3);
    }

    private function assertEligiblePackageVersion(?object $version, Carbon $nowUtc): void
    {
        if (! $version) {
            throw new DomainException('PACKAGE_VERSION_NOT_FOUND: Package version not found.');
        }

        $pkgStatus = DB::table('packages')->where('id', (int) $version->package_id)->value('status');
        if ($pkgStatus !== 'ACTIVE') {
            throw new DomainException('PACKAGE_NOT_ACTIVE: Package must be ACTIVE to approve inventory for customer purchasing.');
        }

        $packageModel = strtoupper((string) ($version->package_model ?? 'DATA_ONLY'));
        if (in_array($packageModel, PackageManagerService::DEFERRED_COMMERCIAL_MODELS, true)
            || (bool) ($version->is_open_plan ?? false)
            || $version->data_limit_bytes === null
            || (int) $version->data_limit_bytes <= 0) {
            throw new DomainException(
                'INELIGIBLE_PACKAGE_MODEL: Only bounded commercial data/combined package versions may be approved for customer purchasing.'
            );
        }

        if (! in_array(strtoupper((string) $version->currency_code), ChartOfAccountsService::APPROVED_CURRENCIES, true)) {
            throw new DomainException('UNSUPPORTED_CURRENCY: Package version currency is not approved.');
        }

        if (bccomp((string) $version->list_price, '0.0000', 4) <= 0) {
            throw new DomainException('INVALID_PACKAGE_PRICE: Package version must have a positive list price.');
        }

        $nowStr = $nowUtc->format('Y-m-d H:i:s');
        if ((string) $version->effective_from_utc > $nowStr
            || ($version->effective_to_utc !== null && (string) $version->effective_to_utc <= $nowStr)) {
            throw new DomainException('PACKAGE_VERSION_NOT_EFFECTIVE: Package version is not currently effective.');
        }

        VoucherBatchFundingService::assertCustomerPurchaseExposure($version, (string) $version->list_price, $nowUtc);
    }
}
