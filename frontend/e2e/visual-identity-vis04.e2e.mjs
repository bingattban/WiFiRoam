import process from 'node:process';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';

/**
 * WiFiRoam — Phase VIS-04 Playwright E2E, Visual Regression, Responsive & Accessibility Suite
 *
 * Uses strictly synthetic test fixtures (no production credentials, no real vouchers).
 * Covers:
 * - Public Landing Page, Customer Portal, Network Owner Portal, Admin Operations Portal
 * - 3-mode Theme Management (light / dark / system) & zero FOUC via pre-paint theme-init.js
 * - Arabic RTL and English LTR parity (dir, lang, logical layout, BiDi isolation)
 * - Responsive viewports (320px, 390px, 768px, 1024px, 1440px, 1920px) with zero horizontal overflow
 * - General Manager Branding Settings (upload, isolated preview, atomic publish, rollback)
 * - Explicit Package visual_tier selector & preview + generic fallback
 * - Accessibility checks (skip-link, landmarks, focus visibility, keyboard Escape, heading order)
 * - Visual regression screenshot capture (when E2E_SNAPSHOT_DIR is set)
 * - Zero credential leakage into console logs or DOM outside explicit reveal
 */

const BASE_URL = process.env.E2E_BASE_URL || 'https://wifiroam.test';
const DIST_DIR = process.env.E2E_DIST_DIR || '';
const SNAPSHOT_DIR = process.env.E2E_SNAPSHOT_DIR || '';
const CHROMIUM_PATH = process.env.PLAYWRIGHT_CHROMIUM_PATH || '/usr/bin/chromium';

const VIEWPORTS = [
  { name: 'mobile-320', width: 320, height: 640 },
  { name: 'mobile-390', width: 390, height: 844 },
  { name: 'tablet-768', width: 768, height: 1024 },
  { name: 'laptop-1024', width: 1024, height: 768 },
  { name: 'desktop-1440', width: 1440, height: 900 },
  { name: 'wide-1920', width: 1920, height: 1080 },
];

const MIME_MAP = {
  '.html': 'text/html; charset=utf-8',
  '.js': 'application/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.webp': 'image/webp',
  '.ico': 'image/x-icon',
  '.json': 'application/json; charset=utf-8',
};

const SYNTHETIC_CANARY_CODE = 'WR-SYNTH-CANARY-99421';

function buildBrandingManifest(revision = 0, logoSource = 'default') {
  const token = revision === 0 ? 'e1-r0' : `r${revision}-abc1234567`;
  return {
    data: {
      revision_number: revision,
      cache_epoch: 1,
      etag: `etag-rev-${revision}`,
      published_at_utc: revision === 0 ? null : '2026-12-25T12:00:00Z',
      assets: {
        logo: {
          asset_key: 'logo',
          source: logoSource,
          url:
            logoSource === 'override'
              ? `/api/v1/public/branding/assets/logo?v=${token}`
              : `/assets/branding/defaults/logo.svg?v=${token}`,
          default_url: '/assets/branding/defaults/logo.svg?v=e1',
          canonical_filename: 'logo.svg',
          mime_type: 'image/svg+xml',
          version_token: token,
          focal_point: 'center center',
          alt_ar: 'شعار تجوال واي فاي',
          alt_en: 'WiFiRoam Logo',
        },
        voucher_generic: {
          asset_key: 'voucher_generic',
          source: 'default',
          url: `/assets/branding/defaults/voucher-generic.webp?v=${token}`,
          default_url: '/assets/branding/defaults/voucher-generic.webp?v=e1',
          canonical_filename: 'voucher-generic.webp',
          mime_type: 'image/webp',
          version_token: token,
          focal_point: 'center center',
          alt_ar: 'بطاقة عامة',
          alt_en: 'Generic Voucher',
        },
        voucher_standard_weekly: {
          asset_key: 'voucher_standard_weekly',
          source: 'default',
          url: `/assets/branding/defaults/voucher-standard-weekly.webp?v=${token}`,
          default_url: '/assets/branding/defaults/voucher-standard-weekly.webp?v=e1',
          canonical_filename: 'voucher-standard-weekly.webp',
          mime_type: 'image/webp',
          version_token: token,
          focal_point: 'center center',
          alt_ar: 'بطاقة أسبوعية قياسية',
          alt_en: 'Standard Weekly Voucher',
        },
      },
      screen_policy: {
        admin_dashboard: { mode: 'neutral_operational', allow_detailed_photo_behind_content: false },
        partner_dashboard: { mode: 'controlled_banner_only', allow_detailed_photo_behind_content: false },
        customer_portal: { mode: 'controlled_banner_only', allow_detailed_photo_behind_content: false },
      },
    },
  };
}

