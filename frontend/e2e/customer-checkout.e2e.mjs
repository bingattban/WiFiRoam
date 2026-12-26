import process from 'node:process';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';

const BASE_URL = process.env.E2E_BASE_URL || 'https://wifiroam.test';
const DIST_DIR = process.env.E2E_DIST_DIR || '';
const CHROMIUM_PATH = process.env.PLAYWRIGHT_CHROMIUM_PATH || '/usr/bin/chromium';

const MIME_MAP = {
  '.html': 'text/html; charset=utf-8',
  '.js': 'application/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.json': 'application/json; charset=utf-8',
};

const CATALOG = [
  {
    package_id: 1,
    package_version_id: 11,
    code: 'PKG-5GB',
    name_ar: 'باقة 5 جيجا تجوال',
    name_en: '5 GB Roaming Card',
    version_number: 1,
    description_ar: 'باقة تجوال 5 جيجا',
    description_en: '5 GB Roaming Card',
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
    description_ar: 'باقة يومية',
    description_en: 'Daily card',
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

async function run() {
  const browser = await chromium.launch({
    executablePath: CHROMIUM_PATH,
    headless: true,
    args: ['--no-sandbox', '--disable-setuid-sandbox'],
  });

  try {
    const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
    const page = await context.newPage();

    let walletBalance = '5000.0000';
    let detailPriceOverride = null;
    let failFirstPurchaseNetwork = false;
    const purchaseKeys = [];
    const consoleLogs = [];
    page.on('console', (msg) => consoleLogs.push(msg.text()));

    if (DIST_DIR) {
      await page.route(`${BASE_URL}/**`, async (route) => {
        const reqUrl = new URL(route.request().url());
        if (reqUrl.pathname.startsWith('/api/v1/')) {
          return route.fallback();
        }
        const relPath =
          reqUrl.pathname === '/' ? 'index.html' : reqUrl.pathname.replace(/^\/+/, '');
        let filePath = path.join(DIST_DIR, relPath);
        if (!fs.existsSync(filePath) || fs.statSync(filePath).isDirectory()) {
          filePath = path.join(DIST_DIR, 'index.html');
        }
        const ext = path.extname(filePath);
        return route.fulfill({
          status: 200,
          contentType: MIME_MAP[ext] || 'application/octet-stream',
          body: fs.readFileSync(filePath),
        });
      });
    }

    await page.route('**/api/v1/**', async (route) => {
      const req = route.request();
      const url = req.url();
      const method = req.method();

      if (url.endsWith('/api/v1/auth/login') && method === 'POST') {
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            data: {
              token: 'e2e-customer-token',
              expires_at_utc: '2026-12-26T00:00:00Z',
              user: {
                id: 42,
                name: 'سارة العميل',
                email: 'sara@example.com',
                roles: ['customer'],
                portal_layer: 'CUSTOMER',
              },
            },
          }),
        });
      }

      if (url.endsWith('/api/v1/customer/dashboard')) {
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            data: {
              profile: {
                id: 42,
                name: 'سارة العميل',
                email: 'sara@example.com',
                status: 'ACTIVE',
                phone: null,
                address: null,
              },
              wallet: {
                id: 7,
                user_id: 42,
                currency_code: 'YER',
                balance: walletBalance,
                status: 'ACTIVE',
              },
              counts: {
                purchased_cards: 0,
                pending_recharge_requests: 0,
                pending_modification_requests: 0,
              },
              recent_purchases: [],
              recent_transactions: [],
            },
          }),
        });
      }

      if (url.endsWith('/api/v1/customer/cards')) {
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({ data: { cards: CATALOG } }),
        });
      }

      if (/\/api\/v1\/customer\/cards\/\d+$/.test(url)) {
        const id = Number(url.split('/').pop());
        const base = CATALOG.find((c) => c.package_id === id);
        const card = detailPriceOverride ? { ...base, price_amount: detailPriceOverride } : base;
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({ data: { card } }),
        });
      }

      if (url.endsWith('/api/v1/customer/wallet')) {
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            data: {
              wallet: {
                id: 7,
                user_id: 42,
                currency_code: 'YER',
                balance: walletBalance,
                status: 'ACTIVE',
              },
            },
          }),
        });
      }

      if (url.endsWith('/api/v1/customer/purchases') && method === 'POST') {
        const payload = JSON.parse(req.postData() || '{}');
        purchaseKeys.push(payload.idempotency_key);
        if (failFirstPurchaseNetwork) {
          failFirstPurchaseNetwork = false;
          return route.abort('failed');
        }
        const qty = Number(payload.quantity || 1);
        const unit = detailPriceOverride || '1000.0000';
        const total = (Number(unit) * qty).toFixed(4);
        const before = walletBalance;
        walletBalance = (Number(walletBalance) - Number(total)).toFixed(4);
        const cards = Array.from({ length: qty }, (_, i) => ({
          voucher_id: 800 + i,
          username: `WR-E2E-00${i + 1}`,
          password: null,
          credential_mode: 'USERNAME_ONLY',
          status: 'ACTIVE',
          data_limit_bytes: 5_000_000_000,
          consumed_bytes: 0,
          remaining_bytes: 5_000_000_000,
          validity_duration_seconds: 604_800,
          activated_at_utc: null,
          expires_at_utc: null,
        }));
        const purchases = cards.map((card, i) => ({
          id: 900 + i,
          order_id: 777,
          user_id: 42,
          package_id: 1,
          package_version_id: 11,
          package_code: 'PKG-5GB',
          package_name_ar: 'باقة 5 جيجا تجوال',
          package_name_en: '5 GB Roaming Card',
          price_amount: unit,
          currency_code: 'YER',
          status: 'COMPLETED',
          idempotency_key: payload.idempotency_key,
          wallet_transaction_id: 601,
          journal_entry_id: 602,
          purchased_at_utc: '2026-12-25T10:00:00Z',
          card,
        }));
        return route.fulfill({
          status: 201,
          contentType: 'application/json',
          body: JSON.stringify({
            data: {
              idempotent_replay: false,
              order: {
                id: 777,
                user_id: 42,
                package_id: 1,
                package_version_id: 11,
                quantity: qty,
                unit_price_amount: unit,
                total_amount: total,
                currency_code: 'YER',
                status: 'COMPLETED',
                idempotency_key: payload.idempotency_key,
                wallet_transaction_id: 601,
                journal_entry_id: 602,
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
                balance: walletBalance,
                balance_before: before,
                balance_after: walletBalance,
                status: 'ACTIVE',
              },
            },
          }),
        });
      }

      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: {
            purchases: [],
            transactions: [],
            recharge_requests: [],
            modification_requests: [],
          },
        }),
      });
    });

    // 1. Visit Customer Portal & Sign In (Arabic RTL default)
    await page.goto(`${BASE_URL}/customer`, { waitUntil: 'networkidle' });
    await page.locator('input[type="email"]').first().fill('sara@example.com');
    await page.locator('input[type="password"]').first().fill('CustomerPass123!');
    await page.locator('button[type="submit"]').first().click();

    await page.getByTestId('customer-portal').waitFor({ state: 'visible' });
    assert.equal(
      await page.getByTestId('customer-portal').getAttribute('dir'),
      'rtl',
      'Customer portal should default to Arabic RTL',
    );

    // 2. Open Catalog Tab & verify desktop responsive layout (no horizontal overflow)
    await page.getByTestId('customer-tab-catalog').click();
    await page.getByTestId('catalog-grid').waitFor({ state: 'visible' });
    const desktopOverflow = await page.evaluate(
      () => document.documentElement.scrollWidth > document.documentElement.clientWidth,
    );
    assert.equal(desktopOverflow, false, 'Desktop viewport should have no horizontal overflow');

    // 3. Test Mobile viewport (375x812) responsive layout
    await page.setViewportSize({ width: 375, height: 812 });
    const mobileOverflow = await page.evaluate(
      () => document.documentElement.scrollWidth > document.documentElement.clientWidth,
    );
    assert.equal(mobileOverflow, false, 'Mobile 375px viewport should have no horizontal overflow');
    await page.setViewportSize({ width: 1280, height: 800 });

    // 4. Test Escape keyboard navigation on checkout dialog
    await page.getByTestId('buy-pkg-1').click();
    await page.getByTestId('purchase-confirm-panel').waitFor({ state: 'visible' });
    await page.keyboard.press('Escape');
    await page.getByTestId('purchase-confirm-panel').waitFor({ state: 'hidden' });

    // 5. Test Price Change Re-Confirmation + Network Interruption Safe Retry + Multi-Card Purchase
    detailPriceOverride = '1100.0000';
    failFirstPurchaseNetwork = true;
    await page.getByTestId('pkg-qty-input-1').fill('2');
    await page.getByTestId('buy-pkg-1').click();
    await page.getByTestId('checkout-price-changed-alert').waitFor({ state: 'visible' });
    assert.equal(
      await page.getByTestId('confirm-purchase-btn').isDisabled(),
      true,
      'Confirm button must stay disabled until price change is acknowledged',
    );
    await page.getByTestId('confirm-price-change-checkbox').check();
    assert.equal(await page.getByTestId('confirm-purchase-btn').isDisabled(), false);

    // First submit triggers network interruption
    await page.getByTestId('confirm-purchase-btn').click();
    await page.getByTestId('checkout-network-retry-alert').waitFor({ state: 'visible' });

    // Retry reuses the EXACT SAME idempotency key and completes multi-card purchase
    await page.getByTestId('confirm-purchase-btn').click();
    await page.getByTestId('purchase-success-card').waitFor({ state: 'visible' });

    assert.equal(purchaseKeys.length, 2, 'Expected initial attempt + 1 safe retry');
    assert.equal(
      purchaseKeys[0],
      purchaseKeys[1],
      'Retry after network interruption must reuse exact idempotency_key',
    );

    // 6. Verify 2 allocated cards are masked by default and reveal on explicit click
    const username0 = await page.getByTestId('allocated-card-username-800').textContent();
    assert.ok(!username0?.includes('WR-E2E-001'), 'Card code must be masked by default');
    await page.getByTestId('reveal-card-800').click();
    const revealed0 = await page.getByTestId('allocated-card-username-800').textContent();
    assert.ok(revealed0?.includes('WR-E2E-001'), 'Card code must reveal on explicit user action');

    // 7. Verify zero card credentials leaked to browser console
    assert.ok(
      !consoleLogs.some((line) => line.includes('WR-E2E-001') || line.includes('WR-E2E-002')),
      'Card credentials must never appear in console logs',
    );

    console.log('E2E_STAGE07_ALL_PASSED');
  } finally {
    await browser.close();
  }
}

run().catch((err) => {
  console.error(err);
  process.exit(1);
});
