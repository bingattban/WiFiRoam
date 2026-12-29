import { flushPromises, mount, enableAutoUnmount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import PartnerReadSections from '../portals/partner/components/PartnerReadSections.vue';
import PartnerPortal from '../portals/partner/PartnerPortal.vue';
import FinanceSection from '../portals/admin/components/finance/FinanceSection.vue';
import { MESSAGES } from '../i18n/messages';
import PartnerServiceSections from '../portals/partner/components/PartnerServiceSections.vue';
import PartnerSupportReviewPanel from '../portals/admin/components/admin/PartnerSupportReviewPanel.vue';

// Additional isolation required when formerly separate files share a worker module.
enableAutoUnmount(afterEach);
afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
  vi.useRealTimers();
  localStorage.clear();
  sessionStorage.clear();
});

describe('StitchPartnerFinance', () => {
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
});

describe('StitchPartnerServices', () => {
  const profile = {
    account: { name: 'Test partner', email: 'partner@example.test', mfa_enabled: true },
    partners: [
      {
        id: 5,
        uuid: 'x',
        legal_name: 'Alpha',
        display_name_ar: 'ألفا',
        display_name_en: 'Alpha',
        default_currency: 'YER',
        status: 'ACTIVE',
      },
    ],
    memberships: [{ partner_id: 5, role: 'partner_owner' }],
  };
  const ticket = {
    id: 3,
    partner_id: 5,
    network_id: null,
    subject: 'Help',
    description: 'Please review',
    status: 'OPEN',
    response: null,
    revision: 1,
    created_at: '2026-12-24 12:00:00',
    reviewed_at_utc: null,
  };
  function json(data: unknown) {
    return Promise.resolve(new Response(JSON.stringify({ data }), { status: 200 }));
  }
  afterEach(() => vi.unstubAllGlobals());
  describe('partner service screens', () => {
    it('loads scoped profile, tariffs and notifications without any financial write', async () => {
      const fetcher = vi.fn((url: string) => {
        if (url.includes('/partner/profile')) return json(profile);
        if (url.includes('/partner/tariffs-and-commissions'))
          return json({
            partner_id: 5,
            as_of_utc: '2026-12-24',
            tariff_total: 1,
            commission_total: 0,
            tariffs: [
              {
                id: 2,
                partner_id: 5,
                package_name_en: 'Data plan',
                version_number: 1,
                pricing_basis: 'PER_GB',
                rate_per_gb: '3.4567',
                currency_code: 'YER',
                effective_from_utc: '2026-12-24 00:00:00',
                effective_to_utc: null,
              },
            ],
            commissions: [],
          });
        if (url.includes('/notifications'))
          return json({
            notifications: [
              {
                id: 1,
                title_en: 'Notice',
                body_en: 'Confirmed',
                category: 'SYSTEM',
                read_at_utc: null,
              },
            ],
            unread_count: 1,
            pagination: { total: 1, page: 1, per_page: 15, total_pages: 1 },
          });
        throw new Error('Unexpected endpoint');
      });
      vi.stubGlobal('fetch', fetcher);
      const wrapper = mount(PartnerServiceSections, {
        props: { token: 'test-token', locale: 'en', networks: [] },
      });
      await wrapper.get('[data-testid=partner-load-tariffs]').trigger('click');
      await flushPromises();
      expect(wrapper.text()).toContain('3.4567 YER/GB');
      expect(wrapper.text()).toContain('Alpha');
      await wrapper.get('[data-testid=partner-load-notifications]').trigger('click');
      await flushPromises();
      expect(wrapper.text()).toContain('Notice');
      expect(fetcher.mock.calls.map(([url]) => url)).toEqual([
        '/api/v1/partner/profile',
        expect.stringContaining('/api/v1/partner/tariffs-and-commissions?partner_id=5'),
        expect.stringContaining('/api/v1/notifications?'),
      ]);
      await wrapper.setProps({ token: undefined });
      expect(wrapper.text()).not.toContain('3.4567 YER/GB');
      expect(wrapper.text()).not.toContain('Confirmed');
    });

    it('retries an ambiguous ticket submission with identical idempotency key and data', async () => {
      let submissions = 0;
      const fetcher = vi.fn((url: string, init?: RequestInit) => {
        if (url.includes('/partner/profile')) return json(profile);
        if (url === '/api/v1/partner/support-tickets' && init?.method === 'POST') {
          submissions++;
          if (submissions === 1) return Promise.reject(new Error('network lost'));
          return json({ ticket });
        }
        if (url.includes('/partner/support-tickets'))
          return json({ tickets: submissions > 1 ? [ticket] : [], total: submissions > 1 ? 1 : 0 });
        throw new Error('Unexpected endpoint');
      });
      vi.stubGlobal('fetch', fetcher);
      const wrapper = mount(PartnerServiceSections, {
        props: { token: 'test-token', locale: 'en', networks: [] },
      });
      await wrapper.get('[data-testid=partner-load-support]').trigger('click');
      await flushPromises();
      await wrapper.get('[data-testid=support-subject]').setValue('Help');
      await wrapper.get('[data-testid=support-description]').setValue('Please review');
      await wrapper.get('#partner-support form').trigger('submit');
      await flushPromises();
      expect(wrapper.text()).toContain('Delivery not confirmed');
      expect(wrapper.get('[data-testid=support-subject]').attributes('disabled')).toBeDefined();
      await wrapper.get('#partner-support form').trigger('submit');
      await flushPromises();
      expect(wrapper.text()).toContain('Ticket recorded # 3');
      const posts = fetcher.mock.calls.filter(([, init]) => init?.method === 'POST');
      expect(posts).toHaveLength(2);
      expect(posts[0]?.[1]?.body).toEqual(posts[1]?.[1]?.body);
    });

    it('admin review uses revision and does not change the business state', async () => {
      const fetcher = vi.fn((url: string, init?: RequestInit) => {
        if (url === '/api/v1/admin/support-tickets/3' && init?.method === 'PATCH')
          return json({ ticket });
        if (url.includes('/admin/support-tickets')) return json({ tickets: [ticket], total: 1 });
        throw new Error('Unexpected endpoint');
      });
      vi.stubGlobal('fetch', fetcher);
      const wrapper = mount(PartnerSupportReviewPanel, {
        props: { token: 'admin-token', locale: 'en' },
      });
      await wrapper.get('button').trigger('click');
      await flushPromises();
      const details = wrapper.findAll('button').find((b) => b.text() === 'Details');
      await details?.trigger('click');
      await wrapper.get('textarea').setValue('Review response');
      await wrapper.get('form').trigger('submit');
      await flushPromises();
      const patch = fetcher.mock.calls.find(([, init]) => init?.method === 'PATCH');
      expect(patch?.[0]).toBe('/api/v1/admin/support-tickets/3');
      expect(JSON.parse(String(patch?.[1]?.body))).toEqual({
        revision: 1,
        status: 'IN_PROGRESS',
        response: 'Review response',
      });
      expect(wrapper.text()).toContain('Ticket review saved.');
    });
  });
});
