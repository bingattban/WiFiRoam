# Phase 24 — Monitoring, Backup and Recovery Verification Report

**Project**: Wi-Fi Roam | تجوال واي فاي  
**Roadmap coverage**: Steps 24.1–24.10 (A38, A39, A40, A46; ADR-013; LP-03–LP-05)  
**Authority**: OD-20261220 [B]/[U], Technical Specification v2.3, Roadmap v2.3, Mandatory AI Rules v2.3, Detailed Guide / Execution Steps EN v1.4.  
**Acceptance status**: IMPLEMENTED_PENDING_EXTERNAL_QUALIFICATION. Not a phase completion or production authorization.

## 1. Approved recovery objectives (24.5–24.10)

| Objective | Binding target | Evidence boundary |
| --- | --- | --- |
| Full encrypted snapshots | Default every 6 hours; administration may adjust within approved recovery constraints | 6-hour legacy timer and application policy; scheduling and rotation qualification must use the actual configured runner. |
| Full-snapshot retention | Maximum 20 verified snapshots per applicable destination, oldest removed only after verified replacement | Local and account/folder-scoped external rotation are software requirements; unverified legacy/foreign objects must not be deleted. |
| RPO | At most 15 minutes; continuously or at most 15-minute off-host binlog shipping | Authenticated chain and independent checkpoint evidence; actual off-host data-loss window must be measured. |
| RTO | At most 60 minutes, including fetch, restore, replay and reconciliation | Measure representative isolated recovery; a database import time is not total RTO. |
| External destination | Authorized Google Drive using narrow OAuth scope, free quota initially; encrypted local copies and independently recoverable key | Actual authorized account, capacity and transfer/retrieval evidence required. No paid provider or real credentials in repo. |

The previous 2026-12-19 report's daily/24-hour, 14-day and 30-daily/12-monthly proposals are superseded by the approved decision, not alternative current policies. Earlier timing and test counts are historical only (retained in Git history).

## 2. Verified historical CI checkpoint (24.7/24.8, A40)

Exact branch candidate `6b3019d8c9a40eb085fcaf7837353e8571291b2f` was independently checked against the GitHub Actions run results:
- [Linux Core (push)](https://github.com/bingattban/WiFiRoam/actions/runs/50926905044) and [Linux Core (PR)](https://github.com/bingattban/WiFiRoam/actions/runs/50926911580): success; isolated MariaDB backup/restore and authenticated mirror/Restic/binlog checks passed.
- [Linux Release (push)](https://github.com/bingattban/WiFiRoam/actions/runs/50926904958) and [Linux Release (PR)](https://github.com/bingattban/WiFiRoam/actions/runs/50926911429): success.
- Detailed prior evidence: [PR #19 checkpoint](https://github.com/bingattban/WiFiRoam/pull/19#issuecomment-7930632928). Disposable CI containers and runner-local storage are not independently hosted recovery or actual Drive evidence.

Later candidate `d40d32cdedc0d2327d7b33db62b85f0e8e49c401` adds application scheduling, OAuth token renewal and account/folder-scoped verified external retention; [Core](https://github.com/bingattban/WiFiRoam/actions/runs/50929539101) failed Larastan before PHPUnit. Corrective candidate `f8531ff0c7538606181274eb24505c141f51b737` removes only the redundant token comparison after verified scope. See [Core](https://github.com/bingattban/WiFiRoam/actions/runs/50946446754) and [Release](https://github.com/bingattban/WiFiRoam/actions/runs/50946446746) for exact-candidate results. Core completed successfully (135 PHPUnit tests / 2011 assertions; Larastan no errors; isolated application snapshot, authenticated three-binlog replay, reconciliation and tamper rejection passed). Release verify-candidate passed; final packaging was still running at this checkpoint. No historical run certifies a later SHA.

## 3. Open acceptance evidence (24.6–24.10)

- Actual authorized Google Drive account: encrypted snapshot and both integrity companions, quota/unknown state, rotation after verified replacement, disconnect/account change without implicit deletion, retrieval and isolated restore. HTTP fakes exercise software contracts, not the provider.
- Independently recoverable key, actual independent destination and protected binlog terminal/checkpoint evidence; measure end-to-end RPO/RTO under representative source loss, replay and quota/ledger/session reconciliation. Retain the recovery hold until reconciliation passes.
- Verify original router baseline/restoration separately for qualified RouterOS devices; no production router mutation under this software PR.
- Phase 24 requires a separate disposable Linux recovery lab and authorized free Drive test account, not a production VPS. Phase 26–28 VPS and field tests remain separate gates. Do not declare Phase 24 or subsequent phases accepted when these prerequisites remain open.
- Exact candidate Core/Release and required owner review/merge protections must pass before merge. The current PR remains draft; main protection needs owner/administrator action. Owner directed continued software development/testing on 2026-12-22 while deferring external qualification; this does not waive the external acceptance gate.

## 4. Software closure checkpoint — 2026-12-22

At exact candidate `89a700311bf57de70ce76f811f90cf90613abf42` (PR #19), [Core push](https://github.com/bingattban/WiFiRoam/actions/runs/50949922957), [Core PR](https://github.com/bingattban/WiFiRoam/actions/runs/50949932443), [Release push](https://github.com/bingattban/WiFiRoam/actions/runs/50949922886), and [Release PR](https://github.com/bingattban/WiFiRoam/actions/runs/50949932459) all succeeded. Core recorded 135 PHP tests / 2018 assertions; genuine disposable MariaDB 10.11.19 restore, three authenticated binlog segments, application reconciliation and tamper rejection passed. Composer audit passed after updating CommonMark to 2.11.1. Release artifact ID 17501482478, GitHub artifact ZIP digest `sha256:f3b73208000bec31372383af6447165d356b7dae57e73846890fa16d5f8c0c34` (GitHub metadata, not the inner tar hash).

**Software checklist closed for the tested candidate; external acceptance remains pending.** The owner explicitly directed software closure and progression to Phase 25 while independent Drive/host-loss recovery qualification is deferred. No authorization to merge, publish, use production, waive RPO/RTO, or claim physical RouterOS evidence. Main remains `8648b6aac4b9dc05c932f7e732610ed26dca5842`, protection disabled, PR draft. Phase 25 disposable software work may proceed while the external gate remains pending; do not assert canonical commercial acceptance.
