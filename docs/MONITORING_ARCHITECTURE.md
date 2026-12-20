# Wi-Fi Roam | تجوال واي فاي — Monitoring, Logging & Health Architecture (Phase 24 Part 01)

**Roadmap Coverage**: Steps `24.1`, `24.2`, `24.3`, `24.4` (`A38`, `A39`, `A46`)

---

## 1. Service Health Checks & Dependency Map (`24.1`)

| Endpoint | Auth | Purpose | Secrets Exposed |
| :--- | :--- | :--- | :--- |
| `GET /api/v1/health/live` | Public | Process liveness (`200 alive`, no DB dependency) | None |
| `GET /api/v1/health` & `GET /api/v1/health/ready` | Public | Readiness: MariaDB `SELECT 1` + writable storage (`200 ok` / `503 degraded`) | None |
| `GET /api/v1/admin/monitoring/health` | `auth:sanctum` (`super_admin`, `network_ops`) | Deep multi-service diagnostics (MariaDB, Laravel App, Queue Workers, FreeRADIUS boundary, optional Valkey, Nginx/PHP-FPM SAPI) | None |

- **Honest State Reporting**: Every component reports `healthy`, `degraded`, `unhealthy`, `disabled`, or `unknown` with `observed_at_utc` and `source`. Running outside PHP-FPM or without RADIUS traffic reports `unknown` rather than hard-coded `healthy`.

---

## 2. Structured Log Management & Audit Separation (`24.2` / `A38`)

- **Structured JSON Tap** (`App\Modules\Core\Logging\StructuredJsonLogTap`):
  - Enforces newline-delimited JSON via Monolog `JsonFormatter`.
  - Automatically applies `SecretRedactor::redact()` to strip passwords, tokens, voucher codes, PINs, passphrases, `radius_secret`, `mfa_secret`, and internal header tokens.
  - Injects `correlation_id`, sanitized `nas_id`, and `service: wifi-roam`.
- **Dedicated Channels** (`backend/config/logging.php` + `infra/logrotate/wifi-roam.conf`):
  - `structured_app`: 30-day daily operational rotation.
  - `radius`: 90-day daily protocol/gateway operational rotation.
  - `security_audit`: 365-day daily security event mirror.
- **Authoritative Audit Boundary**: Financial ledgers (`journal_entries`), usage accounting (`accepted_usage_records`), monthly archives (`statement_archives`), and `audit_logs` are stored permanently in MariaDB and are **never** pruned by `logrotate`.

---

## 3. Operations Metrics & Live Alerts (`24.3` / `A39`)

- `GET /api/v1/admin/monitoring/metrics` (JSON, `super_admin` / `network_ops` / `finance_ops`)
- `GET /api/v1/admin/monitoring/metrics/prometheus` (Prometheus `0.0.4`, Sanctum admin OR `X-Metrics-Scrape-Token` constant-time `hash_equals`)
- **Measured Live Indicators**: Router connectivity, 60-minute authorization results, accounting observations & open billing anomaly holds, active/`UNCERTAIN`/stale sessions, MariaDB latency, queue depth & `failed_jobs`, PHP memory & disk usage, and encrypted backup manifest verification (`unknown` when unverified).

---

## 4. Justified Monitoring Tool Selection (`24.4` / `A46`)

| Tool | Decision | Justification & Resource Budget |
| :--- | :--- | :--- |
| **Uptime Kuma** (`1.23.16-alpine`) | **SELECTED** (`127.0.0.1:3001`, `192 MB` cap) | Lightweight external availability & Telegram/email alerting on `/api/v1/health/ready` without burdening RADIUS/DB. |
| **Prometheus** (`v2.55.1`) | **SELECTED** (`127.0.0.1:9090`, `256 MB` cap, `15d` / `1 GB` retention, `30s` scrape) | Low-overhead time-series collection from `/api/v1/admin/monitoring/metrics/prometheus` over loopback. |
| **Grafana** | **DEFERRED (Optional)** | Not required on initial single-node 2–4 GB VPS; Admin Portal + Uptime Kuma + Prometheus UI cover operational visibility without extra 300–500 MB RAM overhead. |
| **Laravel Horizon** | **NOT INSTALLED** | Authoritative default queue driver is MariaDB `database` queue; Valkey is optional. Horizon is only justified if high-throughput Valkey queues are enabled later. |
