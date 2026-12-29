# Phase 27: Live Server Deployment, FreeRADIUS Activation & MikroTik Device Integration

> **Status**: `PREPARED_LOCALLY_GATED` — All scripts (`install.sh`, `update.sh`, `backup.sh`, `restore.sh`, `rollback.sh`, `healthcheck.sh`, `infra/scripts/*`), network templates (`infra/network/vpn/mikrotik-v7-wireguard.rsc.template`, `infra/network/vpn/mikrotik-v6-ikev2-ipsec.rsc.template`), and captive-portal assets (`hotspot/v1/*`) are implemented and verified locally. Live staging/VPS deployment, Google Drive OAuth 2.0 connection, and physical MikroTik RouterOS v6/v7 hardware integration remain strictly gated on Phase 26 infrastructure and explicit owner/partner authorization.

---

## 1. Step 27.1 — Retrieve & Deploy Verified Versioned Release Candidate

1. **Pin Exact Release Artifact (Never Deploy Unverified Moving `main`)**:
   - Download the approved versioned release archive `wifi-roam-linux-<short-sha>.tar.gz`, its `wifi-roam-linux-<short-sha>.tar.gz.sha256`, and `hotspot-templates.sha256` from the passing `Linux Release Pipeline` run.
   - Verify checksums before extraction:
     ```bash
     sha256sum -c wifi-roam-linux-<short-sha>.tar.gz.sha256
     sha256sum -c hotspot-templates.sha256
     ```
2. **Validate Environment & Run Approved Installer**:
   - Validate `.env` with `bash infra/scripts/validate-env.sh .env` (ensuring `WIFI_ROAM_UPDATER_REQUIRE_DISK_ARTIFACT=true`, strong secrets, zero default passwords).
   - After release CI and external deployment gates pass, deploy via `./install.sh` using pinned `compose.yaml` images (`mariadb:10.11.19`, `valkey/valkey:8.0-alpine`, `nginx:1.30.9-alpine`, `php:8.2.37-fpm-bookworm`).
   - Verify `./healthcheck.sh --url http://127.0.0.1:8080` returns healthy status and record deployed version tag, commit SHA, and image digests in the installation record.

---

## 2. Step 27.2 — Initialize Application, Operational Services & Backups (`OD-20261220 [B]`)

1. **Database Migrations & Non-Destructive Initialization**:
   - Run `php artisan migrate --force` (never reset or wipe an existing database).
   - Verify `/api/v1/health/live` and `/api/v1/health/ready` return `200 OK`.
2. **Protected First Administrator Account**:
   - Bootstrap the initial `super_admin` via `ProductionBootstrapService` (generates a one-time `0600` password file; zero static default passwords; zero fake commercial seed data).
   - Enforce privileged MFA enrollment before operational use.
3. **FreeRADIUS, Queue Worker & Scheduler**:
   - Run `php artisan wifi-roam:sync-freeradius-clients --validate` to generate per-NAS `/32` `clients.d` configs (`0600`) and confirm FreeRADIUS (`freeradius -CX`) loads `rlm_sql` and `rlm_rest` with `X-Radius-Internal-Token` and `Acct-Interim-Interval = 300` (`OD-20261220 [N]`).
   - Confirm `worker` (queue + outbox relay) and `scheduler` containers are running cleanly.
4. **Encrypted Local Backups, Binlog Shipping & Optional Google Drive OAuth 2.0 (`ADR-013`)**:
   - Enforce **single backup scheduler**: in Docker Compose deployments, use the `scheduler` container (`wifi-roam:run-scheduled-backup`) and keep host `wifi-roam-backup.timer` disabled (guarded by `ConditionPathExists=!/run/wifi-roam/docker-scheduler.active`); use host `wifi-roam-backup.timer` only for non-Compose host runs (every **6 hours**, max **20** verified AES-256-CBC snapshots; never delete an older verified snapshot before replacement verification).
   - Enable `ship-mariadb-binlogs.sh` (**<= 15 minutes** off-server shipping; incremental recovery material excluded from the 20-snapshot cap).
   - Store the independent encryption recovery key offline/outside both the VPS and GitHub.
   - Connect optional **Google Drive** via Admin Panel → **Backup & Recovery** using OAuth 2.0 (`drive.file` narrow scope only; free quota initially; no paid storage without explicit owner approval; zero password capture; tokens encrypted at rest; disconnect revokes authorization without deleting existing backups).

---

## 3. Step 27.3 — Register Pilot Network Inventory & Consent (`OD-20261220-HOTSPOT` `LP-03`, `LP-04`)

> **Strict Read-Only Gate**: Step `27.3` performs **zero router writes** and **zero public credential exposure**. Exclude any unknown or unconsented device, never mix simulated networks with real pilot partners, and never import local voucher stock.

Record each authorized pilot target (or explicitly designated physical lab equivalent) in the administration panel using the exact fields below:

