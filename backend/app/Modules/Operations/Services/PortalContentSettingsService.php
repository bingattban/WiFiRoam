<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PortalContentSettingsService
{
    public const KEY_PARTNER_TERMS = 'partner_terms';

    public const KEY_LANDING_THEME = 'landing_theme';

    public const DEFAULT_TERMS_AR = "الشروط والأحكام المبدئية لانضمام ملاك الشبكات في تجوال واي فاي:\n1. يلتزم مالك الشبكة بأن يكون المالك أو المفوّض الرسمي للشبكة المسجّلة.\n2. تبقى الكروت المحلية لكل شبكة مستقلة تماماً عن كروت التجوال الموحدة.\n3. تتم التسويات المالية الشهرية وفق الاستهلاك الفعلي المسجّل في السجل المالي الموثّق إلى حساب العمقي المعتمد.\n(يمكن للإدارة تحديث هذا النص في أي وقت من لوحة التحكم مع حفظ رقم الإصدار لكل موافقة).";

    public const DEFAULT_TERMS_EN = "Initial Network Owner Terms & Conditions for Wi-Fi Roam:\n1. The applicant confirms they are the authorized owner or representative of the registered Wi-Fi network.\n2. Local network vouchers remain 100% independent of unified roaming vouchers.\n3. Monthly financial settlements are calculated from verified ledger usage and remitted to the registered Al-Omqi account.\n(Administrators may update these terms at any time with automatic version tracking).";

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{version: int, content_ar: string, content_en: string, updated_at: ?string}
     */
    public function getPartnerTerms(): array
    {
        if (Schema::hasTable('portal_content_settings')) {
            $row = DB::table('portal_content_settings')
                ->where('setting_key', self::KEY_PARTNER_TERMS)
                ->first();
            if ($row) {
                return [
                    'version' => (int) $row->version,
                    'content_ar' => (string) ($row->content_ar ?: self::DEFAULT_TERMS_AR),
                    'content_en' => (string) ($row->content_en ?: self::DEFAULT_TERMS_EN),
                    'updated_at' => $row->updated_at ? (string) $row->updated_at : null,
                ];
            }
        }

        return [
            'version' => 1,
            'content_ar' => self::DEFAULT_TERMS_AR,
            'content_en' => self::DEFAULT_TERMS_EN,
            'updated_at' => null,
        ];
    }

    /**
     * @return array{version: int, content_ar: string, content_en: string, updated_at: string}
     */
    public function updatePartnerTerms(
        User $actor,
        string $contentAr,
        ?string $contentEn = null,
        ?Request $request = null,
    ): array {
        if (! $actor->hasAnyRole(['super_admin'])) {
            throw new DomainException('FORBIDDEN: Only super_admin can update partner terms and conditions.');
        }

        $cleanAr = trim($contentAr);
        if ($cleanAr === '' || mb_strlen($cleanAr) > 30000) {
            throw new DomainException('INVALID_TERMS_CONTENT: Arabic terms text is required (max 30,000 characters).');
        }
        $cleanEn = $contentEn !== null && trim($contentEn) !== '' ? trim($contentEn) : self::DEFAULT_TERMS_EN;
        if (mb_strlen($cleanEn) > 30000) {
            throw new DomainException('INVALID_TERMS_CONTENT: English terms text exceeds 30,000 characters.');
        }

        return DB::transaction(function () use ($actor, $cleanAr, $cleanEn, $request): array {
            $now = now('UTC');
            $existing = DB::table('portal_content_settings')
                ->where('setting_key', self::KEY_PARTNER_TERMS)
                ->lockForUpdate()
                ->first();

            $nextVersion = $existing ? ((int) $existing->version + 1) : 2;

            if ($existing) {
                DB::table('portal_content_settings')
                    ->where('id', (int) $existing->id)
                    ->update([
                        'version' => $nextVersion,
                        'content_ar' => $cleanAr,
                        'content_en' => $cleanEn,
                        'updated_by_user_id' => $actor->id,
                        'updated_at' => $now,
                    ]);
            } else {
                DB::table('portal_content_settings')->insert([
                    'setting_key' => self::KEY_PARTNER_TERMS,
                    'version' => $nextVersion,
                    'content_ar' => $cleanAr,
                    'content_en' => $cleanEn,
                    'updated_by_user_id' => $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $this->audit->record(
                action: 'portal_settings.partner_terms_updated',
                actorUserId: $actor->id,
                actorRole: $actor->roleSlugs()[0] ?? null,
                targetType: 'portal_content_setting',
                targetId: self::KEY_PARTNER_TERMS,
                metadata: ['version' => $nextVersion, 'length_ar' => mb_strlen($cleanAr)],
                request: $request,
            );

            return [
                'version' => $nextVersion,
                'content_ar' => $cleanAr,
                'content_en' => $cleanEn,
                'updated_at' => $now->toIso8601String(),
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getLandingTheme(): array
    {
        $defaults = [
            'theme_id' => (string) config('wifi_roam.landing_theme.theme_id', 'emerald-network-v1'),
            'accent_color' => (string) config('wifi_roam.landing_theme.accent_color', '#0f766e'),
            'hero_from' => (string) config('wifi_roam.landing_theme.hero_from', '#064e3b'),
            'hero_to' => (string) config('wifi_roam.landing_theme.hero_to', '#0f766e'),
            'hero_title_ar' => 'كرت واحد يجمع شبكات الواي فاي المستقلة — ودخل إضافي لكل صاحب شبكة',
            'hero_title_en' => 'One Unified Voucher Across Independent Wi-Fi Networks — Extra Revenue for Every Owner',
            'hero_subtitle_ar' => 'فكرة المشروع: توحيد الكروت المستخدمة لشبكات الواي فاي عبر كرت موحد يعمل في جميع الشبكات المشاركة، مع بقاء كروتك المحلية مستقلة تماماً.',
            'hero_subtitle_en' => 'Unifying Wi-Fi network vouchers into one roaming card across participating networks while keeping local cards 100% independent.',
            'version' => 1,
        ];

        if (Schema::hasTable('portal_content_settings')) {
            $row = DB::table('portal_content_settings')
                ->where('setting_key', self::KEY_LANDING_THEME)
                ->first();
            if ($row && is_string($row->config_json)) {
                $decoded = json_decode($row->config_json, true);
                if (is_array($decoded)) {
                    return array_merge($defaults, $decoded, ['version' => (int) $row->version]);
                }
            }
        }

        return $defaults;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateLandingTheme(User $actor, array $payload, ?Request $request = null): array
    {
        if (! $actor->hasAnyRole(['super_admin', 'network_ops'])) {
            throw new DomainException('FORBIDDEN: Only super_admin or network_ops can update landing theme.');
        }

        $current = $this->getLandingTheme();
        $themeId = trim((string) ($payload['theme_id'] ?? $current['theme_id']));
        if (! preg_match('/^[a-zA-Z0-9\-_]{3,64}$/', $themeId)) {
            throw new DomainException('INVALID_THEME_ID: Theme ID must match ^[a-zA-Z0-9-_]{3,64}$.');
        }

        $colors = [];
        foreach (['accent_color', 'hero_from', 'hero_to'] as $colorKey) {
            $val = trim((string) ($payload[$colorKey] ?? $current[$colorKey]));
            if (! preg_match('/^#[0-9a-fA-F]{6}$/', $val)) {
                throw new DomainException("INVALID_COLOR: {$colorKey} must be a 6-digit hex color (e.g. #0f766e).");
            }
            $colors[$colorKey] = strtolower($val);
        }

        $configData = [
            'theme_id' => $themeId,
            'accent_color' => $colors['accent_color'],
            'hero_from' => $colors['hero_from'],
            'hero_to' => $colors['hero_to'],
            'hero_title_ar' => mb_substr(trim((string) ($payload['hero_title_ar'] ?? $current['hero_title_ar'])), 0, 240),
            'hero_title_en' => mb_substr(trim((string) ($payload['hero_title_en'] ?? $current['hero_title_en'])), 0, 240),
            'hero_subtitle_ar' => mb_substr(trim((string) ($payload['hero_subtitle_ar'] ?? $current['hero_subtitle_ar'])), 0, 600),
            'hero_subtitle_en' => mb_substr(trim((string) ($payload['hero_subtitle_en'] ?? $current['hero_subtitle_en'])), 0, 600),
        ];

        return DB::transaction(function () use ($actor, $configData, $request): array {
            $now = now('UTC');
            $existing = DB::table('portal_content_settings')
                ->where('setting_key', self::KEY_LANDING_THEME)
                ->lockForUpdate()
                ->first();

            $nextVersion = $existing ? ((int) $existing->version + 1) : 2;
            $json = json_encode($configData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            if ($existing) {
                DB::table('portal_content_settings')
                    ->where('id', (int) $existing->id)
                    ->update([
                        'version' => $nextVersion,
                        'config_json' => $json,
                        'updated_by_user_id' => $actor->id,
                        'updated_at' => $now,
                    ]);
            } else {
                DB::table('portal_content_settings')->insert([
                    'setting_key' => self::KEY_LANDING_THEME,
                    'version' => $nextVersion,
                    'config_json' => $json,
                    'updated_by_user_id' => $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $this->audit->record(
                action: 'portal_settings.landing_theme_updated',
                actorUserId: $actor->id,
                actorRole: $actor->roleSlugs()[0] ?? null,
                targetType: 'portal_content_setting',
                targetId: self::KEY_LANDING_THEME,
                metadata: ['version' => $nextVersion, 'theme_id' => $configData['theme_id']],
                request: $request,
            );

            return array_merge($configData, ['version' => $nextVersion]);
        });
    }
}
