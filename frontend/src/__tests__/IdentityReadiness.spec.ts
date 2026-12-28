import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vitest';
import IdentityReadinessPanel from '../components/identity/IdentityReadinessPanel.vue';

afterEach(() => vi.restoreAllMocks());

it('submits the published terms and waits for the server readiness response', async () => {
  const initial = {
    enforced: true,
    email_required: false,
    terms_required: true,
    terms_version_id: 12,
  };
  const ready = { ...initial, terms_required: false };
  const reply = (data: unknown) => new Response(JSON.stringify({ data }));
  const fetchMock = vi
    .spyOn(globalThis, 'fetch')
    .mockResolvedValueOnce(
      reply({
        version: {
          id: 12,
          version: '2026-12',
          terms_ar: 'شروط',
          terms_en: 'Published terms',
          privacy_ar: 'خصوصية',
          privacy_en: 'Published privacy',
          published_at: '2026-12-28',
        },
      }),
    )
    .mockResolvedValueOnce(reply({ accepted: true }))
    .mockResolvedValueOnce(reply({ identity_readiness: ready }));
  const wrapper = mount(IdentityReadinessPanel, {
    props: { authToken: 'test-token', locale: 'en', readiness: initial },
  });
  await flushPromises();
  expect(wrapper.text()).toContain('Published terms');
  await wrapper.get('input[type="checkbox"]').setValue(true);
  const button = wrapper.findAll('button').find((item) => item.text() === 'Record acceptance');
  expect(button).toBeDefined();
  await button!.trigger('click');
  await flushPromises();
  expect(fetchMock.mock.calls[1]?.[0]).toBe('/api/v1/auth/legal/accept');
  expect(JSON.parse(String(fetchMock.mock.calls[1]?.[1]?.body))).toEqual({
    terms_version_id: 12,
    accepted_terms: true,
  });
  expect(fetchMock.mock.calls[2]?.[0]).toBe('/api/v1/auth/me');
  expect(wrapper.emitted('update')).toEqual([[ready]]);
  wrapper.unmount();
});
