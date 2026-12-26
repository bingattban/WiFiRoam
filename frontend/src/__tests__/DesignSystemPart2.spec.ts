import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, describe, expect, it, vi } from 'vitest';
import App from '../App.vue';
import PortalNav from '../components/PortalNav.vue';
import UiTable from '../components/ui/UiTable.vue';
import { MESSAGES } from '../i18n/messages';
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
import PartnerPortal from '../views/PartnerPortal.vue';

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
