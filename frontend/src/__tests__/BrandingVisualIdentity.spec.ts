import { beforeEach, describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import {
  BRANDING_ASSETS,
  CANONICAL_BRANDING_FILES,
  hydrateBrandingManifest,
  resetBrandingManifest,
  resolveBrandingAssetByKey,
  resolvePackageTierAsset,
  resolveScreenBackground,
} from '../config/brandingAssets';
import { useThemeMode } from '../composables/useThemeMode';
import BrandedVoucherCard from '../components/branding/BrandedVoucherCard.vue';
import PortalBrandBanner from '../components/branding/PortalBrandBanner.vue';

describe('Phase VIS-01: Visual Assets Optimization & Centralized Branding Resolver', () => {
  beforeEach(() => {
    resetBrandingManifest();
    const { setThemeMode } = useThemeMode();
    setThemeMode('day');
  });

  it('resolves canonical optimized default assets from /assets/branding/defaults/', () => {
    expect(BRANDING_ASSETS.logo).toBe('/assets/branding/defaults/logo.svg');
    expect(BRANDING_ASSETS.logoLight).toBe('/assets/branding/defaults/logo-light.svg');
    expect(BRANDING_ASSETS.logoDark).toBe('/assets/branding/defaults/logo-dark.svg');
    expect(BRANDING_ASSETS.logoFallback).toBe('/assets/branding/defaults/logo-fallback.png');
    expect(BRANDING_ASSETS.dayMode).toBe('/assets/branding/defaults/background-day.webp');
    expect(BRANDING_ASSETS.nightMode).toBe('/assets/branding/defaults/background-night.webp');
    expect(BRANDING_ASSETS.tiers.generic).toBe('/assets/branding/defaults/voucher-generic.webp');
    expect(Object.keys(CANONICAL_BRANDING_FILES).length).toBe(30);
  });

  it('applies strict precedence: active published override > packaged default > safe fallback', () => {
    expect(resolveBrandingAssetByKey('logo')).toBe('/assets/branding/defaults/logo.svg');

    hydrateBrandingManifest({
      revision_number: 4,
      cache_epoch: 2,
      etag: 'abc1234567890def',
      assets: {
        logo: {
          asset_key: 'logo',
          source: 'override',
          url: '/api/v1/public/branding/assets/logo?v=r4-deadbeef01',
          canonical_filename: 'logo.svg',
        },
      },
    });

    // Overridden slot resolves to published override URL
    expect(resolveBrandingAssetByKey('logo')).toBe(
      '/api/v1/public/branding/assets/logo?v=r4-deadbeef01',
    );
    // Unoverridden slot resolves to packaged default with cache-busting revision/epoch query
    expect(resolveBrandingAssetByKey('voucher_generic')).toBe(
      '/assets/branding/defaults/voucher-generic.webp?v=e2-r4',
    );
  });

  it('enforces explicit visual_tier classification without guessing from package names or duration', () => {
    // Package with "Monthly Economy" in its name/duration but NO explicit visualTier MUST fall back to generic
    const missingTier = resolvePackageTierAsset({
      code: 'ECO_MONTHLY_99',
      nameAr: 'باقة اقتصادية شهرية 30 يوم',
      nameEn: 'Monthly Economy Budget Plan',
      validitySeconds: 30 * 86400,
    });
    expect(missingTier.visualTier).toBe('generic');
    expect(missingTier.url).toBe('/assets/branding/defaults/voucher-generic.webp');

    // Explicit visual_tier maps deterministically
    const explicitWeekly = resolvePackageTierAsset({
      visualTier: 'standard_weekly',
      code: 'ANY_CODE',
    });
    expect(explicitWeekly.visualTier).toBe('standard_weekly');
    expect(explicitWeekly.url).toBe('/assets/branding/defaults/voucher-standard-weekly.webp');

    // Invalid visual_tier falls back safely to generic
    const invalidTier = resolvePackageTierAsset({
      visualTier: 'nonexistent_vip_tier',
    });
    expect(invalidTier.visualTier).toBe('generic');
    expect(invalidTier.url).toBe('/assets/branding/defaults/voucher-generic.webp');
  });

  it('enforces mandatory screen-specific background policy and responsive desktop/mobile variants', () => {
    const adminDay = resolveScreenBackground('admin_dashboard', 'day');
    expect(adminDay.mode).toBe('neutral_operational');
    expect(adminDay.allowPhoto).toBe(false);
    expect(adminDay.desktopUrl).toBeNull();

    const financeNight = resolveScreenBackground('financial_reports', 'night');
    expect(financeNight.allowPhoto).toBe(false);

    const monitorDay = resolveScreenBackground('network_monitoring', 'day');
    expect(monitorDay.allowPhoto).toBe(false);

    const landingDay = resolveScreenBackground('public_landing', 'day');
    expect(landingDay.allowPhoto).toBe(true);
    expect(landingDay.desktopUrl).toBe('/assets/branding/defaults/heritage-background-light.webp');
    expect(landingDay.mobileUrl).toBe(
      '/assets/branding/defaults/heritage-background-mobile-light.webp',
    );

    const authNight = resolveScreenBackground('auth_login', 'night');
    expect(authNight.desktopUrl).toBe('/assets/branding/defaults/background-night-desktop.webp');
    expect(authNight.mobileUrl).toBe('/assets/branding/defaults/background-night-mobile.webp');

    const partnerBanner = resolveScreenBackground('partner_dashboard', 'day');
    expect(partnerBanner.mode).toBe('controlled_banner_only');
    expect(partnerBanner.desktopUrl).toBe('/assets/branding/defaults/heritage-banner-light.webp');

    const hotspotNight = resolveScreenBackground('hotspot_captive_portal', 'night');
    expect(hotspotNight.mode).toBe('lightweight_hotspot');
    expect(hotspotNight.desktopUrl).toBe('/assets/branding/defaults/hotspot-background-dark.webp');
  });

  it('renders BrandedVoucherCard with explicit visualTier and falls back to generic on image error', async () => {
    const wrapper = mount(BrandedVoucherCard, {
      props: {
        locale: 'ar',
        visualTier: 'economy_monthly',
        pillText: 'باقة تجريبية',
        primaryText: 'SAMPLE-1234',
      },
    });

    const img = wrapper.find('img');
    expect(img.attributes('src')).toBe('/assets/branding/defaults/voucher-economy-monthly.webp');

    await img.trigger('error');
    expect(wrapper.find('img').attributes('src')).toBe(
      '/assets/branding/defaults/voucher-generic.webp',
    );
  });

  it('renders PortalBrandBanner with neutral surface on admin_dashboard and controlled banner on partner_dashboard', async () => {
    const adminBanner = mount(PortalBrandBanner, {
      props: {
        title: 'لوحة الإدارة',
        screen: 'admin_dashboard',
        locale: 'ar',
      },
    });
    expect(adminBanner.find('picture').exists()).toBe(false);
    expect(adminBanner.attributes('data-screen-policy')).toBe('neutral_operational');

    const partnerBanner = mount(PortalBrandBanner, {
      props: {
        title: 'بوابة الشريك',
        screen: 'partner_dashboard',
        locale: 'ar',
      },
    });
    expect(partnerBanner.find('picture').exists()).toBe(true);
    expect(partnerBanner.find('picture img').attributes('src')).toBe(
      '/assets/branding/defaults/heritage-banner-light.webp',
    );

    const { setThemeMode } = useThemeMode();
    setThemeMode('night');
    await partnerBanner.vm.$nextTick();
    expect(partnerBanner.find('picture img').attributes('src')).toBe(
      '/assets/branding/defaults/heritage-banner-dark.webp',
    );
  });
});
