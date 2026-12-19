# Development access and delegation

## Repository access record — Step 00.3

- Date: 2026-12-19.
- Authorized repository: [bingattban/WiFiRoam](https://github.com/bingattban/WiFiRoam), owner `bingattban`, public, default branch `main`.
- Authorized tool: the existing authenticated GitHub connector/API connection selected for the repository owner. Its GitHub login and the repository metadata independently agreed with the declared owner. No personal access token, password, private key or connection identifier was requested, exposed or committed.
- Current verified base: [`bc61355fde5833f952a68bd5c3f7104c6cb4aa61`](https://github.com/bingattban/WiFiRoam/commit/bc61355fde5833f952a68bd5c3f7104c6cb4aa61). Step 00.2 completed with [PR #2 and its verification evidence](https://github.com/bingattban/WiFiRoam/pull/2#issuecomment-7866995305).

### Capabilities and verification evidence

| Operation | Observed result |
| --- | --- |
| Authenticate as owner | Actual authenticated GitHub login was `bingattban`; confirmed repository owner, public visibility and default branch through connected API metadata. |
| Read repository/files | Read the main tree and current governance/status documents from the verified main SHA; the three governing reference blobs match the previously verified Step 00.2 tree. |
| Create branch and write content | [PR #1](https://github.com/bingattban/WiFiRoam/pull/1) and [PR #2](https://github.com/bingattban/WiFiRoam/pull/2) prove real writes on dedicated branches, without direct development on main. A scoped current-step branch/PR supplies the fresh nondestructive check. |
| Create and inspect PRs | Both returned actual PR IDs, head/base, changed content and merge status. Current open-PR inspection succeeded. |
| Inspect Actions and commit checks | Queries on verified main succeeded; no workflow runs or commit statuses exist for that revision. The interface can inspect those records; no workflow execution, software test or CI permission certification is claimed. |
| Merge and verify authorized changes | PRs 1 and 2 were merged with verified expected head commits; reading main confirmed their merged results. Current-step merge evidence belongs to its own PR. |

### Authorization and least privilege

The owner's explicit step-by-step authorization covers this repository and the specific step only. Read, dedicated-branch writes, pull requests, applicable checks and merge after verified acceptance are within that scope; no perpetual or cross-project authorization is implied. This scope ends after Step 00.3. Further steps require separate owner authorization.

Observed account metadata reports the repository owner has admin-level rights (including read and push). This is **not** a claim that a dedicated least-privilege credential has been established: connector-level permission granularity and isolation to only this repository have not been proven. Do not exercise unrelated or elevated rights; use only the minimum necessary repository-specific operations. Do not change a shared connection's repository selection or permissions, create or expose credentials, grant access, modify other repositories, or bypass existing protections. Hard-scoped credential provisioning or changing a shared installation requires owner-approved action through a supported protected authorization mechanism; document any remaining technical limitation without inventing reduced permissions. No new permissions were granted by this step.

Current access verification is valid for the observed connection and revision only. Recheck actual authorization, target, base, relevant permissions, and tool availability before every new scope. Stop affected work on auth failure, an unmet required permission/check, an unexpected account, or protected-branch conflict; do not retry with an unrelated account, request tokens in ordinary chat, or bypass protection.

### CI and protection boundary

The repository is documentation-only. No application workflow, runner execution, test artifact or CI write credential is provisioned at this step. Main protection was observed disabled; bootstrap/protection is Step 00.6. Linux Core and Release workflows and their actual permission configuration are scheduled for Phase 07. When authorized, grant only the specific workflow/job permissions required, keep untrusted PRs isolated from secrets and privileged write access, and verify actual runner/check results on the candidate before merges. No production access, external review service purchase, or security settings change is authorized here.

See [the governing rules](reference/Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.0.txt), [the roadmap](../ROADMAP.md), [agent guidance](../AGENTS.md), [security](../SECURITY.md) and [project status](../PROJECT_STATUS.md). This initial development record does not define runtime setup, costs, dependency versions or later engineering steps.

## GitHub work organization — Step 00.4

The existing repository already had Issues enabled and standard labels (including `documentation`, `bug`, `enhancement`, `question` and `duplicate`). Keep those existing facilities; no separate project board, bulk-created issues, custom labels or duplicate task database are needed.

### Repository layout

| Location | Responsibility |
| --- | --- |
| Repository root | Project identity, governance navigation, status, changelog, contribution/security guidance and repository-wide configuration. |
| `docs/reference/` | Exact approved specification, roadmap and mandatory rules; retain original IDs and versions. |
| `docs/` | Specialized development, design and engineering documentation added when its roadmap step is authorized. |
| `.github/ISSUE_TEMPLATE/roadmap-task.md` | Reusable lightweight issue template for roadmap work. Future workflow files belong under `.github/workflows/` only once Phase 07 authorizes CI. |

Do not create empty app modules, service directories, scaffolding, fake fixtures or duplicate roadmaps. The design and development environment steps establish actual code and directory boundaries.

### One task, linked evidence

1. Open [project status](../PROJECT_STATUS.md) and the [single roadmap](../ROADMAP.md). Confirm the owner-supplied step file, dependencies, acceptance conditions and current main SHA. A GitHub issue by itself is not authorization.
2. Find an existing issue or PR for the same canonical step ID before creating anything. Where a distinct task record is useful, create or reuse one issue using the [roadmap task template](../.github/ISSUE_TEMPLATE/roadmap-task.md) and an existing appropriate label. Keep only scope, dependency and evidence links in the issue; do not copy the entire roadmap or create issues for unapproved future steps.
3. Use the authorized dedicated branch, respecting the prevailing branch policy. Title PRs with the canonical step ID; link the task issue and verified predecessor. Follow [CONTRIBUTING.md](../CONTRIBUTING.md) for checks, merge, post-merge verification, and approval boundaries.
4. Keep the current progress and roadmap navigation in [PROJECT_STATUS.md](../PROJECT_STATUS.md); the PR carries actual changes, candidate/check/merge evidence. The task issue links to those records instead of repeating them. A verified existing feature does not need a dummy branch, PR or redundant issue.
5. Close the current task as completed only after actual acceptance and post-merge verification, with a link to the PR evidence. Leave blocked/field-pending tasks open or explicitly identified; do not use a closed issue as proof of acceptance by itself. Never start a later step without the owner's next explicit authorization.

Mobile navigation: [status](../PROJECT_STATUS.md) · [issues](https://github.com/bingattban/WiFiRoam/issues) · [PRs](https://github.com/bingattban/WiFiRoam/pulls) · [Actions](https://github.com/bingattban/WiFiRoam/actions). No paid project-management service is required.

Real initial task record: [Issue #4 — Step 00.4](https://github.com/bingattban/WiFiRoam/issues/4), linked from the current status, with predecessor evidence in PR #3. Verify its corresponding PR/change evidence and final state before declaring this step complete.

## Default branch bootstrap and protection — Step 00.6

### Verified baseline (2026-12-19)

- Repository owner: `bingattban`; authenticated account and ownership metadata agree. Public repository; the approved default branch is already `main`.
- Initial root commit: [`77e8f30f3f081b3096fec2adebcb017b229fc7ff`](https://github.com/bingattban/WiFiRoam/commit/77e8f30f3f081b3096fec2adebcb017b229fc7ff) (2026-12-19 11:46:13 UTC), containing only README.md. Existing history is retained; no new root, direct push to main, reset, force push or bootstrap exception exercised in this step.
- Starting main: [`1d1c0e78a919a9219f23267095ede6229f7b3a63`](https://github.com/bingattban/WiFiRoam/commit/1d1c0e78a919a9219f23267095ede6229f7b3a63); [Step 00.5 evidence](https://github.com/bingattban/WiFiRoam/pull/7#issuecomment-7867438586) and closed task #6 verified before work.
- Rule 05.7 permits an owner-authorized minimal initial commit only for an empty repository or missing initial branch. Normal work continues through dedicated branches and PRs. It does not permit bypassing protection or claiming nonexistent tests succeeded.

| Protection / check | Actual baseline |
| --- | --- |
| Main exists, default branch | Verified |
| Branch protection | Disabled (`protected: false` in branch metadata) |
| Required status checks | Not enforced; no reported contexts |
| Repository rulesets | None listed by repository rulesets API |
| Detailed branch protection read | HTTP 403, resource not accessible by integration |
| Available protection write | Not exposed through current authorized connector; not performed |
| Application CI (Linux Core/Release) | Not implemented; NOT RUN |

### Pending owner/admin configuration and acceptance

Configure protection on exactly `main` via [repository branch settings](https://github.com/bingattban/WiFiRoam/settings/branches) or an equivalent active ruleset. Require pull requests; block force pushes and deletions; enforce restrictions for administrators too (no bypass). For this bootstrap-only stage do not require unavailable independent reviews, application status checks, or unrelated restrictions. When Phase 07 establishes CI, add and enforce the actual required Linux Core and Release check contexts only after authoritative runs establish their exact names; verify the checks correspond to the candidate SHA. See [GitHub branch protection documentation](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-protected-branches/about-protected-branches).

These are pending desired settings, **not** a claim that they are active. If a setting or permission is unavailable, record the deficiency and request authorized resolution. Do not weaken protections, use unrelated accounts, or create credentials in chat. [Task #8](https://github.com/bingattban/WiFiRoam/issues/8) remains open until actual effective protection, required documentation checks, authorized PR merge and post-merge verification are established. No subsequent step is authorized.
