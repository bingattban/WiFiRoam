import { mount, flushPromises, enableAutoUnmount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import OnboardingAdminPanel from '../features/onboarding/components/OnboardingAdminPanel.vue';
import OnboardingPublicPanel from '../features/onboarding/components/OnboardingPublicPanel.vue';
import PartnerChangeRequestsPanel from '../features/onboarding/components/PartnerChangeRequestsPanel.vue';
import { createPinia, setActivePinia } from 'pinia';
import { MESSAGES } from '../i18n/messages';
import { useSessionStore } from '../stores/sessionStore';
import GuestVoucherPortal from '../portals/guest/GuestVoucherPortal.vue';
import PortalSignIn from '../portals/auth/PortalSignIn.vue';
import PublicWebsiteView from '../portals/public/PublicWebsiteView.vue';

// Additional isolation required when formerly separate files share a worker module.
enableAutoUnmount(afterEach);
afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
  vi.useRealTimers();
  setActivePinia(undefined);
  localStorage.clear();
  sessionStorage.clear();
});

describe('OnboardingPanels', () => {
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

    it('separates approved owner provisioning from review, consumes the capability, and clears secrets', async () => {
      const application = {
        id: 7,
        legal_name: 'Approved LLC',
        network_name: 'Approved Network',
        coverage: 'Coverage',
        contact_name: 'Owner',
        contact_email: 'owner@example.test',
        terms_version_id: 1,
        status: 'APPROVED',
        receipt_confirmed_at: '2026-12-30',
        consented_at: '2026-12-30',
      };
      const fetchMock = vi
        .fn()
        .mockResolvedValueOnce(
          response({
            page: 1,
            last_page: 1,
            applications: [application],
            can_provision_owner: true,
          }),
        )
        .mockResolvedValueOnce(
          response({
            partners: [
              { id: 3, status: 'ACTIVE', display_name_en: 'Approved LLC' },
              { id: 9, status: 'SUSPENDED', display_name_en: 'Suspended Partner' },
            ],
          }),
        )
        .mockResolvedValueOnce(response({ id: 44, partner_id: 3, already_provisioned: false }))
        .mockResolvedValueOnce(
          response({
            page: 1,
            last_page: 1,
            can_provision_owner: true,
            applications: [
              {
                ...application,
                owner_user_id: 44,
                owner_partner_id: 3,
                owner_provisioned_at: '2026-12-30',
              },
            ],
          }),
        );
      vi.stubGlobal('fetch', fetchMock);
      const wrapper = mount(OnboardingAdminPanel, { props: { authToken: 'admin', locale: 'en' } });
      await wrapper
        .findAll('button')
        .find((button) => button.text() === 'Applications')!
        .trigger('click');
      await flushPromises();
      expect(fetchMock).toHaveBeenCalledTimes(1);
      await wrapper
        .findAll('button')
        .find((button) => button.text() === 'Provision owner account')!
        .trigger('click');
      await flushPromises();
      const form = wrapper.get('[data-testid="approved-owner-provisioning"]');
      expect(form.get('select').text()).not.toContain('Suspended Partner');
      await form.get('select').setValue('3');
      const inputs = form.findAll('input');
      await inputs[0]!.setValue('owner-user');
      await inputs[1]!.setValue('Strong-Owner#2026');
      await inputs[3]!.setValue('REVIEW-004');
      await inputs[4]!.setValue(true);
      await inputs[5]!.setValue('Admin-Strong#2026');
      await inputs[6]!.setValue('123456');
      await form.trigger('submit');
      await flushPromises();
      expect(fetchMock).toHaveBeenCalledWith(
        '/api/v1/admin/users',
        expect.objectContaining({
          method: 'POST',
          cache: 'no-store',
          body: JSON.stringify({
            approved_application_id: 7,
            partner_id: 3,
            username: 'owner-user',
            email: 'owner@example.test',
            password: 'Strong-Owner#2026',
            ownership_confirmed: true,
            handoff_reference: 'REVIEW-004',
            current_password: 'Admin-Strong#2026',
            totp_code: '123456',
            role_slug: 'partner_owner',
          }),
        }),
      );
      expect(wrapper.find('[data-testid="approved-owner-provisioning"]').exists()).toBe(false);
      expect(wrapper.text()).toContain('Provisioned owner #44');
      expect(wrapper.text()).not.toContain('Strong-Owner#2026');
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
      const confirm = w
        .findAll('button')
        .find((button) => button.text() === 'Confirm publication')!;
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
});

describe('StitchPublicIntegration', () => {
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
      expect(
        (wrapper.get('#public-discovery-search-input').element as HTMLInputElement).value,
      ).toBe('');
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
      const replacement = 'TestPass123!';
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
            new_password: replacement,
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
      await wrapper.get('#portal-new-password').setValue(replacement);
      await wrapper.get('#portal-confirm-password').setValue('not matching');
      await wrapper.get('[data-testid="portal-password-reset"]').trigger('submit');
      expect(fetchMock).toHaveBeenCalledTimes(1);
      await wrapper.get('#portal-confirm-password').setValue(replacement);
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
            user: {
              portal_layer: 'CUSTOMER',
              roles: ['customer_account'],
              username: 'legacy.name',
            },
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

    it.each([
      ['ADMINISTRATION', ['general_manager'], 'admin'],
      ['PARTNER_READ_ONLY', [], 'partner'],
      ['CUSTOMER', ['customer_account'], 'customer'],
    ] as const)(
      'routes a unified login to the server assigned %s layer',
      async (layer, roles, portal) => {
        const pinia = createPinia();
        const expectFinance = layer === 'ADMINISTRATION';
        vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(
          reply({
            token: 'assigned-token',
            user: {
              portal_layer: layer,
              roles,
              partner_ids: layer === 'PARTNER_READ_ONLY' ? [101] : [],
              capabilities: {
                finance_access: expectFinance,
                settlement_payment_execute: expectFinance,
              },
            },
          }),
        );
        const wrapper = mount(PortalSignIn, {
          props: { layer: 'CUSTOMER', locale: 'en', title: 'Customer' },
          global: { plugins: [pinia] },
        });
        await wrapper.get('#portal-email').setValue('assigned.account');
        await wrapper.get('#portal-password').setValue('Strong-Test-Passphrase');
        await wrapper.get('[data-testid="portal-sign-in"]').trigger('submit');
        await flushPromises();
        const session = useSessionStore(pinia);
        expect(wrapper.emitted('authenticated')).toEqual([[portal]]);
        expect(session.userRoles).toEqual(roles);
        expect(session.canAccessAdminPortal).toBe(layer === 'ADMINISTRATION');
        expect(session.canAccessPartnerPortal).toBe(layer === 'PARTNER_READ_ONLY');
        expect(session.canAccessCustomerPortal).toBe(layer === 'CUSTOMER');
        expect(session.canExecuteSettlementPayments).toBe(expectFinance);
        session.logout();
        expect(session.canAccessPartnerPortal).toBe(false);
        expect(session.canAccessFinance).toBe(false);
      },
    );

    it('follows monitoring capabilities for support, finance, and management', () => {
      const session = useSessionStore(createPinia());
      session.setAuthenticatedSession('support-token', ['support_agent']);
      expect(session.canAccessMonitor).toBe(true);
      expect(session.canReadMonitorMetrics).toBe(false);
      expect(session.canReadMonitorBackups).toBe(false);
      session.setAuthenticatedSession('finance-token', ['finance_admin']);
      expect(session.canAccessMonitor).toBe(true);
      expect(session.canReadMonitorMetrics).toBe(true);
      expect(session.canReadMonitorBackups).toBe(false);
      session.setAuthenticatedSession('manager-token', ['general_manager']);
      expect(session.canAccessMonitor).toBe(false);
      session.setAuthenticatedSession('ops-token', ['network_ops'], null, null, 'ADMINISTRATION', {
        finance_access: false,
        settlement_payment_execute: false,
        monitoring_access: true,
        monitoring_metrics: false,
        monitoring_backups: false,
      });
      expect(session.canReadMonitorMetrics).toBe(false);
      expect(session.canReadMonitorBackups).toBe(false);
    });

    it('allows finance administrators to view finance but not execute settlements', () => {
      const pinia = createPinia();
      const session = useSessionStore(pinia);
      session.setAuthenticatedSession('finance-token', ['finance_admin']);
      expect(session.canAccessFinance).toBe(true);
      expect(session.canExecuteSettlementPayments).toBe(false);
      session.setAuthenticatedSession('manager-token', ['general_manager']);
      expect(session.canAccessFinance).toBe(true);
      expect(session.canExecuteSettlementPayments).toBe(true);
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

    it('surfaces localized Retry-After wait feedback on HTTP 429 during MFA confirmation', async () => {
      const pinia = createPinia();
      vi.spyOn(globalThis, 'fetch')
        .mockResolvedValueOnce(
          reply({
            token: 'limited-token',
            mfa_enrollment_required: true,
            user: { portal_layer: 'ADMINISTRATION', roles: ['super_admin'] },
          }),
        )
        .mockResolvedValueOnce(reply({ provisioning_secret: 'TESTSECRET' }))
        .mockResolvedValueOnce(
          new Response(JSON.stringify({ error: { code: 'MFA_LOCKED' } }), {
            status: 429,
            headers: { 'Retry-After': '45' },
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
      await wrapper.get('input[autocomplete="one-time-code"]').setValue('000000');
      await wrapper.get('[data-testid="portal-sign-in"]').trigger('submit');
      await flushPromises();
      expect(useSessionStore(pinia).isAuthenticated).toBe(false);
      expect(wrapper.text()).toContain('45 seconds');
    });

    it('parses HTTP-date Retry-After on HTTP 429 during MFA confirmation', async () => {
      const pinia = createPinia();
      const futureDate = new Date(Date.now() + 60_000).toUTCString();
      vi.spyOn(globalThis, 'fetch')
        .mockResolvedValueOnce(
          reply({
            token: 'limited-token',
            mfa_enrollment_required: true,
            user: { portal_layer: 'ADMINISTRATION', roles: ['super_admin'] },
          }),
        )
        .mockResolvedValueOnce(reply({ provisioning_secret: 'TESTSECRET' }))
        .mockResolvedValueOnce(
          new Response(JSON.stringify({ error: { code: 'MFA_LOCKED' } }), {
            status: 429,
            headers: { 'Retry-After': futureDate },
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
      await wrapper.get('input[autocomplete="one-time-code"]').setValue('000000');
      await wrapper.get('[data-testid="portal-sign-in"]').trigger('submit');
      await flushPromises();
      expect(useSessionStore(pinia).isAuthenticated).toBe(false);
      expect(wrapper.text()).toMatch(/Please wait \d+ seconds/);
    });

    it('falls back to generic 429 feedback when Retry-After is missing or invalid', async () => {
      const cases: Record<string, string>[] = [{}, { 'Retry-After': 'not-a-valid-delay' }];
      for (const headers of cases) {
        const pinia = createPinia();
        vi.spyOn(globalThis, 'fetch')
          .mockResolvedValueOnce(
            reply({
              token: 'limited-token',
              mfa_enrollment_required: true,
              user: { portal_layer: 'ADMINISTRATION', roles: ['super_admin'] },
            }),
          )
          .mockResolvedValueOnce(reply({ provisioning_secret: 'TESTSECRET' }))
          .mockResolvedValueOnce(
            new Response(JSON.stringify({ error: { code: 'MFA_LOCKED' } }), {
              status: 429,
              headers,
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
        await wrapper.get('input[autocomplete="one-time-code"]').setValue('000000');
        await wrapper.get('[data-testid="portal-sign-in"]').trigger('submit');
        await flushPromises();
        expect(useSessionStore(pinia).isAuthenticated).toBe(false);
        expect(wrapper.text()).toContain('Too many attempts. Please wait briefly and try again.');
        vi.restoreAllMocks();
      }
    });

    it('preserves Retry-After wait duration on login HTTP 429 lockout', async () => {
      const pinia = createPinia();
      vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(
        new Response(JSON.stringify({ error: { code: 'RATE_LIMITED' } }), {
          status: 429,
          headers: { 'Retry-After': '30' },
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
      expect(useSessionStore(pinia).isAuthenticated).toBe(false);
      expect(wrapper.text()).toContain('30 seconds');
    });
  });
});
