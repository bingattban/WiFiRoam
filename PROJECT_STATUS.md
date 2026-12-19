# Project status

This is the initial status document introduced by Step 00.2. The complete step-by-step tracker, evidence schema and delegation record are scheduled for Step 00.7; the initial record below is limited to observed work. Verify current main and pull requests before using this record for a new step.

- Project: Wi-Fi Roam | تجوال واي فاي
- Repository: https://github.com/bingattban/WiFiRoam (public, owner `bingattban`)
- Default branch: `main`
- Current phase: 00 — Repository Foundation, Part 02.
- Verified starting main: `1d1c0e78a919a9219f23267095ede6229f7b3a63`.
- Owner authorization: Step 00.6 only, received 2026-12-19; dedicated task/branch/PR, available protection and verification authorized. Merge only after verified acceptance. Stop at the end of 00.6.

| Step | State at preparation of this documentation | Evidence or next gate |
| --- | --- | --- |
| 00.1 | Completed and verified | [PR #1](https://github.com/bingattban/WiFiRoam/pull/1), [merged main commit](https://github.com/bingattban/WiFiRoam/commit/37766c10fbe0fd025273cb3e9fcbc3089bb5c493); identity and public URL verified on main. |
| 00.2 | Completed and verified | [PR #2](https://github.com/bingattban/WiFiRoam/pull/2), [verified completion evidence](https://github.com/bingattban/WiFiRoam/pull/2#issuecomment-7866995305), [merged main commit](https://github.com/bingattban/WiFiRoam/commit/bc61355fde5833f952a68bd5c3f7104c6cb4aa61). |
| 00.3 | Access record completed and verified; technical least-privilege credential limitation remains disclosed | [PR #3](https://github.com/bingattban/WiFiRoam/pull/3), [verified completion evidence](https://github.com/bingattban/WiFiRoam/pull/3#issuecomment-7867098610), [merged main commit](https://github.com/bingattban/WiFiRoam/commit/9c929f386a037f0f49b37b98d3fec67ae740a4f6). |
| 00.4 | Completed and verified | [Completed task #4](https://github.com/bingattban/WiFiRoam/issues/4), [PR #5](https://github.com/bingattban/WiFiRoam/pull/5), [verification evidence](https://github.com/bingattban/WiFiRoam/pull/5#issuecomment-7867176117), [merged main commit](https://github.com/bingattban/WiFiRoam/commit/f38c4c73c3f78ac81a8b011a1027ce5b609188fd). |
| 00.5 | Completed and verified; bounded security review, not security certification | [Closed task #6](https://github.com/bingattban/WiFiRoam/issues/6), [PR #7](https://github.com/bingattban/WiFiRoam/pull/7), [verification evidence](https://github.com/bingattban/WiFiRoam/pull/7#issuecomment-7867438586), [merged main commit](https://github.com/bingattban/WiFiRoam/commit/1d1c0e78a919a9219f23267095ede6229f7b3a63). |
| 00.6 | Bootstrap and actual main protection verified; PR acceptance/merge evidence tracked in same PR | [Task #8](https://github.com/bingattban/WiFiRoam/issues/8), [PR #9](https://github.com/bingattban/WiFiRoam/pull/9), [development record](docs/DEVELOPMENT.md#default-branch-bootstrap-and-protection--step-006); saved main rule verified via owner UI and branch metadata. |
| 00.7 | Planned | Await Step 00.6 acceptance and separate owner authorization. |
| 01–29 | Planned | Follow [the approved roadmap](ROADMAP.md) and all relevant phase gates. |

## Mobile quick links

[Task issue #8](https://github.com/bingattban/WiFiRoam/issues/8) · [All tasks](https://github.com/bingattban/WiFiRoam/issues) · [Pull requests](https://github.com/bingattban/WiFiRoam/pulls) · [Actions](https://github.com/bingattban/WiFiRoam/actions)

## Approved reference versions

The project uses the aligned copies in `docs/reference/` with the following SHA-256 hashes:

| Reference | SHA-256 |
| --- | --- |
| [Technical specification v2.0](docs/reference/Wi-Fi-Roam-Technical-Specification-v2.0.txt) | `0b3f32bef5470c0da72dd2ca63c855bf7d6fe86521e84991971b6347b5007b54` |
| [Master development roadmap v2.0](docs/reference/Wi-Fi-Roam-Master-Development-Roadmap-v2.0.txt) | `aee8fc7286aa118b8d148596856d35aff487b8ccc75a08298b152d4f62acd635` |
| [Mandatory AI development rules v2.0](docs/reference/Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.0.txt) | `16524d24a76f96b317e2786a56f275fdbe6afc421546911aff84328656fd37ec` |

## Limitations and next action

- Main existed with an initial README commit. The official identity and description are in README; GitHub About metadata was still empty at the previous verification.
- Main protection was enabled and verified in Step 00.6; recheck actual configuration for later work. Required CI checks are deferred to Phase 07, not represented as passing. Access mechanism and observed capabilities are recorded in [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md). Dedicated least-privilege credential isolation has not been proven; no permission expansion or shared connection change performed.
- No application/runtime CI, tests, field trials, production deployment, or release packages exist. Applicable document checks are not substitutes for future software or real-device tests. Linux Core/Release are established at Phase 07.
- Distribution license remains pending the Phase 02 review.
- Secret-free templates and handling policy are documentation-stage controls, not live secret injection, CI secret scanning, production key setup or operational security certification. Actual security integration and permission verification require their designated phases.
- Consult PR #9 for actual acceptance and post-merge verification; stop before Step 00.7 until explicitly authorized.
