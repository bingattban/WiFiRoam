<?php

declare(strict_types=1);

namespace App\Modules\Branding\Services;

final class BrandingAssetRegistry
{
    public const DEFAULTS_PUBLIC_PREFIX = '/assets/branding/defaults';

    public const LEGACY_PUBLIC_PREFIX = '/assets/branding';

    /**
     * Screen-specific background policy (Phase VIS-01 Section 6).
     *
     * @return array<string, array{
     *   screen: string,
     *   mode: string,
     *   light_asset: ?string,
     *   dark_asset: ?string,
     *   mobile_light_asset: ?string,
     *   mobile_dark_asset: ?string,
     *   overlay_required: bool,
     *   allow_detailed_photo_behind_content: bool
     * }>
     */
    public static function screenBackgroundPolicy(): array
    {
        return [
            'public_landing' => [
                'screen' => 'public_landing',
                'mode' => 'full_heritage_or_photo',
                'light_asset' => 'heritage_background_light',
                'dark_asset' => 'heritage_background_dark',
                'mobile_light_asset' => 'heritage_background_mobile_light',
                'mobile_dark_asset' => 'heritage_background_mobile_dark',
                'overlay_required' => true,
                'allow_detailed_photo_behind_content' => true,
            ],
            'auth_login' => [
                'screen' => 'auth_login',
                'mode' => 'full_with_overlay',
                'light_asset' => 'background_day_desktop',
                'dark_asset' => 'background_night_desktop',
                'mobile_light_asset' => 'background_day_mobile',
                'mobile_dark_asset' => 'background_night_mobile',
                'overlay_required' => true,
                'allow_detailed_photo_behind_content' => true,
            ],
            'auth_customer_register' => [
                'screen' => 'auth_customer_register',
                'mode' => 'full_with_overlay',
                'light_asset' => 'background_day_desktop',
                'dark_asset' => 'background_night_desktop',
                'mobile_light_asset' => 'background_day_mobile',
                'mobile_dark_asset' => 'background_night_mobile',
                'overlay_required' => true,
                'allow_detailed_photo_behind_content' => true,
            ],
            'auth_partner_register' => [
                'screen' => 'auth_partner_register',
                'mode' => 'full_with_overlay',
                'light_asset' => 'background_day_desktop',
                'dark_asset' => 'background_night_desktop',
                'mobile_light_asset' => 'background_day_mobile',
                'mobile_dark_asset' => 'background_night_mobile',
                'overlay_required' => true,
                'allow_detailed_photo_behind_content' => true,
            ],
            'auth_password_recovery' => [
                'screen' => 'auth_password_recovery',
                'mode' => 'full_with_overlay',
                'light_asset' => 'background_day_desktop',
                'dark_asset' => 'background_night_desktop',
                'mobile_light_asset' => 'background_day_mobile',
                'mobile_dark_asset' => 'background_night_mobile',
                'overlay_required' => true,
                'allow_detailed_photo_behind_content' => true,
            ],
            'admin_dashboard' => [
                'screen' => 'admin_dashboard',
                'mode' => 'neutral_operational',
                'light_asset' => null,
                'dark_asset' => null,
                'mobile_light_asset' => null,
                'mobile_dark_asset' => null,
                'overlay_required' => false,
                'allow_detailed_photo_behind_content' => false,
            ],
            'partner_dashboard' => [
                'screen' => 'partner_dashboard',
                'mode' => 'controlled_banner_only',
                'light_asset' => 'heritage_banner_light',
                'dark_asset' => 'heritage_banner_dark',
                'mobile_light_asset' => 'heritage_banner_light',
                'mobile_dark_asset' => 'heritage_banner_dark',
                'overlay_required' => true,
                'allow_detailed_photo_behind_content' => false,
            ],
            'customer_portal' => [
                'screen' => 'customer_portal',
                'mode' => 'controlled_banner_only',
                'light_asset' => 'heritage_banner_light',
                'dark_asset' => 'heritage_banner_dark',
                'mobile_light_asset' => 'heritage_banner_light',
                'mobile_dark_asset' => 'heritage_banner_dark',
                'overlay_required' => true,
                'allow_detailed_photo_behind_content' => false,
            ],
            'financial_reports' => [
                'screen' => 'financial_reports',
                'mode' => 'neutral_operational',
                'light_asset' => null,
                'dark_asset' => null,
                'mobile_light_asset' => null,
                'mobile_dark_asset' => null,
                'overlay_required' => false,
                'allow_detailed_photo_behind_content' => false,
            ],
            'network_monitoring' => [
                'screen' => 'network_monitoring',
                'mode' => 'neutral_operational',
                'light_asset' => null,
                'dark_asset' => null,
                'mobile_light_asset' => null,
                'mobile_dark_asset' => null,
                'overlay_required' => false,
                'allow_detailed_photo_behind_content' => false,
            ],
            'hotspot_captive_portal' => [
                'screen' => 'hotspot_captive_portal',
                'mode' => 'lightweight_hotspot',
                'light_asset' => 'hotspot_background_light',
                'dark_asset' => 'hotspot_background_dark',
                'mobile_light_asset' => 'hotspot_background_light',
                'mobile_dark_asset' => 'hotspot_background_dark',
                'overlay_required' => true,
                'allow_detailed_photo_behind_content' => false,
            ],
        ];
    }

