import { readFileSync, statSync } from 'node:fs';
import { flushPromises, mount, enableAutoUnmount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  UiAlert,
  UiConfirmDialog,
  UiPagination,
  UiSelect,
  UiStatePanel,
  UiTable,
  UiDialog,
  UiInput,
} from '../components/ui';
import { BRAND_IDENTITY, COLOR_TOKENS, TYPOGRAPHY_TOKENS } from '../design/tokens';
import { MESSAGES } from '../i18n/messages';
import GuestVoucherPortal from '../portals/guest/GuestVoucherPortal.vue';
import { createPinia, setActivePinia } from 'pinia';
import App from '../App.vue';
import PortalNav from '../components/PortalNav.vue';
import DirectUiTable from '../components/ui/UiTable.vue';
import { createAppRouter } from '../router';
import { useSessionStore } from '../stores/sessionStore';
import {
  formatDateTime,
  formatDecimalGb,
  formatMoney,
  formatNumber,
  formatPercent,
  formatStatementForPrintReport,
} from '../utils/formatters';
import PartnerPortal from '../portals/partner/PartnerPortal.vue';
import { defineComponent, ref } from 'vue';
import AdminOperationsPortal from '../portals/admin/AdminOperationsPortal.vue';
import AgentPortal from '../portals/agent-disabled/AgentPortal.vue';

// Additional isolation required when formerly separate files share a worker module.
enableAutoUnmount(afterEach);
afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
  vi.useRealTimers();
  setActivePinia(undefined);
  localStorage.clear();
  sessionStorage.clear();
});

