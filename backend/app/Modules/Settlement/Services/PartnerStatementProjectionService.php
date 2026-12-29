<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

final class PartnerStatementProjectionService
{
    public function __construct(private readonly NetworkPaymentAllocationService $networkAllocations) {}

    /**
     * Compute non-negative DECIMAL(18,4) outstanding balance from authoritative net payable and paid totals.
     */
    public function calculateOutstandingBalance(string|int $netPayableAmount, string|int $paidAmount): string
    {
        $outstanding = bcsub((string) $netPayableAmount, (string) $paidAmount, 4);
        if (bccomp($outstanding, '0.0000', 4) < 0) {
            return '0.0000';
        }

        return $outstanding;
    }

    /**
     * Compute live partner-level and per-network monthly statement projections strictly from accepted usage,
     * entitlements, optional customer links, adjustments, holds, and payments (Step 19.2, A31).
     *
     * Guest vouchers without an explicit voucher_customer_links row are NEVER counted as identified customers.
     *
     * @return array{
     *   partner_id: int,
     *   accounting_period_id: int,
     *   currency_code: string,
     *   total_confirmed_bytes: int,
     *   distinct_vouchers_count: int,
     *   known_registered_customers_count: int,
     *   guest_vouchers_count: int,
     *   gross_entitlement_amount: string,
     *   provisional_amount: string,
     *   adjustments_amount: string,
     *   holds_amount: string,
     *   net_payable_amount: string,
     *   paid_amount: string,
     *   outstanding_balance: string,
     *   networks: array<int, array{
     *     network_id: int,
     *     network_code: string,
     *     network_name: string,
     *     accepted_bytes: int,
     *     distinct_vouchers_count: int,
     *     known_registered_customers_count: int,
     *     guest_vouchers_count: int,
     *     confirmed_entitlement_amount: string,
     *     provisional_amount: string,
     *     currency_code: string
     *   }>,
     *   evidence_fingerprint: string
     * }
     */
    public function computeForPartnerPeriod(
        int $partnerId,
        int $accountingPeriodId,
        string $currencyCode = 'YER',
        ?int $statementId = null,
    ): array {
        $rows = DB::table('partner_entitlements AS pe')
            ->join('accepted_usage_records AS aur', 'aur.id', '=', 'pe.accepted_usage_id')
            ->join('networks AS n', 'n.id', '=', 'aur.network_id')
            ->leftJoin('voucher_customer_links AS vcl', 'vcl.voucher_id', '=', 'aur.voucher_id')
            ->where('pe.partner_id', $partnerId)
            ->where('pe.accounting_period_id', $accountingPeriodId)
            ->where('pe.currency_code', $currencyCode)
            ->where('n.partner_id', $partnerId)
            ->select([
                'pe.id AS entitlement_id',
                'pe.status AS entitlement_status',
                'pe.billable_bytes',
                'pe.gross_amount',
                'pe.platform_commission_amount',
                'pe.net_partner_amount',
                'pe.journal_entry_id',
                'aur.voucher_id',
                'aur.network_id',
                'n.code AS network_code',
                'n.name AS network_name',
                'vcl.customer_user_id',
            ])
            ->orderBy('pe.id')
            ->get();

        $totalConfirmedBytes = 0;
        $grossConsumption = '0.0000';
        $platformCommission = '0.0000';
        $grossEntitlement = '0.0000';
        $provisionalTotal = '0.0000';

        /** @var array<int, true> $partnerVouchers */
        $partnerVouchers = [];
        /** @var array<int, true> $partnerCustomers */
        $partnerCustomers = [];
        /** @var array<int, true> $partnerGuestVouchers */
        $partnerGuestVouchers = [];

        /** @var array<int, array{network_id: int, network_code: string, network_name: string, accepted_bytes: int, vouchers: array<int, true>, customers: array<int, true>, guest_vouchers: array<int, true>, confirmed_entitlement_amount: string, provisional_amount: string}> $byNetwork */
        $byNetwork = [];
        $evidenceEntitlements = [];

        foreach ($rows as $row) {
            $status = (string) $row->entitlement_status;
            $netId = (int) $row->network_id;
            $voucherId = (int) $row->voucher_id;
            $customerUserId = $row->customer_user_id !== null ? (int) $row->customer_user_id : null;
            $bytes = (int) $row->billable_bytes;
            $grossAmt = bcadd((string) $row->gross_amount, '0', 4);
            $commAmt = bcadd((string) $row->platform_commission_amount, '0', 4);
            $amount = bcadd((string) $row->net_partner_amount, '0', 4);

            $evidenceEntitlements[] = [
                'id' => (int) $row->entitlement_id,
                'status' => $status,
                'bytes' => $bytes,
                'net' => $amount,
                'je' => (int) $row->journal_entry_id,
                'net_id' => $netId,
                'voucher_id' => $voucherId,
                'customer_id' => $customerUserId,
            ];

            if (! in_array($status, ['CONFIRMED', 'HELD_FOR_REVIEW', 'HELD_ANOMALY', 'PROVISIONAL'], true)) {
                continue;
            }

            if (! isset($byNetwork[$netId])) {
                $byNetwork[$netId] = [
                    'network_id' => $netId,
                    'network_code' => (string) $row->network_code,
                    'network_name' => (string) $row->network_name,
                    'accepted_bytes' => 0,
                    'vouchers' => [],
                    'customers' => [],
                    'guest_vouchers' => [],
                    'gross_consumption_amount' => '0.0000',
                    'platform_commission_amount' => '0.0000',
                    'confirmed_entitlement_amount' => '0.0000',
                    'provisional_amount' => '0.0000',
                ];
            }

            if ($status === 'CONFIRMED') {
                $totalConfirmedBytes += $bytes;
                $grossConsumption = bcadd($grossConsumption, $grossAmt, 4);
                $platformCommission = bcadd($platformCommission, $commAmt, 4);
                $grossEntitlement = bcadd($grossEntitlement, $amount, 4);
                $byNetwork[$netId]['accepted_bytes'] += $bytes;
                $byNetwork[$netId]['gross_consumption_amount'] = bcadd($byNetwork[$netId]['gross_consumption_amount'], $grossAmt, 4);
                $byNetwork[$netId]['platform_commission_amount'] = bcadd($byNetwork[$netId]['platform_commission_amount'], $commAmt, 4);
                $byNetwork[$netId]['confirmed_entitlement_amount'] = bcadd(
                    $byNetwork[$netId]['confirmed_entitlement_amount'],
                    $amount,
                    4
                );
                $byNetwork[$netId]['vouchers'][$voucherId] = true;
                $partnerVouchers[$voucherId] = true;

                if ($customerUserId !== null) {
                    $byNetwork[$netId]['customers'][$customerUserId] = true;
                    $partnerCustomers[$customerUserId] = true;
                } else {
                    $byNetwork[$netId]['guest_vouchers'][$voucherId] = true;
                    $partnerGuestVouchers[$voucherId] = true;
                }
            } elseif (in_array($status, ['HELD_FOR_REVIEW', 'HELD_ANOMALY', 'PROVISIONAL'], true)) {
                $provisionalTotal = bcadd($provisionalTotal, $amount, 4);
                $byNetwork[$netId]['provisional_amount'] = bcadd(
                    $byNetwork[$netId]['provisional_amount'],
                    $amount,
                    4
                );
            }
        }

        ksort($byNetwork);
        $networks = [];
        foreach ($byNetwork as $net) {
            $networks[] = [
                'network_id' => $net['network_id'],
                'network_code' => $net['network_code'],
                'network_name' => $net['network_name'],
                'accepted_bytes' => $net['accepted_bytes'],
                'distinct_vouchers_count' => count($net['vouchers']),
                'known_registered_customers_count' => count($net['customers']),
                'guest_vouchers_count' => count($net['guest_vouchers']),
                'gross_consumption_amount' => $net['gross_consumption_amount'],
                'platform_commission_amount' => $net['platform_commission_amount'],
                'confirmed_entitlement_amount' => $net['confirmed_entitlement_amount'],
                'provisional_amount' => $net['provisional_amount'],
                'currency_code' => $currencyCode,
            ];
        }

        $adjustmentRows = DB::table('statement_adjustments AS sa')
            ->join('monthly_statements AS origin', 'origin.id', '=', 'sa.origin_statement_id')
            ->where('origin.partner_id', $partnerId)
            ->where('sa.target_open_period_id', $accountingPeriodId)
            ->where('sa.currency_code', $currencyCode)
            ->select(['sa.id', 'sa.delta_amount', 'sa.journal_entry_id', 'sa.linked_entitlement_id'])
            ->orderBy('sa.id')
            ->get();

        $adjustmentsAmount = '0.0000';
        $evidenceAdjustments = [];
        foreach ($adjustmentRows as $adj) {
            $delta = bcadd((string) $adj->delta_amount, '0', 4);
            // Usage-linked history is already included in the entitlement rows.
            if ($adj->linked_entitlement_id === null) {
                $adjustmentsAmount = bcadd($adjustmentsAmount, $delta, 4);
            }
            $evidenceAdjustments[] = [
                'id' => (int) $adj->id,
                'delta' => $delta,
                'je' => (int) $adj->journal_entry_id,
            ];
        }

        $holdsAmount = '0.0000';
        $paidAmount = '0.0000';
        $evidenceHolds = [];

        if ($statementId !== null) {
            $holdRows = DB::table('payout_holds')
                ->where('monthly_statement_id', $statementId)
                ->select(['id', 'status', 'held_amount'])
                ->orderBy('id')
                ->get();

            foreach ($holdRows as $hold) {
                $held = bcadd((string) $hold->held_amount, '0', 4);
                $evidenceHolds[] = [
                    'id' => (int) $hold->id,
                    'status' => (string) $hold->status,
                    'amount' => $held,
                ];
                if ($hold->status === 'ACTIVE') {
                    $holdsAmount = bcadd($holdsAmount, $held, 4);
                }
            }

            $paidRow = DB::table('settlement_payments')
                ->where('monthly_statement_id', $statementId)
                ->whereIn('payment_status', ['EXECUTED', 'MATCHED'])
                ->selectRaw('COALESCE(SUM(amount), 0) AS total_paid')
                ->first();
            $paidAmount = bcadd((string) ($paidRow->total_paid ?? '0'), '0', 4);
        }

        $netPayable = bcsub(bcadd($grossEntitlement, $adjustmentsAmount, 4), $holdsAmount, 4);
        if (bccomp($netPayable, '0.0000', 4) < 0) {
            $netPayable = '0.0000';
        }

        $outstandingBalance = $this->calculateOutstandingBalance($netPayable, $paidAmount);

        $fingerprintPayload = json_encode([
            'partner_id' => $partnerId,
            'accounting_period_id' => $accountingPeriodId,
            'currency_code' => $currencyCode,
            'entitlements' => $evidenceEntitlements,
            'adjustments' => $evidenceAdjustments,
            'holds' => $evidenceHolds,
        ], JSON_THROW_ON_ERROR);

        return [
            'partner_id' => $partnerId,
            'accounting_period_id' => $accountingPeriodId,
            'currency_code' => $currencyCode,
            'total_confirmed_bytes' => $totalConfirmedBytes,
            'distinct_vouchers_count' => count($partnerVouchers),
            'known_registered_customers_count' => count($partnerCustomers),
            'guest_vouchers_count' => count($partnerGuestVouchers),
            'gross_consumption_amount' => $grossConsumption,
            'platform_commission_amount' => $platformCommission,
            'gross_entitlement_amount' => $grossEntitlement,
            'provisional_amount' => $provisionalTotal,
            'adjustments_amount' => $adjustmentsAmount,
            'holds_amount' => $holdsAmount,
            'net_payable_amount' => $netPayable,
            'paid_amount' => $paidAmount,
            'outstanding_balance' => $outstandingBalance,
            'networks' => $networks,
            'evidence_fingerprint' => hash('sha256', $fingerprintPayload),
        ];
    }

