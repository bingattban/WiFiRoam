#!/usr/bin/env python3
"""
WiFiRoam — Phase VIS-01..04 Automated Static Quality & Security Gate
Verifies:
1. All 30 canonical default branding assets exist and comply with file-size budgets.
2. All SVG assets under frontend/public/assets/branding/ contain zero unsafe constructs.
3. Zero-CDN compliance across hotspot/v1/*.html (ADR-014).
4. CSP-safe pre-paint theme-init.js hygiene (no eval/Function/innerHTML).
5. WCAG 2.2 AA contrast ratios (>= 4.5:1) for selected light, dark, and night semantic pairs.
"""

from __future__ import annotations

import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]
DEFAULTS_DIR = ROOT / "frontend" / "public" / "assets" / "branding" / "defaults"
BRANDING_DIR = ROOT / "frontend" / "public" / "assets" / "branding"
HOTSPOT_DIR = ROOT / "hotspot" / "v1"
THEME_INIT = ROOT / "frontend" / "public" / "theme-init.js"
TOKENS_CSS = ROOT / "frontend" / "src" / "styles" / "tokens.css"

CANONICAL_BUDGETS_BYTES = {
    "logo.svg": 25 * 1024,
    "logo-light.svg": 25 * 1024,
    "logo-dark.svg": 25 * 1024,
    "logo-monochrome.svg": 25 * 1024,
    "logo-print.svg": 25 * 1024,
    "logo-symbol.svg": 15 * 1024,
    "logo-fallback.png": 120 * 1024,
    "favicon.svg": 15 * 1024,
    "favicon.ico": 25 * 1024,
    "background-day.webp": 219999,
    "background-day-desktop.webp": 219999,
    "background-day-mobile.webp": 94999,
    "background-night.webp": 219999,
    "background-night-desktop.webp": 219999,
    "background-night-mobile.webp": 94999,
    "heritage-background-light.webp": 219999,
    "heritage-background-dark.webp": 219999,
    "heritage-background-mobile-light.webp": 94999,
    "heritage-background-mobile-dark.webp": 94999,
    "heritage-banner-light.webp": 160 * 1024,
    "heritage-banner-dark.webp": 160 * 1024,
    "hotspot-background-light.webp": 140 * 1024,
    "hotspot-background-dark.webp": 140 * 1024,
    "voucher-economy-daily.webp": 60 * 1024,
    "voucher-economy-weekly.webp": 60 * 1024,
    "voucher-economy-monthly.webp": 60 * 1024,
    "voucher-standard-daily.webp": 60 * 1024,
    "voucher-standard-weekly.webp": 60 * 1024,
    "voucher-standard-monthly.webp": 60 * 1024,
    "voucher-generic.webp": 40 * 1024,
}

UNSAFE_SVG_PATTERNS = [
    (re.compile(r"<\s*script\b", re.I), "<script> element"),
    (re.compile(r"\bon[a-z]+\s*=", re.I), "inline event handler"),
    (re.compile(r"javascript\s*:", re.I), "javascript: URI"),
    (re.compile(r"<\s*foreignObject\b", re.I), "<foreignObject> element"),
    (re.compile(r"<\s*iframe\b", re.I), "<iframe> element"),
    (re.compile(r"<\s*embed\b", re.I), "<embed> element"),
    (re.compile(r"<\s*object\b", re.I), "<object> element"),
]


def hex_to_rgb(h: str) -> tuple[float, float, float]:
    h = h.lstrip("#")
    if len(h) == 3:
        h = "".join(c * 2 for c in h)
    return float(int(h[0:2], 16)), float(int(h[2:4], 16)), float(int(h[4:6], 16))


def parse_color(val: str, base_rgb: tuple[float, float, float]) -> tuple[float, float, float]:
    val = val.strip()
    if val.startswith("#"):
        return hex_to_rgb(val)
    m = re.fullmatch(r"rgba\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*,\s*([0-9.]+)\s*\)", val)
    if m:
        r, g, b, a = float(m.group(1)), float(m.group(2)), float(m.group(3)), float(m.group(4))
        return (
            a * r + (1 - a) * base_rgb[0],
            a * g + (1 - a) * base_rgb[1],
            a * b + (1 - a) * base_rgb[2],
        )
    raise ValueError(f"Unsupported color syntax: {val}")


