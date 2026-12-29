# Wi-Fi Roam (تجوال واي فاي) — Security & Hardening Review Report

**Phase:** 23 — Hardening & Security Review  
**Date:** 2026-12-19 (UTC)  
**Branch:** `feat/group-f-phases-23-25`  
**Scope:** Software baseline across Groups A–F (Phases 00–25)

---

## 1. Security Controls Verified in Automated Tests (Live MariaDB 10.11.19)

| Control / Invariant | Verification Mechanism | Status |
| :--- | :--- | :--- |
| **Authentication & Token Hygiene (`A13`, `A42`)** | Sanctum bearer tokens on protected routes; direct guest voucher lookup (`/api/v1/public/vouchers/status`) strictly scoped to read-only status fields without requiring a customer account. | `VERIFIED` |
| **Strict Voucher Credential Modes (`A13`)** | `QuotaRoamingEngine::authorize` validates `CODE_ONLY`, `EQUAL_CREDENTIALS`, and `DISTINCT_CREDENTIALS` using `hash_equals` on decrypted verifiers; empty-password bypass rejected for equal/distinct modes. | `VERIFIED` |
| **Internal FreeRADIUS Gateway Auth** | `/api/internal/radius/authorize` and `/api/internal/radius/accounting` enforce `X-Radius-Internal-Token` comparison. | `VERIFIED` |
| **Server-Side Tenant Isolation (`A41`)** | `PartnerScopeController`, `PartnerNetworkController`, `FinanceSettlementController`, and `PlatformServicesController` enforce `User::authorizedPartnerIds()` server-side and reject cross-tenant reads/exports with HTTP `403`. | `VERIFIED` |
| **Secret Redaction & Append-Only Audit (`A42`)** | `SecretRedactor` recursively masks passwords, tokens, and secrets before `AuditLogger` writes to append-only `audit_logs`. | `VERIFIED` |
| **Global Single-Session Concurrency (`A21`, `A22`)** | MariaDB row-level `SELECT ... FOR UPDATE` + STORED generated column `active_guard_voucher_id` with `UNIQUE` index prevents concurrent `ACTIVE`/`UNCERTAIN` sessions across routers and partners. | `VERIFIED` |
| **Financial Integrity (`A24`, `A27`–`A29`, `A32`–`A37`)** | `DECIMAL(18,4)` exact arithmetic (`bcmath`), single-side `CHECK` on `journal_lines`, `SUM(debit) == SUM(credit)` enforcement, `promotional_budgets` `CHECK(reserved + consumed <= total)`, manual 4-state statement lifecycle, SHA-256 `statement_archives`, and mandatory `reason_code` + `explanation_text` on `payout_holds`. | `VERIFIED` |
| **Static Analysis & Code Formatting** | Laravel Pint (`71 PHP files, 0 issues`) + Larastan / PHPStan Level 5 (`No errors`) + `vue-tsc --noEmit` (`PASS`). | `VERIFIED` |

---

## 2. Residual Production Risks & Deferred Hardware Controls (Group G)

These items **cannot** be certified inside the local sandbox and **must** be executed during Group G (Phases 26–29) on the real production VPS and physical MikroTik routers:

1. **TLS Termination & HSTS:** Enable Let's Encrypt / managed TLS certificates on Nginx and bind internal `/api/internal/radius/*` strictly to localhost/private Docker network.
2. **VPN Firewall & Key Rotation:** Deploy real WireGuard (RouterOS v7) and IPsec/IKEv2 (RouterOS v6) keys on the VPS; restrict UDP `1812/1813/3799` exclusively to the VPN tunnel subnet.
3. **Physical MikroTik Field Testing (`A05`–`A07`, `A09`, `A21`–`A22`):** Validate coexistence with existing local Hotspot Users / User Manager / local free credits, CoA/PoD disconnects, and central outage fail-closed behavior on real RouterOS v6 and v7 hardware.
4. **License Selection (`ADR-008`):** Confirm and add the repository `LICENSE` file before public distribution.
5. **Commercial Tariff Values (`ADR-009`–`ADR-012`):** Replace synthetic test tariffs/commissions with owner-approved commercial rates in production configuration.