| Partner ID | Network ID | Unique NAS ID | Router VPN IP | RouterOS Version | Local Auth Mode | HotSpot Profile & Storage Path | Original Template Path | Owner Consent Ref & UTC | Connector Adapter & Scope |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| `<PARTNER_ID>` | `<NETWORK_ID>` | `<NAS_ID>` | `10.250.0.<X>` | `v7.x` / `v6.x` | `HOTSPOT_USERS` / `USER_MANAGER` / `LOCAL_RADIUS` | `<profile>` (`flash/hotspot`) | `<path>/login.html` | `<CONSENT_REF>` / `<UTC>` | `PENDING_QUALIFICATION` / `PILOT_SCOPED` |

---

## 4. Step 27.4 — Safe Device Configuration & Canary Login Page Deployment (`A06`, `OD-20261220-HOTSPOT` `LP-02`–`LP-05`)

> **Strict Gate**: Execute ONLY on a separately authorized pilot target inside an approved change window after taking full router backup (`/system backup save` and `/export file=pre-wifiroam`). Never reset/reboot a router or modify WAN/PCC/NAT routing as routine; never extend single-target approval to other routers.

1. **Bounded VPN & RADIUS Staging**:
   - **RouterOS v7 (WireGuard)**: Apply `infra/network/vpn/mikrotik-v7-wireguard.rsc.template` or `GET /api/v1/admin/routers/{routerId}/connector-script`; verify WireGuard handshake and `10.250.0.1` reachability while preserving existing WAN/PCC/local Hotspot behavior.
   - **RouterOS v6 (IKEv2/IPsec)**: Pair central `infra/network/vpn/strongswan-ikev2-server.conf.template` with `infra/network/vpn/mikrotik-v6-ikev2-ipsec.rsc.template`; verify IPsec SA establishment and `10.250.0.1` reachability with zero WireGuard commands.
   - Stop and revert immediately if local Internet egress or local Hotspot service is impacted.
2. **HotSpot Login Page Management — 5-Step Safe Pilot Deployment (`LP-02`–`LP-05`)**:
   1. **Preflight**: Re-read actual router/profile and local login behavior over VPN; qualify management/file adapter and persistent storage path (`flash/hotspot`), confirming zero shared-directory conflict.
   2. **Immutable Baseline & Pre-Change Snapshot**: Capture original files + profile settings + SHA-256 manifest as encrypted `ORIGINAL_BASELINE` and `PRE_OPERATION` snapshots (`POST /api/v1/admin/login-pages/profiles/qualify`); confirm independent recoverability before any edit.
   3. **Preview & Exact Diff**: Generate one managed button inside a copy of the original `login.html` plus standalone `wifi-roam-login.html` (`POST /api/v1/admin/login-pages/profiles/{profileId}/preview`), verifying original local fields/forms/functions and all other profiles remain untouched.
   4. **Narrow Scoped Approval & Upload**: Record explicit approval, release digest, target ID, and rollback plan; stage and upload over VPN via qualified adapter, verify remote hashes, and activate narrowly.
   5. **Observe & Verify / Auto-Recover**: Observe remote files, local login, unified login, pre-Internet guest access, and return link; mark `PENDING` if unobservable. On failure, restore previous/original affected files (`RESTORE_PREVIOUS` / `RESTORE_ORIGINAL`), recheck local login, and log manual intervention if unreachable.

---

## 5. Step 27.5 — Hotspot Login, 300s Accounting & Enforcement Qualification (`OD-20261220 [N]`, `OD-20261220-HOTSPOT` `LP-02`, `LP-07`)

Verify the following on each qualified RouterOS v6/v7 pilot profile:
- **Captive-Portal Integrity**: Original local `login.html` remains the default entry page; the single managed button opens the locally stored `wifi-roam-login.html` (zero external CDN/JS, zero broad Walled Garden / pre-auth Internet) with a verified return link to `login.html`.
- **Three Credential Modes & Rejection Paths**: Exercise `CODE_ONLY`, `USER_PASS`, and `CODE_WITH_PIN` test credentials plus exhausted/invalid voucher rejection.
- **Authoritative 300s Accounting (`OD-20261220 [N]`)**:
  - Confirm `Acct-Interim-Interval = 300` (5 minutes) on Start/Interim-Update/Stop packets carrying exact NAS identity (`NAS-Identifier` / `NAS-IP-Address`).
  - Confirm central quota updates from authenticated cumulative `upload + download` deltas per serving network without double debit on duplicate/delayed packets.
  - Confirm the 5-minute Interim-Update is **not** permission to overrun reserved quota; verify local Mikrotik byte/time/speed enforcement and RFC 5176 `Disconnect-Request` (`UDP/3799`).
  - Confirm independent local vouchers generate **zero** central accounting records.

---

## 6. Step 27.6 — Local & Unified Authentication Coexistence (`A07`, `A08`, `OD-20261220-HOTSPOT` `LP-02`, `LP-07`)

