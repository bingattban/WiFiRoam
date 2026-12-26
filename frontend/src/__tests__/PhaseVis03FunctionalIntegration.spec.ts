import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import BrandedVoucherCard from '../components/branding/BrandedVoucherCard.vue';

describe('Phase VIS-03: Functional Integration & Generic Voucher Rendering', () => {
  it('renders generic voucher template cleanly for arbitrary custom durations and data allowances without guessing', () => {
    const wrapper = mount(BrandedVoucherCard, {
      props: {
        locale: 'ar',
        visualTier: 'generic',
        pillText: 'باقة مخصصة 11 يوم — 7.5 GB',
        primaryText: 'SAMPLE-7788-DEMO',
        secondaryText: '1,250.00 YER',
        badgeText: '11 يوم',
        serialText: 'SN-DEMO-1100',
        monoPrimary: true,
      },
    });

    expect(wrapper.attributes('data-visual-tier')).toBe('generic');
    expect(wrapper.find('img').attributes('src')).toBe(
      '/assets/branding/defaults/voucher-generic.webp',
    );
    expect(wrapper.text()).toContain('باقة مخصصة 11 يوم — 7.5 GB');
    expect(wrapper.text()).toContain('SAMPLE-7788-DEMO');
    expect(wrapper.text()).toContain('1,250.00 YER');
  });

  it('never leaks voucher credentials into image src URLs or query strings', () => {
    const wrapper = mount(BrandedVoucherCard, {
      props: {
        locale: 'en',
        visualTier: 'standard_daily',
        primaryText: 'SECRET-PIN-9999',
        serialText: 'SN-001',
        monoPrimary: true,
      },
    });

    const imgSrc = wrapper.find('img').attributes('src') ?? '';
    expect(imgSrc).not.toContain('SECRET-PIN-9999');
    expect(imgSrc).not.toContain('SN-001');
  });
});
