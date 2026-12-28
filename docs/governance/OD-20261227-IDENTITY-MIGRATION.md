# OD-20261227 — Identity migration and recovery channel

Owner decisions recorded on 2026-12-27 (Asia/Aden), resolving the two open decisions identified in the completion-gap audit (GAP-002 / GAP-001).

## Approved migration rule

The owner selected:

> الإبقاء على دخول البريد مؤقتاً للحسابات القديمة فقط، وإلزامها بتعيين اسم مستخدم فريد عند أول دخول ناجح (موصى به)

Legacy accounts that currently rely on email may use email sign-in temporarily and must choose a unique username on their first successful login. New accounts must not use the legacy email-login exception. The transition must preserve the existing account ID, roles, wallet, purchased vouchers, and all financial and audit history. The first-login transition must not grant access beyond the account's existing authorization or bypass mandatory privileged MFA. The email-login exception ends for the account once the username has been set. No automatic account linking, role conversion, deletion, or retroactive financial changes are approved.

## Approved recovery channels

The owner selected the following proposal:

> في GAP-001، هل تعتمد استرداد الحساب عبر بريد سبق التحقق منه باستخدام SMTP يضبطه المدير، وعند غياب البريد الموثق عبر مراجعة إدارية لإثبات الملكية، دون OTP للهاتف أو خدمات مدفوعة؟
>
> نعم، أعتمد هذه الطريقة

Recovery through email is permitted only for a previously verified email address, using SMTP configured by the authorized administrator. Accounts without a verified email require authorized administrative review of proof of ownership; no telephone OTP and no paid delivery service are approved. A review outcome alone is not proof of ownership. Preserve anti-enumeration, single-use expiry, rate limits, protected secrets and immediate revocation of existing sessions on successful recovery.

## Scope and delivery status

These decisions resolve the migration and recovery-channel questions, not production acceptance. They do not supersede the existing customer access authorization or permit additional financial, agent, or network capabilities. Implementation requires a staged schema/API/UI migration, explicit tests of legacy and new accounts, an actual configured mail delivery path and a controlled administrative recovery workflow. Field delivery and production qualification remain separately gated.

## GAP-002 — staged implementation

The first slice adds a nullable unique username, username sign-in, and a legacy sign-in assignment flow. The transition gate (`wifi_roam.require_username_transition`) is deliberately disabled in source configuration: existing accounts retain their current email login until all account-creation paths are migrated, mandatory MFA and legacy transition compatibility are verified in CI, and the complete rollout is approved. With the gate enabled, legacy users must satisfy authentication (including privileged MFA enrollment/verification) and select an available username before receiving a normal API token. Previous sessions and password reset tokens are revoked; account identity and relations are retained.

Remaining: migrate customer registration, administrative account creation and bootstrap; email/phone rules and verification; unified sign-in routing and full rollout checks. GAP-001 recovery delivery and administrative review remain open. No production activation or completion claim.


### GAP-002 — account creation integration

Customer registration and super-administrator account creation now accept a normalized unique username (3–64 ASCII letters/digits, dots, hyphens or underscores, beginning with a letter or digit). The web forms require it, and the API requires it when the existing rollout gate is enabled. A supplied username immediately becomes the only supported login identifier for that account. Duplicate usernames are rejected across roles, including database uniqueness conflicts; wallet and role creation remain transactional. The temporary API compatibility for omitted usernames stays in place only while the rollout gate is disabled. Existing email requirements, privileged account authorization and customer wallet behavior are unchanged.

Remaining rollout prerequisites: bootstrap username configuration, optional email with verification, required unique normalized phone, terms consent, password policy, routing and acceptance tests. Do not enable the rollout gate yet.


### GAP-002 — protected initial administrator

New installations now require an explicitly selected username through the installer and the CLI-only bootstrap service. It is validated against the same username policy and normalized before account creation; no default identity or legacy email-login exception is created by bootstrap. The installer fingerprint binds the normalized username and email to the protected installation state, and the persisted account's username, email, role and generated password hash must match before service startup. A different identity on repeat/resume fails closed. Existing installations keep their existing accounts, and a changed installer/source requires the established upgrade or reviewed recovery procedure, not a fresh installation.

The normal username sign-in and MFA enrollment flow remains unchanged. The rollout gate remains off pending the remaining identity prerequisites (email verification/optionality, phone uniqueness, terms, password policy and unified routing).


### GAP-002 — email ownership verification foundation

An authenticated account may request and confirm a short-lived single-use verification token via administrator-configured encrypted SMTP. The token is stored only as a SHA-256 hash, scoped to account and current email, and invalidated on sensitive email change. The customer profile has a functional verification form. SMTP failure is not reported as success; no log-mailer or paid service is used. Existing accounts are not blocked by the new verification status while the staged identity rollout remains disabled. Optional email schema and registration, verification enforcement, privileged UI integration and verified-email recovery remain subsequent work. No actual provider delivery or production qualification is claimed.


