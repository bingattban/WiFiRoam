# Phase 26 (Part 1): Capacity Planning, Cloud Hosting Evaluation & Authorized Provisioning

> **Status**: `PREPARED_LOCALLY_GATED` — All capacity sizing models, `23.8`-grounded workload baselines, hosting evaluation worksheets, and single-VPS provisioning records are prepared locally. Actual VPS provider selection, live price/latency measurement at decision time, budget approval, and cloud provisioning require explicit owner authorization. **No paid subscription or external provisioning has been executed.**

---

## 1. Non-Data-Path Architecture & Measured Baseline (Step 26.1 — `A46`, `OD-20261220 [N]`, `[B]`)

Wi-Fi Roam strictly separates subscriber internet traffic from the central control plane:
- **Local Internet Egress (Zero Central Transit)**: Subscriber HTTP/HTTPS/DNS traffic exits directly through each participating partner's local ISP/Starlink WAN on the MikroTik router.
- **Central Control Plane Only**: RADIUS Authentication (`UDP/1812`), RADIUS Accounting (`UDP/1813`, configured and qualified at **300-second / 5-minute Interim-Update** per `OD-20261220 [N]`), RFC 5176 CoA/Disconnect (`UDP/3799`), WireGuard (RouterOS v7) / IKEv2-IPsec (RouterOS v6) management tunnels, Admin/Partner/Agent/Guest HTTPS portals, and the MariaDB transactional clearinghouse.
- **Accounting Clarification (`OD-20261220 [N]`)**: The 300-second Interim-Update interval is the central reporting cadence for authenticated cumulative `upload + download` deltas per serving network (with prompt Start/Stop handling and duplicate/delayed/missing-packet reconciliation without double debit). It is **not** the local enforcement interval or permission to overrun the reserved quota; on handover, authorization proceeds only after the prior grant is safely resolved, and independent local vouchers are unaffected.

### 1.1 Measured Development Workload Baseline (`23.8` Evidence)
All baseline performance figures below stem directly from the Phase `23.8` synthetic workload benchmark (`docs/PHASE23_REVIEW_REPORT.md` — `2` vCPUs, `7.8 GiB` RAM, MariaDB `10.11.19`, single-worker local PHP):
- **RADIUS Authorize (`POST /api/internal/radius/authorize`)**: `p95 = 4.20 ms`, throughput `273.9 req/s` (`MEASURED_SYNTHETIC`).
- **RADIUS Accounting (`POST /api/internal/radius/accounting`)**: `p95 = 2.60 ms`, throughput `464.9 req/s` (`MEASURED_SYNTHETIC`).
- **Authoritative Reports (all 7 core reports)**: `1.01–1.84 ms`, `5–6` SQL queries per report, zero N+1 (`MEASURED_SYNTHETIC`).
- **Peak PHP Worker Memory**: `34 MB` per request (`MEASURED_SYNTHETIC`).
- **Explicit Measurement Boundary**: Multi-worker concurrency, `k6`/`radperf` sustained load, real WireGuard/IKEv2 WAN RTT from Yemen/GCC routers, and live production IOPS remain `FIELD_PENDING` and must be re-measured on the approved VPS before commercial scale-up.

### 1.2 Resource Sizing, Load & Storage-Growth Scenarios (Measured vs. Labeled Assumptions)
Formulas used below:
- **Steady-State Interim Accounting Rate**: $\text{Interim req/s} = \frac{\text{Concurrent Sessions}}{300\text{ s}}$ (`OD-20261220 [N]`).
- **Peak Auth + Start/Stop Burst (`ASSUMPTION — NEEDS FIELD VERIFICATION`)**: Modeled at $3\times$ steady-state Interim rate (e.g., morning/evening reconnect wave or ISP flap across partner routers).
- **Backup & Binlog Storage Growth (`OD-20261220 [B]` / `Q23`–`Q28`)**:
  - Local encrypted full snapshots (`AES-256-CBC`): default every **6 hours** (`4/day`), retaining up to **20 verified full snapshots** locally and mirrored remotely (up to `20` copies; older verified snapshot is never deleted before replacement verification; incomplete staging artifacts do not count toward the `20` cap).
  - MariaDB `ROW` binary logs: continuous or `<= 15-minute` off-server shipping with verified chain and recovery checkpoint (incremental recovery material, **not** counted against the `20` full-snapshot cap).
  - Target `RPO <= 15 minutes` and `RTO <= 60 minutes` — **not certified** until a disposable and representative restore/reconciliation drill proves them (`24.10` / Phase 26–28).

