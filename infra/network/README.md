# Step 25.7 — network template qualification boundary

The templates are reference inputs, never an installer or automatic router mutation.
Do not import them on a working router. Phase 26 requires separately approved values,
configuration backup, reviewed changes and a rollback plan. No live credentials in Git.

## Host and RouterOS v7

- Use unique approved NAS /32 addresses; choose the central tunnel IP and prefix,
  avoid overlap with partner LANs, Docker networks, and existing routes.
- Set the same central address in WireGuard, the router peer/host route and
  `WG_BIND_IP`. Match the approved NAS subnet to `WIFI_ROAM_WG_SUBNET` (do not
  assume the existing Compose example subnet matches a chosen tunnel range).
  Require per-NAS secret/configuration mapping and source identity before admitting
  independent partner routers. The current subnet-wide FreeRADIUS client is not
  proof of per-router provisioning or physical compatibility.
- Resolve exact distinct Compose bridge names on the target host using
  `docker network inspect`. The nftables template restricts the forward path,
  including post-DNAT RADIUS ingress and central Disconnect-Request egress.
  It is an additive table; never flush Docker or existing firewall tables.
- Use the host reverse proxy with TLS and direct client IP attribution. Keep
  HTTP application ingress loopback-only. An additional trusted proxy requires a
  separately reviewed real-IP trust configuration.
- Record known-good host firewall, tunnel, and router configuration before
  activation. Check parser, perform timed/reversible rollout from independent
  access, and verify HTTP, intra-Compose DB, RADIUS/auth/acct and Disconnect,
  blocked WAN ports and unchanged partner local Internet/vouchers.
- CoA listener and input firewall are shared router state; no template import
  activates them. Review existing authorized senders, approve only scoped
  changes, verify rule order, and restore original listener/rules if needed.

## RouterOS v6

The v6 policy-based IKEv2 template is a reference, not a qualified v6 deployment.
The interface-based WG host firewall is not a policy-based IPsec firewall.
Require an independently validated server-side IKEv2 gateway, authenticated
identities/strong independent secret or approved certificate profile, explicit
local /32 address, matching traffic selectors, NAT exemptions and encrypted
bidirectional firewall controls. Test v6 separately; do not enable RADIUS or
global CoA until these requirements are demonstrated on the exact model/version.

References:
- https://docs.docker.com/engine/network/packet-filtering-firewalls/
- https://docs.docker.com/engine/network/firewall-nftables/
- https://help.mikrotik.com/docs/spaces/ROS/pages/11993097/IPsec
- https://help.mikrotik.com/docs/spaces/ROS/pages/69664792/WireGuard

Local static checks are not device syntax, packet-flow, production or external
provider evidence. Full Step 25.7 acceptance remains pending the missing v6
gateway profile and appropriate lab validation.

Core CI renders synthetic values and uses `nginx -t` and `nft --check` inside a fresh network namespace; no service activation or firewall application. This does not replace packet-flow or router qualification.
