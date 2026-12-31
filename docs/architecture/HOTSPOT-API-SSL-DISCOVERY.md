# RouterOS API-SSL discovery — candidate operating contract

**Disabled by default / not field-qualified.** This read-only connector does not enable HotSpot writes, deployment, restoration, or router-side automatic enrollment.

## Enrollment and containment (authorized lab only)

1. Confirm explicit management consent, the device ID, active partner/network router ownership, the private assigned NAS VPN address, and the exact profile-specific persistent directory. No shared directories or ambiguous overrides.
2. Provision an individually enrolled RouterOS management account with only the permissions needed for the approved read-only inventory; disallow configuration writes and restrict the API-SSL service to the management interface/source. Keep this account separate from RADIUS, HotSpot subscribers, and deployment credentials. Verify the account and permissions on the actual device; do not assume a role name proves its privileges.
3. Issue/enroll a valid certificate with the exact management IPv4 identity and record its lowercase 64-character SHA-256 fingerprint over an independently verified channel. No TOFU, anonymous TLS, insecure API fallback or DNS-selected endpoints. Certificate/pin changes require controlled re-enrollment.
4. Ensure OS/container routing and firewall egress permit management connections only to admitted VPN IPs on TCP 8729 via the management tunnel. A database tunnel status is administrative evidence, **not** an observed network route or handshake. The connector checks the peer certificate but cannot itself enforce the host routing table.
5. Mount a dedicated, root-controlled directory read-only into the app container through an operator-reviewed local Compose override; no automatic mount or production deployment change is included. All ancestor directories must be trusted. Use root:application-group ownership and typically directory mode 0750 and file mode 0640/0440. Never put credentials in Git, webroot, logs, user-facing APIs, or public environment templates. Protect and rotate enrollments independently. Each numeric router ID has one private JSON file named `<router-id>.json` with these keys:
   - `nas_identifier`, `vpn_ip`, `identity` (actual RouterOS system identity).
   - `username`, `password` (unique management account).
   - `certificate_sha256` (verified certificate fingerprint).
   - `profiles` (mapping of approved profile names to exact persistent directory paths).
6. Only after app environments, CI gates, and lab routing/permissions pass: configure `WIFI_ROAM_HOTSPOT_CREDENTIAL_DIR` to the mounted container path and `WIFI_ROAM_HOTSPOT_DISCOVERY_ENABLED=true` in the private app environment; reload configuration through the existing deployment process. Keep false in production until field qualification is accepted. Disable to return to fail-closed behavior.

## Known support limits

- Candidate uses RouterOS API-SSL login/sentence framing and restricted `/file/print` contents reads. Some RouterOS releases limit/omit content reads or expose file metadata differently. Exact byte-length mismatch, unsupported or missing properties, unknown file types, absent directory root, unsupported version, or inability to read any original asset is an error, not a successful partial snapshot. No claim that all V6/V7 files of up to 2 MiB are retrievable. A version-appropriate chunked reader or separately approved safe transfer may be needed after lab evidence.
- Only explicitly observed `use-radius=false/no` is currently classified as HOTSPOT_USERS. LOCAL_RADIUS and USER_MANAGER require independent evidence and remain blocked for this connector. No modification of local HotSpot authentication or RADIUS integration.
- Directory persistence is independently enrolled by the operator; device inventory alone does not establish reboot persistence. Two successful reads detect observed changes, not all possible concurrent changes or changes after discovery. Physical lab tests including restart and permission revocation remain mandatory.
- The bounded synchronous API is not a throughput or availability guarantee. Discovery failures must not be treated as outage or changes to AAA. Larger inventories need an approved transfer/streaming design.

References for protocol and behavior: official MikroTik RouterOS API and Files documentation (https://help.mikrotik.com/docs/spaces/ROS/pages/47579160/API and https://help.mikrotik.com/docs/spaces/ROS/pages/2555971/Files). The candidate must be verified on the supported minimum and representative actual releases; documentation is not hardware evidence.
