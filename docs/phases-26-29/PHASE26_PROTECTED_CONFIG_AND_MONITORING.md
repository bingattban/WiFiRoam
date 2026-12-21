# Phase 26 (Part 3): Protected Operational Configuration & Infrastructure Monitoring

> **Status**: `PREPARED_LOCALLY_GATED` — All production secret-injection rules, `v1.4` production backup/recovery requalification checklists, monitoring wiring, and connectivity measurement templates for Steps `26.7`–`26.8` are prepared locally. Live execution requires an owner-approved hardened VPS (`26.5`–`26.6`), owner-linked Google Drive OAuth 2.0 account, and authorized participating network probes. **No live secret, production backup run, or external monitoring measurement has been executed.**

---

## 1. Protected Operational Configuration & Production Backup Requalification (Step 26.7 — `OD-20261220 [B]`, `Q23`–`Q29`, `v1.4`)

### 1.1 Secrets, Permissions & Persistent Volumes
- **Zero Secrets in GitHub, Logs, or UI**: Never commit or upload actual `.env` / `backend/.env`, database passwords, RADIUS shared secrets, WireGuard/IPsec private keys, OAuth client secrets/tokens, or backup encryption keys.
- **Secure Secret Injection**: Populate production `.env` directly on the hardened VPS via an approved encrypted channel (SSH/SOPS/vault), enforce `chmod 0600` owned by the runtime service account, and validate with `infra/scripts/validate-env.sh`.
- **Persistent Data Locations**: Mount dedicated persistent volumes/directories on the NVMe host for MariaDB data, MariaDB `ROW` binary logs, encrypted local backup snapshots (`/var/backups/wifi-roam`, `chmod 0700`), and immutable router original HotSpot page baselines (`router_page_snapshots` — excluded from DB 20-snapshot rotation).
- **Independent Recovery Key Material (`OD-20261220 [B]`)**: Store `/etc/wifi-roam/backup.key` (`chmod 0400 root:root`) on the host for unattended `AES-256-CBC` encryption prior to external transfer, with an independent offline copy held by the owner **separate from both the primary VPS and GitHub**.

### 1.2 Production Google Drive OAuth 2.0 & Admin Backup UI Policy (`Q23`–`Q29`)
- Link the owner-selected Google Drive account **only** through the role-restricted, MFA-protected **Backup & Recovery** section of the existing Admin SPA (`/admin/backups`) using Google OAuth 2.0 with narrow scope (`drive.file`):
  - No password capture; tokens encrypted at rest; masked identifiers and redacted logs; zero public sharing links; no arbitrary shell or Docker API exposure.
  - Disconnect/account change revokes/invalidates authorization cleanly while **preserving existing backups** (no implicit deletion).
  - **Free quota only initially** — zero paid storage or subscription without explicit owner approval. Display `unknown` rather than invented quotas when provider quota is unavailable, and never mark a local-only backup as external success.
  - Default schedule **6 hours (`4/day`)** with up to **20 verified full snapshots** locally and mirrored remotely (configurable up to hard cap `20`; older verified snapshot never deleted before replacement verification; incomplete staging artifacts never counted against `20`).
  - Naming includes local `Asia/Aden` weekday/date/time plus unambiguous UTC timestamp/reference using English digits (`0-9`).
  - MariaDB `ROW` binary logs shipped continuously or every `<= 15 minutes` off-server with verified chain and recovery checkpoint (incremental recovery material, **not** counted against the `20` full-snapshot cap).

### 1.3 `v1.4` Binding Production Requalification Gate (Separate from Phase 24/25 Lab Proof)
> **Hard Gate (`v1.4` Clarification)**: Lab proof from Phases `24`–`25` does **not** certify production `RPO <= 15 minutes` or `RTO <= 60 minutes`. Actual production host, provider quota, and independent recovery access must be requalified before commercial launch; **block affected launch if required evidence or free capacity is unavailable**.

