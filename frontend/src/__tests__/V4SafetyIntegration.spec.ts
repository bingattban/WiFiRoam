import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { fetchRouterConnector, type StatementPayable } from '../api/client';
import FinanceSection from '../portals/admin/components/finance/FinanceSection.vue';
import PlatformCommissionRules from '../portals/admin/components/finance/PlatformCommissionRules.vue';
import SettlementOperationsPanel from '../portals/admin/components/finance/SettlementOperationsPanel.vue';
import RouterProvisioningPanel from '../portals/admin/components/admin/RouterProvisioningPanel.vue';
import PartnerPortal from '../portals/partner/PartnerPortal.vue';
import { MESSAGES } from '../i18n/messages';

const response = (data: unknown, status = 200) =>
  new Response(JSON.stringify({ data }), { status });
const network = (id: number, net: string, paid: string, remaining: string | null) => ({
  network_id: id,
  network_code: `N${id}`,
  network_name: `Network ${id}`,
  confirmed_entitlement_amount: net,
  allocated_paid_amount: paid,
  remaining_payable_balance: remaining,
  allocation_status: (remaining === null ? 'REVIEW_REQUIRED' : 'EXACT') as
    'EXACT' | 'REVIEW_REQUIRED',
  currency_code: 'YER',
  accepted_bytes: 1000000000,
});

function payable(): StatementPayable {
  return {
    statement_id: 15,
    partner_id: 7,
    lifecycle_status: 'RECONCILED',
    currency_code: 'YER',
    statement_is_stale: false,
    net_payable_amount: '10.0000',
    allocated_paid_amount: '0.0000',
    remaining_payable_balance: '10.0000',
    total_held_amount: '0.0000',
    derived_payment_status: 'UNPAID',
    reconciled_snapshot_hash: 'a'.repeat(64),
    network_allocation_review_required: false,
    unallocated_legacy_paid_amount: '0.0000',
    network_allocations: [
      network(1, '6.0000', '0.0000', '6.0000'),
      network(2, '4.0000', '0.0000', '4.0000'),
    ],
  };
}

