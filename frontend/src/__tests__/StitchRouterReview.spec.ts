import { afterEach, describe, expect, it, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import RouterReviewPanel from '../portals/admin/components/admin/RouterReviewPanel.vue';
import PublicPackageCatalog from '../features/onboarding/components/PublicPackageCatalog.vue';

const json = (data: object) =>
  Promise.resolve(new Response(JSON.stringify({ data }), { status: 200 }));
afterEach(() => vi.unstubAllGlobals());

describe('Router review and public catalog', () => {
  it('loads desired revisions and separate recorded evidence from real API contract', async () => {
    const fetcher = vi.fn((url: string, init?: RequestInit) => {
      if (url === '/api/v1/admin/routers')
        return json({ routers: [{ id: 19, nas_identifier: 'NAS-A' }] });
      if (url.endsWith('/configuration-revisions')) {
        expect(init?.method).toBe('POST');
        return json({ version: 1, created: true });
      }
      if (url.endsWith('/configuration-review'))
        return json({
          desired: { nas_identifier: 'NAS-A' },
          revision_state: 'NOT_CAPTURED',
          revisions: [],
          reviews: [],
          evidence: {
            contact: { availability_state: 'UNKNOWN', last_verified_contact_utc: null },
            hotspot_profiles: [],
          },
        });
      throw Error('Unexpected API request');
    });
    vi.stubGlobal('fetch', fetcher);
    const wrapper = mount(RouterReviewPanel, { props: { authToken: 'admin-token', locale: 'en' } });
    await flushPromises();
    await wrapper.get('#router-review-device').setValue('19');
    await flushPromises();
    expect(wrapper.text()).toContain('UNKNOWN');
    expect(wrapper.text()).toContain('NOT_CAPTURED');
    const button = wrapper.findAll('button').find((b) => b.text() === 'Capture revision');
    expect(button).toBeTruthy();
    await button!.trigger('click');
    await flushPromises();
    expect(fetcher.mock.calls.some(([url]) => url.endsWith('/configuration-revisions'))).toBe(true);
    expect(wrapper.text()).toContain('Desired configuration snapshot recorded.');
    expect(wrapper.text()).not.toContain('Recovery completed');
  });

  it('uses approved package directory, with no purchase action', async () => {
    const fetcher = vi.fn(() =>
      json({
        packages: [
          {
            code: 'DATA-1',
            name_en: 'Approved data',
            name_ar: 'باقة',
            version_number: 1,
            list_price: '500.1234',
            currency_code: 'YER',
            data_limit_bytes: 1000,
            time_limit_seconds: null,
            validity_duration_seconds: 3600,
          },
        ],
        page: 1,
        last_page: 1,
        purchase_enabled: false,
      }),
    );
    vi.stubGlobal('fetch', fetcher);
    const wrapper = mount(PublicPackageCatalog, { props: { locale: 'en' } });
    await wrapper.get('button').trigger('click');
    await flushPromises();
    expect(fetcher).toHaveBeenCalledWith('/api/v1/public/packages?page=1', expect.anything());
    expect(wrapper.text()).toContain('Approved data');
    expect(wrapper.text()).toContain('500.1234 YER');
    expect(wrapper.findAll('button')).toHaveLength(1);
  });
});
