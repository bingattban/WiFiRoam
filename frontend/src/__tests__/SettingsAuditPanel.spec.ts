import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import SettingsAuditPanel from '../portals/admin/components/admin/SettingsAuditPanel.vue';

const response = (data: unknown, status = 200) =>
  new Response(JSON.stringify({ data }), { status });
const settings = {
  default_locale: 'ar',
  commercial_policy: {
    default_currency: 'YER',
    accounting_timezone: 'Asia/Aden',
    rounding_scale: 4,
    allow_customer_refunds: false,
  },
};
const preferences = {
  locale: 'ar',
  locale_override: null,
  audit_rows_per_page: 25,
  audit_show_partner: true,
  audit_show_target: true,
};
const auditEvent = {
  id: 57,
  action: 'settings.updated',
  created_at_utc: '2026-12-24T00:00:00+00:00',
  actor_user_id: 12,
  actor_role: 'super_admin',
  partner_id: null,
  target_type: 'system_setting',
  target_id: 'default_locale',
  correlation_id: 'request-57',
  reason_code: 'LOCALE_CHANGE',
};

describe('Settings and audit integration', () => {
  afterEach(() => vi.restoreAllMocks());

  it('only submits presentation settings and applies saved account preference', async () => {
    const mocked = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      expect((init?.headers as Record<string, string>).Authorization).toBe('Bearer admin');
      if (url.endsWith('/admin/settings')) {
        if (init?.method === 'PUT') {
          expect(JSON.parse(String(init.body))).toEqual({
            default_locale: 'en',
            reason_code: 'LOCALE_CHANGE',
          });
          return response({ ...settings, default_locale: 'en' });
        }
        return response(settings);
      }
      if (url.endsWith('/admin/display-preferences')) {
        if (init?.method === 'PUT') {
          expect(JSON.parse(String(init.body))).toEqual({
            locale_override: 'en',
            audit_rows_per_page: 50,
            audit_show_partner: false,
            audit_show_target: true,
          });
          return response({
            locale: 'en',
            locale_override: 'en',
            audit_rows_per_page: 50,
            audit_show_partner: false,
            audit_show_target: true,
          });
        }
        return response(preferences);
      }
      return response({}, 404);
    });
    const wrapper = mount(SettingsAuditPanel, {
      props: { authToken: 'admin', locale: 'en', canManageSystem: true },
    });
    await flushPromises();
    expect(wrapper.text()).toContain('Commercial and accounting policy (read-only)');
    expect(wrapper.text()).toContain('YER');
    expect(wrapper.findAll('input')).toHaveLength(1);
    await wrapper.get('[data-testid="system-locale"]').setValue('en');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(wrapper.text()).toContain('System default language saved');
    await wrapper.get('[data-testid="settings-tab-display"]').trigger('click');
    await flushPromises();
    await wrapper.get('[data-testid="personal-locale"]').setValue('en');
    await wrapper.get('[data-testid="audit-page-size"]').setValue('50');
    await wrapper.get('[data-testid="audit-show-partner"]').setValue(false);
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(wrapper.emitted('locale-change')).toEqual([['en']]);
    expect(mocked).toHaveBeenCalledTimes(4);
    wrapper.unmount();
  });

  it('uses actual audit pagination preference, event detail and read-only metadata', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      if (url.endsWith('/admin/settings')) return response(settings);
      if (url.endsWith('/admin/display-preferences'))
        return response({ ...preferences, audit_rows_per_page: 10, audit_show_partner: false });
      if (url.includes('/admin/audit-logs?')) {
        expect(url).toContain('per_page=10');
        expect(init?.method).toBe('GET');
        return response({
          events: [auditEvent],
          pagination: { page: 1, per_page: 10, has_more: true },
        });
      }
      if (url.endsWith('/admin/audit-logs/57')) {
        expect(init?.method).toBe('GET');
        return response({
          event: { ...auditEvent, metadata: { after: 'en', password: '[REDACTED]' } },
        });
      }
      return response({}, 404);
    });
    const wrapper = mount(SettingsAuditPanel, {
      props: { authToken: 'admin', locale: 'en', canManageSystem: true },
    });
    await flushPromises();
    await wrapper.get('[data-testid="settings-tab-audit"]').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('settings.updated');
    expect(wrapper.findAll('th').some((th) => th.text() === 'Partner ID')).toBe(false);
    expect(wrapper.findAll('th').some((th) => th.text() === 'Action')).toBe(true);
    await wrapper.get('[data-testid="audit-filter-actor"]').setValue('12');
    await wrapper.get('[data-testid="audit-filter-from"]').setValue('2026-12-24');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(
      vi
        .mocked(globalThis.fetch)
        .mock.calls.some(
          ([input]) =>
            String(input).includes('actor_user_id=12') &&
            String(input).includes('date_from=2026-12-24'),
        ),
    ).toBe(true);
    await wrapper.get('[aria-label="Event details 57"]').trigger('click');
    await flushPromises();
    const detail = wrapper.get('[data-testid="audit-event-details"]');
    expect(detail.text()).toContain('request-57');
    expect(detail.text()).toContain('[REDACTED]');
    expect(detail.text()).toContain('Redacted before/after comparison');
    wrapper.unmount();
  });

  it('denies privileged data display for staff, uses current-user rule and preserves existing channels', async () => {
    const rule = {
      id: 7,
      user_id: 22,
      partner_id: null,
      rule_type: 'QUOTA_DATA_PERCENT',
      threshold_value: 80,
      in_app_enabled: true,
      email_enabled: true,
      webhook_enabled: false,
      is_active: true,
    };
    const mocked = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      if (url.endsWith('/admin/display-preferences')) return response(preferences);
      if (url.endsWith('/notifications/rules')) {
        if (init?.method === 'PUT') {
          expect(JSON.parse(String(init.body))).toEqual({
            rule_type: rule.rule_type,
            threshold_value: 80,
            in_app_enabled: true,
            email_enabled: true,
            webhook_enabled: false,
            is_active: false,
          });
          return response({ rule: { ...rule, is_active: false } });
        }
        return response({
          user_rules: [rule],
          default_thresholds: [{ rule_type: 'QUOTA_DATA_PERCENT', threshold_value: 95 }],
        });
      }
      return response({}, 403);
    });
    const wrapper = mount(SettingsAuditPanel, {
      props: { authToken: 'staff', locale: 'en', canManageSystem: false },
    });
    await flushPromises();
    expect(wrapper.find('[data-testid="settings-tab-general"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="settings-tab-audit"]').exists()).toBe(false);
    await wrapper.get('[data-testid="settings-tab-alerts"]').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('Not applied while active rules exist');
    const edit = wrapper.findAll('button').find((button) => button.text() === 'Edit');
    await edit!.trigger('click');
    await wrapper.findAll('input[type="checkbox"]')[0].setValue(false);
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(wrapper.text()).toContain('Fallback when no active rules exist');
    expect(mocked.mock.calls.every(([input]) => !String(input).includes('audit-logs'))).toBe(true);
    wrapper.unmount();
  });

  it('does not reveal stale account data after credentials change', async () => {
    let finish: ((response: Response) => void) | undefined;
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      const token = (init?.headers as Record<string, string>).Authorization;
      if (url.endsWith('/admin/settings') && token === 'Bearer old-admin') {
        return new Promise<Response>((resolve) => {
          finish = resolve;
        });
      }
      return response(preferences);
    });
    const wrapper = mount(SettingsAuditPanel, {
      props: { authToken: 'old-admin', locale: 'en', canManageSystem: true },
    });
    await flushPromises();
    await wrapper.setProps({ authToken: 'new-staff', canManageSystem: false });
    await flushPromises();
    finish!(response(settings));
    await flushPromises();
    expect(wrapper.text()).not.toContain('YER');
    expect(wrapper.text()).toContain('Your account language');
    wrapper.unmount();
  });
});
