<?php

declare(strict_types=1);

namespace App\Modules\Exports\Services;

/** Shared canonical export columns and totals for synchronous and queued reports. */
final class ReportExportTabularMapper
{
    /**
     * @param  array<string, mixed>  $report
     * @return array{0: string, 1: string, 2: list<string>, 3: list<list<string|int|float|null>>, 4: array<string, string|int|float>}
     */
    public function map(array $report): array
    {
        $type = (string) $report['report_type'];
        /** @var list<object> $rows */
        $rows = array_map(
            static fn (array|object $row): object => (object) $row,
            is_array($report['rows'] ?? null) ? $report['rows'] : [],
        );
        /** @var array<string, string|int|float|null> $totals */
        $totals = is_array($report['totals'] ?? null) ? $report['totals'] : [];

        $totals = array_map(static fn (mixed $value): string|int|float => $value ?? 'N/A', $totals);

        if (isset($report['currency_code'])) {
            $totals = ['currency_code' => (string) $report['currency_code']] + $totals;
        }

        return match ($type) {
            'consumption' => [
                'تقرير استهلاك الشبكات المعتمد',
                'Authoritative Network Consumption Report',
                ['المعرف / ID', 'الشريك / Partner', 'الشبكة / Network', 'القسيمة / Voucher', 'البيانات المعتمدة (Bytes)', 'المدة (Seconds)', 'وقت التسجيل UTC'],
                array_map(static fn (object $r): array => [
                    (int) $r->id,
                    (string) $r->partner_name,
                    (string) $r->network_name,
                    (int) $r->voucher_id,
                    (int) $r->delta_bytes,
                    (int) $r->delta_seconds,
                    (string) $r->observed_at_utc,
                ], $rows),
                $totals,
            ],
            'statements' => [
                'كشوف الحساب الشهرية المعتمدة',
                'Authoritative Monthly Statements Report',
                ['رقم الكشف / UUID', 'الشريك / Partner', 'الفترة / Period', 'الحالة / Lifecycle', 'الدفع / Payment', 'البيانات (Bytes)', 'الإجمالي / Gross', 'التعديلات / Adjustments', 'الحجز / Holds', 'الصافي المستحق / Net Payable', 'المدفوع / Paid', 'العملة'],
                array_map(static fn (object $r): array => [
                    (string) $r->statement_uuid,
                    (string) $r->partner_name,
                    (string) $r->period_code,
                    (string) $r->lifecycle_status,
                    (string) $r->payment_status,
                    (int) $r->total_confirmed_bytes,
                    (string) $r->gross_entitlement_amount,
                    (string) $r->adjustments_amount,
                    (string) $r->holds_amount,
                    (string) $r->net_payable_amount,
                    (string) $r->paid_amount,
                    (string) $r->currency_code,
                ], $rows),
                $totals,
            ],
            'entitlements' => [
                'تقرير استحقاقات الشركاء',
                'Partner Entitlements Report',
                ['المعرف / ID', 'الشريك / Partner', 'الفترة / Period', 'البيانات القابلة للفوترة (Bytes)', 'المبلغ / Gross Amount', 'العملة', 'الحالة / Status', 'رقم القيد / Journal'],
                array_map(static fn (object $r): array => [
                    (int) $r->id,
                    (string) $r->partner_name,
                    (string) $r->period_code,
                    (int) $r->billable_bytes,
                    (string) $r->gross_amount,
                    (string) $r->currency_code,
                    (string) $r->status,
                    $r->journal_entry_id !== null ? (int) $r->journal_entry_id : null,
                ], $rows),
                $totals,
            ],
            'sales' => [
                'تقرير مبيعات القسائم',
                'Voucher Sales Report',
                ['المرجع / Reference', 'الوكيل / Agent', 'القسيمة / Voucher', 'المبلغ الإجمالي / Gross', 'العمولة / Commission', 'العملة', 'طريقة الدفع', 'تاريخ البيع UTC'],
                array_map(static fn (object $r): array => [
                    (string) ($r->sale_reference ?? $r->id),
                    (string) ($r->agent_name ?? 'Direct'),
                    (int) $r->voucher_id,
                    (string) $r->gross_amount,
                    (string) $r->commission_amount,
                    (string) $r->currency_code,
                    (string) $r->payment_method,
                    (string) $r->sold_at_utc,
                ], $rows),
                $totals,
            ],
            'commissions' => [
                'تقرير عمولات الوكلاء',
                'Agent Commissions Report',
                ['المعرف / ID', 'الوكيل / Agent', 'مبلغ البيع / Gross Sale', 'العمولة / Commission', 'العملة', 'الحالة / Status', 'رقم القيد'],
                array_map(static fn (object $r): array => [
                    (int) $r->id,
                    (string) $r->agent_name,
                    (string) $r->gross_sale_amount,
                    (string) $r->commission_amount,
                    (string) $r->currency_code,
                    (string) $r->status,
                    $r->journal_entry_id !== null ? (int) $r->journal_entry_id : null,
                ], $rows),
                $totals,
            ],
            'sessions' => [
                'تقرير جلسات التجوال',
                'Roaming Sessions Report',
                ['المعرف / ID', 'الشبكة / Network', 'القسيمة / Voucher', 'الحالة / State', 'البيانات المعتمدة (Bytes)', 'المدة (Seconds)', 'البداية UTC', 'النهاية UTC'],
                array_map(static fn (object $r): array => [
                    (int) $r->id,
                    (string) $r->network_name,
                    (int) $r->voucher_id,
                    (string) $r->state,
                    (int) $r->last_accepted_octets,
                    (int) $r->last_accepted_seconds,
                    (string) $r->started_at_utc,
                    $r->stopped_at_utc !== null ? (string) $r->stopped_at_utc : null,
                ], $rows),
                $totals,
            ],
            default => [
                'تقرير نشاط القسائم والمستخدمين',
                'Voucher & User Activity Report',
                ['القسيمة / UUID', 'الحالة / Status', 'الممنوح (Bytes)', 'المستهلك المؤكد (Bytes)', 'المحجوز المعلق (Bytes)', 'غير المؤكد (Bytes)'],
                array_map(static fn (object $r): array => [
                    (string) $r->voucher_uuid,
                    (string) $r->status,
                    $r->total_bytes_granted !== null ? (int) $r->total_bytes_granted : null,
                    (int) $r->confirmed_bytes_consumed,
                    $r->active_bytes_reserved !== null ? (int) $r->active_bytes_reserved : null,
                    $r->uncertain_bytes_locked !== null ? (int) $r->uncertain_bytes_locked : null,
                ], $rows),
                $totals,
            ],
        };
    }
}
