# Phase 29: Production Release, Legal Sign-Off & Ongoing Maintenance Governance

> **Status**: `PREPARED_LOCALLY_GATED` — Release packaging, updater verification, rollback runbooks, and draft `LICENSE` are prepared locally. Production release publication, signed `LICENSE`/`NOTICE`, GitHub CI/CD tag publication, and live commercial launch require explicit owner approval.

## 1. Pre-Release Mandatory Gates (Steps 29.1–29.4)
- [ ] **Owner Legal Approval (ADR-008)**: Review and approve final `LICENSE` (Owner-Controlled Source-Available, All Rights Reserved, NOT MIT) and `NOTICE` files before any public tag or release.
- [ ] **Owner Commercial Approval (ADR-009/010)**: Approve live partner per-GB tariffs, platform commission rules, and agent commission rules (zero hardcoded commercial values in source code).
- [ ] **GitHub CI Verification**: Push to `https://github.com/bingattban/WiFiRoam` and verify clean green CI runs across PHPUnit, PHPStan, Pint, Vitest, ESLint, `vue-tsc`, Vite build, and shellcheck.
- [ ] **Hardware & Provider Qualification**: Attach signed Phase 27/28 evidence from real MikroTik RouterOS v6/v7 routers and real Google Drive OAuth backup/restore drills.

## 2. Production Maintenance & Safe Update Governance (Steps 29.5–29.8)
- **Trusted Artifact Updates**: Every platform update via `PlatformUpdaterService` requires an on-disk release artifact inside `trusted_release_dir`, independent SHA-256 verification, a fresh verified encrypted pre-update backup, and automated migration execution.
- **Safe Rollback & Recovery Hold**: On update or restore failure, `RollbackRecoveryService` places `recovery_grant_hold = true` until `RecoveryReconciliationService` confirms balanced ledger entries and clean quota invariants.
- **Periodic Audits**: Monthly settlement statement archival verification (`SHA-256`), quarterly isolated DR restore drills (`RPO <= 15m`, `RTO <= 60m`), and router credential rotation.
