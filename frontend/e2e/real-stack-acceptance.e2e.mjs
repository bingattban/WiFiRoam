import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import { createHmac } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import process from 'node:process';
import { chromium } from 'playwright-core';

/**
 * Step 023 — Real Browser + Live Nginx/Laravel/MariaDB 10.11.19 Acceptance Suite.
 *
 * Strictly zero API mocking: every request hits the live disposable stack at E2E_BASE_URL.
 * Drives live browser screens (Guest, Website, Auth, Customer, Partner, Admin) and verifies
 * resulting authoritative API/ledger state independently from UI toasts.
 * External boundaries (live SMTP, live ClamAV signatures, physical RouterOS lab) are reported
 * honestly as BLOCKED: this suite cannot qualify those external services.
 */

const BASE_URL = (process.env.E2E_BASE_URL || '').replace(/\/+$/, '');
const CHROMIUM_PATH = process.env.PLAYWRIGHT_CHROMIUM_PATH || undefined;
const ARTIFACTS_DIR = process.env.E2E_ARTIFACTS_DIR || '';

const GUEST_VOUCHER_CODE = process.env.E2E_GUEST_VOUCHER_CODE || '';
const CUSTOMER_EMAIL = process.env.E2E_CUSTOMER_EMAIL || '';
const CUSTOMER_PASSWORD = process.env.E2E_CUSTOMER_PASSWORD || '';
const PURCHASE_PACKAGE_ID = process.env.E2E_PURCHASE_PACKAGE_ID || '';
const PARTNER_EMAIL = process.env.E2E_PARTNER_EMAIL || '';
const PARTNER_PASSWORD = process.env.E2E_PARTNER_PASSWORD || '';
const ADMIN_EMAIL = process.env.E2E_ADMIN_EMAIL || '';
const ADMIN_PASSWORD = process.env.E2E_ADMIN_PASSWORD || '';
const ADMIN_TOTP_CODE = process.env.E2E_ADMIN_TOTP_CODE || '';
const ADMIN_TOTP_SECRET = process.env.E2E_ADMIN_TOTP_SECRET || '';

