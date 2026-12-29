# Wi-Fi Roam | تجوال واي فاي — UI Guidelines & Design System

## 1. Visual Identity & Brand Naming (A02 / 20.1)
- **Official Name (Bilingual)**: `Wi-Fi Roam` (English) and `تجوال واي فاي` (Arabic).
- **No Legacy or Upstream Clones**: Interfaces follow an original Wi-Fi Roam visual system (maritime slate & deep teal signal palette) rather than cloning upstream RADIUSdesk or unrelated admin templates.
- **Digits Standard**: All numeric values (data quotas in decimal GB, currency amounts in YER/SAR/USD, voucher codes, dates, counts, percentages, and pagination indices) MUST use Western Arabic digits (`0–9`) with `tabular-nums` alignment in both Arabic (`rtl`) and English (`ltr`) locales.

## 2. Design Tokens (`frontend/src/design/tokens.ts` & `frontend/src/style.css`)
- **Brand Colors**:
  - Primary Action: `--wr-brand-primary` (`#0f766e` / `teal-700`, hover `#115e59`)
  - Deep Ink / Heading: `--wr-brand-ink` (`#0f172a` / `slate-900`)
  - Canvas Background: `--wr-canvas` (`#f8fafc` / `slate-50`)
  - Elevated Surface: `--wr-surface` (`#ffffff`)
  - Subtle Border: `--wr-border` (`#e2e8f0` / `slate-200`)
- **Semantic Status Tokens**:
  - `success`: Emerald (`#047857` text on `#ecfdf5` surface)
  - `warning`: Amber (`#b45309` text on `#fffbeb` surface)
  - `danger`: Rose (`#be123c` text on `#fff1f2` surface)
  - `info`: Sky (`#0369a1` text on `#f0f9ff` surface)
  - `neutral`: Slate (`#334155` text on `#f1f5f9` surface)
- **Typography**:
  - Heading Stack: `'Tajawal', 'Cairo', system-ui, -apple-system, sans-serif`
  - Self-hosted licensed fonts: `frontend/public/assets/fonts/`; no CDN. Cairo variable font replaces redundant static Cairo weights. Router-local captive portal assets remain independent.
  - Primary Stack: `'Cairo', 'Tajawal', system-ui, -apple-system, sans-serif`
  - Monospace (voucher codes, NAS IDs, hashes): `'JetBrains Mono', ui-monospace, SFMono-Regular, monospace`
  - Numeric alignment: `.wr-num` (`font-variant-numeric: tabular-nums; unicode-bidi: isolate;`)
- **Spacing & Radii**:
  - Card container radius: `16px` (`rounded-2xl`), controls: `8px` (`rounded-lg`), badges: pill (`rounded-full`).
  - Logical CSS properties (`ms-*`, `me-*`, `ps-*`, `pe-*`, `text-start`, `text-end`) are required for automatic RTL/LTR mirroring.

## 3. Shared Component Library (`frontend/src/components/ui/`)
All portals (`GuestVoucherPortal`, `PartnerPortal`, `AgentPortal`, `AdminOperationsPortal`) MUST use the shared components rather than duplicating form, table, dialog, or alert markup:
- `UiButton`: `primary | secondary | ghost | danger`, sizes `sm | md | lg`, built-in `loading` indicator.
- `UiInput` & `UiSelect`: labeled inputs with `error`, `hint`, `aria-invalid`, `aria-describedby`, and optional `dir="ltr"` for codes/identifiers.
- `UiForm`: structured form wrapper with validation error preservation.
- `UiTable` & `UiPagination`: responsive tables with empty/loading states, mobile column priority (`hideOnMobile`), and Western-digit pagination.
- `UiDialog` & `UiConfirmDialog`: accessible modal dialogs (`role="dialog"`, `aria-modal="true"`, Escape handling, Tab focus trap, automatic focus restoration on close) for sensitive financial/network confirmations.
- `UiAlert` & `UiStatePanel`: standardized `loading`, `empty`, `error`, `warning`, and `success` states.

## 4. UI State & Honesty Rules (20.3)
- **No False Success**: Success banners and state transitions are displayed ONLY after an actual confirmed backend response.
- **Preserve User Input on Error**: Validation or network failures MUST retain the user's entered form values so they can correct and retry without retyping.
- **Accessible Live Regions**: Loading/success announcements use `role="status"` (`aria-live="polite"`); errors and warnings use `role="alert"` (`aria-live="assertive"`).

