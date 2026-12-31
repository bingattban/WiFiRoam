#!/bin/sh
# Only the Docker bridge's host endpoint can supply the trusted client address.
# The published HTTP port is bound to loopback; the host TLS proxy overwrites
# incoming forwarded headers. Other containers/LAN clients remain untrusted.
set -eu
gateway="$(ip -4 route show default | awk 'NR == 1 && $1 == "default" && $2 == "via" { print $3 }')"
case "$gateway" in
    ''|*[!0-9.]*) echo "Unable to discover IPv4 bridge gateway" >&2; exit 1 ;;
esac
cat > /etc/nginx/conf.d/00-trusted-host-proxy.conf <<EOF
set_real_ip_from $gateway/32;
real_ip_header X-Real-IP;
real_ip_recursive off;
geo \$realip_remote_addr \$wifi_roam_host_proxy {
    default 0;
    $gateway/32 1;
}
EOF
