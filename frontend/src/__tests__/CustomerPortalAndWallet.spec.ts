import { flushPromises, mount, enableAutoUnmount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  submitCustomerRechargeRequest,
  uploadCustomerRechargeEvidence,
  type CustomerCardCatalogItem,
} from '../api/customerPortal';
import CustomerPortal from '../portals/customer/CustomerPortal.vue';
import CustomerManagementPanel from '../portals/admin/components/admin/CustomerManagementPanel.vue';
import ConsumptionAccountingDashboard from '../portals/admin/components/finance/ConsumptionAccountingDashboard.vue';
import PartnerFinancialDashboard from '../portals/partner/components/PartnerFinancialDashboard.vue';
import { useSessionStore } from '../stores/sessionStore';
import PortalSignIn from '../portals/auth/PortalSignIn.vue';

// Additional isolation required when formerly separate files share a worker module.
enableAutoUnmount(afterEach);
afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
  vi.useRealTimers();
  setActivePinia(undefined);
  localStorage.clear();
  sessionStorage.clear();
});

describe('CustomerCatalogAndCheckoutStage07', () => {
  function jsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
      status,
      headers: { 'Content-Type': 'application/json' },
    });
  }

  const SAMPLE_CATALOG: CustomerCardCatalogItem[] = [
    {
      package_id: 1,
      package_version_id: 11,
      code: 'PKG-5GB',
      name_ar: 'باقة 5 جيجا تجوال',
      name_en: '5 GB Roaming Card',
      version_number: 1,
      description_ar: 'باقة تجوال سريعة 5 جيجا',
      description_en: 'Fast 5 GB roaming card',
      price_amount: '1000.0000',
      currency_code: 'YER',
      data_limit_bytes: 5_000_000_000,
      time_limit_seconds: 0,
      validity_duration_seconds: 604_800,
      rate_limit_down_kbps: 10_000,
      rate_limit_up_kbps: 5_000,
      credential_mode: 'USERNAME_ONLY',
      package_model: 'DATA_QUOTA',
      available_inventory_count: 10,
      is_available: true,
      min_purchase_quantity: 1,
      max_purchase_quantity: 5,
    },
    {
      package_id: 2,
      package_version_id: 22,
      code: 'PKG-2GB',
      name_ar: 'باقة 2 جيجا يومية',
      name_en: '2 GB Daily Card',
      version_number: 1,
      description_ar: 'باقة اقتصادية 2 جيجا',
      description_en: 'Budget 2 GB daily card',
      price_amount: '450.0000',
      currency_code: 'YER',
      data_limit_bytes: 2_000_000_000,
      time_limit_seconds: 0,
      validity_duration_seconds: 86_400,
      rate_limit_down_kbps: 5_000,
      rate_limit_up_kbps: 2_000,
      credential_mode: 'USERNAME_AND_PASSWORD',
      package_model: 'DATA_QUOTA',
      available_inventory_count: 3,
      is_available: true,
      min_purchase_quantity: 1,
      max_purchase_quantity: 5,
    },
  ];

  interface MockPortalOptions {
    walletBalance?: string;
    walletStatus?: string;
    accountStatus?: string;
    catalog?: CustomerCardCatalogItem[];
    onCardDetail?: (packageId: number) => Promise<Response> | Response;
    onWallet?: () => Promise<Response> | Response;
    onPurchase?: (body: Record<string, unknown>) => Promise<Response> | Response;
    onDashboard?: () => Promise<Response> | Response;
  }

  function createPortalFetchMock(opts: MockPortalOptions = {}) {
    const walletBalance = opts.walletBalance ?? '5000.0000';
    const walletStatus = opts.walletStatus ?? 'ACTIVE';
    const accountStatus = opts.accountStatus ?? 'ACTIVE';
    const catalog = opts.catalog ?? SAMPLE_CATALOG;

    return vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      const method = (init?.method ?? 'GET').toUpperCase();

      if (url.includes('/api/v1/customer/dashboard')) {
        if (opts.onDashboard) return opts.onDashboard();
        return jsonResponse({
          data: {
            profile: {
              id: 42,
              name: 'سارة العميل',
              email: 'sara@example.com',
              phone: null,
              address: null,
              status: accountStatus,
            },
            wallet: {
              id: 7,
              user_id: 42,
              balance: walletBalance,
              currency_code: 'YER',
              status: walletStatus,
            },
            counts: {
              purchased_cards: 0,
              pending_recharge_requests: 0,
              pending_modification_requests: 0,
            },
            recent_purchases: [],
            recent_transactions: [],
          },
        });
      }

      if (url.match(/\/api\/v1\/customer\/cards\/\d+$/)) {
        const id = Number(url.split('/').pop());
        if (opts.onCardDetail) return opts.onCardDetail(id);
        const found = catalog.find((c) => c.package_id === id);
        if (!found) {
          return jsonResponse(
            { error: { code: 'CARD_NOT_FOUND', message: 'Card not available' } },
            404,
          );
        }
        return jsonResponse({ data: { card: found } });
      }

      if (url.endsWith('/api/v1/customer/cards')) {
        return jsonResponse({ data: { cards: catalog } });
      }

      if (url.endsWith('/api/v1/customer/wallet')) {
        if (opts.onWallet) return opts.onWallet();
        return jsonResponse({
          data: {
            wallet: {
              id: 7,
              user_id: 42,
              balance: walletBalance,
              currency_code: 'YER',
              status: walletStatus,
            },
          },
        });
      }

      if (url.endsWith('/api/v1/customer/wallet/transactions')) {
        return jsonResponse({
          data: {
            wallet: {
              id: 7,
              user_id: 42,
              balance: walletBalance,
              currency_code: 'YER',
              status: walletStatus,
            },
            transactions: [],
          },
        });
      }

      if (url.endsWith('/api/v1/customer/wallet/recharge-requests')) {
        return jsonResponse({ data: { recharge_requests: [] } });
      }

      if (url.endsWith('/api/v1/customer/modification-requests')) {
        return jsonResponse({ data: { modification_requests: [] } });
      }

      if (url.endsWith('/api/v1/customer/purchases') && method === 'GET') {
        return jsonResponse({ data: { purchases: [] } });
      }

      if (url.endsWith('/api/v1/customer/purchases') && method === 'POST') {
        const body = init?.body ? (JSON.parse(String(init.body)) as Record<string, unknown>) : {};
        if (opts.onPurchase) return opts.onPurchase(body);
        const qty = Number(body.quantity ?? 1);
        const cards = Array.from({ length: qty }, (_, idx) => ({
          voucher_id: 500 + idx,
          username: `WR-CARD-00${idx + 1}`,
          password: idx % 2 === 0 ? null : `PASS-00${idx + 1}`,
          credential_mode: 'USERNAME_ONLY',
          status: 'ACTIVE',
          data_limit_bytes: 5_000_000_000,
          consumed_bytes: 0,
          remaining_bytes: 5_000_000_000,
          validity_duration_seconds: 604_800,
          activated_at_utc: null,
          expires_at_utc: null,
        }));
        const purchases = cards.map((card, idx) => ({
          id: 900 + idx,
          order_id: 700,
          user_id: 42,
          package_id: 1,
          package_version_id: 11,
          package_code: 'PKG-5GB',
          package_name_ar: 'باقة 5 جيجا تجوال',
          package_name_en: '5 GB Roaming Card',
          price_amount: '1000.0000',
          currency_code: 'YER',
          status: 'COMPLETED',
          idempotency_key: String(body.idempotency_key ?? ''),
          wallet_transaction_id: 800,
          journal_entry_id: 801,
          purchased_at_utc: '2026-12-25T10:00:00Z',
          card,
        }));
        const total = `${(qty * 1000).toFixed(4)}`;
        const after = `${(Number(walletBalance) - qty * 1000).toFixed(4)}`;
        return jsonResponse({
          data: {
            idempotent_replay: false,
            order: {
              id: 700,
              user_id: 42,
              package_id: 1,
              package_version_id: 11,
              quantity: qty,
              unit_price_amount: '1000.0000',
              total_amount: total,
              currency_code: 'YER',
              status: 'COMPLETED',
              idempotency_key: String(body.idempotency_key ?? ''),
              wallet_transaction_id: 800,
              journal_entry_id: 801,
              purchased_at_utc: '2026-12-25T10:00:00Z',
            },
            purchase: purchases[0],
            purchases,
            card: cards[0],
            cards,
            wallet: {
              id: 7,
              user_id: 42,
              currency_code: 'YER',
              balance: after,
              balance_before: walletBalance,
              balance_after: after,
              status: 'ACTIVE',
            },
          },
        });
      }

      return jsonResponse({ data: {} });
    });
  }

  describe('Stage 07 — Complete Customer Catalog and Secure Checkout Interface', () => {
    beforeEach(() => {
      setActivePinia(createPinia());
    });

    afterEach(() => {
      vi.restoreAllMocks();
    });

    it('supports Arabic RTL and English LTR layouts, search, sorting, availability badges, speed, device limit, and validity notice', async () => {
      vi.stubGlobal('fetch', createPortalFetchMock());

      const arWrapper = mount(CustomerPortal, {
        props: { authToken: 'cust-token', locale: 'ar' },
      });
      await flushPromises();
      expect(arWrapper.find('[data-testid="customer-portal"]').attributes('dir')).toBe('rtl');
      await arWrapper.find('[data-testid="customer-tab-catalog"]').trigger('click');
      await flushPromises();

      expect(arWrapper.find('[data-testid="catalog-validity-notice"]').text()).toContain(
        'أول مصادقة ناجحة',
      );
      expect(arWrapper.find('[data-testid="pkg-availability-2"]').text()).toContain(
        'مخزون منخفض (3)',
      );
      expect(arWrapper.find('[data-testid="catalog-card-1"]').text()).toContain(
        '10 Mbps ↓ / 5 Mbps ↑',
      );
      expect(arWrapper.find('[data-testid="catalog-card-1"]').text()).toContain('1 جهاز نشط');

      // Search & sort in English LTR
      const enWrapper = mount(CustomerPortal, {
        props: { authToken: 'cust-token', locale: 'en' },
      });
      await flushPromises();
      expect(enWrapper.find('[data-testid="customer-portal"]').attributes('dir')).toBe('ltr');
      await enWrapper.find('[data-testid="customer-tab-catalog"]').trigger('click');
      await flushPromises();

      // Sort by price ascending -> PKG-2GB (450) should come before PKG-5GB (1000)
      await enWrapper.find('#catalog-sort-select').setValue('price_asc');
      await flushPromises();
      const cardsAfterSort = enWrapper.findAll('[data-testid^="catalog-card-"]');
      expect(cardsAfterSort[0].attributes('data-testid')).toBe('catalog-card-2');
      expect(cardsAfterSort[1].attributes('data-testid')).toBe('catalog-card-1');

      // Filter by search query
      await enWrapper.find('[data-testid="catalog-search-input"]').setValue('Daily');
      await flushPromises();
      expect(enWrapper.findAll('[data-testid^="catalog-card-"]')).toHaveLength(1);
      expect(enWrapper.find('[data-testid="catalog-card-2"]').exists()).toBe(true);
    });

    it('validates integer quantities strictly and rejects zero, negative, fractional, malformed, and excessive values', async () => {
      vi.stubGlobal('fetch', createPortalFetchMock());

      const wrapper = mount(CustomerPortal, {
        props: { authToken: 'cust-token', locale: 'en' },
      });
      await flushPromises();
      await wrapper.find('[data-testid="customer-tab-catalog"]').trigger('click');
      await flushPromises();

      const qtyInput = wrapper.find('[data-testid="pkg-qty-input-1"]');
      const buyBtn = wrapper.find('[data-testid="buy-pkg-1"]');

      for (const invalidVal of ['0', '-2', '1.5', 'abc', '99']) {
        await qtyInput.setValue(invalidVal);
        await flushPromises();
        expect(wrapper.find('[data-testid="pkg-qty-error-1"]').exists()).toBe(true);
        expect((buyBtn.element as HTMLButtonElement).disabled).toBe(true);
      }

      // Valid quantity 3 enables button and updates exact total preview
      await qtyInput.setValue('3');
      await flushPromises();
      expect(wrapper.find('[data-testid="pkg-qty-error-1"]').exists()).toBe(false);
      expect((buyBtn.element as HTMLButtonElement).disabled).toBe(false);
      expect(wrapper.find('[data-testid="pkg-total-1"]').text()).toContain('3,000.00 YER');
    });

    it('supports keyboard navigation (Escape closes dialog) and ARIA dialog semantics', async () => {
      vi.stubGlobal('fetch', createPortalFetchMock());

      const wrapper = mount(CustomerPortal, {
        props: { authToken: 'cust-token', locale: 'en' },
        attachTo: document.body,
      });
      await flushPromises();
      await wrapper.find('[data-testid="customer-tab-catalog"]').trigger('click');
      await flushPromises();

      await wrapper.find('[data-testid="buy-pkg-1"]').trigger('click');
      await flushPromises();

      const dialog = wrapper.find('[data-testid="purchase-confirm-panel"]');
      expect(dialog.exists()).toBe(true);
      expect(dialog.attributes('role')).toBe('dialog');
      expect(dialog.attributes('aria-modal')).toBe('true');
      expect(dialog.attributes('aria-labelledby')).toBe('checkout-dialog-title');

      window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
      await flushPromises();
      expect(wrapper.find('[data-testid="purchase-confirm-panel"]').exists()).toBe(false);
      wrapper.unmount();
    });

    it('detects authoritative price change during checkout and requires renewed explicit confirmation', async () => {
      const fetchMock = createPortalFetchMock({
        onCardDetail: () =>
          jsonResponse({
            data: {
              card: {
                ...SAMPLE_CATALOG[0],
                price_amount: '1250.0000',
              },
            },
          }),
      });
      vi.stubGlobal('fetch', fetchMock);

      const wrapper = mount(CustomerPortal, {
        props: { authToken: 'cust-token', locale: 'en' },
      });
      await flushPromises();
      await wrapper.find('[data-testid="customer-tab-catalog"]').trigger('click');
      await flushPromises();

      await wrapper.find('[data-testid="buy-pkg-1"]').trigger('click');
      await flushPromises();

      expect(wrapper.find('[data-testid="checkout-price-changed-alert"]').exists()).toBe(true);
      expect(wrapper.find('[data-testid="checkout-unit-price"]').text()).toContain('1,250.00 YER');

      const confirmBtn = wrapper.find('[data-testid="confirm-purchase-btn"]');
      expect((confirmBtn.element as HTMLButtonElement).disabled).toBe(true);

      // Acknowledge updated authoritative price
      await wrapper.find('[data-testid="confirm-price-change-checkbox"]').setValue(true);
      await flushPromises();
      expect((confirmBtn.element as HTMLButtonElement).disabled).toBe(false);
    });

    it('blocks checkout when authoritative inventory drops below requested quantity or becomes unavailable', async () => {
      vi.stubGlobal(
        'fetch',
        createPortalFetchMock({
          onCardDetail: () =>
            jsonResponse({
              data: {
                card: {
                  ...SAMPLE_CATALOG[0],
                  available_inventory_count: 1,
                  is_available: true,
                },
              },
            }),
        }),
      );

      const wrapper = mount(CustomerPortal, {
        props: { authToken: 'cust-token', locale: 'en' },
      });
      await flushPromises();
      await wrapper.find('[data-testid="customer-tab-catalog"]').trigger('click');
      await flushPromises();

      await wrapper.find('[data-testid="pkg-qty-input-1"]').setValue('3');
      await wrapper.find('[data-testid="buy-pkg-1"]').trigger('click');
      await flushPromises();

      expect(wrapper.find('[data-testid="checkout-inventory-alert"]').exists()).toBe(true);
      expect(
        (wrapper.find('[data-testid="confirm-purchase-btn"]').element as HTMLButtonElement)
          .disabled,
      ).toBe(true);
    });

    it('blocks checkout on insufficient wallet balance and provides direct recharge navigation', async () => {
      vi.stubGlobal('fetch', createPortalFetchMock({ walletBalance: '1500.0000' }));

      const wrapper = mount(CustomerPortal, {
        props: { authToken: 'cust-token', locale: 'en' },
      });
      await flushPromises();
      await wrapper.find('[data-testid="customer-tab-catalog"]').trigger('click');
      await flushPromises();

      await wrapper.find('[data-testid="pkg-qty-input-1"]').setValue('2');
      await wrapper.find('[data-testid="buy-pkg-1"]').trigger('click');
      await flushPromises();

      expect(wrapper.find('[data-testid="checkout-balance-before"]').text()).toContain(
        '1,500.00 YER',
      );
      expect(wrapper.find('[data-testid="checkout-total-price"]').text()).toContain('2,000.00 YER');
      expect(wrapper.find('[data-testid="checkout-insufficient-balance"]').exists()).toBe(true);
      expect(
        (wrapper.find('[data-testid="confirm-purchase-btn"]').element as HTMLButtonElement)
          .disabled,
      ).toBe(true);

      await wrapper.find('[data-testid="checkout-request-recharge-btn"]').trigger('click');
      await flushPromises();
      expect(wrapper.find('[data-testid="submit-recharge-btn"]').exists()).toBe(true);
    });

    it('completes a multi-card purchase, displays all allocated cards masked by default, reveals on demand, and never logs credentials', async () => {
      const logSpy = vi.spyOn(console, 'log').mockImplementation(() => {});
      const infoSpy = vi.spyOn(console, 'info').mockImplementation(() => {});
      const submittedBodies: Array<Record<string, unknown>> = [];

      const baseMock = createPortalFetchMock({
        walletBalance: '5000.0000',
      });
      vi.stubGlobal(
        'fetch',
        vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
          if (String(input).endsWith('/api/v1/customer/purchases') && init?.method === 'POST') {
            submittedBodies.push(JSON.parse(String(init.body)) as Record<string, unknown>);
          }
          return baseMock(input, init);
        }),
      );

      const wrapper = mount(CustomerPortal, {
        props: { authToken: 'cust-token', locale: 'en' },
      });
      await flushPromises();
      await wrapper.find('[data-testid="customer-tab-catalog"]').trigger('click');
      await flushPromises();

      await wrapper.find('[data-testid="pkg-qty-input-1"]').setValue('3');
      await wrapper.find('[data-testid="buy-pkg-1"]').trigger('click');
      await flushPromises();

      await wrapper.find('[data-testid="confirm-purchase-btn"]').trigger('click');
      await flushPromises();

      expect(submittedBodies).toHaveLength(1);
      expect(submittedBodies[0].quantity).toBe(3);
      expect(typeof submittedBodies[0].idempotency_key).toBe('string');

      // All 3 cards rendered, masked by default
      const successCard = wrapper.find('[data-testid="purchase-success-card"]');
      expect(successCard.exists()).toBe(true);
      expect(wrapper.findAll('[data-testid^="allocated-card-5"]')).toHaveLength(3);
      expect(wrapper.find('[data-testid="allocated-card-username-500"]').text()).not.toContain(
        'WR-CARD-001',
      );

      // Explicit Reveal shows credential
      await wrapper.find('[data-testid="reveal-card-500"]').trigger('click');
      await flushPromises();
      expect(wrapper.find('[data-testid="allocated-card-username-500"]').text()).toContain(
        'WR-CARD-001',
      );

      // Zero credential logging
      expect(logSpy).not.toHaveBeenCalled();
      expect(infoSpy).not.toHaveBeenCalled();
    });

    it('reuses the exact same idempotency_key when retrying after a network interruption', async () => {
      const seenKeys: string[] = [];
      let attempt = 0;

      vi.stubGlobal(
        'fetch',
        createPortalFetchMock({
          onPurchase: async (body) => {
            attempt += 1;
            seenKeys.push(String(body.idempotency_key ?? ''));
            if (attempt === 1) {
              throw new TypeError('Failed to fetch');
            }
            return jsonResponse({
              data: {
                idempotent_replay: true,
                purchase: {
                  id: 901,
                  user_id: 42,
                  package_id: 1,
                  package_version_id: 11,
                  package_code: 'PKG-5GB',
                  package_name_ar: 'باقة 5 جيجا تجوال',
                  package_name_en: '5 GB Roaming Card',
                  price_amount: '1000.0000',
                  currency_code: 'YER',
                  status: 'COMPLETED',
                  idempotency_key: String(body.idempotency_key),
                  wallet_transaction_id: 800,
                  journal_entry_id: 801,
                  purchased_at_utc: '2026-12-25T10:00:00Z',
                  card: {
                    voucher_id: 601,
                    username: 'WR-RETRY-001',
                    password: null,
                    credential_mode: 'USERNAME_ONLY',
                    status: 'ACTIVE',
                    data_limit_bytes: 5_000_000_000,
                    consumed_bytes: 0,
                    remaining_bytes: 5_000_000_000,
                    validity_duration_seconds: 604_800,
                    activated_at_utc: null,
                    expires_at_utc: null,
                  },
                },
                wallet: {
                  id: 7,
                  user_id: 42,
                  currency_code: 'YER',
                  balance: '4000.0000',
                  balance_before: '5000.0000',
                  balance_after: '4000.0000',
                  status: 'ACTIVE',
                },
              },
            });
          },
        }),
      );

      const wrapper = mount(CustomerPortal, {
        props: { authToken: 'cust-token', locale: 'en' },
      });
      await flushPromises();
      await wrapper.find('[data-testid="customer-tab-catalog"]').trigger('click');
      await flushPromises();

      await wrapper.find('[data-testid="buy-pkg-1"]').trigger('click');
      await flushPromises();

      // First submit triggers network failure
      await wrapper.find('[data-testid="confirm-purchase-btn"]').trigger('click');
      await flushPromises();
      expect(wrapper.find('[data-testid="checkout-network-retry-alert"]').exists()).toBe(true);

      // Second submit (Safe Retry) MUST reuse the exact same idempotency_key
      await wrapper.find('[data-testid="confirm-purchase-btn"]').trigger('click');
      await flushPromises();
      expect(seenKeys).toHaveLength(2);
      expect(seenKeys[0]).toBe(seenKeys[1]);
      expect(wrapper.find('[data-testid="purchase-success-card"]').exists()).toBe(true);
    });

    it('prevents duplicate submissions on rapid repeated clicks while a purchase request is in flight', async () => {
      let resolvePurchase!: (res: Response) => void;
      let purchaseCalls = 0;

      vi.stubGlobal(
        'fetch',
        createPortalFetchMock({
          onPurchase: () => {
            purchaseCalls += 1;
            return new Promise<Response>((resolve) => {
              resolvePurchase = resolve;
            });
          },
        }),
      );

      const wrapper = mount(CustomerPortal, {
        props: { authToken: 'cust-token', locale: 'en' },
      });
      await flushPromises();
      await wrapper.find('[data-testid="customer-tab-catalog"]').trigger('click');
      await flushPromises();

      await wrapper.find('[data-testid="buy-pkg-1"]').trigger('click');
      await flushPromises();

      const confirmBtn = wrapper.find('[data-testid="confirm-purchase-btn"]');
      void confirmBtn.trigger('click');
      void confirmBtn.trigger('click');
      void confirmBtn.trigger('click');

      expect(purchaseCalls).toBe(1);

      resolvePurchase(
        jsonResponse({
          data: {
            idempotent_replay: false,
            purchase: {
              id: 902,
              user_id: 42,
              package_id: 1,
              package_version_id: 11,
              package_code: 'PKG-5GB',
              package_name_ar: 'باقة 5 جيجا تجوال',
              package_name_en: '5 GB Roaming Card',
              price_amount: '1000.0000',
              currency_code: 'YER',
              status: 'COMPLETED',
              idempotency_key: 'k',
              wallet_transaction_id: 800,
              journal_entry_id: 801,
              purchased_at_utc: '2026-12-25T10:00:00Z',
              card: {
                voucher_id: 602,
                username: 'WR-ONCE-001',
                password: null,
                credential_mode: 'USERNAME_ONLY',
                status: 'ACTIVE',
                data_limit_bytes: 5_000_000_000,
                consumed_bytes: 0,
                remaining_bytes: 5_000_000_000,
                validity_duration_seconds: 604_800,
                activated_at_utc: null,
                expires_at_utc: null,
              },
            },
            wallet: {
              id: 7,
              user_id: 42,
              currency_code: 'YER',
              balance: '4000.0000',
              status: 'ACTIVE',
            },
          },
        }),
      );
      await flushPromises();
      expect(purchaseCalls).toBe(1);
      expect(wrapper.find('[data-testid="purchase-success-card"]').exists()).toBe(true);
    });

    it('handles unauthorized 401 and 403 API responses cleanly', async () => {
      vi.stubGlobal(
        'fetch',
        createPortalFetchMock({
          onDashboard: () =>
            jsonResponse({ error: { code: 'UNAUTHORIZED', message: 'Unauthenticated' } }, 401),
        }),
      );

      const wrapper401 = mount(CustomerPortal, {
        props: { authToken: 'expired-token', locale: 'en' },
      });
      await flushPromises();
      expect(wrapper401.find('[data-testid="unauthorized-banner"]').exists()).toBe(true);

      // 403 during purchase submission
      vi.stubGlobal(
        'fetch',
        createPortalFetchMock({
          onPurchase: () =>
            jsonResponse({ error: { code: 'FORBIDDEN', message: 'Customer role required' } }, 403),
        }),
      );

      const wrapper403 = mount(CustomerPortal, {
        props: { authToken: 'wrong-role-token', locale: 'en' },
      });
      await flushPromises();
      await wrapper403.find('[data-testid="customer-tab-catalog"]').trigger('click');
      await flushPromises();
      await wrapper403.find('[data-testid="buy-pkg-1"]').trigger('click');
      await flushPromises();
      await wrapper403.find('[data-testid="confirm-purchase-btn"]').trigger('click');
      await flushPromises();

      expect(wrapper403.find('[data-testid="checkout-unauthorized-alert"]').exists()).toBe(true);
      expect(wrapper403.find('[data-testid="unauthorized-banner"]').exists()).toBe(true);
    });
  });
});

