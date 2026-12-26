import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import PartnerServiceSections from '../components/partner/PartnerServiceSections.vue';
import PartnerSupportReviewPanel from '../components/admin/PartnerSupportReviewPanel.vue';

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