## 5. Accessibility Guidelines — WCAG 2.2 AA Considerations (20.7)
- **Audit Honesty Note**: These guidelines address practical WCAG 2.2 AA requirements across keyboard navigation, focus management, semantic labels, and contrast. **Full WCAG 2.2 AA certification is NOT claimed** until an independent external accessibility audit is completed on the production deployment.
- **Keyboard Navigation & Skip Link**:
  - `AppShell` provides a keyboard-accessible skip-to-main-content link (`#main-content`) visible on focus.
  - Every interactive control (`UiButton`, `PortalNav` items, locale switcher, dialog close button) uses visible `focus-visible` outlines (`ring-2 ring-wr-primary`).
  - Active navigation items expose `aria-current="page"`; mobile drawer toggles expose `aria-expanded`, `aria-controls`, and close on `Escape` returning focus to the toggle button.
- **Modal Focus Trapping & Restoration (`UiDialog`)**:
  - Opening a modal moves keyboard focus into the dialog and traps `Tab` / `Shift+Tab` inside the modal boundary.
  - Closing a modal (via button, backdrop, or `Escape`) restores focus to the triggering element.
- **Form Labels & Error Announcements**:
  - Every input/select is programmatically bound to a `<label>` (visible or `sr-only`), marks invalid states with `aria-invalid="true"`, and links error/hint text via `aria-describedby` with `role="alert"` for errors.
- **Color Contrast Floors**:
  - Primary brand action `#0f766e` with `#ffffff` text exceeds `5.4:1` contrast (AA normal text).
  - Body text (`#0f172a`), secondary copy (`#475569` / `slate-600`), and error text (`#be123c` / `rose-700`) on white surfaces maintain readable contrast (`>= 4.5:1`).
  - Decorative icons carry `aria-hidden="true"` so screen readers announce concise text labels rather than redundant SVG noise.


## Login Page Management — OD-20261220-HOTSPOT

[H] Owner decision OD-20261220-HOTSPOT — Login Page Management. Preserve participating networks' original HotSpot pages, styling, advertisements, existing functions, credentials, local card/HotSpot/User Manager/local RADIUS systems and local Internet egress. Add one standardized Wi-Fi Roam unified-card login button to a verified safe position in the original page; open a separate branded, locally stored unified HotSpot login page on the same router. No replacement of the original local page, required user account, phone app, public Internet before authentication or mandatory central-page dependency. The authorized central Network Connector connects over approved VPN, inventories each device/profile and original files/settings, stores and verifies an encrypted independent pre-change backup, prepares isolated versioned assets and minimal reversible patch, previews exact diff, obtains scoped authorization, stages/uploads and activates only via compatible secure adapters, verifies both actual local and unified login paths and original functionality, then records per-router/profile evidence or safely restores. Support RouterOS v6/v7 only when individually qualified; unsupported custom template, transport, storage or local-auth path blocks publishing. No arbitrary overwrite or production changes without recorded authorization. Add the Login Page Management administrative section with preview, design editing, target selection, publish to one or all qualified authorized networks, deployment verification, installed version, previous release restoration, button removal and original-file/settings restoration. Router detail contains scoped preview, add/update/move/hide/show/remove button, restore original, status and history; both UI entry points use the same service, permissions, events and records. See Wi-Fi-Roam-Hotspot-Page-Management-Specification-EN-v1.1.txt for binding UI, security, state and acceptance details.
LP-01 and LP-06 in docs/LOGIN_PAGE_MANAGEMENT_SPEC.txt define UI. This is a candidate replacement based on supplied prior snapshot; compare current SHA before applying.

## V1.4 approved consistency and execution placement

