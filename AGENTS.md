# Wi-Fi Roam — development agent guidance

## Read before any repository work

Read the current version of these three governing references in full for the applicable scope and gates:

1. [Technical specification v2.0](docs/reference/Wi-Fi-Roam-Technical-Specification-v2.0.txt).
2. [Master development roadmap v2.0](docs/reference/Wi-Fi-Roam-Master-Development-Roadmap-v2.0.txt).
3. [Mandatory AI development rules v2.0](docs/reference/Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.0.txt).

Also inspect [the verified access record](docs/DEVELOPMENT.md), [PROJECT_STATUS.md](PROJECT_STATUS.md), [ROADMAP.md](ROADMAP.md), [CONTRIBUTING.md](CONTRIBUTING.md), [SECURITY.md](SECURITY.md) and the actual target branch, relevant PRs, code and existing applicable checks. Confirm the exact owner-authorized step, dependencies, scope, acceptance criteria, base SHA and end boundary. The owner has adopted a one-step-at-a-time workflow: stop after each step is verified; the next owner's step file/instruction is required to proceed. A successful merge never authorizes another step.

## Scope and architecture

- Preserve the approved decisions, including direct guest voucher use under A13, first verified successful use activation, one global active or unresolved voucher grant, local Internet path and local voucher coexistence. Do not invent tariffs, unsupported router commands or exact software versions.
- Maintain the independent Linux-hosted modular monolith design (Laravel/PHP, Vue/TypeScript/Tailwind, MariaDB/InnoDB, FreeRADIUS). Respect module interfaces and the authoritative quota, accounting, session, security and finance invariants. Actual module boundaries and names are established during the design phases; this file does not create a new architecture.
- Use external open-source systems as reviewed references only; review provenance/licensing/security before reuse. No unapproved license, commercial deployment, purchase, live-device action or material scope change.
- Report conflicts that affect requirements, safety, data, finance, architecture or scope to the owner. Do not guess or silently override approved decisions.

## GitHub and verification

Use a dedicated branch from verified `main` for each scope with real changes, followed by a focused pull request; no routine direct main commits. Check the exact candidate and base, review relevant changes, run only necessary applicable checks, repair failures without weakening tests, and merge only if explicitly authorized, all required checks pass and protections permit it. Verify the merged SHA and relevant main checks. Document actual evidence and outstanding limitations; never invent a run, pass, merge or field result. For a verified no-op, record evidence without manufacturing a PR.

Software CI begins at Phase 07. The two Linux paths Core and Release run in parallel; within Release, required tests/checks precede final Linux installation/update bundles and container images when packaging is established. Preliminary builds needed for tests are allowed. No Windows Portable/Installer output for this web/RADIUS project. Required unavailable checks block affected acceptance; documentation-only steps use relevant document and repository checks, not fictitious application tests.

Protect credentials, production backups, customer data, VPN/RADIUS secrets and other private operational material. Keep secrets out of public Git, logs, test artifacts and documentation, and use synthetic fixtures for testing. Maintain canonical status and traceability records as implemented at their designated phases, avoiding duplicate plans.

This file is an initial navigation and workflow guide, not a substitute for the approved documents. Never change their requirements or governance without explicit owner approval.