describe('V4 safety and integration contracts', () => {
  afterEach(() => vi.restoreAllMocks());

  it('requires exact explicit multi-network splits and attestation; refresh failure never repeats a committed payment', async () => {
    const before = payable();
    let posted = false;
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      if (url.endsWith('/payable')) return response({ payable: before });
      if (url.endsWith('/payments')) {
        expect(init?.method).toBe('POST');
        const body = JSON.parse(String(init?.body));
        expect(body).toMatchObject({
          amount: '3.0001',
          payment_reference: 'BANK-REF-15',
          payment_source: 'BANK_TRANSFER',
          expected_snapshot_hash: 'a'.repeat(64),
          network_allocations: [
            { network_id: 1, amount: '2.0000' },
            { network_id: 2, amount: '1.0001' },
          ],
        });
        expect(body.idempotency_key).toEqual(expect.any(String));
        expect(body).not.toHaveProperty('currency_code');
        posted = true;
        return response(
          {
            payment_id: 31,
            payable: {
              ...before,
              allocated_paid_amount: '3.0001',
              remaining_payable_balance: '6.9999',
              derived_payment_status: 'PARTIALLY_PAID',
              network_allocations: [
                network(1, '6.0000', '2.0000', '4.0000'),
                network(2, '4.0000', '1.0001', '2.9999'),
              ],
            },
          },
          201,
        );
      }
      if (posted) return response({}, 503);
      return response({});
    });
    const wrapper = mount(FinanceSection, {
      props: { authToken: 'finance', canAccessFinance: true, canExecuteSettlementPayments: true },
    });
    await wrapper.get('#finance-stmt-id').setValue('15');
    await wrapper.get('[data-testid="finance-payable-preview"]').trigger('click');
    await flushPromises();
    const form = wrapper.get('[data-testid="finance-payment-form"]');
    await wrapper.get('#finance-pay-amount').setValue('3.0001');
    await wrapper.get('#finance-pay-ref').setValue('BANK-REF-15');
    await wrapper.get('[data-testid="finance-payment-attestation"]').setValue(true);
    await wrapper.get('#finance-network-allocation-1').setValue('2.0000');
    await wrapper.get('#finance-network-allocation-2').setValue('1.0000');
    await form.trigger('submit'); // 0.0001 mismatch must not post
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    await wrapper.get('#finance-network-allocation-2').setValue('1.0001');
    await form.trigger('submit');
    await flushPromises();
    expect(wrapper.get('[role="dialog"]').text()).toContain('#1: 2.0000');
    const confirm = wrapper
      .get('[role="dialog"]')
      .findAll('button')
      .find((b) => b.text() === 'Confirm')!;
    await confirm.trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('Operation recorded, but ledger refresh failed');
    expect(wrapper.get('[data-testid="finance-payable-summary"]').text()).toContain('7.00 YER');
    expect(wrapper.emitted('payment-recorded')).toHaveLength(1);
    expect(
      fetchMock.mock.calls.filter(([input]) => String(input).endsWith('/payments')),
    ).toHaveLength(1);
  });

  it('allows finance read access without settlement payment execution capability', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () => response({ payable: payable() }));
    const wrapper = mount(FinanceSection, {
      props: {
        authToken: 'finance-reader',
        canAccessFinance: true,
        canExecuteSettlementPayments: false,
      },
    });
    await wrapper.get('#finance-stmt-id').setValue('15');
    await wrapper.get('[data-testid="finance-payable-preview"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="finance-payable-summary"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="finance-payment-form"]').exists()).toBe(false);
  });

  it('blocks payment allocation when legacy payment attribution is unknown', async () => {
    const before = payable();
    before.network_allocation_review_required = true;
    before.unallocated_legacy_paid_amount = '1.0000';
    before.network_allocations = [network(1, '6.0000', '0.0000', null)];
    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      .mockImplementation(async () => response({ payable: before }));
    const wrapper = mount(FinanceSection, {
      props: { authToken: 'finance', canAccessFinance: true, canExecuteSettlementPayments: true },
    });
    await wrapper.get('#finance-stmt-id').setValue('15');
    await wrapper.get('[data-testid="finance-payable-preview"]').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('Payment allocation requires review');
    expect(wrapper.get('#finance-network-allocation-1').attributes('disabled')).toBeDefined();
    await wrapper.get('#finance-pay-amount').setValue('1');
    await wrapper.get('#finance-pay-ref').setValue('EXTERNAL-15');
    await wrapper.get('[data-testid="finance-payment-attestation"]').setValue(true);
    await wrapper.get('[data-testid="finance-payment-form"]').trigger('submit');
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it('reads server-scoped network balances and displays unknown legacy allocation without guessing; failed refresh removes stale data', async () => {
    let fail = false;
    const statement = {
      id: 15,
      partner_id: 7,
      currency_code: 'YER',
      period_code: '2026-12',
      lifecycle_status: 'RECONCILED',
      payment_status: 'PARTIALLY_PAID',
      net_payable_amount: '10.0000',
      paid_amount: '1.0000',
      outstanding_balance: '9.0000',
    };
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input);
      if (url.endsWith('/statements/15'))
        return fail
          ? response({}, 403)
          : response({
              statement,
              outstanding_balance: '9.0000',
              network_allocation_review_required: true,
              unallocated_legacy_paid_amount: '1.0000',
              networks: [network(1, '6.0000', '0.0000', null)],
            });
      if (url.endsWith('/statements')) return response({ statements: [statement] });
      if (url.endsWith('/networks')) return response({ networks: [] });
      if (url.endsWith('/routers')) return response({ routers: [] });
      if (url.endsWith('/archives')) return response({ archives: [] });
      return response({});
    });
    const wrapper = mount(PartnerPortal, {
      props: { messages: MESSAGES.en.partner, common: MESSAGES.en.common, authToken: 'partner-7' },
    });
    await wrapper.get('[data-testid="partner-sync-btn"]').trigger('click');
    await flushPromises();
    await wrapper.get('[data-testid="partner-statement-detail-15"]').trigger('click');
    await flushPromises();
    const detail = wrapper.get('[data-testid="partner-statement-network-detail"]');
    expect(detail.text()).toContain('Payment allocation requires review');
    expect(detail.text()).toContain('1.00 GB');
    expect(detail.text()).not.toContain('5.00 YER');
    fail = true;
    await wrapper.get('[data-testid="partner-sync-btn"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="partner-statement-network-detail"]').exists()).toBe(false);
  });

  it('registers RouterOS v6 with IPsec and requests a secret-redacted connector preview from the server', async () => {
    let registered = false;
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      if (url.endsWith('/partner/networks'))
        return response({ networks: [{ id: 2, name: 'Network 2', code: 'N2' }] });
      if (url.endsWith('/admin/routers') && init?.method === 'POST') {
        expect(JSON.parse(String(init.body))).toMatchObject({
          network_id: 2,
          nas_identifier: 'nas-2',
          nas_vpn_ip: '10.250.0.2',
          routeros_generation: 'V6',
          vpn_transport_type: 'IPSEC_IKEV2',
        });
        registered = true;
        return response({ id: 2, nas_identifier: 'nas-2', routeros_generation: 'V6' }, 201);
      }
      if (url.endsWith('/admin/routers'))
        return response({
          routers: registered
            ? [{ id: 2, nas_identifier: 'nas-2', routeros_generation: 'V6', status: 'ACTIVE' }]
            : [],
        });
      if (url.includes('/connector-script?')) {
        expect(url).toContain('include_secret=0');
        expect(url).not.toContain('ipsec_identity_ref');
        return response({
          configuration_ready: false,
          hardware_verification_required: true,
          secret_included: false,
          requires_operator_review: true,
          missing_inputs: ['ipsec_identity_ref'],
          global_listener_review_reasons: [],
          onboarding_script: '# REDACTED',
          rollback_script: '# rollback',
        });
      }
      return response({}, 404);
    });
    const wrapper = mount(RouterProvisioningPanel, {
      props: { authToken: 'net-ops', locale: 'en' },
    });
    await wrapper.get('[data-testid="router-inventory-sync"]').trigger('click');
    await flushPromises();
    await wrapper.get('#router-network').setValue('2');
    await wrapper.get('#router-nas-id').setValue('nas-2');
    await wrapper.get('#router-vpn-address').setValue('10.250.0.2');
    await wrapper.get('#router-generation').setValue('V6');
    await wrapper.get('[data-testid="router-provision-form"]').trigger('submit');
    await flushPromises();
    await wrapper.get('[data-testid="router-connector-preview"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('#router-onboarding-script').element).toHaveProperty('value', '# REDACTED');
    expect(wrapper.text()).toContain('physical connection has not been qualified');
    expect(fetchMock.mock.calls.some(([url]) => String(url).includes('connector-script?'))).toBe(
      true,
    );
  });

  it('uses POST JSON and no-store for protected secrets, never a query parameter', async () => {
    const mock = vi.spyOn(globalThis, 'fetch').mockResolvedValue(
      response({
        configuration_ready: true,
        secret_included: true,
        onboarding_script: 'redacted-fixture',
      }),
    );
    await fetchRouterConnector(
      'token',
      2,
      {
        hotspot_profile_name: 'hs',
        vpn_endpoint_host: 'example.test',
        ipsec_identity_ref: 'synthetic-psk',
      },
      true,
    );
    const [url, init] = mock.mock.calls[0];
    expect(url).toBe('/api/v1/admin/routers/2/connector-script');
    expect(init).toMatchObject({ method: 'POST', cache: 'no-store' });
    expect(JSON.parse(String(init?.body))).toMatchObject({
      include_secret: true,
      ipsec_identity_ref: 'synthetic-psk',
    });
  });
});