describe('DesignSystemPart1', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  describe('Phase 20.1 — Visual Identity & Design Tokens', () => {
    it('defines unified Wi-Fi Roam bilingual identity with Western digits and no obsolete project names', () => {
      expect(BRAND_IDENTITY.slug).toBe('wifi-roam');
      expect(BRAND_IDENTITY.nameEn).toBe('Wi-Fi Roam');
      expect(BRAND_IDENTITY.nameAr).toBe('تجوال واي فاي');
      expect(BRAND_IDENTITY.digitSystem).toBe('western-0-9');
      expect(COLOR_TOKENS.brandPrimary).toBe('#0f766e');
      expect(TYPOGRAPHY_TOKENS.numericVariant).toBe('tabular-nums');

      const serializedMessages = JSON.stringify(MESSAGES).toLowerCase();
      expect(serializedMessages).not.toContain('radiusdesk');
      expect(serializedMessages).not.toContain('hadramout');
    });
  });

  describe('Phase 20.2 — Consolidated Reusable UI Components', () => {
    it('renders UiTable rows, loading, empty state, and UiPagination with Western digits', async () => {
      const columns = [
        { key: 'name', label: 'Network' },
        { key: 'bytes', label: 'Bytes', numeric: true },
      ];
      const rows = [
        { id: 1, name: 'Mukalla-1', bytes: '5.00 GB' },
        { id: 2, name: 'Ghayl-1', bytes: '2.50 GB' },
      ];

      const table = mount(UiTable, {
        props: { columns, rows, rowKey: 'id' },
      });
      expect(table.text()).toContain('Mukalla-1');
      expect(table.text()).toContain('5.00 GB');

      const emptyTable = mount(UiTable, {
        props: { columns, rows: [], rowKey: 'id', emptyTitle: 'No items yet' },
      });
      expect(emptyTable.text()).toContain('No items yet');

      const pager = mount(UiPagination, {
        props: { page: 1, pageSize: 2, totalItems: 5 },
      });
      expect(pager.text()).toContain('Page 1 of 3 (5)');
      await pager.get('[data-testid="pagination-next"]').trigger('click');
      expect(pager.emitted('update:page')).toEqual([[2]]);

      const select = mount(UiSelect, {
        props: {
          id: 'status-sel',
          label: 'Status',
          modelValue: '',
          placeholder: 'All',
          options: [{ value: 'ACTIVE', label: 'Active' }],
        },
      });
      await select.get('select').setValue('ACTIVE');
      expect(select.emitted('update:modelValue')).toEqual([['ACTIVE']]);
    });
  });

  describe('Phase 20.3 — Common UI States, Input Preservation, and Confirmation Dialog', () => {
    it('exercises delayed loading, failed response preserving input, empty, and confirmed success on GuestVoucherPortal', async () => {
      let resolveDelayed!: (value: Response) => void;
      const delayedPromise = new Promise<Response>((resolve) => {
        resolveDelayed = resolve;
      });

      const fetchMock = vi
        .spyOn(globalThis, 'fetch')
        // 1st call: delayed loading -> then network failure
        .mockImplementationOnce(() => delayedPromise)
        // 2nd call: not found (empty)
        .mockResolvedValueOnce(
          new Response(JSON.stringify({ data: { found: false } }), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
          }),
        )
        // 3rd call: confirmed backend success
        .mockResolvedValueOnce(
          new Response(
            JSON.stringify({
              data: {
                found: true,
                status: 'ACTIVE',
                remaining_bytes: 5_000_000_000,
                remaining_seconds: 3600,
                credential_mode: 'CODE_ONLY',
                expires_at_utc: null,
              },
            }),
            { status: 200, headers: { 'Content-Type': 'application/json' } },
          ),
        );

      const wrapper = mount(GuestVoucherPortal, {
        props: { locale: 'en', messages: MESSAGES.en.guest },
      });

      await wrapper.get('#guest-voucher-code').setValue('WR-2026-9999');
      await wrapper.get('form').trigger('submit');

      // Delayed loading state is active; no false success displayed
      expect(
        wrapper
          .findAll('[role="status"]')
          .map((n) => n.text())
          .join(' '),
      ).toContain(MESSAGES.en.guest.checking);
      expect(wrapper.text()).not.toContain('5.00 GB');

      // Resolve with 500 error -> error alert shown AND input value is preserved!
      resolveDelayed(new Response('Server Error', { status: 500 }));
      await flushPromises();
      expect(wrapper.find('[role="alert"]').text()).toContain(MESSAGES.en.guest.errorGeneric);
      expect((wrapper.get('#guest-voucher-code').element as HTMLInputElement).value).toBe(
        'WR-2026-9999',
      );

      // Retry -> empty (not found) state
      await wrapper.get('form').trigger('submit');
      await flushPromises();
      expect(wrapper.text()).toContain(MESSAGES.en.guest.errorGeneric);

      // Retry -> actual confirmed backend success
      await wrapper.get('form').trigger('submit');
      await flushPromises();
      expect(fetchMock).toHaveBeenCalledTimes(3);
      expect(wrapper.text()).toContain('5.00 GB');
      expect(wrapper.text()).toContain('ACTIVE');
    });

    it('renders accessible UiAlert, UiStatePanel, and UiConfirmDialog for sensitive actions', async () => {
      const alert = mount(UiAlert, {
        props: { tone: 'danger', title: 'Error', message: 'Transfer blocked' },
      });
      expect(alert.attributes('role')).toBe('alert');

      const panel = mount(UiStatePanel, {
        props: { state: 'error', title: 'Failed to load', actionLabel: 'Retry' },
      });
      await panel.get('button').trigger('click');
      expect(panel.emitted('action')).toHaveLength(1);

      const dialog = mount(UiConfirmDialog, {
        props: {
          open: true,
          title: 'Archive Statement',
          message: 'This action creates an immutable archive.',
          confirmLabel: 'Confirm Archive',
          cancelLabel: 'Cancel',
          tone: 'danger',
        },
      });
      expect(dialog.find('[role="dialog"]').exists()).toBe(true);
      await dialog.findAll('button')[2].trigger('click');
      expect(dialog.emitted('confirm')).toHaveLength(1);
    });
  });
});

