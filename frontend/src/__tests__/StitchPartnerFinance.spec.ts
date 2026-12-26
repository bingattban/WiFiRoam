import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import PartnerReadSections from '../components/partner/PartnerReadSections.vue';
import PartnerPortal from '../views/PartnerPortal.vue';
import FinanceSection from '../components/finance/FinanceSection.vue';
import { MESSAGES } from '../i18n/messages';

const response = (data: unknown, status = 200) =>
  new Response(JSON.stringify({ data }), { status });
const net = {
  id: 71,
  partner_id: 7,
  code: 'N71',
  name: 'Authorized network',
  location_label: 'Aden',
  status: 'ACTIVE',
  coexistence_mode: 'COEXIST_LOCAL',
};
const router = {
  id: 91,
  partner_id: 7,
  network_id: 71,
  nas_identifier: 'private-nas-0123',
  routeros_generation: 'V7',
  vpn_transport_type: 'WIREGUARD',
  status: 'ACTIVE',
  availability_state: 'ONLINE',
  last_verified_contact_utc: '2026-12-23 11:00:00',
};

describe('Stitch partner and finance screen integrations', () => {
  afterEach(() => vi.restoreAllMocks());

  it('loads real scoped usage records and excludes unsupported or cross-network projections', async () => {
    let invalid = false;
    const mock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      expect(init?.headers).toMatchObject({ Authorization: 'Bearer partner-token' });
      const url = String(input);
      if (url.endsWith('/sessions')) {
        return response({
          sessions: [
            {
              id: 1,
              network_id: invalid ? 999 : 71,
              network_name: net.name,
              state: 'ACTIVE',
              last_accepted_octets: 1_000_000_000,
              last_accepted_seconds: 600,
              started_at_utc: '2026-12-23 11:00:00',
              last_interim_at_utc: null,
              voucher_uuid: 'sensitive-unrendered-id',
            },
          ],
        });
      }
      if (url.endsWith('/metrics')) {
        return response({
          metrics: {
            scope: 'ACCEPTED_USAGE_ONLY',
            total_accepted_bytes: 2_000_000_000,
            total_accepted_seconds: 1800,
            accepted_records_count: 4,
            by_network: [
              {
                network_id: 71,
                network_name: net.name,
                total_accepted_bytes: 2_000_000_000,
                total_accepted_seconds: 1800,
                accepted_records_count: 4,
              },
            ],
          },
        });
      }
      return response({
        entitlements: [
          {
            id: 15,
            network_id: 71,
            period_code: '2026-12',
            billable_bytes: 1_000_000_000,
            tariff_version_number: 1,
            gross_amount: '10.0000',
            platform_commission_amount: '2.0000',
            net_partner_amount: '8.0000',
            currency_code: 'YER',
            status: 'CONFIRMED',
          },
        ],
      });
    });
    const wrapper = mount(PartnerReadSections, {
      props: { token: 'partner-token', locale: 'en', networks: [net] },
    });
    expect(mock).not.toHaveBeenCalled();
    await wrapper.get('[data-testid="partner-load-sessions"]').trigger('click');
    await wrapper.get('[data-testid="partner-load-usage"]').trigger('click');
    await wrapper.get('[data-testid="partner-load-entitlements"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('#partner-sessions').text()).toContain('1.00 GB');
    expect(wrapper.get('#partner-usage').text()).toContain('2.00 GB');
    expect(wrapper.get('#partner-entitlements').text()).toContain('8.00 YER');
    expect(wrapper.text()).not.toContain('sensitive-unrendered-id');
    invalid = true;
    await wrapper.get('[data-testid="partner-load-sessions"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('#partner-sessions').text()).toContain('Unable to verify this data');
    expect(wrapper.get('#partner-sessions').text()).not.toContain('1.00 GB');
    await wrapper.setProps({ token: 'new-tenant' });
    expect(wrapper.get('#partner-entitlements').text()).not.toContain('8.00 YER');
  });

  it('renders scoped router details with masked identity and clears details on token change', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input);
      if (url.endsWith('/networks')) return response({ networks: [net] });
      if (url.endsWith('/routers'))
        return response({
          routers: [
            router,
            { ...router, id: 92, network_id: 999, nas_identifier: 'cross-tenantrouter' },
          ],
        });
      if (url.endsWith('/sessions/stats'))
        return response({
          active_sessions_count: 1,
          distinct_unified_vouchers_count: 1,
          verified_optional_account_customers_count: 0,
        });
      if (url.endsWith('/statements')) return response({ statements: [] });
      if (url.endsWith('/archives')) return response({ archives: [] });
      return response({ profiles: [] });
    });
    const wrapper = mount(PartnerPortal, {
      props: {
        messages: MESSAGES.ar.partner,
        common: MESSAGES.ar.common,
        authToken: 'partner-token',
      },
    });
    expect(wrapper.attributes('dir')).toBe('rtl');
    await wrapper.get('[data-testid="partner-sync-btn"]').trigger('click');
    await flushPromises();
    await wrapper.get('[data-testid="partner-network-detail-71"]').trigger('click');
    expect(wrapper.get('[data-testid="partner-network-detail"]').text()).toContain(net.name);
    await wrapper.get('[data-testid="partner-router-detail-91"]').trigger('click');
    const detail = wrapper.get('[data-testid="partner-router-detail"]');
    expect(detail.text()).toContain('WIREGUARD');
    expect(detail.text()).toContain('••••0123');
    expect(wrapper.text()).not.toContain('private-nas-0123');
    expect(wrapper.find('[data-testid="partner-router-detail-92"]').exists()).toBe(false);
    await wrapper.setProps({ authToken: 'different-tenant' });
    expect(wrapper.find('[data-testid="partner-router-detail"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="partner-network-detail"]').exists()).toBe(false);
  });

  it('keeps localized financial authorization denied without exposing actions', async () => {
    const wrapper = mount(FinanceSection, {
      props: { locale: 'ar', authToken: 'support-only', canAccessFinance: false },
    });
    expect(wrapper.text()).toContain('الوصول المالي مرفوض');
    expect(wrapper.find('[data-testid="finance-refresh-btn"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="finance-payment-form"]').exists()).toBe(false);
    await wrapper.setProps({ locale: 'en' });
    expect(wrapper.text()).toContain('Finance access denied');
    expect(wrapper.find('[data-testid="finance-refresh-btn"]').exists()).toBe(false);
  });
});
