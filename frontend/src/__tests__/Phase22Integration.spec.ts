import { mount, flushPromises } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import Phase22ServicesPanel from '../components/operations/Phase22ServicesPanel.vue';
import PublicWebsiteView from '../views/PublicWebsiteView.vue';
import { MESSAGES } from '../i18n/messages';

describe('Phase 22 Frontend Integration (Notifications, Exports, Print/QR, Anomalies & Public Discovery)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('loads notifications, marks unread item as read, and triggers immediate + async exports', async () => {
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      if (url.startsWith('/api/v1/notifications') && (!init?.method || init.method === 'GET')) {
        return new Response(
          JSON.stringify({
            data: {
              unread_count: 1,
              notifications: [
                {
                  id: 42,
                  category: 'SETTLEMENT',
                  title_ar: 'تم إصدار كشف التسوية الشهري',
                  title_en: 'Monthly settlement statement issued',
                  delivery_status: 'SENT',
                  read_at_utc: null,
                },
              ],
            },
          }),
          { status: 200 },
        );
      }
      if (url === '/api/v1/notifications/42/read') {
        return new Response(JSON.stringify({ data: { id: 42, read: true } }), { status: 200 });
      }
      if (url === '/api/v1/exports/reports/usage') {
        return new Response(
          JSON.stringify({
            data: {
              job_id: 9,
              job_uuid: 'job-uuid-009',
              report_type: 'usage',
              format: 'PDF',
              row_count: 14,
              content_sha256: 'abc123sha256',
              file_name: 'usage-report.pdf',
              mime_type: 'application/pdf',
              expires_at_utc: '2026-12-20T18:00:00Z',
              download_token: 'tok-xyz',
              download_path: '/api/v1/exports/jobs/job-uuid-009/download?token=tok-xyz',
              totals: {},
            },
          }),
          { status: 201 },
        );
      }
      if (url === '/api/v1/exports/reports/usage/async') {
        return new Response(
          JSON.stringify({
            data: {
              job_id: 10,
              job_uuid: 'async-job-010',
              status: 'QUEUED',
              queue_name: 'reports',
              attempt_count: 0,
              deduplicated: false,
            },
          }),
          { status: 202 },
        );
      }
      if (url === '/api/v1/exports/jobs/async-job-010') {
        return new Response(
          JSON.stringify({
            data: {
              job_id: 10,
              job_uuid: 'async-job-010',
              report_type: 'usage',
              format: 'PDF',
              queue_name: 'reports',
              status: 'COMPLETED',
              attempt_count: 1,
              row_count: 14,
              content_sha256: 'asyncsha256',
            },
          }),
          { status: 200 },
        );
      }
      return new Response(JSON.stringify({ data: {} }), { status: 200 });
    });

    const wrapper = mount(Phase22ServicesPanel, {
      props: {
        authToken: 'admin-token',
        locale: 'ar',
        services: MESSAGES.ar.services,
        common: MESSAGES.ar.common,
      },
    });

    await wrapper.get('[data-testid="load-notifications-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('تم إصدار كشف التسوية الشهري');
    expect(wrapper.get('[data-testid="unread-notifications-badge"]').text()).toContain('1');

    await wrapper.get('[data-testid="mark-read-42"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="unread-notifications-badge"]').text()).toContain('0');

    await wrapper.get('[data-testid="export-immediate-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="immediate-export-result"]').text()).toContain(
      'usage-report.pdf',
    );
    expect(wrapper.get('[data-testid="export-download-link"]').attributes('href')).toBe(
      '/api/v1/exports/jobs/job-uuid-009/download?token=tok-xyz',
    );

    await wrapper.get('[data-testid="export-async-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="async-export-status"]').text()).toContain('QUEUED');

    await wrapper.get('[data-testid="export-status-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="async-export-status"]').text()).toContain('COMPLETED');
    expect(fetchMock).toHaveBeenCalled();
  });

  it('generates voucher print sheet and loads operations anomalies with zero-float formatting', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input);
      if (url === '/api/v1/vouchers/print') {
        return new Response(
          JSON.stringify({
            data: {
              batch_id: 5,
              batch_code: 'BATCH-2026-05',
              template: 'STANDARD_GRID_A4',
              credential_mode: 'CODE_ONLY',
              voucher_count: 25,
              cards: [],
              html: '<html></html>',
              pdf_base64: 'JVBERi0=',
              content_sha256: 'printsha256',
            },
          }),
          { status: 200 },
        );
      }
      if (url.startsWith('/api/v1/operations/anomalies')) {
        return new Response(
          JSON.stringify({
            data: {
              source_engine: 'phase_17_9_billing_anomaly_holds',
              duplicate_engine_created: false,
              automatic_payout_release_permitted: false,
              can_review_and_release: true,
              summary: {
                active_holds_count: 2,
                active_held_partner_amount: '4500.2500',
                released_holds_count: 1,
                corrected_holds_count: 0,
                operational_flagged_signals_count: 3,
              },
              holds: [
                {
                  id: 7,
                  partner_id: 1,
                  partner_name: 'Mukalla Net',
                  reason_code: 'COUNTER_REGRESSION',
                  held_net_partner_amount: '2500.2500',
                  status: 'ACTIVE_HOLD',
                },
              ],
            },
          }),
          { status: 200 },
        );
      }
      return new Response(JSON.stringify({ data: {} }), { status: 200 });
    });

    const wrapper = mount(Phase22ServicesPanel, {
      props: {
        authToken: 'admin-token',
        locale: 'en',
        services: MESSAGES.en.services,
        common: MESSAGES.en.common,
      },
    });

    await wrapper.get('[data-testid="print-batch-id-input"] input').setValue('5');
    await wrapper.get('[data-testid="print-vouchers-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="voucher-print-result"]').text()).toContain('BATCH-2026-05');
    expect(wrapper.get('[data-testid="voucher-print-result"]').text()).toContain('printsha256');

    await wrapper.get('[data-testid="load-anomalies-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('4,500.25 YER');
    expect(wrapper.text()).toContain('Mukalla Net');
  });

  it('queries public discovery networks on PublicWebsiteView', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url =
        typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;
      if (url.includes('/public/landing-theme')) {
        return new Response(
          JSON.stringify({
            data: {
              theme: {
                theme_id: 'wifi-roam-default',
                hero_from: '#0f172a',
                hero_to: '#1e3a8a',
                accent_color: '#2563eb',
              },
            },
          }),
          { status: 200 },
        );
      }

      if (url.includes('/public/discovery')) {
        return new Response(
          JSON.stringify({
            data: {
              release_scope: 'APPROVED_ACTIVE_NETWORKS_ONLY',
              networks_count: 1,
              networks: [
                {
                  network_code: 'NET-GHB-01',
                  network_name: 'Ghayl Center Wi-Fi',
                  location_label: 'Ghayl Bawazir',
                  partner_name_ar: 'شبكة غيل باوزير',
                  partner_name_en: 'Ghayl Bawazir Network',
                },
              ],
            },
          }),
          { status: 200 },
        );
      }

      return new Response(JSON.stringify({ data: {} }), { status: 200 });
    });

    const wrapper = mount(PublicWebsiteView, {
      props: { locale: 'ar' },
    });

    await wrapper.get('[data-testid="public-discovery-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="public-discovery-results"]').text()).toContain('NET-GHB-01');
    expect(wrapper.get('[data-testid="public-discovery-results"]').text()).toContain(
      'شبكة غيل باوزير',
    );
  });
});
