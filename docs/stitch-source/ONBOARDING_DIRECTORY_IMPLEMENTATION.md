# Public onboarding, legal versions, sales directory, and scoped requests (v4)
 
## Implemented runtime

| Stitch references | Runtime (shared responsive/RTL + English) |
|---|---|
| UI-008, UI-009, UI-010, UI-011, each 3 variants | `frontend/src/components/onboarding/OnboardingPublicPanel.vue` in `PublicWebsiteView.vue` |
| UI-022, UI-023, UI-024, UI-025, each 3 variants | `frontend/src/components/onboarding/OnboardingAdminPanel.vue` |
| `directory_settings*` and `terms_privacy_settings*` (8 variants) | `OnboardingAdminPanel.vue` |
| `scopedchangerequest*` (4 variants) | `frontend/src/components/onboarding/PartnerChangeRequestsPanel.vue` |

These 36 design variants share functional components; they are not 36 separate code paths or pixel-identical implementations. The implementation adapts the original source to v4 authorization and data boundaries.

## Data and safety decisions

- The migration `2026_12_24_000003_create_onboarding_and_directory_tables.php` adds new records, without modifying existing partner, network, settlement or voucher rows.
- Legal policy has no seeded or invented content. A super admin creates a bilingual text version and explicitly publishes it with an owner-approval reference recorded internally; already published versions are immutable. Public application intake is disabled until a published version exists. The request records an exact accepted version and consent timestamp; stale/unpublished versions cannot be submitted.
- Public intake collects contact name, contact channel, legal name, coverage and network name; it does not collect passwords, account credentials, bank/settlement details, or automatically create a partner, network, operator or account.
- A one-time returned 256-bit capability is stored only as SHA-256 hash. Intake receipt confirmation is valid for 24 hours. Subsequent state lookup uses the same private capability via POST JSON, never a URL. Receipt possession is **not** verification of personal identity, email or phone. No external message is claimed to be dispatched. The applicant must keep the original receipt; the server cannot restore the secret. The public state response does not expose personal data or administrative notes.
- Administrative approval requires a documented reason and explicit external review acknowledgement. Approval does not provision anything; an authorized administrator uses the existing management functionality, with separate verification, where necessary. Clarification is a review state; further applicant contact is external, not an unimplemented in-app messaging claim.
- Partner requests are a narrow intake exception to the read-only portal. The server validates membership, target network ownership and an allowlist: partner display names (Arabic/English), network name and general location label. Old values are server-derived and request submissions do not update the affected objects. Requests to change settlement accounts, passwords, contact identity, or financial arrangements are not implemented by this route. Review has a recorded decision and reason; approval is not execution. Clarification decisions close the original request; a corrected request can be submitted separately.
- Public sales locations are explicitly published entries, associated with an existing network; public access filters out inactive partners, networks and entries. New entries are not published by default. There is no sale/payment/checkout or agent portal activation. Only public-facing label and location information should be entered. This directory does not override the existing network/package eligibility rules or claim a local/offline router catalog.
- Public endpoints use separate rate-limit buckets; request UUIDs prevent accidental repeat submissions, with unique DB indices. Mutations and their audit events run in transactions, and reviews lock the corresponding records. Audit metadata intentionally excludes receipt secrets and contact details.

## Verification scope

- Targeted PHP syntax validation and PHPStan level 5 completed successfully.
- `frontend/src/__tests__/OnboardingPanels.spec.ts`: 3 component tests for unavailable legal content, receipt POST contract, and filtering scoped network choices.
- `backend/tests/Feature/OnboardingDirectoryAndChangeRequestsTest.php`: covers legal publication permissions, exact consent version requirement, receipt capability, duplicate intake, state transition and decision authorization, public directory filtering and approval-only scoped requests. Database execution results are part of the integrated release verification.
- Production qualification still requires the owner's actual approved legal content, operational external verification/review process, and public directory data. Email/SMS delivery, enhanced verification for sensitive fields, approved PII-retention/recovery policy, and automated partner/network provisioning are deliberately outside these routes and must not be represented as implemented.
