import { mount, flushPromises } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import Phase22ServicesPanel from '../portals/admin/components/operations/Phase22ServicesPanel.vue';
import PublicWebsiteView from '../portals/public/PublicWebsiteView.vue';
import { MESSAGES } from '../i18n/messages';
import { fetchVerifiedExportFile, type ScopedExportResponse } from '../api/client';

describe('Phase 22 Frontend Integration (Notifications, Exports, Print/QR, Anomalies & Public Discovery)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('loads notifications, marks unread item as read, and triggers immediate + async exports', async () => {
    const fileBytes = new TextEncoder().encode('PDF fixture');
    const digest = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', fileBytes)))
      .map((byte) => byte.toString(16).padStart(2, '0'))
      .join('');
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
    const createURL = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:verified-export');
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
      if (url === '/api/v1/exports/reports/consumption') {
        return new Response(
          JSON.stringify({
            data: {
              job_id: 9,
              job_uuid: 'job-uuid-009',
              report_type: 'consumption',
              format: 'PDF',
              row_count: 14,
              content_sha256: digest,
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
      if (url === '/api/v1/exports/jobs/job-uuid-009/download') {
        expect(new Headers(init?.headers).get('X-Export-Download-Token')).toBe('tok-xyz');
        expect(new Headers(init?.headers).get('Authorization')).toBe('Bearer admin-token');
        expect(init?.cache).toBe('no-store');
        return new Response(fileBytes, {
          status: 200,
          headers: { 'Content-Type': 'application/pdf', 'X-Content-SHA256': digest },
        });
      }
      if (url === '/api/v1/exports/reports/consumption/async') {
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
      if (url === '/api/v1/exports/jobs/async-job-010/download-ticket') {
        expect(init?.method).toBe('POST');
        expect(new Headers(init?.headers).get('Authorization')).toBe('Bearer admin-token');
        return new Response(
          JSON.stringify({
            data: {
              job_uuid: 'async-job-010',
              download_token: 'rotated-ticket',
              content_sha256: digest,
              file_name: 'scheduled-report.pdf',
              mime_type: 'application/pdf',
              expires_at_utc: '2027-01-01T00:00:00Z',
            },
          }),
          { status: 200 },
        );
      }
      if (url === '/api/v1/exports/jobs/async-job-010/download') {
        expect(new Headers(init?.headers).get('X-Export-Download-Token')).toBe('rotated-ticket');
        expect(new Headers(init?.headers).get('Authorization')).toBe('Bearer admin-token');
        return new Response(fileBytes, {
          status: 200,
          headers: { 'Content-Type': 'application/pdf', 'X-Content-SHA256': digest },
        });
      }
      if (url === '/api/v1/exports/jobs/async-job-010') {
        return new Response(
          JSON.stringify({
            data: {
              job_id: 10,
              job_uuid: 'async-job-010',
              report_type: 'consumption',
              format: 'PDF',
              queue_name: 'reports',
              status: 'COMPLETED',
              attempt_count: 1,
              row_count: 14,
              content_sha256: digest,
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

    const reportSelect = wrapper.get('#phase22-export-report-type');
    expect(reportSelect.findAll('option').map((o) => o.attributes('value'))).toEqual([
      'consumption',
      'user_activity',
      'sessions',
    ]);
    await wrapper.setProps({ canAccessFinance: true });
    expect(reportSelect.findAll('option').map((o) => o.attributes('value'))).toContain(
      'statements',
    );
    await wrapper.setProps({ canAccessFinance: false });

    await wrapper.get('[data-testid="export-immediate-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="immediate-export-result"]').text()).toContain(
      'usage-report.pdf',
    );
    await wrapper.get('[data-testid="export-download-link"]').trigger('click');
    await flushPromises();
    await vi.waitFor(() => expect(click).toHaveBeenCalledTimes(1));
    expect(
      fetchMock.mock.calls.some(
        ([input]) => String(input) === '/api/v1/exports/jobs/job-uuid-009/download',
      ),
    ).toBe(true);
    expect(createURL).toHaveBeenCalledTimes(1);

    await wrapper.get('[data-testid="export-async-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="async-export-status"]').text()).toContain('QUEUED');

    await wrapper.get('[data-testid="export-status-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="async-export-status"]').text()).toContain('COMPLETED');
    await wrapper.get('[data-testid="async-export-download"]').trigger('click');
    await flushPromises();
    await vi.waitFor(() => expect(click).toHaveBeenCalledTimes(2));
    expect(
      fetchMock.mock.calls.some(
        ([input]) => String(input) === '/api/v1/exports/jobs/async-job-010/download',
      ),
    ).toBe(true);
    expect(fetchMock).toHaveBeenCalled();
  });

  it('passes the same date and currency filters to immediate and scheduled exports', async () => {
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      if (String(input) === '/api/v1/exports/reports/statements') {
        return new Response('', { status: 422 });
      }
      return new Response(
        JSON.stringify({
          data: {
            job_id: 12,
            job_uuid: 'job-12',
            status: 'QUEUED',
            queue_name: 'reports',
            attempt_count: 0,
            deduplicated: false,
          },
        }),
        { status: 202 },
      );
    });
    const wrapper = mount(Phase22ServicesPanel, {
      props: { authToken: 'admin-token', locale: 'ar', canAccessFinance: true },
    });
    await wrapper.get('#phase22-export-report-type').setValue('statements');
    await wrapper.get('#phase22-export-date-from').setValue('2026-12-01');
    await wrapper.get('#phase22-export-date-to').setValue('2026-12-30');
    await wrapper.get('#phase22-export-currency').setValue('SAR');
    await wrapper.get('[data-testid="export-immediate-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('10000');
    await wrapper.get('[data-testid="export-async-btn"]').trigger('click');
    await flushPromises();
    const requests = fetchMock.mock.calls.filter(([url]) =>
      String(url).startsWith('/api/v1/exports/reports/statements'),
    );
    expect(requests).toHaveLength(2);
    for (const [, init] of requests) {
      expect(JSON.parse(String(init?.body))).toMatchObject({
        currency_code: 'SAR',
        date_from: '2026-12-01',
        date_to: '2026-12-30',
      });
    }
    await wrapper.setProps({ canAccessFinance: false });
    expect(wrapper.find('#phase22-export-currency').exists()).toBe(false);
    wrapper.unmount();
  });

  it('rejects revoked access and modified export bytes rather than downloading them', async () => {
    const data = new TextEncoder().encode('Original');
    const digest = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', data)))
      .map((b) => b.toString(16).padStart(2, '0'))
      .join('');
    const receipt: ScopedExportResponse = {
      job_id: 81,
      job_uuid: 'job-81',
      report_type: 'statements',
      format: 'XLSX',
      row_count: 1,
      content_sha256: digest,
      file_name: 'settlement.xlsx',
      mime_type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
      expires_at_utc: '2027-01-01T00:00:00Z',
      download_token: 'signed-token',
      download_path: 'https://untrusted.invalid/download',
      totals: {},
    };
    const mock = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(new Response('', { status: 403 }))
      .mockResolvedValueOnce(
        new Response('Modified', {
          status: 200,
          headers: { 'Content-Type': receipt.mime_type, 'X-Content-SHA256': digest },
        }),
      );
    await expect(fetchVerifiedExportFile('token', receipt)).rejects.toThrow('HTTP_403');
    await expect(fetchVerifiedExportFile('token', receipt)).rejects.toThrow(
      'EXPORT_INTEGRITY_MISMATCH',
    );
    expect(mock.mock.calls.map(([path]) => String(path))).toEqual([
      '/api/v1/exports/jobs/job-81/download',
      '/api/v1/exports/jobs/job-81/download',
    ]);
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
    vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(
      new Response(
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
      ),
    );

    const wrapper = mount(PublicWebsiteView, {
      props: { locale: 'ar' },
    });

    // The Stitch layout uses a semantic submit form (also supports keyboard submission).
    expect(wrapper.get('[data-testid="public-discovery-btn"]').attributes('type')).toBe('submit');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(wrapper.get('[data-testid="public-discovery-results"]').text()).toContain('NET-GHB-01');
    expect(wrapper.get('[data-testid="public-discovery-results"]').text()).toContain(
      'شبكة غيل باوزير',
    );
  });
});
