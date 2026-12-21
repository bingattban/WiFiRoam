# Wi-Fi Roam | تجوال واي فاي — Versioned Hotspot Captive Portal (`hotspot/v1`)

## Overview (Step 21.5 — A13, A14)
Lightweight, zero-external-CDN, mobile-compatible Arabic (`rtl`) and English (`ltr`) captive portal pages designed for MikroTik RouterOS v6 and v7 Hotspot profiles.

## Included Files
- `login.html`
- `wifi-roam-login.html` (standalone unified Wi-Fi Roam page for coexistence patch mode): Direct unified voucher & local hotspot card login without any account registration.
- `status.html`: Active connection status, remaining data/time allowance (Western digits `0–9`), and POST disconnect.
- `logout.html`: Clean bilingual post-logout confirmation.
- `error.html`: Clear error presentation with return link to login.

## Security & Coexistence Guarantees
- **All 3 Unified Credential Modes**: Supports `CODE_ONLY`, `EQUAL_CREDENTIALS`, and `DISTINCT_CREDENTIALS` seamlessly.
- **No Secrets in URLs or Logs**: Forms submit strictly via `POST` (`method="post"`), and client scripts never log credentials or append them to query strings.
- **Local Coexistence Preserved**: Local MikroTik Hotspot users and User Manager profiles remain untouched. If the central RADIUS cloud is unreachable, only new unified roaming logins fail cleanly while local hotspot cards continue operating normally.
- **Hardware Verification Status**: Pages are versioned and statically verified in this repository; live physical MikroTik hardware verification is tracked under Group G (Phases 26–29).

## Authentication & Security Notes
- Supports both `http-chap` (via conditional `$(if chap-id)` inline zero-CDN MD5) and `https` / `http-pap`.
- For production deployments, prefer `https` login-by where certificates are available, and keep `SafeHotspotPatchEngine` anchors (`<body>`, `<form`, `</form>`, `</body>`) intact.