    /**
     * Canonical branding asset contract (Phase VIS-01 Section 3).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function slots(): array
    {
        return [
            'logo' => self::logoSlot('logo.svg', 'both', ['all'], 'logo_fallback', 'شعار تجوال واي فاي', 'Wi-Fi Roam Logo', '5:2'),
            'logo_light' => self::logoSlot('logo-light.svg', 'day', ['public', 'auth', 'portals'], 'logo_fallback', 'شعار تجوال واي فاي للخلفية الفاتحة', 'Wi-Fi Roam Light Logo', '5:2'),
            'logo_dark' => self::logoSlot('logo-dark.svg', 'night', ['public', 'auth', 'portals'], 'logo_fallback', 'شعار تجوال واي فاي للخلفية الداكنة', 'Wi-Fi Roam Dark Logo', '5:2'),
            'logo_symbol' => self::logoSlot('logo-symbol.svg', 'both', ['navbar', 'compact'], 'logo_fallback', 'رمز تجوال واي فاي', 'Wi-Fi Roam Symbol', '1:1'),
            'logo_monochrome' => self::logoSlot('logo-monochrome.svg', 'both', ['reports', 'documents'], 'logo_fallback', 'شعار تجوال واي فاي أحادي اللون', 'Wi-Fi Roam Monochrome Logo', '5:2'),
            'logo_print' => self::logoSlot('logo-print.svg', 'day', ['print', 'vouchers'], 'logo_fallback', 'شعار تجوال واي فاي للطباعة', 'Wi-Fi Roam Print Logo', '5:2'),
            'logo_fallback' => [
                'asset_key' => 'logo_fallback',
                'category' => 'logo',
                'canonical_filename' => 'logo-fallback.png',
                'legacy_filename' => 'Logo.jpg',
                'approved_extensions' => ['png', 'webp', 'jpg', 'jpeg'],
                'approved_mimes' => ['image/png', 'image/webp', 'image/jpeg'],
                'aspect_ratio' => '1:1',
                'min_ratio' => 0.85,
                'max_ratio' => 1.25,
                'recommended_width' => 512,
                'recommended_height' => 512,
                'max_bytes' => 256 * 1024,
                'max_width' => 2048,
                'max_height' => 2048,
                'theme' => 'both',
                'screens' => ['all'],
                'fallback_key' => null,
                'focal_point' => '50% 50%',
                'alt_ar' => 'شعار تجوال واي فاي الاحتياطي',
                'alt_en' => 'Wi-Fi Roam Fallback Logo',
            ],
            'favicon_svg' => [
                'asset_key' => 'favicon_svg',
                'category' => 'logo',
                'canonical_filename' => 'favicon.svg',
                'legacy_filename' => null,
                'approved_extensions' => ['svg'],
                'approved_mimes' => ['image/svg+xml'],
                'aspect_ratio' => '1:1',
                'min_ratio' => 0.9,
                'max_ratio' => 1.1,
                'recommended_width' => 128,
                'recommended_height' => 128,
                'max_bytes' => 50 * 1024,
                'max_width' => 512,
                'max_height' => 512,
                'theme' => 'both',
                'screens' => ['browser_tab'],
                'fallback_key' => 'favicon_ico',
                'focal_point' => '50% 50%',
                'alt_ar' => 'أيقونة تجوال واي فاي',
                'alt_en' => 'Wi-Fi Roam Favicon',
            ],
            'favicon_ico' => [
                'asset_key' => 'favicon_ico',
                'category' => 'logo',
                'canonical_filename' => 'favicon.ico',
                'legacy_filename' => null,
                'approved_extensions' => ['ico'],
                'approved_mimes' => ['image/x-icon', 'image/vnd.microsoft.icon'],
                'aspect_ratio' => '1:1',
                'min_ratio' => 0.9,
                'max_ratio' => 1.1,
                'recommended_width' => 48,
                'recommended_height' => 48,
                'max_bytes' => 64 * 1024,
                'max_width' => 256,
                'max_height' => 256,
                'theme' => 'both',
                'screens' => ['browser_tab'],
                'fallback_key' => 'logo_fallback',
                'focal_point' => '50% 50%',
                'alt_ar' => 'أيقونة تجوال واي فاي (ICO)',
                'alt_en' => 'Wi-Fi Roam Favicon (ICO)',
            ],
            'background_day' => self::bgSlot('background-day.webp', 'Day mode.jpg', 'day', ['public_landing', 'auth_login'], 1920, 1080, 512 * 1024, '16:9', 1.2, 2.2, '50% 55%', 'خلفية الوضع النهاري', 'Day mode background'),
            'background_night' => self::bgSlot('background-night.webp', 'Night Mode.jpg', 'night', ['public_landing', 'auth_login'], 1920, 1080, 512 * 1024, '16:9', 1.2, 2.2, '50% 55%', 'خلفية الوضع الليلي', 'Night mode background'),
            'background_day_desktop' => self::bgSlot('background-day-desktop.webp', 'Day mode.jpg', 'day', ['auth_login', 'auth_customer_register', 'auth_partner_register', 'auth_password_recovery'], 1920, 1080, 512 * 1024, '16:9', 1.2, 2.2, '50% 55%', 'خلفية سطح المكتب النهارية', 'Desktop day background'),
            'background_night_desktop' => self::bgSlot('background-night-desktop.webp', 'Night Mode.jpg', 'night', ['auth_login', 'auth_customer_register', 'auth_partner_register', 'auth_password_recovery'], 1920, 1080, 512 * 1024, '16:9', 1.2, 2.2, '50% 55%', 'خلفية سطح المكتب الليلية', 'Desktop night background'),
            'background_day_mobile' => self::bgSlot('background-day-mobile.webp', 'Day mode.jpg', 'day', ['auth_login', 'auth_customer_register', 'auth_partner_register', 'auth_password_recovery'], 800, 1000, 260 * 1024, '4:5', 0.55, 1.35, '50% 55%', 'خلفية الجوال النهارية', 'Mobile day background'),
            'background_night_mobile' => self::bgSlot('background-night-mobile.webp', 'Night Mode.jpg', 'night', ['auth_login', 'auth_customer_register', 'auth_partner_register', 'auth_password_recovery'], 800, 1000, 260 * 1024, '4:5', 0.55, 1.35, '50% 55%', 'خلفية الجوال الليلية', 'Mobile night background'),
            'heritage_background_light' => self::bgSlot('heritage-background-light.webp', 'Day mode.jpg', 'day', ['public_landing'], 1920, 1080, 512 * 1024, '16:9', 1.2, 2.2, '50% 55%', 'الخلفية التراثية الحضرمية الفاتحة', 'Light heritage architectural background'),
            'heritage_background_dark' => self::bgSlot('heritage-background-dark.webp', 'Night Mode.jpg', 'night', ['public_landing'], 1920, 1080, 512 * 1024, '16:9', 1.2, 2.2, '50% 55%', 'الخلفية التراثية الحضرمية الداكنة', 'Dark heritage architectural background'),
            'heritage_background_mobile_light' => self::bgSlot('heritage-background-mobile-light.webp', 'Day mode.jpg', 'day', ['public_landing'], 800, 1000, 260 * 1024, '4:5', 0.55, 1.35, '50% 55%', 'الخلفية التراثية للجوال (نهاري)', 'Mobile light heritage background'),
            'heritage_background_mobile_dark' => self::bgSlot('heritage-background-mobile-dark.webp', 'Night Mode.jpg', 'night', ['public_landing'], 800, 1000, 260 * 1024, '4:5', 0.55, 1.35, '50% 55%', 'الخلفية التراثية للجوال (ليلي)', 'Mobile dark heritage background'),
            'heritage_banner_light' => self::bgSlot('heritage-banner-light.webp', 'Day mode.jpg', 'day', ['partner_dashboard', 'customer_portal'], 1600, 500, 220 * 1024, '16:5', 1.6, 4.2, '50% 52%', 'لافتة البوابة النهارية', 'Light portal banner', 'banner'),
            'heritage_banner_dark' => self::bgSlot('heritage-banner-dark.webp', 'Night Mode.jpg', 'night', ['partner_dashboard', 'customer_portal'], 1600, 500, 220 * 1024, '16:5', 1.6, 4.2, '50% 52%', 'لافتة البوابة الليلية', 'Dark portal banner', 'banner'),
            'hotspot_background_light' => self::bgSlot('hotspot-background-light.webp', 'Day mode.jpg', 'day', ['hotspot_captive_portal'], 960, 540, 120 * 1024, '16:9', 1.2, 2.2, '50% 55%', 'خلفية الهوتسبوت النهارية', 'Light Hotspot background', 'hotspot'),
            'hotspot_background_dark' => self::bgSlot('hotspot-background-dark.webp', 'Night Mode.jpg', 'night', ['hotspot_captive_portal'], 960, 540, 120 * 1024, '16:9', 1.2, 2.2, '50% 55%', 'خلفية الهوتسبوت الليلية', 'Dark Hotspot background', 'hotspot'),
            'voucher_economy_daily' => self::voucherSlot('voucher-economy-daily.webp', 'Daily Economy Class.jpg', 'الفئة الاقتصادية اليومية', 'Daily Economy Class'),
            'voucher_economy_weekly' => self::voucherSlot('voucher-economy-weekly.webp', 'Weekly Economic Category.jpg', 'الفئة الاقتصادية الأسبوعية', 'Weekly Economic Category'),
            'voucher_economy_monthly' => self::voucherSlot('voucher-economy-monthly.webp', 'Monthly Budget-Friendly Tier.jpg', 'الفئة الاقتصادية الشهرية', 'Monthly Budget-Friendly Tier'),
            'voucher_standard_daily' => self::voucherSlot('voucher-standard-daily.webp', 'Standard Daily Category.jpg', 'الفئة القياسية اليومية', 'Standard Daily Category'),
            'voucher_standard_weekly' => self::voucherSlot('voucher-standard-weekly.webp', 'Standard Weekly Category.jpg', 'الفئة القياسية الأسبوعية', 'Standard Weekly Category'),
            'voucher_standard_monthly' => self::voucherSlot('voucher-standard-monthly.webp', 'Standard Monthly Tier.jpg', 'الفئة القياسية الشهرية', 'Standard Monthly Tier'),
            'voucher_generic' => self::voucherSlot('voucher-generic.webp', null, 'القالب العام الافتراضي', 'Generic Default Card', null),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getSlot(string $assetKey): ?array
    {
        return self::slots()[$assetKey] ?? null;
    }

    /**
     * @param  list<string>  $screens
     * @return array<string, mixed>
     */
    private static function logoSlot(
        string $filename,
        string $theme,
        array $screens,
        string $fallbackKey,
        string $altAr,
        string $altEn,
        string $ratio,
    ): array {
        return [
            'asset_key' => str_replace(['-', '.svg'], ['_', ''], $filename),
            'category' => 'logo',
            'canonical_filename' => $filename,
            'legacy_filename' => 'Logo.jpg',
            'approved_extensions' => ['svg', 'png', 'webp'],
            'approved_mimes' => ['image/svg+xml', 'image/png', 'image/webp'],
            'aspect_ratio' => $ratio,
            'min_ratio' => 0.7,
            'max_ratio' => 4.5,
            'recommended_width' => $ratio === '1:1' ? 128 : 320,
            'recommended_height' => 128,
            'max_bytes' => 100 * 1024,
            'max_width' => 2048,
            'max_height' => 2048,
            'theme' => $theme,
            'screens' => $screens,
            'fallback_key' => $fallbackKey,
            'focal_point' => '50% 50%',
            'alt_ar' => $altAr,
            'alt_en' => $altEn,
        ];
    }

