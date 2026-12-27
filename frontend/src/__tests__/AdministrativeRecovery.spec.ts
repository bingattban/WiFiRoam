import { createHash, webcrypto } from 'node:crypto';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vitest';
import AdministrativeRecoveryPanel from '../components/admin/AdministrativeRecoveryPanel.vue';
import AdministrativeRecoveryForm from '../components/identity/AdministrativeRecoveryForm.vue';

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
