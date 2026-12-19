# Decisions and delegation — continuity record

This is the transferable repository record introduced by Step 00.7. It records actual decisions and scope, not an alternate specification, a new work authorization or a duplicate requirement matrix. Read [canonical status](../PROJECT_STATUS.md), [agent guidance](../AGENTS.md), [approved roadmap](../ROADMAP.md), and the three authoritative references identified in status before work.

## Documented owner decisions and engineering boundaries

| Date | Decision / authority | Reason / evidence |
| --- | --- | --- |
| 2026-12-19 | Owner-designated public repository `bingattban/WiFiRoam`; official product Wi-Fi Roam / تجوال واي فاي. Retain existing history and `main`. | Explicit repository URL and scope; [PR #1](https://github.com/bingattban/WiFiRoam/pull/1); initial root is recorded in [development access](DEVELOPMENT.md). |
| 2026-12-19 | Use the three aligned v2.0 governing documents, with A13 corrected, B01–B35 and C-series decisions (C42 declined, C26 qualified). | [PR #2](https://github.com/bingattban/WiFiRoam/pull/2); exact SHA-256/Git blob identity checked against the execution package and [status](../PROJECT_STATUS.md#approved-sources-verified-exact-revisions). The archive's 91 organizational parts and 275 step files are explanatory, not additional scope. |
| 2026-12-19 | One owner-supplied step at a time. Use a dedicated branch and PR, applicable verification before authorized merge, verify main afterwards, record evidence and stop. | Owner workflow; [AGENTS](../AGENTS.md), [CONTRIBUTING](../CONTRIBUTING.md); no implicit or recurring grant. C42 declines mandatory separate routine completion reports; canonical evidence remains required. |
| 2026-12-19 | Existing authenticated owner connection for authorized repository-specific operations; no claim of hard-scoped least privilege. | [PR #3](https://github.com/bingattban/WiFiRoam/pull/3); [access record](DEVELOPMENT.md). Restricted admin API required owner-signed-in UI for protection; no credential sharing or expansion. |
| 2026-12-19 | Keep lightweight GitHub Issues/tasks and mobile-linked evidence; public code with separate secret/private operational data. | [PR #5](https://github.com/bingattban/WiFiRoam/pull/5), [PR #7](https://github.com/bingattban/WiFiRoam/pull/7); [security](../SECURITY.md). Bounded review is not an absolute guarantee or operational certification. |
| 2026-12-19 | Classic protection on exactly main; require PR, no bypass including administrators, no force push or deletion; no independent approval requirement during bootstrap. Enroll actual Linux Core/Release required checks when established in Phase 07. | [PR #9 post-merge verification](https://github.com/bingattban/WiFiRoam/pull/9#issuecomment-7871151585), [saved rule](https://github.com/bingattban/WiFiRoam/settings/branch_protection_rules/88114350). No fake application checks or destructive probes. |
| 2026-12-19 | Step 00.7 ledger mirrors all canonical IDs/dependencies; use exact task/PR evidence with distinct implementation, verification, merge and field states. | [Task #10](https://github.com/bingattban/WiFiRoam/issues/10), approval via sent file `Step-04--00.07.txt`; preserve IDs; 06.4 before dependent 06.1/06.2, 12.5 before 12.2–12.4. No granular traceability matrix implementation before 01.11. [Verified completion](https://github.com/bingattban/WiFiRoam/pull/11#issuecomment-7871302535). |
| 2026-12-19 | Record approved A04 product vision: one unified remaining entitlement, ordinary subscriber Internet exits locally, private cloud control and accounting only; preserve optional account, local voucher coexistence and sequential reconciled grants. No new business/infrastructure decision. | [Technical specification §§0.1–0.3, 11.1 and A04](reference/Wi-Fi-Roam-Technical-Specification-v2.0.txt), [Step 01.1 requirements](REQUIREMENTS.md), [task #12](https://github.com/bingattban/WiFiRoam/issues/12); 10 GB example is an expected result, not field evidence. |
| 2026-12-19 | Preserve approved central administration functions and separate role privileges from UI sections; partners have only scoped read-only records, not central operations. No new permissions, roles, rates or policies approved. | [Specification §§05, 07–10 and A10–A13, A16–A42](reference/Wi-Fi-Roam-Technical-Specification-v2.0.txt), [Step 01.2 use cases and preliminary matrix](REQUIREMENTS.md#phase-01-step-012--central-administration-use-cases-and-preliminary-roles), [Task #14](https://github.com/bingattban/WiFiRoam/issues/14). [Step 01.1 accepted evidence](https://github.com/bingattban/WiFiRoam/pull/13#issuecomment-7871400679) re-read. |
| 2026-12-19 | Preserve approved partner-only read access to own permitted networks and historical operational/financial attribution; masked fields, separate distinct counts and confirmed/provisional data; no central mutation or cross-tenant API/export. No new permissions, tariffs or ownership policies adopted. | [Specification §§05, 06.3–06.5, 07.1–07.3, 09, 10.2; A10–A12, A31–A38](reference/Wi-Fi-Roam-Technical-Specification-v2.0.txt), [Step 01.3 use cases and boundaries](REQUIREMENTS.md#phase-01-step-013--partner-use-cases-visible-fields-and-read-only-boundaries), [Task #16](https://github.com/bingattban/WiFiRoam/issues/16). [Step 01.2 accepted evidence](https://github.com/bingattban/WiFiRoam/pull/15#issuecomment-7871514533) re-read. |

Material decisions must come from the owner and applicable authoritative references. Rules 36–37 govern conflicts and source changes; raise affected conflicts, never guess, silently renumber or change the stack/financial behavior.

## Delegation and handoff

| Item | Recorded value |
| --- | --- |
| Delegating authority | Repository owner `bingattban`; Step-03--01.03.txt received 2026-12-19 |
| Authorized scope | Phase 01, Part 01, Step 01.3 only: partner use cases, visible fields, read-only boundaries, synthetic ownership and allowed/denied scenarios; focused document checks; canonical status/decision/changelog, dedicated task/branch/PR and merge only if accepted |
| Verified base | [`9a953b50028234231e45f3466b79e5899473e024`](https://github.com/bingattban/WiFiRoam/commit/9a953b50028234231e45f3466b79e5899473e024), protected main; Phase 00 complete, [01.2 post-merge evidence](https://github.com/bingattban/WiFiRoam/pull/15#issuecomment-7871514533) and closed task #14 verified |
| Candidate work unit | [Issue #16](https://github.com/bingattban/WiFiRoam/issues/16); docs branch `docs/phase-01-step-01-03-partner-functions`; actual PR/head/check/merge/post-merge evidence linked from issue within this scope |
| Access limits | Approved repository only; no shared connection reconfiguration, credentials, destructive work, bypass, external costs, live device/network, hosting/production deployment or other repository changes |
| Verification | Documentation coverage, fixture arithmetic and tenant boundary review only; application CI not established; no implemented API, export, permissions, data or runtime/field evidence. Required unavailable checks block affected acceptance |
| End boundary | Stop after actual Step 01.3 acceptance or on blocker; authorization ends on acceptance, cancellation or owner revocation. No authority to begin 01.4 |

Before continuing, re-read actual main, relevant PR/issues and check status. Verify exact source, authorization, repository protections and prerequisite gates; reconcile evidence; do not redo a verified step. If current scope is incomplete, finish only that scope or request a decision. When complete, await separate authorization for `Step-04--01.04.txt` (Phase 01 Part 01). Never expose connection IDs, credentials, real subscriber or operational details.

## Pending decisions / evidence (not adopted values)

These are outstanding categories from the approved guide's integrated verification and decisions, not new requirements or assigned work. Recheck at the applicable phases; escalate a material unresolved decision when it affects authorized work.

| Phase(s) | Category pending / applicable evidence |
| --- | --- |
| 00 / 07 | Dedicated least-privilege isolation has not been demonstrated; effective CI service/job permissions and actual required check enrollment belong to Phase 07. |
| 02 / 06.4 | Final license, reference provenance/reuse, verified compatible stack/tool versions and lockfiles. |
| 03 / 04 / 07 / 15 | Exact admission proof, safe grant sizing/reconciliation, validated Hotspot auth and RADIUS attributes, RouterOS v6 secure alternative, local coexistence, accounting interval and disconnect/recovery. |
| 03 / 16–19 | Approved tariffs/funding, money precision/rounding, entitlement timing, refunds, incentives/exposure and late-event/period corrections. No commercial terms inferred. |
| 23 / 24 / 26 | Real workload and performance targets, growth, privacy/regulatory, recovery/retention, hosting provider/domain/budget; obtain required approval before spending. |
| 27 / 28 / 29 | Explicit device/pilot/production permissions, actual independent networks/device versions and field evidence, supported scope, approved tariffs/funding/agreements and launch gates. Simulations are not physical passes. |

Use owner-approved changes only after recording date, affected requirements, actual rationale, scope, evidence, and any remaining uncertainty. Keep canonical references intact unless the owner explicitly approves changes.
