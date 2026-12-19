# Project status

This is the initial status document introduced by Step 00.2. The complete step-by-step tracker, evidence schema and delegation record are scheduled for Step 00.7; the initial record below is limited to observed work. Verify current main and pull requests before using this record for a new step.

- Project: Wi-Fi Roam | تجوال واي فاي
- Repository: https://github.com/bingattban/WiFiRoam (public, owner `bingattban`)
- Default branch: `main`
- Current phase: 00 — Repository Foundation, Part 01.
- Verified starting main: `37766c10fbe0fd025273cb3e9fcbc3089bb5c493`.
- Owner authorization: Step 00.2 only, received 2026-12-19; ordinary branch/PR/verification/merge within this step authorized. Stop at the end of 00.2.

| Step | State at preparation of this documentation | Evidence or next gate |
| --- | --- | --- |
| 00.1 | Completed and verified | [PR #1](https://github.com/bingattban/WiFiRoam/pull/1), [merged main commit](https://github.com/bingattban/WiFiRoam/commit/37766c10fbe0fd025273cb3e9fcbc3089bb5c493); identity and public URL verified on main. |
| 00.2 | Documentation prepared; awaiting PR checks, authorized merge and post-merge verification | [Step 00.2 PR evidence](https://github.com/bingattban/WiFiRoam/pulls?q=is%3Apr+%22Phase+00.2%22). The corresponding PR conversation records the actual final candidate and post-merge evidence; this candidate document is not a claim of successful CI or merge. |
| 00.3–00.7 | Planned | Await predecessor verification and separate owner authorization. |
| 01–29 | Planned | Follow [the approved roadmap](ROADMAP.md) and all relevant phase gates. |

## Approved reference versions

The project uses the aligned copies in `docs/reference/` with the following SHA-256 hashes:

| Reference | SHA-256 |
| --- | --- |
| [Technical specification v2.0](docs/reference/Wi-Fi-Roam-Technical-Specification-v2.0.txt) | `0b3f32bef5470c0da72dd2ca63c855bf7d6fe86521e84991971b6347b5007b54` |
| [Master development roadmap v2.0](docs/reference/Wi-Fi-Roam-Master-Development-Roadmap-v2.0.txt) | `aee8fc7286aa118b8d148596856d35aff487b8ccc75a08298b152d4f62acd635` |
| [Mandatory AI development rules v2.0](docs/reference/Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.0.txt) | `16524d24a76f96b317e2786a56f275fdbe6afc421546911aff84328656fd37ec` |

## Limitations and next action

- Main existed with an initial README commit. The official identity and description are in README; GitHub About metadata was still empty at the previous verification.
- Main protection was observed disabled at the start of this step; bootstrap/protection is Step 00.6. Actual access mechanism and scope are documented/verified in Step 00.3.
- No application/runtime CI, tests, field trials, production deployment, or release packages exist. Applicable document checks are not substitutes for future software or real-device tests. Linux Core/Release are established at Phase 07.
- Distribution license remains pending the Phase 02 review.
- After Step 00.2 is verified, stop until the owner authorizes Step 00.3.
