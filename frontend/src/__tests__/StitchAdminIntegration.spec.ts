import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import AdminOperationsPortal from '../portals/admin/AdminOperationsPortal.vue';
import RouterProvisioningPanel from '../portals/admin/components/admin/RouterProvisioningPanel.vue';
import BackupAndRecoveryPanel from '../portals/admin/components/admin/BackupAndRecoveryPanel.vue';
import MonitorSection from '../portals/admin/components/monitor/MonitorSection.vue';
import { MESSAGES } from '../i18n/messages';

const response = (data: unknown, status = 200) =>
  new Response(JSON.stringify({ data }), { status });

const network = {
  id: 21,
  partner_id: 3,
  name: 'Aden Network',
  code: 'ADN-01',
  location_label: 'Aden',
  coexistence_mode: 'LOCAL_HOTSPOT_USERS',
  status: 'ACTIVE',
};
const router = {
  id: 61,
  partner_id: 3,
  network_id: 21,
  nas_identifier: 'aden-nas-01',
  nas_vpn_ip: '10.250.0.61',
  routeros_generation: 'V7',
  vpn_transport_type: 'WIREGUARD',
  status: 'ACTIVE',
  availability_state: 'UNKNOWN',
  last_verified_contact_utc: null,
};

describe('Stitch admin screens connected to the current backend contract', () => {
  afterEach(() => vi.restoreAllMocks());

  it('uses the admin shell, real registry data, PATCH edit and accepted-session counters', async () => {
    let currentNetwork = { ...network };
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      if (url.endsWith('/health')) {
        return response({ service: 'wifi-roam', status: 'ok', database: 'ok' });
      }
      if (url.endsWith('/admin/sessions/stats')) {
        return response({ active_sessions_count: 1, distinct_unified_vouchers_count: 1 });
      }
      if (url.endsWith('/admin/partners')) {
        return response({
          partners: [
            { id: 3, display_name_en: 'Owner 3', legal_name: 'Owner 3', status: 'ACTIVE' },
          ],
        });
      }
      if (url.endsWith('/admin/sessions')) {
        return response({
          sessions: [
            {
              id: 701,
              voucher_uuid: 'voucher-reference-701',
              network_id: 21,
              network_name: currentNetwork.name,
              state: 'ACTIVE',
              last_accepted_octets: 2500000000,
              last_accepted_seconds: 3600,
              started_at_utc: '2026-12-24 00:00:00',
            },
          ],
        });
      }
      if (url.endsWith('/partner/networks')) return response({ networks: [currentNetwork] });
      if (url.endsWith('/admin/routers')) return response({ routers: [router] });
      if (url.endsWith('/admin/networks/21')) {
        expect(init?.method).toBe('PATCH');
        expect(JSON.parse(String(init?.body))).toEqual({
          name: 'Aden Updated',
          location_label: 'Aden',
          coexistence_mode: 'LOCAL_HOTSPOT_USERS',
        });
        currentNetwork = { ...currentNetwork, name: 'Aden Updated' };
        return response({ network: currentNetwork });
      }
      return response({}, 404);
    });
    const wrapper = mount(AdminOperationsPortal, {
      props: {
        messages: MESSAGES.en.admin,
        common: MESSAGES.en.common,
        locale: 'en',
        authToken: 'admin',
        activeSection: 'operations',
        canAccessFinance: false,
        // This fixture verifies authorized session counters; separate role tests cover denial.
        canAccessMonitor: true,
        canReadMonitorMetrics: false,
        canReadMonitorBackups: false,
        canAccessSupport: false,
        canManageIdentity: false,
      },
    });
    expect(wrapper.get('[data-testid="admin-section-nav"]').attributes('class')).toContain(
      'lg:flex-col',
    );
    expect(wrapper.find('[data-testid="admin-live-stats"]').exists()).toBe(false);
    await wrapper.get('[data-testid="admin-refresh-ops"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="admin-network-inventory"]').text()).toContain('Owner 3');
    expect(wrapper.text()).toContain('2.50 GB');
    await wrapper.get('#admin-network-search').setValue('not-present');
    expect(wrapper.get('[data-testid="admin-network-inventory"]').text()).not.toContain('ADN-01');
    await wrapper.get('#admin-network-search').setValue('ADN-01');
    await wrapper.get('[data-testid="admin-network-details-21"]').trigger('click');
    expect(wrapper.get('[data-testid="admin-network-detail"]').text()).toContain('aden-nas-01');
    await wrapper.get('[data-testid="admin-network-edit-21"]').trigger('click');
    expect(wrapper.get('#admin-net-code').attributes('disabled')).toBeDefined();
    await wrapper.get('#admin-net-name').setValue('Aden Updated');
    await wrapper.get('[data-testid="admin-create-network-form"]').trigger('submit');
    await flushPromises();
    expect(wrapper.get('[data-testid="admin-network-inventory"]').text()).toContain('Aden Updated');
    expect(
      fetchMock.mock.calls.filter(([url]) => String(url).endsWith('/admin/networks/21')),
    ).toHaveLength(1);
  });

  it('filters router registry and distinguishes unverified observation from registration', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input);
      if (url.endsWith('/partner/networks')) return response({ networks: [network] });
      if (url.endsWith('/admin/routers')) return response({ routers: [router] });
      if (url.endsWith('/admin/routers/61/diagnostics')) {
        return response({
          router_id: 61,
          nas_identifier: router.nas_identifier,
          availability_state: 'UNKNOWN',
          last_verified_contact_utc: null,
        });
      }
      return response({}, 404);
    });
    const wrapper = mount(RouterProvisioningPanel, { props: { authToken: 'admin', locale: 'en' } });
    await wrapper.get('[data-testid="router-inventory-sync"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="router-inventory"]').text()).toContain('UNKNOWN');
    await wrapper.get('#admin-router-version').setValue('V6');
    expect(wrapper.get('[data-testid="router-inventory"]').text()).not.toContain('aden-nas-01');
    await wrapper.get('#admin-router-version').setValue('V7');
    await wrapper.get('[data-testid="router-inventory-details-61"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="router-inventory-diagnostics"]').text()).toContain(
      'does not prove subscriber internet connectivity',
    );
    expect(wrapper.get('[data-testid="router-inventory-diagnostics"]').text()).toContain('UNKNOWN');
  });

  it('separates local verified backup from OAuth connection and filters its archive', async () => {
    const status = {
      policy: {
        auto_enabled: true,
        interval_hours: 6,
        max_retained_snapshots: 20,
        binlog_shipping_interval_minutes: 15,
        rpo_target_minutes: 15,
        rto_target_minutes: 60,
      },
      google_drive: { status: 'CONNECTED', quota_unknown: true, quota_available_bytes: null },
      retained_verified_count: 1,
      snapshots: [
        {
          id: 1,
          filename: 'local-verified.enc',
          local_status: 'VERIFIED',
          local_sha256: 'f'.repeat(64),
          external_status: 'PENDING',
          size_bytes: 1000000,
          is_retained: true,
          started_at_utc: '2026-12-24T03:00:00Z',
        },
      ],
    };
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(response(status));
    const wrapper = mount(BackupAndRecoveryPanel, { props: { authToken: 'admin', locale: 'en' } });
    expect(wrapper.get('[data-testid="backup-overview"]').text()).toContain('Unverified');
    await wrapper.get('[data-testid="backup-refresh-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="backup-overview"]').text()).toContain(
      'No verified external copy',
    );
    expect(wrapper.text()).toContain('local-verified.enc');
    await wrapper.get('#backup-snapshot-filter').setValue('EXTERNAL');
    expect(wrapper.text()).not.toContain('local-verified.enc');
    expect(wrapper.text()).toContain('No matching backup snapshots');
  });

  it('uses actual alert evidence and category filters; unavailable evidence is not green', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      if (String(input).endsWith('/admin/monitoring/metrics')) {
        return response({
          observed_at_utc: '2026-12-24T03:00:00Z',
          alerts: [
            {
              code: 'RADIUS_TEST',
              severity: 'critical',
              message: 'Synthetic critical alert',
              category: 'RADIUS',
            },
            {
              code: 'BACKUP_TEST',
              severity: 'warning',
              message: 'Synthetic backup warning',
              category: 'BACKUP',
            },
          ],
        });
      }
      return response({}, 503);
    });
    const wrapper = mount(MonitorSection, { props: { authToken: 'admin', locale: 'en' } });
    await wrapper.get('[data-testid="monitor-refresh-btn"]').trigger('click');
    await flushPromises();
    const alerts = wrapper.get('[data-testid="monitor-active-alerts"]');
    expect(alerts.text()).toContain('RADIUS_TEST');
    await wrapper.get('#monitor-alert-severity').setValue('warning');
    expect(alerts.text()).not.toContain('RADIUS_TEST');
    expect(alerts.text()).toContain('BACKUP_TEST');
    expect(wrapper.get('[data-testid="monitor-app-health"]').text()).toContain('OFFLINE / ERROR');
  });
});