Qualify each representative local authentication path actually present on participating pilot networks (block unknown/unqualified auth types):

| Local Auth System | Required Coexistence & Outage Verification | Prohibited Behavior |
| --- | --- | --- |
| **Local HotSpot Users** | Paid & free local cards work before/after widget deployment and continue working normally when central server / VPN is unreachable | No copying local vouchers into central DB; no disabling local users |
| **MikroTik User Manager (v6/v7)** | Separate qualified routing path preserves User Manager billing/sessions locally and during central outage | No automatic RADIUS fallback based on reject or prefix alone |
| **Local FreeRADIUS** | Separate qualified routing preserves partner local RADIUS and WAN/PCC local Internet egress | Unified vouchers must fail closed (`REJECT`) during central outage — never silently fall back to local auth |

---

## 7. Step 27.7 — Representative Roaming Topology & Coverage Record

> **Honesty Rule**: Never relabel CHR or logically isolated contexts on a single device as independently participating production networks. If fewer than 4 independent physical networks are available, label the isolated topology explicitly and list remaining physical coverage as `PENDING`.

| Context | Role in Qualification | Network ID & Unique NAS ID | Router Model & RouterOS Version | Test Tariff / Period / Accounts | Physical vs. Isolated Label |
| --- | --- | --- | --- | --- | --- |
| **Network A** | Initial roaming consumption | `<NET_A>` / `<NAS_A>` | `<MODEL>` / `<v7.x\|v6.x>` | `<TARIFF_VER>` / `<PERIOD>` | `PENDING_PHYSICAL` |
| **Network B** | Second roaming hop (handover) | `<NET_B>` / `<NAS_B>` | `<MODEL>` / `<v7.x\|v6.x>` | `<TARIFF_VER>` / `<PERIOD>` | `PENDING_PHYSICAL` |
| **Network C** | Third roaming hop (quota exhaustion) | `<NET_C>` / `<NAS_C>` | `<MODEL>` / `<v7.x\|v6.x>` | `<TARIFF_VER>` / `<PERIOD>` | `PENDING_PHYSICAL` |
| **Context D** | Exhausted-voucher rejection check | `<NET_D>` / `<NAS_D>` | `<MODEL>` / `<v7.x\|v6.x>` | `<TARIFF_VER>` / `<PERIOD>` | `PENDING_PHYSICAL` |

---

## 8. Step 27.8 — Controlled Device Connectivity & Observed Status (`OD-20261220-HOTSPOT` `LP-04`, `LP-07`)

> **Strict Safety Rule**: Use ONLY controlled synthetic-funded or expressly authorized test vouchers. Never test on an active production network or real customer cards without explicit permission.

Execute and cross-check application logs, router state, and raw RADIUS captures:
1. **Protocol Sequence**: VPN tunnel up -> `Access-Request` / `Access-Accept` -> `Accounting-Start` -> `Interim-Update` (`300s`) -> `Accounting-Stop` -> remote `Disconnect-Request` (`UDP/3799` CoA ACK) -> local voucher login coexistence.
2. **Observed vs. Desired Login Page Verification (`LP-04`, `LP-07`)**:
   - Inspect actual router-hosted file manifest, profile, and served `login.html` + `wifi-roam-login.html` via the secure adapter.
   - Verify Admin Panel status reflects the **observed** remote hash/profile (never equating a simple upload or desired release with verified installation).
   - If the router is unreachable or verification is incomplete, mark status `STALE` / `PENDING` — never `VERIFIED`.

---

## 9. Step 27.9 — Version-Specific Integration & Compatibility Matrix (`A05`, `OD-20261220 [N]`, `OD-20261220-HOTSPOT` `LP-03`, `LP-07`)

> **No Blanket Support Claims**: Every enabled target must carry explicit physical qualification evidence tied to its exact model and RouterOS version. Exclude unsupported/unverified combinations with skip reasons; never extrapolate one device's pass to all MikroTik devices. Store redacted evidence and `ORIGINAL_BASELINE` backup IDs only (zero live credentials).

| Model & RouterOS Version | VPN Mode | 300s Interim / Counters / CoA 3799 | Local Auth & Outage Coexistence | HotSpot Profile & Storage Adapter | Observed Page Release / SHA-256 | Restore Previous / Original Outcome | Eligibility Status |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `<e.g. RB1100AHx4 / v7.x>` | WireGuard | `NOT_RUN` | `NOT_RUN` | `<profile>` / `flash/hotspot` | `PENDING` | `NOT_RUN` (Baseline ID: `<TBD>`) | `PENDING_PHYSICAL` |
| `<e.g. RBxxxx / v6.x>` | IKEv2/IPsec | `NOT_RUN` | `NOT_RUN` | `<profile>` / `flash/hotspot` | `PENDING` | `NOT_RUN` (Baseline ID: `<TBD>`) | `PENDING_PHYSICAL` |
