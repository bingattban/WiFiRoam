import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, describe, expect, it, vi } from 'vitest';
import App from '../App.vue';
import { createAppRouter } from '../router';
import { useSessionStore } from '../stores/sessionStore';

describe('Phase 21 Part 04 (Steps 21.10–21.11)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('21.10 (A42): enforces role-segmented unified administration — support denied finance, partner denied central admin', async () => {
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(
      new Response(JSON.stringify({ error: { code: 'TEST_API_UNAVAILABLE' } }), {
        status: 503,
        headers: { 'Content-Type': 'application/json' },
      }),
    );

    const pinia = createPinia();
    setActivePinia(pinia);
    const session = useSessionStore();
    const router = createAppRouter(true);

    // 1. Partner owner trying to enter Central Administration -> DENIED
    session.setAuthenticatedSession('partner-token', ['partner_owner'], '7');
    await router.push('/admin');
    await router.isReady();

    const app = mount(App, {
      global: {
        plugins: [pinia, router],
      },
    });

    expect(app.find('[data-testid="admin-access-denied"]').exists()).toBe(true);
    expect(app.find('[data-testid="central-finance-card"]').exists()).toBe(false);

    // 2. Support agent enters Unified Administration -> allowed Support, DENIED Finance
    session.setAuthenticatedSession('support-token', ['support_agent']);
    await router.push('/admin/support');
    await flushPromises();
    expect(app.find('[data-testid="admin-access-denied"]').exists()).toBe(false);
    expect(app.find('[data-testid="support-section-card"]').exists()).toBe(true);

    expect(app.find('[data-admin-section="finance"]').exists()).toBe(false);
    await router.push('/admin/finance');
    await flushPromises();
    expect(router.currentRoute.value.name).toBe('admin-finance');
    expect(app.find('[data-testid="central-finance-card"]').text()).toContain(
      'الوصول المالي مرفوض',
    );

    expect(app.find('[data-testid="finance-refresh-btn"]').exists()).toBe(false);
    expect(app.find('[data-testid="finance-payment-form"]').exists()).toBe(false);

    // 3. Super Admin switches across Operations, Finance, Support, Monitor, Identity in one app
    session.setAuthenticatedSession('super-admin-token', ['super_admin']);
    await router.push('/admin/finance');
    await flushPromises();
    expect(app.find('[data-testid="central-finance-card"]').text()).not.toContain(
      'الوصول المالي مرفوض',
    );
    expect(app.find('[data-testid="finance-refresh-btn"]').exists()).toBe(true);

    await app.find('[data-admin-section="monitor"]').trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.name).toBe('admin-monitor');
    expect(app.find('[data-testid="monitor-section-card"]').exists()).toBe(true);
  });

  it('21.11: exercises end-to-end Admin -> Voucher Batch -> Guest Balance -> Partner Statement -> Finance Trial Balance journey', async () => {
    let fundingApproved = false;
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      const method = init?.method ?? 'GET';

      if (url.includes('/funding-approval') && method === 'POST') {
        expect(JSON.parse(String(init?.body))).toEqual({
          external_reference: 'TEST-FUNDING',
          verified_total_amount: '5000',
          funds_received_and_not_previously_recorded: true,
        });
        fundingApproved = true;
        return new Response(JSON.stringify({ data: { approval: { batch_id: 99 } } }), {
          status: 200,
        });
      }
      if (url.includes('/admin/voucher-stock')) {
        const counts = fundingApproved ? { READY_UNUSED: 5 } : { PENDING_APPROVAL: 5 };
        return new Response(
          JSON.stringify({
            data: {
              total: 5,
              activated: 0,
              used: 0,
              counts,
              page: 1,
              last_page: 1,
              vouchers: [],
              batches: [
                {
                  id: 99,
                  batch_code: 'WFR-TEST',
                  package_version_id: 1,
                  quantity: 5,
                  currency_code: 'YER',
                  counts,
                  valid_approval: fundingApproved ? 99 : null,
                  approved_at_utc: fundingApproved ? '2026-12-21' : null,
                  total_amount: fundingApproved ? '5000.0000' : null,
                },
              ],
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/voucher-batches') && method === 'POST') {
        return new Response(JSON.stringify({ data: { batch_id: 99, generated_count: 5 } }), {
          status: 201,
        });
      }
      if (url.includes('/admin/packages') && method === 'GET') {
        return new Response(JSON.stringify({ data: { packages: [] } }), { status: 200 });
      }
      if (url.includes('/public/vouchers/status')) {
        return new Response(
          JSON.stringify({
            data: {
              found: true,
              status: 'ACTIVE',
              credential_mode: 'CODE_ONLY',
              remaining_bytes: 5_000_000_000,
              remaining_seconds: 7200,
              expires_at_utc: null,
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/partner/networks')) {
        return new Response(
          JSON.stringify({
            data: {
              networks: [
                {
                  id: 1,
                  partner_id: 7,
                  code: 'E2E-01',
                  name: 'E2E Partner Net',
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
      if (url.includes('/partner/statements')) {
        return new Response(
          JSON.stringify({
            data: {
              statements: [
                {
                  id: 500,
                  partner_id: 7,
                  period_code: '2026-12',
                  lifecycle_status: 'OPEN',
                  payment_status: 'UNPAID',
                  currency_code: 'YER',
                  net_payable_amount: '12500.0000',
                },
              ],
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/ledger/trial-balance')) {
        return new Response(
          JSON.stringify({
            data: {
              trial_balance: {
                currency_code: 'YER',
                total_debits: '12500.0000',
                total_credits: '12500.0000',
                is_balanced: true,
              },
            },
          }),
          { status: 200 },
        );
      }
      return new Response(
        JSON.stringify({ data: { accounts: [], entries: [], tariffs: [], archives: [] } }),
        { status: 200 },
      );
    });

    const pinia = createPinia();
    setActivePinia(pinia);
    const session = useSessionStore();
    const router = createAppRouter(true);

    // Step 1: Super Admin issues voucher batch
    session.setAuthenticatedSession('super-admin-token', ['super_admin']);
    await router.push('/admin/operations');
    await router.isReady();

    const app = mount(App, { global: { plugins: [pinia, router] } });
    await app.find('#admin-batch-pkg-version').setValue('1');
    await app.find('#admin-batch-qty').setValue('5');
    await app.find('[data-testid="admin-create-batch-form"]').trigger('submit');
    await flushPromises();
    expect(app.text()).toContain('تم إصدار دفعة الكروت بنجاح.');
    await app.find('[data-testid="stock-select-batch"]').trigger('click');
    await app.find('#stock-proof-reference').setValue('TEST-FUNDING');
    await app.find('#stock-funding-total').setValue('5000');
    await app.find('#stock-confirm-funding').setValue(true);
    await app.find('[data-testid="stock-approval-form"]').trigger('submit');
    await flushPromises();
    expect(fundingApproved).toBe(true);

    // Step 2: Logout -> Guest checks voucher without any account
    session.logout();
    await router.push('/guest');
    await flushPromises();
    await app.find('#guest-voucher-code').setValue('WR-E2E-001');
    await app.find('form').trigger('submit');
    await flushPromises();
    expect(app.text()).toContain('5.00 GB');

    // Step 3: Partner signs in -> views read-only statement
    session.setAuthenticatedSession('partner-7-token', ['partner_owner'], '7');
    await router.push('/partner');
    await flushPromises();
    await app.find('[data-testid="partner-sync-btn"]').trigger('click');
    await flushPromises();
    expect(app.find('[data-testid="partner-statements-table"]').text()).toContain('12,500.00 YER');

    // Step 4: Finance Admin switches in -> verifies balanced trial balance
    session.setAuthenticatedSession('finance-token', ['finance_admin']);
    await router.push('/admin/finance');
    await flushPromises();
    await app.find('[data-testid="finance-refresh-btn"]').trigger('click');
    await flushPromises();
    const trial = app.get('[data-testid="finance-trial-balance"]');
    expect(trial.text()).toContain('متوازن');
    expect(trial.text()).not.toContain('غير متوازن');
    expect(trial.text().match(/12,500\.00 YER/g)).toHaveLength(2);
  });
});
