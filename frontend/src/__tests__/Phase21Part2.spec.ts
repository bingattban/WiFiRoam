import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import FinanceSection from '../portals/admin/components/finance/FinanceSection.vue';
import { MESSAGES } from '../i18n/messages';
import AgentPortal from '../portals/agent-disabled/AgentPortal.vue';

describe('Phase 21 Part 02 (Steps 21.4–21.6)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  it('21.4: Agent portal loads own stock/sales/commissions, prints customer receipt reference, and denies unauthorized agent access', async () => {
    // Happy DOM no longer implements the browser print dialog.
    const printSpy = vi.fn();
    vi.stubGlobal('print', printSpy);

    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({
            data: {
              agent: {
                id: 14,
                agent_code: 'AGT-14',
                display_name: 'Al-Amal POS',
                status: 'ACTIVE',
                currency_code: 'YER',
              },
              inventory_summary: { allocated_count: 25, sold_count: 10, cancelled_count: 0 },
              sales_summary: { orders_count: 10, gross_sales_total: '15000.0000' },
              commission_summary: {
                earned_unpaid_total: '1200.0000',
                paid_total: '300.0000',
                reversed_total: '0.0000',
              },
              inventory: [
                {
                  id: 1,
                  voucher_id: 901,
                  batch_id: 5,
                  allocation_reference: 'ALLOC-2026-01',
                  status: 'ALLOCATED',
                  allocated_at_utc: '2026-12-01T00:00:00Z',
                  sold_at_utc: null,
                },
              ],
              sales_orders: [
                {
                  id: 701,
                  voucher_id: 888,
                  sale_reference: 'SALE-REF-701',
                  payment_reference: 'CASH-701',
                  payment_method: 'CASH',
                  batch_sale_reference: null,
                  gross_amount: '1500.0000',
                  commission_amount: '150.0000',
                  currency_code: 'YER',
                  journal_entry_id: 44,
                  sold_at_utc: '2026-12-19T10:00:00Z',
                },
              ],
            },
          }),
          { status: 200 },
        ),
      )
      .mockResolvedValueOnce(
        new Response(JSON.stringify({ error: { code: 'SALE_REJECTED' } }), { status: 422 }),
      )
      .mockResolvedValueOnce(
        new Response(JSON.stringify({ error: { code: 'FORBIDDEN_AGENT_SCOPE' } }), { status: 403 }),
      );

    const wrapper = mount(AgentPortal, {
      props: {
        messages: MESSAGES.ar.agent,
        common: MESSAGES.ar.common,
        services: MESSAGES.ar.services,
        authToken: 'agent-14-token',
      },
    });

    await wrapper.find('[data-testid="agent-sync-btn"]').trigger('click');
    await flushPromises();

    expect(wrapper.find('[data-testid="agent-live-overview"]').text()).toContain('25');
    expect(wrapper.find('[data-testid="agent-live-overview"]').text()).toContain('15,000.00 YER');
    expect(wrapper.find('[data-testid="agent-live-overview"]').text()).toContain('1,500.00 YER');
    expect(wrapper.find('[data-testid="agent-inventory-table"]').text()).toContain('ALLOC-2026-01');

    await wrapper.find('[data-testid="print-receipt-701"]').trigger('click');
    expect(wrapper.find('[data-testid="agent-printable-receipt"]').text()).toContain(
      'SALE-REF-701',
    );
    expect(printSpy).toHaveBeenCalledTimes(1);

    // Selecting stock or submitting an incomplete record never posts a sale.
    await wrapper.find('[data-testid="sell-voucher-901"]').trigger('click');
    const form = wrapper.find('[data-testid="external-sale-form"]');
    await form.trigger('submit');
    expect(fetchMock).toHaveBeenCalledTimes(1);
    await form.find('[data-testid="external-source-reference"]').setValue('EXT-RECEIPT-901');
    await form.find('[data-testid="external-payment-method"]').setValue('BANK_TRANSFER');
    await form.find('[data-testid="external-sale-confirmation"]').setValue(true);
    await form.trigger('submit');
    expect(fetchMock).toHaveBeenCalledTimes(1);
    await form.find('[data-testid="external-payment-reference"]').setValue('BANK-901');
    await form.trigger('submit');
    await flushPromises();
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(JSON.parse(String(fetchMock.mock.calls[1]?.[1]?.body))).toMatchObject({
      voucher_id: 901,
      external_source_reference: 'EXT-RECEIPT-901',
      external_sale_confirmed: true,
      payment_reference: 'BANK-901',
      payment_method: 'BANK_TRANSFER',
    });
    expect(JSON.parse(String(fetchMock.mock.calls[1]?.[1]?.body))).not.toHaveProperty(
      'sale_reference',
    );
    expect(
      (form.find('[data-testid="external-source-reference"]').element as HTMLInputElement).value,
    ).toBe('EXT-RECEIPT-901');

    // Second sync returns 403 -> clean denial alert
    await wrapper.find('[data-testid="agent-sync-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[role="alert"]').exists()).toBe(true);
  });

  it('21.5: Versioned Hotspot login.html and status.html enforce POST-only credentials, bilingual UI, and local coexistence', () => {
    // Read the actual router-local templates without broadening Vite's filesystem allowlist.
    const loginHtml = readFileSync(resolve(process.cwd(), '../hotspot/v1/login.html'), 'utf8');
    const statusHtml = readFileSync(resolve(process.cwd(), '../hotspot/v1/status.html'), 'utf8');
    expect(loginHtml).toContain('method="post"');
    expect(loginHtml).toContain('$(link-login-only)');
    expect(loginHtml).toContain('تجوال واي فاي');
    expect(loginHtml).toContain('Wi-Fi Roam');
    expect(loginHtml).not.toContain('console.log');
    expect(statusHtml).toContain('$(remain-bytes-total-nice)');
    expect(statusHtml).toContain('$(link-logout)');
  });

  it('21.6: FinanceSection enforces role guard, prevents direct journal editing, and confirms reversals/transitions/archive checks', async () => {
    const denied = mount(FinanceSection, {
      props: {
        authToken: 'non-finance-token',
        canAccessFinance: false,
      },
    });
    expect(denied.find('[role="alert"]').text()).toContain('Finance access denied');

    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      const method = init?.method ?? 'GET';

      if (url.includes('/admin/ledger/accounts')) {
        return new Response(
          JSON.stringify({
            data: {
              accounts: [
                {
                  id: 1,
                  code: '1000',
                  name: 'Cash Clearing',
                  account_type: 'ASSET',
                  currency_code: 'YER',
                  owner_type: 'PLATFORM',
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
                total_debits: '50000.0000',
                total_credits: '50000.0000',
                is_balanced: true,
              },
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/ledger/entries/900/reverse') && method === 'POST') {
        return new Response(JSON.stringify({ data: { reversal_entry: { id: 901 } } }), {
          status: 201,
        });
      }
      if (url.includes('/admin/ledger/entries')) {
        return new Response(
          JSON.stringify({
            data: {
              entries: [
                {
                  id: 900,
                  event_type: 'VOUCHER_SALE',
                  reference_type: 'sales_order',
                  reference_id: '701',
                  currency_code: 'YER',
                  posted_at_utc: '2026-12-19T00:00:00Z',
                },
              ],
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/billing/tariffs')) {
        return new Response(
          JSON.stringify({
            data: {
              tariffs: [
                {
                  id: 2,
                  version_number: 1,
                  currency_code: 'YER',
                  rate_per_gb: '120.0000',
                  approval_status: 'APPROVED',
                },
              ],
            },
          }),
          { status: 200 },
        );
      }
      if (url.includes('/admin/statements/15/transition') && method === 'POST') {
        return new Response(
          JSON.stringify({ data: { statement: { lifecycle_status: 'ARCHIVED' } } }),
          {
            status: 200,
          },
        );
      }
      if (url.includes('/admin/archives/8/verify')) {
        return new Response(
          JSON.stringify({
            data: {
              verification: {
                verified: true,
                stored_sha256: 'deadbeef1234567890abcdef',
                computed_sha256: 'deadbeef1234567890abcdef',
              },
            },
          }),
          { status: 200 },
        );
      }
      return new Response(JSON.stringify({ data: {} }), { status: 200 });
    });

    const finance = mount(FinanceSection, {
      props: {
        authToken: 'finance-admin-token',
        canAccessFinance: true,
      },
    });

    await finance.find('[data-testid="finance-refresh-btn"]').trigger('click');
    await flushPromises();

    expect(finance.find('[data-testid="finance-trial-balance"]').text()).toContain('BALANCED');
    expect(finance.find('[data-testid="finance-journal-table"]').text()).not.toContain('Edit');

    // Reversal requires confirmation dialog
    await finance.find('[data-testid="reverse-entry-900"]').trigger('click');
    await flushPromises();
    const confirmBtn = finance
      .findAll('[role="dialog"] button')
      .find((b) => b.text().trim() === 'Confirm');
    await confirmBtn!.trigger('click');
    await flushPromises();
    expect(finance.text()).toContain('Reversal journal entry posted for Entry #900');

    // Verify Archive SHA-256
    await finance.find('#finance-archive-id').setValue('8');
    await finance.find('[data-testid="verify-archive-btn"]').trigger('click');
    await flushPromises();
    expect(finance.find('[data-testid="archive-verify-result"]').text()).toContain(
      'SHA-256 VERIFIED',
    );
  });
});
