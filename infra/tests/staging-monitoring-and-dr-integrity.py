#!/usr/bin/env python3
"""Static integrity gate for Step 025 (Staging Services, Monitoring, and Disaster Recovery)."""

from __future__ import annotations

import os
import pathlib
import subprocess
import tempfile
import re
import sys
import yaml

ROOT = pathlib.Path(__file__).resolve().parents[2]


def fail(msg: str) -> None:
    print(f"FAIL: {msg}", file=sys.stderr)
    sys.exit(1)


def check_alerts_match_exported_metrics() -> None:
    metrics_php = (ROOT / "backend/app/Modules/Operations/Services/OperationsMetricsService.php").read_text(encoding="utf-8")
    exported = set(re.findall(r"\b(wifi_roam_[a-z0-9_]+)\b", metrics_php))
    alerts_data = yaml.safe_load((ROOT / "infra/monitoring/alerts.yml").read_text(encoding="utf-8"))
    rules = alerts_data["groups"][0]["rules"]
    if len(rules) < 11:
        fail(f"Expected >=11 operational alert rules in alerts.yml, found {len(rules)}")
    for rule in rules:
        expr = str(rule["expr"])
        refs = re.findall(r"\b(wifi_roam_[a-z0-9_]+)\b", expr)
        if not refs:
            fail(f"Alert {rule['alert']} has no wifi_roam_* metric in expr: {expr}")
        for ref in refs:
            if ref not in exported:
                fail(f"Alert {rule['alert']} references unexported metric: {ref}")
    print(f"PASS: All {len(rules)} Prometheus alert rules match exported metrics in OperationsMetricsService.php")


def check_prometheus_and_tls_templates() -> None:
    prom = yaml.safe_load((ROOT / "infra/monitoring/prometheus.yml").read_text(encoding="utf-8"))
    scrape = prom["scrape_configs"][0]
    if scrape.get("authorization", {}).get("credentials_file") != "/etc/prometheus/metrics_token":
        fail("prometheus.yml must read scrape token from protected credentials_file.")

    tls = (ROOT / "infra/network/nginx/wifi-roam-tls.conf.template").read_text(encoding="utf-8")
    for token in (
        "ssl_protocols TLSv1.2 TLSv1.3;",
        "Strict-Transport-Security",
        "location ^~ /api/internal/",
        "return 403;",
        "allow <ADMIN_ALLOW_CIDR>;",
        'proxy_set_header Forwarded "";',
        "server_tokens off;",
        "payment=()",
        'Cross-Origin-Opener-Policy "same-origin"',
        'Cross-Origin-Resource-Policy "same-origin"',
    ):
        if token not in tls:
            fail(f"wifi-roam-tls.conf.template missing required TLS/proxy guard: {token}")
    print("PASS: Prometheus credentials_file & Nginx TLS reverse-proxy template guards verified")


def check_dr_scripts_and_reconciliation() -> None:
    for rel in (
        "infra/cloud/vps-preflight-check.sh",
        "infra/scripts/backup-recovery-bundle.sh",
        "infra/scripts/restore-mariadb-pitr.sh",
        "infra/scripts/verify-backup.sh",
        "infra/tests/backup-restore-mariadb.sh",
    ):
        if not (ROOT / rel).is_file():
            fail(f"Missing required DR/preflight script: {rel}")

    recon = (ROOT / "backend/app/Modules/Operations/Services/RecoveryReconciliationService.php").read_text(encoding="utf-8")
    if "verifyAndReconcile" not in recon:
        fail("RecoveryReconciliationService.php missing verifyAndReconcile()")
    print("PASS: All 5 DR/preflight scripts & RecoveryReconciliationService present")


def check_preflight_unverified_socket_and_ssh() -> None:
    # No real firewall, SSH or network operations: force deterministic command
    # results with read-only command fixtures, while executing the actual script.
    with tempfile.TemporaryDirectory() as tmp:
        fixtures = pathlib.Path(tmp)
        for name, body in {
            "ss": "exit 1",
            "sshd": "printf 'permitrootlogin yes\\npasswordauthentication no\\n'",
            "docker": "exit 0",
            "nft": "exit 0",
            "timedatectl": "exit 1",
        }.items():
            fake = fixtures / name
            fake.write_text("#!/bin/sh\n" + body + "\n", encoding="utf-8")
            fake.chmod(0o700)
        env = dict(os.environ, PATH=f"{tmp}:{os.environ['PATH']}", WIFI_ROAM_BACKUP_KEY_FILE=f"{tmp}/missing.key")
        result = subprocess.run(
            ["bash", str(ROOT / "infra/cloud/vps-preflight-check.sh"), "--require-ready"],
            env=env, text=True, capture_output=True, timeout=20,
        )
        if result.returncode not in (1, 2) or "Socket inspection unavailable or failed" not in result.stdout:
            fail("Failed socket inspection must block strict staging preflight.")
        if "Effective global SSH PermitRootLogin no not verified" not in result.stdout:
            fail("Effective SSH configuration must be inspected, not just matched in files.")
        if "HOST_PRECHECK_PASS" in result.stdout or "No wildcard listener observed" in result.stdout:
            fail("Unavailable socket inspection cannot report a verified listener state.")
    print("PASS: strict preflight blocks unverifiable socket inspection and ineffective SSH hardening")


def main() -> None:
    check_alerts_match_exported_metrics()
    check_prometheus_and_tls_templates()
    check_dr_scripts_and_reconciliation()
    check_preflight_unverified_socket_and_ssh()
    print("STAGING_MONITORING_AND_DR_INTEGRITY_PASS")


if __name__ == "__main__":
    main()
