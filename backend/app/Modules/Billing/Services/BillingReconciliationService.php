<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Durable Billing Queue Worker & Usage-to-Ledger Reconciliation Service (Phase 17.5-17.6).
 * Recovers unposted accepted_usage_records (even after worker crashes between commit and billing),
 * surfaces blockers cleanly with exact reasons, and reconciles entitlements against journal_lines.
 */
final class BillingReconciliationService
{
    public function __construct(
        private readonly UsageBillingService $billing,
    ) {}

    /**
     * Reconcile and process all unposted accepted_usage_records idempotently.
     *
     * @return array{posted_count: int, blocked_count: int, blockers: list<array{accepted_usage_id: int, reason: string}>}
     */
    public function reconcileUnpostedUsage(int $batchLimit = 200): array
    {
        $unposted = DB::table('accepted_usage_records as u')
            ->leftJoin('partner_entitlements as e', 'e.accepted_usage_id', '=', 'u.id')
            ->whereNull('e.id')
            ->where('u.delta_bytes', '>', 0)
            ->orderBy('u.id')
            ->limit(max(1, min($batchLimit, 500)))
            ->select(['u.id'])
            ->get();

        $postedCount = 0;
        $blockers = [];

        foreach ($unposted as $row) {
            $usageId = (int) $row->id;
            try {
                $entitlementId = $this->billing->processAcceptedUsage($usageId);
                if ($entitlementId !== null) {
                    $postedCount++;
                }
            } catch (Throwable $e) {
                $reason = $e instanceof DomainException ? mb_substr($e->getMessage(), 0, 250) : 'USAGE_BILLING_FAILED';
                $blockers[] = [
                    'accepted_usage_id' => $usageId,
                    'reason' => $reason,
                ];

                DB::table('outbox_events')
                    ->where('idempotency_key', 'usage:'.$usageId)
                    ->where('status', '!=', 'COMPLETED')
                    ->where(fn ($q) => $q->whereNull('billing_lease_token')->orWhere('billing_lease_until_utc', '<=', now('UTC')))
                    ->update([
                        'status' => 'NEEDS_REVIEW',
                        'attempts' => DB::raw('LEAST(attempts + 1, 255)'),
                        'last_error' => $reason,
                        'billing_lease_token' => null,
                        'billing_lease_until_utc' => null,
                    ]);
            }
        }

        return [
            'posted_count' => $postedCount,
            'blocked_count' => count($blockers),
            'blockers' => $blockers,
        ];
    }

    /**
     * Produce live billing-to-ledger reconciliation diagnostics and visible blockers.
     *
     * @return array<string, mixed>
     */
    public function reconciliationReport(): array
    {
        $totalAccepted = DB::table('accepted_usage_records')->where('delta_bytes', '>', 0)->count();
        $postedEntitlements = DB::table('partner_entitlements')->count();

        $unpostedIds = DB::table('accepted_usage_records as u')
            ->leftJoin('partner_entitlements as e', 'e.accepted_usage_id', '=', 'u.id')
            ->whereNull('e.id')
            ->where('u.delta_bytes', '>', 0)
            ->orderBy('u.id')
            ->pluck('u.id')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $blockedEvents = DB::table('outbox_events')
            ->where('event_type', 'usage.accepted.v1')
            ->whereIn('status', ['NEEDS_REVIEW', 'DEAD_LETTER'])
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'idempotency_key', 'status', 'attempts', 'last_error', 'created_at_utc'])
            ->map(static fn ($ev): array => [
                'id' => (int) $ev->id,
                'idempotency_key' => (string) $ev->idempotency_key,
                'status' => (string) $ev->status,
                'attempts' => (int) $ev->attempts,
                'reason' => (string) ($ev->last_error ?? 'UNSPECIFIED_BLOCKER'),
                'created_at_utc' => (string) $ev->created_at_utc,
            ])
            ->all();

        $entitlementGrossSum = bcadd(
            (string) (DB::table('partner_entitlements')->sum('gross_amount')),
            '0',
            4,
        );

        $ledgerEntitlementDebitSum = bcadd(
            (string) (DB::table('journal_lines as l')
                ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->where('e.event_type', 'PARTNER_USAGE_ENTITLEMENT')
                ->sum('l.debit_amount')),
            '0',
            4,
        );

        $ledgerEntitlementCreditSum = bcadd(
            (string) (DB::table('journal_lines as l')
                ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->where('e.event_type', 'PARTNER_USAGE_ENTITLEMENT')
                ->sum('l.credit_amount')),
            '0',
            4,
        );

        $ledgerReconciled = bccomp($entitlementGrossSum, $ledgerEntitlementDebitSum, 4) === 0
            && bccomp($ledgerEntitlementDebitSum, $ledgerEntitlementCreditSum, 4) === 0;

        return [
            'total_billable_accepted_usage' => $totalAccepted,
            'posted_entitlements_count' => $postedEntitlements,
            'unposted_usage_count' => count($unpostedIds),
            'unposted_usage_ids' => array_slice($unpostedIds, 0, 50),
            'entitlement_gross_total' => $entitlementGrossSum,
            'ledger_entitlement_debit_total' => $ledgerEntitlementDebitSum,
            'ledger_entitlement_credit_total' => $ledgerEntitlementCreditSum,
            'ledger_reconciled' => $ledgerReconciled,
            'blocked_events' => $blockedEvents,
        ];
    }
}
