import { ref } from 'vue';

export type ThemeMode = 'day' | 'night';

/**
 * Explicit, machine-readable package visual classification (Phase VIS-01 Section 8).
 * Presentation metadata ONLY — never inferred from package name, price, duration, or data quota.
 */
export type VisualTier =
  | 'economy_daily'
  | 'economy_weekly'
  | 'economy_monthly'
  | 'standard_daily'
  | 'standard_weekly'
  | 'standard_monthly'
  | 'generic';

export const SUPPORTED_VISUAL_TIERS: readonly VisualTier[] = [
  'economy_daily',
  'economy_weekly',
  'economy_monthly',
  'standard_daily',
  'standard_weekly',
  'standard_monthly',
  'generic',
] as const;

/**
 * Legacy camelCase tier keys kept for backward compatibility with existing component props.
 */
export type VoucherTierKey =
  | 'dailyEconomy'
  | 'weeklyEconomy'
  | 'monthlyEconomy'
  | 'standardDaily'
  | 'standardWeekly'
  | 'standardMonthly'
  | 'generic';

export type BrandingScreenId =
  | 'public_landing'
  | 'auth_login'
  | 'auth_customer_register'
  | 'auth_partner_register'
  | 'auth_password_recovery'
  | 'admin_dashboard'
  | 'partner_dashboard'
  | 'customer_portal'
  | 'financial_reports'
  | 'network_monitoring'
  | 'hotspot_captive_portal';

export type ScreenBackgroundMode =
  | 'full_heritage_or_photo'
  | 'full_with_overlay'
  | 'neutral_operational'
  | 'controlled_banner_only'
  | 'lightweight_hotspot';

export const BRANDING_ASSETS_BASE_PATH = '/assets/branding' as const;
export const BRANDING_DEFAULTS_BASE_PATH = '/assets/branding/defaults' as const;

/**
 * Canonical default filenames under `frontend/public/assets/branding/defaults/`.
 * Replacing any file in place using the same filename requires zero source-code changes.
 */
export const CANONICAL_BRANDING_FILES = {
  logo: 'logo.svg',
  logo_light: 'logo-light.svg',
  logo_dark: 'logo-dark.svg',
  logo_symbol: 'logo-symbol.svg',
  logo_monochrome: 'logo-monochrome.svg',
  logo_print: 'logo-print.svg',
  logo_fallback: 'logo-fallback.png',
  favicon_svg: 'favicon.svg',
  favicon_ico: 'favicon.ico',
  background_day: 'background-day.webp',
  background_night: 'background-night.webp',
  background_day_mobile: 'background-day-mobile.webp',
  background_night_mobile: 'background-night-mobile.webp',
  background_day_desktop: 'background-day-desktop.webp',
  background_night_desktop: 'background-night-desktop.webp',
  heritage_background_light: 'heritage-background-light.webp',
  heritage_background_dark: 'heritage-background-dark.webp',
  heritage_background_mobile_light: 'heritage-background-mobile-light.webp',
  heritage_background_mobile_dark: 'heritage-background-mobile-dark.webp',
  heritage_banner_light: 'heritage-banner-light.webp',
  heritage_banner_dark: 'heritage-banner-dark.webp',
  hotspot_background_light: 'hotspot-background-light.webp',
  hotspot_background_dark: 'hotspot-background-dark.webp',
  voucher_economy_daily: 'voucher-economy-daily.webp',
  voucher_economy_weekly: 'voucher-economy-weekly.webp',
  voucher_economy_monthly: 'voucher-economy-monthly.webp',
  voucher_standard_daily: 'voucher-standard-daily.webp',
  voucher_standard_weekly: 'voucher-standard-weekly.webp',
  voucher_standard_monthly: 'voucher-standard-monthly.webp',
  voucher_generic: 'voucher-generic.webp',
} as const;

export type CanonicalAssetKey = keyof typeof CANONICAL_BRANDING_FILES;

