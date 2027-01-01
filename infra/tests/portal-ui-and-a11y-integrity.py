#!/usr/bin/env python3
"""Static integrity gate for Step 021: Portal Integration, RTL, and Accessibility."""

from __future__ import annotations

import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]


def fail(msg: str) -> None:
    print(f"FAIL: {msg}", file=sys.stderr)
    sys.exit(1)


def check_ui_dialog_unique_ids() -> None:
    dialog_path = ROOT / "frontend/src/components/ui/UiDialog.vue"
    text = dialog_path.read_text(encoding="utf-8")
    if "dialogUidCounter" in text:
        fail("UiDialog.vue still declares per-instance dialogUidCounter (duplicate ARIA IDs).")
    if "useId" not in text:
        fail("UiDialog.vue must import and call Vue 3.5 useId() for unique ARIA IDs.")
    for required in ('role="dialog"', 'aria-modal="true"', ':aria-labelledby="titleId"', "restoreFocus()"):
        if required not in text:
            fail(f"UiDialog.vue missing required accessibility contract: {required}")
    print("PASS: UiDialog.vue unique ARIA IDs (useId) & focus/modal contract")


def check_portal_lazy_splitting_and_routing() -> None:
    app_text = (ROOT / "frontend/src/App.vue").read_text(encoding="utf-8")
    for portal in (
        "./portals/admin/AdminOperationsPortal.vue",
        "./portals/customer/CustomerPortal.vue",
        "./portals/partner/PartnerPortal.vue",
    ):
        if f"import('{portal}')" not in app_text:
            fail(f"App.vue missing lazy defineAsyncComponent import for {portal}")

    router_text = (ROOT / "frontend/src/router/index.ts").read_text(encoding="utf-8")
    if "path: '/agent'" not in router_text or "redirect: '/guest'" not in router_text:
        fail("router/index.ts must keep /agent disabled and redirected to /guest")

    session_text = (ROOT / "frontend/src/stores/sessionStore.ts").read_text(encoding="utf-8")
    for token in ("document.documentElement.dir", "document.documentElement.lang", "clearPartnerCache"):
        if token not in session_text:
            fail(f"sessionStore.ts missing required RTL/isolation safeguard: {token}")
    print("PASS: Lazy portal splitting, /agent disabled redirect, RTL/LTR & partner cache isolation")


def check_api_endpoints_match_openapi() -> None:
    openapi_text = (ROOT / "docs/openapi.yaml").read_text(encoding="utf-8")
    openapi_paths = {
        re.sub(r"\{[^}]+\}", "{}", m.group(1))
        for m in re.finditer(r"^\s{2}(/api/[^\s:]+):\s*$", openapi_text, re.M)
    }
    if len(openapi_paths) < 200:
        fail(f"Unexpectedly low OpenAPI path count: {len(openapi_paths)}")

    api_dir = ROOT / "frontend/src/api"
    for ts_file in sorted(api_dir.glob("*.ts")):
        txt = ts_file.read_text(encoding="utf-8")
        for m in re.finditer(r"['\"`](/api/[^'\"`?]+)", txt):
            raw = m.group(1)
            if raw in ("/api/v1", "/api/v1/${path}", "/api/v1/${path}${qs "):
                continue
            norm = re.sub(r"\$\{[^}]+\}", "{}", raw).rstrip("/")
            if norm in ("/api/v1/{}", "/api/v1{}", "/api/v1/{}${qs "):
                continue
            if norm not in openapi_paths and norm.removesuffix("{}") not in openapi_paths:
                fail(f"Phantom API endpoint in {ts_file.name}: {raw} (normalized: {norm})")
    print(f"PASS: Frontend API modules match OpenAPI ({len(openapi_paths)} paths, 0 phantom endpoints)")


