# Wi-Fi Roam | تجوال واي فاي — Phase 25 Upgrade, Rollback & Recovery Qualification Report (Steps 25.7–25.8)

**Date (UTC):** 2026-12-19  
**Environment:** Disposable automated Linux/MariaDB `10.11.19` lab (`PHP 8.2.37`, `Node v18.20.4`) — **no production VPS purchased or modified**.  
**Scope:** Step `25.7` (Secure Network Templates) and Step `25.8` (Complete Upgrade, Failure Injection, Rollback & Recovery Qualification with Existing Synthetic Data; A41).

---

## 1. Step 25.7 — Secure Network Templates Verification

Executed `./infra/network/verify-templates.sh` across all 5 templates under `infra/network/`:
- `infra/network/nginx/wifi-roam-tls.conf.template`
- `infra/network/firewall/nftables-wifi-roam.conf.template`
- `infra/network/vpn/wireguard-server-wg0.conf.template`
- `infra/network/vpn/mikrotik-v7-wireguard.rsc.template`
- `infra/network/vpn/mikrotik-v6-ikev2-ipsec.rsc.template`

**Verified Results (`NETWORK_TEMPLATES_VERIFICATION_PASS`):**
- Zero live private keys, WireGuard base64 keys, or secrets present.
- Balanced braces and TLS 1.2/1.3 + `/api/internal/` public deny + `<ADMIN_ALLOW_CIDR>` management path rules verified.
- Docker-aware `nftables` explicitly drops WAN ingress to MariaDB (`3306`), Valkey (`6379`), FreeRADIUS (`1812/1813/3799`), Prometheus (`9090`), and Uptime Kuma (`3001`), permitting RADIUS strictly over `<VPN_IFACE>`.
- Version-specific RouterOS checks pass: v7 uses native WireGuard (`/interface/wireguard/add`), while v6 uses approved IKEv2/IPsec (`exchange-mode=ike2`) with zero unsupported WireGuard references.
- **Group G Status (`FIELD-PENDING`)**: Live VPS/router provisioning remains deferred to Phase 26 under owner approval.

---

## 2. Step 25.8 — Disposable Clean-Install, Backup & Isolated Restore Drill

Executed against disposable MariaDB `10.11.19` databases (`wifi_roam_qual_25_8` and `wifi_roam_qual_25_8_restored`), then cleaned up completely:

| Stage | Command / Entry Point | Measured Result |
| --- | --- | --- |
| Clean-Install Migration & Role Seed | `php artisan migrate --force` + `RoleAndPermissionSeeder` | **`750 ms`**, `62` tables created |
| Encrypted Pre-Update Backup | `./backup.sh` (AES-256-CBC PBKDF2 + off-server sync) | **`689 ms`**, `12,992` bytes, `encrypted=true`, `off_server_synced=true`, `sha256=e64b94899def38d6183ef4b2a611a25b796656fb2d1a938ce0e9cce41c8bbfbb` |
| Isolated Restore | `./restore.sh <encrypted_backup>` into `wifi_roam_qual_25_8_restored` | **`761 ms`**, `RESTORE_OK`, `62` tables restored |
| Post-Restore Reconciliation | `php artisan wifi-roam:verify-recovery-state --lock-open-sessions` | **`RECOVERY_INTEGRITY_PASS`** (`0` imbalanced entries, `0` quota violations, `0` archive SHA-256 mismatches) |

---

## 3. Step 25.8 — Synthetic Existing-Data Upgrade, Failure Injection & Recovery Qualification

Verified by `backend/tests/Feature/Phase25Part3UpgradeAndRecoveryQualificationTest.php` (`38 assertions`) against live MariaDB `10.11.19`:

1. **Clean-Install Protected Bootstrap**: `ProductionBootstrapService` created the first `super_admin` with a generated `0600` password file and zero static passwords.
2. **Existing Synthetic Dataset**: Provisioned Partner, Network, Router (`V7`), `10 GB` Package/Voucher, approved Tariff (`100.0000 YER/GB`), Platform Commission Rule (`20.0000%`), open `AccountingPeriod`, active `RoamingSession`, `3,000,000,000` bytes (`3 GB`) `AcceptedUsageRecord`, and posted balanced double-entry `journal_entries` via `UsageBillingService::processPendingOutbox()`.
3. **Panel-Triggered Supported Upgrade (`1.0.0-alpha.1` -> `1.0.0-alpha.2`)**: Passed (`HTTP 200`), preserving exact `confirmed_bytes_consumed = 3,000,000,000` and exact `journal_entries` count with zero repeated grants or posts.
4. **Injected Migration Failure (`1.0.0-alpha.2` -> `1.0.0-alpha.3`)**: Halted safely (`HTTP 500`), preserved active version at `1.0.0-alpha.2`, preserved all persistent records, and engaged `wifi_roam:recovery_grant_hold`.
5. **Intervening Activity & Approved Schema Recovery**:
   - Blind `SCHEMA_RECOVERY` denied (`HTTP 409 ROLLBACK_DENIED_INTERVENING_ACTIVITY`).
   - Approved `SCHEMA_RECOVERY` locked the open `ACTIVE` session to `UNCERTAIN` and blocked new RADIUS authorizations (`HTTP 401` / `RECOVERY_RECONCILIATION_REQUIRED`).
   - `POST /api/v1/admin/system/updates/reconcile-release-hold` passed `RecoveryReconciliationService`, releasing the hold only after verifying `0` imbalanced journals, `0` quota invariant violations, `0` archive SHA-256 mismatches, and `3,000,000,000` bytes spent preserved.

---

## 4. `OD-20261220-HOTSPOT` (`LP-03`–`LP-05`) & `v1.4` Qualification Boundaries

- **Two Real On-Disk Versioned Artifacts + Login Page Management Preservation**: `Phase25Part3UpgradeAndRecoveryQualificationTest::test_two_real_versioned_artifacts_preserve_login_page_baselines_jobs_and_reject_implicit_device_mutations()` exercises two real on-disk artifacts (`1.0.0-alpha.2`, `1.0.0-alpha.3`) with `require_disk_artifact_verification=true`, asserts fail-closed rejection of `auto_deploy_login_pages=true` (`IMPLICIT_LOGIN_PAGE_DEPLOY_FORBIDDEN`) and `rollback_router_login_pages=true` (`DEVICE_PAGE_ROLLBACK_MUST_BE_SEPARATE`), and verifies exact preservation of `router_hotspot_profiles` (desired vs. observed release/hash, `button_visible`), `router_page_snapshots` (`ORIGINAL_BASELINE` + `PRE_OPERATION`), and `login_page_deployment_jobs` (`VERIFIED` + `AWAITING_VERIFICATION`). *(Fresh PHPUnit execution on live MariaDB pending GitHub `Linux Core CI` run.)*
- **External Google Drive OAuth 2.0 Recovery Proof (`PENDING_EXTERNAL_QUALIFICATION`)**: Local encrypted backup/restore/reconciliation proof is NOT counted as live Google Drive provider certification. Full Google Drive upload/download/decryption/reconciliation qualification remains explicitly pending until an authorized test Google Drive account, OAuth 2.0 credentials, and independent recovery key are exercised in the disposable Linux lab.
