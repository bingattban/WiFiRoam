import http from 'k6/http';
import { check, sleep } from 'k6';
import { Trend, Rate, Counter } from 'k6/metrics';
import exec from 'k6/execution';

/**
 * Wi-Fi Roam (تجوال واي فاي) — Stage 13 + Phase VIS-04 Performance & Reliability k6 Workload
 *
 * Operational Assumptions (Yemen Regional Roaming Deployment):
 * - Target concurrency: 20–50 concurrent VUs across 8 operational profiles
 *   (customer registration, catalog browsing, FIFO card purchasing, recharge requests,
 *    FreeRADIUS internal accounting webhooks, partner financial reporting,
 *    admin settlement/reconciliation reads, and public branding manifest ETag/304 caching).
 * - Isolated staging: Nginx + PHP-FPM + MariaDB 10.11 (InnoDB) + database queues.
 * - The 60s workload is a bounded mixed baseline, NOT sustained spike/soak qualification.
 * - Run on the approved staging host; the internal RADIUS REST bridge stays on loopback.
 * - Run command:
 *   k6 run -e WIFI_ROAM_LOADTEST_STAGING=1 -e BASE_URL=https://staging.wifiroam.local \
 *          -e RADIUS_BASE_URL=http://127.0.0.1:8080 \
 *          -e CUSTOMER_TOKEN=... \
 *          -e PARTNER_TOKEN=... \
 *          -e ADMIN_TOKEN=... \
 *          -e RADIUS_INTERNAL_TOKEN=... \
 *          -e NAS_IDENTIFIER=... -e NAS_SRC_IP=... \
 *          -e RADIUS_VOUCHER_FIXTURES_JSON='[{"username":"unique-voucher-1","password":"..."},...]' \
 *          -e PACKAGE_ID=1 \
 *          infra/loadtest/k6-stage13-workload.js
 */

const BASE_URL = (__ENV.BASE_URL || '').replace(/\/+$/, '');
const RADIUS_BASE_URL = (__ENV.RADIUS_BASE_URL || '').replace(/\/+$/, '');
const CUSTOMER_TOKEN = __ENV.CUSTOMER_TOKEN || '';
const PARTNER_TOKEN = __ENV.PARTNER_TOKEN || '';
const ADMIN_TOKEN = __ENV.ADMIN_TOKEN || '';
const RADIUS_INTERNAL_TOKEN = __ENV.RADIUS_INTERNAL_TOKEN || '';
const PACKAGE_ID = Number(__ENV.PACKAGE_ID || 0);
const NAS_IDENTIFIER = __ENV.NAS_IDENTIFIER || '';
const NAS_SRC_IP = __ENV.NAS_SRC_IP || '';
const RADIUS_VUS = 10;
const REGISTER_ITERATIONS = 3;
const INTERIMS_PER_SESSION = 20;
const BYTES_PER_INTERIM = 1536;

const catalogLatency = new Trend('stage13_catalog_ms');
const purchaseLatency = new Trend('stage13_purchase_ms');
const radiusAcctLatency = new Trend('stage13_radius_acct_ms');
const reportLatency = new Trend('stage13_report_ms');
const brandingManifestLatency = new Trend('vis04_branding_manifest_ms');
const errorRate = new Rate('stage13_http_errors');
const registrationsCompleted = new Counter('stage13_registrations_completed');
const radiusCompleted = new Counter('stage13_radius_sessions_completed');
const radiusAcceptedUpdates = new Counter('stage13_radius_usage_updates');
const radiusDedupChecks = new Counter('stage13_radius_dedup_checks');

