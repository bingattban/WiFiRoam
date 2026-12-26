# WiFiRoam — Stitch functional follow-up (2026-12-24, Asia/Aden)

Baseline: WiFiRoam-v4.0-Stitch-Code-Integrated.zip. Owner requested linking existing backend services first, then implementing missing foundations. Local changes only. No GitHub push, real data, external deployment or imported image assets.

All 88 previously reference-only variants now have an **adapted runtime counterpart** (not a claim of exact individual variant parity). The previous 358 related runtime variants remain mapped without re-certifying every design-specific control. The sanitized 446 reference HTML variants remain non-executable design references. See SCREEN_RUNTIME_MAPPING.tsv.

| Area | Variants | Functional connection | Unqualified or deliberately excluded |
|---|---:|---|---|
| Onboarding/legal/directory/change requests | 36 | Published immutable consent versions and approval reference; public application confirmation and receipt/status; administrator review; published point-of-sale directory; tenant-bound change request intake | No legal text invented, no OTP/email/SMS provider, bank/password collection, or automatic partner provisioning; direct registry changes stay in existing authorized registry endpoints |
| Router revision/recovery | 8 | Desired registry snapshots, observed HotSpot profile evidence, idempotent review intake with status, cancellation and audit | Full-device observed drift, real reconnect, restore execution require authenticated qualified transport and physical proof; never labeled successful merely on contact |
| Partner | 16 | Scoped tariff/commission versions, notification reading, account/profile and existing account security, partner support request and administrative review | No partner write to finance/routers, no calculated network-specific rule that does not exist, no external delivery or synthetic contact/bank data |
| Settings/audit | 20 | Default locale and personal preferences, existing quota/expiry alert rules, server-side audit filters, detail and redacted metadata | No unqualified operational disconnect alerts, external channels, secret management, audit export or comprehensive visual customization |
| HotSpot | 8 | Existing original local page preservation, public network/package/sales directories, local pre-auth unavailable guidance, admin-produced offline bilingual catalog | No walled-garden changes, automatic publication or router file writes; actual RouterOS v6/v7 devices must be qualified |
| Total | 88 | Linked to runtime features (adapted) | Field and exact variant qualification remain separate |

## New data and security boundaries
- Three new functional modules plus router review use additive migrations 000003–000006; no financial records reallocated or old amounts distributed.
- Partner release middleware explicitly permits only narrowly scoped POST request intake for support/ticket and data-change requests, in addition to pre-existing security/report actions. The partner's business data remains read-only. Server controllers enforce role and active tenant membership, validations and idempotency.
- No credentials or legal document content are fabricated; the owner must publish approved legal text, and the public application issues a receipt secret whose hash alone is stored.
- Router snapshots include allowlisted registry fields rather than credentials/full RouterOS exports, and do not attest to actual configuration. Recovery review is an auditable manual workflow; underlying existing HotSpot guarded recovery remains available via admin login-page management.
- Offline catalog HTML is generated from active registry, commercially approved effective packages and explicitly published sales locations with escaped text and no scripts/remote dependencies; it is never deployed automatically. Catalog export is capped at 500 items per section; public package pagination does not rely on that cap.
- No customer account or checkout introduced. Financial allocation decisions from v4.0 unchanged: legacy payments remain unallocated; future allocations are explicit.

## Deployment and remaining work
Run migrations only after a backup and restore rehearsal. Populate real legal text and directory entries via authorized administration. Actual SMS/email identity verification, operational alert transport/monitoring, full device config read-back/reconnect/restore, and physical RouterOS v6/v7 deployment must be qualified separately; no test uses a live subscriber or router. Do not disable access or add a walled garden to make directory pages work before authentication.

Verification output for this follow-up is in evidence/followup-*; earlier evidence files describe the baseline, not the changes reviewed here.

## Local verification results
- Full Laravel suite on MariaDB 10.11: **180 passing tests, 2634 assertions** (including the new onboarding, settings, partner, router and catalog integration tests).
- Full Vitest suite: **64 passing tests, 20 test files**. TypeScript, Prettier, Vite build, Pint and PHPStan passed. ESLint has zero errors; its Vue formatting-style warnings conflict with the existing Prettier conventions. Vite reports an advisory about a JavaScript chunk above 500 kB; neither warning constitutes a clean warning-free release.
- OpenAPI route sync: **161 paths, 177 operations**. Code-only reference verifier: **446** HTML variants. New protected routes verified to carry auth, release portal and MFA middleware.
- Chromium actual API mobile RTL smoke: public packages/legal readiness, administrative requests, audit, router review and partner tariffs/notifications verified on isolated test data and 390px viewport; no document overflow or page JavaScript exceptions in these checked views. A prior audit layout overflow was resolved using mobile cards instead of the wide table.
- No production provider, live RouterOS device, or field restore was executed. No broader claim of complete product acceptance is made.
