# Phase 26 (Part 2): Domain/HTTPS, Cloud Host Hardening & Isolated Secure Router Paths

> **Status**: `PREPARED_LOCALLY_GATED` — All configuration templates (`infra/network/`), preflight checks (`infra/cloud/vps-preflight-check.sh`), and verification runbooks for Steps `26.4`–`26.6` are prepared and syntax-verified locally. Live execution requires an owner-approved VPS (`26.3`), owner-controlled domain, and authorized test routers. **No external domain, TLS certificate, or live VPS firewall change has been executed.**

---

## 1. Domain Name, DNS, TLS & Nginx HTTPS Configuration (Step 26.4)

### 1.1 Approved Domain & Surface Separation
- **Owner Gate**: Use only an owner-owned/owner-approved domain; never claim unverified domain ownership.
- **DNS Records**:
  - `A` (and optional `AAAA`) records pointing web interfaces (`app.<domain>`, `api.<domain>`) and VPN endpoint (`vpn.<domain>` or `radius.<domain>`) to the static public IPv4 allocated in Step `26.3`.
  - Clean reverse DNS (`PTR`) matching the primary hostname.
- **Strict Public Surface Boundary**:
  - Publicly exposed on Nginx: HTTPS (`TCP/443`) and ACME HTTP-01 redirect (`TCP/80` -> `443`) serving only approved web portals (Public/Guest/Partner/Agent/Admin SPA & `/api/v1/*`).
  - **Explicitly Denied on Public Interfaces**: `/api/internal/*` (blocked in `infra/network/nginx/wifi-roam-tls.conf.template`), MariaDB (`3306`), Valkey (`6379`), FreeRADIUS (`1812`/`1813`/`3799`), Prometheus metrics (`9090`), and any database administration UI (e.g., phpMyAdmin/Adminer — forbidden).

### 1.2 TLS & Renewal Verification Checklist (Execute on Approved VPS)
- [ ] Render `infra/network/nginx/wifi-roam-tls.conf.template` with approved domain (TLS 1.2/1.3 only, modern cipher suites, HSTS, security headers, `/api/internal/` `deny all`).
- [ ] Issue trusted certificate via Let's Encrypt (`certbot`) and confirm certificate chain & hostname match from an external client.
- [ ] Verify automated renewal path with `sudo certbot renew --dry-run` (must exit `0`).
- [ ] Confirm `curl -I https://app.<domain>` returns `200`/`301` with valid TLS and `curl -I https://app.<domain>/api/internal/radius/authorize` returns `403`/`404`.

---

## 2. Cloud Host Security Hardening (Step 26.5)

### 2.1 Base OS, Least-Privilege Access & Time Synchronization
- **Operating System**: Ubuntu Server 24.04 LTS (or approved compatible LTS) with `unattended-upgrades` enabled for security patches.
- **Least-Privilege Accounts**:
  - Create dedicated non-root operations user (`deploy`) with SSH `Ed25519` key-only authentication.
  - Disable `PasswordAuthentication` and `PermitRootLogin` in `/etc/ssh/sshd_config.d/99-wifi-roam-hardening.conf` and validate with `sudo sshd -t` before reload.
  - Configure `fail2ban` for SSH and rate-limited Nginx auth endpoints.
- **System Time Synchronization (UTC)**:
  - Enforce `chrony` or `systemd-timesyncd` with system clock pinned to `UTC` (`timedatectl set-timezone UTC`; accounting periods use configurable `Asia/Aden` inside application config).
  - Verify `timedatectl show -p NTPSynchronized --value` returns `yes`.

### 2.2 Docker-Aware Firewall, Anti-Lockout Rollback & Private Networking
- **Docker-Aware Firewall (`infra/network/firewall/nftables-wifi-roam.conf.template`)**:
  - Default-deny inbound policy on WAN interface, explicitly accounting for Docker's `DOCKER-USER`/forwarding chain so container port mappings cannot bypass host firewall rules.
  - **Allow Public (WAN)**: `TCP/80`, `TCP/443`, `UDP/51820` (WireGuard v7), `UDP/500,4500` (IKEv2 v6), and `TCP/<ssh-port>` (restricted to admin IP when static).
  - **Allow Tunnel Interfaces ONLY (`wg0` / `ipsec0`)**: `UDP/1812` (RADIUS Auth), `UDP/1813` (RADIUS Acct), and outbound/return `UDP/3799` (RFC 5176 CoA/Disconnect).
  - **Loopback / Private Docker Network ONLY (`127.0.0.1` / internal bridge)**: MariaDB (`3306`), Valkey (`6379`), PHP-FPM, Laravel internal `rlm_rest` webhook, and Prometheus scrape endpoint (protected by `X-Metrics-Scrape-Token`).