def check_partner_portal_isolation_and_fonts() -> None:
    partner_dir = ROOT / "frontend/src/portals/partner"
    for vue_file in sorted(partner_dir.rglob("*.vue")):
        txt = vue_file.read_text(encoding="utf-8")
        if re.search(r"(/api/v1/(?:customer/wallet|admin/|agent/)|api_secret|shared_secret|password_hash)", txt):
            fail(f"Forbidden secret/cross-layer reference in {vue_file}")

    for asset in (
        "frontend/public/assets/fonts/cairo/Cairo-VariableFont_slnt,wght.ttf",
        "frontend/public/assets/fonts/tajawal/Tajawal-Regular.ttf",
        "frontend/public/theme-init.js",
        "frontend/src/__tests__/UiDialogAccessibility.spec.ts",
    ):
        if not (ROOT / asset).is_file():
            fail(f"Missing required frontend asset/test: {asset}")
    print("PASS: Partner portal isolation, local Cairo/Tajawal fonts, theme-init.js & UiDialog test present")


def check_mfa_lockout_and_wcag_guards() -> None:
    client_text = (ROOT / "frontend/src/api/client.ts").read_text(encoding="utf-8")
    signin_text = (ROOT / "frontend/src/portals/auth/PortalSignIn.vue").read_text(encoding="utf-8")
    if "MFA_LOCKED:" not in client_text or "MFA_LOCKED:" not in signin_text:
        fail("Frontend must handle HTTP 429 Retry-After MFA_LOCKED lockout responses")

    customer_text = (ROOT / "frontend/src/portals/customer/CustomerPortal.vue").read_text(encoding="utf-8")
    if "placeholder:text-slate-400" in customer_text:
        fail("CustomerPortal.vue contains low-contrast placeholder:text-slate-400")

    button_tag_re = re.compile(r'<button(?:\s+(?:[^>"\']|"[^"]*"|\'[^\']*\')*)?>', re.S)
    static_type_re = re.compile(r'(?:^|\s)type\s*=\s*(["\'])(button|submit|reset)\1')
    bound_type_re = re.compile(r'(?:^|\s)(?::|v-bind:)type\s*=\s*(["\'])(.*?)\1')
    safe_ternary_re = re.compile(
        r"^.+\?\s*'(?:button|submit|reset)'\s*:\s*'(?:button|submit|reset)'$"
    )
    safe_fallback_re = re.compile(r"^.+\s*(?:\|\||\?\?)\s*'(?:button|submit|reset)'$")
    undersized_btn_re = re.compile(
        r'\b(?:min-h-|min-w-|h-|w-)(?:[0-9]|10|0\.5|1\.5|2\.5|3\.5)\b'
    )
    vue_files = sorted((ROOT / "frontend/src").rglob("*.vue"))
    for vue_file in vue_files:
        vue_text = vue_file.read_text(encoding="utf-8")
        has_safe_type_prop = bool(
            re.search(r"type\?:\s*'button'\s*\|\s*'submit'\s*\|\s*'reset'", vue_text)
            and re.search(r"type:\s*'(?:button|submit|reset)'", vue_text)
        )
        for m in button_tag_re.finditer(vue_text):
            tag = m.group(0)
            if static_type_re.search(tag):
                continue
            bm = bound_type_re.search(tag)
            if bm:
                expr = bm.group(2).strip()
                if (
                    (expr in ("type", "props.type") and has_safe_type_prop)
                    or safe_ternary_re.match(expr)
                    or safe_fallback_re.match(expr)
                ):
                    continue
                fail(
                    f"{vue_file.relative_to(ROOT)} has unvalidated bound :type={expr!r} on <button>"
                )
            fail(f"{vue_file.relative_to(ROOT)} contains <button> without valid explicit type attribute")

    for target_rel in (
        "frontend/src/portals/customer/CustomerPortal.vue",
        "frontend/src/portals/customer/components/CustomerCheckoutDialog.vue",
    ):
        target_text = (ROOT / target_rel).read_text(encoding="utf-8")
        for m in button_tag_re.finditer(target_text):
            bad = undersized_btn_re.search(m.group(0))
            if bad:
                fail(f"{target_rel} contains sub-44px <button> touch target class: {bad.group(0)}")
    print(f"PASS: MFA 429 Retry-After, WCAG contrast, touch targets & explicit button types across {len(vue_files)} Vue files")


def main() -> None:
    check_ui_dialog_unique_ids()
    check_portal_lazy_splitting_and_routing()
    check_api_endpoints_match_openapi()
    check_partner_portal_isolation_and_fonts()
    check_mfa_lockout_and_wcag_guards()
    print("PORTAL_UI_AND_A11Y_INTEGRITY_PASS")


if __name__ == "__main__":
    main()
