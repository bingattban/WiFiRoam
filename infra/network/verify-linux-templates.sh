#!/usr/bin/env bash
# Real parsers, disposable GitHub runner only; no firewall application or nginx start.
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${WR_RUN_NETWORK_PARSER_TEST:-}" == true ]] || {
  echo 'Refusing native parser check outside explicitly opted-in disposable CI.' >&2; exit 1;
}
NET_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
umask 077
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=roam.test \
  -keyout "$work/key.pem" -out "$work/cert.pem" >/dev/null 2>&1
sed -e 's|<APP_DOMAIN>|roam.test|g' -e "s|<TLS_CERT_PATH>|$work/cert.pem|g" \
  -e "s|<TLS_KEY_PATH>|$work/key.pem|g" -e 's|<ADMIN_ALLOW_CIDR>|192.0.2.10/32|g' \
  "$NET_DIR/nginx/wifi-roam-tls.conf.template" > "$work/edge.conf"
printf 'error_log stderr;\npid %s/nginx.pid;\nevents {}\nhttp { access_log off; include %s/edge.conf; }\n' "$work" "$work" > "$work/nginx.conf"
nginx -t -p "$work/" -c "$work/nginx.conf"
sed -e 's|<WAN_IFACE>|wrwan|g' -e 's|<VPN_IFACE>|wrvpn|g' \
  -e 's|<SSH_PORT>|22|g' -e 's|<WG_PORT>|51820|g' \
  -e 's|<ADMIN_ALLOW_CIDR>|192.0.2.10/32|g' \
  -e 's|<VPN_SUBNET_CIDR>|10.250.0.0/24|g' -e 's|<RADIUS_TUNNEL_IP>|10.250.0.1|g' \
  -e 's|<EDGE_BRIDGE>|wredge|g' -e 's|<INTERNAL_BRIDGE>|wrinternal|g' \
  "$NET_DIR/firewall/nftables-wifi-roam.conf.template" > "$work/firewall.nft"
# No kernel change: isolated network namespace plus nft check-only mode.
sudo unshare --net "$(command -v nft)" --check --file "$work/firewall.nft"
echo 'LINUX_NETWORK_TEMPLATE_PARSERS_PASS (not packet-flow or device acceptance)'
