#!/usr/bin/env python3
"""Static security & tenant isolation integrity gate for Step 022."""

from __future__ import annotations

import pathlib
import re
import yaml
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]

REMOTE_WORKFLOW_USES_SHA_RE = re.compile(
    r"^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:/[^\s@]+)?@[0-9a-f]{40}$"
)
DOCKER_WORKFLOW_USES_DIGEST_RE = re.compile(
    r"^docker://[^\s@]+@sha256:[0-9a-f]{64}$"
)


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


def _is_pinned_workflow_uses(uses_ref: str) -> bool:
    ref = uses_ref.strip()
    if not ref:
        return False
    if ref.startswith("./"):
        if "\\" in ref or len(ref) <= 2:
            return False
        parts = pathlib.PurePosixPath(ref).parts
        return ".." not in parts
    if ref.startswith("docker://"):
        return bool(DOCKER_WORKFLOW_USES_DIGEST_RE.match(ref))
    return bool(REMOTE_WORKFLOW_USES_SHA_RE.match(ref))


def _validate_local_action_uses(scope: str, uses_ref: str, visited: set[pathlib.Path]) -> int:
    """Inspect referenced local composite action manifests and require SHA-pinned nested uses."""
    root_resolved = ROOT.resolve()
    target = (root_resolved / uses_ref.strip()[2:]).resolve()
    try:
        target.relative_to(root_resolved)
    except ValueError:
        fail(f"{scope} local action escapes repository root: {uses_ref}")

    manifest: pathlib.Path | None = None
    if target.is_dir():
        for name in ("action.yml", "action.yaml"):
            candidate = target / name
            if candidate.is_file():
                manifest = candidate
                break
    elif target.is_file() and target.name in ("action.yml", "action.yaml"):
        manifest = target

    if manifest is None or manifest in visited:
        return 0
    visited.add(manifest)

    data = yaml.safe_load(manifest.read_text(encoding="utf-8"))
    if not isinstance(data, dict):
        fail(f"{scope} local action manifest did not parse as a YAML mapping: {manifest.relative_to(root_resolved)}")
    runs = data.get("runs")
    if not isinstance(runs, dict):
        return 0

    nested_uses = 0
    for step in runs.get("steps") or []:
        if not isinstance(step, dict):
            continue
        nested = step.get("uses")
        if isinstance(nested, str):
            nested_uses += 1
            if not _is_pinned_workflow_uses(nested):
                fail(
                    f"{scope} local action '{manifest.relative_to(root_resolved)}' "
                    f"uses unpinned action: {nested}"
                )
            if nested.strip().startswith("./"):
                nested_uses += _validate_local_action_uses(
                    f"{scope} -> {manifest.relative_to(root_resolved)}", nested, visited
                )
    return nested_uses


def _self_test_workflow_uses_pinning() -> None:
    valid_refs = (
        "actions/checkout@11d5960a326750d5838078e36cf38b85af677262",
        "org/repo/.github/workflows/ci.yml@11d5960a326750d5838078e36cf38b85af677262",
        "./.github/actions/local-helper",
        "./.github/workflows/local-reusable.yml",
        "docker://ghcr.io/owner/image@sha256:" + ("a" * 64),
    )
    invalid_refs = (
        "actions/checkout@v4",
        "shivammathur/setup-php@v2.41.0",
        "actions/checkout@main",
        "actions/checkout@11d5960",
        "org/repo/.github/workflows/ci.yml@v1",
        "docker://alpine:3.20",
        "./../outside",
        r"./..\outside",
    )
    for ref in valid_refs:
        if not _is_pinned_workflow_uses(ref):
            fail(f"Workflow pinning self-test rejected valid ref: {ref}")
    for ref in invalid_refs:
        if _is_pinned_workflow_uses(ref):
            fail(f"Workflow pinning self-test accepted mutable/invalid ref: {ref}")


def check_github_workflows_hardening() -> None:
    _self_test_workflow_uses_pinning()
    wf_dir = ROOT / ".github/workflows"
    wf_files = sorted(list(wf_dir.glob("*.yml")) + list(wf_dir.glob("*.yaml")))
    if not wf_files:
        fail(".github/workflows contains no workflow files")
    total_jobs = 0
    total_uses = 0
    visited_local_actions: set[pathlib.Path] = set()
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
            if isinstance(job_uses, str):
                total_uses += 1
                if not _is_pinned_workflow_uses(job_uses):
                    fail(f"{wf.name} job '{job_id}' uses unpinned reusable workflow: {job_uses}")
            for step in job.get("steps") or []:
                if not isinstance(step, dict):
                    continue
                uses = step.get("uses")
                if isinstance(uses, str):
                    total_uses += 1
                    if not _is_pinned_workflow_uses(uses):
                        fail(f"{wf.name} job '{job_id}' uses unpinned action: {uses}")
                    if uses.strip().startswith("./"):
                        total_uses += _validate_local_action_uses(
                            f"{wf.name} job '{job_id}'", uses, visited_local_actions
                        )
    print(f"PASS: GitHub workflows ({len(wf_files)} files, {total_jobs} jobs, {total_uses} uses) SHA-pinned & least-privilege")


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