export const options = {
  // A redirect must never forward a staging bearer or internal gateway token.
  maxRedirects: 0,
  scenarios: {
    customer_registration: {
      // Public registration is deliberately limited to 5/minute with a 3-request
      // burst. Measure three real registrations rather than bypassing security.
      executor: 'shared-iterations',
      exec: 'scenarioRegister',
      vus: 1,
      iterations: REGISTER_ITERATIONS,
      maxDuration: '60s',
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
      executor: 'per-vu-iterations',
      exec: 'scenarioRadiusAccounting',
      vus: RADIUS_VUS,
      iterations: 1,
      maxDuration: '60s',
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
    stage13_registrations_completed: [`count>=${REGISTER_ITERATIONS}`],
    stage13_catalog_ms: ['p(95)<400'],
    stage13_purchase_ms: ['p(95)<800'],
    stage13_radius_acct_ms: ['p(95)<250'],
    stage13_radius_sessions_completed: [`count>=${RADIUS_VUS}`],
    stage13_radius_usage_updates: [`count>=${RADIUS_VUS * INTERIMS_PER_SESSION}`],
    stage13_radius_dedup_checks: [`count>=${RADIUS_VUS}`],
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
  if (ok) registrationsCompleted.add(1);
  sleep(0.5);
}

export function scenarioCatalog() {
  const res = http.get(`${BASE_URL}/api/v1/customer/cards?sort=price_asc`, authHeaders(CUSTOMER_TOKEN));
  catalogLatency.add(res.timings.duration);
  const ok = check(res, { 'catalog 200': (r) => r.status === 200 });
  errorRate.add(!ok);
  sleep(1.5);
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
  sleep(2);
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
  sleep(2);
}

// Run only against an explicitly approved disposable staging dataset. These requests
// create accounts, debit staging wallets and consume real fixture quota.
export function setup() {
  if (__ENV.WIFI_ROAM_LOADTEST_STAGING !== '1' || !BASE_URL || !CUSTOMER_TOKEN ||
      !PARTNER_TOKEN || !ADMIN_TOKEN || !RADIUS_INTERNAL_TOKEN || !NAS_IDENTIFIER || !NAS_SRC_IP ||
      !Number.isSafeInteger(PACKAGE_ID) || PACKAGE_ID <= 0) {
    throw new Error('Explicit staging opt-in, URL, all tokens, package and registered NAS identity/source are required.');
  }
  // The HTTPS public proxy must deny /api/internal/. Only a separately
  // supplied loopback bridge on the approved staging host may receive the token.
  if (!/^http:\/\/127\.0\.0\.1:[1-9][0-9]{0,4}$/.test(RADIUS_BASE_URL) ||
      RADIUS_BASE_URL === BASE_URL ||
      Number(RADIUS_BASE_URL.split(':').pop()) > 65535) {
    throw new Error('RADIUS_BASE_URL must be a separate loopback HTTP origin on the approved staging host.');
  }
  if (!/^https:\/\/[A-Za-z0-9.-]+(?::[0-9]+)?$/.test(BASE_URL)) {
    throw new Error('BASE_URL must be the approved HTTPS staging origin with no path or credentials.');
  }
  let vouchers;
  try {
    vouchers = JSON.parse(__ENV.RADIUS_VOUCHER_FIXTURES_JSON || '[]');
  } catch (_) {
    throw new Error('RADIUS fixtures must be a JSON array.');
  }
  if (!Array.isArray(vouchers) || vouchers.length !== RADIUS_VUS ||
      vouchers.some(v => !v || typeof v.username !== 'string' || !v.username || typeof v.password !== 'string') ||
      new Set(vouchers.map(v => v.username)).size !== RADIUS_VUS) {
    throw new Error('Provide exactly ten different eligible staging vouchers, one per radius VU.');
  }
  return { vouchers };
}

function radiusHeaders() {
  return {
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-Radius-Internal-Token': RADIUS_INTERNAL_TOKEN,
    },
  };
}

function radiusAccounting(payload, expectedDelta, duplicate = false) {
  const res = http.post(`${RADIUS_BASE_URL}/api/internal/radius/accounting`, JSON.stringify(payload), radiusHeaders());
  radiusAcctLatency.add(res.timings.duration);
  let data;
  try {
    data = res.json();
  } catch (_) {
    data = {};
  }
  const ok = check(res, {
    'radius accepted, exact delta and receipt': r => r.status === 200 && data.accepted === true &&
      data.deduplicated === duplicate && data.delta_bytes === expectedDelta && !data.anomaly_flag &&
      typeof data.receipt_uuid === 'string' && data.receipt_uuid.length > 0 &&
      data.processing_status === (duplicate ? 'DEDUPLICATED' : 'ACCEPTED'),
  });
  errorRate.add(!ok);
  return { ok, receipt: data.receipt_uuid };
}

export function scenarioRadiusAccounting(fixtures) {
  const voucher = fixtures.vouchers[exec.scenario.iterationInTest];
  if (!voucher) {
    exec.test.abort('Radius scenario lacks a distinct fixture.');
  }
  const acctSessionId = `k6-sess-${__VU}-${Date.now()}`;
  const auth = http.post(`${RADIUS_BASE_URL}/api/internal/radius/authorize`, JSON.stringify({
    username: voucher.username,
    password: voucher.password,
    nas_id: NAS_IDENTIFIER,
    nas_src_ip: NAS_SRC_IP,
    acct_session_id: acctSessionId,
  }), radiusHeaders());
  let classToken;
  try {
    classToken = auth.json()['reply:Class'];
  } catch (_) {
    classToken = null;
  }
  const grant = check(auth, {
    'radius authorize grant with Class': r => r.status === 200 && typeof classToken === 'string' && classToken.length > 0,
  });
  errorRate.add(!grant);
  if (!grant) return;

  const base = {
    username: voucher.username,
    nas_id: NAS_IDENTIFIER,
    nas_src_ip: NAS_SRC_IP,
    acct_session_id: acctSessionId,
    class_token: classToken,
    in_gigawords: 0,
    out_gigawords: 0,
  };
  let allOk = radiusAccounting({ ...base, status_type: 'Start', in_octets: 0, out_octets: 0, session_time: 0 }, 0).ok;
  for (let i = 1; i <= INTERIMS_PER_SESSION; i++) {
    const event = { ...base, status_type: 'Interim-Update', in_octets: i * 512, out_octets: i * 1024, session_time: i };
    const update = radiusAccounting(event, BYTES_PER_INTERIM);
    if (update.ok) radiusAcceptedUpdates.add(1);
    allOk = update.ok && allOk;
    if (i === 1) {
      const replay = radiusAccounting(event, 0, true);
      const sameReceipt = check(replay, { 'radius duplicate same receipt': r => r.ok && r.receipt === update.receipt });
      errorRate.add(!sameReceipt);
      if (sameReceipt) radiusDedupChecks.add(1);
      allOk = sameReceipt && allOk;
    }
    sleep(0.2);
  }
  const stop = radiusAccounting({
    ...base, status_type: 'Stop', terminate_cause: 'User-Request',
    in_octets: INTERIMS_PER_SESSION * 512, out_octets: INTERIMS_PER_SESSION * 1024,
    session_time: INTERIMS_PER_SESSION,
  }, 0);
  if (stop.ok && allOk) radiusCompleted.add(1);
}

export function scenarioPartnerReporting() {
  const res = http.get(`${BASE_URL}/api/v1/partner/financial-dashboard`, authHeaders(PARTNER_TOKEN));
  reportLatency.add(res.timings.duration);
  const ok = check(res, { 'partner report 200': (r) => r.status === 200 });
  errorRate.add(!ok);
  sleep(2);
}

export function scenarioSettlementReads() {
  const res = http.get(`${BASE_URL}/api/v1/admin/ledger/independent-reconciliation`, authHeaders(ADMIN_TOKEN));
  reportLatency.add(res.timings.duration);
  const ok = check(res, { 'reconciliation 200': (r) => r.status === 200 });
  errorRate.add(!ok);
  sleep(3);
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
  sleep(2);
}