describe('CustomerPortalAndAccounting', () => {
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

      const giftItem = {
        ...purchaseItem,
        id: 78,
        received_as_gift: true,
        purchase_order_id: null,
        line_number: null,
        price_amount: null,
        idempotency_key: null,
        wallet_transaction_id: null,
        journal_entry_id: null,
        purchased_at_utc: null,
        card: { ...purchaseItem.card, voucher_id: 502, username: 'WR-GIFT-01' },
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
                  purchased_cards: 2,
                  pending_recharge_requests: 0,
                  pending_modification_requests: 0,
                },
                recent_purchases: [purchaseItem, giftItem],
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
          return Promise.resolve(jsonResponse({ data: { purchases: [purchaseItem, giftItem] } }));
        if (url.endsWith('/customer/purchases/77'))
          return Promise.resolve(jsonResponse({ data: { purchase: purchaseItem } }));
        if (url.endsWith('/customer/purchases/78'))
          return Promise.resolve(jsonResponse({ data: { purchase: giftItem } }));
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
      expect(wrapper.get('[data-testid="purchased-card-detail-panel"]').text()).toContain(
        'TX #901',
      );

      await wrapper.get('[data-testid="view-purchase-78"]').trigger('click');
      await flushPromises();
      const giftDetail = wrapper.get('[data-testid="purchased-card-detail-panel"]').text();
      expect(giftDetail).toContain('WR-GIFT-01');
      expect(giftDetail).toContain('Gift');
      expect(giftDetail).not.toContain('TX #');
      expect(giftDetail).not.toContain('0.00 YER');
    });

    it('submits security suspension, reviewed reactivation and confirmed permanent closure and renders the server status', async () => {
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
              : body.status === 'ACTIVE'
                ? {
                    status: 'ACTIVE',
                    reason: 'Ownership reviewed',
                    ownership_evidence_reference: 'REVIEW-123',
                    ownership_review_confirmed: true,
                  }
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
      await wrapper.get('#admin-cust-input-2').setValue('Ownership reviewed');
      const statusCalls = () =>
        fetchMock.mock.calls.filter(
          ([input, init]) =>
            String(input).endsWith('/admin/customers/9/status') && init?.method === 'PATCH',
        ).length;
      const beforeReview = statusCalls();
      await wrapper
        .findAll('button')
        .find((b) => b.text() === 'Reactivate Account')!
        .trigger('click');
      await flushPromises();
      expect(statusCalls()).toBe(beforeReview);
      await wrapper.get('#admin-customer-ownership-evidence').setValue('REVIEW-123');
      await wrapper.get('#admin-customer-ownership-reviewed').setValue(true);
      await wrapper
        .findAll('button')
        .find((b) => b.text() === 'Reactivate Account')!
        .trigger('click');
      await flushPromises();
      expect(statusCalls()).toBe(beforeReview + 1);
      expect(customer.status).toBe('ACTIVE');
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
      expect(
        wrapper.get('[data-testid="approve-recharge-42"]').attributes('disabled'),
      ).toBeDefined();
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
      expect(
        (wrapper.get('[data-testid="mod-password-42"]').element as HTMLInputElement).value,
      ).toBe('');
      expect((wrapper.get('[data-testid="mod-totp-42"]').element as HTMLInputElement).value).toBe(
        '',
      );
      wrapper.unmount();
    });
  });
});

describe('Recharge evidence transport', () => {
  it('submits and appends evidence as browser-generated multipart with bearer authorization', async () => {
    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValue(new Response(JSON.stringify({ data: {} }), { status: 201 }));
    const file = new File(['receipt'], 'receipt.png', { type: 'image/png' });
    await submitCustomerRechargeRequest(
      'test-token',
      {
        requested_amount: '25.0000',
        payment_method: 'BANK_TRANSFER',
        payment_reference: 'REF-1',
      },
      [file],
    );
    await uploadCustomerRechargeEvidence('test-token', 42, [file]);
    expect(fetchMock).toHaveBeenCalledTimes(2);
    for (const [, init] of fetchMock.mock.calls) {
      const headers = new Headers(init?.headers);
      expect(headers.get('Authorization')).toBe('Bearer test-token');
      expect(headers.has('Content-Type')).toBe(false);
      expect(init?.body).toBeInstanceOf(FormData);
      expect((init?.body as FormData).get('attachments[]')).toBeInstanceOf(File);
    }
    expect((fetchMock.mock.calls[0][1]?.body as FormData).get('requested_amount')).toBe('25.0000');
    expect(String(fetchMock.mock.calls[1][0])).toContain('/42/evidences');
  });
});
