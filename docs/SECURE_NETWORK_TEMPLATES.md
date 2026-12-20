# Wi-Fi Roam | تجوال واي فاي — Secure Network Templates & Rollback Guide (Step 25.7)

All templates under `infra/network/` contain **placeholders only** (`<APP_DOMAIN>`, `<VPS_PUBLIC_IP>`, `<ADMIN_ALLOW_CIDR>`, `<SERVER_PRIVATE_KEY>`, etc.) and **zero live secrets**. Actual provisioning is deferred strictly to **Group G (Phase 26)** under explicit owner approval.

## 1. Template Inventory

| Layer | Template Path | Target Version / Scope |
| --- | --- | --- |
| HTTPS Reverse Proxy | `infra/network/nginx/wifi-roam-tls.conf.template` | Nginx TLS 1.2/1.3, HSTS, `/api/internal/` blocked publicly, management/updater/Prometheus paths restricted to `<ADMIN_ALLOW_CIDR>` |
| Docker-Aware Firewall | `infra/network/firewall/nftables-wifi-roam.conf.template` | Linux `nftables` (`inet` filter + Docker bridge forward drop); zero public exposure of MariaDB (`3306`), Valkey (`6379`), FreeRADIUS (`1812/1813/3799`), Prometheus (`9090`), Uptime Kuma (`3001`) |
| VPN Server (WireGuard) | `infra/network/vpn/wireguard-server-wg0.conf.template` | Linux VPS `/etc/wireguard/wg0.conf` (`10.250.0.1/24`, `0600`) |
| Partner NAS (RouterOS v7) | `infra/network/vpn/mikrotik-v7-wireguard.rsc.template` | Native WireGuard tunnel + RADIUS over `10.250.0.1` + VPN-restricted CoA `3799/udp` |
| Partner NAS (RouterOS v6) | `infra/network/vpn/mikrotik-v6-ikev2-ipsec.rsc.template` | Approved IKEv2/IPsec AES-256/SHA256 alternative + RADIUS over `10.250.0.1` + IPsec-only CoA `3799/udp` |

## 2. Pre-Provisioning & Coexistence Rules (Group G)

1. Never apply templates to production routers without first exporting a full backup (`/system backup save` and `/export file=pre-wifiroam`).
2. Both RouterOS v7 and v6 templates are strictly additive — they do **not** alter existing local Hotspot users, local profiles, or WAN NAT rules.
3. Verify templates before provisioning:
   ```bash
   ./infra/network/verify-templates.sh
   ```

## 3. Safe Network Rollback

- **VPS Firewall**: Keep a second SSH session open and apply `nft -f` with a timed revert safety job (`at now + 5 minutes`) during initial Group G cutover; revert by restoring the previous `/etc/nftables.conf` and reloading `nftables`.
- **Nginx TLS**: Test with `nginx -t` before `systemctl reload nginx`; rollback by restoring the previous site symlink and reloading.
- **MikroTik Router**: Remove only the items tagged with `comment~"Wi-Fi Roam"` (`/radius/remove`, `/interface/wireguard/remove` or `/ip/ipsec/peer/remove`, and matching CoA filter rules) — local Hotspot service remains uninterrupted.
