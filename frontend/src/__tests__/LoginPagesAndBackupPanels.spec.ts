import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import BackupAndRecoveryPanel from '../portals/admin/components/admin/BackupAndRecoveryPanel.vue';
import LoginPageManagementPanel from '../portals/admin/components/admin/LoginPageManagementPanel.vue';
import MonitorSection from '../portals/admin/components/monitor/MonitorSection.vue';
import UiConfirmDialog from '../components/ui/UiConfirmDialog.vue';
import { formatMoney } from '../utils/formatters';

describe('OD-20261220 Frontend Formatters, Login Page Management & Backup Panels', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('enforces ADR-009 exact 2-decimal YER display with Western digits and zero-float half-up rounding', () => {
    expect(formatMoney('1250', 'YER')).toBe('1,250.00 YER');
    expect(formatMoney('1250.5', 'YER')).toBe('1,250.50 YER');
    expect(formatMoney('1250.3456', 'YER')).toBe('1,250.35 YER');
    expect(formatMoney('1250.3449', 'YER')).toBe('1,250.34 YER');
    expect(formatMoney('-0.004', 'YER')).toBe('0.00 YER');
  });

  it('renders LoginPageManagementPanel with 3 tabs (Design, Publish, Versions) in Arabic RTL', async () => {
    const wrapper = mount(LoginPageManagementPanel, {
      props: { locale: 'ar', authToken: 'test-token' },
    });

    expect(wrapper.find('[data-testid="login-page-management-panel"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="lp-design-view"]').exists()).toBe(true);

    await wrapper.find('[data-testid="lp-tab-publish"]').trigger('click');
    expect(wrapper.find('[data-testid="lp-publish-view"]').exists()).toBe(true);

    await wrapper.find('[data-testid="lp-tab-versions"]').trigger('click');
    expect(wrapper.find('[data-testid="lp-versions-view"]').exists()).toBe(true);
  });

  it('resumes a pending HotSpot rollout with the exact original ordered intent and key', async () => {
    const requests: Array<{ release_id: number; profile_ids: number[]; idempotency_key: string }> =
      [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      if (String(input).endsWith('/publish-batch')) {
        requests.push(JSON.parse(String(init?.body)) as (typeof requests)[number]);
        const complete = requests.length > 1;
        return new Response(
          JSON.stringify({
            data: {
              overall_status: complete ? 'COMPLETE_VERIFIED' : 'AWAITING_DEVICE_VERIFICATION',
              canary_status: complete ? 'INSTALLED_AND_VERIFIED' : 'AWAITING_VERIFICATION',
              counts: {
                total: 2,
                verified: complete ? 2 : 0,
                awaiting_verification: complete ? 0 : 1,
                skipped_or_failed: complete ? 0 : 1,
              },
            },
          }),
          { status: 200 },
        );
      }
      return new Response(
        JSON.stringify({
          data: {
            designs: [],
            releases: [{ id: 9, release_tag: 'release-9', design_id: 1 }],
            profiles: [3, 7].map((id) => ({
              id,
              router_name: `router-${id}`,
              profile_name: 'hotspot',
              deployment_status: 'UNMANAGED',
            })),
          },
        }),
        { status: 200 },
      );
    });
    const panel = mount(LoginPageManagementPanel, {
      props: { locale: 'en', authToken: 'admin-token' },
    });
    await panel.get('[data-testid="lp-refresh-btn"]').trigger('click');
    await flushPromises();
    await panel.get('[data-testid="lp-tab-publish"]').trigger('click');
    await panel.get('input[type="checkbox"]').setValue(false);
    await panel.get('[data-testid="lp-batch-publish-btn"]').trigger('click');
    panel.getComponent(UiConfirmDialog).vm.$emit('confirm');
    await flushPromises();
    expect(requests).toHaveLength(1);
    expect(requests[0]).toMatchObject({ release_id: 9, profile_ids: [3, 7] });
    expect(panel.get('[data-testid="lp-batch-publish-btn"]').text()).toContain('Resume rollout');
    expect(panel.get('#lp-approved-release').attributes('disabled')).toBeDefined();
    await panel.get('[data-testid="lp-batch-publish-btn"]').trigger('click');
    panel.getComponent(UiConfirmDialog).vm.$emit('confirm');
    await flushPromises();
    expect(requests).toHaveLength(2);
    expect(requests[1]).toEqual(requests[0]);
    expect(panel.find('[data-testid="lp-pending-batch"]').exists()).toBe(false);
    panel.unmount();
  });

  it('renders BackupAndRecoveryPanel with ADR-013 Google Drive OAuth, unknown quota, and 20-copy retention cap', () => {
    const wrapper = mount(BackupAndRecoveryPanel, {
      props: { locale: 'en', authToken: 'test-token' },
    });

    expect(wrapper.find('[data-testid="backup-recovery-panel"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="backup-gdrive-card"]').text()).toContain(
      'Unknown (unverified)',
    );
    expect(wrapper.find('[data-testid="backup-policy-card"]').text()).toContain('Max 20 Cap');
  });

  it.each([false, true])(
    'never requests unauthorized monitoring sources (metrics=%s)',
    async (metrics) => {
      const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
        const url = String(input);
        const data = url.endsWith('/routers')
          ? { routers: [{ id: 7, nas_identifier: 'test-router', availability_state: 'UNKNOWN' }] }
          : url.endsWith('/diagnostics')
            ? { diagnostics: { unresolved_sessions: [] } }
            : url.endsWith('/stats')
              ? { uncertain_sessions_count: 0 }
              : url.endsWith('/metrics')
                ? { alerts: [] }
                : { status: 'ok', database: 'ok' };
        return new Response(JSON.stringify({ data }), { status: 200 });
      });
      const monitor = mount(MonitorSection, {
        props: {
          locale: 'en',
          authToken: 'read-only-role',
          canManageLoginPages: false,
          canReadMetrics: metrics,
          canReadBackupStatus: false,
        },
      });
      await monitor.get('[data-testid="monitor-refresh-btn"]').trigger('click');
      await flushPromises();
      expect(fetchMock.mock.calls.map(([url]) => String(url))).not.toContain(
        '/api/v1/admin/backups/status',
      );
      const urls = fetchMock.mock.calls.map(([url]) => String(url));
      expect(urls.includes('/api/v1/admin/monitoring/metrics')).toBe(metrics);
      expect(urls).toContain('/api/v1/admin/accounting/diagnostics');
      expect(monitor.find('[data-testid="monitor-active-alerts"]').exists()).toBe(metrics);
      expect(monitor.find('[data-testid="monitor-backup-status"]').exists()).toBe(false);
      expect(monitor.find('[data-testid="router-login-page-btn-7"]').exists()).toBe(false);
      monitor.unmount();
    },
  );

  it('integrates LP-01 Router Detail Login Page controls and live backup telemetry inside MonitorSection', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input);
      if (url.includes('/api/v1/health')) {
        return new Response(
          JSON.stringify({ status: 'ok', database: 'ok', service: 'wifi-roam' }),
          { status: 200 },
        );
      }
      if (url.includes('/api/v1/admin/backups/status')) {
        return new Response(
          JSON.stringify({
            data: {
              retained_verified_count: 1,
              snapshots: [{ id: 1, local_status: 'VERIFIED', external_status: 'PENDING' }],
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/api/v1/admin/routers/9/login-page')) {
        return new Response(
          JSON.stringify({
            data: {
              router_id: 9,
              profiles: [
                {
                  id: 42,
                  router_id: 9,
                  router_name: 'mk-aden-09',
                  network_name: 'Aden Net',
                  profile_name: 'hsprof-main',
                  deployment_status: 'INSTALLED_AND_VERIFIED',
                  desired_release_tag: 'lp-v1',
                  observed_release_tag: 'lp-v1',
                  button_visible: true,
                },
              ],
              history: [{ id: 1, operation_type: 'ADD', status: 'COMPLETED' }],
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/api/v1/admin/routers')) {
        return new Response(
          JSON.stringify({
            data: {
              routers: [
                {
                  id: 9,
                  partner_id: 1,
                  network_id: 1,
                  nas_identifier: 'mk-aden-09',
                  routeros_generation: 'v7',
                  vpn_transport_type: 'wireguard',
                  status: 'ACTIVE',
                  availability_state: 'ONLINE',
                  last_verified_contact_utc: new Date().toISOString(),
                },
              ],
            },
          }),
          { status: 200 },
        );
      }
      return new Response(JSON.stringify({ data: {} }), { status: 200 });
    });

    const monitor = mount(MonitorSection, {
      props: { authToken: 'admin-token', canManageLoginPages: true },
    });

    await monitor.find('[data-testid="monitor-refresh-btn"]').trigger('click');
    await flushPromises();

    expect(monitor.find('[data-testid="monitor-backup-status"]').text()).toContain(
      'LOCAL VERIFIED / EXTERNAL PENDING',
    );

    await monitor.find('[data-testid="router-login-page-btn-9"]').trigger('click');
    await flushPromises();

    const detail = monitor.find('[data-testid="router-detail-login-page"]');
    expect(detail.exists()).toBe(true);
    expect(detail.text()).toContain('mk-aden-09');
    expect(detail.text()).toContain('hsprof-main');
    expect(detail.text()).toContain('Restore Original');
  });
});