/**
 * Legacy filenames preserved in `frontend/public/assets/branding/` for backward compatibility.
 */
export const BRANDING_ASSET_FILES = {
  logo: 'Logo.jpg',
  dayMode: 'Day mode.jpg',
  nightMode: 'Night Mode.jpg',
  dailyEconomy: 'Daily Economy Class.jpg',
  weeklyEconomy: 'Weekly Economic Category.jpg',
  monthlyEconomy: 'Monthly Budget-Friendly Tier.jpg',
  standardDaily: 'Standard Daily Category.jpg',
  standardWeekly: 'Standard Weekly Category.jpg',
  standardMonthly: 'Standard Monthly Tier.jpg',
} as const;

export type BrandingAssetKey = keyof typeof BRANDING_ASSET_FILES;
export type BrandingAssetFilename = (typeof BRANDING_ASSET_FILES)[BrandingAssetKey];

export interface ResolvedManifestAsset {
  asset_key: string;
  source: 'override' | 'default' | 'fallback';
  url: string;
  default_url?: string;
  canonical_filename: string;
  version_token?: string;
  focal_point?: string;
  alt_ar?: string;
  alt_en?: string;
}

export interface PublicBrandingManifest {
  revision_number: number;
  cache_epoch: number;
  etag: string;
  published_at_utc?: string | null;
  assets: Record<string, ResolvedManifestAsset>;
}

const activeManifestRef = ref<PublicBrandingManifest | null>(null);

export function hydrateBrandingManifest(manifest: PublicBrandingManifest | null): void {
  activeManifestRef.value = manifest;
}

export function resetBrandingManifest(): void {
  activeManifestRef.value = null;
}

export function getActiveBrandingRevision(): number {
  return activeManifestRef.value?.revision_number ?? 0;
}

function getNormalizedBaseUrl(): string {
  const rawBase =
    typeof import.meta !== 'undefined' && import.meta.env?.BASE_URL
      ? String(import.meta.env.BASE_URL)
      : '/';
  return rawBase.endsWith('/') ? rawBase.slice(0, -1) : rawBase;
}

export function resolveBrandingAssetUrl(filename: BrandingAssetFilename): string {
  return `${getNormalizedBaseUrl()}${BRANDING_ASSETS_BASE_PATH}/${encodeURIComponent(filename)}`;
}

export function resolveCanonicalDefaultUrl(assetKey: CanonicalAssetKey): string {
  const filename = CANONICAL_BRANDING_FILES[assetKey];
  const base = `${getNormalizedBaseUrl()}${BRANDING_DEFAULTS_BASE_PATH}/${encodeURIComponent(filename)}`;
  const rev = activeManifestRef.value;
  if (rev && (rev.revision_number > 0 || rev.cache_epoch > 1)) {
    return `${base}?v=e${rev.cache_epoch}-r${rev.revision_number}`;
  }
  return base;
}

/**
 * Centralized asset resolver following strict precedence (Phase VIS-01 Section 11):
 * 1. Valid active published override (from hydrated server manifest)
 * 2. Valid packaged default asset (`/assets/branding/defaults/<canonical>`)
 * 3. Safe generic fallback
 */
export function resolveBrandingAssetByKey(
  assetKey: CanonicalAssetKey,
  fallbackKey: CanonicalAssetKey = 'logo_fallback',
): string {
  const manifest = activeManifestRef.value;
  const entry = manifest?.assets?.[assetKey];
  if (entry && entry.url && entry.source === 'override') {
    return entry.url;
  }
  if (assetKey in CANONICAL_BRANDING_FILES) {
    return resolveCanonicalDefaultUrl(assetKey);
  }
  return resolveCanonicalDefaultUrl(fallbackKey);
}

/**
 * Centralized brand asset URLs (canonical optimized defaults).
 */