| Scenario Tier | Partner Networks (`ASSUMPTION`) | Concurrent Sessions (`ASSUMPTION`) | Steady Interim Rate (`sessions / 300s`) | Modeled Peak Auth + Acct Burst (`ASSUMPTION`, 3x) | Est. 12-Month DB + Binlog + 20 Encrypted Snapshots (`ASSUMPTION`) | Recommended Initial VPS Spec (with Headroom) | External Backup Target (`OD-20261220 [B]`) |
|---|---:|---:|---:|---:|---|---|---|
| **Tier 1: Pilot / Staging (Start Here)** | 1–5 | <= 1,000 | `3.33 req/s` | `~15 req/s` (<= 6% of `23.8` single-worker ceiling) | ~12–25 GB total (DB ~1–3 GB, 20 compressed encrypted snapshots ~6–12 GB, 7d local ROW binlogs ~4–8 GB, OS/Docker ~10 GB) | **2 vCPU, 4 GB RAM, 80 GB NVMe** (start with 1 cost-effective VPS; leaves >50% RAM/disk headroom) | Free Google Drive OAuth 2.0 (`drive.file`) initially; zero paid storage without owner approval |
| **Tier 2: Initial Commercial** | 5–25 | <= 5,000 | `16.67 req/s` | `~65 req/s` (~24% of `23.8` authorize baseline; multi-worker PHP-FPM required) | ~45–85 GB total (DB ~5–12 GB, 20 snapshots ~20–40 GB, ROW binlogs ~15–25 GB, OS/Docker ~12 GB) | **4 vCPU, 8 GB RAM, 160 GB NVMe** (MariaDB `innodb_buffer_pool_size` 3–4 GB, Valkey 512 MB, 4–8 PHP-FPM workers) | Google Drive OAuth 2.0 (free quota monitored; upgrade only with explicit owner approval) |
| **Tier 3: Regional Growth** | 25–100 | <= 20,000 | `66.67 req/s` | `~250 req/s` (requires multi-worker tuning & live `radperf`/`k6` re-benchmark) | ~140–240 GB total (DB ~20–40 GB, 20 snapshots ~70–120 GB, ROW binlogs ~40–60 GB) | **8 vCPU, 16 GB RAM, 320 GB NVMe** (scale only after demonstrated need) | Owner-approved independent backup storage (never auto-upgraded) |

### 1.3 Mandatory Remeasurement & Scaling Triggers
Do **not** scale hardware blindly or pre-purchase Tier 2/3 capacity. Remeasure and evaluate scaling only when any verified production indicator crosses these thresholds:
1. **RADIUS Latency Trigger**: Sustained `p95 > 50 ms` on `/api/internal/radius/authorize` or `/api/internal/radius/accounting` (excluding WAN RTT), or any RADIUS packet retransmissions caused by server processing delay.
2. **CPU / RAM Headroom Trigger**: Sustained 15-minute host CPU utilization `> 70%`, PHP-FPM worker saturation (`listen queue > 0`), or MariaDB buffer pool hit ratio `< 98%` / swap activity `> 0`.
3. **Storage & Backup Trigger**: Local NVMe utilization `> 70%`, single encrypted snapshot duration exceeding `15 minutes`, binlog shipping lag `> 10 minutes` (approaching the `15-minute` RPO ceiling), or Google Drive free quota utilization `> 75%` (must surface a clear warning and require owner decision; never delete verified snapshots unsafely when full).
4. **Concurrency / Session Trigger**: Active concurrent roaming sessions reaching `70%` of the current tier ceiling (`700` sessions on Tier 1; `3,500` on Tier 2), or before onboarding a new partner batch expected to exceed that threshold.

---

## 2. Cloud Hosting Provider Evaluation Worksheet (Step 26.2 — `A46`, `OD-20261220 [B]`)

> **Governance Rule (`26.2`)**: Compare real VPS candidates using **dated current pricing and live latency/packet-loss measurements from participating Yemen/GCC networks at decision time**. Do **not** fabricate live prices or execute any paid provisioning without explicit owner approval.

### 2.1 Mandatory Evaluation Criteria
Every candidate VPS option presented to the owner must be scored against these non-negotiable criteria:
1. **Cost & Billing Transparency**: Exact dated monthly USD price (base VPS + static IPv4 + outbound traffic included), zero hidden egress traps, and clear cancellation/upgrade policy.
2. **Network Latency & Packet Loss from Participating Networks**: Measured ICMP/UDP RTT (`min/avg/p95 ms`) and packet loss (`%` over >= 100 probes) from actual participating Yemen/GCC partner connections (e.g., Aden / Hadramout ISP and Starlink links) — target `RTT < 180 ms` and `0%` packet loss for stable RADIUS/CoA and WireGuard/IKEv2 keepalives.
3. **OS & Static Public IPv4**: Native support for **Ubuntu Server 24.04 LTS** (or supported compatible LTS), dedicated static public IPv4 address, configurable reverse DNS (`PTR`), and clean IP reputation (not blocklisted).
4. **Resource Capacity & NVMe IOPS**: Dedicated/reliable vCPU, ECC/guaranteed RAM (no swap thrashing), local NVMe SSD sized to Step `26.1` (`>= 80 GB` for Tier 1).
5. **Independent Backup Compatibility (`OD-20261220 [B]`)**: Supports independent off-host backup workflow (Google Drive OAuth 2.0 `drive.file` using free quota initially + separate recovery key stored outside VPS & GitHub) without forcing paid vendor lock-in snapshots.
6. **Availability & Vertical Scaling Policy**: Documented uptime SLA, clean vertical resize path (Tier 1 -> Tier 2 without IP change if possible), and provider firewall support alongside host `nftables`.

