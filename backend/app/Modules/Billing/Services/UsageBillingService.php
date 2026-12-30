<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use App\Modules\Vouchers\Services\VoucherBatchFundingService;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class UsageBillingService
{
    public const MAX_OUTBOX_ATTEMPTS = 5;

    private const OUTBOX_LEASE_SECONDS = 120;

    public function __construct(
        private readonly DoubleEntryLedgerService $ledger,
        private readonly AccountingPeriodService $periods,
        private readonly TariffManagerService $tariffs,
        private readonly BillingRoundingAggregatorService $rounding,
        private readonly BillingAnomalyHoldService $anomalyHolds,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Price an accepted_usage_record using the immutable APPROVED tariff_version active at observed_at_utc,
     * applying cumulative exact rounding and optional platform commission split (Phase 17.1-17.4 / A19, A24, A25, A28, A29).
     */
    public function processAcceptedUsage(int $acceptedUsageId, ?int $lateTargetPeriodId = null, ?int $actorUserId = null, ?string $explanationText = null, ?int $outboxEventId = null, ?string $leaseToken = null): ?int
    {
        $source = $this->billingSource($acceptedUsageId);
        $voucherId = $source ? (int) $source->voucher_id : null;
        $packageId = $source ? (int) $source->package_id : null;

        return DB::transaction(function () use ($acceptedUsageId, $lateTargetPeriodId, $actorUserId, $explanationText, $voucherId, $packageId, $outboxEventId, $leaseToken): ?int {
            // A tariff publisher takes package write locks. A rating transaction
            // must hold the same package in shared mode before any voucher lock,
            // so the historical-date guard and tariff lookup cannot race posting.
            if ($packageId !== null) {
                DB::table('packages')->where('id', $packageId)->sharedLock()->firstOrFail();
            }
            // Serialize all rating for the same voucher before reading prior gross/commission.
            // Match quota/account-closure lock order (voucher before usage), not merely event identity.
            $voucher = $voucherId ? DB::table('vouchers')->where('id', $voucherId)->lockForUpdate()->first() : null;
            $usage = DB::table('accepted_usage_records')->where('id', $acceptedUsageId)->lockForUpdate()->first();
            if (! $usage) {
                throw new DomainException('Accepted usage record not found.');
            }

            // Fence a relay attempt inside the same transaction as the ledger.
            // Acquire after the voucher and accepted record (the direct/manual
            // posting path already uses that order). The row stays locked until
            // both the ledger and COMPLETED status commit, even if the lease
            // clock expires during this short database-only transaction.
            if ($outboxEventId !== null || $leaseToken !== null) {
                $claim = DB::table('outbox_events')->where('id', $outboxEventId)
                    ->where('event_type', 'usage.accepted.v1')->where('idempotency_key', 'usage:'.$acceptedUsageId)
                    ->where('billing_voucher_id', $usage->voucher_id)
                    ->where('status', 'PENDING')->where('billing_lease_token', $leaseToken)
                    ->where('billing_lease_until_utc', '>', now('UTC'))
                    ->lockForUpdate()->first();
                if ($outboxEventId === null || $leaseToken === null || ! $claim) {
                    throw new DomainException('OUTBOX_LEASE_LOST: Stale billing worker attempt.');
                }
            }

            // Legacy standalone adjustments cannot be safely converted into a
            // usage posting; retain them for authorized financial reconciliation.
            $legacyAdjustment = DB::table('statement_adjustments')
                ->where(function ($query) use ($acceptedUsageId): void {
                    $query->where('idempotency_key', 'late-usage:'.$acceptedUsageId)
                        ->orWhere(function ($source) use ($acceptedUsageId): void {
                            $source->where('source_event_type', 'LATE_ACCEPTED_USAGE')->where('source_event_id', (string) $acceptedUsageId);
                        });
                })->whereNull('linked_entitlement_id')->sharedLock()->exists();
            if ($legacyAdjustment) {
                throw new DomainException('LEGACY_LATE_USAGE_REVIEW_REQUIRED: Existing standalone correction must be reconciled before billing.');
            }

            $existing = DB::table('partner_entitlements')->where('accepted_usage_id', $acceptedUsageId)->sharedLock()->first();
            if ($existing) {
                if ($lateTargetPeriodId !== null) {
                    $link = DB::table('statement_adjustments')->where('linked_entitlement_id', $existing->id)->sharedLock()->first();
                    $snapshot = json_decode((string) $existing->calculation_snapshot_json, true);
                    $zeroLateReplay = $existing->journal_entry_id === null
                        && is_array($snapshot)
                        && ($snapshot['zero_rounded_usage'] ?? false) === true
                        && (int) ($snapshot['late_target_period_id'] ?? 0) === $lateTargetPeriodId
                        && ($explanationText === null || ($snapshot['late_explanation'] ?? null) === trim($explanationText));
                    if (! $zeroLateReplay && (! $link || (int) $link->target_open_period_id !== $lateTargetPeriodId
                        || ($explanationText !== null && $link->explanation_text !== trim($explanationText)))) {
                        throw new DomainException('Late accepted usage already posted with a different payload or period.');
                    }
                }
                $this->markOutboxCompleted($acceptedUsageId);

                return (int) $existing->id;
            }

            // Reject incomplete or unattributed usage records (17.2)
            if (! $usage->partner_id || ! $usage->network_id || ! $usage->voucher_id) {
                throw new DomainException('INCOMPLETE_USAGE_ATTRIBUTION: Accepted usage record is missing trusted partner, network, or voucher attribution.');
            }

            $network = DB::table('networks')->where('id', (int) $usage->network_id)->first();
            if (! $network || (int) $network->partner_id !== (int) $usage->partner_id) {
                throw new DomainException('MISATTRIBUTED_USAGE_NETWORK: Accepted usage network does not exist or does not belong to the attributed partner.');
            }

            if (! $voucher || (int) $voucher->id !== (int) $usage->voucher_id) {
                throw new DomainException('Referenced voucher not found for accepted usage record.');
            }

            $batch = DB::table('voucher_batches')->where('id', $voucher->batch_id)->first();
            $packageVersion = DB::table('package_versions')->where('id', $voucher->package_version_id)->first();
            if (! $batch || ! $packageVersion || (int) $packageVersion->package_id !== $packageId) {
                throw new DomainException('Voucher batch or package version missing for accepted usage record.');
            }

            $observedAt = Carbon::parse($usage->observed_at_utc, 'UTC');
            $tariff = $this->tariffs->resolveApprovedTariffAt($observedAt, (int) $usage->partner_id, (int) $packageVersion->package_id, (int) $usage->network_id);
            if (! $tariff) {
                throw new DomainException('No active approved tariff version found for observed timestamp.');
            }

            $originPeriod = $this->periods->resolveOrCreateForUtc($observedAt);
            $currency = (string) $tariff->currency_code;
            // Serialize statement generation with the same partner parent row.
            DB::table('partners')->where('id', $usage->partner_id)->sharedLock()->firstOrFail();
            $originStatement = DB::table('monthly_statements')
                ->where('partner_id', $usage->partner_id)->where('accounting_period_id', $originPeriod->id)
                ->lockForUpdate()->first();
            $lateOrigin = $originStatement && ($originStatement->lifecycle_status === 'ARCHIVED'
                || ($lateTargetPeriodId !== null && $originStatement->lifecycle_status === 'RECONCILED')) ? $originStatement : null;
            if ($lateTargetPeriodId !== null && ! $lateOrigin) {
                throw new DomainException('Late usage requires a reconciled or archived origin statement.');
            }
            $period = $originPeriod;
            if ($lateOrigin) {
                if ((string) $lateOrigin->currency_code !== $currency) {
                    throw new DomainException('Late usage currency does not match the origin statement.');
                }
                $period = $this->resolveLateTargetPeriod($originPeriod, (int) $usage->partner_id, $currency, $lateTargetPeriodId);
            }

            $pricingBasis = (string) ($tariff->pricing_basis ?? TariffManagerService::BASIS_PER_GB);
            $deltaBytes = (int) $usage->delta_bytes;
            $deltaSeconds = (int) ($usage->delta_seconds ?? 0);

            if ($pricingBasis === TariffManagerService::BASIS_TIME_ONLY_APPROVED) {
                if (! (bool) config('wifi_roam.allow_approved_time_only_tariff', false) && ! (bool) config('wifi_roam.feature_flags.time_only_and_open_plan_enabled', false)) {
                    throw new DomainException('TIME_ONLY_TARIFF_NOT_APPROVED: Time-only billing is blocked by policy.');
                }
                if ($deltaSeconds <= 0) {
                    $this->markOutboxCompleted($acceptedUsageId);

                    return null;
                }
                $calc = $this->rounding->calculateIncrementalTimeEntitlement(
                    voucherId: (int) $usage->voucher_id,
                    partnerId: (int) $usage->partner_id,
                    tariffVersionId: (int) $tariff->id,
                    deltaSeconds: $deltaSeconds,
                    ratePerHour: (string) $tariff->rate_per_hour,
                );
            } else {
                if ($deltaBytes <= 0) {
                    $this->markOutboxCompleted($acceptedUsageId);

                    return null;
                }
                $calc = $this->rounding->calculateIncrementalByteEntitlement(
                    voucherId: (int) $usage->voucher_id,
                    partnerId: (int) $usage->partner_id,
                    tariffVersionId: (int) $tariff->id,
                    deltaBytes: $deltaBytes,
                    ratePerGb: (string) $tariff->rate_per_gb,
                );
            }

            $grossAmount = $calc['incremental_gross'];
            $zeroRounded = bccomp($grossAmount, '0.0000', 4) === 0;

            if ($period->status !== 'OPEN') {
                throw new DomainException('LATE_USAGE_TARGET_REVIEW_REQUIRED: Posting period is not open.');
            }
            if ($batch->funding_type === 'COMMERCIAL_PREPAID' && in_array((string) $voucher->status, ['GENERATED', 'CANCELLED'], true)) {
                throw new DomainException("UNFUNDED_COMMERCIAL_VOUCHER: Commercial voucher #{$voucher->id} in status {$voucher->status} lacks funded sale coverage (A29).");
            }

            if ($batch->funding_type === 'COMMERCIAL_PREPAID') {
                VoucherBatchFundingService::assertCommercialUsageCovered($voucher, $grossAmount, $currency);
            }

            $commissionRule = $this->tariffs->resolvePlatformCommissionAt($observedAt, $currency, (int) $usage->partner_id, (int) $packageVersion->package_id, (int) $usage->network_id);
            $split = $this->rounding->splitPlatformCommission(
                grossAmount: $grossAmount,
                commissionRule: $commissionRule,
                exactCumulativeGross: $calc['exact_cumulative_gross'],
                voucherId: (int) $usage->voucher_id,
                partnerId: (int) $usage->partner_id,
                tariffVersionId: (int) $tariff->id,
            );
            $platformCommission = $split['platform_commission'];
            $netPartnerAmount = $split['net_partner_amount'];

            $sponsorType = null;
            $sponsorPartnerId = null;
            $promotionalBudgetId = null;
            $journalLines = [];
            if ($zeroRounded && in_array($batch->funding_type, ['PROMO_PLATFORM', 'PROMO_PARTNER'], true)) {
                $promotionalBudgetId = (int) $batch->promotional_budget_id;
                $budget = DB::table('promotional_budgets')->where('id', $promotionalBudgetId)->lockForUpdate()->first();
                if (! $budget || $budget->status !== 'ACTIVE') {
                    throw new DomainException('PROMO_BUDGET_INACTIVE: Promotional voucher lacks an active funded budget.');
                }
                $sponsorType = (string) $budget->sponsor_type;
                $sponsorPartnerId = $budget->sponsor_partner_id !== null ? (int) $budget->sponsor_partner_id : null;
            }
            if (! $zeroRounded) {
                $partnerPayableAccountId = $this->ledger->ensureAccount(
                    code: "LIABILITY:PARTNER_PAYABLE:{$usage->partner_id}:{$currency}",
                    name: "Partner #{$usage->partner_id} Settlement Payable ({$currency})",
                    accountType: 'LIABILITY',
                    ownerType: 'PARTNER',
                    ownerId: (int) $usage->partner_id,
                    currencyCode: $currency,
                );

                // Explicit funding/budget coverage enforcement (Phase 17.9 & 18.7 / A24, A29)
                if (in_array($batch->funding_type, ['PROMO_PLATFORM', 'PROMO_PARTNER'], true)) {
                    $budgetId = (int) $batch->promotional_budget_id;
                    $promotionalBudgetId = $budgetId;
                    $budget = DB::table('promotional_budgets')->where('id', $budgetId)->lockForUpdate()->first();
                    if (! $budget) {
                        throw new DomainException('Promotional voucher references missing funded budget (A24).');
                    }
                    if ((string) $budget->status !== 'ACTIVE') {
                        throw new DomainException("PROMO_BUDGET_INACTIVE: Promotional budget #{$budgetId} is {$budget->status} and cannot fund new usage (A24/A29).");
                    }

                    $sponsorType = (string) $budget->sponsor_type;
                    $sponsorPartnerId = $budget->sponsor_partner_id !== null ? (int) $budget->sponsor_partner_id : null;
                    $newConsumed = bcadd((string) $budget->consumed_amount, $grossAmount, 4);
                    if (bccomp($newConsumed, (string) $budget->total_budget_amount, 4) > 0) {
                        throw new DomainException("PROMO_BUDGET_EXPOSURE_EXCEEDED: Consumption exceeds approved promotional budget #{$budgetId} ceiling (A24/A29).");
                    }

                    $debitAccountId = $this->ledger->ensureAccount(
                        code: "EXPENSE:PROMO_BUDGET:{$budgetId}:{$currency}",
                        name: "Promotional Budget #{$budgetId} Expense ({$currency})",
                        accountType: 'EXPENSE',
                        ownerType: $batch->funding_type === 'PROMO_PARTNER' ? 'PARTNER' : 'PLATFORM',
                        ownerId: $batch->funding_type === 'PROMO_PARTNER' ? (int) $budget->sponsor_partner_id : null,
                        currencyCode: $currency,
                    );

                    // Move reserved -> consumed on promotional budget safely within CHECK bounds
                    $newReserved = bcsub((string) $budget->reserved_amount, $grossAmount, 4);
                    if (bccomp($newReserved, '0.0000', 4) < 0) {
                        $newReserved = '0.0000';
                    }
                    DB::table('promotional_budgets')->where('id', $budgetId)->update([
                        'reserved_amount' => $newReserved,
                        'consumed_amount' => $newConsumed,
                        'updated_at' => now('UTC'),
                    ]);
                } else {
                    $debitAccountId = $this->ledger->ensureAccount(
                        code: "LIABILITY:DEFERRED_VOUCHER_LIABILITY:{$currency}",
                        name: "Deferred Prepaid Voucher Liability ({$currency})",
                        accountType: 'LIABILITY',
                        ownerType: 'PLATFORM',
                        ownerId: null,
                        currencyCode: $currency,
                    );
                }

                $journalLines = [
                    ['account_id' => $debitAccountId, 'debit' => $grossAmount],
                ];
                if (bccomp($netPartnerAmount, '0.0000', 4) > 0) {
                    $journalLines[] = ['account_id' => $partnerPayableAccountId, 'credit' => $netPartnerAmount];
                }
                if (bccomp($platformCommission, '0.0000', 4) > 0) {
                    $platformRevenueId = $this->ledger->ensureAccount(
                        code: "REVENUE:PLATFORM_FEE:{$currency}",
                        name: "Platform Roaming Fee Revenue ({$currency})",
                        accountType: 'REVENUE',
                        ownerType: 'PLATFORM',
                        ownerId: null,
                        currencyCode: $currency,
                    );
                    $journalLines[] = ['account_id' => $platformRevenueId, 'credit' => $platformCommission];
                }
            }

            $snapshot = [
                'pricing_basis' => $pricingBasis,
                'delta_bytes' => $deltaBytes,
                'delta_seconds' => $deltaSeconds,
                'tariff_version_id' => (int) $tariff->id,
                'tariff_version_number' => (int) $tariff->version_number,
                'rate_per_gb' => (string) $tariff->rate_per_gb,
                'rate_per_hour' => $tariff->rate_per_hour !== null ? (string) $tariff->rate_per_hour : null,
                'commission_rule_version_id' => $commissionRule !== null ? (int) $commissionRule->id : null,
                'commission_rate_percent' => $commissionRule !== null ? (string) $commissionRule->rate_percent : '0.0000',
                'commission_fixed_amount' => $commissionRule !== null ? (string) $commissionRule->fixed_amount : '0.0000',
                'commission_basis' => $commissionRule !== null ? (string) ($commissionRule->commission_basis ?? 'CONSUMPTION') : null,
                'commission_liable_party' => $commissionRule !== null ? (string) ($commissionRule->liable_party ?? 'PARTNER') : null,
                'funding_type' => (string) $batch->funding_type,
                'promotional_budget_id' => $promotionalBudgetId,
                'sponsor_type' => $sponsorType,
                'sponsor_partner_id' => $sponsorPartnerId,
                'cumulative_calculation' => $calc,
                'zero_rounded_usage' => $zeroRounded,
            ];

            if ($lateOrigin) {
                $snapshot['late_origin_statement_id'] = (int) $lateOrigin->id;
                $snapshot['observed_accounting_period_id'] = (int) $originPeriod->id;
                $snapshot['observed_at_utc'] = (string) $usage->observed_at_utc;
                $snapshot['late_target_period_id'] = (int) $period->id;
                $snapshot['late_explanation'] = $explanationText !== null ? trim($explanationText) : null;
            }

            $idempotencyKey = 'entitlement:usage:'.$acceptedUsageId;
            $journalEntryId = $zeroRounded ? null : $this->ledger->postEntry(
                idempotencyKey: 'je:'.$idempotencyKey,
                eventType: 'PARTNER_USAGE_ENTITLEMENT',
                referenceType: 'accepted_usage_record',
                referenceId: (string) $acceptedUsageId,
                description: "Partner #{$usage->partner_id} usage entitlement ({$deltaBytes} bytes @ {$tariff->rate_per_gb} {$currency}/GB)",
                lines: $journalLines,
                accountingPeriodId: (int) $period->id,
                currencyCode: $currency,
                createdByUserId: $actorUserId,
                postedAtUtc: $lateOrigin ? Carbon::now('UTC') : $observedAt,
                auditMetadata: $snapshot,
            );

            $now = now('UTC');
            $entitlementId = DB::table('partner_entitlements')->insertGetId([
                'idempotency_key' => $idempotencyKey,
                'partner_id' => (int) $usage->partner_id,
                'network_id' => (int) $usage->network_id,
                'accepted_usage_id' => $acceptedUsageId,
                'voucher_id' => (int) $usage->voucher_id,
                'tariff_version_id' => (int) $tariff->id,
                'commission_rule_version_id' => $commissionRule !== null ? (int) $commissionRule->id : null,
                'accounting_period_id' => (int) $period->id,
                'billable_bytes' => $deltaBytes,
                'billable_seconds' => $deltaSeconds,
                'gross_amount' => $grossAmount,
                'platform_commission_amount' => $platformCommission,
                'net_partner_amount' => $netPartnerAmount,
                'currency_code' => $currency,
                'calculation_snapshot_json' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'journal_entry_id' => $journalEntryId,
                'status' => 'CONFIRMED',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($lateOrigin && ! $zeroRounded) {
                // The adjustment is a history link to this very entitlement
                // and journal, never a second financial posting.
                $adjustmentId = DB::table('statement_adjustments')->insertGetId([
                    'idempotency_key' => 'late-usage:'.$acceptedUsageId,
                    'origin_statement_id' => $lateOrigin->id,
                    'origin_accounting_period_id' => $originPeriod->id,
                    'target_open_period_id' => $period->id,
                    'reason_code' => 'LATE_ACCOUNTING_USAGE',
                    'source_event_type' => 'LATE_ACCEPTED_USAGE',
                    'source_event_id' => (string) $acceptedUsageId,
                    'explanation_text' => $explanationText !== null ? trim($explanationText) : "Late accepted usage #{$acceptedUsageId} observed in {$originPeriod->period_code}.",
                    'delta_amount' => $netPartnerAmount,
                    'currency_code' => $currency,
                    'journal_entry_id' => $journalEntryId,
                    'linked_entitlement_id' => $entitlementId,
                    'created_by_user_id' => $actorUserId,
                    'created_at_utc' => $now,
                ]);
                $this->audit->record(
                    action: 'settlement.late_usage_linked',
                    actorUserId: $actorUserId,
                    partnerId: (int) $usage->partner_id,
                    targetType: 'statement_adjustment',
                    targetId: (string) $adjustmentId,
                    metadata: ['accepted_usage_id' => $acceptedUsageId, 'network_id' => (int) $usage->network_id, 'journal_entry_id' => $journalEntryId],
                );
            }

            // Automatic neutral anomaly-review classification & targeted settlement hold (Phase 17.9 / A37)
            $session = $usage->roaming_session_id
                ? DB::table('roaming_sessions')->where('id', (int) $usage->roaming_session_id)->first()
                : null;
            $anomalyFlags = $usage->roaming_session_id
                ? DB::table('raw_accounting_observations')
                    ->where('roaming_session_id', (int) $usage->roaming_session_id)
                    ->whereNotNull('anomaly_flag')
                    ->pluck('anomaly_flag')
                    ->unique()
                    ->values()
                    ->all()
                : [];

            if (($session && (string) $session->state === 'UNCERTAIN') || $anomalyFlags !== []) {
                $classification = $anomalyFlags !== []
                    ? BillingAnomalyHoldService::CLASS_COUNTER_INCONSISTENCY
                    : BillingAnomalyHoldService::CLASS_SESSION_ANOMALY;
                $reasonCode = $anomalyFlags !== [] ? 'COUNTER_ANOMALY_OBSERVED' : 'UNCERTAIN_SESSION_STATE';
                $this->anomalyHolds->placeHoldOnEntitlement(
                    entitlementId: $entitlementId,
                    classification: $classification,
                    reasonCode: $reasonCode,
                    neutralSummary: 'Held pending routine verification of observed accounting/session telemetry.',
                    evidenceSnapshot: [
                        'accepted_usage_id' => $acceptedUsageId,
                        'roaming_session_id' => (int) $usage->roaming_session_id,
                        'session_status' => $session ? (string) $session->state : null,
                        'anomaly_flags' => $anomalyFlags,
                        'delta_bytes' => $deltaBytes,
                        'gross_amount' => $grossAmount,
                        'net_partner_amount' => $netPartnerAmount,
                    ],
                    actorUserId: null,
                    idempotencyKey: 'anomaly-hold:auto:usage:'.$acceptedUsageId,
                );
            }

            $this->markOutboxCompleted($acceptedUsageId);

            return $entitlementId;
        }, 3);
    }

    /** Immutable source lookup, before acquiring canonical package/voucher locks. */
    public function billingSource(int $acceptedUsageId): ?object
    {
        return DB::table('accepted_usage_records as u')
            ->join('vouchers as v', 'v.id', '=', 'u.voucher_id')
            ->join('package_versions as p', 'p.id', '=', 'v.package_version_id')
            ->where('u.id', $acceptedUsageId)->select('u.voucher_id', 'p.package_id')->first();
    }

    /**
     * Process a bounded number of due events. PENDING includes live leases so
     * maintenance/drain and backlog reporting cannot overlook in-flight work.
     * Only the oldest unresolved event per voucher is a claim candidate.
     */
    public function processPendingOutbox(int $batchLimit = 500): int
    {
        $limit = max(1, min($batchLimit, 1000));
        $examined = 0;
        $processed = 0;
        while ($examined < $limit) {
            $now = Carbon::now('UTC');
            $ids = DB::table('outbox_events as candidate')
                ->where('candidate.event_type', 'usage.accepted.v1')
                ->where('candidate.status', 'PENDING')
                ->where(fn ($q) => $q->whereNull('candidate.billing_lease_until_utc')->orWhere('candidate.billing_lease_until_utc', '<=', $now))
                ->where(fn ($q) => $q->where('candidate.attempts', 0)->orWhere('candidate.available_at_utc', '<=', $now))
                ->whereNotExists(function ($prior): void {
                    $prior->selectRaw('1')->from('outbox_events as predecessor')
                        ->whereColumn('predecessor.billing_voucher_id', 'candidate.billing_voucher_id')
                        ->whereColumn('predecessor.id', '<', 'candidate.id')
                        ->where('predecessor.event_type', 'usage.accepted.v1')
                        ->whereIn('predecessor.status', ['PENDING', 'NEEDS_REVIEW', 'DEAD_LETTER', 'FAILED']);
                })
                ->orderBy('candidate.id')
                ->limit($limit - $examined)
                ->pluck('candidate.id');
            if ($ids->isEmpty()) {
                break;
            }

            foreach ($ids as $id) {
                $examined++;
                $claim = $this->claimBillingEvent((int) $id);
                if ($claim === null) {
                    continue;
                }

                try {
                    $this->processAcceptedUsage($claim['usage_id'], outboxEventId: (int) $id, leaseToken: $claim['token']);
                    $processed++;
                } catch (Throwable $e) {
                    if ($e instanceof DomainException && str_starts_with($e->getMessage(), 'OUTBOX_LEASE_LOST:')) {
                        continue;
                    }
                    $reviewCode = null;
                    foreach (['LEGACY_LATE_USAGE_REVIEW_REQUIRED', 'LATE_USAGE_TARGET_REVIEW_REQUIRED', 'VOUCHER_FUNDING_REVIEW_REQUIRED', 'AMBIGUOUS_TARIFF_SCOPE', 'AMBIGUOUS_COMMISSION_SCOPE'] as $code) {
                        if ($e instanceof DomainException && str_starts_with($e->getMessage(), $code.':')) {
                            $reviewCode = $code;
                            break;
                        }
                    }
                    $changes = [
                        'billing_lease_token' => null,
                        'billing_lease_until_utc' => null,
                        'last_error' => $reviewCode ?? 'USAGE_BILLING_FAILED',
                    ];
                    if ($reviewCode !== null) {
                        $changes['status'] = 'NEEDS_REVIEW';
                    } elseif ($claim['attempts'] >= self::MAX_OUTBOX_ATTEMPTS) {
                        $changes['status'] = 'DEAD_LETTER';
                        $changes['processed_at_utc'] = Carbon::now('UTC');
                    } else {
                        $backoffSeconds = min(300, 10 * (2 ** ($claim['attempts'] - 1)));
                        $changes['available_at_utc'] = Carbon::now('UTC')->addSeconds($backoffSeconds);
                    }

                    // A stale worker may neither overwrite a reclaimed token
                    // nor turn a successfully completed event into a failure.
                    DB::table('outbox_events')->where('id', $id)
                        ->where('status', 'PENDING')->where('billing_lease_token', $claim['token'])
                        ->update($changes);
                }
            }
        }

        return $processed;
    }

    /** Drain a bounded backlog during maintenance; callers still verify zero pending work. */
    public function drainPendingOutbox(int $maxBatches = 10): int
    {
        $processed = 0;
        for ($batch = 0; $batch < max(1, min($maxBatches, 20)); $batch++) {
            $before = DB::table('outbox_events')->where('event_type', 'usage.accepted.v1')->where('status', 'PENDING')->count();
            if ($before === 0) {
                break;
            }
            $processed += $this->processPendingOutbox();
            $after = DB::table('outbox_events')->where('event_type', 'usage.accepted.v1')->where('status', 'PENDING')->count();
            if ($after >= $before) {
                break;
            }
        }

        return $processed;
    }

    /** @return array{usage_id: int, token: string, attempts: int}|null */
    private function claimBillingEvent(int $eventId): ?array
    {
        return DB::transaction(function () use ($eventId): ?array {
            $now = Carbon::now('UTC');
            $event = DB::table('outbox_events')->where('id', $eventId)
                ->where('event_type', 'usage.accepted.v1')->where('status', 'PENDING')
                ->where(fn ($q) => $q->whereNull('billing_lease_until_utc')->orWhere('billing_lease_until_utc', '<=', $now))
                ->where(fn ($q) => $q->where('attempts', 0)->orWhere('available_at_utc', '<=', $now))
                ->lockForUpdate()->first();
            if (! $event) {
                return null;
            }

            $payload = json_decode((string) $event->payload_json, true);
            $usageId = is_array($payload) && isset($payload['accepted_usage_id'])
                && (is_int($payload['accepted_usage_id']) || is_string($payload['accepted_usage_id']))
                ? filter_var($payload['accepted_usage_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;
            $voucherId = $usageId !== false && $event->idempotency_key === 'usage:'.$usageId
                ? DB::table('accepted_usage_records')->where('id', $usageId)->value('voucher_id')
                : null;
            if (! $voucherId || ($event->billing_voucher_id !== null && (int) $event->billing_voucher_id !== (int) $voucherId)) {
                // Invalid payloads / keys never rate arbitrary accepted records.
                DB::table('outbox_events')->where('id', $eventId)->update([
                    'status' => 'DEAD_LETTER',
                    'attempts' => min(255, (int) $event->attempts + 1),
                    'last_error' => 'OUTBOX_EVENT_SOURCE_INVALID',
                    'billing_lease_token' => null,
                    'billing_lease_until_utc' => null,
                    'processed_at_utc' => $now,
                ]);

                return null;
            }

            if ($event->billing_voucher_id === null) {
                // Legacy/manual producer compatibility; derive scope from the
                // immutable accepted record after checking the exact event key.
                DB::table('outbox_events')->where('id', $eventId)->update(['billing_voucher_id' => $voucherId]);
            }

            // Recheck ordering while holding the candidate row. The second
            // predicate catches old/manual unindexed rows with valid usage keys.
            $predecessor = DB::table('outbox_events as prior')->where('prior.event_type', 'usage.accepted.v1')
                ->where('prior.id', '<', $eventId)
                ->whereIn('prior.status', ['PENDING', 'NEEDS_REVIEW', 'DEAD_LETTER', 'FAILED'])
                ->where(function ($q) use ($voucherId): void {
                    $q->where('prior.billing_voucher_id', $voucherId)
                        ->orWhere(function ($legacy) use ($voucherId): void {
                            $legacy->whereNull('prior.billing_voucher_id')->whereExists(function ($source) use ($voucherId): void {
                                $source->selectRaw('1')->from('accepted_usage_records as u')
                                    ->where('u.voucher_id', $voucherId)
                                    ->whereRaw("prior.idempotency_key = CONCAT('usage:', u.id)");
                            });
                        });
                })->sharedLock()->exists();
            if ($predecessor) {
                return null;
            }

            if ((int) $event->attempts >= self::MAX_OUTBOX_ATTEMPTS) {
                DB::table('outbox_events')->where('id', $eventId)->update([
                    'status' => 'DEAD_LETTER',
                    'last_error' => 'OUTBOX_ATTEMPTS_EXHAUSTED',
                    'billing_lease_token' => null,
                    'billing_lease_until_utc' => null,
                    'processed_at_utc' => $now,
                ]);

                return null;
            }
            $token = Str::uuid()->toString();
            $attempts = (int) $event->attempts + 1;
            DB::table('outbox_events')->where('id', $eventId)->update([
                'attempts' => $attempts,
                'billing_lease_token' => $token,
                'billing_lease_until_utc' => $now->copy()->addSeconds(self::OUTBOX_LEASE_SECONDS),
            ]);

            return ['usage_id' => (int) $usageId, 'token' => $token, 'attempts' => $attempts];
        }, 3);
    }

    private function resolveLateTargetPeriod(object $origin, int $partnerId, string $currency, ?int $requestedPeriodId): object
    {
        // Automatic processing uses the current business period, never an
        // older or future month merely because its accounting period is open.
        $targetPeriodId = $requestedPeriodId ?? (int) $this->periods->resolveOrCreateForUtc(Carbon::now('UTC'))->id;
        $query = DB::table('accounting_periods')->where('id', $targetPeriodId)
            ->where('status', 'OPEN')->where('period_code', '>', $origin->period_code);
        $query->whereNotExists(function ($statement) use ($partnerId, $currency): void {
            $statement->selectRaw('1')->from('monthly_statements')
                ->whereColumn('monthly_statements.accounting_period_id', 'accounting_periods.id')
                ->where('partner_id', $partnerId)
                ->where(function ($invalid) use ($currency): void {
                    $invalid->where('lifecycle_status', '!=', 'OPEN')->orWhere('currency_code', '!=', $currency);
                });
        });
        $target = $query->orderBy('period_code')->sharedLock()->first();
        if (! $target) {
            throw new DomainException('LATE_USAGE_TARGET_REVIEW_REQUIRED: No eligible later OPEN period exists.');
        }

        // Lock the target statement (or its unique-key gap) and revalidate.
        $statement = DB::table('monthly_statements')->where('partner_id', $partnerId)
            ->where('accounting_period_id', $target->id)->lockForUpdate()->first();
        if ($statement && ($statement->lifecycle_status !== 'OPEN' || $statement->currency_code !== $currency)) {
            throw new DomainException('LATE_USAGE_TARGET_REVIEW_REQUIRED: Target statement is no longer open.');
        }

        return $target;
    }

    private function markOutboxCompleted(int $acceptedUsageId): void
    {
        DB::table('outbox_events')
            ->where('idempotency_key', 'usage:'.$acceptedUsageId)
            ->where('event_type', 'usage.accepted.v1')
            ->where('status', '!=', 'COMPLETED')
            ->update([
                'status' => 'COMPLETED',
                'last_error' => null,
                'billing_lease_token' => null,
                'billing_lease_until_utc' => null,
                'available_at_utc' => now('UTC'),
                'processed_at_utc' => now('UTC'),
            ]);
    }
}