    /**
     * Build a complete read-only statement detail payload with per-network breakdown, holds, adjustments, payments, and archive.
     *
     * @return array<string, mixed>
     */
    public function getStatementDetail(int $statementId): array
    {
        $statement = DB::table('monthly_statements AS ms')
            ->join('accounting_periods AS ap', 'ap.id', '=', 'ms.accounting_period_id')
            ->where('ms.id', $statementId)
            ->select([
                'ms.*',
                'ap.period_code',
                'ap.timezone AS period_timezone',
                'ap.period_start_utc',
                'ap.period_end_utc',
                'ap.status AS period_status',
            ])
            ->first();

        if (! $statement) {
            throw new DomainException('Monthly statement not found.');
        }

        $networkLines = DB::table('monthly_statement_network_lines AS nl')
            ->join('networks AS n', 'n.id', '=', 'nl.network_id')
            ->where('nl.monthly_statement_id', $statementId)
            ->select([
                'nl.network_id',
                'n.code AS network_code',
                'n.name AS network_name',
                'nl.accepted_bytes',
                'nl.distinct_vouchers_count',
                'nl.known_registered_customers_count',
                'nl.guest_vouchers_count',
                'nl.confirmed_entitlement_amount',
                'nl.provisional_amount',
                'nl.currency_code',
            ])
            ->orderBy('nl.network_id')
            ->get()
            ->all();

        $holds = DB::table('payout_holds')
            ->where('monthly_statement_id', $statementId)
            ->orderBy('id')
            ->get()
            ->all();

        $adjustments = DB::table('statement_adjustments AS sa')
            ->join('monthly_statements AS origin', 'origin.id', '=', 'sa.origin_statement_id')
            ->where('origin.partner_id', $statement->partner_id)
            ->where('sa.target_open_period_id', $statement->accounting_period_id)
            ->select(['sa.*'])
            ->orderBy('sa.id')
            ->get()
            ->all();

        $payments = DB::table('settlement_payments')
            ->where('monthly_statement_id', $statementId)
            ->orderBy('id')
            ->get()
            ->all();

        $archive = DB::table('statement_archives')
            ->where('monthly_statement_id', $statementId)
            ->first();

        $outstanding = $this->calculateOutstandingBalance($statement->net_payable_amount, $statement->paid_amount);
        $allocationProjection = $this->networkAllocations->project($statement);
        $projectionByNetwork = [];
        foreach ($allocationProjection['network_allocations'] as $networkAllocation) {
            $projectionByNetwork[$networkAllocation['network_id']] = $networkAllocation;
        }
        $networkLines = array_map(static function (object $line) use ($projectionByNetwork): object {
            $allocation = $projectionByNetwork[(int) $line->network_id] ?? null;
            $line->allocated_paid_amount = $allocation['allocated_paid_amount'] ?? '0.0000';
            $line->remaining_payable_balance = $allocation['remaining_payable_balance'] ?? null;
            $line->allocation_status = $allocation['allocation_status'] ?? 'REVIEW_REQUIRED';

            return $line;
        }, $networkLines);

        return [
            'statement' => $statement,
            'outstanding_balance' => $outstanding,
            'unallocated_legacy_paid_amount' => $allocationProjection['unallocated_legacy_paid_amount'],
            'network_allocation_review_required' => $allocationProjection['network_allocation_review_required'],
            'networks' => $networkLines,
            'holds' => $holds,
            'adjustments' => $adjustments,
            'payments' => $payments,
            'archive' => $archive,
        ];
    }
}