describe('DesignSystemPart2', () => {
  const UiTable = DirectUiTable;
  const ARABIC_INDIC_REGEX = /[\u0660-\u0669\u06F0-\u06F9]/;

  describe('Phase 20 Part 02 (Steps 20.4–20.6)', () => {
    afterEach(() => {
      vi.restoreAllMocks();
    });

    it('20.4: enforces Western digits (0-9) and identical authoritative figures in Arabic and English including print reports', () => {
      const sample = Object.freeze({
        statementId: 'STMT-2026-12',
        periodLabel: '2026-12',
        currency: 'YER',
        netPayable: '125450.75',
        heldAmount: '4500.00',
        totalBytes: 42_500_000_000,
        generatedAt: '2026-12-19T14:30:00Z',
      });

      const arReport = formatStatementForPrintReport(sample, 'ar');
      const enReport = formatStatementForPrintReport(sample, 'en');

      expect(arReport.dir).toBe('rtl');
      expect(enReport.dir).toBe('ltr');
      expect(arReport.formattedNetPayable).toBe('125,450.75 YER');
      expect(enReport.formattedNetPayable).toBe(arReport.formattedNetPayable);
      expect(arReport.formattedHeldAmount).toBe('4,500.00 YER');
      expect(enReport.formattedHeldAmount).toBe(arReport.formattedHeldAmount);
      expect(arReport.formattedTotalGb).toBe('42.50 GB');
      expect(enReport.formattedTotalGb).toBe(arReport.formattedTotalGb);

      for (const formatted of [
        arReport.formattedNetPayable,
        arReport.formattedHeldAmount,
        arReport.formattedTotalGb,
        arReport.formattedGeneratedAt,
        enReport.formattedGeneratedAt,
        formatMoney(98765.4321, 'SAR'),
        formatDecimalGb(5_000_000_000),
        formatNumber(123456),
        formatPercent(87.5),
        formatDateTime('2026-12-19T14:30:00Z', 'ar'),
      ]) {
        expect(ARABIC_INDIC_REGEX.test(formatted)).toBe(false);
      }
    });

    it('20.5: supports responsive mobile navigation drawer and mobile table column priority', async () => {
      const nav = mount(PortalNav, {
        props: {
          activePortal: 'guest',
          portals: MESSAGES.ar.portals,
          openMenuLabel: MESSAGES.ar.common.openMenu,
          closeMenuLabel: MESSAGES.ar.common.closeMenu,
        },
      });

      expect(nav.find('[data-testid="mobile-nav-drawer"]').exists()).toBe(false);
      await nav.find('[data-testid="mobile-nav-toggle"]').trigger('click');
      expect(nav.find('[data-testid="mobile-nav-drawer"]').exists()).toBe(true);

      await nav.find('[data-testid="mobile-nav-drawer"] [data-portal="partner"]').trigger('click');
      expect(nav.emitted('select')?.[0]).toEqual(['partner']);
      expect(nav.find('[data-testid="mobile-nav-drawer"]').exists()).toBe(false);

      const table = mount(UiTable, {
        props: {
          columns: [
            { key: 'name', label: 'الشبكة' },
            { key: 'code', label: 'الرمز', numeric: true, hideOnMobile: true },
            { key: 'status', label: 'الحالة', align: 'end' },
          ],
          rows: [{ id: '1', name: 'شبكة الغيل', code: 'GH-01', status: 'ACTIVE' }],
          rowKey: 'id',
        },
      });

      const headers = table.findAll('th');
      expect(headers[0].classes()).not.toContain('hidden');
      expect(headers[1].classes()).toContain('hidden');
      expect(headers[1].classes()).toContain('sm:table-cell');
    });

    it('20.6: navigates portal routes via Vue Router and purges cached partner data in Pinia on logout/switch', async () => {
      const pinia = createPinia();
      setActivePinia(pinia);
      const store = useSessionStore();

      // Ensure store never caches a competing voucher quota balance
      expect('voucherQuota' in store).toBe(false);
      expect('remainingBytes' in store).toBe(false);

      store.setPartnerInventory(
        'partner-a',
        [
          {
            id: 101,
            partner_id: 1,
            name: 'Partner A Net',
            code: 'PA-01',
            location_label: 'Mukalla',
            coexistence_mode: 'COEXIST_LOCAL',
            status: 'ACTIVE',
          },
        ],
        [
          {
            id: 201,
            partner_id: 1,
            network_id: 101,
            nas_identifier: 'nas-a',
            routeros_generation: 'v7',
            vpn_transport_type: 'wireguard',
            status: 'ACTIVE',
            availability_state: 'ONLINE',
            last_verified_contact_utc: null,
          },
        ],
      );
      expect(store.partnerNetworks).toHaveLength(1);

      // Switching account must purge Partner A's cached records immediately
      store.switchAccount('partner-b', 'token-b');
      expect(store.activePartnerId).toBe('partner-b');
      expect(store.partnerNetworks).toHaveLength(0);
      expect(store.partnerRouters).toHaveLength(0);

      // Logout must also clear auth token and cached inventory
      store.setPartnerInventory(
        'partner-b',
        [
          {
            id: 102,
            partner_id: 2,
            name: 'Partner B Net',
            code: 'PB-01',
            location_label: 'Ghayl',
            coexistence_mode: 'COEXIST_LOCAL',
            status: 'ACTIVE',
          },
        ],
        [],
      );
      store.logout();
      expect(store.authToken).toBeNull();
      expect(store.activePartnerId).toBeNull();
      expect(store.partnerNetworks).toHaveLength(0);

      // Vue Router navigation across portals
      const router = createAppRouter(true);
      await router.push('/guest');
      await router.isReady();

      const app = mount(App, {
        global: {
          plugins: [pinia, router],
        },
      });

      expect(router.currentRoute.value.name).toBe('guest');
      await app.find('[data-portal="partner"]').trigger('click');
      await flushPromises();
      expect(router.currentRoute.value.name).toBe('partner');
      expect(app.text()).toContain(MESSAGES.ar.partner.title);

      await app.find('[data-portal="admin"]').trigger('click');
      await flushPromises();
      expect(router.currentRoute.value.name).toBe('admin');
      expect(app.text()).toContain(MESSAGES.ar.admin.title);
    });

    it('20.6: updates UsageBreakdownChart dynamically when PartnerPortal filters change', async () => {
      const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
        const url = String(input);
        if (url.includes('/partner/networks')) {
          return new Response(
            JSON.stringify({
              data: {
                networks: [
                  {
                    id: 1,
                    partner_id: 1,
                    name: 'Net 1',
                    code: 'N01',
                    location_label: 'A',
                    coexistence_mode: 'COEXIST_LOCAL',
                    status: 'ACTIVE',
                  },
                  {
                    id: 2,
                    partner_id: 1,
                    name: 'Net 2',
                    code: 'N02',
                    location_label: 'B',
                    coexistence_mode: 'COEXIST_LOCAL',
                    status: 'ACTIVE',
                  },
                  {
                    id: 3,
                    partner_id: 1,
                    name: 'Net 3',
                    code: 'N03',
                    location_label: 'C',
                    coexistence_mode: 'COEXIST_LOCAL',
                    status: 'SUSPENDED',
                  },
                ],
              },
            }),
            { status: 200, headers: { 'Content-Type': 'application/json' } },
          );
        }
        return new Response(
          JSON.stringify({
            data: {
              routers: [
                {
                  id: 11,
                  partner_id: 1,
                  network_id: 1,
                  nas_identifier: 'mk-1',
                  routeros_generation: 'v7',
                  vpn_transport_type: 'wireguard',
                  status: 'ACTIVE',
                  availability_state: 'ONLINE',
                  last_verified_contact_utc: null,
                },
              ],
            },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } },
        );
      });

      const wrapper = mount(PartnerPortal, {
        props: {
          messages: MESSAGES.ar.partner,
          common: MESSAGES.ar.common,
          authToken: 'live-partner-token',
        },
      });

      await wrapper.find('button').trigger('click');
      await flushPromises();
      expect(fetchMock).toHaveBeenCalled();

      const chart = wrapper.find('[data-testid="usage-breakdown-chart"]');
      expect(chart.exists()).toBe(true);
      let counts = chart.findAll('dd').map((el) => el.text().trim());
      expect(counts).toEqual(['2', '1', '1', '0', '0']);

      // Filter to SUSPENDED -> Active networks count becomes 0, Suspended stays 1
      await wrapper.find('#partner-network-status-filter').setValue('SUSPENDED');
      counts = chart.findAll('dd').map((el) => el.text().trim());
      expect(counts).toEqual(['0', '1', '1', '0', '0']);
    });
  });
});

