import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import PortalSignIn from '../views/PortalSignIn.vue';
import PartnerRegisterView from '../views/PartnerRegisterView.vue';

describe('Partner self-registration (Email OTP) and PortalSignIn access gating', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('completes network-owner registration, opens terms modal, verifies email OTP, and shows pending admin approval notice', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url =
        typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;

      if (url.includes('/public/partner-terms')) {
        return new Response(
          JSON.stringify({
            data: {
              terms: {
                version: 2,
                content_ar: 'شروط وأحكام الانضمام المحدثة لشبكات الواي فاي.',
                content_en: 'Updated partner onboarding terms and conditions.',
                updated_at: '2026-12-21T10:00:00Z',
              },
            },
          }),
          { status: 200 },
        );
      }

      if (url.includes('/public/partner-registrations/reg-uuid-001/verify-email')) {
        return new Response(
          JSON.stringify({
            data: {
              registration_uuid: 'reg-uuid-001',
              status: 'PENDING_ADMIN_APPROVAL',
              message_ar: 'تم تأكيد البريد الإلكتروني بنجاح. طلبك الآن بانتظار موافقة الإدارة.',
              message_en:
                'Email verified successfully. Your request is now pending admin approval.',
            },
          }),
          { status: 200 },
        );
      }

      if (url.includes('/public/partner-registrations')) {
        return new Response(
          JSON.stringify({
            data: {
              registration_uuid: 'reg-uuid-001',
              status: 'PENDING_EMAIL_VERIFICATION',
              email_masked: 'o***@mukallanet.ye',
              email_provider_configured: true,
              otp_delivered: true,
              otp_expires_in_seconds: 600,
              message_ar: 'تم إرسال رمز التحقق إلى بريدك الإلكتروني.',
              message_en: 'Verification code sent to your email address.',
            },
          }),
          { status: 201 },
        );
      }

      return new Response(JSON.stringify({ data: {} }), { status: 200 });
    });

    const wrapper = mount(PartnerRegisterView, {
      props: { locale: 'ar' },
    });
    await flushPromises();

    // Open terms modal and verify dynamic admin-managed terms appear
    await wrapper.get('[data-testid="open-partner-terms-btn"]').trigger('click');
    expect(wrapper.get('[data-testid="partner-terms-modal"]').text()).toContain(
      'شروط وأحكام الانضمام المحدثة لشبكات الواي فاي.',
    );

    const termsModal = wrapper.get('[data-testid="partner-terms-modal"]');
    const acceptTerms = termsModal
      .findAll('button')
      .find((button) => button.text() === 'أوافق وإغلاق');
    expect(acceptTerms).toBeDefined();
    await acceptTerms!.trigger('click');
    expect(wrapper.find('[data-testid="partner-terms-modal"]').exists()).toBe(false);

    // Fill all 9 required network-owner fields (email-based verification)
    await wrapper.get('#reg-owner-name').setValue('سالم باوزير');
    await wrapper.get('#reg-network-name').setValue('شبكة المكلا نت');
    await wrapper.get('#reg-coverage-areas').setValue('المكلا - الديس');
    await wrapper.get('#reg-username').setValue('mukalla_owner');
    await wrapper.get('#reg-email').setValue('owner@mukallanet.ye');
    await wrapper.get('#reg-password').setValue('Net12345');
    await wrapper.get('#reg-password-confirm').setValue('Net12345');
    await wrapper.get('#reg-alomqi-account').setValue('ALQ-998877');
    expect((wrapper.get('#reg-accept-terms').element as HTMLInputElement).checked).toBe(true);

    await wrapper.get('[data-testid="partner-register-form"]').trigger('submit.prevent');
    await flushPromises();

    expect(wrapper.find('[data-testid="partner-otp-form"]').exists()).toBe(true);

    await wrapper.get('#reg-otp-code').setValue('654321');
    await wrapper.get('[data-testid="partner-otp-form"]').trigger('submit.prevent');
    await flushPromises();

    expect(fetchSpy).toHaveBeenCalledWith(
      '/api/v1/public/partner-registrations/reg-uuid-001/verify-email',
      expect.objectContaining({ method: 'POST', body: JSON.stringify({ otp_code: '654321' }) }),
    );
    expect(wrapper.find('[data-testid="partner-pending-approval-notice"]').exists()).toBe(true);
  });

  it('blocks login when pending approval or disabled, enforces portal_layer, and emits authenticated on approved PARTNER_READ_ONLY login', async () => {
    vi.spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({
            error: {
              code: 'ACCOUNT_PENDING_ADMIN_APPROVAL',
              message: 'Your network registration is awaiting admin approval.',
            },
          }),
          { status: 403 },
        ),
      )
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({
            error: {
              code: 'PORTAL_ACCESS_DISABLED',
              message: 'Account access is disabled in this release.',
            },
          }),
          { status: 403 },
        ),
      )
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({
            data: {
              token: 'test',
              user: {
                id: 14,
                name: 'Salem Bawazir',
                username: 'mukalla_owner',
                email: 'owner@mukallanet.ye',
                roles: ['partner_owner'],
                portal_layer: 'PARTNER_READ_ONLY',
                partner_ids: [42],
              },
            },
          }),
          { status: 200 },
        ),
      );

    const wrapper = mount(PortalSignIn, {
      props: { locale: 'en', layer: 'PARTNER_READ_ONLY' },
      global: { plugins: [createPinia()] },
    });

    await wrapper.get('#login-identifier').setValue('mukalla_owner');
    await wrapper.get('#login-password').setValue('Net12345');
    await wrapper.get('[data-testid="portal-sign-in"]').trigger('submit.prevent');
    await flushPromises();

    expect(wrapper.text()).toContain('awaiting administrator approval');
    expect(wrapper.emitted('authenticated')).toBeUndefined();

    // Disabled deferred account (agent/customer) is rejected clearly
    await wrapper.get('[data-testid="portal-sign-in"]').trigger('submit.prevent');
    await flushPromises();
    expect(wrapper.text()).toContain('Account access is disabled in this release.');
    expect(wrapper.emitted('authenticated')).toBeUndefined();

    // Retry after approval succeeds with PARTNER_READ_ONLY layer
    await wrapper.get('[data-testid="portal-sign-in"]').trigger('submit.prevent');
    await flushPromises();

    const emitted = wrapper.emitted('authenticated');
    expect(emitted).toBeTruthy();
    expect(emitted?.[0]?.[0]).toEqual(['partner_owner']);
  });
});
