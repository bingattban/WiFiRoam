<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Phase 22.8: Release-scope network discovery, customer guidance/support,
 * and visibility of existing Phase 17.9 anomaly flags, review evidence, and holds.
 * Does NOT create a duplicate detection or accounting engine and NEVER auto-releases payouts.
 */
final class DiscoveryAndAnomalyVisibilityService
{
    public function __construct(
        private readonly ScopedQueryFilterService $filterService,
    ) {}

    /**
     * Public release-scope network discovery returning ONLY approved publishable fields
     * of ACTIVE networks belonging to ACTIVE partners, plus customer guidance & support info.
     *
     * @return array<string, mixed>
     */
    public function publicDiscovery(?string $search = null): array
    {
        $query = DB::table('networks')
            ->join('partners', 'networks.partner_id', '=', 'partners.id')
            ->where('networks.status', 'ACTIVE')
            ->where('partners.status', 'ACTIVE')
            ->select(
                'networks.code as network_code',
                'networks.name as network_name',
                'networks.location_label',
                'partners.display_name_ar as partner_name_ar',
                'partners.display_name_en as partner_name_en',
            )
            ->orderBy('networks.name');

        if ($search !== null && trim($search) !== '') {
            $this->filterService->applySearch($query, trim($search), [
                'networks.name',
                'networks.location_label',
                'partners.display_name_ar',
                'partners.display_name_en',
            ]);
        }

        $networks = $query->limit(100)->get()->all();

        return [
            'release_scope' => 'APPROVED_ACTIVE_NETWORKS_ONLY',
            'networks_count' => count($networks),
            'networks' => $networks,
            'customer_guidance' => [
                'ar' => [
                    'steps' => [
                        'اتصل بأي شبكة شريكة مفعّلة في تجوال واي فاي.',
                        'أدخل رمز القسيمة الموحدة (أو اسم المستخدم وكلمة المرور حسب نوع البطاقة) في صفحة الدخول.',
                        'يمكنك متابعة رصيدك واستهلاكك من بوابة الاستعلام دون الحاجة لإنشاء حساب.',
                    ],
                    'credential_modes' => [
                        'CODE_ONLY' => 'رمز دخول واحد فقط.',
                        'EQUAL_CREDENTIALS' => 'اسم المستخدم وكلمة المرور متطابقان.',
                        'DISTINCT_CREDENTIALS' => 'اسم مستخدم وكلمة مرور منفصلان كما هو مطبوع على البطاقة.',
                    ],
                ],
                'en' => [
                    'steps' => [
                        'Connect to any active Wi-Fi Roam partner network.',
                        'Enter your unified voucher code (or username/password per card mode) on the captive login page.',
                        'Check remaining balance and expiry via the Guest Voucher Portal with no account required.',
                    ],
                ],
            ],
            'support_info' => [
                'status' => 'AVAILABLE',
                'channels' => ['in_app_support', 'partner_point_of_sale'],
                'note_ar' => 'لا تشارك كلمة مرور قسيمتك مع أي طرف غير مخول. الدعم الفني يراجع حالة القسيمة دون كشف بيانات الاعتماد.',
                'note_en' => 'Never share your voucher password with unauthorized parties. Support inspects voucher status without exposing credentials.',
            ],
            'future_optional_features' => [
                'live_gps_coverage_map' => 'FUTURE_OPTIONAL_NOT_ENABLED',
            ],
        ];
    }

