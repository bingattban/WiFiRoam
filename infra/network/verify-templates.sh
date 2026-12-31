#!/usr/bin/env bash
# Wi-Fi Roam | تجوال واي فاي — Step 25.7 Secure Network Templates Verifier
# Non-destructive syntax, invariant, and synthetic native-parser verifier for HTTPS, nftables,
# WireGuard (v7), and IKEv2/strongSwan (v6) templates.

set -euo pipefail

NET_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

echo "=== Verifying Step 25.7 Secure Network Templates ==="

TLS_TPL="${NET_DIR}/nginx/wifi-roam-tls.conf.template"
NFT_TPL="${NET_DIR}/firewall/nftables-wifi-roam.conf.template"
WG_SRV="${NET_DIR}/vpn/wireguard-server-wg0.conf.template"
SWAN_SRV="${NET_DIR}/vpn/strongswan-ikev2-server.conf.template"
MT_V7="${NET_DIR}/vpn/mikrotik-v7-wireguard.rsc.template"
MT_V6="${NET_DIR}/vpn/mikrotik-v6-ikev2-ipsec.rsc.template"

for f in "${TLS_TPL}" "${NFT_TPL}" "${WG_SRV}" "${SWAN_SRV}" "${MT_V7}" "${MT_V6}"; do
  [[ -f "${f}" ]] || { echo "FAIL: Missing template ${f}" >&2; exit 1; }
done

# 1. Zero live keys or private secrets in templates
if grep -rnE "BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY|[A-Za-z0-9+/]{42,43}=" "${NET_DIR}/nginx" "${NET_DIR}/firewall" "${NET_DIR}/vpn"; then
  echo "FAIL: Potential live private key or WireGuard base64 key found in template!" >&2
  exit 1
fi
echo "OK: Zero live keys or secrets detected across all 6 templates."

# 2. Nginx TLS, nftables, and strongSwan balanced braces & Nginx invariants
grep -q "ssl_protocols TLSv1.2 TLSv1.3;" "${TLS_TPL}"
grep -q "location \^~ /api/internal/" "${TLS_TPL}"
grep -q "deny all;" "${TLS_TPL}"
python3 - "${TLS_TPL}" "${NFT_TPL}" "${SWAN_SRV}" <<'PY'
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
print("OK: Balanced braces verified for Nginx TLS, nftables, and strongSwan IKEv2 templates.")
PY

# 3. Firewall invariants: DB/Valkey/RADIUS/Monitoring dropped on WAN; RADIUS over VPN/IPsec; scoped CoA egress
grep -q 'iifname "<WAN_IFACE>" tcp dport { 3306, 6379, 8080, 9090, 3001 } drop' "${NFT_TPL}"
grep -q 'iifname "<WAN_IFACE>" udp dport { 1812, 1813, 3799 } drop' "${NFT_TPL}"
python3 - "${NFT_TPL}" <<'PYRULES'
import sys
text = open(sys.argv[1], encoding="utf-8").read()
chains = {name: text.split("chain " + name + " {", 1)[1].split("\n    }", 1)[0]
          for name in ("input", "forward", "output")}
forward = chains["forward"]
def require_rule(chain, rule):
    assert rule in chains[chain], "Missing scoped firewall rule: " + rule
require_rule("input", 'iifname "<VPN_IFACE>" ip daddr 10.250.0.1 udp dport { 1812, 1813 } ct state new accept')
require_rule("input", 'meta ipsec exists ip daddr 10.250.0.1 udp dport { 1812, 1813 } ct state new accept')
require_rule("forward", 'iifname "<VPN_IFACE>" oifname "br-*" ct status dnat ct original ip daddr 10.250.0.1 udp dport { 1812, 1813 } ct state new accept')
require_rule("forward", 'meta ipsec exists oifname "br-*" ct status dnat ct original ip daddr 10.250.0.1 udp dport { 1812, 1813 } ct state new accept')
for isolation in (
    'iifname "<VPN_IFACE>" oifname "<VPN_IFACE>" drop',
    'iifname "<VPN_IFACE>" rt ipsec exists drop',
    'meta ipsec exists oifname "<VPN_IFACE>" drop',
    'meta ipsec exists rt ipsec exists drop',
):
    require_rule("forward", isolation)
    assert forward.index(isolation) < forward.index("ct state established,related accept")
for bridge in ("br-*", "docker0"):
    allow_wg = f'iifname "{bridge}" oifname "<VPN_IFACE>" ip daddr 10.250.0.0/16 udp dport 3799 accept'
    allow_ipsec = f'iifname "{bridge}" rt ipsec exists ip daddr 10.250.0.0/16 udp dport 3799 accept'
    deny = f'iifname "{bridge}" udp dport 3799 drop'
    allow_wan = f'iifname "{bridge}" oifname "<WAN_IFACE>" accept'
    for rule in (allow_wg, allow_ipsec, deny, allow_wan):
        require_rule("forward", rule)
    assert forward.index(allow_wg) < forward.index(deny) < forward.index(allow_wan)
    assert forward.index(allow_ipsec) < forward.index(deny)
require_rule("output", 'oifname "<VPN_IFACE>" ip daddr 10.250.0.0/16 udp dport 3799 accept')
require_rule("output", 'rt ipsec exists ip daddr 10.250.0.0/16 udp dport 3799 accept')
require_rule("output", 'udp dport 3799 drop')
PYRULES
echo "OK: Firewall template enforces zero public DB/Valkey/RADIUS/monitoring exposure, VPN/IPsec RADIUS, and scoped CoA egress."

