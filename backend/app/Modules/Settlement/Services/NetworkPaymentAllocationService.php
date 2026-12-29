<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

final class NetworkPaymentAllocationService
{
    /**
     * @param  array<int, array{network_id: int, amount: string}>  $allocations
     * @return array<int, string>
     */
    public function normalize(array $allocations, string $paymentAmount): array
    {
        if ($allocations === []) {
            throw new DomainException('NETWORK_ALLOCATIONS_REQUIRED: A payment must identify the networks it actually settles.');
        }

        $result = [];
        $total = '0.0000';
        foreach ($allocations as $allocation) {
            $networkId = $allocation['network_id'];
            $amount = $allocation['amount'];
            if ($networkId <= 0 || isset($result[$networkId]) || ! preg_match('/^\d{1,14}(\.\d{1,4})?$/D', $amount)
                || bccomp($amount, '0.0000', 4) <= 0) {
                throw new DomainException('INVALID_NETWORK_ALLOCATION: Distinct network IDs and positive exact amounts are required.');
            }

            $result[$networkId] = bcadd($amount, '0', 4);
            $total = bcadd($total, $amount, 4);
        }
        if (bccomp($total, $paymentAmount, 4) !== 0) {
            throw new DomainException('ALLOCATION_SUM_MISMATCH: Explicit network amounts must equal the payment amount.');
        }

        ksort($result);

        return $result;
    }

    /** @return array<int, string> */
    public function recordedAllocations(int $paymentId): array
    {
        $result = [];
        foreach (DB::table('settlement_payment_allocations')->where('settlement_payment_id', $paymentId)->orderBy('network_id')->get() as $row) {
            $result[(int) $row->network_id] = bcadd((string) $row->amount, '0', 4);
        }

        return $result;
    }

