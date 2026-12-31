<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use Illuminate\Support\Facades\DB;

/**
 * Historical Billing Views, Network Summaries & Tariff History Queries (Phase 17.7).
 */
final class BillingQueryService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTariffVersions(?int $partnerId = null, ?int $packageId = null, ?int $networkId = null): array
    {
        $query = DB::table('tariff_versions')
            ->orderByDesc('effective_from_utc')
            ->orderByDesc('version_number');

        if ($partnerId !== null) {
            $query->where('partner_id', $partnerId);
        }
        if ($packageId !== null) {
            $query->where('package_id', $packageId);
        }

        if ($networkId !== null) {
            $query->where('network_id', $networkId);
        }

        return $query->get()->map(static fn ($t): array => [
            'id' => (int) $t->id,
            'network_id' => $t->network_id !== null ? (int) $t->network_id : null,
            'partner_id' => $t->partner_id !== null ? (int) $t->partner_id : null,
            'package_id' => $t->package_id !== null ? (int) $t->package_id : null,
            'version_number' => (int) $t->version_number,
            'pricing_basis' => (string) ($t->pricing_basis ?? 'PER_GB'),
            'rate_per_gb' => bcadd((string) $t->rate_per_gb, '0', 4),
            'rate_per_hour' => $t->rate_per_hour !== null ? bcadd((string) $t->rate_per_hour, '0', 4) : null,
            'currency_code' => (string) $t->currency_code,
            'approval_status' => (string) ($t->approval_status ?? 'APPROVED'),
            'effective_from_utc' => (string) $t->effective_from_utc,
            'effective_to_utc' => $t->effective_to_utc !== null ? (string) $t->effective_to_utc : null,
            'approved_by_user_id' => $t->approved_by_user_id !== null ? (int) $t->approved_by_user_id : null,
        ])->all();
    }

    /**
     * Return scoped historical entitlements, active hold counts, and network-level summaries with posting references.
     *
     * @param  list<int>|null  $allowedPartnerIds  null means global admin access; non-null strictly scopes to those partner IDs
     * @return array<string, mixed>
     */
    public function queryEntitlements(?array $allowedPartnerIds, ?string $periodCode = null, ?int $networkId = null, int $limit = 100): array
    {
        $query = DB::table('partner_entitlements as e')
            ->join('accounting_periods as p', 'p.id', '=', 'e.accounting_period_id')
            ->join('tariff_versions as t', 't.id', '=', 'e.tariff_version_id')
            ->leftJoin('networks as n', 'n.id', '=', 'e.network_id')
            ->select([
                'e.id',
                'e.partner_id',
                'e.network_id',
                'n.code as network_code',
                'e.accepted_usage_id',
                'e.tariff_version_id',
                't.version_number as tariff_version_number',
                't.rate_per_gb',
                'p.period_code',
                'e.billable_bytes',
                'e.billable_seconds',
                'e.gross_amount',
                'e.platform_commission_amount',
                'e.net_partner_amount',
                'e.currency_code',
                'e.journal_entry_id',
                'e.status',
                'e.created_at',
            ])
            ->orderByDesc('e.id')
            ->limit(max(1, min($limit, 250)));

        if ($allowedPartnerIds !== null) {
            if ($allowedPartnerIds === []) {
                return [
                    'entitlements' => [],
                    'network_summaries' => [],
                    'confirmed_total_net' => '0.0000',
                    'held_total_net' => '0.0000',
                    'reversed_total_net' => '0.0000',
                    'provisional_unposted_usage_count' => 0,
                ];
            }
            $query->whereIn('e.partner_id', $allowedPartnerIds);
        }

        if ($periodCode !== null && $periodCode !== '') {
            $query->where('p.period_code', $periodCode);
        }
        if ($networkId !== null) {
            $query->where('e.network_id', $networkId);
        }

        $rows = $query->get();
        $entitlementIds = $rows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $activeHoldCounts = $entitlementIds !== []
            ? DB::table('billing_anomaly_holds')
                ->whereIn('partner_entitlement_id', $entitlementIds)
                ->where('status', 'ACTIVE_HOLD')
                ->selectRaw('partner_entitlement_id, COUNT(*) AS cnt')
                ->groupBy('partner_entitlement_id')
                ->pluck('cnt', 'partner_entitlement_id')
                ->map(static fn ($c): int => (int) $c)
                ->all()
            : [];

        $entitlements = [];
        $byNetwork = [];
        $confirmedNet = '0.0000';
        $heldNet = '0.0000';
        $reversedNet = '0.0000';

        foreach ($rows as $r) {
            $gross = bcadd((string) $r->gross_amount, '0', 4);
            $fee = bcadd((string) ($r->platform_commission_amount ?? '0'), '0', 4);
            $net = bcadd((string) ($r->net_partner_amount ?? $r->gross_amount), '0', 4);
            $status = (string) $r->status;

            if ($status === 'CONFIRMED') {
                $confirmedNet = bcadd($confirmedNet, $net, 4);
            } elseif ($status === 'HELD_FOR_REVIEW') {
                $heldNet = bcadd($heldNet, $net, 4);
            } elseif ($status === 'REVERSED') {
                $reversedNet = bcadd($reversedNet, $net, 4);
            }

            $entitlements[] = [
                'id' => (int) $r->id,
                'partner_id' => (int) $r->partner_id,
                'network_id' => $r->network_id !== null ? (int) $r->network_id : null,
                'network_code' => $r->network_code,
                'accepted_usage_id' => (int) $r->accepted_usage_id,
                'tariff_version_id' => (int) $r->tariff_version_id,
                'tariff_version_number' => (int) $r->tariff_version_number,
                'rate_per_gb' => bcadd((string) $r->rate_per_gb, '0', 4),
                'period_code' => (string) $r->period_code,
                'billable_bytes' => (int) $r->billable_bytes,
                'billable_seconds' => (int) ($r->billable_seconds ?? 0),
                'gross_amount' => $gross,
                'platform_commission_amount' => $fee,
                'net_partner_amount' => $net,
                'currency_code' => (string) $r->currency_code,
                'journal_entry_id' => $r->journal_entry_id !== null ? (int) $r->journal_entry_id : null,
                'status' => $status,
                'active_hold_count' => $activeHoldCounts[(int) $r->id] ?? 0,
            ];

            if ($status === 'CONFIRMED') {
                $nKey = (string) ($r->network_id ?? 'unassigned');
                if (! isset($byNetwork[$nKey])) {
                    $byNetwork[$nKey] = [
                        'network_id' => $r->network_id !== null ? (int) $r->network_id : null,
                        'network_code' => $r->network_code,
                        'partner_id' => (int) $r->partner_id,
                        'billable_bytes' => 0,
                        'gross_amount' => '0.0000',
                        'platform_commission_amount' => '0.0000',
                        'net_partner_amount' => '0.0000',
                        'entitlement_count' => 0,
                    ];
                }
                $byNetwork[$nKey]['billable_bytes'] += (int) $r->billable_bytes;
                $byNetwork[$nKey]['gross_amount'] = bcadd($byNetwork[$nKey]['gross_amount'], $gross, 4);
                $byNetwork[$nKey]['platform_commission_amount'] = bcadd($byNetwork[$nKey]['platform_commission_amount'], $fee, 4);
                $byNetwork[$nKey]['net_partner_amount'] = bcadd($byNetwork[$nKey]['net_partner_amount'], $net, 4);
                $byNetwork[$nKey]['entitlement_count']++;
            }
        }

        $unpostedQuery = DB::table('accepted_usage_records as u')
            ->leftJoin('partner_entitlements as e', 'e.accepted_usage_id', '=', 'u.id')
            ->whereNull('e.id')
            ->where('u.delta_bytes', '>', 0);

        if ($allowedPartnerIds !== null) {
            $unpostedQuery->whereIn('u.partner_id', $allowedPartnerIds);
        }
        if ($networkId !== null) {
            $unpostedQuery->where('u.network_id', $networkId);
        }

        return [
            'entitlements' => $entitlements,
            'network_summaries' => array_values($byNetwork),
            'confirmed_total_net' => $confirmedNet,
            'held_total_net' => $heldNet,
            'reversed_total_net' => $reversedNet,
            'provisional_unposted_usage_count' => $unpostedQuery->count(),
        ];
    }
}
