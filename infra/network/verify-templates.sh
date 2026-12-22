#!/usr/bin/env bash
# Wi-Fi Roam | تجوال واي فاي — Step 25.7 Secure Network Templates Verifier
# Non-destructive syntax & invariant verifier for HTTPS, nftables, WireGuard (v7), and IKEv2 (v6) templates.

set -euo pipefail

NET_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

echo "=== Verifying Step 25.7 Secure Network Templates ==="

TLS_TPL="${NET_DIR}/nginx/wifi-roam-tls.conf.template"
NFT_TPL="${NET_DIR}/firewall/nftables-wifi-roam.conf.template"
WG_SRV="${NET_DIR}/vpn/wireguard-server-wg0.conf.template"
MT_V7="${NET_DIR}/vpn/mikrotik-v7-wireguard.rsc.template"
MT_V6="${NET_DIR}/vpn/mikrotik-v6-ikev2-ipsec.rsc.template"

for f in "${TLS_TPL}" "${NFT_TPL}" "${WG_SRV}" "${MT_V7}" "${MT_V6}"; do
  [[ -f "${f}" ]] || { echo "FAIL: Missing template ${f}" >&2; exit 1; }
done

# 1. Zero live keys or private secrets in templates
if grep -rnE "BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY|[A-Za-z0-9+/]{42,43}=" "${NET_DIR}/nginx" "${NET_DIR}/firewall" "${NET_DIR}/vpn"; then
  echo "FAIL: Potential live private key or WireGuard base64 key found in template!" >&2
  exit 1
fi
echo "OK: Zero live keys or secrets detected across all 5 templates."

# 2. Nginx TLS template invariants & balanced braces
grep -q "ssl_protocols TLSv1.2 TLSv1.3;" "${TLS_TPL}"
grep -q "location \^~ /api/internal/" "${TLS_TPL}"
grep -q "deny all;" "${TLS_TPL}"
python3 - "${TLS_TPL}" "${NFT_TPL}" <<'PY'
import sys
for path in sys.argv[1:]:
    text = open(path, encoding='utf-8').read()
    depth = 0
    for ch in text:
        if ch == '{':
            depth += 1
        elif ch == '}':
            depth -= 1
            if depth < 0:
                raise SystemExit(f"Unbalanced closing brace in {path}")
    if depth != 0:
        raise SystemExit(f"Unbalanced braces (depth={depth}) in {path}")
print("OK: Balanced braces verified for Nginx TLS and nftables templates.")
PY

# 3. Firewall invariants: DB/Valkey/RADIUS/Monitoring explicitly dropped on WAN
grep -q 'iifname "<WAN_IFACE>" tcp dport { 3306, 6379, 8080, 9090, 3001 } drop' "${NFT_TPL}"
grep -q 'iifname "<WAN_IFACE>" udp dport { 1812, 1813, 3799 } drop' "${NFT_TPL}"
grep -Fq 'iifname "<VPN_IFACE>" ip saddr <VPN_SUBNET_CIDR> ip daddr <RADIUS_TUNNEL_IP> udp dport { 1812, 1813 } ct state new accept' "${NFT_TPL}"
grep -Fq 'ct status dnat ct original ip daddr <RADIUS_TUNNEL_IP> udp dport { 1812, 1813 }' "${NFT_TPL}"
grep -Fq 'iifname "<EDGE_BRIDGE>" oifname "<EDGE_BRIDGE>" accept' "${NFT_TPL}"
grep -Fq 'iifname "<INTERNAL_BRIDGE>" oifname "<INTERNAL_BRIDGE>" accept' "${NFT_TPL}"
grep -Fq 'iifname "<EDGE_BRIDGE>" oifname "<VPN_IFACE>" ip daddr <VPN_SUBNET_CIDR> udp dport 3799' "${NFT_TPL}"
echo "OK: Firewall template contains explicit isolation and VPN-only RADIUS rules (static inspection, not a packet test)."

# 4. Version-specific RouterOS syntax checks (v7 WireGuard vs v6 IKEv2)
grep -q "/interface/wireguard/add" "${MT_V7}"
grep -Fq 'dst-address=<RADIUS_TUNNEL_IP>/32 gateway=wg-wifiroam' "${MT_V7}"
grep -Fq 'allowed-address=<RADIUS_TUNNEL_IP>/32' "${MT_V7}"
grep -Fq 'Address = <RADIUS_TUNNEL_IP>/<VPN_PREFIX_LENGTH>' "${WG_SRV}"
grep -Fq 'AllowedIPs = <ROUTER_TUNNEL_IP>/32' "${WG_SRV}"
grep -q "/ip ipsec profile add" "${MT_V6}"
grep -q "exchange-mode=ike2" "${MT_V6}"
grep -Fq 'remote-id=fqdn:<SERVER_FQDN_ID>' "${MT_V6}"
grep -Fq 'dst-address=<RADIUS_TUNNEL_IP>/32' "${MT_V6}"
# A template must not change global CoA/firewall state or route customer Internet.
if grep -Ei '^/radius[/ ]incoming|^/ip[/ ]firewall|0\.0\.0\.0/0|::/0' "${MT_V7}" "${MT_V6}"; then
  echo "FAIL: Unreviewed global mutation or default route." >&2; exit 1
fi
grep -Fq 'location = /api/internal { return 403; }' "${TLS_TPL}"
grep -Fq 'location = /api/v1/admin/system/updates {' "${TLS_TPL}"
if grep -Fq '$proxy_add_x_forwarded_for' "${TLS_TPL}"; then
  echo "FAIL: Client-supplied forwarded chain is retained at direct edge." >&2; exit 1
fi
if grep -q "wireguard" "${MT_V6}"; then
  echo "FAIL: RouterOS v6 template must not reference unsupported WireGuard commands." >&2
  exit 1
fi
echo "OK: RouterOS v7 (WireGuard) and v6 (IKEv2/IPsec) version-specific static invariants passed; device parser and field qualification pending."

echo "NETWORK_TEMPLATES_VERIFICATION_PASS"