export const BRANDING_ASSETS = {
  logo: resolveCanonicalDefaultUrl('logo'),
  logoLight: resolveCanonicalDefaultUrl('logo_light'),
  logoDark: resolveCanonicalDefaultUrl('logo_dark'),
  logoSymbol: resolveCanonicalDefaultUrl('logo_symbol'),
  logoMonochrome: resolveCanonicalDefaultUrl('logo_monochrome'),
  logoPrint: resolveCanonicalDefaultUrl('logo_print'),
  logoFallback: resolveCanonicalDefaultUrl('logo_fallback'),
  dayMode: resolveCanonicalDefaultUrl('background_day'),
  nightMode: resolveCanonicalDefaultUrl('background_night'),
  tiers: {
    dailyEconomy: resolveCanonicalDefaultUrl('voucher_economy_daily'),
    weeklyEconomy: resolveCanonicalDefaultUrl('voucher_economy_weekly'),
    monthlyEconomy: resolveCanonicalDefaultUrl('voucher_economy_monthly'),
    standardDaily: resolveCanonicalDefaultUrl('voucher_standard_daily'),
    standardWeekly: resolveCanonicalDefaultUrl('voucher_standard_weekly'),
    standardMonthly: resolveCanonicalDefaultUrl('voucher_standard_monthly'),
    generic: resolveCanonicalDefaultUrl('voucher_generic'),
  },
} as const;

export function resolveThemeLogoUrl(mode: ThemeMode): string {
  return resolveBrandingAssetByKey(mode === 'night' ? 'logo_dark' : 'logo_light', 'logo_fallback');
}

export function resolveThemeBackgroundUrl(mode: ThemeMode): string {
  return resolveBrandingAssetByKey(
    mode === 'night' ? 'background_night' : 'background_day',
    'background_day',
  );
}

export interface ScreenBackgroundResolution {
  screen: BrandingScreenId;
  mode: ScreenBackgroundMode;
  allowPhoto: boolean;
  overlayRequired: boolean;
  desktopUrl: string | null;
  mobileUrl: string | null;
  focalPoint: string;
}

/**
 * Mandatory screen-specific background policy (Phase VIS-01 Section 6).
 */
export const SCREEN_BACKGROUND_POLICY: Record<
  BrandingScreenId,
  {
    mode: ScreenBackgroundMode;
    allowPhoto: boolean;
    overlayRequired: boolean;
    desktopLight: CanonicalAssetKey | null;
    desktopDark: CanonicalAssetKey | null;
    mobileLight: CanonicalAssetKey | null;
    mobileDark: CanonicalAssetKey | null;
    focalPoint: string;
  }
