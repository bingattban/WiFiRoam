# Agent Access Mechanism & Delegation Boundaries (Step 00.3)

**Canonical Step:** `00.3` (Phase 00 — Repository Foundation, Part 01)  
**Target Repository:** `https://github.com/bingattban/WiFiRoam` (Owner: `bingattban`, Visibility: `public`, Technical Slug: `wifi-roam`)  
**Default Branch:** `main` (current lineage root `3643cdb1e3ff73407197f841b042371703d14dc4`, Layered v3 imported via PR #81)  
**Last live GitHub verification:** 2026-12-29 (UTC); prior offline records retained below.

---

## Current GitHub verification (2026-12-29)

The following supersedes the offline-only capability assessment below, without assuming shell credentials or broad delegation.

| Capability | Status | Verified observation |
| --- | --- | --- |
| Repository identity and read | VERIFIED | Public `bingattban/WiFiRoam`, default `main`, pinned base `1e2df21d76fbaa7a3b2b9c29e600881a30933904`. |
| Repository permission | VERIFIED | GitHub connector reports repository read/push/admin permission for the linked owner and collaborator permission `admin`. This is capability, not authorization to use privileged operations. |
| Non-destructive write | VERIFIED | Created isolated branch `fix/phase-00-live-governance-reconciliation` at the pinned base. No direct main push. |
| PR and checks | VERIFIED for previous candidate | PR #96 merged after exact Core and Release success. Current main Core passed; current main Release was still running at inspection. Fresh exact-candidate CI and explicit owner merge authorization are required for this batch. |
| Default branch protection | VERIFIED via active ruleset | [Ruleset 30819325](https://github.com/bingattban/WiFiRoam/rules/30819325): 15 strict required job checks, PR and resolved threads, no deletion/non-fast-forward, no bypass actors. Classic branch-protection endpoint inaccessible (403); no settings changed. |
| Production/provider/device | NOT QUALIFIED | No VPS, live router, Google Drive, commercial activation or release authorization inferred. |

Use the GitHub connector for authorized repository operations; local shell access does not establish remote credentials. Do not request or record tokens. Explicit owner approval is required to merge this candidate. The historical archive entry claiming PR #1 was the bootstrap is not verified in the current lineage; the current root is `3643cdb1e3ff73407197f841b042371703d14dc4` and Layered v3 import was PR #81.

See [the live project status](../PROJECT_STATUS.md#phase-00-live-repository-reconciliation-2026-12-29) for evidence and blockers.

## Historical offline capability record (2026-12-20 / 2026-12-23)

### 1. Previously Configured Tools & Verified Capabilities

| Capability | Status | Scope / Verification Evidence |
| :--- | :--- | :--- |
| **Local Workspace Execution** | `VERIFIED` | Full local file inspection, editing, automated testing, and clean archive packaging inside isolated Linux sandbox. |
| **Backend Runtime & Quality Gates** | `VERIFIED` | PHP `8.2.36`, Composer `2.5.5`, Laravel `12.77.0`, Pint (`202` files PASS), Larastan Level 5 (`0` errors), PHPUnit `11.5.58` (`123/123` PASS). |
| **Live Database & RADIUS Services** | `VERIFIED` | Live isolated MariaDB `10.11.19` (`127.0.0.1`) with ROW binlog enabled and FreeRADIUS `3.2.1` (`rlm_rest`, `radclient`). |
| **Frontend Runtime & Quality Gates** | `VERIFIED` | Node `18.20.4`, npm `9.2.0`, Vue `3.5`, TypeScript `5.7`, Prettier (`PASS`), ESLint (`0` errors), `vue-tsc` (`0` errors), Vitest `2.1.9` (`34/34` PASS), Vite `5.4.21` build (`PASS`). |
| **GitHub Remote Read (Public URL)** | `VERIFIED (prior baseline)` | Public repository URL and PR #1 baseline recorded; public URL does **not** grant write access. |
| **GitHub Remote Write (`git push` / PR / Merge)** | `BLOCKED — NO CREDENTIALS` | No GitHub write token or GitHub App installation is mounted in the sandbox, and the delivered archive intentionally excludes `.git/`. Owner performs authorized push/PR from local checkout (`docs/DEPLOYMENT_AND_PUSH_GUIDE.md`). |
| **GitHub Actions CI Execution (`ci.yml` + `release.yml`)** | `AWAITING PUSH` | Parallel Linux Core (`.github/workflows/ci.yml`) and Linux Release (`.github/workflows/release.yml`) workflows are defined locally; remote execution is pending push to GitHub. |
| **Google Drive OAuth 2.0 External Backup** | `BLOCKED — NO CREDENTIALS` | Software OAuth 2.0 (`drive.file`) and encrypted local/mirror backup verified locally; live Google Cloud OAuth credentials and test account are not mounted in sandbox. |
| **Cloud VPS & Physical MikroTik Hardware** | `UNAVAILABLE IN SANDBOX` | Deferred to Group G (Phases 26–29) pending owner infrastructure & hardware lab provisioning. |

---

## 2. Least-Privilege & Security Policy

- **No Secrets in Chat:** Never request or paste GitHub PATs, SSH private keys, Google OAuth secrets, RADIUS secrets, or `.env` files in chat.
- **Preferred Future Remote Mechanism:** Scoped fine-grained GitHub token or GitHub App installed strictly on `bingattban/WiFiRoam` with least-privilege permissions (`Contents: Read & Write`, `Pull requests: Read & Write`, `Actions: Read`, no repository deletion/admin override).
- **Delegation Boundary:** The agent may only inspect, implement, test, and document within the exact steps explicitly authorized by the project owner. Direct pushes to `main` are prohibited after bootstrap.
- **Honest Evidence Rule (Rule 02.4 / C44):** Unverified remote pushes, CI runs, Google Drive uploads, or physical hardware tests must always be marked `AWAITING PUSH`, `PENDING`, or `BLOCKED`, never reported as passed.
---

## 3. Historical Sandbox Revalidation (2026-12-23, Step 00.3)

- **Verified Local Runtimes**: `PHP 8.2.36 (cli)`, `Node v18.20.4`, `npm 9.2.0`, `Python 3.11.2`, `bash`.
- **Verified Local Checks**: File inspection/editing, `php -l`, `bash -n`, `verify-openapi-sync.py` (`132 paths / 141 operations PASS`), `SHA256SUMS.txt` verification, and clean archive packaging.
- **Unavailable / Blocked in Current Offline Sandbox**:
  - `GitHub Remote Read/Write/Branch/PR`: `EXTERNAL_BLOCKED` (no `.git/` metadata bundled in uploaded archive; no GitHub credentials or live remote access mounted; public URL does not grant write access).
  - `Live PHPUnit / Larastan / Pint / Vitest / Vite Build`: `NOT RUN` in this sandbox (`backend/vendor` and `frontend/node_modules` are not bundled; requires GitHub Actions `Linux Core CI` + `Linux Release Pipeline` on exact candidate SHA).
  - `Live MariaDB / FreeRADIUS / Google Drive OAuth / VPS / MikroTik`: `UNAVAILABLE IN SANDBOX` (external qualification pending).
- **Step 00.3 Verdict**: `IMPLEMENTED_PENDING_EXTERNAL_QUALIFICATION` (least-privilege access policy, delegation boundaries, and blockers documented; live GitHub read/branch test blocked pending authorized remote environment).
