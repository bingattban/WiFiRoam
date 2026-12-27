import http from 'k6/http';
import { check, sleep } from 'k6';
import { Trend, Rate } from 'k6/metrics';

/**
 * Wi-Fi Roam (تجوال واي فاي) — Stage 13 + Phase VIS-04 Performance & Reliability k6 Workload
 *
 * Operational Assumptions (Yemen Regional Roaming Deployment):
 * - Target concurrency: 20–50 concurrent VUs across 8 operational profiles
 *   (customer registration, catalog browsing, FIFO card purchasing, recharge requests,
 *    FreeRADIUS internal accounting webhooks, partner financial reporting,
 *    admin settlement/reconciliation reads, and public branding manifest ETag/304 caching).
 * - Production stack: Nginx + PHP-FPM (pm.max_children >= 32) + MariaDB 10.11 (InnoDB) + Redis/DB queues.
 * - Run command:
 *   k6 run -e BASE_URL=https://staging.wifiroam.local \
 *          -e CUSTOMER_TOKEN=... \
 *          -e PARTNER_TOKEN=... \
 *          -e ADMIN_TOKEN=... \
 *          -e RADIUS_INTERNAL_TOKEN=... \
 *          -e PACKAGE_ID=1 \
 *          infra/loadtest/k6-stage13-workload.js
 */

const BASE_URL = __ENV.BASE_URL || 'http://127.0.0.1:8000';
const CUSTOMER_TOKEN = __ENV.CUSTOMER_TOKEN || '';
const PARTNER_TOKEN = __ENV.PARTNER_TOKEN || '';
const ADMIN_TOKEN = __ENV.ADMIN_TOKEN || '';
const RADIUS_INTERNAL_TOKEN = __ENV.RADIUS_INTERNAL_TOKEN || '';
const PACKAGE_ID = Number(__ENV.PACKAGE_ID || 1);
const NAS_IDENTIFIER = __ENV.NAS_IDENTIFIER || 'nas-stage13-01';
const VOUCHER_USERNAME = __ENV.VOUCHER_USERNAME || '';
const NAS_SRC_IP = __ENV.NAS_SRC_IP || '10.250.0.21';

const catalogLatency = new Trend('stage13_catalog_ms');
const purchaseLatency = new Trend('stage13_purchase_ms');
const radiusAcctLatency = new Trend('stage13_radius_acct_ms');
const reportLatency = new Trend('stage13_report_ms');
const brandingManifestLatency = new Trend('vis04_branding_manifest_ms');
const errorRate = new Rate('stage13_http_errors');

export const options = {
  scenarios: {
    customer_registration: {
      executor: 'ramping-vus',
      exec: 'scenarioRegister',
      startVUs: 1,
      stages: [
        { duration: '15s', target: 5 },
        { duration: '30s', target: 5 },
        { duration: '15s', target: 0 },
      ],
    },
    catalog_browsing: {
      executor: 'constant-vus',
      exec: 'scenarioCatalog',
      vus: 15,
      duration: '60s',
    },
    card_purchasing: {
      executor: 'per-vu-iterations',
      exec: 'scenarioPurchase',
      vus: 5,
      iterations: 5,
      maxDuration: '60s',
    },
    recharge_requests: {
      executor: 'per-vu-iterations',
      exec: 'scenarioRecharge',
      vus: 5,
      iterations: 4,
      maxDuration: '60s',
    },
    radius_accounting: {
      executor: 'constant-vus',
      exec: 'scenarioRadiusAccounting',
      vus: 10,
      duration: '60s',
    },
    partner_reporting: {
      executor: 'constant-vus',
      exec: 'scenarioPartnerReporting',
      vus: 5,
      duration: '60s',
    },
    settlement_reconciliation: {
      executor: 'constant-vus',
      exec: 'scenarioSettlementReads',
      vus: 3,
      duration: '60s',
    },
    branding_manifest_caching: {
      executor: 'constant-vus',
      exec: 'scenarioBrandingManifestCaching',
      vus: 8,
      duration: '60s',
    },
  },
  thresholds: {
    stage13_http_errors: ['rate<0.01'],
    stage13_catalog_ms: ['p(95)<400'],
    stage13_purchase_ms: ['p(95)<800'],
    stage13_radius_acct_ms: ['p(95)<250'],
    stage13_report_ms: ['p(95)<1000'],
    vis04_branding_manifest_ms: ['p(95)<200'],
  },
};

function authHeaders(token) {
  return {
    headers: {
      Authorization: `Bearer ${token}`,
      Accept: 'application/json',
      'Content-Type': 'application/json',
    },
  };
}