function sanitizeLog(text) {
  return String(text || '')
    .replace(/Bearer\s+[A-Za-z0-9._~+/-]+=*/gi, 'Bearer [REDACTED]')
    .replace(/(password|token|secret|totp_code|voucher_code|recovery_code)\s*([=:])\s*([^\s&;,"']+)/gi, '$1$2[REDACTED]');
}

function currentTotp(secret) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const char of secret.toUpperCase().replace(/=+$/, '')) {
    const index = alphabet.indexOf(char);
    assert.ok(index >= 0, 'Invalid synthetic TOTP secret');
    bits += index.toString(2).padStart(5, '0');
  }
  const key = Buffer.from((bits.match(/.{8}/g) || []).map((b) => parseInt(b, 2)));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const digest = createHmac('sha1', key).update(counter).digest();
  const offset = digest[digest.length - 1] & 15;
  return String((digest.readUInt32BE(offset) & 0x7fffffff) % 1000000).padStart(6, '0');
}

async function waitForHealth(baseUrl, timeoutMs = 30_000) {
  const deadline = Date.now() + timeoutMs;
  let lastError = 'unreachable';
  while (Date.now() < deadline) {
    try {
      const res = await fetch(`${baseUrl}/api/v1/health/ready`, {
        headers: { Accept: 'application/json' },
      });
      if (res.ok && (await res.json())?.data?.status === 'ok') {
        return;
      }
      lastError = `HTTP ${res.status}`;
    } catch (err) {
      lastError = err instanceof Error ? err.message : String(err);
    }
    await new Promise((resolve) => setTimeout(resolve, 500));
  }
  throw new Error(`Real stack health readiness failed (${baseUrl}/api/v1/health/ready): ${lastError}`);
}

async function apiJson(baseUrl, endpoint, { method = 'GET', token = '', body = undefined, headers: extraHeaders = {} } = {}) {
  const headers = {
    Accept: 'application/json',
    ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
    ...(token ? { Authorization: `Bearer ${token}` } : {}),
    ...extraHeaders,
  };
  const res = await fetch(`${baseUrl}${endpoint}`, {
    method,
    headers,
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });
  let payload = null;
  try {
    payload = await res.json();
  } catch {
    payload = null;
  }
  return { status: res.status, ok: res.ok, payload };
}

async function assertViewportRtlAndNoOverflow(page, expectedDir) {
  const metrics = await page.evaluate(() => ({
    dir: document.documentElement.dir,
    lang: document.documentElement.lang,
    scrollWidth: document.documentElement.scrollWidth,
    clientWidth: document.documentElement.clientWidth,
  }));
  assert.equal(metrics.dir, expectedDir, `Expected document dir=${expectedDir}, got ${metrics.dir}`);
  assert.ok(
    metrics.scrollWidth <= metrics.clientWidth + 2,
    `Horizontal overflow detected: scrollWidth=${metrics.scrollWidth} > clientWidth=${metrics.clientWidth}`,
  );
}

async function saveScreenshot(page, name) {
  if (!ARTIFACTS_DIR) return;
  fs.mkdirSync(ARTIFACTS_DIR, { recursive: true });
  await page.screenshot({ path: path.join(ARTIFACTS_DIR, `${name}.png`), fullPage: true });
}

async function openAuthenticatedPortalScreen(browser, baseUrl, routePath, credentials, screenshotName, summary) {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const page = await ctx.newPage();
  page.on('console', (msg) => {
    if (msg.type() === 'error') {
      summary.sanitized_console_errors.push(sanitizeLog(msg.text()));
    }
  });
  // Authenticate via the real portal-specific UI login form (sessionStore keeps bearer tokens strictly in memory).
  await page.goto(`${baseUrl}${routePath}`, { waitUntil: 'networkidle' });
  await page.fill('#portal-email', credentials.email);
  await page.fill('#portal-password', credentials.password);
  const code = credentials.totpSecret ? currentTotp(credentials.totpSecret) : credentials.totpCode;
  if (code) {
    const totpInput = page.locator('input[name="totp_code"], input[inputmode="numeric"]');
    if (await totpInput.count()) {
      await totpInput.first().fill(code);
    }
  }
  const [login] = await Promise.all([
    page.waitForResponse((res) => res.url().includes('/api/v1/auth/login') && res.status() === 200),
    page.locator('[data-testid="portal-sign-in"] button[type="submit"]').click(),
  ]);
  const response = await login.json();
  const token = response?.data?.token || '';
  assert.ok(token.length > 10, 'Browser login must return a bearer token');
  await page.locator('[data-testid="portal-sign-in"]').waitFor({ state: 'detached' });
  await page.getByRole('button', { name: /تسجيل الخروج|Sign out/ }).waitFor();
  const target = routePath.startsWith('/admin') ? 'admin-main-content' : routePath === '/customer' ? 'customer-portal' : 'partner-sync-btn';
  await page.getByTestId(target).waitFor();
  await page.waitForSelector('main');
  assert.ok(new URL(page.url()).pathname.startsWith(routePath.split('/').slice(0, 2).join('/')), 'Authenticated portal route mismatch');
  await assertViewportRtlAndNoOverflow(page, 'rtl');
  await saveScreenshot(page, screenshotName);
  await ctx.close();
  return token;
}

async function run() {
  if (!BASE_URL) {
    throw new Error('E2E_BASE_URL is required for real-stack browser acceptance (no mocked fallback allowed).');
  }

  await waitForHealth(BASE_URL);

  const summary = {
    base_url: BASE_URL,
    checks: {},
    // External qualification requires separately recorded live proof, never an env flag.
    external_boundaries: {
      smtp_live: 'BLOCKED',
      clamav_live: 'BLOCKED',
      hardware_router_live: 'BLOCKED',
    },
    sanitized_console_errors: [],
  };

  const browser = await chromium.launch({
    executablePath: CHROMIUM_PATH,
    headless: true,
    args: ['--no-sandbox', '--disable-setuid-sandbox'],
  });

  try {
    // 1. Public, Guest & Auth RTL/LTR + Mobile/Desktop + /agent redirect + anonymous voucher check
    const guestCtx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
    const page = await guestCtx.newPage();
    page.on('console', (msg) => {
      if (msg.type() === 'error') {
        summary.sanitized_console_errors.push(sanitizeLog(msg.text()));
      }
    });

    await page.goto(`${BASE_URL}/guest`, { waitUntil: 'networkidle' });
    await page.waitForSelector('main');
    await assertViewportRtlAndNoOverflow(page, 'rtl');

    // Verify /auth renders cleanly in RTL
    await page.goto(`${BASE_URL}/customer`, { waitUntil: 'networkidle' });
    await page.locator('[data-testid="portal-sign-in"]').waitFor();
    await page.waitForSelector('main');
    await assertViewportRtlAndNoOverflow(page, 'rtl');

    // Verify /agent remains disabled and redirects to /guest
    await page.goto(`${BASE_URL}/agent`, { waitUntil: 'networkidle' });
    assert.ok(new URL(page.url()).pathname.endsWith('/guest'), 'Disabled /agent route must redirect to /guest');

    // Mobile viewport RTL check
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(`${BASE_URL}/website`, { waitUntil: 'networkidle' });
    await page.waitForSelector('main');
    await assertViewportRtlAndNoOverflow(page, 'rtl');
    await saveScreenshot(page, '01-website-mobile-rtl');
    summary.checks.public_guest_auth_rtl_mobile_desktop = 'PASS';

    if (GUEST_VOUCHER_CODE) {
      const voucherStatus = await apiJson(BASE_URL, '/api/v1/public/vouchers/status', {
        method: 'POST',
        body: { voucher_code: GUEST_VOUCHER_CODE },
      });
      assert.equal(voucherStatus.status, 200, 'Guest voucher status lookup must work without personal account');
      assert.equal(voucherStatus.payload?.data?.found, true);
      assert.equal(voucherStatus.payload?.data?.account_required, false);
      summary.checks.guest_voucher_status_without_account = 'PASS';
    } else {
      summary.checks.guest_voucher_status_without_account = 'SKIPPED_NO_FICTIONAL_VOUCHER_CODE';
    }
    await guestCtx.close();

    // 2. Customer real login, browser portal render, wallet/purchases, optional idempotent purchase, cross-role denial & logout
    if (CUSTOMER_EMAIL && CUSTOMER_PASSWORD) {
      const custToken = await openAuthenticatedPortalScreen(browser, BASE_URL, '/customer', { email: CUSTOMER_EMAIL, password: CUSTOMER_PASSWORD }, '02-customer-portal-rtl', summary);

      const walletBefore = await apiJson(BASE_URL, '/api/v1/customer/wallet', { token: custToken });
      assert.equal(walletBefore.status, 200, 'Customer authoritative wallet read must succeed');

      const purchasesList = await apiJson(BASE_URL, '/api/v1/customer/purchases', { token: custToken });
      assert.equal(purchasesList.status, 200, 'Customer authoritative purchase history read must succeed');

      // Optional live idempotent card purchase verification (no double debit on replay)
      if (PURCHASE_PACKAGE_ID) {
        const idemKey = `e2e-real-purchase-${Date.now()}`;
        const firstPurchase = await apiJson(BASE_URL, '/api/v1/customer/purchases', {
          method: 'POST',
          token: custToken,
          headers: { 'Idempotency-Key': idemKey },
          body: { package_id: Number(PURCHASE_PACKAGE_ID), idempotency_key: idemKey, quantity: 1 },
        });
        assert.ok(firstPurchase.status === 200 || firstPurchase.status === 201, `Customer card purchase failed with HTTP ${firstPurchase.status}`);
        const replayPurchase = await apiJson(BASE_URL, '/api/v1/customer/purchases', {
          method: 'POST',
          token: custToken,
          headers: { 'Idempotency-Key': idemKey },
          body: { package_id: Number(PURCHASE_PACKAGE_ID), idempotency_key: idemKey, quantity: 1 },
        });
        assert.equal(firstPurchase.status, 201, 'Initial order must be created');
        assert.equal(replayPurchase.status, 200, 'Replay must return existing order');
        assert.equal(replayPurchase.payload?.data?.idempotent_replay, true);
        assert.equal(replayPurchase.payload?.data?.order?.id, firstPurchase.payload?.data?.order?.id);
        const walletAfter = await apiJson(BASE_URL, '/api/v1/customer/wallet', { token: custToken });
        assert.equal(walletAfter.status, 200);
        assert.equal(walletAfter.payload?.data?.wallet?.balance, firstPurchase.payload?.data?.wallet?.balance_after);
        const scaled = (value) => BigInt(String(value).replace('.', ''));
        assert.equal(scaled(walletBefore.payload?.data?.wallet?.balance) - scaled(walletAfter.payload?.data?.wallet?.balance),
          scaled(firstPurchase.payload?.data?.order?.total_price_amount), 'Wallet must be charged exactly once');
        summary.checks.customer_idempotent_card_purchase = 'PASS';
      } else {
        summary.checks.customer_idempotent_card_purchase = 'SKIPPED_NO_PACKAGE_VERSION_ID';
      }

      // Negative cross-role probes (customer -> admin & partner)
      const custAdminProbe = await apiJson(BASE_URL, '/api/v1/admin/users', { token: custToken });
      assert.equal(custAdminProbe.status, 403, 'Customer must be denied /api/v1/admin/users');
      const custPartnerProbe = await apiJson(BASE_URL, '/api/v1/partner/networks', { token: custToken });
      assert.equal(custPartnerProbe.status, 403, 'Customer must be denied /api/v1/partner/networks');

      // Logout + stale token check
      const logoutRes = await apiJson(BASE_URL, '/api/v1/auth/logout', { method: 'POST', token: custToken });
      assert.ok(logoutRes.status === 200 || logoutRes.status === 204, 'Customer logout must succeed');
      const staleRes = await apiJson(BASE_URL, '/api/v1/customer/wallet', { token: custToken });
      assert.equal(staleRes.status, 401, 'Revoked customer token must return 401');

      summary.checks.customer_wallet_isolation_and_logout = 'PASS';
    } else {
      summary.checks.customer_wallet_isolation_and_logout = 'SKIPPED_NO_FICTIONAL_SEED_CREDS';
    }

    // 3. Partner real login, browser portal render, read-only scope & negative cross-layer probes
    if (PARTNER_EMAIL && PARTNER_PASSWORD) {
      const partnerToken = await openAuthenticatedPortalScreen(browser, BASE_URL, '/partner', { email: PARTNER_EMAIL, password: PARTNER_PASSWORD }, '03-partner-portal-rtl', summary);

      const partnerDash = await apiJson(BASE_URL, '/api/v1/partner/networks', { token: partnerToken });
      assert.equal(partnerDash.status, 200, 'Partner authoritative dashboard read must succeed');

      const partnerWalletProbe = await apiJson(BASE_URL, '/api/v1/customer/wallet', { token: partnerToken });
      assert.equal(partnerWalletProbe.status, 403, 'Partner must be denied customer wallet');
      const partnerAdminProbe = await apiJson(BASE_URL, '/api/v1/admin/users', { token: partnerToken });
      assert.equal(partnerAdminProbe.status, 403, 'Partner must be denied admin endpoints');

      await apiJson(BASE_URL, '/api/v1/auth/logout', { method: 'POST', token: partnerToken });
      const partnerStale = await apiJson(BASE_URL, '/api/v1/partner/networks', { token: partnerToken });
      assert.equal(partnerStale.status, 401, 'Revoked partner token must return 401');
      summary.checks.partner_readonly_and_isolation = 'PASS';
    } else {
      summary.checks.partner_readonly_and_isolation = 'SKIPPED_NO_FICTIONAL_SEED_CREDS';
    }

    // 4. Admin login, browser portal render, authoritative reconciliation & honest unqualified hardware status
    if (ADMIN_EMAIL && ADMIN_PASSWORD) {
      const adminToken = await openAuthenticatedPortalScreen(browser, BASE_URL, '/admin/operations', { email: ADMIN_EMAIL, password: ADMIN_PASSWORD, totpCode: ADMIN_TOTP_CODE || '', totpSecret: ADMIN_TOTP_SECRET }, '04-admin-operations-rtl', summary);

      const lpOverview = await apiJson(BASE_URL, '/api/v1/admin/login-pages', { token: adminToken });
      assert.equal(lpOverview.status, 200, 'Admin login-pages overview must return 200');

      const recon = await apiJson(BASE_URL, '/api/v1/admin/ledger/independent-reconciliation', { token: adminToken });
      assert.equal(recon.status, 200, 'Admin independent financial reconciliation must return 200');
      const report = recon.payload?.data?.reconciliation;
      assert.equal(report?.status, 'RECONCILED', 'Authoritative reconciliation must reconcile the disposable fixture ledger');
      assert.equal(report?.discrepancy_count, 0, 'Authoritative reconciliation must have zero discrepancies');

      await apiJson(BASE_URL, '/api/v1/auth/logout', { method: 'POST', token: adminToken });
      const adminStale = await apiJson(BASE_URL, '/api/v1/admin/login-pages', { token: adminToken });
      assert.equal(adminStale.status, 401, 'Revoked admin token must return 401');
      summary.checks.admin_auth_reconciliation_and_honest_status = 'PASS';
    } else {
      summary.checks.admin_auth_reconciliation_and_honest_status = 'SKIPPED_NO_FICTIONAL_SEED_CREDS';
    }

    const roleCheckKeys = [
      'customer_wallet_isolation_and_logout',
      'partner_readonly_and_isolation',
      'admin_auth_reconciliation_and_honest_status',
    ];
    const executedRoleChecks = roleCheckKeys.filter((k) => summary.checks[k] === 'PASS').length;
    const skippedRoleChecks = roleCheckKeys.filter((k) => summary.checks[k] !== 'PASS');
    summary.executed_role_checks = executedRoleChecks;

    console.log(JSON.stringify(summary, null, 2));
    if (executedRoleChecks === 0) {
      throw new Error('REAL_STACK_BROWSER_E2E_FAILED: zero authenticated role checks executed; refusing false-green pass.');
    }
    if (process.env.E2E_STRICT_ROLES !== 'false' && (skippedRoleChecks.length > 0 || !GUEST_VOUCHER_CODE || !PURCHASE_PACKAGE_ID)) {
      throw new Error(`REAL_STACK_BROWSER_E2E_FAILED: required role checks skipped in strict mode: ${skippedRoleChecks.join(', ')}`);
    }
    console.log('REAL_STACK_BROWSER_E2E_PASS');
  } finally {
    await browser.close();
  }
}

run().catch((err) => {
  console.error(sanitizeLog(err instanceof Error ? err.stack || err.message : String(err)));
  process.exit(1);
});
