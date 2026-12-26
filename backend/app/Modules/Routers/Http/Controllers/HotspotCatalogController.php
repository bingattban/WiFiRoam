<?php

declare(strict_types=1);

namespace App\Modules\Routers\Http\Controllers;

use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class HotspotCatalogController
{
    public function download(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->canManagePartnersAndRouters(), 403);
        $data = $request->validate(['locale' => 'required|in:ar,en']);
        $ar = $data['locale'] === 'ar';
        $now = now('UTC');
        $networks = DB::table('networks')->join('partners', 'partners.id', '=', 'networks.partner_id')
            ->where('networks.status', 'ACTIVE')->where('partners.status', 'ACTIVE')
            ->orderBy('networks.code')->limit(501)->get(['networks.code', 'networks.name', 'networks.location_label']);
        $packages = $this->packageQuery()->limit(501)->get();
        $locations = DB::table('public_sales_locations as s')->join('networks as n', 'n.id', '=', 's.network_id')
            ->join('partners as p', 'p.id', '=', 'n.partner_id')
            ->where('s.active', true)->where('n.status', 'ACTIVE')->where('p.status', 'ACTIVE')
            ->orderBy('s.id')->limit(501)->get(['s.label_ar', 's.label_en', 's.address_ar', 's.address_en', 'n.code']);
        abort_if($networks->count() > 500 || $packages->count() > 500 || $locations->count() > 500, 422,
            'Catalog exceeds the offline artifact limit.');
        $title = $ar ? 'دليل تجوال واي فاي' : 'Wi-Fi Roam Directory';
        $stamp = $now->toIso8601String();
        $html = '<!doctype html><html lang="'.($ar ? 'ar' : 'en').'" dir="'.($ar ? 'rtl' : 'ltr').'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; base-uri \'none\'; form-action \'none\'"><title>'.e($title).'</title><style>body{font:16px system-ui,sans-serif;max-width:48rem;margin:auto;padding:1rem;background:#f7faf9;color:#172c2b}section{background:white;border:1px solid #d3e0df;border-radius:12px;padding:1rem;margin:1rem 0}li{padding:.5rem;overflow-wrap:anywhere}small{display:block;color:#435957}</style></head><body><h1>'.e($title).'</h1><p>'.e($ar ? 'نسخة ثابتة للمراجعة؛ لا تثبت توفر الشبكة الآن ولا تسمح بشراء الكروت.' : 'Review snapshot; does not establish current network availability or allow purchases.').'</p><small>'.e($stamp).'</small>';
        $html .= '<section><h2>'.($ar ? 'الشبكات المشاركة' : 'Participating networks').'</h2><ul>';
        foreach ($networks as $network) {
            $html .= '<li>'.e($network->name).' — '.e($network->code).' <small>'.e($network->location_label ?? '').'</small></li>';
        }
        $html .= $this->empty($networks->isEmpty(), $ar).'</ul></section><section><h2>'.($ar ? 'الباقات المعتمدة' : 'Approved packages').'</h2><ul>';
        foreach ($packages as $package) {
            $html .= '<li>'.e($ar ? $package->name_ar : $package->name_en).' — '.e((string) $package->list_price).' '.e($package->currency_code).'<small>'.e($package->package_model).' · '.e($ar ? 'الصلاحية بالثواني: ' : 'Validity in seconds: ').e((string) $package->validity_duration_seconds);
            if ($package->data_limit_bytes !== null) {
                $html .= ' · '.e($ar ? 'البيانات بالبايت: ' : 'Data bytes: ').e((string) $package->data_limit_bytes);
            }
            if ($package->time_limit_seconds !== null) {
                $html .= ' · '.e($ar ? 'وقت الاستخدام بالثواني: ' : 'Usage seconds: ').e((string) $package->time_limit_seconds);
            }
            $html .= '</small></li>';
        }
        $html .= $this->empty($packages->isEmpty(), $ar).'</ul></section><section><h2>'.($ar ? 'مواقع بيع الكروت' : 'Card sales locations').'</h2><ul>';
        foreach ($locations as $location) {
            $html .= '<li>'.e($ar ? $location->label_ar : $location->label_en).' · '.e($location->code).'<small>'.e($ar ? $location->address_ar : $location->address_en).'</small></li>';
        }
        $html .= $this->empty($locations->isEmpty(), $ar).'</ul></section></body></html>';

        return ApiResponse::ok(['filename' => 'wifi-roam-catalog-'.$data['locale'].'.html', 'html' => $html,
            'generated_at' => $stamp, 'deployment_status' => 'NOT_DEPLOYED'], 200, $request);
    }

    public function packages(Request $request): JsonResponse
    {
        $input = $request->validate(['page' => 'sometimes|integer|min:1|max:1000']);
        $page = (int) ($input['page'] ?? 1);
        $items = $this->packageQuery()->paginate(50, ['*'], 'page', $page);

        return ApiResponse::ok(['packages' => $items->items(), 'page' => $items->currentPage(),
            'last_page' => $items->lastPage(), 'purchase_enabled' => false], 200, $request);
    }

    private function packageQuery(): Builder
    {
        $now = now('UTC');

        // Only active, explicitly commercially approved and currently effective package versions.
        return DB::table('package_versions as v')->join('packages as p', 'p.id', '=', 'v.package_id')
            ->where('p.status', 'ACTIVE')->where('v.commercial_activation_approved', true)
            ->where('v.effective_from_utc', '<=', $now)
            ->where(fn ($q) => $q->whereNull('v.effective_to_utc')->orWhere('v.effective_to_utc', '>', $now))
            ->orderBy('p.code')->orderByDesc('v.version_number')
            ->select('p.code', 'p.name_ar', 'p.name_en',
                'p.visual_tier', 'v.version_number', 'v.data_limit_bytes',
                'v.time_limit_seconds', 'v.validity_duration_seconds', 'v.list_price', 'v.currency_code', 'v.package_model');
    }

    private function empty(bool $empty, bool $ar): string
    {
        return $empty ? '<li>'.($ar ? 'لا توجد بيانات منشورة متاحة.' : 'No published data available.').'</li>' : '';
    }
}
