# Agent Access Mechanism & Delegation Boundaries (Step 00.3)

**Canonical Step:** `00.3` (Phase 00 — Repository Foundation, Part 01)  
**Target Repository:** `https://github.com/bingattban/WiFiRoam` (Owner: `bingattban`, Visibility: `public`, Technical Slug: `wifi-roam`)  
**Default Branch:** `main` (Baseline PR #1 merged @ `37766c10fbe0fd025273cb3e9fcbc3089bb5c493`)  
**Last Verified:** 2026-12-20 (UTC)

---

## 1. Configured Tools & Verified Capabilities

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

## 3. Current Sandbox Revalidation (2026-12-23, Step 00.3)

- **Verified Local Runtimes**: `PHP 8.2.36 (cli)`, `Node v18.20.4`, `npm 9.2.0`, `Python 3.11.2`, `bash`.
- **Verified Local Checks**: File inspection/editing, `php -l`, `bash -n`, `verify-openapi-sync.py` (`132 paths / 141 operations PASS`), `SHA256SUMS.txt` verification, and clean archive packaging.
- **Unavailable / Blocked in Current Offline Sandbox**:
  - `GitHub Remote Read/Write/Branch/PR`: `EXTERNAL_BLOCKED` (no `.git/` metadata bundled in uploaded archive; no GitHub credentials or live remote access mounted; public URL does not grant write access).
  - `Live PHPUnit / Larastan / Pint / Vitest / Vite Build`: `NOT RUN` in this sandbox (`backend/vendor` and `frontend/node_modules` are not bundled; requires GitHub Actions `Linux Core CI` + `Linux Release Pipeline` on exact candidate SHA).
  - `Live MariaDB / FreeRADIUS / Google Drive OAuth / VPS / MikroTik`: `UNAVAILABLE IN SANDBOX` (external qualification pending).
- **Step 00.3 Verdict**: `IMPLEMENTED_PENDING_EXTERNAL_QUALIFICATION` (least-privilege access policy, delegation boundaries, and blockers documented; live GitHub read/branch test blocked pending authorized remote environment).
