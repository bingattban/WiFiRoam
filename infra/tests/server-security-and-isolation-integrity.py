#!/usr/bin/env python3
"""Static security & tenant isolation integrity gate for Step 022."""

from __future__ import annotations

import pathlib
import re
import yaml
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]


def fail(msg: str) -> None:
    print(f"FAIL: {msg}", file=sys.stderr)
    sys.exit(1)


def check_default_deny_routes_and_middleware() -> None:
    api_php = (ROOT / "backend/routes/api.php").read_text(encoding="utf-8")
    for required in (
        "'auth:sanctum'",
        "EnsureReleasePortalAccess::class",
        "EnsureMfaNotPending::class",
        "EnsureIdentityReady::class",
    ):
        if required not in api_php:
            fail(f"backend/routes/api.php missing mandatory default-deny middleware: {required}")

    sec_mw = (ROOT / "backend/app/Modules/Core/Http/Middleware/SecurityHeadersMiddleware.php").read_text(encoding="utf-8")
    for token in ("api/v1/auth/*", "api/internal/*", "no-store, private", "X-Frame-Options", "X-Content-Type-Options"):
        if token not in sec_mw:
            fail(f"SecurityHeadersMiddleware.php missing required control: {token}")
    print("PASS: Default-deny route middleware stack & SecurityHeadersMiddleware no-store controls")


def check_no_dangerous_php_primitives() -> None:
    forbidden = re.compile(r"\b(exec|shell_exec|system|passthru|popen|proc_open|eval|unserialize)\s*\(")
    for php_file in sorted((ROOT / "backend/app").rglob("*.php")):
        txt = php_file.read_text(encoding="utf-8")
        m = forbidden.search(txt)
        if m:
            fail(f"Forbidden primitive {m.group(1)} found in {php_file}")
    print("PASS: Zero shell/eval/unserialize primitives in backend/app")


def check_nginx_proxy_and_internal_isolation() -> None:
    proxy_sh = (ROOT / "infra/docker/nginx/15-trusted-host-proxy.sh").read_text(encoding="utf-8")
    for token in ("set_real_ip_from $gateway/32;", "real_ip_header X-Real-IP;", "real_ip_recursive off;"):
        if token not in proxy_sh:
            fail(f"15-trusted-host-proxy.sh missing trusted-hop control: {token}")

    nginx_conf = (ROOT / "infra/docker/nginx/default.conf").read_text(encoding="utf-8")
    for token in (
        "if ($wifi_roam_host_proxy) { return 403; }",
        "deny all;",
        "server_tokens off;",
        "X-Frame-Options",
        "Content-Security-Policy",
        "limit_req zone=wifi_roam_auth",
        "zone=wifi_roam_mfa:10m",
        "location ^~ /api/v1/auth/mfa/",
    ):
        if token not in nginx_conf:
            fail(f"infra/docker/nginx/default.conf missing security control: {token}")
    print("PASS: Nginx trusted-proxy single-hop, /api/internal/ isolation, rate limits & security headers")


def check_gitleaksignore_narrow_fingerprints() -> None:
    gl_path = ROOT / ".gitleaksignore"
    lines = [ln.strip() for ln in gl_path.read_text(encoding="utf-8").splitlines() if ln.strip() and not ln.strip().startswith("#")]
    if not lines:
        fail(".gitleaksignore unexpectedly empty")
    fp_re = re.compile(r"^[0-9a-f]{40}:[^:]+:[a-z0-9-]+:\d+$")
    for ln in lines:
        if not fp_re.match(ln):
            fail(f"Non-narrow or malformed .gitleaksignore entry: {ln}")
    print(f"PASS: .gitleaksignore contains {len(lines)} strictly narrow commit:file:rule:line fingerprints")


