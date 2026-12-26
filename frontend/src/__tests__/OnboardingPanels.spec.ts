import { mount, flushPromises } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import OnboardingAdminPanel from '../components/onboarding/OnboardingAdminPanel.vue';
import OnboardingPublicPanel from '../components/onboarding/OnboardingPublicPanel.vue';
import PartnerChangeRequestsPanel from '../components/onboarding/PartnerChangeRequestsPanel.vue';

const response = (data: unknown) => ({ ok: true, json: async () => ({ data }) }) as Response;
afterEach(() => vi.unstubAllGlobals());
describe('onboarding panels', () => {
  it('does not load or offer an application until legal content is published', async () => {
    const fetchMock = vi.fn().mockResolvedValue(response({ version: null }));
    vi.stubGlobal('fetch', fetchMock);
    const wrapper = mount(OnboardingPublicPanel, { props: { locale: 'en' } });
    expect(fetchMock).not.toHaveBeenCalled();
    const legalButton = wrapper
      .findAll('button')
      .find((button) => button.text() === 'Read terms and privacy policy')!;
    await legalButton.trigger('click');
    await flushPromises();
    expect(fetchMock).toHaveBeenCalledWith('/api/v1/public/legal', expect.any(Object));
    expect(wrapper.text()).toContain('applications are unavailable');
    expect(wrapper.text()).not.toContain('Submit application');
    wrapper.unmount();
  });
  it('confirms a secret receipt via POST body, never a URL', async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValue(
        response({ status: 'PENDING_REVIEW', reference: 'd2a5a62e-a35e-4c75-a2ae-cf8c1b9142f3' }),
      );
    vi.stubGlobal('fetch', fetchMock);
    const wrapper = mount(OnboardingPublicPanel, { props: { locale: 'en' } });
    const inputs = wrapper.findAll('input');
    await inputs[1]!.setValue('d2a5a62e-a35e-4c75-a2ae-cf8c1b9142f3');
    await inputs[2]!.setValue('a'.repeat(64));
    await wrapper
      .findAll('button')
      .find((button) => button.text() === 'Confirm receipt')!
      .trigger('click');
    await flushPromises();
    expect(fetchMock).toHaveBeenCalledWith(
      '/api/v1/public/partner-applications/verify',
      expect.objectContaining({
        method: 'POST',
        body: JSON.stringify({
          reference: 'd2a5a62e-a35e-4c75-a2ae-cf8c1b9142f3',
          receipt_token: 'a'.repeat(64),
        }),
      }),
    );
    expect(wrapper.text()).toContain('Pending review');
    wrapper.unmount();
  });
  it('loads scoped partner choices and displays only their network choices', async () => {
    const fetchMock = vi.fn().mockResolvedValue(
      response({
        page: 1,
        last_page: 1,
        requests: [],
        partners: [
          { id: 10, display_name_ar: 'أ', display_name_en: 'A' },
          { id: 20, display_name_ar: 'ب', display_name_en: 'B' },
        ],
        networks: [
          { id: 101, partner_id: 10, name: 'Network A' },
          { id: 202, partner_id: 20, name: 'Network B' },
        ],
      }),
    );
    vi.stubGlobal('fetch', fetchMock);
    const w = mount(PartnerChangeRequestsPanel, { props: { locale: 'en', authToken: 'test' } });
    await w.get('button').trigger('click');
    await flushPromises();
    await w.findAll('select')[0]!.setValue('10');
    expect(w.findAll('select')[1]!.text()).toContain('Network A');
    expect(w.findAll('select')[1]!.text()).not.toContain('Network B');
    expect(fetchMock).toHaveBeenCalledWith(
      '/api/v1/partner/change-requests?page=1',
      expect.objectContaining({
        headers: expect.objectContaining({ Authorization: 'Bearer test' }),
      }),
    );
    w.unmount();
  });

  it('requires an owner reference for legal publication', async () => {
    const versions = {
      page: 1,
      last_page: 1,
      versions: [
        {
          id: 1,
          version: 'v1',
          terms_ar: 'test',
          terms_en: 'test',
          privacy_ar: 'test',
          privacy_en: 'test',
          published_at: null,
        },
      ],
    };
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(response(versions))
      .mockResolvedValueOnce(response({ id: 1 }))
      .mockResolvedValueOnce(response(versions));
    vi.stubGlobal('fetch', fetchMock);
    const w = mount(OnboardingAdminPanel, {
      props: { authToken: 'test', locale: 'en', canPublishLegal: true },
    });
    await w
      .findAll('button')
      .find((button) => button.text() === 'Terms and privacy')!
      .trigger('click');
    await flushPromises();
    await w
      .findAll('button')
      .find((button) => button.text() === 'Start publication')!
      .trigger('click');
    const confirm = w.findAll('button').find((button) => button.text() === 'Confirm publication')!;
    expect(confirm.attributes('disabled')).toBeDefined();
    await w.findAll('input').at(-1)!.setValue('OWNER-TEST-001');
    expect(confirm.attributes('disabled')).toBeUndefined();
    await confirm.trigger('click');
    await flushPromises();
    expect(fetchMock).toHaveBeenCalledWith(
      '/api/v1/admin/legal/1/publish',
      expect.objectContaining({
        method: 'POST',
        body: JSON.stringify({ confirm_publication: true, approval_reference: 'OWNER-TEST-001' }),
      }),
    );
    w.unmount();
  });
});
