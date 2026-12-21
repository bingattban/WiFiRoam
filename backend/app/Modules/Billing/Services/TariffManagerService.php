<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Finance\Services\ChartOfAccountsService;
use App\Modules\Vouchers\Services\VoucherBatchFundingService;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Versioned Tariff & Platform Commission Manager (Phase 17.1 / A25, A26, A30).
 * Protects historical versions from mutation, rejects unapproved or open-plan pricing,
 * and resolves the exact approved contract active at observed_at_utc.
 */
final class TariffManagerService
{
    public const BASIS_PER_GB = 'PER_GB';

    public const BASIS_TIME_ONLY_APPROVED = 'TIME_ONLY_APPROVED';

    public function publishTariffVersion(
        ?int $partnerId,
        ?int $packageId,
        string $ratePerGb,
        string $currencyCode,
        Carbon $effectiveFromUtc,
        ?int $approvedByUserId,
        string $pricingBasis = self::BASIS_PER_GB,
        ?string $ratePerHour = null,
        string $approvalStatus = 'APPROVED',
    ): int {
        $currency = strtoupper(trim($currencyCode));
        if (! in_array($currency, ChartOfAccountsService::APPROVED_CURRENCIES, true)) {
            throw new DomainException("Unsupported tariff currency: {$currency}.");
        }

        if ($pricingBasis === 'OPEN_PLAN' || ! in_array($pricingBasis, [self::BASIS_PER_GB, self::BASIS_TIME_ONLY_APPROVED], true)) {
            throw new DomainException("Unapproved or unsupported pricing basis: {$pricingBasis}.");
        }

        if ($pricingBasis === self::BASIS_TIME_ONLY_APPROVED && ! (bool) config('wifi_roam.allow_approved_time_only_tariff', false)) {
            throw new DomainException('TIME_ONLY_TARIFF_NOT_APPROVED: Time-only pricing requires explicit policy approval.');
        }

        if ($pricingBasis === self::BASIS_PER_GB) {
            if (! is_numeric($ratePerGb) || bccomp($ratePerGb, '0.0000', 4) <= 0) {
                throw new DomainException('Per-GB tariff rate must be strictly positive.');
            }
        } elseif ($ratePerHour === null || ! is_numeric($ratePerHour) || bccomp($ratePerHour, '0.0000', 4) <= 0) {
            throw new DomainException('Approved time-only tariff requires a strictly positive rate_per_hour.');
        }

        if (! in_array($approvalStatus, ['DRAFT', 'APPROVED'], true)) {
            throw new DomainException("Invalid tariff approval status: {$approvalStatus}.");
        }

        return DB::transaction(function () use (
            $partnerId,
            $packageId,
            $ratePerGb,
            $ratePerHour,
            $currency,
            $effectiveFromUtc,
            $approvedByUserId,
            $pricingBasis,
            $approvalStatus
        ): int {
            VoucherBatchFundingService::lockTariffFundingPolicy();
            if ($approvalStatus === 'APPROVED') {
                VoucherBatchFundingService::assertTariffCompatible($packageId, $ratePerGb, $currency, $pricingBasis);
            }

            $scope = DB::table('tariff_versions');
            $partnerId === null ? $scope->whereNull('partner_id') : $scope->where('partner_id', $partnerId);
            $packageId === null ? $scope->whereNull('package_id') : $scope->where('package_id', $packageId);

            $latestAny = (clone $scope)->orderByDesc('version_number')->lockForUpdate()->first();
            $nextVersion = $latestAny ? ((int) $latestAny->version_number + 1) : 1;

            $latestApproved = (clone $scope)
                ->where('approval_status', 'APPROVED')
                ->whereNull('effective_to_utc')
                ->orderByDesc('version_number')
                ->lockForUpdate()
                ->first();

            if ($latestApproved && $approvalStatus === 'APPROVED') {
                $latestStart = Carbon::parse((string) $latestApproved->effective_from_utc, 'UTC');
                if ($effectiveFromUtc->lessThanOrEqualTo($latestStart)) {
                    throw new DomainException('New tariff effective_from_utc must be strictly after the previous version effective_from_utc to preserve history.');
                }

                // Close previous active APPROVED version cleanly without altering its historical rate
                DB::table('tariff_versions')
                    ->where('id', $latestApproved->id)
                    ->update([
                        'effective_to_utc' => $effectiveFromUtc->format('Y-m-d H:i:s.u'),
                        'updated_at' => now('UTC'),
                    ]);
            }

            $now = now('UTC');

            return DB::table('tariff_versions')->insertGetId([
                'partner_id' => $partnerId,
                'package_id' => $packageId,
                'version_number' => $nextVersion,
                'pricing_basis' => $pricingBasis,
                'rate_per_gb' => bcadd($ratePerGb, '0', 4),
                'rate_per_hour' => $ratePerHour !== null ? bcadd($ratePerHour, '0', 4) : null,
                'currency_code' => $currency,
                'effective_from_utc' => $effectiveFromUtc->format('Y-m-d H:i:s.u'),
                'effective_to_utc' => null,
                'approved_by_user_id' => $approvedByUserId,
                'approval_status' => $approvalStatus,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function publishPlatformCommissionRule(
        string $ratePercent,
        string $fixedAmount,
        string $currencyCode,
        Carbon $effectiveFromUtc,
        ?int $partnerId = null,
        ?int $packageId = null,
        string $commissionBasis = 'CONFIRMED_USAGE',
        string $liableParty = 'PLATFORM',
    ): int {
        $currency = strtoupper(trim($currencyCode));
        $basis = strtoupper(trim($commissionBasis));
        $liable = strtoupper(trim($liableParty));

        if (! in_array($currency, ChartOfAccountsService::APPROVED_CURRENCIES, true)) {
            throw new DomainException("Unsupported commission currency: {$currency}.");
        }
        if (! in_array($basis, ['CONFIRMED_USAGE', 'EXTERNAL_SALE'], true)) {
            throw new DomainException("Unsupported platform commission basis: {$basis}.");
        }
        if (! in_array($liable, ['PLATFORM', 'PARTNER', 'AGENT'], true)) {
            throw new DomainException("Unsupported commission liable_party: {$liable}.");
        }
        if (! is_numeric($ratePercent) || bccomp($ratePercent, '0', 4) < 0 || bccomp($ratePercent, '100', 4) > 0) {
            throw new DomainException('Platform commission rate_percent must be between 0 and 100.');
        }
        if (! is_numeric($fixedAmount) || bccomp($fixedAmount, '0', 4) < 0) {
            throw new DomainException('Platform commission fixed_amount cannot be negative.');
        }

        return DB::transaction(function () use ($ratePercent, $fixedAmount, $currency, $effectiveFromUtc, $partnerId, $packageId, $basis, $liable): int {
            $scope = DB::table('commission_rule_versions')
                ->where('scope_type', 'PLATFORM_FEE')
                ->where('currency_code', $currency)
                ->where('commission_basis', $basis)
                ->whereNull('effective_to_utc');
            $partnerId === null ? $scope->whereNull('partner_id') : $scope->where('partner_id', $partnerId);
            $packageId === null ? $scope->whereNull('package_id') : $scope->where('package_id', $packageId);

            $latest = $scope->orderByDesc('id')->lockForUpdate()->first();

            if ($latest) {
                DB::table('commission_rule_versions')
                    ->where('id', $latest->id)
                    ->update([
                        'effective_to_utc' => $effectiveFromUtc->format('Y-m-d H:i:s.u'),
                        'updated_at' => now('UTC'),
                    ]);
            }

            $now = now('UTC');

            return DB::table('commission_rule_versions')->insertGetId([
                'scope_type' => 'PLATFORM_FEE',
                'commission_basis' => $basis,
                'liable_party' => $liable,
                'agent_id' => null,
                'partner_id' => $partnerId,
                'package_id' => $packageId,
                'rate_percent' => bcadd($ratePercent, '0', 4),
                'fixed_amount' => bcadd($fixedAmount, '0', 4),
                'currency_code' => $currency,
                'effective_from_utc' => $effectiveFromUtc->format('Y-m-d H:i:s.u'),
                'effective_to_utc' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    /**
     * Resolve the single APPROVED tariff active at observedAtUtc.
     * Specificity priority: (partner, package) -> (partner, null) -> (null, package) -> (null, null).
     */
    public function resolveApprovedTariffAt(Carbon $observedAtUtc, int $partnerId, int $packageId): ?object
    {
        $ts = $observedAtUtc->format('Y-m-d H:i:s.u');
        $candidates = [
            [$partnerId, $packageId],
            [$partnerId, null],
            [null, $packageId],
            [null, null],
        ];

        foreach ($candidates as [$pId, $pkgId]) {
            $query = DB::table('tariff_versions')
                ->where('approval_status', 'APPROVED')
                ->where('effective_from_utc', '<=', $ts)
                ->where(function ($q) use ($ts): void {
                    $q->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', $ts);
                });

            $pId === null ? $query->whereNull('partner_id') : $query->where('partner_id', $pId);
            $pkgId === null ? $query->whereNull('package_id') : $query->where('package_id', $pkgId);

            $found = $query->orderByDesc('version_number')->first();
            if ($found) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Resolve the single unambiguous CONFIRMED_USAGE platform commission rule active at observedAtUtc (ADR-010).
     * Specificity priority: (partner, package) -> (partner, null) -> (null, package) -> (null, null).
     */
    public function resolvePlatformCommissionAt(
        Carbon $observedAtUtc,
        string $currencyCode,
        ?int $partnerId = null,
        ?int $packageId = null,
    ): ?object {
        $ts = $observedAtUtc->format('Y-m-d H:i:s.u');
        $currency = strtoupper($currencyCode);
        $candidates = [
            [$partnerId, $packageId],
            [$partnerId, null],
            [null, $packageId],
            [null, null],
        ];
        $seen = [];

        foreach ($candidates as [$pId, $pkgId]) {
            $sig = ($pId ?? 'null').':'.($pkgId ?? 'null');
            if (isset($seen[$sig])) {
                continue;
            }
            $seen[$sig] = true;

            $query = DB::table('commission_rule_versions')
                ->where('scope_type', 'PLATFORM_FEE')
                ->where('currency_code', $currency)
                ->where(function ($q): void {
                    $q->whereNull('commission_basis')->orWhere('commission_basis', 'CONFIRMED_USAGE');
                })
                ->where('effective_from_utc', '<=', $ts)
                ->where(function ($q) use ($ts): void {
                    $q->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', $ts);
                });

            $pId === null ? $query->whereNull('partner_id') : $query->where('partner_id', $pId);
            $pkgId === null ? $query->whereNull('package_id') : $query->where('package_id', $pkgId);

            $found = $query->orderByDesc('id')->first();
            if ($found) {
                return $found;
            }
        }

        return null;
    }
}