> = {
  public_landing: {
    mode: 'full_heritage_or_photo',
    allowPhoto: true,
    overlayRequired: true,
    desktopLight: 'heritage_background_light',
    desktopDark: 'heritage_background_dark',
    mobileLight: 'heritage_background_mobile_light',
    mobileDark: 'heritage_background_mobile_dark',
    focalPoint: '50% 55%',
  },
  auth_login: {
    mode: 'full_with_overlay',
    allowPhoto: true,
    overlayRequired: true,
    desktopLight: 'background_day_desktop',
    desktopDark: 'background_night_desktop',
    mobileLight: 'background_day_mobile',
    mobileDark: 'background_night_mobile',
    focalPoint: '50% 55%',
  },
  auth_customer_register: {
    mode: 'full_with_overlay',
    allowPhoto: true,
    overlayRequired: true,
    desktopLight: 'background_day_desktop',
    desktopDark: 'background_night_desktop',
    mobileLight: 'background_day_mobile',
    mobileDark: 'background_night_mobile',
    focalPoint: '50% 55%',
  },
  auth_partner_register: {
    mode: 'full_with_overlay',
    allowPhoto: true,
    overlayRequired: true,
    desktopLight: 'background_day_desktop',
    desktopDark: 'background_night_desktop',
    mobileLight: 'background_day_mobile',
    mobileDark: 'background_night_mobile',
    focalPoint: '50% 55%',
  },
  auth_password_recovery: {
    mode: 'full_with_overlay',
    allowPhoto: true,
    overlayRequired: true,
    desktopLight: 'background_day_desktop',
    desktopDark: 'background_night_desktop',
    mobileLight: 'background_day_mobile',
    mobileDark: 'background_night_mobile',
    focalPoint: '50% 55%',
  },
  admin_dashboard: {
    mode: 'neutral_operational',
    allowPhoto: false,
    overlayRequired: false,
    desktopLight: null,
    desktopDark: null,
    mobileLight: null,
    mobileDark: null,
    focalPoint: '50% 50%',
  },
  partner_dashboard: {
    mode: 'controlled_banner_only',
    allowPhoto: true,
    overlayRequired: true,
    desktopLight: 'heritage_banner_light',
    desktopDark: 'heritage_banner_dark',
    mobileLight: 'heritage_banner_light',
    mobileDark: 'heritage_banner_dark',
    focalPoint: '50% 52%',
  },
  customer_portal: {
    mode: 'controlled_banner_only',
    allowPhoto: true,
    overlayRequired: true,
    desktopLight: 'heritage_banner_light',
    desktopDark: 'heritage_banner_dark',
    mobileLight: 'heritage_banner_light',
    mobileDark: 'heritage_banner_dark',
    focalPoint: '50% 52%',
  },
  financial_reports: {
    mode: 'neutral_operational',
    allowPhoto: false,
    overlayRequired: false,
    desktopLight: null,
    desktopDark: null,
    mobileLight: null,
    mobileDark: null,
    focalPoint: '50% 50%',
  },
  network_monitoring: {
    mode: 'neutral_operational',
    allowPhoto: false,
    overlayRequired: false,
    desktopLight: null,
    desktopDark: null,
    mobileLight: null,
    mobileDark: null,
    focalPoint: '50% 50%',
  },
  hotspot_captive_portal: {
    mode: 'lightweight_hotspot',
    allowPhoto: true,
    overlayRequired: true,
    desktopLight: 'hotspot_background_light',
    desktopDark: 'hotspot_background_dark',
    mobileLight: 'hotspot_background_light',
    mobileDark: 'hotspot_background_dark',
    focalPoint: '50% 55%',
  },
};

export function resolveScreenBackground(
  screen: BrandingScreenId,
  mode: ThemeMode,
): ScreenBackgroundResolution {
  const rule = SCREEN_BACKGROUND_POLICY[screen] ?? SCREEN_BACKGROUND_POLICY.admin_dashboard;
  if (!rule.allowPhoto) {
    return {
      screen,
      mode: rule.mode,
      allowPhoto: false,
      overlayRequired: false,
      desktopUrl: null,
      mobileUrl: null,
      focalPoint: rule.focalPoint,
    };
  }

  const desktopKey = mode === 'night' ? rule.desktopDark : rule.desktopLight;
  const mobileKey = mode === 'night' ? rule.mobileDark : rule.mobileLight;

  return {
    screen,
    mode: rule.mode,
    allowPhoto: true,
    overlayRequired: rule.overlayRequired,
    desktopUrl: desktopKey ? resolveBrandingAssetByKey(desktopKey, 'background_day') : null,
    mobileUrl: mobileKey ? resolveBrandingAssetByKey(mobileKey, 'background_day_mobile') : null,
    focalPoint: rule.focalPoint,
  };
}

export interface PackageTierMatcherInput {
  visualTier?: VisualTier | string | null;
  tier?: VoucherTierKey | null;
  code?: string | null;
  nameAr?: string | null;
  nameEn?: string | null;
  validitySeconds?: number | null;
  packageModel?: string | null;
}

