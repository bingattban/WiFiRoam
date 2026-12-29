import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { afterEach, describe, expect, it, vi } from 'vitest';
import App from '../App.vue';
import MonitorSection from '../portals/admin/components/monitor/MonitorSection.vue';
import SupportSection from '../portals/admin/components/support/SupportSection.vue';
import { createAppRouter } from '../router';
import PublicWebsiteView from '../portals/public/PublicWebsiteView.vue';

describe('Phase 21 Part 03 (Steps 21.7–21.9)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('21.7: SupportSection investigates vouchers/NAS/accounting with privacy scope and denies unauthorized access', async () => {
    const denied = mount(SupportSection, {
      props: {
        authToken: 'unauth-token',
        canAccessSupport: false,
      },
    });
    expect(denied.find('[role="alert"]').text()).toContain('Support access denied');

    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input);
      if (url.includes('/admin/vouchers')) {
        return new Response(
          JSON.stringify({
            data: {
              vouchers: [
                { id: 1, uuid: 'v-redacted-001', status: 'ACTIVE', credential_mode: 'CODE_ONLY' },
              ],
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/sessions')) {
        return new Response(
          JSON.stringify({
            data: {
              sessions: [
                { id: 88, voucher_id: 1, partner_id: 1, network_id: 2, state: 'UNCERTAIN' },
              ],
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/accounting/diagnostics')) {
        return new Response(
          JSON.stringify({
            data: {
              diagnostics: {
                unresolved_sessions: [
                  { session_id: 1, state: 'UNCERTAIN', reason_code: 'MISSING_STOP_OR_STALE' },
                  { session_id: 2, state: 'STALE', reason_code: 'MISSING_STOP_OR_STALE' },
                ],
                suspicious_observations: [],
                reconciliation: { discrepancy_bytes: 0, is_consistent: true },
              },
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/routers/7/diagnostics')) {
        return new Response(
          JSON.stringify({
            data: {
              router_id: 7,
              nas_identifier: 'mk-ghayl-07',
              availability_state: 'OFFLINE',
              last_verified_contact_utc: '2026-12-19T00:00:00Z',
              status: 'ACTIVE',
            },
          }),
          { status: 200 },
        );
      }
      return new Response(JSON.stringify({ data: {} }), { status: 200 });
    });

    const support = mount(SupportSection, {
      props: {
        authToken: 'support-token',
        canAccessSupport: true,
        canMutateSession: false,
      },
    });

    await support.find('[data-testid="support-refresh-btn"]').trigger('click');
    await flushPromises();

    expect(support.find('[data-testid="support-accounting-diag"]').text()).toContain('2');
    expect(support.find('[data-testid="support-vouchers-table"]').text()).toContain(
      'v-redacted-001',
    );
    // Without canMutateSession, disconnect/reconcile buttons are hidden
    expect(support.find('[data-testid="support-reconcile-88"]').exists()).toBe(false);

    await support.find('#support-router-id').setValue('7');
    await support.find('[data-testid="support-router-check-btn"]').trigger('click');
    await flushPromises();
    expect(support.find('[data-testid="support-router-result"]').text()).toContain('mk-ghayl-07');
    expect(support.find('[data-testid="support-router-result"]').text()).toContain('OFFLINE');
  });

  it('21.8: MonitorSection reports real offline/error status instead of mock green and flags stale vs current telemetry', async () => {
    const staleDate = new Date(Date.now() - 60 * 60 * 1000).toISOString();
    const freshDate = new Date().toISOString();

    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input);
      if (url.includes('/api/v1/health')) {
        return new Response(JSON.stringify({ error: 'DB_DOWN' }), { status: 503 });
      }
      if (url.includes('/admin/routers')) {
        return new Response(
          JSON.stringify({
            data: {
              routers: [
                {
                  id: 1,
                  partner_id: 1,
                  network_id: 1,
                  nas_identifier: 'mk-live-01',
                  routeros_generation: 'v7',
                  vpn_transport_type: 'wireguard',
                  status: 'ACTIVE',
                  availability_state: 'ONLINE',
                  last_verified_contact_utc: freshDate,
                },
                {
                  id: 2,
                  partner_id: 1,
                  network_id: 1,
                  nas_identifier: 'mk-stale-02',
                  routeros_generation: 'v6',
                  vpn_transport_type: 'l2tp',
                  status: 'ACTIVE',
                  availability_state: 'OFFLINE',
                  last_verified_contact_utc: staleDate,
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
      props: {
        authToken: 'ops-token',
      },
    });

    await monitor.find('[data-testid="monitor-refresh-btn"]').trigger('click');
    await flushPromises();

    // Must show OFFLINE / ERROR, never mock green
    expect(monitor.find('[data-testid="monitor-app-health"]').text()).toContain('OFFLINE / ERROR');
    expect(monitor.find('[data-testid="monitor-backup-status"]').text()).toContain('UNVERIFIED');

    const tableText = monitor.find('[data-testid="monitor-routers-table"]').text();
    expect(tableText).toContain('VERIFIED_CURRENT');
    expect(tableText).toContain('STALE');
  });

  it('21.9: PublicWebsiteView renders bilingual public info, routes anonymous visitor to guest lookup, and hides admin records', async () => {
    const arSite = mount(PublicWebsiteView, { props: { locale: 'ar' } });
    expect(arSite.text()).toContain('تجوال واي فاي');
    expect(arSite.text()).toContain('بدون حساب إلزامي');

    const enSite = mount(PublicWebsiteView, { props: { locale: 'en' } });
    expect(enSite.text()).toContain('Wi-Fi Roam');
    expect(enSite.text()).toContain('No Account Required');

    const router = createAppRouter(true);
    await router.push('/website');
    await router.isReady();

    const app = mount(App, {
      global: {
        plugins: [createPinia(), router],
      },
    });

    expect(app.find('[data-testid="public-website-view"]').exists()).toBe(true);
    expect(app.find('[data-testid="central-finance-card"]').exists()).toBe(false);
    expect(app.find('[data-testid="identity-admin-card"]').exists()).toBe(false);

    await app.find('[data-testid="public-check-voucher-cta"]').trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.name).toBe('guest');
  });
});
