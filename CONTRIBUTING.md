# Contributing to Wi-Fi Roam

Wi-Fi Roam follows a mobile-managed, AI-led GitHub workflow governed by `docs/governance/Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.3.txt`.

## Branching Model

- `main`: Protected integration branch containing verified, reviewed work. Never push routine development directly to `main`.
- `feature/<phase-step-slug>`: New functionality within an authorized roadmap unit.
- `fix/<issue-or-step-slug>`: Root-cause defect fixes with regression coverage.
- `docs/<phase-step-slug>`: Documentation, architecture, and governance updates.
- `release/<version>`: Release preparation when applicable.

Batch related changes within the owner-authorized scope before opening/updating one PR. Both Linux CI workflows automatically start together for each PR candidate, not for intermediate branch pushes. Manual workflow dispatch remains available. Do not merge across unapproved roadmap gates, skip required checks, or publish a release before its tests and artifact validation succeed.

## Commit Conventions

Use **Conventional Commits** referencing the roadmap step ID when applicable:

- `docs(00.2): initialize repository documentation layout`
- `feat(12.5): implement MariaDB row-level quota locking`
- `fix(14.4): prevent duplicate delta on replayed Interim-Update`
- `test(15.10): add FreeRADIUS vertical slice integration suite`
- `chore(07.1): configure Linux Core and Release CI workflows`

## Pull Request Requirements

Every Pull Request MUST:

1. Reference the authorized Phase/Step IDs and affected `Axx` / `REQ-*` IDs.
2. Stay strictly within the owner-authorized scope (Rule 12).
3. Include only real, verifiable changes (no placeholder code, no secrets, no fabricated passes).
4. Pass documentation checks for documentation work and all currently configured required status checks on the exact PR head, including parallel Linux Core and Linux Release now that CI is established. Earlier roadmap bootstrap exceptions do not bypass the active main ruleset. Obtain explicit owner authorization before merging.
5. Update affected canonical documentation (`PROJECT_STATUS.md`, `docs/TRACEABILITY_MATRIX.md`, `CHANGELOG.md`).
6. Follow the domain-based test maintenance policy in `docs/TESTING.md` (Sections 5–6): update existing domain test files before creating new files, preserve or increase executed test and assertion counts, retain independent scenarios, document comparable before/after timings, verify shuffled and parallel isolation, and never skip or weaken assertions. Apply remote actions only with explicit task authorization.

## Secret & Privacy Hygiene

Never commit `.env`, database dumps, live voucher codes, RADIUS shared secrets, WireGuard/VPN private keys, personal customer data, or production backups. See [SECURITY.md](SECURITY.md).
