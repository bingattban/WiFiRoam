#!/usr/bin/env python3
"""Verify 1:1 synchronization between backend/routes/api.php and docs/openapi.yaml."""

from __future__ import annotations

import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]
API_PHP = ROOT / "backend" / "routes" / "api.php"
OPENAPI_YAML = ROOT / "docs" / "openapi.yaml"
HTTP_METHODS = {"get", "post", "put", "patch", "delete"}


def normalize_path(path: str) -> str:
    return re.sub(r"\{[^}]+\}", "{param}", path.strip())


def parse_api_php(path: pathlib.Path) -> dict[str, set[str]]:
    text = path.read_text(encoding="utf-8")
    split_marker = "Route::prefix('internal/radius')"
    if split_marker in text:
        v1_part, rad_part = text.split(split_marker, 1)
    else:
        v1_part, rad_part = text, ""

    # Expand explicitly registered, local v1 route fragments.
    for fragment in re.findall(r"require __DIR__\s*\.\s*'/(stitch_[a-z_]+\.php)'", v1_part):
        v1_part += "\n" + path.with_name(fragment).read_text(encoding="utf-8")

    routes: dict[str, set[str]] = {}
    for method, uri in re.findall(r"Route::(get|post|put|patch|delete)\(\s*'([^']+)'", v1_part):
        full = "/api/v1" + (uri if uri.startswith("/") else "/" + uri)
        routes.setdefault(normalize_path(full), set()).add(method.lower())

    for method, uri in re.findall(r"Route::(get|post|put|patch|delete)\(\s*'([^']+)'", rad_part):
        full = "/api/internal/radius" + (uri if uri.startswith("/") else "/" + uri)
        routes.setdefault(normalize_path(full), set()).add(method.lower())

    return routes


def parse_openapi_yaml(path: pathlib.Path) -> dict[str, set[str]]:
    text = path.read_text(encoding="utf-8")
    try:
        import yaml  # type: ignore

        doc = yaml.safe_load(text)
        raw_paths = doc.get("paths", {}) if isinstance(doc, dict) else {}
        result: dict[str, set[str]] = {}
        for uri, ops in raw_paths.items():
            if not isinstance(ops, dict):
                continue
            methods = {k.lower() for k in ops.keys() if str(k).lower() in HTTP_METHODS}
            result[normalize_path(str(uri))] = methods
        return result
    except ImportError:
        # Pure stdlib fallback for minimal CI environments without PyYAML
        result = {}
        in_paths = False
        current_path: str | None = None
        for line in text.splitlines():
            if re.match(r"^paths:\s*$", line):
                in_paths = True
                continue
            if in_paths and re.match(r"^[a-zA-Z0-9_-]+:", line):
                break
            if not in_paths:
                continue
            m_path = re.match(r"^  (['\"]?)(/[^'\":]+)\1:\s*$", line)
            if m_path:
                current_path = normalize_path(m_path.group(2))
                result.setdefault(current_path, set())
                continue
            m_method = re.match(r"^    (get|post|put|patch|delete):\s*$", line)
            if m_method and current_path is not None:
                result[current_path].add(m_method.group(1))
        return result


def main() -> int:
    api_routes = parse_api_php(API_PHP)
    oa_routes = parse_openapi_yaml(OPENAPI_YAML)

    missing_paths = sorted(set(api_routes) - set(oa_routes))
    extra_paths = sorted(set(oa_routes) - set(api_routes))
    method_mismatches = []
    for p in sorted(set(api_routes) & set(oa_routes)):
        if api_routes[p] != oa_routes[p]:
            method_mismatches.append((p, sorted(api_routes[p]), sorted(oa_routes[p])))

    if missing_paths or extra_paths or method_mismatches:
        if missing_paths:
            print(f"ERROR: {len(missing_paths)} route(s) missing in docs/openapi.yaml:")
            for p in missing_paths:
                print(f"  + {p} {sorted(api_routes[p])}")
        if extra_paths:
            print(f"ERROR: {len(extra_paths)} stale path(s) in docs/openapi.yaml:")
            for p in extra_paths:
                print(f"  - {p} {sorted(oa_routes[p])}")
        if method_mismatches:
            print(f"ERROR: {len(method_mismatches)} HTTP method mismatch(es):")
            for p, exp, got in method_mismatches:
                print(f"  ~ {p}: api.php={exp} vs openapi.yaml={got}")
        return 1

    total_ops = sum(len(v) for v in api_routes.values())
    print(f"OPENAPI_SYNC_PASS: {len(api_routes)} paths, {total_ops} operations 100% matched.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