describe('Versioned platform commission publication', () => {
  it('requires explicit confirmation and sends decimal strings and specific network scope', async () => {
    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      .mockImplementation(async (_url, init) =>
        init?.method === 'POST'
          ? response({ commission_rule_version_id: 7 }, 201)
          : response({ rules: { data: [], current_page: 1, last_page: 1 } }),
      );
    const wrapper = mount(PlatformCommissionRules, {
      props: { authToken: 'finance', locale: 'en' },
    });
    await wrapper
      .findAll('button')
      .find((b) => b.text() === 'Load commission rules')!
      .trigger('click');
    await flushPromises();
    await wrapper.get('#commission-partner').setValue('3');
    await wrapper.get('#commission-network').setValue('9');
    await wrapper.get('#commission-package').setValue('2');
    await wrapper.get('#commission-rate').setValue('12.3456');
    await wrapper.get('#commission-fixed').setValue('0.0001');
    await wrapper.get('#commission-effective').setValue('2099-01-01T12:00');
    await wrapper.get('#commission-reason').setValue('Approved prospective rule');
    await wrapper.get('form').trigger('submit');
    expect(fetchMock.mock.calls.filter(([, i]) => i?.method === 'POST')).toHaveLength(0);
    const confirm = wrapper
      .get('[role="dialog"]')
      .findAll('button')
      .find((b) => b.text() === 'Publish')!;
    await confirm.trigger('click');
    await flushPromises();
    const post = fetchMock.mock.calls.find(([, i]) => i?.method === 'POST')!;
    expect(JSON.parse(String(post[1]?.body))).toMatchObject({
      partner_id: 3,
      network_id: 9,
      package_id: 2,
      rate_percent: '12.3456',
      fixed_amount: '0.0001',
      currency_code: 'YER',
      effective_from_utc: '2099-01-01T12:00:00.000Z',
    });
    expect(wrapper.text()).toContain('Published rule #7');
    wrapper.unmount();
  });
});

