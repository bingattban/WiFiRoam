import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { describe, expect, it } from 'vitest';
import App from '../App.vue';
import { createAppRouter } from '../router';
import { formatDecimalGb, formatDuration, formatMoney } from '../utils/formatters';

describe('Wi-Fi Roam Formatters & Multi-Portal UI (Phases 09.7, 20-21)', () => {
  it('formats decimal GB strictly with 1 GB = 1,000,000,000 bytes and Western digits (A19)', () => {
    expect(formatDecimalGb(1_000_000_000)).toBe('1.00 GB');
    expect(formatDecimalGb(10_000_000_000)).toBe('10.00 GB');
    expect(formatMoney('1250.5000', 'yer')).toBe('1,250.50 YER');
    expect(formatDuration(5400, 'ar')).toBe('1 ساعة 30 دقيقة');
    expect(formatDuration(5400, 'en')).toBe('1h 30m');
  });

  it('defaults to Arabic RTL Guest Portal without account registration and switches portals cleanly', async () => {
    const router = createAppRouter(true);
    await router.push('/guest');
    await router.isReady();

    const wrapper = mount(App, {
      global: {
        plugins: [createPinia(), router],
      },
    });
    expect(wrapper.find('[dir="rtl"]').exists()).toBe(true);
    expect(wrapper.text()).toContain('تجوال واي فاي');
    expect(wrapper.text()).toContain('الاستعلام المباشر عن الكرت الموحد');
    expect(wrapper.find('#guest-voucher-password').exists()).toBe(true);
    expect(wrapper.find('[data-portal="customer"]').exists()).toBe(true);
    await wrapper.find('button[data-portal="customer"]').trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.name).toBe('customer');
    expect(wrapper.find('[data-testid="portal-sign-in"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="customer-auth-tabs"]').exists()).toBe(true);
    await wrapper.find('[data-testid="customer-register-tab"]').trigger('click');
    expect(wrapper.find('[data-testid="customer-register-form"]').exists()).toBe(true);

    // Switch to Partner Portal
    await wrapper.find('button[data-portal="partner"]').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('بوابة شريك الشبكة والتسويات');

    // Switch to Admin Portal (Arabic RTL) — require sign-in before showing account controls
    await wrapper.find('button[data-portal="admin"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="identity-admin-card"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="portal-sign-in"]').exists()).toBe(true);
    expect(wrapper.find('[data-portal="agent"]').exists()).toBe(false);

    // Toggle to English LTR — verify bidirectional layout & bilingual identity controls
    await wrapper.find('[data-testid="locale-toggle"]').trigger('click');
    expect(wrapper.find('[dir="ltr"]').exists()).toBe(true);
    expect(wrapper.text()).toContain('Wi-Fi Roam');
    expect(wrapper.text()).toContain('Platform Admin & Finance Operations');
    expect(wrapper.text()).toContain('Sign in');
    await router.push('/agent');
    await flushPromises();
    expect(router.currentRoute.value.name).toBe('guest');
  });
});
