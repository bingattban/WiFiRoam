import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { MESSAGES } from '../i18n/messages';
import { useSessionStore } from '../stores/sessionStore';
import GuestVoucherPortal from '../views/GuestVoucherPortal.vue';
import PortalSignIn from '../views/PortalSignIn.vue';
import PublicWebsiteView from '../views/PublicWebsiteView.vue';

const reply = (data: unknown, status = 200) => new Response(JSON.stringify({ data }), { status });
function byText(wrapper: ReturnType<typeof mount>, text: string) {
  const button = wrapper.findAll('button').find((item) => item.text() === text);
  if (!button) throw new Error('Missing button: ' + text);
  return button;
}

describe('Stitch live public views', () => {
  afterEach(() => vi.restoreAllMocks());

  it('uses the public directory API, hides stale results on failure, and has a clear action', async () => {
    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(
        reply({
          release_scope: 'APPROVED_ACTIVE_NETWORKS_ONLY',
          networks_count: 1,
          networks: [
            {
              network_name: 'Public network',
              network_code: 'N-1',
              location_label: 'Public location',
              partner_name_ar: 'الشريك',
              partner_name_en: 'Partner',
            },
          ],
        }),
      )
      .mockResolvedValueOnce(reply({}, 503));
    const wrapper = mount(PublicWebsiteView, { props: { locale: 'en' } });
    await wrapper.get('#public-discovery-search-input').setValue('N-1');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(fetchMock).toHaveBeenCalledWith(
      '/api/v1/public/discovery?search=N-1',
      expect.objectContaining({ method: 'GET' }),
    );
    expect(wrapper.get('[data-testid="public-discovery-results"]').text()).toContain(
      'Public network',
    );
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(wrapper.find('[data-testid="public-discovery-results"]').exists()).toBe(false);
    expect(wrapper.get('[role="alert"]').text()).toContain(MESSAGES.en.services.requestFailed);
    await byText(wrapper, 'Clear').trigger('click');
    expect((wrapper.get('#public-discovery-search-input').element as HTMLInputElement).value).toBe(
      '',
    );
    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
    const images = wrapper.findAll('img');
    expect(images.length).toBeGreaterThan(0);
    for (const img of images) {
      expect(img.attributes('src')).toMatch(/^\/assets\/branding\//);
    }
  });

  it('does not interpret an absent balance as zero and clears old results on input change', async () => {
    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValue(reply({ found: true, status: 'ACTIVE', credential_mode: 'CODE_ONLY' }));
    const wrapper = mount(GuestVoucherPortal, {
      props: { locale: 'en', messages: MESSAGES.en.guest },
    });
    await wrapper.get('#guest-voucher-code').setValue('WR-1234');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(wrapper.get('[data-testid="guest-voucher-result"]').text()).not.toContain('0.00 GB');
    await wrapper.get('#guest-voucher-code').setValue('WR-5678');
    expect(wrapper.find('[data-testid="guest-voucher-result"]').exists()).toBe(false);
    await byText(wrapper, 'Clear').trigger('click');
    expect((wrapper.get('#guest-voucher-code').element as HTMLInputElement).value).toBe('');
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it('uses neutral recovery and confirms reset only after the authorized API response', async () => {
    const pinia = createPinia();
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (url, init) => {
      if (String(url).endsWith('/recovery/request')) {
        expect(JSON.parse(String(init?.body))).toEqual({ email: 'owner@example.test' });
        return reply({ accepted: true, ttl_minutes: 60 }, 202);
      }
      if (String(url).endsWith('/recovery/reset')) {
        expect(JSON.parse(String(init?.body))).toEqual({
          email: 'owner@example.test',
          token: 'a'.repeat(64),
          new_password: 'Strong-Test-Passphrase1',
        });
        return reply({ password_reset: true, sessions_revoked: true });
      }
      throw new Error('Unexpected URL');
    });
    const wrapper = mount(PortalSignIn, {
      props: { layer: 'ADMINISTRATION', locale: 'en', title: 'Administration' },
      global: { plugins: [pinia] },
    });
    await byText(wrapper, 'Forgot password?').trigger('click');
    await wrapper.get('#portal-recovery-email').setValue('owner@example.test');
    await wrapper.get('[data-testid="portal-recovery-request"]').trigger('submit');
    await flushPromises();
    expect(wrapper.text()).toContain('without revealing account status');
    expect(wrapper.text()).not.toContain('email has been sent');
    await byText(wrapper, 'I have a recovery token').trigger('click');
    await wrapper.get('#portal-recovery-token').setValue('a'.repeat(64));
    await wrapper.get('#portal-new-password').setValue('Strong-Test-Passphrase1');
    await wrapper.get('#portal-confirm-password').setValue('not matching');
    await wrapper.get('[data-testid="portal-password-reset"]').trigger('submit');
    expect(fetchMock).toHaveBeenCalledTimes(1);
    await wrapper.get('#portal-confirm-password').setValue('Strong-Test-Passphrase1');
    await wrapper.get('[data-testid="portal-password-reset"]').trigger('submit');
    await flushPromises();
    expect(wrapper.text()).toContain('prior sessions revoked');
    expect(wrapper.find('[data-testid="portal-sign-in"]').exists()).toBe(true);
    expect(useSessionStore(pinia).isAuthenticated).toBe(false);
  });

  it('completes legacy username setup before storing a customer session', async () => {
    const pinia = createPinia();
    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({
            error: { code: 'USERNAME_SETUP_REQUIRED' },
          }),
          { status: 422 },
        ),
      )
      .mockResolvedValueOnce(
        reply({
          token: 'customer-token',
          user: { portal_layer: 'CUSTOMER', roles: ['customer_account'], username: 'legacy.name' },
        }),
      );
    const wrapper = mount(PortalSignIn, {
      props: { layer: 'CUSTOMER', locale: 'en', title: 'Customer' },
      global: { plugins: [pinia] },
    });
    await wrapper.get('#portal-email').setValue('legacy@example.test');
    await wrapper.get('#portal-password').setValue('Strong-Test-Passphrase');
    await wrapper.get('[data-testid="portal-sign-in"]').trigger('submit');
    await flushPromises();
    expect(useSessionStore(pinia).isAuthenticated).toBe(false);
    await wrapper.get('#portal-new-username').setValue('legacy.name');
    await wrapper.get('[data-testid="portal-sign-in"]').trigger('submit');
    await flushPromises();
    expect(JSON.parse(String(fetchMock.mock.calls[1][1]?.body))).toEqual({
      email: 'legacy@example.test',
      password: 'Strong-Test-Passphrase',
      new_username: 'legacy.name',
    });
    expect(useSessionStore(pinia).authToken).toBe('customer-token');
  });

  it('never authenticates an enrollment token before successful MFA verification', async () => {
    const pinia = createPinia();
    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(
        reply({
          token: 'limited-token',
          mfa_enrollment_required: true,
          user: { portal_layer: 'ADMINISTRATION', roles: ['super_admin'] },
        }),
      )
      .mockResolvedValueOnce(reply({ provisioning_secret: 'TESTSECRET' }))
      .mockResolvedValueOnce(reply({}))
      .mockResolvedValueOnce(reply({}))
      .mockResolvedValueOnce(
        reply({
          token: 'full-token',
          user: { portal_layer: 'ADMINISTRATION', roles: ['super_admin'] },
        }),
      );
    const wrapper = mount(PortalSignIn, {
      props: { layer: 'ADMINISTRATION', locale: 'en', title: 'Administration' },
      global: { plugins: [pinia] },
    });
    await wrapper.get('#portal-email').setValue('owner@example.test');
    await wrapper.get('#portal-password').setValue('Strong-Test-Passphrase');
    await wrapper.get('[data-testid="portal-sign-in"]').trigger('submit');
    await flushPromises();
    expect(wrapper.text()).toContain('TESTSECRET');
    expect(useSessionStore(pinia).isAuthenticated).toBe(false);
    await wrapper.get('input[autocomplete="one-time-code"]').setValue('123456');
    await wrapper.get('[data-testid="portal-sign-in"]').trigger('submit');
    await flushPromises();
    expect(fetchMock.mock.calls.map(([url]) => String(url))).toEqual([
      '/api/v1/auth/login',
      '/api/v1/auth/mfa/enroll',
      '/api/v1/auth/mfa/confirm',
      '/api/v1/auth/logout',
      '/api/v1/auth/login',
    ]);
    expect(useSessionStore(pinia).authToken).toBe('full-token');
    expect(wrapper.text()).not.toContain('TESTSECRET');
  });
});
