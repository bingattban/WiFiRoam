import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import PackageVisualTierManagerPanel from '../components/admin/PackageVisualTierManagerPanel.vue';
import BrandedVoucherCard from '../components/branding/BrandedVoucherCard.vue';

describe('Phase VIS-03: Functional Integration & Generic Voucher Rendering', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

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

  it.each([
    { label: 'missing packages', data: {} },
    { label: 'null payload', data: null },
    { label: 'non-array packages', data: { packages: {} } },
    { label: 'invalid package row', data: { packages: [null] } },
  ])('shows an explicit API error for $label instead of crashing', async ({ data }) => {
    vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(
      new Response(JSON.stringify({ data }), { status: 200 }),
    );
    const wrapper = mount(PackageVisualTierManagerPanel, {
      props: { authToken: 'test-token', locale: 'en' },
    });
    await flushPromises();

    expect(wrapper.get('[role="alert"]').text()).toContain('Invalid package list response');
    expect(wrapper.find('table').exists()).toBe(false);
    wrapper.unmount();
  });

  it('accepts a valid empty package list without displaying an API error', async () => {
    vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(
      new Response(JSON.stringify({ data: { packages: [] } }), { status: 200 }),
    );
    const wrapper = mount(PackageVisualTierManagerPanel, {
      props: { authToken: 'test-token', locale: 'en' },
    });
    await flushPromises();

    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
    expect(wrapper.text()).toContain('No packages available.');
    wrapper.unmount();
  });
});