| Requalification Check (Execute on Approved Production VPS + Isolated Recovery Host) | Target Acceptance | Status |
|---|---|---|
| Production `.env` & secrets injected securely (`0600`), zero secrets in repo/logs/UI | `0` leaks; `validate-env.sh` PASS | `PENDING_VPS` |
| Owner Google Drive OAuth 2.0 (`drive.file`) linked via `/admin/backups` (free quota initially) | Live provider quota & auth verified | `PENDING_OWNER_OAUTH` |
| Encrypted full snapshot (`AES-256-CBC`) created, SHA-256 verified, mirrored to Google Drive | Separate local & external verified timestamps | `PENDING_OWNER_OAUTH` |
| MariaDB `ROW` binlog off-server shipping (`<= 15m`) & chain checkpoint verified | Verified continuous/<=15m binlog chain | `PENDING_VPS` |
| Representative encrypted test backup + binlogs restored on **isolated recovery environment** using owner's independent recovery key | `wifi-roam:verify-recovery-state` PASS; measured `RPO <= 15m` & `RTO <= 60m` | `PENDING_DISPOSABLE_HOST` |

---

## 2. Infrastructure Health Monitoring & Connectivity Measurements (Step 26.8 — `OD-20261220 [B]`, `Q23`–`Q29`)

### 2.1 Infrastructure Metrics & Alerting Wiring
Connect the lightweight monitoring stack prepared in Phase `24.4` (`infra/monitoring/docker-compose.monitoring.yml` + `docs/MONITORING_ARCHITECTURE.md`) strictly over loopback (`127.0.0.1` + `X-Metrics-Scrape-Token`):
- **Health Endpoints**: Public `/health/live` & `/health/ready` (zero secrets) and RBAC-protected `/admin/monitoring/health` & `/admin/monitoring/metrics/prometheus`.
- **Mandatory Telemetry Domains**:
  1. **Host & Runtime**: CPU, RAM, swap, NVMe disk usage (`> 70%` warning / `> 85%` critical), UTC NTP sync state.
  2. **HTTPS & Web**: Nginx TLS certificate expiry (`< 21d` warning / `< 7d` critical), 5xx error rate, PHP-FPM worker saturation.
  3. **RADIUS & VPN Control Plane**: FreeRADIUS `UDP/1812` & `UDP/1813` latency/error rates, CoA `UDP/3799` failures, WireGuard (`wg0`) / IKEv2 (`ipsec0`) peer handshake age (`VERIFIED_CURRENT` vs `STALE`).
  4. **Queues & Workers**: Queue backlog depth, failed jobs (`degraded` status immediately surfaced — never mocked green).
  5. **Backups & Recovery (`OD-20261220 [B]`)**: Last verified **local** snapshot age, last verified **external (Google Drive)** snapshot age (tracked separately), failed/degraded upload or missing-auth/quota alerts, binlog shipping lag (`> 10m` warning / `> 15m` critical), and Google Drive free-quota warning (`> 75%` — never auto-delete verified snapshots).
  6. **Login Page Management (`LP-04`)**: `LOGIN_PAGE_DEPLOYMENT_FAILED` and `LOGIN_PAGE_DRIFT_DETECTED` indicators from `OperationsMetricsService`.

### 2.2 Representative Participating Network Connectivity & Latency Evidence Table
> **Rule (`26.8`)**: Record **only actual dated measurements** from authorized representative participating networks. **Never invent or extrapolate results for unconnected networks.**

| Participating Network / Location (Authorized Probe) | ISP / Link Type | Measurement Date (UTC) | Measured RTT (`min / avg / p95 ms`) | Packet Loss (`%`, >=100 probes) | HTTPS (`443`) & VPN Handshake Status | Justified Capacity / Routing Adjustment |
|---|---|---|---|---|---|---|
| **Probe 1** (e.g., Partner A — Aden / Hadramout) | `TBD (Local ISP / Starlink)` | `PENDING` | `PENDING` | `PENDING` | `PENDING` | `Record if RTT > 180ms or loss > 0%` |
| **Probe 2** (e.g., Partner B — Secondary Region) | `TBD` | `PENDING` | `PENDING` | `PENDING` | `PENDING` | `Record if adjustment needed` |

### 2.3 Service-Failure Alert Verification Checklist (Execute on Approved VPS)
- [ ] Simulate/verify at least one controlled non-destructive service-failure alert (e.g., paused queue worker or degraded external backup auth check) and confirm alert fires with redacted logs and zero secret disclosure.
- [ ] Verify `/admin/monitoring/health` and `/admin/backups` reflect real failure/degraded state accurately and recover cleanly once restored.
- [ ] Document any justified capacity or hosting adjustment triggered by Step `26.8` measurements before entering Phase `27` deployment.