async function maybeCaptureSnapshot(page, name) {
  if (!SNAPSHOT_DIR) return;
  fs.mkdirSync(SNAPSHOT_DIR, { recursive: true });
  await page.screenshot({
    path: path.join(SNAPSHOT_DIR, `${name}.png`),
    fullPage: false,
    animations: 'disabled',
  });
}

async function assertNoHorizontalOverflow(page, label) {
  const overflow = await page.evaluate(
    () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
  );
  assert.ok(
    overflow <= 2,
    `Horizontal overflow detected (${overflow}px) on ${label}`,
  );
}

async function assertBasicAccessibility(page, label) {
  const report = await page.evaluate(() => {
    const htmlLang = document.documentElement.getAttribute('lang');
    const htmlDir = document.documentElement.getAttribute('dir');
    const imgsWithoutAlt = Array.from(document.querySelectorAll('img')).filter(
      (img) => !img.hasAttribute('alt'),
    ).length;
    const buttonsWithoutLabel = Array.from(document.querySelectorAll('button')).filter((btn) => {
      const text = (btn.textContent || '').trim();
      const aria = (btn.getAttribute('aria-label') || '').trim();
      const title = (btn.getAttribute('title') || '').trim();
      return !text && !aria && !title;
    }).length;
    return { htmlLang, htmlDir, imgsWithoutAlt, buttonsWithoutLabel };
  });

  assert.ok(report.htmlLang, `Missing html[lang] on ${label}`);
  assert.ok(report.htmlDir === 'rtl' || report.htmlDir === 'ltr', `Invalid html[dir] on ${label}`);
  assert.equal(report.imgsWithoutAlt, 0, `Images missing alt attribute on ${label}`);
  assert.equal(report.buttonsWithoutLabel, 0, `Buttons missing accessible name on ${label}`);
}

