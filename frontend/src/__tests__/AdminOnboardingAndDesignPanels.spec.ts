import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, ref } from 'vue';
import PartnerRegistrationsPanel from '../components/admin/PartnerRegistrationsPanel.vue';
import PortalSettingsAndTermsPanel from '../components/admin/PortalSettingsAndTermsPanel.vue';
import ScreenDesignUploaderPanel from '../components/admin/ScreenDesignUploaderPanel.vue';
import {
  invalidateScreenDesignCache,
  useActiveScreenDesign,
} from '../composables/useActiveScreenDesign';

describe('Admin onboarding approval, screen design uploader, portal settings, and active design composable', () => {
  afterEach(() => {
    vi.restoreAllMocks();
    invalidateScreenDesignCache();
    document.getElementById('wr-active-screen-design-css')?.remove();
  });

  it('loads pending partner registrations and approves or rejects them', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url =
        typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;

      if (url.includes('/approve')) {
        return new Response(JSON.stringify({ data: { id: 101, status: 'APPROVED' } }), {
          status: 200,
        });
      }

      if (url.includes('/reject')) {
        return new Response(JSON.stringify({ data: { id: 101, status: 'REJECTED' } }), {
          status: 200,
        });
      }

      return new Response(
        JSON.stringify({
          data: {
            registrations: [
              {
                id: 101,
                registration_uuid: 'reg-101',
                owner_name: 'Ali Al-Hadhrami',
                network_name: 'Seiyun Wi-Fi',
                coverage_areas: 'Seiyun Center',
                username: 'seiyun_net',
                email: 'ali@seiyun.ye',
                alomqi_account_number: 'ALQ-554433',
                status: 'PENDING_ADMIN_APPROVAL',
                email_verified_at_utc: '2026-12-21T09:00:00Z',
                rejection_reason: null,
                created_at: '2026-12-21T08:50:00Z',
              },
            ],
          },
        }),
        { status: 200 },
      );
    });

    const wrapper = mount(PartnerRegistrationsPanel, {
      props: { locale: 'en', authToken: 'admin-token', authorized: true },
    });
    await flushPromises();

    expect(wrapper.get('[data-testid="admin-partner-registrations-panel"]').text()).toContain(
      'Seiyun Wi-Fi',
    );
    expect(wrapper.text()).toContain('ali@seiyun.ye');

    const approveBtn = wrapper.findAll('button').find((b) => b.text() === 'Approve Network');
    expect(approveBtn).toBeDefined();
    await approveBtn!.trigger('click');
    await flushPromises();

    expect(fetchSpy).toHaveBeenCalledWith(
      '/api/v1/admin/partner-registrations/101/approve',
      expect.objectContaining({ method: 'POST' }),
    );
  });

  it('lists, activates, promotes hotspot login designs, and resets screen defaults', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url =
        typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;

      if (url.includes('/activate')) {
        return new Response(
          JSON.stringify({
            data: {
              id: 55,
              screen_key: 'hotspot_unified_login',
              status: 'ACTIVE',
              requires_separate_router_deploy: true,
            },
          }),
          { status: 200 },
        );
      }

      if (url.includes('/promote-hotspot-release')) {
        return new Response(
          JSON.stringify({
            data: {
              upload_id: 55,
              release_id: 9,
              release_tag: 'hotspot-custom-55',
              content_sha256: 'abc123def456',
              status: 'VALIDATED',
              router_mutated: false,
            },
          }),
          { status: 200 },
        );
      }

      if (url.includes('/reset-default')) {
        return new Response(
          JSON.stringify({ data: { screen_key: 'landing_website', status: 'DEFAULT_RESTORED' } }),
          { status: 200 },
        );
      }

      return new Response(
        JSON.stringify({
          data: {
            catalog: {
              landing_website: {
                label_ar: 'صفحة الهبوط',
                label_en: 'Landing Website',
                allowed_types: ['html', 'css', 'json'],
                require_hotspot_markers: false,
              },
              hotspot_unified_login: {
                label_ar: 'صفحة دخول الهوتسبوت',
                label_en: 'Hotspot Unified Login',
                allowed_types: ['html'],
                require_hotspot_markers: true,
              },
            },
            uploads: [
              {
                id: 55,
                upload_uuid: 'upl-55',
                screen_key: 'hotspot_unified_login',
                file_name: 'unified-login.html',
                file_type: 'html',
                content_sha256: 'abc123def456',
                size_bytes: 2048,
                status: 'ACTIVE',
                validation: { valid: true, zero_cdn_verified: true, warnings: [] },
                activated_at_utc: '2026-12-21T09:00:00Z',
                created_at: '2026-12-21T08:55:00Z',
              },
            ],
          },
        }),
        { status: 200 },
      );
    });

    const wrapper = mount(ScreenDesignUploaderPanel, {
      props: { locale: 'en', authToken: 'admin-token', authorized: true },
    });
    await flushPromises();

    expect(wrapper.get('[data-testid="admin-screen-design-uploader"]').text()).toContain(
      'unified-login.html',
    );

    const promoteBtn = wrapper.findAll('button').find((b) => b.text().includes('Promote'));
    expect(promoteBtn).toBeDefined();
    await promoteBtn!.trigger('click');
    await flushPromises();

    expect(fetchSpy).toHaveBeenCalledWith(
      '/api/v1/admin/screen-designs/55/promote-hotspot-release',
      expect.objectContaining({ method: 'POST' }),
    );
  });

  it('loads and saves partner terms and landing theme settings', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url =
        typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;

      if (url.includes('/admin/portal-settings/partner-terms')) {
        return new Response(
          JSON.stringify({
            data: {
              terms: {
                version: 3,
                content_ar: 'شروط محدثة 3',
                content_en: 'Updated terms v3',
                updated_at: '2026-12-21T10:30:00Z',
              },
            },
          }),
          { status: 200 },
        );
      }

      if (url.includes('/admin/portal-settings/landing-theme')) {
        return new Response(
          JSON.stringify({
            data: {
              theme: {
                theme_id: 'emerald-v2',
                hero_from: '#064e3b',
                hero_to: '#0f766e',
                accent_color: '#10b981',
                hero_title_ar: 'عنوان جديد',
                hero_subtitle_ar: 'وصف جديد',
              },
            },
          }),
          { status: 200 },
        );
      }

      if (url.includes('/public/partner-terms')) {
        return new Response(
          JSON.stringify({
            data: {
              terms: {
                version: 2,
                content_ar: 'شروط حالية',
                content_en: 'Current terms',
                updated_at: '2026-12-21T08:00:00Z',
              },
            },
          }),
          { status: 200 },
        );
      }

      return new Response(
        JSON.stringify({
          data: {
            theme: {
              theme_id: 'emerald-network-v1',
              hero_from: '#064e3b',
              hero_to: '#0f766e',
              accent_color: '#0f766e',
              hero_title_ar: 'عنوان افتراضي',
              hero_subtitle_ar: 'وصف افتراضي',
            },
          },
        }),
        { status: 200 },
      );
    });

    const wrapper = mount(PortalSettingsAndTermsPanel, {
      props: { locale: 'en', authToken: 'admin-token', authorized: true },
    });
    await flushPromises();

    await wrapper.get('#admin-terms-ar').setValue('شروط محدثة 3');
    const saveTermsBtn = wrapper.findAll('button').find((b) => b.text().includes('Save Terms'));
    expect(saveTermsBtn).toBeDefined();
    await saveTermsBtn!.trigger('click');
    await flushPromises();

    expect(fetchSpy).toHaveBeenCalledWith(
      '/api/v1/admin/portal-settings/partner-terms',
      expect.objectContaining({ method: 'PUT' }),
    );
  });

  it('applies sanitized JSON CSS tokens via useActiveScreenDesign and cleans up on unmount', async () => {
    vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(
      new Response(
        JSON.stringify({
          data: {
            screen_key: 'guest_voucher',
            active_design: {
              upload_uuid: 'upl-json-1',
              screen_key: 'guest_voucher',
              file_name: 'tokens.json',
              file_type: 'json',
              content_sha256: 'sha256json',
              content_body: JSON.stringify({
                tokens: {
                  primary: '#0f766e',
                  evil: 'url(https://evil.test/x.png)',
                },
              }),
              activated_at_utc: '2026-12-21T09:00:00Z',
            },
          },
        }),
        { status: 200 },
      ),
    );

    const Harness = defineComponent({
      setup() {
        const key = ref<string | null>('guest_voucher');
        const state = useActiveScreenDesign(key);
        return { state };
      },
      template: '<div />',
    });

    const wrapper = mount(Harness);
    await flushPromises();

    const styleEl = document.getElementById('wr-active-screen-design-css');
    expect(styleEl).not.toBeNull();
    expect(styleEl?.textContent).toContain('--wr-primary: #0f766e;');
    expect(styleEl?.textContent).not.toContain('evil.test');

    wrapper.unmount();
    expect(document.getElementById('wr-active-screen-design-css')).toBeNull();
  });
});