describe('DesignSystemPart3', () => {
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
      const fetchMock = vi
        .spyOn(globalThis, 'fetch')
        .mockResolvedValueOnce(
          new Response(JSON.stringify({ message: 'Forbidden' }), { status: 403 }),
        )
        .mockResolvedValueOnce(
          new Response(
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
          ),
        );

      const admin = mount(AdminOperationsPortal, {
        props: {
          messages: MESSAGES.ar.admin,
          common: MESSAGES.ar.common,
          authToken: 'super-admin-token',
        },
      });

      await admin.find('#admin-account-name').setValue('Tariq Admin');
      await admin.find('#admin-account-username').setValue('tariq.admin');
      await admin.find('#admin-account-email').setValue('tariq@wifiroam.test');
      await admin.find('#admin-account-password').setValue('StrongPass123!');

      // First submit fails -> inputs MUST remain preserved and error alert shown
      await admin.find('[data-testid="identity-admin-card"] form').trigger('submit');
      await flushPromises();
      expect((admin.find('#admin-account-name').element as HTMLInputElement).value).toBe(
        'Tariq Admin',
      );
      expect(admin.find('[role="alert"]').text()).toContain(MESSAGES.ar.admin.accountActionError);

      // Second submit succeeds -> account appears in shared UiTable and success status shown
      await admin.find('[data-testid="identity-admin-card"] form').trigger('submit');
      await flushPromises();
      expect(fetchMock).toHaveBeenCalledTimes(2);
      expect(fetchMock).toHaveBeenLastCalledWith(
        '/api/v1/admin/users',
        expect.objectContaining({ body: expect.stringContaining('"username":"tariq.admin"') }),
      );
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
});