export interface ResolvedPackageTierAsset {
  key: VoucherTierKey;
  visualTier: VisualTier;
  assetKey: CanonicalAssetKey;
  filename: string;
  url: string;
  fallbackUrl: string;
  tierLabelAr: string;
  tierLabelEn: string;
}

const VISUAL_TIER_MAP: Record<
  VisualTier,
  { key: VoucherTierKey; assetKey: CanonicalAssetKey; ar: string; en: string }
> = {
  economy_daily: {
    key: 'dailyEconomy',
    assetKey: 'voucher_economy_daily',
    ar: 'الفئة الاقتصادية اليومية',
    en: 'Daily Economy Class',
  },
  economy_weekly: {
    key: 'weeklyEconomy',
    assetKey: 'voucher_economy_weekly',
    ar: 'الفئة الاقتصادية الأسبوعية',
    en: 'Weekly Economic Category',
  },
  economy_monthly: {
    key: 'monthlyEconomy',
    assetKey: 'voucher_economy_monthly',
    ar: 'الفئة الاقتصادية الشهرية',
    en: 'Monthly Budget-Friendly Tier',
  },
  standard_daily: {
    key: 'standardDaily',
    assetKey: 'voucher_standard_daily',
    ar: 'الفئة القياسية اليومية',
    en: 'Standard Daily Category',
  },
  standard_weekly: {
    key: 'standardWeekly',
    assetKey: 'voucher_standard_weekly',
    ar: 'الفئة القياسية الأسبوعية',
    en: 'Standard Weekly Category',
  },
  standard_monthly: {
    key: 'standardMonthly',
    assetKey: 'voucher_standard_monthly',
    ar: 'الفئة القياسية الشهرية',
    en: 'Standard Monthly Tier',
  },
  generic: {
    key: 'generic',
    assetKey: 'voucher_generic',
    ar: 'بطاقة تجوال واي فاي القياسية',
    en: 'Wi-Fi Roam Standard Card',
  },
};

const LEGACY_KEY_TO_VISUAL_TIER: Record<VoucherTierKey, VisualTier> = {
  dailyEconomy: 'economy_daily',
  weeklyEconomy: 'economy_weekly',
  monthlyEconomy: 'economy_monthly',
  standardDaily: 'standard_daily',
  standardWeekly: 'standard_weekly',
  standardMonthly: 'standard_monthly',
  generic: 'generic',
};

export function normalizeVisualTier(value?: string | null): VisualTier {
  if (!value) return 'generic';
  const normalized = value.trim().toLowerCase() as VisualTier;
  return normalized in VISUAL_TIER_MAP ? normalized : 'generic';
}

/**
 * Explicit voucher template resolver (Phase VIS-01 Section 8).
 * Strictly resolves from explicit `visualTier` (or explicit `tier` key).
 * NEVER infers visual classification from package names, translations, keywords, prices, duration, or data quota.
 * Packages without an explicit valid visual_tier fall back cleanly to `generic` (`voucher-generic.webp`).
 */
export function resolvePackageTierAsset(input: PackageTierMatcherInput): ResolvedPackageTierAsset {
  let resolvedTier: VisualTier = 'generic';

  if (input.visualTier) {
    resolvedTier = normalizeVisualTier(String(input.visualTier));
  } else if (input.tier && input.tier in LEGACY_KEY_TO_VISUAL_TIER) {
    resolvedTier = LEGACY_KEY_TO_VISUAL_TIER[input.tier];
  }

  const meta = VISUAL_TIER_MAP[resolvedTier];
  const fallbackUrl = resolveCanonicalDefaultUrl('voucher_generic');

  return {
    key: meta.key,
    visualTier: resolvedTier,
    assetKey: meta.assetKey,
    filename: CANONICAL_BRANDING_FILES[meta.assetKey],
    url: resolveBrandingAssetByKey(meta.assetKey, 'voucher_generic'),
    fallbackUrl,
    tierLabelAr: meta.ar,
    tierLabelEn: meta.en,
  };
}