def rel_lum(rgb: tuple[float, float, float]) -> float:
    def chan(c: float) -> float:
        s = c / 255.0
        return s / 12.92 if s <= 0.04045 else ((s + 0.055) / 1.055) ** 2.4

    r, g, b = rgb
    return 0.2126 * chan(r) + 0.7152 * chan(g) + 0.0722 * chan(b)


def contrast_ratio(rgb1: tuple[float, float, float], rgb2: tuple[float, float, float]) -> float:
    l1 = rel_lum(rgb1)
    l2 = rel_lum(rgb2)
    hi, lo = max(l1, l2), min(l1, l2)
    return (hi + 0.05) / (lo + 0.05)


def parse_css_vars(block: str) -> dict[str, str]:
    block = re.sub(r"/\*.*?\*/", "", block, flags=re.S)
    out: dict[str, str] = {}
    for m in re.finditer(r"(--[a-zA-Z0-9-]+)\s*:\s*([^;]+);", block):
        out[m.group(1).strip()] = m.group(2).strip()
    return out


def resolve_var(name: str, mapping: dict[str, str], depth: int = 0) -> str:
    if depth > 6:
        raise ValueError(f"Circular CSS variable: {name}")
    val = mapping[name]
    m = re.fullmatch(r"var\((--[a-zA-Z0-9-]+)\)", val)
    if m:
        return resolve_var(m.group(1), mapping, depth + 1)
    return val