def check_compose_mariadb_and_container_hardening() -> None:
    prod_compose = (ROOT / "docker-compose.prod.yml").read_text(encoding="utf-8")
    root_compose = (ROOT / "compose.yaml").read_text(encoding="utf-8")
    if prod_compose != root_compose:
        fail("compose.yaml and docker-compose.prod.yml must remain identical")
    parsed = yaml.safe_load(prod_compose)
    services = parsed.get("services") if isinstance(parsed, dict) else None
    if not isinstance(services, dict):
        fail("docker-compose.prod.yml missing services mapping")
    mariadb_cmd = services.get("mariadb", {}).get("command", [])
    for flag in ("--binlog-expire-logs-seconds=0", "--max-binlog-size=104857600"):
        if flag not in mariadb_cmd:
            fail(f"docker-compose.prod.yml mariadb command missing required PITR/segment flag: {flag}")
    for svc_name in ("mariadb", "valkey", "app", "nginx", "freeradius"):
        svc = services.get(svc_name)
        if not isinstance(svc, dict):
            fail(f"docker-compose.prod.yml missing service: {svc_name}")
        sec_opts = svc.get("security_opt") or []
        if "no-new-privileges:true" not in sec_opts:
            fail(f"docker-compose.prod.yml service '{svc_name}' missing security_opt no-new-privileges:true")
    print("PASS: Production compose parity, MariaDB PITR/segment cap, and per-service no-new-privileges controls")



def _validate_workflow_permissions(scope: str, perms: object) -> None:
    if not isinstance(perms, dict) or not perms:
        fail(f"{scope} must define an explicit least-privilege permissions mapping")
    allowed_levels = {"read", "none"}
    for perm_key, perm_val in perms.items():
        if not isinstance(perm_key, str) or perm_val not in allowed_levels:
            fail(
                f"{scope} grants excessive or invalid permission {perm_key!r}: {perm_val!r} "
                f"(allowed: {sorted(allowed_levels)})"
            )


def check_github_workflows_hardening() -> None:
    wf_dir = ROOT / ".github/workflows"
    wf_files = sorted(list(wf_dir.glob("*.yml")) + list(wf_dir.glob("*.yaml")))
    if not wf_files:
        fail(".github/workflows contains no workflow files")
    pinned_ref_re = re.compile(r"@(?:[0-9a-f]{40}|v\d+(?:\.\d+)*)$")
    total_jobs = 0
    for wf in wf_files:
        data = yaml.safe_load(wf.read_text(encoding="utf-8"))
        if not isinstance(data, dict):
            fail(f"{wf.name} did not parse as a YAML mapping")
        _validate_workflow_permissions(wf.name, data.get("permissions"))
        jobs = data.get("jobs")
        if not isinstance(jobs, dict) or not jobs:
            fail(f"{wf.name} missing jobs mapping")
        for job_id, job in jobs.items():
            total_jobs += 1
            if not isinstance(job, dict):
                fail(f"{wf.name} job '{job_id}' is not a mapping")
            if "permissions" in job:
                _validate_workflow_permissions(f"{wf.name} job '{job_id}'", job.get("permissions"))
            job_uses = job.get("uses")
            if isinstance(job_uses, str) and not job_uses.startswith("./") and not pinned_ref_re.search(job_uses):
                fail(f"{wf.name} job '{job_id}' uses unpinned reusable workflow: {job_uses}")
            for step in job.get("steps") or []:
                if not isinstance(step, dict):
                    continue
                uses = step.get("uses")
                if isinstance(uses, str) and not uses.startswith("./") and not pinned_ref_re.search(uses):
                    fail(f"{wf.name} job '{job_id}' uses unpinned action: {uses}")
    print(f"PASS: GitHub workflows ({len(wf_files)} files, {total_jobs} jobs) pinned & least-privilege")


def main() -> None:
    check_default_deny_routes_and_middleware()
    check_no_dangerous_php_primitives()
    check_nginx_proxy_and_internal_isolation()
    check_gitleaksignore_narrow_fingerprints()
    check_compose_mariadb_and_container_hardening()
    check_github_workflows_hardening()
    print("SERVER_SECURITY_AND_ISOLATION_INTEGRITY_PASS")


if __name__ == "__main__":
    main()
