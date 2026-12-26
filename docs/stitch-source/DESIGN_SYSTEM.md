---
name: "Wi-Fi Roam / تجوال واي فاي"
description: "Verified ISP operations design system for Wi-Fi Roam (تجوال واي فاي) across Admin, Partner, Public, and Hotspot shells."
---

## Overview

Wi-Fi Roam / تجوال واي فاي is a carefully maintained ISP and roaming Wi-Fi operations platform. The interface prioritizes operational clarity, high-contrast data legibility, and calm precision over decorative flourishes. White surfaces sit on a cool slate canvas with crisp 1px borders, subtle `shadow-sm` elevation, and deep teal (`#0F766E`) reserved strictly for primary actions and active navigation states.

- **Audience:** Network administrators, operations engineers, partner network owners, and roaming Wi-Fi guests.
- **Style:** Corporate / Modern ISP operations UI — flat panels, aligned tabular data, whitespace hierarchy, and zero decorative clutter.
- **Default Directionality:** RTL Arabic (`dir="rtl"`) is the default reference design, with matching LTR English support.

## Colors

All colors are verified project tokens. Semantic status colors are used exclusively to communicate real operational state alongside a text label or icon—never as decoration or color alone.

- **Primary:** Deep teal (`#0F766E`, hover `#115E59`) for primary actions, focus accents, and active state. Soft teal (`#F0FDFA`) highlights active navigation items.
- **Surfaces & Ink:** `#FFFFFF` cards and headers on `#F8FAFC` canvas, `#E2E8F0` structural borders, `#0F172A` primary ink, `#475569` secondary text, `#64748B` muted metadata.
- **Danger:** Rose (`#BE123C`, hover `#9F1239`) for destructive actions only.
- **Status Pairs:** Emerald (`#ECFDF5` / `#065F46`) for active/accepted, Amber (`#FFFBEB` / `#92400E`) for provisional/warning, Rose (`#FFF1F2` / `#9F1239`) for error/blocked, Sky (`#F0F9FF` / `#075985`) for informational, and Neutral Slate (`#F1F5F9` / `#334155`) for unknown/offline.

```yaml
colors:
  primary: "#0F766E"
  on-primary: "#FFFFFF"
  primary-hover: "#115E59"
  on-primary-hover: "#FFFFFF"
  primary-soft: "#F0FDFA"
  on-primary-soft: "#0F766E"
  surface: "#FFFFFF"
  on-surface: "#0F172A"
  surface-canvas: "#F8FAFC"
  on-surface-canvas: "#0F172A"
  border: "#E2E8F0"
  border-strong: "#CBD5E1"
  text-secondary: "#475569"
  text-muted: "#64748B"
  danger: "#BE123C"
  on-danger: "#FFFFFF"
  danger-hover: "#9F1239"
  on-danger-hover: "#FFFFFF"
  status-success: "#ECFDF5"
  on-status-success: "#065F46"
  status-warning: "#FFFBEB"
  on-status-warning: "#92400E"
  status-danger: "#FFF1F2"
  on-status-danger: "#9F1239"
  status-info: "#F0F9FF"
  on-status-info: "#075985"
  status-unknown: "#F1F5F9"
  on-status-unknown: "#334155"
```

## Typography

**IBM Plex Sans Arabic** serves as the primary typeface across Arabic RTL and bilingual UI, paired with **Inter** for Latin characters and system fallback. All numeric IDs, currency amounts (`YER` to 2 decimal places), byte counts, and timestamps (`Asia/Aden`) use Western digits `0–9` with `tabular-nums` and isolated LTR (`dir="ltr"`) where appropriate.

Icons: Lucide

```yaml
typography:
  headline-lg:
    fontFamily: "IBM Plex Sans Arabic"
    fontSize: 24px
    fontWeight: 600
    lineHeight: 32px
  headline-md:
    fontFamily: "IBM Plex Sans Arabic"
    fontSize: 18px
    fontWeight: 600
    lineHeight: 28px
  title-sm:
    fontFamily: "IBM Plex Sans Arabic"
    fontSize: 16px
    fontWeight: 600
    lineHeight: 24px
  metric-lg:
    fontFamily: "IBM Plex Sans Arabic"
    fontSize: 24px
    fontWeight: 600
    lineHeight: 32px
    fontFeature: "\"tnum\" 1"
  body-md:
    fontFamily: "IBM Plex Sans Arabic"
    fontSize: 14px
    fontWeight: 400
    lineHeight: 22px
  body-sm:
    fontFamily: "IBM Plex Sans Arabic"
    fontSize: 13px
    fontWeight: 400
    lineHeight: 20px
  label-lg:
    fontFamily: "IBM Plex Sans Arabic"
    fontSize: 14px
    fontWeight: 500
    lineHeight: 20px
  label-md:
    fontFamily: "IBM Plex Sans Arabic"
    fontSize: 13px
    fontWeight: 500
    lineHeight: 18px
  label-sm:
    fontFamily: "IBM Plex Sans Arabic"
    fontSize: 12px
    fontWeight: 500
    lineHeight: 16px
```

