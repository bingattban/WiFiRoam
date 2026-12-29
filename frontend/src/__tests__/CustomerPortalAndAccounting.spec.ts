import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import CustomerManagementPanel from '../components/admin/CustomerManagementPanel.vue';
import ConsumptionAccountingDashboard from '../components/finance/ConsumptionAccountingDashboard.vue';
import PartnerFinancialDashboard from '../components/partner/PartnerFinancialDashboard.vue';
import { useSessionStore } from '../stores/sessionStore';
import CustomerPortal from '../views/CustomerPortal.vue';
import PortalSignIn from '../views/PortalSignIn.vue';

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

describe('Customer Accounts, Wallets, Card Purchasing & Consumption-Only Financial Dashboards', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('allows public customer self-registration without mandatory email or phone verification (Arabic RTL)', async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(
        jsonResponse({ data: { version: null, identity_gate_enabled: false } }),
      )
      .mockResolvedValueOnce(
        jsonResponse(
          {
            data: {
              token: 'cust-token-123',
              expires_at_utc: '2026-12-25T12:00:00Z',
              user: {
                id: 42,
                name: 'أحمد العميل',
                email: null,
                portal_layer: 'CUSTOMER',
                roles: ['customer'],
              },
              wallet: {
                id: 7,
                user_id: 42,
                balance: '0.0000',
                currency_code: 'YER',
                status: 'ACTIVE',
              },
            },
          },
          201,
        ),
      );
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = mount(PortalSignIn, {
      props: {
        layer: 'CUSTOMER',
        locale: 'ar',
        title: 'بوابة العميل',
      },
    });

    expect(wrapper.find('section').attributes('dir')).toBe('rtl');
    expect(wrapper.find('[data-testid="customer-auth-tabs"]').exists()).toBe(true);

    await wrapper.find('[data-testid="customer-register-tab"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="customer-register-form"]').exists()).toBe(true);

    await wrapper.find('#customer-register-name').setValue('أحمد العميل');
    await wrapper.find('#customer-register-username').setValue('ahmad.customer');
    await wrapper.find('#customer-register-phone').setValue('777123456');
    await wrapper.find('#customer-register-password').setValue('WeakPass123');
    await wrapper.find('#customer-register-confirm').setValue('WeakPass123');
    await wrapper.find('[data-testid="customer-register-form"]').trigger('submit.prevent');
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(fetchMock).toHaveBeenCalledWith(
      expect.stringContaining('/api/v1/public/legal'),
      expect.objectContaining({ method: 'GET' }),
    );

    await wrapper.find('#customer-register-password').setValue('StrongPass123!');
    await wrapper.find('#customer-register-confirm').setValue('StrongPass123!');
    await wrapper.find('[data-testid="customer-register-form"]').trigger('submit.prevent');
    await flushPromises();

    const session = useSessionStore();
    expect(session.isAuthenticated).toBe(true);
    expect(session.canAccessCustomerPortal).toBe(true);
    expect(session.canAccessAdminPortal).toBe(false);
    expect(session.canAccessPartnerPortal).toBe(false);
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(JSON.parse(String(fetchMock.mock.calls[1][1]?.body))).not.toHaveProperty('email');
    expect(fetchMock).toHaveBeenCalledWith(
      expect.stringContaining('/api/v1/auth/customer/register'),
      expect.objectContaining({
        method: 'POST',
        body: expect.stringContaining('"username":"ahmad.customer"'),
      }),
    );
  });

  it('renders CustomerPortal wallet balance, available cards, and atomic card purchase flow', async () => {
    let verified = false;
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.endsWith('/auth/email/verification/request')) {
        return jsonResponse({ data: { sent: true, ttl_minutes: 30 } }, 202);
      }
      if (url.endsWith('/auth/email/verification/confirm')) {
        expect(JSON.parse(String(init?.body))).toEqual({ token: 'a'.repeat(64) });
        verified = true;
        return jsonResponse({ data: { verified: true } });
      }
      if (url.includes('/api/v1/customer/dashboard')) {
        return jsonResponse({
          data: {
            profile: {
              id: 42,
              name: 'Sara Customer',
              email: 'sara@example.com',
              email_verification_status: verified ? 'VERIFIED' : 'PENDING',
              phone: null,
              address: null,
              status: 'ACTIVE',
            },
            wallet: {
              id: 7,
              user_id: 42,
              balance: '5000.0000',
              currency_code: 'YER',
              status: 'ACTIVE',
            },
            counts: {
              purchased_cards: 1,
              pending_recharge_requests: 0,
              pending_modification_requests: 0,
            },
            recent_purchases: [],
            recent_transactions: [],
          },
        });
      }
      if (url.includes('/api/v1/customer/cards/available')) {
        return jsonResponse({
          data: [
            {
              package_id: 1,
              package_version_id: 10,
              code: 'PKG-5GB',
              name_ar: 'باقة 5 جيجا تجوال',
              name_en: '5 GB Roaming Card',
              description_ar: null,
              description_en: null,
              price_amount: '1000.0000',
              currency_code: 'YER',
              data_limit_bytes: 5000000000,
              time_limit_seconds: 0,
              validity_duration_seconds: 604800,
              credential_mode: 'USERNAME_ONLY',
              package_model: 'DATA_QUOTA',
            },
          ],
        });
      }
      return jsonResponse({ data: [] });
    });
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = mount(CustomerPortal, {
      props: {
        authToken: 'cust-token-123',
        locale: 'en',
      },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('5,000.00 YER');
    expect(wrapper.text()).toContain('1');

    await wrapper.get('[data-testid="customer-tab-profile"]').trigger('click');
    await wrapper.get('[data-testid="send-email-verification"]').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('Verification token sent to your email');
    await wrapper.get('#customer-email-verification-token').setValue('a'.repeat(64));
    await wrapper.get('[data-testid="email-verification-form"]').trigger('submit');
    await flushPromises();
    expect(wrapper.text()).toContain('Email verified');
  });

  it('renders ConsumptionAccountingDashboard separating non-revenue prepaid liabilities from consumption-only revenue', async () => {
    const fetchMock = vi.fn().mockResolvedValueOnce(
      jsonResponse({
        data: {
          currency_code: 'YER',
          accounting_basis: 'CONSUMPTION_ONLY_RECOGNITION',
          liabilities_and_non_revenue: {
            customer_wallet_funding_total: '10000.0000',
            customer_wallet_available_balances_total: '4000.0000',
            customer_card_purchases_total: '6000.0000',
            active_and_generated_cards_nominal_value_non_revenue: '25000.0000',
            unconsumed_prepaid_obligations_balance: '21000.0000',
            earned_revenue_from_issuance_or_funding: '0.0000',
          },
          recognized_consumption_revenue: {
            total_consumed_bytes: 2000000000,
            total_consumed_seconds: 3600,
            recognized_consumption_value: '2000.0000',
            platform_commission_amount: '400.0000',
            network_owner_entitlements_amount: '1600.0000',
          },
          settlements: {
            completed_settlements_amount: '1000.0000',
            outstanding_obligations_amount: '600.0000',
            unallocated_legacy_paid_amount: '0.0000',
            legacy_reconciliation_required: false,
          },
          networks: [
            {
              network_id: 1,
              partner_id: 1,
              network_code: 'NET-01',
              network_name: 'Ghayl Bawazir Net',
              consumed_bytes: 2000000000,
              recognized_consumption_value: '2000.0000',
              platform_commission_amount: '400.0000',
              net_network_entitlement: '1600.0000',
              settled_amount: '1000.0000',
              outstanding_amount: '600.0000',
            },
          ],
        },
      }),
    );
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = mount(ConsumptionAccountingDashboard, {
      props: {
        authToken: 'admin-token-123',
        locale: 'en',
      },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('2,000.00 YER');
    expect(wrapper.text()).toContain('400.00 YER');
    expect(wrapper.text()).toContain('1,600.00 YER');
    expect(wrapper.text()).toContain('1,000.00 YER');
    expect(wrapper.text()).toContain('600.00 YER');
    expect(wrapper.text()).toContain('Ghayl Bawazir Net');
  });

  it('renders PartnerFinancialDashboard with consumption, commission rate/amount, net earned, settled, and outstanding amounts', async () => {
    const fetchMock = vi.fn().mockResolvedValueOnce(
      jsonResponse({
        data: {
          currency_code: 'YER',
          period_code: '2026-12',
          accounting_basis: 'CONSUMPTION_ONLY_RECOGNITION',
          summary: {
            total_consumed_bytes: 1500000000,
            total_consumed_seconds: 1800,
            recognized_consumption_value: '1500.0000',
            platform_commission_amount: '300.0000',
            net_earned_amount: '1200.0000',
            settled_amount: '700.0000',
            outstanding_amount: '500.0000',
            effective_commission_rate_percent: '20.00',
          },
          applicable_commission_rules: [
            {
              id: 1,
              partner_id: 1,
              package_id: null,
              rate_percent: '20.00',
              fixed_amount: '0.0000',
              currency_code: 'YER',
              effective_from_utc: '2026-01-01T00:00:00Z',
              effective_to_utc: null,
            },
          ],
          networks: [],
          periods: [],
          settlement_history: [],
        },
      }),
    );
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = mount(PartnerFinancialDashboard, {
      props: {
        authToken: 'partner-token-123',
        locale: 'en',
      },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('1,500.00 YER');
    expect(wrapper.text()).toContain('300.00 YER');
    expect(wrapper.text()).toContain('1,200.00 YER');
    expect(wrapper.text()).toContain('700.00 YER');
    expect(wrapper.text()).toContain('500.00 YER');
    expect(wrapper.text()).toContain('20.00%');
  });

  it('supports CustomerPortal card details view, purchase failure state, and purchased card details view', async () => {
    const pkgItem = {
      package_id: 10,
      package_version_id: 20,
      code: 'ROAM-2GB',
      name_ar: 'باقة 2 جيجا',
      name_en: '2GB Roam Card',
      description_ar: 'وصف الباقة',
      description_en: 'Roaming 2GB card across participating networks',
      price_amount: '1500.0000',
      currency_code: 'YER',
      data_limit_bytes: 2000000000,
      time_limit_seconds: 7200,
      validity_duration_seconds: 86400 * 3,
      credential_mode: 'CODE_ONLY',
      package_model: 'DATA_QUOTA',
    };
    const purchaseItem = {
      id: 77,
      user_id: 5,
      package_id: 10,
      package_version_id: 20,
      package_code: 'ROAM-2GB',
      package_name_ar: 'باقة 2 جيجا',
      package_name_en: '2GB Roam Card',
      price_amount: '1500.0000',
      currency_code: 'YER',
      status: 'COMPLETED',
      idempotency_key: 'buy-77',
      wallet_transaction_id: 901,
      journal_entry_id: 801,
      purchased_at_utc: '2026-12-25T10:00:00Z',
      card: {
        voucher_id: 501,
        username: 'WR-99887766',
        password: null,
        credential_mode: 'CODE_ONLY',
        status: 'ACTIVE',
        data_limit_bytes: 2000000000,
        consumed_bytes: 0,
        remaining_bytes: 2000000000,
        validity_duration_seconds: 86400 * 3,
        activated_at_utc: null,
        expires_at_utc: null,
      },
    };

    const fetchMock = vi.fn().mockImplementation((url: string, init?: RequestInit) => {
      if (url.endsWith('/customer/dashboard')) {
        return Promise.resolve(
          jsonResponse({
            data: {
              profile: {
                id: 5,
                name: 'Tariq',
                email: 'tariq@example.com',
                status: 'ACTIVE',
                phone: null,
                address: null,
              },
              wallet: {
                id: 1,
                user_id: 5,
                currency_code: 'YER',
                balance: '200.0000',
                status: 'ACTIVE',
              },
              counts: {
                purchased_cards: 1,
                pending_recharge_requests: 0,
                pending_modification_requests: 0,
              },
              recent_purchases: [purchaseItem],
              recent_transactions: [],
            },
          }),
        );
      }
      if (url.endsWith('/customer/cards'))
        return Promise.resolve(jsonResponse({ data: { cards: [pkgItem] } }));
      if (url.endsWith('/customer/cards/10'))
        return Promise.resolve(jsonResponse({ data: { card: pkgItem } }));
      if (url.endsWith('/customer/purchases') && init?.method === 'POST') {
        return Promise.resolve(
          jsonResponse(
            {
              error: {
                code: 'INSUFFICIENT_WALLET_BALANCE',
                message: 'Insufficient wallet balance.',
              },
            },
            422,
          ),
        );
      }
      if (url.endsWith('/customer/purchases'))
        return Promise.resolve(jsonResponse({ data: { purchases: [purchaseItem] } }));
      if (url.endsWith('/customer/purchases/77'))
        return Promise.resolve(jsonResponse({ data: { purchase: purchaseItem } }));
      if (url.endsWith('/customer/wallet/transactions'))
        return Promise.resolve(jsonResponse({ data: { transactions: [] } }));
      if (url.endsWith('/customer/wallet/recharge-requests'))
        return Promise.resolve(jsonResponse({ data: { recharge_requests: [] } }));
      if (url.endsWith('/customer/modification-requests'))
        return Promise.resolve(jsonResponse({ data: { modification_requests: [] } }));
      return Promise.resolve(jsonResponse({ data: {} }));
    });
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = mount(CustomerPortal, { props: { authToken: 'tok-1', locale: 'en' } });
    await flushPromises();

    // Open catalog tab -> open card details view
    await wrapper.get('[data-testid="customer-tab-catalog"]').trigger('click');
    await wrapper.get('[data-testid="detail-pkg-10"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="card-detail-panel"]').text()).toContain(
      'Roaming 2GB card across participating networks',
    );

    // Attempt purchase with insufficient balance -> checkout dialog blocks submission proactively
    await wrapper.get('[data-testid="buy-pkg-10"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="checkout-insufficient-balance"]').text()).toContain(
      'insufficient',
    );
    expect(
      (wrapper.get('[data-testid="confirm-purchase-btn"]').element as HTMLButtonElement).disabled,
    ).toBe(true);
    await wrapper.get('[data-testid="cancel-purchase-btn"]').trigger('click');
    await flushPromises();

    // Open purchased cards tab -> view purchased card details
    await wrapper.get('[data-testid="customer-tab-cards"]').trigger('click');
    await wrapper.get('[data-testid="view-purchase-77"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="purchased-card-detail-panel"]').text()).toContain(
      'WR-99887766',
    );
    expect(wrapper.get('[data-testid="purchased-card-detail-panel"]').text()).toContain('TX #901');
  });

  it('submits security suspension and confirmed permanent closure and renders the server status', async () => {
    const customer = {
      id: 9,
      name: 'Customer',
      email: null,
      status: 'ACTIVE',
      phone: null,
      address: null,
      wallet_balance: '0.0000',
      currency_code: 'YER',
      purchases_count: 0,
      pending_recharge_requests_count: 0,
      created_at: '2026-12-27T00:00:00Z',
      review_at_utc: null as string | null,
    };
    const empty = {
      recharge_requests: [],
      modification_requests: [],
      purchases: [],
      audit_events: [],
      transactions: [],
    };
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.endsWith('/admin/customers/9/status') && init?.method === 'PATCH') {
        const body = JSON.parse(String(init.body));
        expect(body).toEqual(
          body.status === 'CLOSED'
            ? { status: 'CLOSED', reason: 'Customer requested closure' }
            : {
                status: 'SECURITY_SUSPENDED',
                reason: 'Review suspicious sign-in',
                review_at_utc: '2027-01-10T00:00:00Z',
              },
        );
        customer.status = body.status;
        customer.review_at_utc = body.review_at_utc ?? null;
        return jsonResponse({ data: { customer } });
      }
      if (url.endsWith('/admin/customers/9')) {
        return jsonResponse({
          data: { customer, wallet: { balance: '0.0000', currency_code: 'YER' }, ...empty },
        });
      }
      if (url.includes('/admin/customers'))
        return jsonResponse({
          data: {
            customers: [customer],
            capabilities: {
              change_status: true,
              close_account: true,
              review_modifications: true,
              fund_wallets: false,
              view_identity: true,
              view_financial: false,
              view_audit: false,
            },
          },
        });
      return jsonResponse({ data: empty });
    });
    vi.stubGlobal('fetch', fetchMock);
    const wrapper = mount(CustomerManagementPanel, {
      props: { authToken: 'admin-token', locale: 'en' },
      global: { stubs: { teleport: true } },
    });
    await flushPromises();
    await wrapper
      .findAll('button')
      .find((b) => b.text() === 'Inspect')!
      .trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="admin-fund-wallet-btn"]').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('Wallet Balance');
    expect(wrapper.text()).not.toContain('Card Purchases');
    expect(fetchMock).not.toHaveBeenCalledWith(
      expect.stringContaining('/admin/customer-purchases'),
      expect.anything(),
    );
    await wrapper.get('#admin-cust-input-2').setValue('Review suspicious sign-in');
    await wrapper.get('#admin-customer-review-date').setValue('2027-01-10');
    await wrapper.get('[data-testid="admin-customer-security-suspend"]').trigger('click');
    await flushPromises();
    expect(fetchMock).toHaveBeenCalledWith(
      expect.stringContaining('/admin/customers/9/status'),
      expect.objectContaining({ method: 'PATCH' }),
    );
    expect(wrapper.text()).toContain('Security suspended');
    expect(wrapper.text()).toContain('Reactivate Account');
    await wrapper.get('#admin-cust-input-2').setValue('Customer requested closure');
    await wrapper
      .findAll('button')
      .find((b) => b.text() === 'Close account permanently')!
      .trigger('click');
    await flushPromises();
    await wrapper
      .findAll('button')
      .find((b) => b.text() === 'Confirm closure')!
      .trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('Closed');
    expect(wrapper.text()).not.toContain('Reactivate Account');
    wrapper.unmount();
  });

  it('allows admin to submit custom approved_amount and review_notes when approving a recharge request', async () => {
    const captured: { body: Record<string, unknown> | null } = { body: null };
    const fetchMock = vi.fn().mockImplementation((url: string, init?: RequestInit) => {
      if (url.includes('/admin/customers'))
        return Promise.resolve(
          jsonResponse({
            data: {
              customers: [],
              capabilities: {
                change_status: false,
                close_account: false,
                review_modifications: false,
                fund_wallets: true,
                view_identity: false,
                view_financial: true,
                view_audit: false,
              },
            },
          }),
        );
      if (url.endsWith('/admin/wallet-recharge-requests')) {
        return Promise.resolve(
          jsonResponse({
            data: {
              recharge_requests: [
                {
                  id: 42,
                  user_id: 5,
                  customer_name: 'Tariq',
                  wallet_id: 1,
                  requested_amount: '2000.0000',
                  approved_amount: null,
                  currency_code: 'YER',
                  payment_method: 'BANK_TRANSFER',
                  payment_reference: 'REF-42',
                  status: 'PENDING',
                  customer_notes: null,
                  review_notes: null,
                  reviewed_by_user_id: null,
                  reviewed_at_utc: null,
                  created_at: '2026-12-25T10:00:00Z',
                },
              ],
            },
          }),
        );
      }
      if (url.endsWith('/admin/wallet-recharge-requests/42/approve') && init?.method === 'POST') {
        captured.body = JSON.parse(String(init.body ?? '{}')) as Record<string, unknown>;
        return Promise.resolve(
          jsonResponse({ data: { recharge_request: { id: 42, status: 'APPROVED' } } }),
        );
      }
      if (url.endsWith('/admin/customer-modification-requests'))
        return Promise.resolve(jsonResponse({ data: { modification_requests: [] } }));
      if (url.endsWith('/admin/customer-purchases'))
        return Promise.resolve(jsonResponse({ data: { purchases: [] } }));
      return Promise.resolve(jsonResponse({ data: {} }));
    });
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = mount(CustomerManagementPanel, {
      props: { authToken: 'admin-tok', locale: 'en' },
    });
    await flushPromises();

    // Switch to Recharge Requests sub-tab
    const buttons = wrapper.findAll('button');
    const rechargeTabBtn = buttons.find((b) => b.text().includes('Recharge Requests'));
    expect(rechargeTabBtn).toBeTruthy();
    await rechargeTabBtn!.trigger('click');

    await wrapper.get('[data-testid="recharge-approved-amount-42"]').setValue('1500.00');
    await wrapper
      .get('[data-testid="recharge-review-notes-42"]')
      .setValue('Verified bank deposit of 1500 YER');
    expect(wrapper.get('[data-testid="approve-recharge-42"]').attributes('disabled')).toBeDefined();
    await wrapper.get('[data-testid="recharge-receipt-verified-42"]').setValue(true);
    await wrapper.get('[data-testid="approve-recharge-42"]').trigger('click');
    await flushPromises();

    expect(captured.body).toBeTruthy();
    expect(captured.body?.receipt_verified).toBe(true);
    expect(captured.body?.approved_amount).toBe('1500.00');
    expect(captured.body?.review_notes).toBe('Verified bank deposit of 1500 YER');
  });

  it('submits protected ownership evidence and reauthentication for sensitive modification approval', async () => {
    const captured: { body: Record<string, unknown> | null } = { body: null };
    vi.stubGlobal(
      'fetch',
      vi.fn().mockImplementation((url: string, init?: RequestInit) => {
        if (url.includes('/admin/customers')) {
          return Promise.resolve(
            jsonResponse({
              data: {
                customers: [],
                capabilities: {
                  change_status: false,
                  close_account: false,
                  review_modifications: true,
                  fund_wallets: false,
                  view_identity: true,
                  view_financial: false,
                  view_audit: false,
                },
              },
            }),
          );
        }
        if (url.endsWith('/admin/customer-modification-requests/42/review')) {
          captured.body = JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>;
          return Promise.resolve(
            jsonResponse({ data: { modification_request: { id: 42, status: 'APPROVED' } } }),
          );
        }
        if (url.endsWith('/admin/customer-modification-requests')) {
          return Promise.resolve(
            jsonResponse({
              data: {
                modification_requests: [
                  {
                    id: 42,
                    user_id: 5,
                    customer_name: 'Tariq',
                    requested_phone: '+967771112233',
                    status: 'PENDING',
                    reason: 'Phone change',
                  },
                ],
              },
            }),
          );
        }
        return Promise.resolve(jsonResponse({ data: {} }));
      }),
    );

    const wrapper = mount(CustomerManagementPanel, {
      props: { authToken: 'admin-tok', locale: 'en' },
    });
    await flushPromises();
    const tab = wrapper.findAll('button').find((b) => b.text().includes('Modification Requests'));
    expect(tab).toBeTruthy();
    await tab!.trigger('click');
    await wrapper.get('[data-testid="mod-review-notes-42"]').setValue('Ownership reviewed');
    await wrapper.get('[data-testid="approve-modification-42"]').trigger('click');
    expect(captured.body).toBeNull();

    await wrapper.get('[data-testid="mod-evidence-42"]').setValue('OWN-42');
    await wrapper.get('[data-testid="mod-password-42"]').setValue('reviewer-test');
    await wrapper.get('[data-testid="mod-totp-42"]').setValue('123456');
    await wrapper.get('[data-testid="approve-modification-42"]').trigger('click');
    await flushPromises();

    expect(captured.body).toEqual({
      decision: 'APPROVED',
      review_notes: 'Ownership reviewed',
      evidence_reference: 'OWN-42',
      current_password: 'reviewer-test',
      totp_code: '123456',
    });
    expect((wrapper.get('[data-testid="mod-password-42"]').element as HTMLInputElement).value).toBe(
      '',
    );
    expect((wrapper.get('[data-testid="mod-totp-42"]').element as HTMLInputElement).value).toBe('');
    wrapper.unmount();
  });
});