describe('Self-hosted typography', () => {
  it('uses the supplied local Cairo and Tajawal families, weights and licenses without CDN dependencies', () => {
    expect(TYPOGRAPHY_TOKENS.fontSans).toContain("'Cairo'");
    expect(TYPOGRAPHY_TOKENS.fontHeading).toContain("'Tajawal'");
    const css = readFileSync('src/styles/fonts.css', 'utf8');
    const tokens = readFileSync('src/styles/tokens.css', 'utf8');
    const style = readFileSync('src/style.css', 'utf8');
    expect(css).not.toMatch(/https?:\/\//);
    expect(css).toContain('font-weight: 200 1000');
    expect(css.match(/font-display: swap/g)).toHaveLength(8);
    const paths = [...css.matchAll(/url\('\/assets\/fonts\/([^']+)'\)/g)].map((match) => match[1]);
    expect(new Set(paths).size).toBe(8);
    for (const path of paths) {
      expect(statSync(`public/assets/fonts/${path}`).size).toBeGreaterThan(0);
    }
    for (const family of ['cairo', 'tajawal']) {
      expect(readFileSync(`public/assets/fonts/${family}/OFL.txt`, 'utf8')).toContain(
        'SIL OPEN FONT LICENSE',
      );
    }
    expect(tokens).toContain('--wr-font-heading:');
    expect(style).toContain("@import './styles/fonts.css'");
    expect(style).toContain('font-family: var(--wr-font-sans)');
    expect(style).toContain('font-family: var(--wr-font-heading)');
  });
});
