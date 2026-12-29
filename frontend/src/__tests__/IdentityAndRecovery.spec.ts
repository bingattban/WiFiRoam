import { createHash, webcrypto } from 'node:crypto';
import { flushPromises, mount, enableAutoUnmount } from '@vue/test-utils';
import { afterEach, expect, it, vi, describe } from 'vitest';
import AdministrativeRecoveryPanel from '../portals/admin/components/admin/AdministrativeRecoveryPanel.vue';
import AdministrativeRecoveryForm from '../features/identity/components/AdministrativeRecoveryForm.vue';
import IdentityReadinessPanel from '../features/identity/components/IdentityReadinessPanel.vue';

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

describe('AdministrativeRecovery', () => {
  const reference = '09ef6d89-65da-4d20-8bd5-1b490a4338e4';
  const reply = (data: unknown, status = 200) => new Response(JSON.stringify({ data }), { status });

  afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  it('keeps the claimant secret local until reset and submits the reviewed reference', async () => {
    vi.stubGlobal('crypto', webcrypto);
    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(reply({ accepted: true, reference }, 202))
      .mockResolvedValueOnce(reply({ password_reset: true, sessions_revoked: true }));
    const wrapper = mount(AdministrativeRecoveryForm, { props: { locale: 'en' } });
    await wrapper.get('#review-recovery-identifier').setValue('customer.test');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    await vi.waitFor(() =>
      expect(wrapper.find('#review-recovery-issued-secret').exists()).toBe(true),
    );
    const secret = wrapper.get('#review-recovery-issued-secret').text();
    expect(secret).toHaveLength(64);
    expect(JSON.parse(String(fetchMock.mock.calls[0]?.[1]?.body))).toEqual({
      identifier: 'customer.test',
      claim_digest: createHash('sha256').update(secret).digest('hex'),
    });
    expect(wrapper.get('#review-recovery-issued-reference').text()).toBe(reference);
    const resetButton = wrapper
      .findAll('button')
      .find((button) => button.text() === 'I have a reference and secret');
    expect(resetButton).toBeDefined();
    await resetButton!.trigger('click');
    await wrapper.get('#review-recovery-password').setValue('RecoveredPassword#2026');
    await wrapper.get('#review-recovery-confirm').setValue('RecoveredPassword#2026');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(JSON.parse(String(fetchMock.mock.calls[1]?.[1]?.body))).toEqual({
      reference,
      token: secret,
      new_password: 'RecoveredPassword#2026',
    });
    expect(wrapper.text()).toContain('Password changed and previous sessions revoked.');
    wrapper.unmount();
  });

  it('requires the administrator to load the exact review and submit reauthentication and evidence', async () => {
    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(
        reply({
          reference,
          user_id: 4,
          name: 'Customer',
          username: 'customer.test',
          status: 'PENDING',
          expires_at: '2026-12-29 00:00:00',
        }),
      )
      .mockResolvedValueOnce(reply({ status: 'APPROVED' }));
    const wrapper = mount(AdministrativeRecoveryPanel, {
      props: { authToken: 'test-admin-token', locale: 'en' },
    });
    await wrapper.get('#admin-recovery-reference').setValue(reference);
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(wrapper.text()).toContain('customer.test');
    await wrapper.get('#admin-recovery-evidence').setValue('CASE-2026-01');
    await wrapper.get('#admin-recovery-password').setValue('CurrentPassword#2026');
    await wrapper.get('#admin-recovery-mfa').setValue('123456');
    await wrapper.findAll('form')[1]!.trigger('submit');
    await flushPromises();
    expect(fetchMock.mock.calls[1]?.[0]).toBe('/api/v1/admin/recovery-reviews/' + reference);
    expect(JSON.parse(String(fetchMock.mock.calls[1]?.[1]?.body))).toEqual({
      decision: 'APPROVED',
      evidence_reference: 'CASE-2026-01',
      current_password: 'CurrentPassword#2026',
      totp_code: '123456',
    });
    expect(wrapper.text()).toContain('APPROVED');
    wrapper.unmount();
  });
});

describe('IdentityReadiness', () => {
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
});