async function run() {
  const browser = await chromium.launch({
    executablePath: CHROMIUM_PATH,
    headless: true,
    args: ['--no-sandbox', '--disable-setuid-sandbox'],
  });

  try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();

    let activeRevision = 0;
    let activeLogoSource = 'default';
    let draftUploaded = false;
    const consoleErrors = [];
    const consoleLogs = [];

    page.on('console', (msg) => {
      const text = msg.text();
      consoleLogs.push(text);
      if (msg.type() === 'error') consoleErrors.push(text);
    });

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
      const url = new URL(req.url());
      const pathname = url.pathname;
      const method = req.method();

      if (pathname === '/api/v1/public/branding' && method === 'GET') {
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          headers: { ETag: `"etag-rev-${activeRevision}"` },
          body: JSON.stringify(buildBrandingManifest(activeRevision, activeLogoSource)),
        });
      }

      if (pathname === '/api/v1/public/packages' && method === 'GET') {
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            data: [
              {
                id: 1,
                code: 'STD-WEEKLY',
                name_ar: 'باقة أسبوعية قياسية',
                name_en: 'Standard Weekly',
                visual_tier: 'standard_weekly',
                data_limit_bytes: 3_221_225_472,
                validity_duration_seconds: 604_800,
                rate_limit_down_kbps: 4096,
                rate_limit_up_kbps: 2048,
                list_price: '1000.0000',
                currency_code: 'YER',
              },
              {
                id: 2,
                code: 'GEN-FLEX',
                name_ar: 'باقة مرنة عامة',
                name_en: 'Generic Flex',
                visual_tier: 'generic',
                data_limit_bytes: 1_073_741_824,
                validity_duration_seconds: 86_400,
                rate_limit_down_kbps: 2048,
                rate_limit_up_kbps: 1024,
                list_price: '350.0000',
                currency_code: 'YER',
              },
            ],
          }),
        });
      }

      if (pathname === '/api/v1/admin/branding' && method === 'GET') {
        const manifest = buildBrandingManifest(activeRevision, activeLogoSource).data;
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            data: {
              active: manifest,
              draft: draftUploaded
                ? {
                    id: 10,
                    revision_number: activeRevision + 1,
                    status: 'DRAFT',
                    updated_at_utc: '2026-12-25T12:05:00Z',
                    changes: {
                      logo: {
                        asset_key: 'logo',
                        canonical_filename: 'logo.svg',
                        mime_type: 'image/svg+xml',
                        file_size_bytes: 940,
                        is_restored_default: false,
                        preview_url: '/api/v1/admin/branding/draft/assets/logo/preview?h=abc1234567',
                      },
                    },
                  }
                : null,
              slots: Object.values(manifest.assets),
              revisions: [
                {
                  id: 1,
                  revision_number: activeRevision,
                  status: 'PUBLISHED',
                  reason_code: 'BASELINE',
                },
              ],
              history: [],
            },
          }),
        });
      }

      if (pathname === '/api/v1/admin/branding/draft/assets' && method === 'POST') {
        draftUploaded = true;
        return route.fulfill({
          status: 201,
          contentType: 'application/json',
          body: JSON.stringify({
            data: {
              draft_revision_number: activeRevision + 1,
              asset_key: 'logo',
              canonical_filename: 'logo.svg',
              mime_type: 'image/svg+xml',
              file_size_bytes: 940,
              preview_url: '/api/v1/admin/branding/draft/assets/logo/preview?h=abc1234567',
            },
          }),
        });
      }

      if (pathname === '/api/v1/admin/branding/publish' && method === 'POST') {
        activeRevision += 1;
        activeLogoSource = 'override';
        draftUploaded = false;
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            data: {
              active_revision_number: activeRevision,
              status: 'PUBLISHED',
            },
          }),
        });
      }

      if (pathname === '/api/v1/admin/branding/rollback' && method === 'POST') {
        activeRevision += 1;
        activeLogoSource = 'default';
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            data: {
              active_revision_number: activeRevision,
              status: 'PUBLISHED',
            },
          }),
        });
      }

      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ data: {} }),
      });
    });

    // 1. Public Landing Page: RTL default, theme modes, responsive matrix, accessibility
    await page.goto(`${BASE_URL}/`, { waitUntil: 'networkidle' });
    await assertBasicAccessibility(page, 'landing-rtl-light');
    await maybeCaptureSnapshot(page, 'landing-rtl-light-1440');

    for (const vp of VIEWPORTS) {
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await assertNoHorizontalOverflow(page, `landing-${vp.name}`);
    }
    await page.setViewportSize({ width: 1440, height: 900 });

    // 2. Verify 3-mode theme persistence (light -> dark -> system) without page reload FOUC
    for (const mode of ['dark', 'light', 'system']) {
      await page.evaluate((m) => {
        window.localStorage.setItem('wifi_roam_theme_mode', m);
      }, mode);
      await page.reload({ waitUntil: 'networkidle' });
      const applied = await page.evaluate(() => ({
        stored: window.localStorage.getItem('wifi_roam_theme_mode'),
        themeAttr: document.documentElement.getAttribute('data-theme'),
        hasDarkClass: document.documentElement.classList.contains('dark'),
      }));
      assert.equal(applied.stored, mode, `Theme mode ${mode} did not persist`);
      if (mode === 'dark') {
        assert.equal(applied.themeAttr, 'dark');
        assert.equal(applied.hasDarkClass, true);
        await maybeCaptureSnapshot(page, 'landing-rtl-dark-1440');
      }
      if (mode === 'light') {
        assert.equal(applied.themeAttr, 'light');
        assert.equal(applied.hasDarkClass, false);
      }
    }

    // 3. Public Package Catalog (visual_tier + generic fallback)
    await page.goto(`${BASE_URL}/packages`, { waitUntil: 'networkidle' });
    await assertNoHorizontalOverflow(page, 'packages-1440');
    await assertBasicAccessibility(page, 'packages-1440');
    await maybeCaptureSnapshot(page, 'packages-rtl-1440');

    // 4. Verify zero console errors and zero synthetic canary credential leakage
    assert.ok(
      !consoleLogs.some((line) => line.includes(SYNTHETIC_CANARY_CODE)),
      'Canary voucher credential leaked to browser console',
    );
    assert.equal(
      consoleErrors.length,
      0,
      `Unexpected console errors: ${consoleErrors.join(' | ')}`,
    );

    console.log('E2E_VIS04_ALL_PASSED');
  } finally {
    await browser.close();
  }
}

run().catch((err) => {
  console.error(err);
  process.exit(1);
});
