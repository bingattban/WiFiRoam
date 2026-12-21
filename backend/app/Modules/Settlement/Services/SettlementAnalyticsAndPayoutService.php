<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class SettlementAnalyticsAndPayoutService
{
    /**
     * Generate a verified Al-Omqi payout batch sheet for a given YYYY-MM accounting period.
     * Excludes partners with active holds or missing Al-Omqi account numbers.
     * Formats YER display amounts to exactly 2 decimal places with Western digits (ADR-009).
     *
     * @return array{
     *     period_code: string,
     *     eligible_count: int,
     *     excluded_count: int,
     *     total_payout_exact: string,
     *     total_payout_display: string,
     *     eligible_rows: list<array<string, mixed>>,
     *     excluded_rows: list<array<string, mixed>>,
     *     csv_content: string
     * }
     */
    public function generateAlOmqiPayoutBatch(string $periodCode): array
    {
        $rows = DB::table('monthly_statements AS s')
            ->join('accounting_periods AS ap', 'ap.id', '=', 's.accounting_period_id')
            ->join('partners AS p', 'p.id', '=', 's.partner_id')
            ->where('ap.period_code', $periodCode)
            ->whereIn('s.lifecycle_status', ['RECONCILED', 'ARCHIVED'])
            ->where('s.payment_status', '!=', 'PAID')
            ->orderBy('p.id')
            ->get([
                's.id AS statement_id',
                's.partner_id',
                's.net_payable_amount',
                's.paid_amount',
                's.currency_code',
                's.lifecycle_status',
                'p.legal_name',
                'p.display_name_ar',
                'p.display_name_en',
                'p.alomqi_account_number',
            ]);

        $partnerIds = $rows->pluck('partner_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all();

        $activePayoutHoldPartners = $partnerIds === []
            ? []
            : DB::table('payout_holds')
                ->whereIn('partner_id', $partnerIds)
                ->where('status', 'ACTIVE')
                ->pluck('partner_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->all();

        $activeAnomalyHoldPartners = $partnerIds === []
            ? []
            : DB::table('billing_anomaly_holds')
                ->whereIn('partner_id', $partnerIds)
                ->where('status', 'ACTIVE_HOLD')
                ->pluck('partner_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->all();

        $eligible = [];
        $excluded = [];
        $totalExact = '0.0000';

        foreach ($rows as $row) {
            $outstanding = bcsub((string) $row->net_payable_amount, (string) $row->paid_amount, 4);
            if (bccomp($outstanding, '0.0000', 4) <= 0) {
                continue;
            }

            $partnerId = (int) $row->partner_id;
            $account = trim((string) ($row->alomqi_account_number ?? ''));
            $reasons = [];

            if ($account === '') {
                $reasons[] = 'MISSING_ALOMQI_ACCOUNT';
            }
            if (in_array($partnerId, $activePayoutHoldPartners, true)) {
                $reasons[] = 'ACTIVE_PAYOUT_HOLD';
            }
            if (in_array($partnerId, $activeAnomalyHoldPartners, true)) {
                $reasons[] = 'ACTIVE_ANOMALY_HOLD';
            }

            $displayAmount = number_format((float) $outstanding, 2, '.', '');
            $entry = [
                'statement_id' => (int) $row->statement_id,
                'partner_id' => $partnerId,
                'partner_name_ar' => (string) ($row->display_name_ar ?: $row->legal_name),
                'partner_name_en' => (string) ($row->display_name_en ?: $row->legal_name),
                'alomqi_account_number' => $account !== '' ? $account : null,
                'currency_code' => (string) $row->currency_code,
                'net_payable_exact' => $outstanding,
                'net_payable_display' => $displayAmount,
                'accounting_reference' => sprintf('WR-PAY-%s-STMT-%d', $periodCode, (int) $row->statement_id),
            ];

            if ($reasons !== []) {
                $entry['exclusion_reasons'] = $reasons;
                $excluded[] = $entry;

                continue;
            }

            $eligible[] = $entry;
            $totalExact = bcadd($totalExact, $outstanding, 4);
        }

        $csvLines = ["\xEF\xBB\xBFAccounting Reference,Partner Name (AR),Partner Name (EN),Al-Omqi Account,Currency,Net Payout (2dp),Period"];
        foreach ($eligible as $item) {
            $csvLines[] = implode(',', [
                $this->csvCell((string) $item['accounting_reference']),
                $this->csvCell((string) $item['partner_name_ar']),
                $this->csvCell((string) $item['partner_name_en']),
                $this->csvCell((string) $item['alomqi_account_number']),
                $this->csvCell((string) $item['currency_code']),
                $this->csvCell((string) $item['net_payable_display']),
                $this->csvCell($periodCode),
            ]);
        }

        return [
            'period_code' => $periodCode,
            'eligible_count' => count($eligible),
            'excluded_count' => count($excluded),
            'total_payout_exact' => $totalExact,
            'total_payout_display' => number_format((float) $totalExact, 2, '.', ''),
            'eligible_rows' => $eligible,
            'excluded_rows' => $excluded,
            'csv_content' => implode("\n", $csvLines),
        ];
    }

    /**
     * Compare month-over-month accepted usage per network (advisory anomaly visibility).
     *
     * @return array{
     *     period_code: string,
     *     previous_period_code: string,
     *     anomaly_count: int,
     *     networks: list<array<string, mixed>>
     * }
     */
    public function compareMonthOverMonthNetworkUsage(string $periodCode, ?int $partnerId = null): array
    {
        $previousPeriodCode = Carbon::createFromFormat('Y-m', $periodCode, 'UTC')
            ->subMonthNoOverflow()
            ->format('Y-m');

        $fetchMap = function (string $code) use ($partnerId): array {
            $query = DB::table('monthly_statement_network_lines AS l')
                ->join('monthly_statements AS s', 's.id', '=', 'l.monthly_statement_id')
                ->join('accounting_periods AS ap', 'ap.id', '=', 's.accounting_period_id')
                ->join('networks AS n', 'n.id', '=', 'l.network_id')
                ->where('ap.period_code', $code);

            if ($partnerId !== null) {
                $query->where('l.partner_id', $partnerId);
            }

            $result = [];
            foreach ($query->get(['l.network_id', 'l.partner_id', 'n.code AS network_code', 'n.name AS network_name', 'l.accepted_bytes', 'l.confirmed_entitlement_amount', 'l.currency_code']) as $row) {
                $result[(int) $row->network_id] = $row;
            }

            return $result;
        };

        $currentMap = $fetchMap($periodCode);
        $previousMap = $fetchMap($previousPeriodCode);
        $allNetworkIds = array_values(array_unique(array_merge(array_keys($currentMap), array_keys($previousMap))));
        sort($allNetworkIds);

        $networks = [];
        $anomalyCount = 0;

        foreach ($allNetworkIds as $networkId) {
            $curr = $currentMap[$networkId] ?? null;
            $prev = $previousMap[$networkId] ?? null;
            $meta = $curr ?? $prev;

            $currBytes = (int) ($curr->accepted_bytes ?? 0);
            $prevBytes = (int) ($prev->accepted_bytes ?? 0);
            $currGb = bcdiv((string) $currBytes, '1000000000', 4);
            $prevGb = bcdiv((string) $prevBytes, '1000000000', 4);

            $deltaPercent = null;
            $anomalyFlag = 'NORMAL';

            if ($prevBytes > 0) {
                $deltaPercent = round((($currBytes - $prevBytes) / $prevBytes) * 100, 2);
                if ($deltaPercent >= 50.0) {
                    $anomalyFlag = 'SPIKE';
                    $anomalyCount++;
                } elseif ($deltaPercent <= -50.0) {
                    $anomalyFlag = 'DROP';
                    $anomalyCount++;
                }
            } elseif ($currBytes >= 100_000_000_000) {
                $anomalyFlag = 'SPIKE';
                $anomalyCount++;
            }

            $networks[] = [
                'network_id' => $networkId,
                'partner_id' => (int) $meta->partner_id,
                'network_code' => (string) $meta->network_code,
                'network_name' => (string) $meta->network_name,
                'current_bytes' => $currBytes,
                'previous_bytes' => $prevBytes,
                'current_gb' => $currGb,
                'previous_gb' => $prevGb,
                'delta_percent' => $deltaPercent,
                'anomaly_flag' => $anomalyFlag,
                'current_entitlement_amount' => (string) ($curr->confirmed_entitlement_amount ?? '0.0000'),
                'currency_code' => (string) ($meta->currency_code ?? 'YER'),
            ];
        }

        return [
            'period_code' => $periodCode,
            'previous_period_code' => $previousPeriodCode,
            'anomaly_count' => $anomalyCount,
            'networks' => $networks,
        ];
    }

    /**
     * Partner-safe read-only list of active payout & anomaly holds (never exposes internal review_notes).
     *
     * @param  list<int>  $partnerIds
     * @return list<array<string, mixed>>
     */
    public function listPartnerReadOnlyHolds(array $partnerIds): array
    {
        if ($partnerIds === []) {
            return [];
        }

        $holds = [];

        $payoutHolds = DB::table('payout_holds')
            ->whereIn('partner_id', $partnerIds)
            ->where('status', 'ACTIVE')
            ->orderByDesc('id')
            ->get(['id', 'partner_id', 'monthly_statement_id', 'reason_code', 'explanation_text', 'held_amount', 'currency_code', 'created_at']);

        foreach ($payoutHolds as $h) {
            $holds[] = [
                'id' => 'payout-'.$h->id,
                'source' => 'PAYOUT_HOLD',
                'partner_id' => (int) $h->partner_id,
                'monthly_statement_id' => $h->monthly_statement_id !== null ? (int) $h->monthly_statement_id : null,
                'reason_code' => (string) $h->reason_code,
                'summary' => (string) $h->explanation_text,
                'held_amount' => (string) $h->held_amount,
                'currency_code' => (string) $h->currency_code,
                'created_at' => (string) $h->created_at,
            ];
        }

        $anomalyHolds = DB::table('billing_anomaly_holds')
            ->whereIn('partner_id', $partnerIds)
            ->where('status', 'ACTIVE_HOLD')
            ->orderByDesc('id')
            ->get(['id', 'partner_id', 'classification', 'reason_code', 'neutral_summary', 'held_net_partner_amount', 'currency_code', 'created_at']);

        foreach ($anomalyHolds as $h) {
            $holds[] = [
                'id' => 'anomaly-'.$h->id,
                'source' => 'ANOMALY_HOLD',
                'partner_id' => (int) $h->partner_id,
                'monthly_statement_id' => null,
                'reason_code' => (string) $h->reason_code,
                'classification' => (string) $h->classification,
                'summary' => (string) $h->neutral_summary,
                'held_amount' => (string) $h->held_net_partner_amount,
                'currency_code' => (string) $h->currency_code,
                'created_at' => (string) $h->created_at,
            ];
        }

        return $holds;
    }

    private function csvCell(string $value): string
    {
        $sanitized = str_replace('"', '""', $value);
        if (preg_match('/^[=+\-@\t\r]/', $sanitized) === 1) {
            $sanitized = "'".$sanitized;
        }

        return '"'.$sanitized.'"';
    }
}