def main() -> int:
    errors: list[str] = []

    # 1. Canonical branding assets & budgets
    total_default_bytes = 0
    for filename, max_bytes in CANONICAL_BUDGETS_BYTES.items():
        path = DEFAULTS_DIR / filename
        if not path.is_file():
            errors.append(f"Missing canonical asset: {path.relative_to(ROOT)}")
            continue
        size = path.stat().st_size
        total_default_bytes += size
        if size == 0:
            errors.append(f"Empty canonical asset: {filename}")
        elif size > max_bytes:
            errors.append(
                f"Asset budget exceeded: {filename} ({size} B > {max_bytes} B)"
            )

    # Only the canonical identity may be packaged; legacy JPEGs or stray variants
    # must not silently return in a future release.
    actual_files = {p.relative_to(BRANDING_DIR).as_posix() for p in BRANDING_DIR.rglob("*") if p.is_file()}
    expected_files = {f"defaults/{name}" for name in CANONICAL_BUDGETS_BYTES}
    for unexpected in sorted(actual_files - expected_files):
        errors.append(f"Unexpected non-canonical branding asset: {unexpected}")

    # 2. SVG security scan
    svg_count = 0
    for svg_path in sorted(BRANDING_DIR.rglob("*.svg")):
        svg_count += 1
        text = svg_path.read_text(encoding="utf-8", errors="replace")
        for pat, desc in UNSAFE_SVG_PATTERNS:
            if pat.search(text):
                errors.append(f"Unsafe SVG construct ({desc}) in {svg_path.relative_to(ROOT)}")
        scrubbed = re.sub(r'xmlns(?::[a-z]+)?="https?://[^"]+"', "", text, flags=re.I)
        if re.search(r"https?://", scrubbed, re.I):
            errors.append(f"External URL reference in SVG: {svg_path.relative_to(ROOT)}")

    # 3. Hotspot Zero-CDN check (ADR-014)
    hotspot_files = sorted(HOTSPOT_DIR.glob("*.html")) if HOTSPOT_DIR.is_dir() else []
    for hf in hotspot_files:
        content = hf.read_text(encoding="utf-8", errors="replace")
        if re.search(r"https?://", content, re.I):
            errors.append(f"External URL/CDN detected in Hotspot template: {hf.relative_to(ROOT)}")

    # 4. CSP-safe pre-paint theme-init.js
    if not THEME_INIT.is_file():
        errors.append("Missing frontend/public/theme-init.js")
    else:
        js = THEME_INIT.read_text(encoding="utf-8")
        for forbidden in ("eval(", "new Function", "innerHTML", "document.write"):
            if forbidden in js:
                errors.append(f"Unsafe construct '{forbidden}' in theme-init.js")

    # 5. WCAG 2.2 AA contrast verification from tokens.css
    checked_pairs = 0
    min_ratio = 99.0
    max_ratio = 0.0
    if not TOKENS_CSS.is_file():
        errors.append("Missing frontend/src/styles/tokens.css")
    else:
        css = TOKENS_CSS.read_text(encoding="utf-8")
        prim_m = re.search(r":root\s*\{([^}]*)\}", css, re.S)
        light_m = re.search(r":root,\s*\[data-theme='day'\],\s*\[data-theme='light'\]\s*\{([^}]*)\}", css, re.S)
        dark_m = re.search(r"\[data-theme='night'\],\s*\[data-theme='dark'\]\s*\{([^}]*)\}", css, re.S)
        if not prim_m or not light_m or not dark_m:
            errors.append("Could not parse primitive, light, and dark blocks in tokens.css")
        else:
            primitives = parse_css_vars(prim_m.group(1))
            light_vars = {**primitives, **parse_css_vars(light_m.group(1))}
            dark_vars = {**primitives, **parse_css_vars(dark_m.group(1))}

            night_m = re.search(r"\[data-theme='night'\]\s*\{([^}]*)\}", css, re.S)
            night_vars = {**dark_vars, **parse_css_vars(night_m.group(1) if night_m else "")}

            light_pairs = [
                ("--wr-text-primary", "--wr-canvas"),
                ("--wr-text-primary", "--wr-surface"),
                ("--wr-text-secondary", "--wr-canvas"),
                ("--wr-text-secondary", "--wr-surface"),
                ("--wr-text-muted", "--wr-surface"),
                ("--wr-brand-primary", "--wr-surface"),
                ("--wr-on-brand-primary", "--wr-brand-primary"),
                ("--wr-state-success-text", "--wr-state-success-bg"),
                ("--wr-state-warning-text", "--wr-state-warning-bg"),
                ("--wr-state-danger-text", "--wr-state-danger-bg"),
                ("--wr-state-info-text", "--wr-state-info-bg"),
            ]
            dark_pairs = [
                ("--wr-text-primary", "--wr-canvas"),
                ("--wr-text-primary", "--wr-surface"),
                ("--wr-text-secondary", "--wr-canvas"),
                ("--wr-text-secondary", "--wr-surface"),
                ("--wr-text-muted", "--wr-surface"),
                ("--wr-brand-primary", "--wr-surface"),
                ("--wr-brand-accent", "--wr-surface"),
                ("--wr-on-brand-primary", "--wr-brand-primary"),
                ("--wr-state-success-text", "--wr-state-success-bg"),
                ("--wr-state-warning-text", "--wr-state-warning-bg"),
                ("--wr-state-danger-text", "--wr-state-danger-bg"),
                ("--wr-state-info-text", "--wr-state-info-bg"),
            ]
            for mode_name, vmap, pairs in (
                ("light", light_vars, light_pairs),
                ("dark", dark_vars, dark_pairs),
                ("night", night_vars, dark_pairs),
            ):
                surface_rgb = hex_to_rgb(resolve_var("--wr-surface", vmap))
                for fg_k, bg_k in pairs:
                    fg_rgb = parse_color(resolve_var(fg_k, vmap), surface_rgb)
                    bg_rgb = parse_color(resolve_var(bg_k, vmap), surface_rgb)
                    ratio = contrast_ratio(fg_rgb, bg_rgb)
                    checked_pairs += 1
                    min_ratio = min(min_ratio, ratio)
                    max_ratio = max(max_ratio, ratio)
                    if ratio < 4.5:
                        errors.append(
                            f"WCAG AA failure ({mode_name} {fg_k} on {bg_k}): {ratio:.2f}:1 < 4.5:1"
                        )

    if errors:
        print("VIS_GATES_FAIL:")
        for e in errors:
            print(f"  - {e}")
        return 1

    print(
        f"VIS_GATES_PASS: {len(CANONICAL_BUDGETS_BYTES)} canonical assets "
        f"({total_default_bytes / 1024:.1f} KB total), {svg_count} SVGs clean, "
        f"{len(hotspot_files)} Hotspot Zero-CDN files clean, theme-init.js CSP-safe, "
        f"WCAG 2.2 AA {checked_pairs}/{checked_pairs} pairs PASS ({min_ratio:.2f}:1–{max_ratio:.2f}:1)."
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())
