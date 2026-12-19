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