# 4. Version-specific RouterOS syntax, strongSwan v6 parity, strict /32 scope (no 0.0.0.0/0), and scoped rollback
grep -q "/interface/wireguard/add" "${MT_V7}"
grep -q "allowed-address=10.250.0.1/32" "${MT_V7}"
grep -q "Address = 10.250.0.1/32" "${WG_SRV}"
grep -q "AllowedIPs = <ROUTER_TUNNEL_IP>/32" "${WG_SRV}"
grep -q "address=<ROUTER_TUNNEL_IP>/32 network=10.250.0.1" "${MT_V7}"
python3 - "${MT_V7}" "${MT_V6}" <<'PYCOA'
import sys
for path, tunnel in zip(sys.argv[1:], ("in-interface=wg-wifiroam", "ipsec-policy=in,ipsec")):
    lines = open(path, encoding="utf-8").read().splitlines()
    drops = [i for i, line in enumerate(lines) if "action=drop protocol=udp dst-port=3799 dst-address=<ROUTER_TUNNEL_IP>/32 place-before=0" in line]
    allows = [i for i, line in enumerate(lines) if "action=accept protocol=udp dst-port=3799 src-address=10.250.0.1 dst-address=<ROUTER_TUNNEL_IP>/32" in line and tunnel in line and "place-before=0" in line]
    assert len(drops) == len(allows) == 1 and drops[0] < allows[0], "CoA rules must prepend scoped deny then tunneled accept: " + path
PYCOA
grep -q "/radius/incoming/set accept=yes port=3799" "${MT_V7}"
grep -q "SCOPED ROLLBACK" "${MT_V7}"
grep -q "/ip ipsec profile add" "${MT_V6}"
grep -q "exchange-mode=ike2" "${MT_V6}"
grep -q "Bypass NAT for IPsec RADIUS" "${MT_V6}"
grep -q "/radius incoming set accept=yes port=3799" "${MT_V6}"
grep -q "SCOPED ROLLBACK" "${MT_V6}"
grep -q "local_ts = 10.250.0.1/32" "${SWAN_SRV}"
grep -q "remote_ts = <ROUTER_TUNNEL_IP>/32" "${SWAN_SRV}"
grep -q "aes256-sha256-modp2048" "${SWAN_SRV}"
if grep -q "wireguard" "${MT_V6}"; then
  echo "FAIL: RouterOS v6 template must not reference unsupported WireGuard commands." >&2
  exit 1
fi
if grep -rnE "0\.0\.0\.0/0|::/0" "${NET_DIR}/vpn" | grep -vE "^[^:]+:[0-9]+:[[:space:]]*#"; then
  echo "FAIL: VPN templates must NEVER route default subscriber Internet traffic (0.0.0.0/0 or ::/0)." >&2
  exit 1
fi
echo "OK: RouterOS v7 (WireGuard), v6 (IKEv2/IPsec), and strongSwan central gateway invariants passed."

# 5. Synthetic rendering + native parser checks (nft --check / nginx -t) when binaries are installed
tmp_render="$(mktemp -d /tmp/wr-net-verify.XXXXXX)"
trap 'rm -rf "${tmp_render}"' EXIT

sed \
  -e 's/<WAN_IFACE>/eth0/g' \
  -e 's/<VPN_IFACE>/wg0/g' \
  -e 's/<SSH_PORT>/2222/g' \
  -e 's/<WG_PORT>/51820/g' \
  -e 's|<ADMIN_ALLOW_CIDR>|203.0.113.10/32|g' \
  "${NFT_TPL}" > "${tmp_render}/nftables.conf"

if grep -qE '<[A-Z0-9_]+>' "${tmp_render}/nftables.conf"; then
  echo "FAIL: Unresolved placeholder remained in rendered nftables.conf" >&2
  exit 1
fi

if command -v nft >/dev/null 2>&1; then
  if [[ "${GITHUB_ACTIONS:-}" == true && "${RUNNER_ENVIRONMENT:-}" == github-hosted ]]; then
    sudo -n nft -c -f "${tmp_render}/nftables.conf"
  else
    nft -c -f "${tmp_render}/nftables.conf"
  fi
  echo "OK: Native nft --check passed on rendered synthetic nftables config."
else
  echo "INFO: Native nft binary not installed in this environment (skipped; runs in Linux CI)."
fi

if command -v nginx >/dev/null 2>&1 && command -v openssl >/dev/null 2>&1; then
  openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=roam.test.invalid" \
    -keyout "${tmp_render}/privkey.pem" -out "${tmp_render}/fullchain.pem" >/dev/null 2>&1
  sed \
    -e 's/<APP_DOMAIN>/roam.test.invalid/g' \
    -e "s|<TLS_CERT_PATH>|${tmp_render}/fullchain.pem|g" \
    -e "s|<TLS_KEY_PATH>|${tmp_render}/privkey.pem|g" \
    -e 's|<ADMIN_ALLOW_CIDR>|203.0.113.10/32|g' \
    "${TLS_TPL}" > "${tmp_render}/site.conf"
  cat > "${tmp_render}/nginx.conf" <<NGX
pid ${tmp_render}/nginx.pid;
error_log ${tmp_render}/error.log;
events {}
http {
  access_log ${tmp_render}/access.log;
  include ${tmp_render}/site.conf;
}
NGX
  if [[ "${GITHUB_ACTIONS:-}" == true && "${RUNNER_ENVIRONMENT:-}" == github-hosted ]]; then
    sudo -n nginx -t -c "${tmp_render}/nginx.conf" -p "${tmp_render}/"
  else
    nginx -t -c "${tmp_render}/nginx.conf" -p "${tmp_render}/"
  fi
  echo "OK: Native nginx -t passed on rendered synthetic TLS config."
else
  echo "INFO: Native nginx binary not installed in this environment (skipped; runs in Linux CI)."
fi

echo "NETWORK_TEMPLATES_VERIFICATION_PASS"
