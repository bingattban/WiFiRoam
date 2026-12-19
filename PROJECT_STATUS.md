# Project status — canonical progress ledger

Project: **Wi-Fi Roam | تجوال واي فاي** · [repository](https://github.com/bingattban/WiFiRoam) · public, owner `bingattban`, default branch `main`.

## Current handoff and authorization

- Last verified starting main (2026-12-19): [`8c68b41cee9d3d95da4df22773f3d4d490d1792b`](https://github.com/bingattban/WiFiRoam/commit/8c68b41cee9d3d95da4df22773f3d4d490d1792b); main protection enabled, no required check contexts yet. [Phase 00 completion evidence](https://github.com/bingattban/WiFiRoam/pull/11#issuecomment-7871302535) and [Step 01.6 post-merge evidence](https://github.com/bingattban/WiFiRoam/pull/23#issuecomment-7872161022); closed [Task #22](https://github.com/bingattban/WiFiRoam/issues/22) and merged PR #23 re-read.
- Current phase/part/step: **01 / Part 02 / 01.7**. Owner supplied `Step-03--01.07.txt` on 2026-12-19, identical to approved execution archive; supporting step, granular A-series mapping at 01.11. [Task #24](https://github.com/bingattban/WiFiRoam/issues/24); [requirements deliverable](docs/REQUIREMENTS.md#phase-01-step-017--financial-lifecycle-source-traceability-and-partner-settlement); [delegation](docs/DECISIONS.md).
- Phase gate 00 and direct prerequisite 01.6 satisfied; Part 01 accepted 4/4. No prior open PR or issue at inspection. No parallel, later, hosting, production or live-device scope delegated.
- Step 01.7 remains AWAITING VERIFICATION in this pre-merge snapshot until its linked task/PR records actual focused checks, authorized merge and post-merge verification; completed when that evidence exists. Reconcile the snapshot in the next legitimate authorized update (Rules 30.4–30.5).
- Next potential step after acceptance: **01.8**, Phase 01 Part 02, `Step-04--01.08.txt`. Stop at 01.7 and await the owner's next explicit instruction. Phase 01 remains IN PROGRESS; later four steps are not authorized.

[Current task #24](https://github.com/bingattban/WiFiRoam/issues/24) · [All tasks](https://github.com/bingattban/WiFiRoam/issues) · [Pull requests](https://github.com/bingattban/WiFiRoam/pulls) · [Actions](https://github.com/bingattban/WiFiRoam/actions) · [Sole approved roadmap](ROADMAP.md) · [Requirements](docs/REQUIREMENTS.md) · [Decisions](docs/DECISIONS.md)

## Status and evidence contract

**Work states:** PLANNED (not authorized/started); IN PROGRESS; AWAITING TESTS; AWAITING MERGE; AWAITING VERIFICATION (including post-merge); BLOCKED; OWNER DECISION REQUIRED; FIELD TEST REQUIRED; COMPLETED. COMPLETED requires all applicable acceptance evidence; it is not a percentage or a release claim. A blocker must identify the affected unit, reason and next authorized action.

**Verification:** VERIFIED = applicable evidence actually reviewed; PASSED/FAILED refer only to a particular executed check; NOT RUN = no execution; PENDING = intentionally incomplete; BLOCKED = required verification unavailable; N/A = genuinely inapplicable with a reason. Merge and field evidence are separate. Skipped/canceled/unavailable checks are never passes. Field column N/A for a documentation-only step means hardware verification is not part of its present acceptance, NOT hardware certification; NOT ASSESSED means future applicability must be checked; FIELD PENDING (planned) means explicit forthcoming physical/pilot/release evidence, not started. Global field status: NOT RUN; no real device, operational partner, cloud or production test is authorized or evidenced.

For any authorized step, record its canonical ID, direct and phase prerequisites, owner scope/date/boundary, requirement links (granular traceability at 01.11), branch, verified base/candidate SHA, affected files and changes, actual check and run results/links, merge SHA and post-merge evidence, separate field environment/results/limitations, blocker and next action. Use a PR/task link for evidence generated after the status snapshot; never predict SHA, future issue number or completion. The existing [development record](docs/DEVELOPMENT.md) defines the permitted access and [contributing workflow](CONTRIBUTING.md). No mandatory separate end-of-scope report (C42 declined).

## Approved sources (verified exact revisions)

All three files are the aligned English v2.0 copies (2026-12-19) in the approved execution package's REFERENCE-DOCUMENTS and identical Git blobs on the verified main. Different standalone pre-alignment copies are not substituted. The part-organized execution package EN v1.0 is explanatory; it retains 30 phases, 91 parts and 275 canonical steps. Phase/step numbering and dependencies below are taken from Roadmap v2.0 and Appendix D.2; verified against every packaged step file. The specification defines requirements A01–A46 (corrected A13), the roadmap covers B01–B35, the mandatory rules govern C01–C47 (C42 declined; C26 qualified). Neither the guide nor this ledger creates new phases or permissions.

| Governing reference | Version / SHA-256 of exact approved bytes |
| --- | --- |
| [Wi-Fi-Roam-Technical-Specification-v2.0.txt](docs/reference/Wi-Fi-Roam-Technical-Specification-v2.0.txt) | v2.0 / `0b3f32bef5470c0da72dd2ca63c855bf7d6fe86521e84991971b6347b5007b54` |
| [Wi-Fi-Roam-Master-Development-Roadmap-v2.0.txt](docs/reference/Wi-Fi-Roam-Master-Development-Roadmap-v2.0.txt) | v2.0 / `aee8fc7286aa118b8d148596856d35aff487b8ccc75a08298b152d4f62acd635` |
| [Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.0.txt](docs/reference/Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.0.txt) | v2.0 / `16524d24a76f96b317e2786a56f275fdbe6afc421546911aff84328656fd37ec` |

## Phase register

Phase gate dependencies apply in addition to every direct step dependency and explicit owner authorization. A planned phase is not an active blocker or an authorization. Phase 00 acceptance verified with [task #10](https://github.com/bingattban/WiFiRoam/issues/10) and [post-merge verification](https://github.com/bingattban/WiFiRoam/pull/11#issuecomment-7871302535). The canonical phase acceptance conditions remain in the roadmap/phase overview.

| Phase | Canonical name | Steps | Phase prerequisites | State |
| --- | --- | ---: | --- | --- |
| 00 | REPOSITORY FOUNDATION | 7 | None; owner authorization required. | COMPLETED |
| 01 | REQUIREMENTS ENGINEERING | 11 | 00. | IN PROGRESS (01.7 only authorized) |
| 02 | OPEN-SOURCE REFERENCE ANALYSIS | 8 | 01. | PLANNED |
| 03 | BUSINESS AND OPERATIONAL RULES DESIGN | 12 | 01, 02. | PLANNED |
| 04 | SOFTWARE ARCHITECTURE DESIGN | 9 | 03. | PLANNED |
| 05 | DATABASE ARCHITECTURE | 9 | 03, 04. | PLANNED |
| 06 | DEVELOPMENT ENVIRONMENT | 8 | 04, 05. | PLANNED |
| 07 | CI AND QUALITY FOUNDATION | 10 | 06. | PLANNED |
| 08 | WI-FI ROAM CORE | 8 | 07. | PLANNED |
| 09 | IDENTITY, ACCESS AND SECURITY FOUNDATION | 9 | 08. | PLANNED |
| 10 | NETWORK AND PARTNER MANAGEMENT | 8 | 09. | PLANNED |
| 11 | USERS, PACKAGES AND VOUCHERS | 8 | 09, 05. | PLANNED |
| 12 | WI-FI ROAM QUOTA ENGINE | 9 | 10, 11. | PLANNED |
| 13 | WI-FI ROAM ROAMING AND SESSION ENGINE | 8 | 12. | PLANNED |
| 14 | WI-FI ROAM ACCOUNTING ENGINE | 9 | 13. | PLANNED |
| 15 | FREERADIUS AND MIKROTIK INTEGRATION | 10 | 10, 14. | PLANNED |
| 16 | FINANCIAL LEDGER FOUNDATION | 9 | 03, 11, 12. | PLANNED |
| 17 | WI-FI ROAM BILLING ENGINE | 9 | 14, 16. | PLANNED |
| 18 | SALES, AGENTS AND PROMOTIONAL REWARDS | 9 | 17. | PLANNED |
| 19 | SETTLEMENT AND ARCHIVE MANAGEMENT | 10 | 17, 18. | PLANNED |
| 20 | WI-FI ROAM DESIGN SYSTEM | 8 | 08, 15, 19. | PLANNED |
| 21 | DASHBOARDS AND PORTALS | 11 | 15, 19, 20. | PLANNED |
| 22 | NOTIFICATIONS, REPORTS AND SUPPORTING SERVICES | 9 | 21. | PLANNED |
| 23 | SECURITY, QUALITY AND INTEGRATION REVIEW | 10 | 22. | PLANNED |
| 24 | MONITORING, BACKUP AND RECOVERY | 10 | 23. | PLANNED |
| 25 | WI-FI ROAM INSTALLER, UPDATER AND RELEASE PACKAGING | 10 | 24. | PLANNED |
| 26 | CLOUD INFRASTRUCTURE SETUP | 8 | 25; explicit hosting/budget authorization. | PLANNED |
| 27 | DEPLOYMENT AND DEVICE INTEGRATION | 9 | 26; explicit device authorization. | PLANNED |
| 28 | FIELD TESTING AND PILOT OPERATION | 12 | 27. | PLANNED |
| 29 | PRODUCTION RELEASE | 8 | 28; explicit commercial release approval. | PLANNED |

## Verified foundation evidence (00.1–00.7)

Verified against merged PRs and reachable main history; actual task issues #4, #6, #8 and #10 closed. Scope was documentation/governance, not application CI or field tests.

| Step | PR / task | Merged SHA | Verification evidence and boundaries |
| --- | --- | --- | --- |
| 00.1 | [PR #1](https://github.com/bingattban/WiFiRoam/pull/1) | [`37766c10fbe0fd025273cb3e9fcbc3089bb5c493`](https://github.com/bingattban/WiFiRoam/commit/37766c10fbe0fd025273cb3e9fcbc3089bb5c493) | Identity and existing public repository confirmed; About metadata limitation disclosed. |
| 00.2 | [PR #2](https://github.com/bingattban/WiFiRoam/pull/2) | [`bc61355fde5833f952a68bd5c3f7104c6cb4aa61`](https://github.com/bingattban/WiFiRoam/commit/bc61355fde5833f952a68bd5c3f7104c6cb4aa61) | [Verified evidence](https://github.com/bingattban/WiFiRoam/pull/2#issuecomment-7866995305); Three governing references, documentation and Git exclusions verified. |
| 00.3 | [PR #3](https://github.com/bingattban/WiFiRoam/pull/3) | [`9c929f386a037f0f49b37b98d3fec67ae740a4f6`](https://github.com/bingattban/WiFiRoam/commit/9c929f386a037f0f49b37b98d3fec67ae740a4f6) | [Verified evidence](https://github.com/bingattban/WiFiRoam/pull/3#issuecomment-7867098610); Observed owner access and dedicated branch/PR/merge verified; dedicated least-privilege credential isolation not demonstrated. |
| 00.4 | [PR #5](https://github.com/bingattban/WiFiRoam/pull/5), [task #4](https://github.com/bingattban/WiFiRoam/issues/4) | [`f38c4c73c3f78ac81a8b011a1027ce5b609188fd`](https://github.com/bingattban/WiFiRoam/commit/f38c4c73c3f78ac81a8b011a1027ce5b609188fd) | [Verified evidence](https://github.com/bingattban/WiFiRoam/pull/5#issuecomment-7867176117); Task template, repository layout and mobile issue workflow verified. |
| 00.5 | [PR #7](https://github.com/bingattban/WiFiRoam/pull/7), [task #6](https://github.com/bingattban/WiFiRoam/issues/6) | [`1d1c0e78a919a9219f23267095ede6229f7b3a63`](https://github.com/bingattban/WiFiRoam/commit/1d1c0e78a919a9219f23267095ede6229f7b3a63) | [Verified evidence](https://github.com/bingattban/WiFiRoam/pull/7#issuecomment-7867438586); Privacy policy, synthetic-only examples and bounded historical review; no operational security certification. |
| 00.6 | [PR #9](https://github.com/bingattban/WiFiRoam/pull/9), [task #8](https://github.com/bingattban/WiFiRoam/issues/8) | [`efec08fe8bc0d72c5b752a96915a59f5dd20205e`](https://github.com/bingattban/WiFiRoam/commit/efec08fe8bc0d72c5b752a96915a59f5dd20205e) | [Verified evidence](https://github.com/bingattban/WiFiRoam/pull/9#issuecomment-7871151585); Classic main rule verified; PR required, no admin bypass, force pushes or deletions; no required status checks yet. |
| 00.7 | [PR #11](https://github.com/bingattban/WiFiRoam/pull/11), [task #10](https://github.com/bingattban/WiFiRoam/issues/10) | [`1f11943aa9b2d493766c388fdfdcd21ed2d7f9d0`](https://github.com/bingattban/WiFiRoam/commit/1f11943aa9b2d493766c388fdfdcd21ed2d7f9d0) | [Verified evidence](https://github.com/bingattban/WiFiRoam/pull/11#issuecomment-7871302535); all canonical IDs, dependencies, source identity and scope ledger; exact tree and protected main verified. |

## Canonical step register (all 275 IDs)

Parts are organizational labels, not added roadmap units. Each row lists the exact local file basename and part number; locate the file under its corresponding phase/part directory in the supplied package. `Phase gates` means Appendix D.2 has no additional direct step prerequisite. Future rows share the default: no branch/PR/commit/check evidence, no delegated scope, no executed verification; next action is to satisfy listed prerequisites and obtain the owner's step file. A dash in evidence means not available, not a pass. Display order is canonical numbering, not always execution order: 06.4 before 06.1–06.2 and 12.5 before 12.2–12.4 (see exact dependencies).

### Phase 00 — REPOSITORY FOUNDATION

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 00.1 | 01 / `Step-01--00.01.txt` | Phase gates | COMPLETED | VERIFIED | N/A | [PR #1](https://github.com/bingattban/WiFiRoam/pull/1) |
| 00.2 | 01 / `Step-02--00.02.txt` | 00.1 | COMPLETED | VERIFIED | N/A | [PR #2](https://github.com/bingattban/WiFiRoam/pull/2) |
| 00.3 | 01 / `Step-03--00.03.txt` | 00.2 | COMPLETED | VERIFIED | N/A | [PR #3](https://github.com/bingattban/WiFiRoam/pull/3) |
| 00.4 | 02 / `Step-01--00.04.txt` | 00.3 | COMPLETED | VERIFIED | N/A | [PR #5](https://github.com/bingattban/WiFiRoam/pull/5) |
| 00.5 | 02 / `Step-02--00.05.txt` | 00.4 | COMPLETED | VERIFIED | N/A | [PR #7](https://github.com/bingattban/WiFiRoam/pull/7) |
| 00.6 | 02 / `Step-03--00.06.txt` | 00.5 | COMPLETED | VERIFIED | N/A | [PR #9](https://github.com/bingattban/WiFiRoam/pull/9) |
| 00.7 | 02 / `Step-04--00.07.txt` | 00.6 | COMPLETED | VERIFIED | N/A | [PR #11 post-merge evidence](https://github.com/bingattban/WiFiRoam/pull/11#issuecomment-7871302535) |

### Phase 01 — REQUIREMENTS ENGINEERING

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 01.1 | 01 / `Step-01--01.01.txt` | Phase gates | COMPLETED | VERIFIED | N/A (doc only; VT-A04 field pending) | [Task #12](https://github.com/bingattban/WiFiRoam/issues/12), [PR #13](https://github.com/bingattban/WiFiRoam/pull/13), [verified merge](https://github.com/bingattban/WiFiRoam/pull/13#issuecomment-7871400679), [main](https://github.com/bingattban/WiFiRoam/commit/48da3df40041d2d43a146070c842d0119eb78736) |
| 01.2 | 01 / `Step-02--01.02.txt` | 01.1 | COMPLETED | VERIFIED | N/A (doc only) | [Task #14](https://github.com/bingattban/WiFiRoam/issues/14), [PR #15](https://github.com/bingattban/WiFiRoam/pull/15), [verified merge](https://github.com/bingattban/WiFiRoam/pull/15#issuecomment-7871514533), [main](https://github.com/bingattban/WiFiRoam/commit/9a953b50028234231e45f3466b79e5899473e024) |
| 01.3 | 01 / `Step-03--01.03.txt` | 01.2 | COMPLETED | VERIFIED | N/A (doc only) | [Task #16](https://github.com/bingattban/WiFiRoam/issues/16), [PR #17](https://github.com/bingattban/WiFiRoam/pull/17), [verified merge](https://github.com/bingattban/WiFiRoam/pull/17#issuecomment-7871776912), [main](https://github.com/bingattban/WiFiRoam/commit/48cd587ab64fecb9f4bdbc50596ed526d067164a) |
| 01.4 | 01 / `Step-04--01.04.txt` | 01.3 | COMPLETED | VERIFIED | N/A (doc only) | [Task #18](https://github.com/bingattban/WiFiRoam/issues/18), [PR #19](https://github.com/bingattban/WiFiRoam/pull/19), [verified merge](https://github.com/bingattban/WiFiRoam/pull/19#issuecomment-7871878315), [main](https://github.com/bingattban/WiFiRoam/commit/47fab1704a321ab4e3dd9cdf830f063166346a35) |
| 01.5 | 02 / `Step-01--01.05.txt` | 01.4 | COMPLETED | VERIFIED | N/A (doc only) | [Task #20](https://github.com/bingattban/WiFiRoam/issues/20), [PR #21](https://github.com/bingattban/WiFiRoam/pull/21), [verified merge](https://github.com/bingattban/WiFiRoam/pull/21#issuecomment-7872020945), [main](https://github.com/bingattban/WiFiRoam/commit/fe20e85eb9281d3c718c94b0095ce36c580ee3a1) |
| 01.6 | 02 / `Step-02--01.06.txt` | 01.5 | COMPLETED | VERIFIED | N/A (doc only) | [Task #22](https://github.com/bingattban/WiFiRoam/issues/22), [PR #23](https://github.com/bingattban/WiFiRoam/pull/23), [verified merge](https://github.com/bingattban/WiFiRoam/pull/23#issuecomment-7872161022), [main](https://github.com/bingattban/WiFiRoam/commit/8c68b41cee9d3d95da4df22773f3d4d490d1792b) |
| 01.7 | 02 / `Step-03--01.07.txt` | 01.6 | AWAITING VERIFICATION | PENDING | N/A (doc only) | [Task #24](https://github.com/bingattban/WiFiRoam/issues/24); actual PR/candidate and acceptance evidence linked from task |
| 01.8 | 02 / `Step-04--01.08.txt` | 01.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 01.9 | 03 / `Step-01--01.09.txt` | 01.8 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 01.10 | 03 / `Step-02--01.10.txt` | 01.9 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 01.11 | 03 / `Step-03--01.11.txt` | 01.10 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 02 — OPEN-SOURCE REFERENCE ANALYSIS

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 02.1 | 01 / `Step-01--02.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 02.2 | 01 / `Step-02--02.02.txt` | 02.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 02.3 | 01 / `Step-03--02.03.txt` | 02.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 02.4 | 01 / `Step-04--02.04.txt` | 02.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 02.5 | 02 / `Step-01--02.05.txt` | 02.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 02.6 | 02 / `Step-02--02.06.txt` | 02.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 02.7 | 02 / `Step-03--02.07.txt` | 02.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 02.8 | 02 / `Step-04--02.08.txt` | 02.7 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 03 — BUSINESS AND OPERATIONAL RULES DESIGN

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 03.1 | 01 / `Step-01--03.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 03.2 | 01 / `Step-02--03.02.txt` | 03.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 03.3 | 01 / `Step-03--03.03.txt` | 03.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 03.4 | 01 / `Step-04--03.04.txt` | 03.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 03.5 | 01 / `Step-05--03.05.txt` | 03.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 03.6 | 02 / `Step-01--03.06.txt` | 03.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 03.7 | 02 / `Step-02--03.07.txt` | 03.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 03.8 | 02 / `Step-03--03.08.txt` | 03.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 03.9 | 02 / `Step-04--03.09.txt` | 03.8 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 03.10 | 02 / `Step-05--03.10.txt` | 03.9 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 03.11 | 03 / `Step-01--03.11.txt` | 03.10 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 03.12 | 03 / `Step-02--03.12.txt` | 03.11 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 04 — SOFTWARE ARCHITECTURE DESIGN

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 04.1 | 01 / `Step-01--04.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 04.2 | 01 / `Step-02--04.02.txt` | 04.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 04.3 | 01 / `Step-03--04.03.txt` | 04.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 04.4 | 02 / `Step-01--04.04.txt` | 04.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 04.5 | 02 / `Step-02--04.05.txt` | 04.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 04.6 | 02 / `Step-03--04.06.txt` | 04.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 04.7 | 03 / `Step-01--04.07.txt` | 04.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 04.8 | 03 / `Step-02--04.08.txt` | 04.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 04.9 | 03 / `Step-03--04.09.txt` | 04.8 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 05 — DATABASE ARCHITECTURE

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 05.1 | 01 / `Step-01--05.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 05.2 | 01 / `Step-02--05.02.txt` | 05.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 05.3 | 01 / `Step-03--05.03.txt` | 05.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 05.4 | 02 / `Step-01--05.04.txt` | 05.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 05.5 | 02 / `Step-02--05.05.txt` | 05.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 05.6 | 02 / `Step-03--05.06.txt` | 05.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 05.7 | 03 / `Step-01--05.07.txt` | 05.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 05.8 | 03 / `Step-02--05.08.txt` | 05.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 05.9 | 03 / `Step-03--05.09.txt` | 05.8 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 06 — DEVELOPMENT ENVIRONMENT

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 06.1 | 02 / `Step-01--06.01.txt` | 06.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 06.2 | 02 / `Step-02--06.02.txt` | 06.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 06.3 | 02 / `Step-03--06.03.txt` | 06.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 06.4 | 01 / `Step-01--06.04.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 06.5 | 03 / `Step-01--06.05.txt` | 06.1, 06.2, 06.3, 06.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 06.6 | 03 / `Step-02--06.06.txt` | 06.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 06.7 | 03 / `Step-03--06.07.txt` | 06.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 06.8 | 03 / `Step-04--06.08.txt` | 06.7 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 07 — CI AND QUALITY FOUNDATION

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 07.1 | 01 / `Step-01--07.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 07.2 | 01 / `Step-02--07.02.txt` | 07.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 07.3 | 01 / `Step-03--07.03.txt` | 07.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 07.4 | 01 / `Step-04--07.04.txt` | 07.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 07.5 | 02 / `Step-01--07.05.txt` | 07.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 07.6 | 02 / `Step-02--07.06.txt` | 07.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 07.7 | 02 / `Step-03--07.07.txt` | 07.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 07.8 | 02 / `Step-04--07.08.txt` | 07.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 07.9 | 03 / `Step-01--07.09.txt` | 07.8 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 07.10 | 03 / `Step-02--07.10.txt` | 07.9 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 08 — WI-FI ROAM CORE

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 08.1 | 01 / `Step-01--08.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 08.2 | 01 / `Step-02--08.02.txt` | 08.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 08.3 | 01 / `Step-03--08.03.txt` | 08.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 08.4 | 01 / `Step-04--08.04.txt` | 08.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 08.5 | 02 / `Step-01--08.05.txt` | 08.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 08.6 | 02 / `Step-02--08.06.txt` | 08.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 08.7 | 03 / `Step-01--08.07.txt` | 08.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 08.8 | 03 / `Step-02--08.08.txt` | 08.7 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 09 — IDENTITY, ACCESS AND SECURITY FOUNDATION

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 09.1 | 01 / `Step-01--09.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 09.2 | 01 / `Step-02--09.02.txt` | 09.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 09.3 | 01 / `Step-03--09.03.txt` | 09.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 09.4 | 02 / `Step-01--09.04.txt` | 09.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 09.5 | 02 / `Step-02--09.05.txt` | 09.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 09.6 | 02 / `Step-03--09.06.txt` | 09.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 09.7 | 03 / `Step-01--09.07.txt` | 09.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 09.8 | 03 / `Step-02--09.08.txt` | 09.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 09.9 | 03 / `Step-03--09.09.txt` | 09.8 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 10 — NETWORK AND PARTNER MANAGEMENT

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 10.1 | 01 / `Step-01--10.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 10.2 | 01 / `Step-02--10.02.txt` | 10.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 10.3 | 01 / `Step-03--10.03.txt` | 10.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 10.4 | 02 / `Step-01--10.04.txt` | 10.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 10.5 | 02 / `Step-02--10.05.txt` | 10.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 10.6 | 02 / `Step-03--10.06.txt` | 10.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 10.7 | 03 / `Step-01--10.07.txt` | 10.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 10.8 | 03 / `Step-02--10.08.txt` | 10.7 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 11 — USERS, PACKAGES AND VOUCHERS

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 11.1 | 01 / `Step-01--11.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 11.2 | 01 / `Step-02--11.02.txt` | 11.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 11.3 | 01 / `Step-03--11.03.txt` | 11.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 11.4 | 02 / `Step-01--11.04.txt` | 11.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 11.5 | 02 / `Step-02--11.05.txt` | 11.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 11.6 | 02 / `Step-03--11.06.txt` | 11.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 11.7 | 03 / `Step-01--11.07.txt` | 11.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 11.8 | 03 / `Step-02--11.08.txt` | 11.7 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 12 — WI-FI ROAM QUOTA ENGINE

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 12.1 | 01 / `Step-01--12.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 12.2 | 02 / `Step-01--12.02.txt` | 12.1, 12.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 12.3 | 02 / `Step-02--12.03.txt` | 12.2, 12.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 12.4 | 02 / `Step-03--12.04.txt` | 12.3, 12.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 12.5 | 01 / `Step-02--12.05.txt` | 12.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 12.6 | 03 / `Step-01--12.06.txt` | 12.4, 12.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 12.7 | 03 / `Step-02--12.07.txt` | 12.2, 12.5, 12.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 12.8 | 03 / `Step-03--12.08.txt` | 12.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 12.9 | 03 / `Step-04--12.09.txt` | 12.8 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 13 — WI-FI ROAM ROAMING AND SESSION ENGINE

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 13.1 | 01 / `Step-01--13.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 13.2 | 01 / `Step-02--13.02.txt` | 13.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 13.3 | 01 / `Step-03--13.03.txt` | 13.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 13.4 | 02 / `Step-01--13.04.txt` | 13.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 13.5 | 02 / `Step-02--13.05.txt` | 13.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 13.6 | 02 / `Step-03--13.06.txt` | 13.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 13.7 | 03 / `Step-01--13.07.txt` | 13.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 13.8 | 03 / `Step-02--13.08.txt` | 13.7 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 14 — WI-FI ROAM ACCOUNTING ENGINE

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 14.1 | 01 / `Step-01--14.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 14.2 | 01 / `Step-02--14.02.txt` | 14.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 14.3 | 01 / `Step-03--14.03.txt` | 14.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 14.4 | 02 / `Step-01--14.04.txt` | 14.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 14.5 | 02 / `Step-02--14.05.txt` | 14.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 14.6 | 02 / `Step-03--14.06.txt` | 14.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 14.7 | 03 / `Step-01--14.07.txt` | 14.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 14.8 | 03 / `Step-02--14.08.txt` | 14.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 14.9 | 03 / `Step-03--14.09.txt` | 14.8 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 15 — FREERADIUS AND MIKROTIK INTEGRATION

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 15.1 | 01 / `Step-01--15.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 15.2 | 01 / `Step-02--15.02.txt` | 15.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 15.3 | 01 / `Step-03--15.03.txt` | 15.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 15.4 | 02 / `Step-01--15.04.txt` | 15.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 15.5 | 02 / `Step-02--15.05.txt` | 15.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 15.6 | 02 / `Step-03--15.06.txt` | 15.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 15.7 | 03 / `Step-01--15.07.txt` | 15.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 15.8 | 03 / `Step-02--15.08.txt` | 15.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 15.9 | 03 / `Step-03--15.09.txt` | 15.8 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 15.10 | 03 / `Step-04--15.10.txt` | 15.9 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 16 — FINANCIAL LEDGER FOUNDATION

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 16.1 | 01 / `Step-01--16.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 16.2 | 01 / `Step-02--16.02.txt` | 16.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 16.3 | 01 / `Step-03--16.03.txt` | 16.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 16.4 | 01 / `Step-04--16.04.txt` | 16.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 16.5 | 02 / `Step-01--16.05.txt` | 16.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 16.6 | 02 / `Step-02--16.06.txt` | 16.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 16.7 | 02 / `Step-03--16.07.txt` | 16.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 16.8 | 03 / `Step-01--16.08.txt` | 16.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 16.9 | 03 / `Step-02--16.09.txt` | 16.8, 11.8, 12.9 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 17 — WI-FI ROAM BILLING ENGINE

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 17.1 | 01 / `Step-01--17.01.txt` | 16.9, 14.9, 03.12 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 17.2 | 01 / `Step-02--17.02.txt` | 17.1, 14.7, 16.9 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 17.3 | 01 / `Step-03--17.03.txt` | 17.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 17.4 | 01 / `Step-04--17.04.txt` | 17.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 17.5 | 02 / `Step-01--17.05.txt` | 17.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 17.6 | 02 / `Step-02--17.06.txt` | 17.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 17.7 | 02 / `Step-03--17.07.txt` | 17.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 17.8 | 03 / `Step-01--17.08.txt` | 17.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 17.9 | 03 / `Step-02--17.09.txt` | 17.8 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 18 — SALES, AGENTS AND PROMOTIONAL REWARDS

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 18.1 | 01 / `Step-01--18.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 18.2 | 01 / `Step-02--18.02.txt` | 18.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 18.3 | 01 / `Step-03--18.03.txt` | 18.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 18.4 | 02 / `Step-01--18.04.txt` | 18.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 18.5 | 02 / `Step-02--18.05.txt` | 18.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 18.6 | 02 / `Step-03--18.06.txt` | 18.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 18.7 | 03 / `Step-01--18.07.txt` | 18.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 18.8 | 03 / `Step-02--18.08.txt` | 18.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 18.9 | 03 / `Step-03--18.09.txt` | 18.8 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 19 — SETTLEMENT AND ARCHIVE MANAGEMENT

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 19.1 | 01 / `Step-01--19.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 19.2 | 01 / `Step-02--19.02.txt` | 19.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 19.3 | 01 / `Step-03--19.03.txt` | 19.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 19.4 | 02 / `Step-01--19.04.txt` | 19.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 19.5 | 02 / `Step-02--19.05.txt` | 19.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 19.6 | 02 / `Step-03--19.06.txt` | 19.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 19.7 | 03 / `Step-01--19.07.txt` | 19.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 19.8 | 03 / `Step-02--19.08.txt` | 19.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 19.9 | 03 / `Step-03--19.09.txt` | 19.8 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 19.10 | 03 / `Step-04--19.10.txt` | 19.9 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 20 — WI-FI ROAM DESIGN SYSTEM

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 20.1 | 01 / `Step-01--20.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 20.2 | 01 / `Step-02--20.02.txt` | 20.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 20.3 | 01 / `Step-03--20.03.txt` | 20.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 20.4 | 02 / `Step-01--20.04.txt` | 20.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 20.5 | 02 / `Step-02--20.05.txt` | 20.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 20.6 | 02 / `Step-03--20.06.txt` | 20.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 20.7 | 03 / `Step-01--20.07.txt` | 20.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 20.8 | 03 / `Step-02--20.08.txt` | 20.7 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 21 — DASHBOARDS AND PORTALS

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 21.1 | 01 / `Step-01--21.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 21.2 | 01 / `Step-02--21.02.txt` | 21.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 21.3 | 01 / `Step-03--21.03.txt` | 21.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 21.4 | 02 / `Step-01--21.04.txt` | 21.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 21.5 | 02 / `Step-02--21.05.txt` | 21.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 21.6 | 02 / `Step-03--21.06.txt` | 21.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 21.7 | 03 / `Step-01--21.07.txt` | 21.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 21.8 | 03 / `Step-02--21.08.txt` | 21.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 21.9 | 03 / `Step-03--21.09.txt` | 21.8 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 21.10 | 04 / `Step-01--21.10.txt` | 21.9 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 21.11 | 04 / `Step-02--21.11.txt` | 21.10 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 22 — NOTIFICATIONS, REPORTS AND SUPPORTING SERVICES

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 22.1 | 01 / `Step-01--22.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 22.2 | 01 / `Step-02--22.02.txt` | 22.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 22.3 | 01 / `Step-03--22.03.txt` | 22.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 22.4 | 01 / `Step-04--22.04.txt` | 22.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 22.5 | 02 / `Step-01--22.05.txt` | 22.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 22.6 | 02 / `Step-02--22.06.txt` | 22.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 22.7 | 02 / `Step-03--22.07.txt` | 22.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 22.8 | 03 / `Step-01--22.08.txt` | 22.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 22.9 | 03 / `Step-02--22.09.txt` | 22.8 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 23 — SECURITY, QUALITY AND INTEGRATION REVIEW

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 23.1 | 01 / `Step-01--23.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 23.2 | 01 / `Step-02--23.02.txt` | 23.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 23.3 | 01 / `Step-03--23.03.txt` | 23.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 23.4 | 02 / `Step-01--23.04.txt` | 23.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 23.5 | 02 / `Step-02--23.05.txt` | 23.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 23.6 | 02 / `Step-03--23.06.txt` | 23.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 23.7 | 03 / `Step-01--23.07.txt` | 23.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 23.8 | 03 / `Step-02--23.08.txt` | 23.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 23.9 | 03 / `Step-03--23.09.txt` | 23.8 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 23.10 | 04 / `Step-01--23.10.txt` | 23.9 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 24 — MONITORING, BACKUP AND RECOVERY

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 24.1 | 01 / `Step-01--24.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 24.2 | 01 / `Step-02--24.02.txt` | 24.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 24.3 | 01 / `Step-03--24.03.txt` | 24.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 24.4 | 01 / `Step-04--24.04.txt` | 24.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 24.5 | 02 / `Step-01--24.05.txt` | 24.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 24.6 | 02 / `Step-02--24.06.txt` | 24.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 24.7 | 02 / `Step-03--24.07.txt` | 24.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 24.8 | 03 / `Step-01--24.08.txt` | 24.7 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 24.9 | 03 / `Step-02--24.09.txt` | 24.8 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 24.10 | 03 / `Step-03--24.10.txt` | 24.9 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 25 — WI-FI ROAM INSTALLER, UPDATER AND RELEASE PACKAGING

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 25.1 | 01 / `Step-01--25.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 25.2 | 01 / `Step-02--25.02.txt` | 25.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 25.3 | 01 / `Step-03--25.03.txt` | 25.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 25.4 | 02 / `Step-01--25.04.txt` | 25.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 25.5 | 02 / `Step-02--25.05.txt` | 25.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 25.6 | 02 / `Step-03--25.06.txt` | 25.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 25.7 | 03 / `Step-01--25.07.txt` | 25.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 25.8 | 03 / `Step-02--25.08.txt` | 25.7, 24.10 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 25.9 | 04 / `Step-01--25.09.txt` | 25.8 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 25.10 | 04 / `Step-02--25.10.txt` | 25.9 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 26 — CLOUD INFRASTRUCTURE SETUP

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 26.1 | 01 / `Step-01--26.01.txt` | Phase gates | PLANNED | NOT RUN | NOT ASSESSED | — |
| 26.2 | 01 / `Step-02--26.02.txt` | 26.1 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 26.3 | 01 / `Step-03--26.03.txt` | 26.2 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 26.4 | 02 / `Step-01--26.04.txt` | 26.3 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 26.5 | 02 / `Step-02--26.05.txt` | 26.4 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 26.6 | 02 / `Step-03--26.06.txt` | 26.5 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 26.7 | 03 / `Step-01--26.07.txt` | 26.6 | PLANNED | NOT RUN | NOT ASSESSED | — |
| 26.8 | 03 / `Step-02--26.08.txt` | 26.7 | PLANNED | NOT RUN | NOT ASSESSED | — |

### Phase 27 — DEPLOYMENT AND DEVICE INTEGRATION

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 27.1 | 01 / `Step-01--27.01.txt` | Phase gates | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 27.2 | 01 / `Step-02--27.02.txt` | 27.1 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 27.3 | 01 / `Step-03--27.03.txt` | 27.2 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 27.4 | 02 / `Step-01--27.04.txt` | 27.3 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 27.5 | 02 / `Step-02--27.05.txt` | 27.4 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 27.6 | 02 / `Step-03--27.06.txt` | 27.5 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 27.7 | 03 / `Step-01--27.07.txt` | 27.6 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 27.8 | 03 / `Step-02--27.08.txt` | 27.7 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 27.9 | 03 / `Step-03--27.09.txt` | 27.8 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |

### Phase 28 — FIELD TESTING AND PILOT OPERATION

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 28.1 | 01 / `Step-01--28.01.txt` | Phase gates | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 28.2 | 01 / `Step-02--28.02.txt` | 28.1 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 28.3 | 01 / `Step-03--28.03.txt` | 28.2 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 28.4 | 01 / `Step-04--28.04.txt` | 28.3 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 28.5 | 02 / `Step-01--28.05.txt` | 28.4 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 28.6 | 02 / `Step-02--28.06.txt` | 28.5 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 28.7 | 02 / `Step-03--28.07.txt` | 28.6 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 28.8 | 02 / `Step-04--28.08.txt` | 28.7 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 28.9 | 03 / `Step-01--28.09.txt` | 28.8 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 28.10 | 03 / `Step-02--28.10.txt` | 28.9 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 28.11 | 03 / `Step-03--28.11.txt` | 28.10 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 28.12 | 03 / `Step-04--28.12.txt` | 28.11 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |

### Phase 29 — PRODUCTION RELEASE

| Step | Part / step file | Direct prerequisites | Work state | Verification | Field | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| 29.1 | 01 / `Step-01--29.01.txt` | Phase gates | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 29.2 | 01 / `Step-02--29.02.txt` | 29.1 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 29.3 | 01 / `Step-03--29.03.txt` | 29.2 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 29.4 | 02 / `Step-01--29.04.txt` | 29.3 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 29.5 | 02 / `Step-02--29.05.txt` | 29.4 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 29.6 | 02 / `Step-03--29.06.txt` | 29.5 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 29.7 | 03 / `Step-01--29.07.txt` | 29.6 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |
| 29.8 | 03 / `Step-02--29.08.txt` | 29.7 | PLANNED | NOT RUN | FIELD PENDING (planned) | — |

## Current limitations, pending decisions and next action

- Existing root commit [`77e8f30f3f081b3096fec2adebcb017b229fc7ff`](https://github.com/bingattban/WiFiRoam/commit/77e8f30f3f081b3096fec2adebcb017b229fc7ff) was retained; identity/description are in README; repository About was previously empty. Dedicated least-privilege credential isolation has not been proven; only repository-specific actions were used. No permission expansion or credential creation. See [access and protection evidence](docs/DEVELOPMENT.md).
- Main protection verified enabled; no required CI contexts, no workflow files, no Actions runs, no commit statuses or check runs on starting main SHA at this inspection. Phase 07 will create Linux Core/Release and enroll actual required checks. Phases 00 and current 01.7 documentation scope use document/repository checks only; no runtime, release or Windows artifacts, testing of real services, or production operation exists.
- Distribution license/reuse and supported dependency versions remain pending their designated Phase 02 and 06.4 review; no invented license or versions. Technical/business details, commercial terms, costs, operational targets and field environments still require evidence or decisions as identified in [decision record](docs/DECISIONS.md). No later requirement is implemented by listing it here.
- The privacy policy and synthetic configuration examples are documentation controls, not a guarantee that history is secret-free, live secret infrastructure, operational certification or field validation. Do not expose real credentials or data.
- Step 01.7 acceptance requires accounting/settlement/sales requirements and evidence-source movement coverage, journey diagram/text, existing illustrative arithmetic, versioned terms, balanced ledger, four independent statement/three payment statuses, immutable archive/linked correction and approved funding/holds/role boundaries. Task #24 will link focused candidate checks and protected-main merge evidence. Actual financial model approval, ledger/settlement and runtime/field tests remain pending designated stages; no new scope until owner sends 01.8.
