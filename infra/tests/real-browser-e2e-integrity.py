#!/usr/bin/env python3
"""Static integrity verification for Step 023 (Real Browser + Laravel + MariaDB E2E Harness)."""

from __future__ import annotations

import json
import pathlib
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]


def fail(msg: str) -> None:
    print(f"FAIL: {msg}", file=sys.stderr)
    sys.exit(1)


def check_package_json_scripts() -> None:
    pkg = json.loads((ROOT / "frontend/package.json").read_text(encoding="utf-8"))
    scripts = pkg.get("scripts", {})
    if "test:e2e:mock" not in scripts:
        fail("frontend/package.json must preserve existing test:e2e:mock script.")
    if scripts.get("test:e2e:real") != "node e2e/real-stack-acceptance.e2e.mjs":
        fail("frontend/package.json missing test:e2e:real script pointing to real-stack-acceptance.e2e.mjs.")
    print("PASS: frontend/package.json preserves test:e2e:mock and exposes test:e2e:real")


def check_real_e2e_no_mocking_and_boundaries() -> None:
    e2e_path = ROOT / "frontend/e2e/real-stack-acceptance.e2e.mjs"
    text = e2e_path.read_text(encoding="utf-8")
    if "page.route(" in text or "route.fulfill(" in text:
        fail("real-stack-acceptance.e2e.mjs must NEVER mock API calls via page.route/route.fulfill.")
    if "wifi_roam_token" in text:
        fail("real-stack-acceptance.e2e.mjs must not inject dead localStorage key wifi_roam_token.")
    if "/api/v1/admin/login-pages/overview" in text:
        fail("real-stack-acceptance.e2e.mjs must use /api/v1/admin/login-pages (not /overview).")
    if "executedRoleChecks === 0" not in text:
        fail("real-stack-acceptance.e2e.mjs must fail non-zero when zero role checks execute.")
    # This browser harness cannot certify external hardware/provider services.
    if "E2E_LIVE_SMTP_QUALIFIED" in text or "E2E_LIVE_CLAMAV_QUALIFIED" in text or "E2E_LIVE_ROUTER_LAB_QUALIFIED" in text:
        fail("Environment booleans cannot establish external qualification.")
    if "report?.status, 'RECONCILED'" not in text or "report?.discrepancy_count, 0" not in text:
        fail("Admin browser acceptance must inspect authoritative reconciliation result, not HTTP 200 alone.")
    for required in (
        "E2E_BASE_URL",
        "/api/v1/health/ready",
        "assertViewportRtlAndNoOverflow",
        "/agent",
        "/api/v1/auth/login",
        "/api/v1/customer/wallet",
        "/api/v1/admin/users",
        "/api/v1/partner/networks",
        "sanitizeLog",
        "smtp_live",
        "clamav_live",
        "hardware_router_live",
    ):
        if required not in text:
            fail(f"real-stack-acceptance.e2e.mjs missing required real-stack assertion/boundary: {required}")
    print("PASS: real-stack-acceptance.e2e.mjs enforces zero API mocking, RTL/viewport, cross-role denial & honest BLOCKED boundaries")


def check_orchestrator_fail_closed() -> None:
    sh = (ROOT / "infra/scripts/run-real-browser-e2e.sh").read_text(encoding="utf-8")
    for token in ("E2E_BASE_URL", "playwright-core", "/api/v1/health/ready", "npm run test:e2e:real"):
        if token not in sh:
            fail(f"run-real-browser-e2e.sh missing required check: {token}")
    print("PASS: run-real-browser-e2e.sh fails closed without live stack or playwright-core")


def main() -> None:
    check_package_json_scripts()
    check_real_e2e_no_mocking_and_boundaries()
    check_orchestrator_fail_closed()
    print("REAL_BROWSER_E2E_INTEGRITY_PASS")


if __name__ == "__main__":
    main()