### 2.2 Candidate Comparison Matrix (To Be Populated with Dated Live Evidence at Owner Decision Time)
| Candidate Provider / Region | Plan Spec (vCPU / RAM / NVMe / Transfer) | Dated Monthly Price (USD) + Verification Date | Static IPv4 & Ubuntu 24.04 LTS | Measured RTT (ms) & Packet Loss (%) from Yemen/GCC Partners | Independent Backup Fit (`ADR-013` Free Drive Initially) | Vertical Scaling / IP Retention Policy | Owner Decision Status |
|---|---|---|---|---|---|---|---|
| **Candidate A** (e.g., Middle East / UAE / Bahrain / Jeddah region) | `TBD at decision time` | `TBD (dated quote required)` | `Verify` | `TBD (live probe required)` | `Compatible (OAuth 2.0 egress)` | `Verify` | `PENDING_OWNER_REVIEW` |
| **Candidate B** (e.g., Frankfurt / Europe low-cost NVMe VPS) | `TBD at decision time` | `TBD (dated quote required)` | `Verify` | `TBD (live probe required)` | `Compatible (OAuth 2.0 egress)` | `Verify` | `PENDING_OWNER_REVIEW` |
| **Candidate C** (e.g., Regional / Secondary European or MENA VPS) | `TBD at decision time` | `TBD (dated quote required)` | `Verify` | `TBD (live probe required)` | `Compatible (OAuth 2.0 egress)` | `Verify` | `PENDING_OWNER_REVIEW` |

*Decision-Time Evidence Required Before Step `26.3`*: Attach dated pricing screenshots/URLs and raw `ping`/`mtr` outputs from at least one participating partner router/connection alongside the owner's written selection.

---

## 3. Authorized Single-VPS Provisioning & Budget Record (Step 26.3 — `A46`, `OD-20261220 [B]`)

> **Hard Gate (`26.3`)**: Execute **only after** explicit owner approval of the provider, region, specification, and monthly budget from Step `26.2`. Start with **one cost-effective server** and independent backup storage (free Google Drive OAuth 2.0 quota initially; zero unapproved paid add-ons or subscriptions).

### 3.1 Pre-Provisioning Owner Authorization Gate
- [ ] Owner reviewed Step `26.1` sizing model and Step `26.2` dated provider/latency comparison.
- [ ] Owner explicitly approved **one** provider, region, plan tier (default: Tier 1 — 2 vCPU / 4 GB RAM / 80 GB NVMe), and monthly spend cap.
- [ ] Confirmed **zero** unapproved add-on subscriptions (no paid vendor backup add-ons, no paid managed DB, no paid cloud storage without explicit approval).
- [ ] Independent recovery key custody plan confirmed (`OD-20261220 [B]`: recovery key stored offline/separately from both the primary VPS and GitHub).

### 3.2 Actual Provisioned Host Metadata & Approved Budget Record (Complete Upon Authorized Execution)
| Field | Verified Value (Populate Only After Authorized Provisioning) | Verification Command / Evidence |
|---|---|---|
| **Owner Approval Reference & Date (UTC)** | `PENDING_OWNER_APPROVAL` | Signed/recorded owner decision reference |
| **Cloud Provider & Datacenter Region** | `PENDING` | Provider billing console |
| **Host Identity / Instance ID / Hostname** | `PENDING` | `hostnamectl` |
| **Operating System & Kernel** | `PENDING` (Target: `Ubuntu Server 24.04 LTS`) | `cat /etc/os-release && uname -r` |
| **Allocated Static Public IPv4 (and IPv6 if any)** | `PENDING` | `ip -br addr` & provider console |
| **Verified Hardware Capacity (vCPU / RAM / NVMe)** | `PENDING` | `nproc && free -h && df -hT` |
| **Approved Monthly Spend Cap (USD)** | `PENDING` | Provider invoice / billing alert |
| **Additional Paid Subscriptions Enabled** | `NONE (Verified = 0)` | Provider billing breakdown |
| **Independent Backup Target** | `Google Drive OAuth 2.0 (drive.file, free quota initially)` | Verified in Phase `27.2` / `24.10` |
| **Recovery Key Storage Location** | `Owner independent vault (outside VPS & GitHub)` | Owner attestation |

### 3.3 Domain, TLS & Static IP Handoff to Part 02 (Steps `26.4`–`26.6`)
Once Step `26.3` is verified on the approved host, proceed to `docs/phases-26-29/PHASE26_CLOUD_PROVISIONING_AND_HARDENING.md` for:
- [ ] Primary domain & subdomain DNS `A`/`PTR` delegation (`app.<domain>`, `api.<domain>`, `radius.<domain>`).
- [ ] TLS 1.2/1.3 certificate provisioning (`certbot` + renewal dry-run) and Nginx hardening.
- [ ] Host firewall (`nftables`), SSH key-only access, Valkey (`6379`) / MariaDB (`3306`) / `rlm_rest` (`127.0.0.1`) loopback isolation, and WireGuard/IKEv2 VPN tunnel bring-up.
