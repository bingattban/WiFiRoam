# Wi-Fi Roam (تجوال واي فاي) — Step 027 Physical RouterOS v6/v7 Multi-Network Lab Plan

- **Step:** `027 / 029` (`Physical RouterOS v6 v7 Multi Network Lab`)
- **Qualification Status:** **`BLOCKED` (No Physical RouterOS v6/v7 Hardware or Owner-Authorized Lab Available Offline)**
- **Governance Rule:** No CHR, `radclient`, or mock adapter may certify physical MikroTik hardware. No wildcard RouterOS v6/v7 compatibility claim is permitted beyond exact tested model/patch/profile/storage combinations.
- **Safety Defaults Verified:** `hotspot_login_pages.discovery_enabled = false`, `deployment_enabled = false`, `deployment_field_qualified = false`.
- **Topology Labels Notice:** Place labels such as Suywiri, Ghayl bin Yamin, Tarim, and Mukalla are illustrative example labels only and are **not** presumed actual hosts or authorized targets.

## 1. Mandatory Pre-Lab Owner Authorization & Prerequisites
1. Written owner authorization, maintenance/rollback window, and named lab participants.
2. Isolated physical representative/minimum-supported RouterOS **v6** (`6.49.x`) and **v7** (`7.15+`) devices (never live production partner routers).
3. Assigned private `/32` VPN tunnel addresses (`10.250.0.0/16`, excluding `10.250.0.1/32`), isolated staging FreeRADIUS + Laravel + MariaDB 10.11.19 server, and pre-lab `/export file=pre-wifi-roam-backup` + immutable HotSpot directory backup.

## 2. Lab Execution Matrix (4 Mandatory Stages)
1. **VPN, FreeRADIUS, Rotation, CGNAT/Starlink & Local Coexistence**:
   - Apply RouterOS v6 IKEv2 and v7 WireGuard templates + per-NAS `/32` FreeRADIUS config.
   - Verify idempotent reapply, reboot persistence, peer/secret rotation + old credential rejection, and trusted host contact observation (`wifi-roam:ingest-trusted-device-return`).
   - Exercise CGNAT/Starlink WAN drop/reconnect and verify 100% local user login + local NAT internet breakout remain untouched with zero public management exposure.
2. **Multi-Network Roaming Card, CoA & Financial/Quota Conservation**:
   - Authenticate the same fictional roaming card across `>= 2` independent physical networks.
   - Verify quota/time/expiry enforcement, `Start`/`Interim-Update` (300s)/`Stop`, 64-bit counter wrap (>4 GiB), CoA `Disconnect-ACK`/`NAK`/loss, delayed/duplicate packets, and simultaneous access protection.
   - Independently verify usage, double-entry ledger, commission split, and partner payables across networks with zero double spend and zero subscriber internet transit through the central VPS.
3. **HotSpot Login Page Discovery, Safe Deployment, Crash Recovery & Rollback**:
   - Capture byte-exact original binary manifest, test maximum file sizes/paths, persistent `flash/` vs volatile storage across reboot, and read-only API-SSL credential scope.
   - Execute stage -> activate -> independent read-back -> real captive-portal login probe; test partial write/worker kill recovery (`RECOVERY_REQUIRED`) and canary halt on failure; execute `RESTORE_ORIGINAL` and verify SHA-256 byte equality and local auth.
   - Leave `LOCAL_RADIUS` / `USER_MANAGER` blocked/unmutated unless explicitly qualified on physical hardware.
4. **Sanitized Evidence & P0 Stop/Rollback Rule**:
   - Record non-secret RouterOS model/patch version, source SHA, config diff/SHA-256, packet outcomes (zero secrets/PII), counter & financial reconciliation totals, and operator sign-off.
   - Any P0 failure triggers immediate stop and rollback (`RESTORE_ORIGINAL` + RouterOS rollback script); re-run affected cases after root-cause fix. No public pilot without Step `029`.