    /**
     * Read only. Legacy payment attribution is never estimated. Ambiguous partner-level
     * holds/adjustments on multiple networks and malformed attribution require review.
     * Call with the statement and financial source locks held when authorizing a payment.
     *
     * @return array{network_allocations: list<array{network_id: int, network_code: string, network_name: string, confirmed_entitlement_amount: string, allocated_paid_amount: string, remaining_payable_balance: ?string, allocation_status: string, currency_code: string}>, unallocated_legacy_paid_amount: string, network_allocation_review_required: bool}
     */
    public function project(object $statement, bool $lock = false): array
    {
        $statementId = (int) $statement->id;
        $lineQuery = DB::table('monthly_statement_network_lines AS nl')
            ->join('networks AS n', 'n.id', '=', 'nl.network_id')
            ->where('nl.monthly_statement_id', $statementId)
            ->where('n.partner_id', $statement->partner_id)
            ->where('nl.partner_id', $statement->partner_id)
            ->where('nl.currency_code', $statement->currency_code)
            ->orderBy('nl.network_id')
            ->select(['nl.network_id', 'n.code', 'n.name', 'nl.confirmed_entitlement_amount']);
        $lines = ($lock ? $lineQuery->lockForUpdate() : $lineQuery)->get();

        $paymentQuery = DB::table('settlement_payments')
            ->where('monthly_statement_id', $statementId)
            ->whereIn('payment_status', ['EXECUTED', 'MATCHED'])
            ->orderBy('id');
        $payments = ($lock ? $paymentQuery->lockForUpdate() : $paymentQuery)->get();
        $allocationQuery = DB::table('settlement_payment_allocations AS a')
            ->join('settlement_payments AS p', 'p.id', '=', 'a.settlement_payment_id')
            ->join('networks AS n', 'n.id', '=', 'a.network_id')
            ->where('p.monthly_statement_id', $statementId)
            ->whereIn('p.payment_status', ['EXECUTED', 'MATCHED'])
            ->orderBy('a.id')
            ->select(['a.*', 'n.partner_id AS network_partner_id']);
        $allocationRows = ($lock ? $allocationQuery->lockForUpdate() : $allocationQuery)->get();

        $byPayment = [];
        $byNetwork = [];
        $knownNetworkIds = $lines->pluck('network_id')->map(static fn ($id): int => (int) $id)->all();
        $review = false;
        foreach ($allocationRows as $allocation) {
            $networkId = (int) $allocation->network_id;
            $paymentId = (int) $allocation->settlement_payment_id;
            if ((int) $allocation->network_partner_id !== (int) $statement->partner_id || ! in_array($networkId, $knownNetworkIds, true)) {
                $review = true;

                continue;
            }

            $byPayment[$paymentId] = bcadd($byPayment[$paymentId] ?? '0.0000', (string) $allocation->amount, 4);
            $byNetwork[$networkId] = bcadd($byNetwork[$networkId] ?? '0.0000', (string) $allocation->amount, 4);
        }

        $legacy = '0.0000';
        $paidTotal = '0.0000';
        foreach ($payments as $payment) {
            $paidTotal = bcadd($paidTotal, (string) $payment->amount, 4);
            if ((int) $payment->partner_id !== (int) $statement->partner_id
                || (string) $payment->currency_code !== (string) $statement->currency_code) {
                $review = true;
            }
            $difference = bcsub((string) $payment->amount, $byPayment[(int) $payment->id] ?? '0.0000', 4);
            if (bccomp($difference, '0.0000', 4) !== 0) {
                $review = true;
                if (bccomp($difference, '0.0000', 4) > 0) {
                    $legacy = bcadd($legacy, $difference, 4);
                }
            }
        }

        if (bccomp($paidTotal, (string) $statement->paid_amount, 4) !== 0) {
            $review = true;
        }

        // Partner-level adjustments have no verified network attribution. Even a
        // single network in the target period may differ from the origin network.
        // Never infer a correction's allocation from the target statement lines.
        $holdQuery = DB::table('payout_holds')->where('monthly_statement_id', $statementId)->where('status', 'ACTIVE');
        $holdRows = ($lock ? $holdQuery->lockForUpdate() : $holdQuery)->get();
        $holds = '0.0000';
        foreach ($holdRows as $hold) {
            $holds = bcadd($holds, (string) $hold->held_amount, 4);
        }
        $adjustments = bcadd((string) $statement->adjustments_amount, '0', 4);
        $gross = '0.0000';
        foreach ($lines as $line) {
            $gross = bcadd($gross, (string) $line->confirmed_entitlement_amount, 4);
        }
        if (bccomp($gross, (string) $statement->gross_entitlement_amount, 4) !== 0
            || bccomp($adjustments, '0.0000', 4) !== 0
            || ($lines->count() !== 1 && bccomp($holds, '0.0000', 4) !== 0)) {
            $review = true;
        }

        // Revalidate serving-network entitlement amounts directly, excluding active anomaly holds.
        $liveQuery = DB::table('partner_entitlements AS pe')
            ->join('accepted_usage_records AS aur', 'aur.id', '=', 'pe.accepted_usage_id')
            ->where('pe.partner_id', $statement->partner_id)
            ->where('aur.partner_id', $statement->partner_id)
            ->where('pe.accounting_period_id', $statement->accounting_period_id)
            ->where('pe.currency_code', $statement->currency_code)
            ->where('pe.status', 'CONFIRMED')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('billing_anomaly_holds AS h')
                    ->whereColumn('h.partner_entitlement_id', 'pe.id')->where('h.status', 'ACTIVE_HOLD');
            })->select(['aur.network_id', 'pe.net_partner_amount'])->orderBy('pe.id');
        $liveRows = ($lock ? $liveQuery->lockForUpdate() : $liveQuery)->get();
        $live = [];
        foreach ($liveRows as $row) {
            $networkId = (int) $row->network_id;
            $live[$networkId] = bcadd($live[$networkId] ?? '0.0000', (string) $row->net_partner_amount, 4);
        }
        if ($statement->lifecycle_status !== 'ARCHIVED' && array_diff(array_keys($live), $knownNetworkIds) !== []) {
            $review = true;
        }
        foreach ($lines as $line) {
            $networkId = (int) $line->network_id;
            $comparison = bccomp($live[$networkId] ?? '0.0000', (string) $line->confirmed_entitlement_amount, 4);
            if ($comparison < 0 || ($comparison > 0 && $statement->lifecycle_status !== 'ARCHIVED')) {
                $review = true;
            }
        }

        $networkRows = [];
        foreach ($lines as $line) {
            $networkId = (int) $line->network_id;
            $confirmed = bcadd((string) $line->confirmed_entitlement_amount, '0', 4);
            $ceiling = $lines->count() === 1 ? bcsub($confirmed, $holds, 4) : $confirmed;
            $paid = $byNetwork[$networkId] ?? '0.0000';
            $remaining = bcsub($ceiling, $paid, 4);
            if (bccomp($remaining, '0.0000', 4) < 0) {
                $remaining = '0.0000';
                if (bccomp($paid, '0.0000', 4) > 0) {
                    $review = true;
                }
            }
            $networkRows[] = [
                'network_id' => $networkId,
                'network_code' => (string) $line->code,
                'network_name' => (string) $line->name,
                'confirmed_entitlement_amount' => $confirmed,
                'allocated_paid_amount' => $paid,
                'remaining_payable_balance' => $remaining,
                'allocation_status' => 'EXACT',
                'currency_code' => (string) $statement->currency_code,
            ];
        }
        if ($review) {
            foreach ($networkRows as &$row) {
                $row['allocation_status'] = 'REVIEW_REQUIRED';
                $row['remaining_payable_balance'] = null;
            }
            unset($row);
        }

        return [
            'network_allocations' => $networkRows,
            'unallocated_legacy_paid_amount' => $legacy,
            'network_allocation_review_required' => $review,
        ];
    }

    /** @param array<int, string> $allocations */
    public function assertAllocatable(object $statement, array $allocations): void
    {
        $projection = $this->project($statement, true);
        if ($projection['network_allocation_review_required']) {
            throw new DomainException('NETWORK_ALLOCATION_REVIEW_REQUIRED: Historic unallocated payments or ambiguous network liability require review.');
        }

        $remaining = [];
        foreach ($projection['network_allocations'] as $row) {
            $remaining[$row['network_id']] = $row['remaining_payable_balance'];
        }
        foreach ($allocations as $networkId => $amount) {
            if (! isset($remaining[$networkId]) || bccomp($amount, $remaining[$networkId], 4) > 0) {
                throw new DomainException('NETWORK_ALLOCATION_EXCEEDS_BALANCE: Network is outside the statement or amount exceeds the network payable balance.');
            }
        }
    }
}
