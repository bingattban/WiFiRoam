import { mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { describe, expect, it } from 'vitest';
import App from '../App.vue';
import { createAppRouter } from '../router';

describe('App.vue bilingual shell', () => {
  it('renders Arabic RTL by default and toggles to English LTR', async () => {
    const router = createAppRouter(true);
    await router.push('/guest');
    await router.isReady();

    const wrapper = mount(App, {
      global: {
        plugins: [createPinia(), router],
      },
    });

    expect(wrapper.text()).toContain('تجوال واي فاي');
    expect(wrapper.find('[dir="rtl"]').exists()).toBe(true);

    await wrapper.find('[data-testid="locale-toggle"]').trigger('click');

    expect(wrapper.text()).toContain('Wi-Fi Roam');
    expect(wrapper.find('[dir="ltr"]').exists()).toBe(true);
  });
});
