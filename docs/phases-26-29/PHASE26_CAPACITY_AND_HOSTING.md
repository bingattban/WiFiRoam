# Phase 26 (Part 1): Capacity Planning, Hosting Selection & Domain Architecture

> **Status**: `PREPARED_LOCALLY_GATED` — All sizing models, architecture worksheets, and pre-provisioning checklists are prepared. Actual VPS purchase, domain registration, DNS delegation, and public IP allocation require owner approval and external provider execution.

## 1. Non-Data-Path Architecture Baseline (Step 26.1)
Wi-Fi Roam strictly separates subscriber internet traffic from the central control plane:
- **Local Internet Egress**: Subscriber HTTP/HTTPS/DNS traffic exits directly through each partner's local ISP/Starlink WAN on the MikroTik router.
- **Control Plane Only on Central Server**: RADIUS Authentication (`UDP/1812`), RADIUS Accounting (`UDP/1813`, 300s interim updates per OD-20261220 `[N]`), RFC 5176 CoA/Disconnect (`UDP/3799`), WireGuard (RouterOS v7) / IKEv2 (RouterOS v6) management tunnels, Admin/Partner/Agent/Guest HTTPS portals, and MariaDB transactional clearinghouse.

## 2. Capacity Sizing Matrix (Steps 26.2–26.3)
| Deployment Tier | Partner Networks | Concurrent Roaming Sessions | Interim Acct Rate (300s) | Recommended VPS Spec | Storage Baseline |
|---|---:|---:|---:|---|---|
| **Pilot / Staging** | 1–5 | <= 1,000 | ~3.3 req/s | 2 vCPU, 4 GB RAM, 80 GB NVMe | 80 GB NVMe + Google Drive OAuth backup |
| **Initial Commercial** | 5–25 | <= 5,000 | ~16.7 req/s | 4 vCPU, 8 GB RAM, 160 GB NVMe | 160 GB NVMe + MariaDB ROW binlogs + Google Drive |
| **Regional Growth** | 25–100 | <= 20,000 | ~66.7 req/s | 8 vCPU, 16 GB RAM, 320 GB NVMe | 320 GB NVMe + dedicated backup storage |

## 3. Domain, TLS & Static IP Checklist (Steps 26.4–26.5)
- [ ] **Owner Decision Required**: Select VPS provider, geographic region (lowest latency to Yemen/GCC), and budget tier.
- [ ] **Owner Decision Required**: Register/assign primary domain (e.g., `app.<domain>`, `api.<domain>`, `radius.<domain>`).
- [ ] Allocate static IPv4 address (and optional IPv6) with clean reverse DNS (`PTR`).
- [ ] Configure DNS `A` records for web portal and tunnel endpoint; never expose MariaDB (`3306`) or internal `rlm_rest` (`127.0.0.1`) publicly.
- [ ] Provision TLS 1.3 certificates via Let's Encrypt (`certbot`) with automated renewal dry-run verification.