describe('Network-specific tariff publication', () => {
  afterEach(() => vi.restoreAllMocks());

  it('previews only the selected network and publishes the confirmed decimal rate without implicit scope', async () => {
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (url, init) => {
      if (String(url).includes('/effective-rules?')) {
        expect(String(url)).toContain('network_id=9');
        return response({
          tariff: {
            id: 12,
            rate_per_gb: '100.0000',
            currency_code: 'YER',
            pricing_basis: 'PER_GB',
          },
          commission_rule: null,
        });
      }
      if (String(url).endsWith('/admin/billing/tariffs') && init?.method === 'POST') {
        expect(JSON.parse(String(init.body))).toEqual({
          partner_id: 3,
          network_id: 9,
          package_id: 2,
          pricing_basis: 'PER_GB',
          rate_per_gb: '125.0001',
          currency_code: 'YER',
          effective_from_utc: '2099-01-01T12:00:00.000Z',
          approval_status: 'APPROVED',
        });
        return response({ tariff_version_id: 14 }, 201);
      }
      return response({ tariffs: [] });
    });
    const wrapper = mount(FinanceSection, {
      props: { authToken: 'finance', canAccessFinance: true, locale: 'en' },
    });
    await wrapper.get('[data-testid="open-tariff-publication"]').trigger('click');
    await wrapper.get('#tariff-network').setValue('9');
    await wrapper.get('#tariff-rate').setValue('125.0001');
    await wrapper.get('#tariff-effective').setValue('2099-01-01T12:00');
    await wrapper.get('[data-testid="tariff-prepare"]').trigger('click');
    expect(wrapper.text()).toContain('Specify the partner of the selected network');
    expect(
      fetchMock.mock.calls.filter(
        ([url, i]) => String(url).endsWith('/admin/billing/tariffs') && i?.method === 'POST',
      ),
    ).toHaveLength(0);
    await wrapper.get('#tariff-partner').setValue('3');
    await wrapper.get('#tariff-package').setValue('2');
    await wrapper.get('[data-testid="tariff-preview"]').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('100.0000');
    await wrapper.get('[data-testid="tariff-prepare"]').trigger('click');
    expect(
      fetchMock.mock.calls.filter(
        ([url, i]) => String(url).endsWith('/admin/billing/tariffs') && i?.method === 'POST',
      ),
    ).toHaveLength(0);
    const confirm = wrapper
      .get('[role="dialog"]')
      .findAll('button')
      .find((b) => b.text() === 'Publish')!;
    await confirm.trigger('click');
    await flushPromises();
    expect(
      fetchMock.mock.calls.filter(
        ([url, i]) => String(url).endsWith('/admin/billing/tariffs') && i?.method === 'POST',
      ),
    ).toHaveLength(1);
    expect(wrapper.text()).toContain('Published tariff #14');
    wrapper.unmount();
  });
});

