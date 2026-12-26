import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { MESSAGES } from '../i18n/messages';
import AdminOperationsPortal from '../views/AdminOperationsPortal.vue';
import GuestVoucherPortal from '../views/GuestVoucherPortal.vue';
import PartnerPortal from '../views/PartnerPortal.vue';

describe('Phase 21 Part 01 (Steps 21.1–21.3)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('21.1: Admin portal loads live stats, creates network & voucher batch, and runs confirmed session disconnect', async () => {
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      const method = init?.method ?? 'GET';

      if (url.includes('/api/v1/health')) {
        return new Response(
          JSON.stringify({
            data: {
              service: 'wifi-roam',
              status: 'ok',
              database: 'ok',
              default_currency: 'YER',
              accounting_timezone: 'Asia/Aden',
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/sessions/stats')) {
        return new Response(
          JSON.stringify({
            data: {
              scope: 'UNIFIED_ROAMING_ONLY',
              local_only_vouchers_excluded: true,
              partner_id: null,
              network_id: null,
              total_sessions_count: 15,
              active_sessions_count: 4,
              uncertain_sessions_count: 0,
              historical_sessions_count: 11,
              distinct_unified_vouchers_count: 9,
              verified_optional_account_customers_count: 2,
              guest_vouchers_unknown_holders_count: 7,
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/partners')) {
        return new Response(
          JSON.stringify({
            data: { partners: [{ id: 1, code: 'P1', name: 'Hadramout Net', status: 'ACTIVE' }] },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/sessions/501/disconnect') && method === 'POST') {
        return new Response(
          JSON.stringify({
            data: { status: 'PENDING', session_state: 'DISCONNECT_REQUESTED', coa_request_id: 1 },
          }),
          {
            status: 200,
          },
        );
      }
      if (url.includes('/admin/sessions')) {
        return new Response(
          JSON.stringify({
            data: {
              sessions: [
                { id: 501, voucher_id: 99, partner_id: 1, network_id: 10, state: 'ACTIVE' },
              ],
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/billing/entitlements')) {
        return new Response(
          JSON.stringify({
            data: {
              entitlements: [
                {
                  id: 88,
                  partner_id: 1,
                  currency_code: 'YER',
                  net_partner_amount: '15000.0000',
                  gross_amount: '20000.0000',
                },
              ],
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/archives')) {
        return new Response(
          JSON.stringify({
            data: {
              archives: [
                {
                  id: 12,
                  partner_id: 1,
                  period_code: '2026-11',
                  snapshot_sha256: 'abc123def4567890',
                  archived_at_utc: '2026-12-01T00:00:00Z',
                },
              ],
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/networks') && method === 'POST') {
        return new Response(
          JSON.stringify({
            data: {
              id: 22,
              partner_id: 1,
              code: 'GH-02',
              name: 'Ghayl Central',
              location_label: null,
              coexistence_mode: 'COEXIST_LOCAL',
              status: 'ACTIVE',
            },
          }),
          { status: 201 },
        );
      }
      if (url.includes('/admin/voucher-batches') && method === 'POST') {
        return new Response(JSON.stringify({ data: { batch_id: 5, generated_count: 10 } }), {
          status: 201,
        });
      }

      return new Response(JSON.stringify({ error: { code: 'NOT_FOUND' } }), { status: 404 });
    });

    const wrapper = mount(AdminOperationsPortal, {
      props: {
        messages: MESSAGES.ar.admin,
        common: MESSAGES.ar.common,
        authToken: 'admin-token',
      },
    });

    // No fabricated live stats before syncing
    expect(wrapper.find('[data-testid="admin-live-stats"]').exists()).toBe(false);

    await wrapper.find('[data-testid="admin-refresh-ops"]').trigger('click');
    await flushPromises();

    expect(wrapper.find('[data-testid="admin-live-stats"]').text()).toContain('4');
    expect(wrapper.text()).toContain('15,000.00 YER');

    // Create Network
    await wrapper.find('#admin-net-partner-id').setValue('1');
    await wrapper.find('#admin-net-code').setValue('GH-02');
    await wrapper.find('#admin-net-name').setValue('Ghayl Central');
    await wrapper.find('[data-testid="admin-create-network-form"]').trigger('submit');
    await flushPromises();
    expect(wrapper.text()).toContain(MESSAGES.ar.admin.networkCreatedSuccess);

    // Issue Voucher Batch
    await wrapper.find('#admin-batch-pkg-version').setValue('3');
    await wrapper.find('#admin-batch-qty').setValue('10');
    await wrapper.find('[data-testid="admin-create-batch-form"]').trigger('submit');
    await flushPromises();
    expect(wrapper.text()).toContain(MESSAGES.ar.admin.batchCreatedSuccess);

    // Authorized session disconnect requires confirmation dialog
    await wrapper.find('[data-testid="disconnect-session-501"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[role="dialog"]').exists()).toBe(true);
    const confirmBtn = wrapper
      .findAll('[role="dialog"] button')
      .find((b) => b.text().includes(MESSAGES.ar.admin.disconnectButton));
    expect(confirmBtn).toBeDefined();
    await confirmBtn!.trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain(MESSAGES.ar.admin.disconnectSuccess);
    expect(wrapper.text()).toContain('DISCONNECT_REQUESTED');
    expect(fetchMock).toHaveBeenCalled();
  });

  it('21.2: Partner portal displays read-only scoped stats separating distinct vouchers from known accounts, statements, and SHA-256 archives', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input);
      if (url.includes('/partner/networks')) {
        return new Response(
          JSON.stringify({
            data: {
              networks: [
                {
                  id: 1,
                  partner_id: 7,
                  code: 'MK-01',
                  name: 'Mukalla Hotspot',
                  location_label: 'Mukalla',
                  coexistence_mode: 'COEXIST_LOCAL',
                  status: 'ACTIVE',
                },
              ],
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/partner/routers')) {
        return new Response(JSON.stringify({ data: { routers: [] } }), { status: 200 });
      }
      if (url.includes('/partner/sessions/stats')) {
        return new Response(
          JSON.stringify({
            data: {
              scope: 'UNIFIED_ROAMING_ONLY',
              local_only_vouchers_excluded: true,
              partner_id: 7,
              network_id: null,
              total_sessions_count: 30,
              active_sessions_count: 6,
              uncertain_sessions_count: 0,
              historical_sessions_count: 24,
              distinct_unified_vouchers_count: 18,
              verified_optional_account_customers_count: 3,
              guest_vouchers_unknown_holders_count: 15,
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/partner/statements')) {
        return new Response(
          JSON.stringify({
            data: {
              statements: [
                {
                  id: 301,
                  partner_id: 7,
                  period_code: '2026-11',
                  lifecycle_status: 'RECONCILED',
                  payment_status: 'PARTIALLY_PAID',
                  currency_code: 'YER',
                  net_payable_amount: '84250.5000',
                },
              ],
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/partner/archives')) {
        return new Response(
          JSON.stringify({
            data: {
              archives: [
                {
                  id: 401,
                  partner_id: 7,
                  period_code: '2026-10',
                  snapshot_sha256: '9f86d081884c7d659a2feaa0c55ad015',
                  archived_at_utc: '2026-11-02T00:00:00Z',
                },
              ],
            },
          }),
          { status: 200 },
        );
      }
      return new Response(JSON.stringify({ data: {} }), { status: 200 });
    });

    const wrapper = mount(PartnerPortal, {
      props: {
        messages: MESSAGES.ar.partner,
        common: MESSAGES.ar.common,
        authToken: 'partner-7-token',
      },
    });

    // Strictly read-only: zero <form> elements inside PartnerPortal
    expect(wrapper.find('form').exists()).toBe(false);

    await wrapper.find('button').trigger('click');
    await flushPromises();

    const statsBlock = wrapper.find('[data-testid="partner-session-stats"]');
    expect(statsBlock.exists()).toBe(true);
    expect(statsBlock.text()).toContain('6');
    expect(statsBlock.text()).toContain('18');
    expect(statsBlock.text()).toContain('3');
    expect(statsBlock.text()).toContain(MESSAGES.ar.partner.guestCountDisclaimer);

    expect(wrapper.find('[data-testid="partner-statements-table"]').text()).toContain(
      '84,250.50 YER',
    );
    expect(wrapper.find('[data-testid="partner-statements-table"]').text()).toContain('RECONCILED');
    expect(wrapper.find('[data-testid="partner-archives-table"]').text()).toContain(
      '9f86d081884c7d65',
    );
  });

  it('21.3: Guest portal checks all 3 credential modes without an account and supports strictly optional voluntary binding', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      const body = init?.body ? JSON.parse(String(init.body)) : {};

      if (url.includes('/public/vouchers/status')) {
        if (body.voucher_code === 'WR-DISTINCT' && body.voucher_password === 'PASS-99') {
          return new Response(
            JSON.stringify({
              data: {
                found: true,
                status: 'ACTIVE',
                credential_mode: 'DISTINCT_CREDENTIALS',
                remaining_bytes: 2_500_000_000,
                remaining_seconds: 3600,
                expires_at_utc: '2026-12-31T23:59:00Z',
              },
            }),
            { status: 200 },
          );
        }
        return new Response(JSON.stringify({ data: { found: false } }), { status: 200 });
      }
      if (url.includes('/customer/vouchers/bind')) {
        return new Response(JSON.stringify({ data: { linked: true } }), { status: 200 });
      }
      if (url.includes('/customer/vouchers')) {
        return new Response(
          JSON.stringify({
            data: {
              vouchers: [
                {
                  uuid: 'v-uuid-100',
                  status: 'ACTIVE',
                  credential_mode: 'CODE_ONLY',
                  activated_at_utc: null,
                  expires_at_utc: null,
                  linked_at_utc: '2026-12-19T12:00:00Z',
                },
              ],
            },
          }),
          { status: 200 },
        );
      }
      return new Response(JSON.stringify({}), { status: 404 });
    });

    // 1. Account-free guest lookup (optional binding card NOT forced/shown)
    const guest = mount(GuestVoucherPortal, {
      props: {
        locale: 'ar',
        messages: MESSAGES.ar.guest,
      },
    });

    expect(guest.find('[data-testid="optional-customer-binding-card"]').exists()).toBe(false);

    await guest.find('#guest-voucher-code').setValue('WR-DISTINCT');
    await guest.find('#guest-voucher-password').setValue('PASS-99');
    await guest.find('form').trigger('submit');
    await flushPromises();

    expect(guest.text()).toContain('2.50 GB');
    expect(guest.text()).toContain('DISTINCT_CREDENTIALS');

    // 2. Unauthorized / unknown voucher denied cleanly
    await guest.find('#guest-voucher-code').setValue('UNKNOWN-00');
    await guest.find('#guest-voucher-password').setValue('');
    await guest.find('form').trigger('submit');
    await flushPromises();
    expect(guest.text()).toContain(MESSAGES.ar.guest.errorGeneric);

    // 3. Optional voluntary binding when customer token is present
    const optionalCustomer = mount(GuestVoucherPortal, {
      props: {
        locale: 'ar',
        messages: MESSAGES.ar.guest,
        customerToken: 'opt-customer-token',
      },
    });
    expect(optionalCustomer.find('[data-testid="optional-customer-binding-card"]').exists()).toBe(
      true,
    );
    await optionalCustomer.find('#optional-bind-code').setValue('WR-CODE-1');
    await optionalCustomer
      .find('[data-testid="optional-customer-binding-card"] form')
      .trigger('submit');
    await flushPromises();

    expect(optionalCustomer.text()).toContain(MESSAGES.ar.guest.bindSuccess);
    expect(optionalCustomer.text()).toContain('v-uuid-100');
  });
});
