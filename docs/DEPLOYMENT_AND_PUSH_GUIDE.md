# Wi-Fi Roam (تجوال واي فاي) — Single Final Push & Deployment Guide

**Phase:** 25 — Packaging, Release Verification & Deployment Guide  
**Date:** 2026-12-19 (UTC)  
**Target Repository:** `https://github.com/bingattban/WiFiRoam.git`  
**Local Release Branch:** `feat/group-f-phases-23-25` (contains full linear history of Groups A–F: Phases 00–25)

---

## 1. Pushing the Full Project to GitHub (One-Time Push by Owner)

Because the sandbox environment has no GitHub write credentials, extract `WiFiRoam-Groups-A-F-Phases-00-25.zip` locally, then push once:

```bash
cd WiFiRoam
git status
git log --oneline -n 15

# Verify remote URL
git remote -v   # expected: https://github.com/bingattban/WiFiRoam.git

# Push the linear feature branch containing Phases 00-25
git push -u origin feat/group-f-phases-23-25
```

Then open a Pull Request on GitHub comparing `feat/group-f-phases-23-25` into `main`, verify GitHub Actions CI passes, and merge.

---

## 2. Re-running Local Verification Gates

```bash
./infra/scripts/verify-release.sh
```

Required services on local/CI host: PHP 8.2+ (`pdo_mysql`, `bcmath`, `intl`, `mbstring`), Composer, Node 18+/20+, and MariaDB 10.11+.

---

## 3. Group G Remaining Field Work (VPS + Real MikroTik Hardware)

1. **Phase 26 (Cloud VPS):** Provision Ubuntu VPS, TLS certificates, `.env` secrets (`APP_KEY`, strong `RADIUS_REST_INTERNAL_TOKEN`, DB password), and run `infra/scripts/install-ubuntu.sh`.
2. **Phase 27 (Real RouterOS v6 & v7 Onboarding):** Generate non-destructive connector scripts via `/api/v1/admin/routers/{id}/connector-script`, verify local Hotspot Users / User Manager coexistence (`A06`–`A07`), and verify WireGuard/IPsec tunnels.
3. **Phase 28 (Field Roaming & Outage Drills):** Test real multi-network roaming, PoD/CoA disconnects, and fail-closed outage behavior (`A09`).
4. **Phase 29 (Commercial Go-Live):** Set owner-approved commercial tariffs (`ADR-009`–`ADR-012`), confirm repository `LICENSE` (`ADR-008`), and schedule automated daily backups (`infra/scripts/backup-mariadb.sh`).