    /**
     * @param  list<string>  $screens
     * @return array<string, mixed>
     */
    private static function bgSlot(
        string $filename,
        string $legacyFilename,
        string $theme,
        array $screens,
        int $recW,
        int $recH,
        int $maxBytes,
        string $ratio,
        float $minRatio,
        float $maxRatio,
        string $focal,
        string $altAr,
        string $altEn,
        string $category = 'background',
    ): array {
        return [
            'asset_key' => str_replace(['-', '.webp'], ['_', ''], $filename),
            'category' => $category,
            'canonical_filename' => $filename,
            'legacy_filename' => $legacyFilename,
            'approved_extensions' => ['webp', 'jpg', 'jpeg', 'png'],
            'approved_mimes' => ['image/webp', 'image/jpeg', 'image/png'],
            'aspect_ratio' => $ratio,
            'min_ratio' => $minRatio,
            'max_ratio' => $maxRatio,
            'recommended_width' => $recW,
            'recommended_height' => $recH,
            'max_bytes' => $maxBytes,
            'max_width' => 3840,
            'max_height' => 2160,
            'theme' => $theme,
            'screens' => $screens,
            'fallback_key' => $theme === 'night' ? 'background_night' : 'background_day',
            'focal_point' => $focal,
            'alt_ar' => $altAr,
            'alt_en' => $altEn,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function voucherSlot(
        string $filename,
        ?string $legacyFilename,
        string $altAr,
        string $altEn,
        ?string $fallbackKey = 'voucher_generic',
    ): array {
        return [
            'asset_key' => str_replace(['-', '.webp'], ['_', ''], $filename),
            'category' => 'voucher',
            'canonical_filename' => $filename,
            'legacy_filename' => $legacyFilename,
            'approved_extensions' => ['webp', 'png', 'jpg', 'jpeg'],
            'approved_mimes' => ['image/webp', 'image/png', 'image/jpeg'],
            'aspect_ratio' => '3:2',
            'min_ratio' => 1.25,
            'max_ratio' => 1.8,
            'recommended_width' => 960,
            'recommended_height' => 640,
            'max_bytes' => 200 * 1024,
            'max_width' => 1920,
            'max_height' => 1280,
            'theme' => 'both',
            'screens' => ['public_landing', 'customer_portal', 'guest_voucher', 'voucher_print'],
            'fallback_key' => $fallbackKey,
            'focal_point' => '50% 50%',
            'alt_ar' => $altAr,
            'alt_en' => $altEn,
        ];
    }
}
