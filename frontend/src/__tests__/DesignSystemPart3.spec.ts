import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, ref } from 'vue';
import App from '../App.vue';
import PortalNav from '../components/PortalNav.vue';
import { UiDialog, UiInput } from '../components/ui';
import { MESSAGES } from '../i18n/messages';
import { createAppRouter } from '../router';
import AdminOperationsPortal from '../views/AdminOperationsPortal.vue';
import AgentPortal from '../views/AgentPortal.vue';

describe('Phase 20 Part 03 (Steps 20.7–20.8)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
    document.body.innerHTML = '';
  });

  it('20.7: provides skip-to-main-content link, aria-current, Escape mobile nav close, and accessible form error bindings', async () => {
    const router = createAppRouter(true);
    await router.push('/guest');
    await router.isReady();

    const app = mount(App, {
      global: {
        plugins: [createPinia(), router],
      },
    });

    const skipLink = app.find('[data-testid="skip-to-content"]');
    expect(skipLink.exists()).toBe(true);
    expect(skipLink.attributes('href')).toBe('#main-content');
    expect(app.find('main#main-content').exists()).toBe(true);

    const nav = mount(PortalNav, {
      props: {
        activePortal: 'partner',
        portals: MESSAGES.ar.portals,
        openMenuLabel: MESSAGES.ar.common.openMenu,
        closeMenuLabel: MESSAGES.ar.common.closeMenu,
      },
    });

    expect(nav.find('[data-portal="partner"]').attributes('aria-current')).toBe('page');
    expect(nav.find('[data-portal="guest"]').attributes('aria-current')).toBeUndefined();

    await nav.find('[data-testid="mobile-nav-toggle"]').trigger('click');
    expect(nav.find('[data-testid="mobile-nav-drawer"]').exists()).toBe(true);
    await nav.find('nav').trigger('keydown', { key: 'Escape' });
    expect(nav.find('[data-testid="mobile-nav-drawer"]').exists()).toBe(false);

    const input = mount(UiInput, {
      props: {
        id: 'voucher-field',
        modelValue: '',
        label: 'رمز الكرت',
        error: 'رمز الكرت مطلوب',
      },
    });

    const inputEl = input.find('input');
    expect(inputEl.attributes('aria-invalid')).toBe('true');
    expect(inputEl.attributes('aria-describedby')).toBe('voucher-field-error');
    expect(input.find('#voucher-field-error').attributes('role')).toBe('alert');
  });

  it('20.7: manages focus into UiDialog on open and restores focus to trigger on Escape close', async () => {
    const Host = defineComponent({
      components: { UiDialog },
      setup() {
        const open = ref(false);
        return { open };
      },
      template: `
        <div>
          <button id="open-trigger" type="button" @click="open = true">Open</button>
          <UiDialog :open="open" title="Confirm Settlement" description="Irreversible action" @close="open = false">
            <button id="inside-action" type="button">Proceed</button>
          </UiDialog>
        </div>
      `,
    });

    const wrapper = mount(Host, { attachTo: document.body });
    const trigger = wrapper.find('#open-trigger').element as HTMLButtonElement;
    trigger.focus();
    expect(document.activeElement).toBe(trigger);

    await wrapper.find('#open-trigger').trigger('click');
    await flushPromises();
    expect(wrapper.find('[role="dialog"]').exists()).toBe(true);
    expect(wrapper.find('[role="dialog"]').element.contains(document.activeElement)).toBe(true);

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    await flushPromises();
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    expect(document.activeElement).toBe(trigger);

    wrapper.unmount();
  });

  it('20.8: consolidates AdminOperationsPortal and AgentPortal onto shared UI components without losing input on error', async () => {
    let accountSubmissions = 0;
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      if (String(input).includes('/admin/users') && init?.method === 'POST') {
        accountSubmissions += 1;
        if (accountSubmissions === 1) {
          return new Response(JSON.stringify({ message: 'Forbidden' }), { status: 403 });
        }
        return new Response(
          JSON.stringify({
            data: {
              id: 77,
              name: 'Tariq Admin',
              email: 'tariq@wifiroam.test',
              status: 'ACTIVE',
              roles: ['finance_admin'],
            },
          }),
          { status: 201, headers: { 'Content-Type': 'application/json' } },
        );
      }
      if (String(input).includes('/admin/partner-registrations')) {
        return new Response(JSON.stringify({ data: { registrations: [] } }), { status: 200 });
      }
      return new Response(JSON.stringify({ message: 'Unavailable' }), { status: 503 });
    });

    const admin = mount(AdminOperationsPortal, {
      props: {
        messages: MESSAGES.ar.admin,
        common: MESSAGES.ar.common,
        authToken: 'super-admin-token',
      },
    });

    await admin.find('#admin-account-name').setValue('Tariq Admin');
    await admin.find('#admin-account-email').setValue('tariq@wifiroam.test');
    await admin.find('#admin-account-password').setValue('StrongPass123!');

    // First submit fails -> inputs MUST remain preserved and error alert shown
    await admin.find('[data-testid="identity-admin-card"] form').trigger('submit');
    await flushPromises();
    expect((admin.find('#admin-account-name').element as HTMLInputElement).value).toBe(
      'Tariq Admin',
    );
    expect(admin.find('[data-testid="identity-admin-card"] [role="alert"]').text()).toContain(
      MESSAGES.ar.admin.accountActionError,
    );

    // Second submit succeeds -> account appears in shared UiTable and success status shown
    await admin.find('[data-testid="identity-admin-card"] form').trigger('submit');
    await flushPromises();
    expect(
      fetchMock.mock.calls.filter(
        ([url, init]) => String(url).includes('/admin/users') && init?.method === 'POST',
      ),
    ).toHaveLength(2);
    expect(
      admin.find('[data-testid="identity-admin-card"] [data-responsive-table="true"]').text(),
    ).toContain('Tariq Admin');
    expect(admin.find('[data-testid="identity-admin-card"] [role="status"]').text()).toContain(
      MESSAGES.ar.admin.accountCreatedSuccess,
    );

    // AgentPortal uses shared UiAlert and displays all three credential modes
    const agent = mount(AgentPortal, {
      props: {
        messages: MESSAGES.ar.agent,
      },
    });
    expect(agent.find('[role="status"]').text()).toContain(MESSAGES.ar.agent.posHint);
    expect(agent.text()).toContain(MESSAGES.ar.agent.modeCodeOnly);
    expect(agent.text()).toContain(MESSAGES.ar.agent.modeEqual);
    expect(agent.text()).toContain(MESSAGES.ar.agent.modeDistinct);
  });
});