describe('Settlement period and payment operations', () => {
  it('reviews prior-period adjustments with a stable correction reference, retries the same payload, and displays measured cross-month attribution', async () => {
    let postAttempts = 0;
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const endpoint = String(input);
      if (endpoint.endsWith('/admin/accounting-periods'))
        return response({
          periods: [
            { id: 1, period_code: '2026-10', timezone: 'Asia/Aden', status: 'CLOSED' },
            { id: 2, period_code: '2026-11', timezone: 'Asia/Aden', status: 'OPEN' },
            { id: 3, period_code: '2026-09', timezone: 'Asia/Aden', status: 'OPEN' },
          ],
        });
      if (endpoint.includes('/partner/statements?'))
        return response({
          statements: [
            {
              id: 15,
              partner_id: 7,
              currency_code: 'YER',
              lifecycle_status: 'ARCHIVED',
              payment_status: 'UNPAID',
              outstanding_balance: '7.0000',
            },
          ],
        });
      if (endpoint.endsWith('/partner/statements/15/payments'))
        return response({ statement_id: 15, payments: [] });
      if (endpoint.endsWith('/admin/statements/15/adjustments') && init?.method === 'POST') {
        postAttempts++;
        expect(JSON.parse(String(init.body))).toEqual({
          target_open_period_id: 2,
          delta_amount: '-0.0001',
          reason_code: 'RECONCILIATION',
          source_event_type: 'FINANCIAL_DISCREPANCY',
          source_event_id: 'CASE-19',
          explanation_text: 'Verified correction',
          idempotency_key: 'manual-adjustment:15:CASE-19',
        });
        if (postAttempts === 1) throw new Error('Connection lost');
        return response({ adjustment: { id: 44 } }, 201);
      }
      if (endpoint.endsWith('/admin/statements/15/adjustments'))
        return response({ originating: [], applied_in_period: [] });
      if (endpoint.endsWith('/admin/sessions/91/cross-month-attribution'))
        return response({
          attribution: {
            roaming_session_id: 91,
            partner_id: 7,
            network_id: 2,
            start_period_code: '2026-10',
            stop_period_code: '2026-11',
            classification: 'CROSS_MONTH_STOP_OBSERVED_UNSPLIT',
            measurement_basis: 'OBSERVATION_TIMESTAMP_NO_SYNTHETIC_SPLIT',
            total_accepted_bytes: 1000,
            total_confirmed_posted_bytes: 100,
            total_accepted_records: 3,
            total_confirmed_records: 2,
            reconciled_without_loss_or_duplication: false,
            period_allocations: [
              {
                period_code: '2026-11',
                measured_accepted_bytes: 1000,
                confirmed_posted_bytes: 100,
                confirmed_amount: null,
                confirmed_amounts_by_currency: [
                  { currency_code: 'YER', amount: '0.0100' },
                  { currency_code: 'USD', amount: '0.0200' },
                ],
                records_count: 1,
              },
            ],
          },
        });
      return response({});
    });
    try {
      const wrapper = mount(SettlementOperationsPanel, {
        props: { authToken: 'fin', locale: 'en', canExecuteSettlementPayments: false },
      });
      await wrapper.get('[data-testid="load-settlement-periods"]').trigger('click');
      await flushPromises();
      await wrapper.get('#settlement-period').setValue('2026-10');
      await wrapper
        .findAll('button')
        .find((b) => b.text() === 'List period statements')!
        .trigger('click');
      await flushPromises();
      await wrapper.get('[data-testid="settlement-history-15"]').trigger('click');
      await flushPromises();
      await wrapper.get('[data-testid="load-statement-adjustments"]').trigger('click');
      await flushPromises();
      expect(
        wrapper
          .get('#adjustment-target-period')
          .findAll('option')
          .map((o) => o.attributes('value')),
      ).toEqual(['', '2']);
      await wrapper.get('#adjustment-target-period').setValue('2');
      await wrapper.get('#adjustment-delta').setValue('-0.0001');
      await wrapper.get('#adjustment-reason').setValue('RECONCILIATION');
      await wrapper.get('#adjustment-reference').setValue('CASE-19');
      await wrapper.get('#adjustment-explanation').setValue('Verified correction');
      await wrapper.get('[data-testid="review-statement-adjustment"]').trigger('click');
      expect(wrapper.get('[role="dialog"]').text()).toContain('-0.0001 YER');
      expect(postAttempts).toBe(0);
      await wrapper
        .get('[role="dialog"]')
        .findAll('button')
        .find((b) => b.text() === 'Confirm')!
        .trigger('click');
      await flushPromises();
      expect(wrapper.get('[role="dialog"]').text()).toContain('Connection lost');
      await wrapper
        .get('[role="dialog"]')
        .findAll('button')
        .find((b) => b.text() === 'Confirm')!
        .trigger('click');
      await flushPromises();
      expect(postAttempts).toBe(2);
      expect(wrapper.text()).toContain('Adjustment recorded #44');
      await wrapper.get('#cross-month-session-id').setValue('91');
      await wrapper.get('[data-testid="analyze-cross-month"]').trigger('click');
      await flushPromises();
      expect(wrapper.text()).toContain('CROSS_MONTH_STOP_OBSERVED_UNSPLIT');
      expect(wrapper.text()).toContain('Review required');
      expect(wrapper.text()).toContain('0.01 YER');
      expect(wrapper.text()).toContain('0.02 USD');
      expect(
        fetchMock.mock.calls.filter(
          ([url, options]) =>
            String(url).includes('cross-month-attribution') && options?.method === 'POST',
        ),
      ).toHaveLength(0);
      wrapper.unmount();
    } finally {
      fetchMock.mockRestore();
    }
  });

  afterEach(() => vi.restoreAllMocks());
  it('uses the selected period and requires evidence and confirmation for matching a payment; a read-only role cannot transition', async () => {
    let paymentStatus = 'EXECUTED';
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const endpoint = String(input);
      if (endpoint.endsWith('/admin/accounting-periods'))
        return response({
          periods: [{ id: 1, period_code: '2026-12', timezone: 'Asia/Aden', status: 'OPEN' }],
        });
      if (endpoint.includes('/partner/statements?')) {
        expect(endpoint).toContain('period_code=2026-12');
        return response({
          statements: [
            {
              id: 15,
              partner_id: 7,
              currency_code: 'YER',
              lifecycle_status: 'RECONCILED',
              payment_status: 'PARTIALLY_PAID',
              outstanding_balance: '7.0000',
            },
          ],
        });
      }
      if (endpoint.endsWith('/partner/statements/15/payments'))
        return response({
          statement_id: 15,
          payments: [
            {
              id: 31,
              monthly_statement_id: 15,
              payment_status: paymentStatus,
              amount: '3.0001',
              currency_code: 'YER',
              payment_reference: 'BANK-REF-15',
              payment_source: 'BANK_TRANSFER',
            },
          ],
        });
      if (endpoint.endsWith('/admin/settlement-payments/31/status')) {
        expect(JSON.parse(String(init?.body))).toEqual({
          target_status: 'MATCHED',
          evidence_reference: 'BANK-RECON-31',
        });
        paymentStatus = 'MATCHED';
        return response({ payment_id: 31, payment_status: 'MATCHED' });
      }
      return response({});
    });
    const wrapper = mount(SettlementOperationsPanel, {
      props: { authToken: 'gm', locale: 'en', canExecuteSettlementPayments: true },
    });
    await wrapper.get('[data-testid="load-settlement-periods"]').trigger('click');
    await flushPromises();
    await wrapper.get('#settlement-period').setValue('2026-12');
    await wrapper
      .findAll('button')
      .find((b) => b.text() === 'List period statements')!
      .trigger('click');
    await flushPromises();
    await wrapper.get('[data-testid="settlement-history-15"]').trigger('click');
    await flushPromises();
    expect(wrapper.emitted('statement-selected')).toEqual([[15]]);
    await wrapper.get('[data-testid="settlement-select-payment-31"]').trigger('click');
    await wrapper.get('#settlement-payment-target').setValue('MATCHED');
    await wrapper.get('[data-testid="settlement-review-transition"]').trigger('click');
    expect(wrapper.text()).toContain('Provide the required reason');
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    await wrapper.get('#settlement-payment-evidence').setValue('BANK-RECON-31');
    await wrapper.get('[data-testid="settlement-review-transition"]').trigger('click');
    expect(wrapper.get('[role="dialog"]').text()).toContain('3.0001 YER');
    expect(fetchMock.mock.calls.filter(([url]) => String(url).endsWith('/status'))).toHaveLength(0);
    await wrapper
      .get('[role="dialog"]')
      .findAll('button')
      .find((b) => b.text() === 'Confirm')!
      .trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('MATCHED');
    expect(fetchMock.mock.calls.filter(([url]) => String(url).endsWith('/status'))).toHaveLength(1);
    await wrapper.setProps({ canExecuteSettlementPayments: false });
    expect(wrapper.find('[data-testid="settlement-select-payment-31"]').exists()).toBe(false);
    expect(wrapper.text()).toContain('MATCHED');
    wrapper.unmount();
  });
});
