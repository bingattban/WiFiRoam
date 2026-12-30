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
        ?int $networkId = null,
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
            if (! $this->isDecimal($ratePerGb) || bccomp($ratePerGb, '0.0000', 4) <= 0) {
                throw new DomainException('Per-GB tariff rate must be strictly positive.');
            }
        } elseif ($ratePerHour === null || ! $this->isDecimal($ratePerHour) || bccomp($ratePerHour, '0.0000', 4) <= 0) {
            throw new DomainException('Approved time-only tariff requires a strictly positive rate_per_hour.');
        }

        if (! $this->isDecimal($ratePerGb) || ($ratePerHour !== null && ! $this->isDecimal($ratePerHour))) {
            throw new DomainException('Tariff rates must be plain nonnegative DECIMAL(18,4) values.');
        }

        $effectiveFromUtc = $effectiveFromUtc->copy()->setTimezone('UTC');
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
            $approvalStatus,
            $networkId
        ): int {
            VoucherBatchFundingService::lockTariffFundingPolicy();
            $this->assertNetworkOwner($networkId, $partnerId);
            if ($approvalStatus === 'APPROVED') {
                $this->assertNoRatedHistoryAfter($effectiveFromUtc, $partnerId, $packageId, $networkId);
                VoucherBatchFundingService::assertTariffCompatible($packageId, $ratePerGb, $currency, $pricingBasis);
            }

            $scope = DB::table('tariff_versions');
            $networkId === null ? $scope->whereNull('network_id') : $scope->where('network_id', $networkId);
            $partnerId === null ? $scope->whereNull('partner_id') : $scope->where('partner_id', $partnerId);
            $packageId === null ? $scope->whereNull('package_id') : $scope->where('package_id', $packageId);

            $latestAny = (clone $scope)->orderByDesc('version_number')->lockForUpdate()->first();
            $nextVersion = $latestAny ? ((int) $latestAny->version_number + 1) : 1;

            $openApproved = (clone $scope)
                ->where('approval_status', 'APPROVED')
                ->whereNull('effective_to_utc')
                ->orderByDesc('version_number')
                ->limit(2)->lockForUpdate()->get();
            if ($openApproved->count() > 1) {
                throw new DomainException('AMBIGUOUS_TARIFF_SCOPE: Multiple open approved tariff versions require reconciliation.');
            }
            $latestApproved = $openApproved->first();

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
                'network_id' => $networkId,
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
        ?int $networkId = null,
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
        if (! $this->isDecimal($ratePercent, 3) || bccomp($ratePercent, '0', 4) < 0 || bccomp($ratePercent, '100', 4) > 0) {
            throw new DomainException('Platform commission rate_percent must be between 0 and 100.');
        }
        if (! $this->isDecimal($fixedAmount) || bccomp($fixedAmount, '0', 4) < 0) {
            throw new DomainException('Platform commission fixed_amount cannot be negative.');
        }

        $effectiveFromUtc = $effectiveFromUtc->copy()->setTimezone('UTC');

        return DB::transaction(function () use ($ratePercent, $fixedAmount, $currency, $effectiveFromUtc, $partnerId, $packageId, $basis, $liable, $networkId): int {
            VoucherBatchFundingService::lockTariffFundingPolicy();
            $this->assertNetworkOwner($networkId, $partnerId);
            if ($basis === 'CONFIRMED_USAGE') {
                $this->assertNoRatedHistoryAfter($effectiveFromUtc, $partnerId, $packageId, $networkId, $currency);
            }
            $scope = DB::table('commission_rule_versions')
                ->where('scope_type', 'PLATFORM_FEE')
                ->where('currency_code', $currency)
                ->where(function ($q) use ($basis): void {
                    $q->where('commission_basis', $basis);
                    if ($basis === 'CONFIRMED_USAGE') {
                        $q->orWhereNull('commission_basis');
                    }
                })
                ->whereNull('effective_to_utc');
            $networkId === null ? $scope->whereNull('network_id') : $scope->where('network_id', $networkId);
            $partnerId === null ? $scope->whereNull('partner_id') : $scope->where('partner_id', $partnerId);
            $packageId === null ? $scope->whereNull('package_id') : $scope->where('package_id', $packageId);

            $openRules = $scope->orderByDesc('id')->limit(2)->lockForUpdate()->get();
            if ($openRules->count() > 1) {
                throw new DomainException('AMBIGUOUS_COMMISSION_SCOPE: Multiple open rules require reconciliation.');
            }
            $latest = $openRules->first();

            if ($latest) {
                if ($effectiveFromUtc->lessThanOrEqualTo(Carbon::parse((string) $latest->effective_from_utc, 'UTC'))) {
                    throw new DomainException('New commission effective_from_utc must be strictly after the previous version effective_from_utc.');
                }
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
                'network_id' => $networkId,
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
     * Network-specific package, then network-wide; otherwise preserve existing partner/package precedence.
     */
    public function resolveApprovedTariffAt(Carbon $observedAtUtc, int $partnerId, int $packageId, ?int $networkId = null): ?object
    {
        $ts = $observedAtUtc->copy()->setTimezone('UTC')->format('Y-m-d H:i:s.u');
        $candidates = $this->scopeCandidates($partnerId, $packageId, $networkId);

        foreach ($candidates as [$netId, $pId, $pkgId]) {
            $query = DB::table('tariff_versions')
                ->where('approval_status', 'APPROVED')
                ->where('effective_from_utc', '<=', $ts)
                ->where(function ($q) use ($ts): void {
                    $q->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', $ts);
                });

            $netId === null ? $query->whereNull('network_id') : $query->where('network_id', $netId);
            $pId === null ? $query->whereNull('partner_id') : $query->where('partner_id', $pId);
            $pkgId === null ? $query->whereNull('package_id') : $query->where('package_id', $pkgId);

            if (DB::transactionLevel() > 0) {
                $query->sharedLock();
            }
            $matches = $query->orderByDesc('version_number')->limit(2)->get();
            if ($matches->count() > 1) {
                throw new DomainException('AMBIGUOUS_TARIFF_SCOPE: Multiple approved tariff versions are effective for one scope.');
            }
            if ($matches->isNotEmpty()) {
                return $matches->first();
            }
        }

        return null;
    }

    /**
     * Resolve the single unambiguous CONFIRMED_USAGE platform commission rule active at observedAtUtc (ADR-010).
     * Network-specific package, then network-wide; otherwise preserve existing partner/package precedence.
     */
    public function resolvePlatformCommissionAt(
        Carbon $observedAtUtc,
        string $currencyCode,
        ?int $partnerId = null,
        ?int $packageId = null,
        ?int $networkId = null,
    ): ?object {
        $ts = $observedAtUtc->copy()->setTimezone('UTC')->format('Y-m-d H:i:s.u');
        $currency = strtoupper($currencyCode);
        $candidates = $this->scopeCandidates($partnerId, $packageId, $networkId);
        $seen = [];

        foreach ($candidates as [$netId, $pId, $pkgId]) {
            $sig = ($netId ?? 'null').':'.($pId ?? 'null').':'.($pkgId ?? 'null');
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

            $netId === null ? $query->whereNull('network_id') : $query->where('network_id', $netId);
            $pId === null ? $query->whereNull('partner_id') : $query->where('partner_id', $pId);
            $pkgId === null ? $query->whereNull('package_id') : $query->where('package_id', $pkgId);

            if (DB::transactionLevel() > 0) {
                $query->sharedLock();
            }
            $matches = $query->orderByDesc('id')->limit(2)->get();
            if ($matches->count() > 1) {
                throw new DomainException('AMBIGUOUS_COMMISSION_SCOPE: Multiple platform commission rules are effective for one scope.');
            }
            if ($matches->isNotEmpty()) {
                return $matches->first();
            }
        }

        return null;
    }

    /** Network scopes cannot be applied to another partner. */
    private function assertNetworkOwner(?int $networkId, ?int $partnerId): void
    {
        if ($networkId !== null && ($partnerId === null || ! DB::table('networks')
            ->where('id', $networkId)->where('partner_id', $partnerId)->exists())) {
            throw new DomainException('NETWORK_SCOPE_INVALID: Network must belong to the selected partner.');
        }
    }

    /** @return list<array{?int, ?int, ?int}> */
    private function scopeCandidates(?int $partnerId, ?int $packageId, ?int $networkId): array
    {
        $this->assertNetworkOwner($networkId, $partnerId);

        return array_merge(
            $networkId === null ? [] : [[$networkId, $partnerId, $packageId], [$networkId, $partnerId, null]],
            [[null, $partnerId, $packageId], [null, $partnerId, null], [null, null, $packageId], [null, null, null]],
        );
    }

    /**
     * Publishing a historic effective date is legitimate before first rating,
     * but never silently changes the applicable catalogue for posted history.
     * A broad scope is checked conservatively, including specific overrides.
     */
    private function assertNoRatedHistoryAfter(Carbon $effectiveFromUtc, ?int $partnerId, ?int $packageId, ?int $networkId, ?string $currency = null): void
    {
        $history = DB::table('partner_entitlements as e')
            ->join('accepted_usage_records as u', 'u.id', '=', 'e.accepted_usage_id')
            ->join('vouchers as v', 'v.id', '=', 'u.voucher_id')
            ->join('package_versions as p', 'p.id', '=', 'v.package_version_id')
            ->where('u.observed_at_utc', '>=', $effectiveFromUtc->format('Y-m-d H:i:s.u'));
        if ($partnerId !== null) {
            $history->where('u.partner_id', $partnerId);
        }
        if ($packageId !== null) {
            $history->where('p.package_id', $packageId);
        }
        if ($networkId !== null) {
            $history->where('u.network_id', $networkId);
        }
        if ($currency !== null) {
            $history->where('e.currency_code', $currency);
        }
        if ($history->sharedLock()->exists()) {
            throw new DomainException('RATED_HISTORY_REWRITE_REJECTED: Effective date overlaps previously rated usage.');
        }
    }

    private function isDecimal(string $amount, int $integerDigits = 14): bool
    {
        return preg_match('/^\d{1,'.$integerDigits.'}(\.\d{1,4})?$/D', $amount) === 1;
    }
}
