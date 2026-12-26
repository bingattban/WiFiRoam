import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { CustomerCardCatalogItem } from '../api/customerPortal';
import CustomerPortal from '../views/CustomerPortal.vue';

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
      (wrapper.find('[data-testid="confirm-purchase-btn"]').element as HTMLButtonElement).disabled,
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
      (wrapper.find('[data-testid="confirm-purchase-btn"]').element as HTMLButtonElement).disabled,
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
