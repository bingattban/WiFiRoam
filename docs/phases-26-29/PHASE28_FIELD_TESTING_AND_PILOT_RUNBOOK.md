# Phase 28: Controlled Field Testing, Coexistence Verification & Pilot Operations

> **Status**: `PREPARED_LOCALLY_GATED` — All automated unit/feature/frontend tests pass locally on MariaDB 10.11.19 and local `radclient`, but live RF/WAN field trials require physical MikroTik RouterOS v6/v7 routers and a pilot partner network.

## 1. Mandatory Field Verification Scenarios (Steps 28.1–28.6)
1. **Local Subscriber Coexistence**: Confirm partner's existing local vouchers authenticate and browse normally without touching Wi-Fi Roam RADIUS or altering local speed/quota rules.
2. **Cross-Network Roaming (Network A -> Network B)**: Redeem Wi-Fi Roam voucher on Router A, consume verified bytes (300s interim accounting), disconnect, roam to Router B, verify exact remaining quota grant and zero double-consumption.
3. **Hard Quota Exhaustion & RFC 5176 CoA Disconnect**: Exhaust remaining bytes and verify real `radclient` `Disconnect-Request` terminates the MikroTik HotSpot session cleanly (`Disconnect-ACK`).
4. **HotSpot Login Page Safety (LP-01..LP-07)**: Verify mobile/desktop captive portal detection (Android/iOS/Windows), unified login page offline operation (zero external CDN), button hide/show/remove, and full original baseline restore.
5. **Financial Reconciliation**: Verify `DECIMAL(18,4)` internal ledger balance, **2-decimal YER** display with English digits (`0-9`), configurable platform/agent commission deduction without interim-update duplication, and ADR-011 no-customer-refund enforcement.

## 2. Pilot Exit & DR Drill Criteria (Steps 28.7–28.10)
- [ ] 7-day controlled pilot with zero unresolved P0/P1 incidents and zero imbalanced journal entries.
- [ ] Live Google Drive OAuth backup upload + checksum verification + isolated restore drill proving `RPO <= 15m` and `RTO <= 60m`.
- [ ] Disconnect/reconnect Google Drive account test confirming zero deletion of prior backups.
- [ ] Owner written sign-off on commercial tariff/commission rates and pilot report before Phase 29 release.