### GAP-002 — optional customer email

Self-registration may omit email when a valid username is provided. The unique email index is retained; absent email uses NULL, and rollback refuses to discard email-less accounts. The customer account and wallet remain transactional, username sign-in remains supported, and existing email-based login is preserved for legacy accounts with no username. Customer profile and staff search expose the username and distinguish absent email from pending verification. Existing non-commercial gift transfer can address a user by username without revealing their email. Privileged account email requirements are unchanged. Verification access enforcement and administrative recovery for accounts without verified email still need implementation, and the rollout gate remains off.


### GAP-002 — interactive password policy

New customer registrations require 8–128 characters, a number and a punctuation/symbol character (whitespace alone does not qualify). The existing stricter minimums of 10 for administrator-created accounts and 12 for password change/reset remain intact; all three interactive credential-writing paths apply the same number and symbol requirements. Existing valid credentials are not invalidated, and sign-in does not retroactively enforce the new password creation policy. UI checks and prompts match the API; the server is authoritative. CLI bootstrap and actual email recovery delivery are separate paths. Reference: Laravel 12 validation documentation (https://laravel.com/docs/12.x/validation#validating-passwords). Phone normalization and conflict migration decisions remain pending; the rollout gate remains disabled.


### GAP-002 — owner-approved phone identity and legacy conflicts

The owner accepted Yemeni local mobile numbers, the corresponding bare 967 country-code form, and international numbers with a country code; canonical storage uses + and Western digits (E.164-shaped, at most 15 digits). Arabic/Persian digits and common formatting are normalized. This is syntax normalization, not ownership verification. No OTP or paid service is introduced.

New customer self-registration and administrator-created customer accounts require a phone. Other administrator-created accounts may provide a phone; all account phone claims share one unique registry. Ordinary onboarding business-contact numbers are not account identities and remain separate. The migration retains raw legacy profile values and user IDs, creates canonical reservations, and marks duplicated canonical numbers as reserved without an owner. Existing accounts, wallets, cards and history remain intact. Missing or malformed legacy values remain reviewable. Customer and staff views surface review status. A reviewed account modification may assign a free number, or explicitly confirm a reserved legacy number only after no other account references it. No automatic transfer or account merge. Review uses the existing authorized modification workflow and session revocation; actual ownership evidence is an operational responsibility, not provided by a phone string or review note alone.

Run migration only in the established upgrade/backup flow with application writes stopped. Rollback with phone identities refuses rather than losing data; use reviewed recovery. Email enforcement, terms consent, recovery and final rollout remain pending.

### GAP-001 — verified-email recovery, token protocol and session revocation

This batch implements three linked recovery steps: (1) deliver a short-lived recovery code only to an already verified email using the shared encrypted SMTP configuration; (2) bind the stored digest to the account and email, reject legacy undelivered token digests, consume it once under the account lock, and discard the matching digest on delivery failure; (3) rotate the password and revoke API tokens, database sessions and remember-me credentials, with bilingual recovery instructions. SMTP failures and unverified/unknown accounts retain the same public acceptance response. This does not guarantee delivery or identical response timing; live SMTP qualification is pending. Old undelivered codes must be requested again. No phone OTP, paid service, MFA bypass or financial change is introduced.

The administrative proof-of-ownership recovery workflow, mandatory email verification access enforcement and versioned terms consent remain open. The identity rollout gate remains disabled. Automated mail tests use a fake transport; deployment requires a real approved SMTP configuration and operational qualification.

References: Laravel 12 mail testing and delivery (https://laravel.com/docs/12.x/mail), database sessions (https://laravel.com/docs/12.x/session).

### GAP-001 — administrative review for accounts without verified email

Three linked steps implement the alternate channel: claimant request, authenticated proof-of-ownership review, and single-use password reset. The browser creates a high-entropy private secret locally; only its SHA-256 digest and a generic request reference reach the request API. The claimant shares only the reference and independently proves ownership to an authorized administrator. The administrator must locate the exact review, record an external evidence reference, and reauthenticate with their current password and TOTP. Approval is unavailable for inactive accounts, verified-email accounts, changed credentials/identifiers, self-review, or expired requests; it does not disable MFA. The claimant can then reset with the reference and private secret within 30 minutes, consuming approval atomically and revoking API tokens, database sessions and remember-me credentials. No raw secret is returned by the API or stored in the review database. No account enumeration in public response shape, paid service, phone OTP, or financial changes.

Actual identity-proof verification is an operational responsibility: the evidence reference is not itself sufficient proof, and no automatic approval is claimed. Live SMTP delivery and timing resistance, reviewed recovery operational qualification, mandatory email verification enforcement and versioned terms remain pending. Request windows and the maximum of three simultaneous active reviews per account bound requests; operational monitoring remains required. The identity rollout gate remains disabled. Migration rollback refuses to discard review history.

### GAP-002 — staged server-side email and legal readiness

Three linked functions: (1) server-side middleware blocks protected APIs for an account with an unverified supplied email; only necessary security and consent endpoints remain accessible, with MFA and role gates unchanged; (2) self-registration records explicit consent to the current administrator-published legal version atomically with account creation when enforcement is enabled; (3) customer and partner access is re-evaluated against the latest published version on every protected request and prior consents are retained. The UI displays server-returned readiness and actual published texts, submits the user's choice and email code to the server, and refreshes status; no browser decision authorizes a server operation. Accounts without email do not need email verification. Administration is not gated by customer/partner terms, so an authorized administrator can publish the first version. Phone verification remains excluded.

Activation is staged, off by default through WIFI_ROAM_REQUIRE_IDENTITY_READINESS. Before enabling, publish approved terms/privacy content, configure and qualify secure SMTP, and ensure legacy/privileged accounts can complete verification. No historic consent is fabricated, and rollback refuses to discard recorded consent. Field qualification, final username migration activation, and live mail delivery remain pending. This work applies to authenticated account APIs, not guest roaming-card access.

Customer registration contract: POST /api/v1/auth/customer/register takes terms_version_id and accepted_terms when enabled; the server rejects absent, stale or unpublished consent without creating an account or wallet. Login and registration return user.identity_readiness; GET /api/v1/auth/me returns identity_readiness. POST /api/v1/auth/legal/accept records current published version. The public legal endpoint also returns identity_gate_enabled.

### Step 02 (R-004) — Migration & Readiness Rollout Checklist (Staged Off Until External Qualification)

Both staged identity rollout switches are explicitly wired to environment configuration (`WIFI_ROAM_REQUIRE_USERNAME_TRANSITION` and `WIFI_ROAM_REQUIRE_IDENTITY_READINESS` in `.env.example`, `backend/config/wifi_roam.php`, `compose.yaml`/`docker-compose.prod.yml`, and `infra/scripts/validate-env.sh`) and remain `false` by default until External Qualification completes:

1. **Live Encrypted SMTP Qualification**: Configure and verify `MAIL_MAILER=smtp`, `MAIL_SCHEME=smtps`, `MAIL_HOST`, and `MAIL_FROM_ADDRESS` against a real authorized mail server (`infra/scripts/validate-env.sh` fails closed if `WIFI_ROAM_REQUIRE_IDENTITY_READINESS=true` without encrypted SMTP).
2. **Published Legal Terms & Privacy Version**: An authorized administrator publishes the approved initial terms/privacy version in `public_legal_versions` (administration is never gated by customer/partner terms so it can always publish v1; customer and partner accounts fail closed until published and accepted).
3. **Legacy Account & Phone Conflict Readiness**: Verify `IdentityReadiness::rolloutChecklist()`, ensure privileged accounts can complete mandatory MFA before username transition, and review any reserved legacy phone conflicts without automatic transfer or account merge.
4. **Owner Rollout Sign-Off**: Enable `WIFI_ROAM_REQUIRE_USERNAME_TRANSITION=true` and `WIFI_ROAM_REQUIRE_IDENTITY_READINESS=true` only in the authorized External Qualification / Pilot phase.

### Step 02 (R-006) — Owner Temporary Password Reconciliation (`OWNER_DECISION_REQUIRED`)

- **Status**: `OWNER_DECISION_REQUIRED` (BLOCKED on owner confirmation; no unapproved schema/API mutation introduced).
- **Forensic Finding**: Inspection of `docs/governance/Wi-Fi-Roam-Approved-Owner-Decisions-EN-v1.2.txt`, `OD-20261221-RELEASE-ACCESS.md`, `OD-20261227-IDENTITY-MIGRATION.md`, and `backend/app/Modules/Identity/Http/Controllers/IdentityAdminController.php` confirms no recorded "Owner Decision 015" exists in the repository authorizing a `must_change_password` temporary-password issuance flow for new `partner_owner` accounts.
- **Current Protection Preserved**: `partner_owner` accounts enforce strong administrative password creation (`min:10` + numbers + symbols) and mandatory privileged MFA enrollment (`['mfa:enroll']` restricted token when `WIFI_ROAM_ENFORCE_PRIVILEGED_MFA=true`). Legacy accounts remain unaffected.
- **Required Action**: Owner must explicitly confirm in repository governance whether to enact a `must_change_password` temporary-password gate for newly created `partner_owner` accounts or close R-006 as not required.
