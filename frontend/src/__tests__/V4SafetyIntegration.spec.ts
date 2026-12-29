import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { fetchRouterConnector, type StatementPayable } from '../api/client';
import FinanceSection from '../portals/admin/components/finance/FinanceSection.vue';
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
      props: { authToken: 'finance', canAccessFinance: true },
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

  it('blocks payment allocation when legacy payment attribution is unknown', async () => {
    const before = payable();
    before.network_allocation_review_required = true;
    before.unallocated_legacy_paid_amount = '1.0000';
    before.network_allocations = [network(1, '6.0000', '0.0000', null)];
    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      .mockImplementation(async () => response({ payable: before }));
    const wrapper = mount(FinanceSection, {
      props: { authToken: 'finance', canAccessFinance: true },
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
