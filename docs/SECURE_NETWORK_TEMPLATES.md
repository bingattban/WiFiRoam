# Wi-Fi Roam | تجوال واي فاي — Secure Network Templates & Rollback Guide (Step 25.7)

All templates under `infra/network/` contain **placeholders only** (`<APP_DOMAIN>`, `<VPS_PUBLIC_IP>`, `<ADMIN_ALLOW_CIDR>`, `<SERVER_PRIVATE_KEY>`, etc.) and **zero live secrets**. Actual provisioning is deferred strictly to **Group G (Phase 26)** under explicit owner approval.

## 1. Template Inventory

| Layer | Template Path | Target Version / Scope |
| --- | --- | --- |
| HTTPS Reverse Proxy | `infra/network/nginx/wifi-roam-tls.conf.template` | Nginx TLS 1.2/1.3, HSTS, `/api/internal/` blocked publicly, management/updater/Prometheus paths restricted to `<ADMIN_ALLOW_CIDR>` |
| Docker-Aware Firewall | `infra/network/firewall/nftables-wifi-roam.conf.template` | Linux `nftables` (`inet` filter + Docker bridge forward drop); zero public exposure of MariaDB (`3306`), Valkey (`6379`), FreeRADIUS (`1812/1813/3799`), Prometheus (`9090`), Uptime Kuma (`3001`) |
| VPN Server (WireGuard) | `infra/network/vpn/wireguard-server-wg0.conf.template` | Linux VPS `/etc/wireguard/wg0.conf` (`10.250.0.1/32`, `0600`) |
| Partner NAS (RouterOS v7) | `infra/network/vpn/mikrotik-v7-wireguard.rsc.template` | Native WireGuard tunnel + RADIUS over `10.250.0.1` + VPN-restricted CoA `3799/udp` |
| Partner NAS (RouterOS v6) | `infra/network/vpn/mikrotik-v6-ikev2-ipsec.rsc.template` | Approved IKEv2/IPsec AES-256/SHA256 alternative + RADIUS over `10.250.0.1` + IPsec-only CoA `3799/udp` |

## 2. Pre-Provisioning & Coexistence Rules (Group G)

1. Never apply templates to production routers without first exporting a full backup (`/system backup save` and `/export file=pre-wifiroam`).
2. Both RouterOS v7 and v6 templates are strictly additive — they do **not** alter existing local Hotspot users, local profiles, or WAN NAT rules.
3. The approved NAS allocation is 10.250.0.0/16; each peer is an individually admitted /32. The WireGuard interface uses the central /32 and peer routes, not a connected /16, so IPsec destinations remain separate. CoA egress retains its existing VPN/IPsec-only UDP 3799 scope across this pool. Custom CoA ports in the API require a separately reviewed host policy; the supplied firewall does not qualify custom ports.
4. Before enabling the global RouterOS CoA listener, review existing local RADIUS settings, consent and the exact input filter order. The managed rules deny other sources to the NAS VPN /32 only, preserve local-address CoA policy, and deny central-IP spoofing outside the VPN. Do not apply to a live device until qualified.
5. Verify templates before provisioning:
   ```bash
   ./infra/network/verify-templates.sh
   ```

## 3. Safe Network Rollback

- **VPS Firewall**: Keep a second SSH session open and apply `nft -f` with a timed revert safety job (`at now + 5 minutes`) during initial Group G cutover; revert by restoring the previous `/etc/nftables.conf` and reloading `nftables`.
- **Nginx TLS**: Test with `nginx -t` before `systemctl reload nginx`; rollback by restoring the previous site symlink and reloading.
- **MikroTik Router**: Remove only the items tagged with `comment~"Wi-Fi Roam"` (`/radius/remove`, `/interface/wireguard/remove` or `/ip/ipsec/peer/remove`, and matching CoA filter rules) — local Hotspot service remains uninterrupted.

## 4. Grant Admission and Upgrade Notes

- New NAS enrollment, connector generation, desired FreeRADIUS clients, and read-only management use the documented NAS pool; the central address, network address and broadcast address are not NAS allocations. Do not silently renumber existing routers or delete accounting records. Inventory legacy exceptions before a live upgrade. An invalid active client prevents generation publication until corrected; it is not proof of a daemon reload.
- Production RADIUS authorization requires the authenticated NAS source address and the matching admitted tunnel record under the router transaction lock, even if the configuration opt-in is off. Non-production synthetic labs may enable `WIFI_ROAM_RADIUS_REQUIRE_ADMITTED_TUNNEL=true` to exercise the same gate. An admitted record is administrative eligibility, not a live handshake or a verified daemon credential generation.
- Authorization retries retain the original time grant deadline; no second reservation is created. Invalid/revoked tunnel admission does not release quota or reject a correctly correlated late Accounting-Stop solely because of the tunnel status. CoA dispatch must target the router and partner that own the session; no automatic historical rewrite.
- Remaining field gates: authoritative WireGuard peer admission/PSK and IKE endpoint identities, actual FreeRADIUS daemon credential generation and rotation/revocation, native routing and firewall verification, RouterOS v6/v7 coexistence and reconnect behavior, and exact session-generation evidence on recovery. Do not treat successful template generation or synthetics as physical router qualification.