- **Mandatory Anti-Lockout & Rollback Guard During Firewall Changes**:
  1. Keep an active authenticated SSH session open while applying rules.
  2. Validate syntax first (`sudo nft -c -f /etc/nftables.conf`).
  3. Arm an automatic 120-second rollback timer (e.g., `systemd-run --on-active=120s /usr/sbin/nft flush ruleset` or restoring the prior known-good ruleset) before applying new rules; cancel the timer **only after** opening and verifying a second independent SSH session.
- **Database & Backup Key Readiness (`ADR-013`)**:
  - MariaDB `10.11+` configured with `bind-address=127.0.0.1` (or private Docker network only), `log_bin=ON`, `binlog_format=ROW`, `expire_logs_days=7`, `innodb_flush_log_at_trx_commit=1`, `sync_binlog=1`.
  - Backup encryption key stored outside DB and outside Google Drive (`/etc/wifi-roam/backup.key`, `chmod 0400 root:root`, with an independent offline copy in the owner's vault).
  - Run `sudo bash infra/cloud/vps-preflight-check.sh --require-ready` and record non-secret verification output. Exit 0 means only the local checks were clear; exit 1 indicates a detected failure and exit 2 indicates incomplete preparation or unverified checks. Do not advance on warnings. The default invocation without `--require-ready` remains a preparation checklist, not authorization to deploy. Inspect effective SSH Match contexts, the full firewall and Docker NAT rules, and independently probe protected ports from outside before accepting this gate.

### 2.3 Host Hardening Verification Checklist (Execute on Approved VPS)
- [ ] Authorized `deploy` SSH key login succeeds; password & root login rejected.
- [ ] External port scan from an approved test host confirms `3306`, `6379`, `1812`, `1813`, `3799`, `9090` are unreachable/filtered on public WAN IP.
- [ ] `timedatectl` confirms UTC timezone and active NTP sync.
- [ ] Zero accidental management lockout; non-secret baseline configuration recorded.

---

## 3. Isolated Secure Router Paths & Control-Plane VPN (Step 26.6 — `A04`, `A06`)

### 3.1 Dual-Generation RouterOS Encrypted Tunnel Topology
| RouterOS Generation | Approved Secure Tunnel Protocol | Server / Router Templates (Verified in Phase `25.7`) | Tunnel Addressing & NAT Traversal |
|---|---|---|---|
| **RouterOS v7** | **WireGuard** (`UDP/51820`) | `infra/network/vpn/wireguard-server-wg0.conf.template` & `infra/network/vpn/mikrotik-v7-wireguard.rsc.template` | Unique `/32` per router peer, unique keypair per device, `PersistentKeepalive=25` for NAT/CGNAT/Starlink traversal |
| **RouterOS v6** | **IKEv2 / IPsec** (`UDP/500,4500`) | `infra/network/vpn/mikrotik-v6-ikev2-ipsec.rsc.template` | Unique peer identity & unique `/32` tunnel IP per router, NAT-T (`UDP/4500`) + DPD keepalive |

### 3.2 Mandatory Isolation & Non-Data-Path Invariants (`A04`, `A06`)
1. **Unique Per-Router Identity**: Every participating MikroTik router receives a unique cryptographic key/identity, unique `/32` tunnel IP, and unique per-NAS RADIUS shared secret (`nas` table). Never share keys or secrets across routers.
2. **Peer-to-Peer Isolation (Zero Lateral Movement)**: Firewall forwarding rules on the central VPS **explicitly drop** all traffic between VPN client peers (`wg0 -> wg0`, `ipsec0 -> ipsec0`, `wg0 <-> ipsec0`). A partner router may reach **only** the central RADIUS/management control IP on authorized ports (`UDP/1812`, `UDP/1813`, and receive `UDP/3799` CoA from the server).
3. **Zero Subscriber Internet Transit Through Cloud**:
   - Router `AllowedIPs` (WireGuard) and IPsec policies (RouterOS v6) are scoped strictly to the central server's private control-plane `/32` address — **never `0.0.0.0/0`**.
   - Subscriber default internet egress remains 100% on each partner's local ISP/Starlink WAN.
   - Local HotSpot voucher authentication (Local HotSpot Users / User Manager / Local FreeRADIUS) remains 100% local and unaffected by tunnel state.

### 3.3 VPN & Isolation Verification Checklist (Execute on Approved VPS + Lab Routers)
- [ ] Peer-to-service test: Authorized v7 (WireGuard) and v6 (IKEv2) peers reach central RADIUS `UDP/1812` & `UDP/1813` over the tunnel and receive RFC 5176 CoA `UDP/3799`.
- [ ] NAT & reconnection test: Router behind NAT/CGNAT automatically re-establishes tunnel after WAN drop/IP change without manual intervention.
- [ ] Peer-to-peer denial test: Attempted ping/TCP/UDP from Partner Router A's tunnel IP to Partner Router B's tunnel IP is dropped and logged (`0` packets forwarded).
- [ ] Local egress proof: Subscriber traceroute and MikroTik `/ip/route/print` confirm default route (`0.0.0.0/0`) exits via local ISP WAN, never through the central VPS.