    /**
     * Expose existing Phase 17.9 anomaly holds, neutral review evidence, and flagged accounting signals
     * strictly within server-side authorization boundaries. Never auto-releases payouts.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws AuthorizationException
     */
    public function anomalyVisibility(User $user, array $input): array
    {
        $f = $this->filterService->resolve(
            user: $user,
            input: $input,
            allowedSortMap: [
                'id' => 'billing_anomaly_holds.id',
                'created_at' => 'billing_anomaly_holds.created_at',
                'held_gross_amount' => 'billing_anomaly_holds.held_gross_amount',
                'status' => 'billing_anomaly_holds.status',
            ],
            defaultSortKey: 'id',
        );

        // Agents are not permitted to view partner billing anomaly holds
        if ($f['scope_mode'] === 'AGENT') {
            throw new AuthorizationException('Anomaly review visibility is restricted to platform operations, finance, support, and scoped partners.');
        }

        $query = DB::table('billing_anomaly_holds')
            ->join('partners', 'billing_anomaly_holds.partner_id', '=', 'partners.id')
            ->select(
                'billing_anomaly_holds.id',
                'billing_anomaly_holds.partner_id',
                'partners.display_name_en as partner_name',
                'billing_anomaly_holds.partner_entitlement_id',
                'billing_anomaly_holds.accepted_usage_id',
                'billing_anomaly_holds.classification',
                'billing_anomaly_holds.status',
                'billing_anomaly_holds.held_gross_amount',
                'billing_anomaly_holds.held_net_partner_amount',
                'billing_anomaly_holds.currency_code',
                'billing_anomaly_holds.reason_code',
                'billing_anomaly_holds.neutral_summary',
                'billing_anomaly_holds.evidence_snapshot_json',
                'billing_anomaly_holds.reviewed_at_utc',
                'billing_anomaly_holds.created_at',
            );

        $this->filterService->applyPartnerScope($query, 'billing_anomaly_holds.partner_id', $f['allowed_partner_ids'], $f['filter_partner_id']);

        if ($f['status'] !== null) {
            $query->where('billing_anomaly_holds.status', $f['status']);
        }
        $this->filterService->applyDateRange($query, 'billing_anomaly_holds.created_at', $f['date_from_utc'], $f['date_to_utc']);
        $this->filterService->applySearch($query, $f['search'], [
            'billing_anomaly_holds.classification',
            'billing_anomaly_holds.reason_code',
            'billing_anomaly_holds.neutral_summary',
            'partners.display_name_en',
        ]);

        $allHolds = (clone $query)->reorder()->select(
            'billing_anomaly_holds.status',
            'billing_anomaly_holds.held_net_partner_amount',
        )->get();

        $activeHoldCount = 0;
        $activeHeldAmount = '0.0000';
        $releasedCount = 0;
        $correctedCount = 0;

        foreach ($allHolds as $h) {
            match ((string) $h->status) {
                'ACTIVE_HOLD' => (static function () use (&$activeHoldCount, &$activeHeldAmount, $h): void {
                    $activeHoldCount++;
                    $activeHeldAmount = bcadd($activeHeldAmount, (string) $h->held_net_partner_amount, 4);
                })(),
                'RELEASED' => $releasedCount++,
                'CORRECTED' => $correctedCount++,
                default => null,
            };
        }

        $paged = $this->filterService->paginate($query, $f['sort_column'], $f['sort_dir'], $f['page'], $f['per_page']);

        // Count existing flagged raw accounting observations (read-only operational signal, no duplicate engine)
        $rawSignalQuery = DB::table('raw_accounting_observations')
            ->join('routers', 'raw_accounting_observations.router_id', '=', 'routers.id')
            ->whereNotNull('raw_accounting_observations.anomaly_flag');

        $this->filterService->applyPartnerScope($rawSignalQuery, 'routers.partner_id', $f['allowed_partner_ids'], $f['filter_partner_id']);
        $operationalFlaggedSignalsCount = (int) $rawSignalQuery->count();

        return [
            'source_engine' => 'phase_17_9_billing_anomaly_holds',
            'duplicate_engine_created' => false,
            'automatic_payout_release_permitted' => false,
            'can_review_and_release' => $user->canManageFinance(),
            'summary' => [
                'active_holds_count' => $activeHoldCount,
                'active_held_partner_amount' => $activeHeldAmount,
                'released_holds_count' => $releasedCount,
                'corrected_holds_count' => $correctedCount,
                'operational_flagged_signals_count' => $operationalFlaggedSignalsCount,
            ],
            'holds' => $paged['items'],
            'pagination' => $paged['pagination'],
        ];
    }
}