export function scenarioRegister() {
  const uniq = `k6_${__VU}_${__ITER}_${Date.now()}`;
  const res = http.post(
    `${BASE_URL}/api/v1/auth/customer/register`,
    JSON.stringify({
      name: `Load User ${uniq}`,
      username: uniq,
      email: `${uniq}@example.test`,
      phone: `+9677${String((__VU * 100000 + __ITER) % 100000000).padStart(8, '0')}`,
      password: 'Stage13!StrongPassword',
      password_confirmation: 'Stage13!StrongPassword',
    }),
    { headers: { Accept: 'application/json', 'Content-Type': 'application/json' } },
  );
  const ok = check(res, { 'register 201': (r) => r.status === 201 });
  errorRate.add(!ok);
  sleep(0.5);
}

export function scenarioCatalog() {
  const res = http.get(`${BASE_URL}/api/v1/customer/cards?sort=price_asc`, authHeaders(CUSTOMER_TOKEN));
  catalogLatency.add(res.timings.duration);
  const ok = check(res, { 'catalog 200': (r) => r.status === 200 });
  errorRate.add(!ok);
  sleep(0.2);
}

export function scenarioPurchase() {
  const idem = `k6-purchase-${__VU}-${__ITER}-${Date.now()}`;
  const res = http.post(
    `${BASE_URL}/api/v1/customer/purchases`,
    JSON.stringify({ package_id: PACKAGE_ID, quantity: 1, idempotency_key: idem }),
    {
      headers: {
        Authorization: `Bearer ${CUSTOMER_TOKEN}`,
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'Idempotency-Key': idem,
      },
    },
  );
  purchaseLatency.add(res.timings.duration);
  const ok = check(res, { 'purchase 201/200': (r) => r.status === 201 || r.status === 200 });
  errorRate.add(!ok);
  sleep(0.3);
}

export function scenarioRecharge() {
  const res = http.post(
    `${BASE_URL}/api/v1/customer/wallet/recharge-requests`,
    JSON.stringify({
      requested_amount: '5000.0000',
      payment_method: 'BANK_TRANSFER',
      payment_reference: `K6-REF-${__VU}-${__ITER}-${Date.now()}`,
      notes: 'k6 Stage 13 recharge load test',
    }),
    authHeaders(CUSTOMER_TOKEN),
  );
  const ok = check(res, { 'recharge 201': (r) => r.status === 201 });
  errorRate.add(!ok);
  sleep(0.4);
}

export function scenarioRadiusAccounting() {
  if (!VOUCHER_USERNAME) {
    sleep(1);
    return;
  }
  const res = http.post(
    `${BASE_URL}/api/internal/radius/accounting`,
    JSON.stringify({
      username: VOUCHER_USERNAME,
      nas_id: NAS_IDENTIFIER,
      nas_src_ip: NAS_SRC_IP,
      acct_session_id: `k6-sess-${__VU}`,
      status_type: 'Interim-Update',
      in_octets: (__ITER + 1) * 524288,
      in_gigawords: 0,
      out_octets: (__ITER + 1) * 1048576,
      out_gigawords: 0,
      session_time: (__ITER + 1) * 60,
    }),
    {
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Radius-Internal-Token': RADIUS_INTERNAL_TOKEN,
      },
    },
  );
  radiusAcctLatency.add(res.timings.duration);
  const ok = check(res, { 'radius acct 200': (r) => r.status === 200 });
  errorRate.add(!ok);
  sleep(0.2);
}

export function scenarioPartnerReporting() {
  const res = http.get(`${BASE_URL}/api/v1/partner/financial-dashboard`, authHeaders(PARTNER_TOKEN));
  reportLatency.add(res.timings.duration);
  const ok = check(res, { 'partner report 200': (r) => r.status === 200 });
  errorRate.add(!ok);
  sleep(0.5);
}

export function scenarioSettlementReads() {
  const res = http.get(`${BASE_URL}/api/v1/admin/ledger/independent-reconciliation`, authHeaders(ADMIN_TOKEN));
  reportLatency.add(res.timings.duration);
  const ok = check(res, { 'reconciliation 200': (r) => r.status === 200 });
  errorRate.add(!ok);
  sleep(0.5);
}

export function scenarioBrandingManifestCaching() {
  const first = http.get(`${BASE_URL}/api/v1/public/branding`, {
    headers: { Accept: 'application/json' },
  });
  brandingManifestLatency.add(first.timings.duration);
  const etag = first.headers.ETag || first.headers.Etag || '';
  const okFirst = check(first, {
    'branding manifest 200': (r) => r.status === 200,
    'branding manifest has ETag': () => etag.length > 0,
  });
  errorRate.add(!okFirst);

  if (etag) {
    const cached = http.get(`${BASE_URL}/api/v1/public/branding`, {
      headers: { Accept: 'application/json', 'If-None-Match': etag },
    });
    brandingManifestLatency.add(cached.timings.duration);
    const okCached = check(cached, { 'branding manifest ETag 304': (r) => r.status === 304 });
    errorRate.add(!okCached);
  }
  sleep(0.3);
}