APPROVED V1.4 CONSISTENCY AND EXECUTION-ENVIRONMENT CLARIFICATION (2026-12-20)
1. The current release has no direct customer purchase, on-server sale/payment capture, checkout, recharge, renewal-for-payment or customer refund (unused or partly used cards); no ordinary refund window or approval role. Authentic authorized externally evidenced sale/inventory/funding records are separate; no fictitious financial event. Authorized cancellation is not a repayment. Linked accounting corrections/reversals remain mandatory. Unused or expired allowance creates no usage billing, network payable, usage revenue or customer cash balance. Only actual confirmed consumption is settled per serving network. Platform and agent commission agreement/basis/version controls remain unchanged.
2. Approved YER two-decimal display, exact internal monetary precision, one effective tariff across common/per-network/per-package options, versioned prices/policies/commissions and no retroactive financial recalculation remain binding. Models for data/time/combined/data-unlimited are supported; time-only and open/data-unlimited commercial activation deferred; future open network settlement on confirmed bytes only. Interim accounting: 300 seconds; local bounded enforcement and prompt Start/Stop/reconciliation remain mandatory.
3. Phase 04 designs existing-module Page Management and Backup & Recovery service/API ownership; Phase 05 designs scoped target/profile, page draft/release/manifest, immutable original baseline, prior/pre-change snapshot, desired vs verified observed deployment/version, job/consent/audit; backup policy/provider/job/catalog/log checkpoint/key reference/status/evidence. Phase 08 shared settings/jobs and Phase 09 RBAC; Phase 10 Connector plus protected router-file baseline and lab fixtures. Final branded router-local assets in 20/21.5. No dependency on the future Phase 24 full database backup to protect an original page in Phase 10. All page actions share one Connector, existing authorization and exact per-profile scope. No page action changes accounting, local login or WAN routing.
4. Backup & Recovery in Phase 21 is a real role-restricted navigation, validated persisted settings and available real status/account action contract; missing runner/provider actions must be disabled with explicit Phase 24 reason, never active fake controls or invented status. Phase 21.11 and 23.7 verify existing available actions and record the only staged backup-specific capability, assigned to 24.5–24.10 (not permission to defer unrelated required functions). Phase 24 completes all backup UI actions, actual local/Google Drive transfer, automatic encryption, manual and automatic jobs, schedule/count, actual quota/unknown state, independent key and verified off-host binary-log chain and recovery; 24.10 is full acceptance. Use a separate disposable Linux recovery environment and authorized free Google Drive test account, no production VPS required. If provider/account/space is unavailable, local independent recovery can prove generic recovery only; actual Drive proof and required acceptance remain blocked/pending, with needed owner access explicitly reported; no substitute fake pass. Production account/destination requalified in 26–28.
5. Defaults: full backup every 6h; maximum 20 verified full snapshots (oldest pruned only after new verified replacement; transient staging not counted); names include Asia/Aden weekday/date/time and unambiguous UTC/unique identifier. Admin may adjust schedule/count within cap and recovery targets. Original router baseline/pre-change records and needed incremental log chain are protected separately, not rotated as the 20 full database snapshots. Automatic encrypted transfer, protected independent recovery key, real quota/status, no implicit deletion on account change, no paid service without separate approval. Off-host binlogs continuously/within 15 minutes; target RPO <=15 min, RTO <=60 min including recovery reconciliation, actual measured proof required. Never claim local-only results as external success.
6. Environment classification: local drafting/implementation/tests may use isolated Linux/Docker/VM and real MariaDB/FreeRADIUS. Preserve owner-directed step-by-step authorization, PR and exact-candidate CI workflow; no unsupported forward progression. Linux Core and Linux Release run concurrently; required Release tests before final package/image, applicable artifact checks then both paths pass on actual candidate SHA before merge; no Windows packages for this Linux project. Phase 24 and 25 software implementation/qualification can be conducted in isolated lab without production VPS; exact CI/Alpha gate still required. Phase 26.1–26.2 sizing/research local; 26.3–26.8 actual authorized VPS/DNS/TLS/security/VPN/provider/monitoring. Phase 27 exact candidate staging and authorized actual router/profile evidence; Phase 28 local preparation/software checks plus actual multi-network device/field/pilot evidence; Phase 29 local planning only until real accepted RC, approved terms and explicit production deployment authorization. No simulation certifies field operation, no unauthorized purchase/deployment/router mutation, and no unperformed test claimed passed. Preserve phase gates and existing special step order 06.4 before 06.1–06.3, 12.5 before 12.2–12.4.
7. The corrections reconcile approved requirements and placement, not new commercial decisions or new roadmap IDs. All active source references are the versions bundled in this release: Technical Specification v2.3, Master Development Roadmap v2.3, Mandatory AI Development Rules v2.3, Owner Decisions EN v1.2, Login Page Management Specification EN v1.1, Detailed Implementation Guide EN v1.4 and execution package EN v1.4. Earlier releases are historical only. All unresolved actual tariff/contract/funding values, provider access/capacity, qualification, legal/application readiness and implementation evidence remain genuinely pending.