## Layout & Spacing

The system follows a strict **4px / 8px spacing rhythm**.
- **Admin Shell (1440×900 desktop reference):** `64px` white top header with thin `1px` bottom border (`#E2E8F0`), `240px` logical-start collapsible navigation sidebar, `24px` desktop page padding (`16px` mobile), and `16px–24px` section spacing.
- **Public / Guest Shell:** Centered header and content within `max-w-6xl` (`1152px`), forms centered at `440px–520px`.
- **Hotspot Shell:** Mobile-first `360px`, form/status max `440px`, tables up to `720px`.
- **Controls:** Form fields `42px–44px` height, touch action targets minimum `44px`.

```yaml
spacing:
  xs: 4px
  sm: 8px
  md: 12px
  lg: 16px
  xl: 24px
  2xl: 32px
```

## Elevation & Depth

Flat white panels (`#FFFFFF`) sit directly on the slate canvas (`#F8FAFC`), separated by `1px` `#E2E8F0` borders and subtle `shadow-sm`. Reserve cards for distinct operational modules rather than wrapping every paragraph. Never use glassmorphism (`backdrop-blur`), neon glows, or heavy multi-layered shadows.

## Shapes

Cards use `12px` (`rounded-xl`) corners. Buttons, form inputs, and navigation items use `8px` (`rounded-lg`) corners. Compact status badges use `6px` (`rounded-md`) or subtle `9999px` pills without oversized padding.

```yaml
rounded:
  sm: 4px
  md: 6px
  DEFAULT: 8px
  lg: 12px
  full: 9999px
```

## Motion & Micro-interaction

Transitions are crisp, understated, and strictly honor `prefers-reduced-motion`. Animate only color, opacity, and transform—never layout geometry.

```yaml
motion:
  state-change:
    duration: 120ms
    delay: 0ms
    timingFunction: ease-out
  surface-enter:
    duration: 180ms
    delay: 0ms
    timingFunction: cubic-bezier(0.2, 0, 0, 1)
```

## Voice & Content Strategy

- **Language & Copy:** Natural, direct Arabic in the RTL reference design with matching English LTR equivalents. Never mix English placeholder filler into Arabic copy.
- **Numbers & Units:** Always use Western digits `0–9` with `tabular-nums`. Format currency as `YER` with exactly 2 decimal places (`1,250.00 YER`), usage in integer bytes/seconds or explicit units, and timestamps in `Asia/Aden`.
- **States:** Clearly distinguish loading, confirmed empty, error with retry, permission denial, and stale/offline with actual observation timestamp. Label mock fixtures as `SAMPLE` in frame annotations, never as permanent UI.

## Components

Component implementations live as individual HTML sticker sheet files in
`components/`. Each file contains the canonical, styled HTML components with
`<!-- COMPONENT: name -->` comment markers. Read each file before use.

- **Badge** → `@components/badge.html` — `badge-numeric`, `badge-dot`
- **Button** → `@components/button.html` — `button-primary`, `button-icon`, `button-with-icon`
- **Card** → `@components/card.html` — `card-elevated`, `card-action`, `card-interactive`, `card-interactive-2`
- **Input Field** → `@components/input-field.html` — `input-field-text`, `input-field-icon`
- **Table** → `@components/table.html` — `table-standard`, `table-interactive`, `table-selectable`

## Do's and Don'ts

- **Do** use the verified AppShell logo mark: the official `uploads/1797889311101-bb8f9d.jpg` emblem inside a `40px` (`w-10 h-10`) `rounded-lg` frame with adjacent `تجوال واي فاي` / `Wi-Fi Roam` wordmark.
- **Do** use `dir="rtl"` on `<html>` for the Arabic reference design, mirroring layout and navigation while keeping numeric IDs/amounts isolated LTR.
- **Do** use Lucide outlined `16px–20px` icons only where they aid scanning.
- **Do** keep visible 2px focus rings (`focus-visible:ring-2`) and accessible >= 4.5:1 text contrast.
- **Don't** use gradients, glassmorphism (`backdrop-blur`), oversized pills, neon, excessive rounded cards, generic illustrations, emoji, fake reviews, decorative metrics, stock photography in admin, trendy floating menus, or decorative text.
- **Don't** use color alone to convey status; always pair with a clear label or icon.
