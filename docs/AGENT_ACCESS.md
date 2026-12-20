# Agent Access Mechanism & Delegation Boundaries (Step 00.3)

**Canonical Step:** `00.3` (Phase 00 — Repository Foundation, Part 01)  
**Target Repository:** `https://github.com/bingattban/WiFiRoam` (Owner: `bingattban`, Visibility: `public`, Technical Slug: `wifi-roam`)  
**Default Branch:** `main` (Baseline PR #1 merged @ `37766c1`)  
**Last Verified:** 2026-12-19 (UTC)

---

## 1. Configured Tools & Verified Capabilities

| Capability | Status | Scope / Verification Evidence |
| :--- | :--- | :--- |
| **Local Git & Workspace Execution** | `VERIFIED` | Full local branch, commit, diff, test, and packaging access inside isolated sandbox repository. |
| **Backend Runtime & Quality Gates** | `VERIFIED` | PHP `8.2.37`, Composer `2.5.5`, Laravel `12.77.0`, Pint, Larastan Level 5, PHPUnit `11.5.58`. |
| **Live Database & RADIUS Services** | `VERIFIED` | MariaDB `10.11.19` (`127.0.0.1:3307`) and FreeRADIUS `3.2.1` (`rlm_rest`, `radtest`, `radclient`). |
| **Frontend Runtime & Quality Gates** | `VERIFIED` | Node `18.20.4`, npm `9.2.0`, Vue `3.5`, TypeScript `5.7`, Vitest `2.1.9`, Vite `5.4.21`. |
| **GitHub Remote Read (Public URL)** | `VERIFIED (prior baseline)` | Public repository URL and PR #1 baseline recorded; public URL does **not** grant write access. |
| **GitHub Remote Write (`git push` / PR / Merge)** | `BLOCKED — NO CREDENTIALS` | No GitHub write token/App installation is mounted in the sandbox. Owner performs final single push from local archive (`docs/DEPLOYMENT_AND_PUSH_GUIDE.md`). |
| **GitHub Actions CI Execution** | `AWAITING PUSH` | Workflow defined in `.github/workflows/ci.yml`; will execute remotely once pushed to GitHub. |
| **Cloud VPS & Physical MikroTik Hardware** | `UNAVAILABLE IN SANDBOX` | Deferred to Group G (Phases 26–29). |

---

## 2. Least-Privilege & Security Policy

- **No Secrets in Chat:** Never request or paste GitHub PATs, SSH private keys, RADIUS secrets, or `.env` files in chat.
- **Preferred Future Remote Mechanism:** Scoped fine-grained GitHub token or GitHub App installed strictly on `bingattban/WiFiRoam` with least-privilege permissions (`Contents: Read & Write`, `Pull requests: Read & Write`, `Actions: Read`, no repository deletion/admin override).
- **Delegation Boundary:** The agent may only inspect, implement, test, and commit within the exact steps explicitly authorized by the project owner. Direct pushes to `main` are prohibited after bootstrap.
- **Honest Evidence Rule (Rule 02.4 / C44):** Unverified remote pushes, CI runs, or physical hardware tests must always be marked `AWAITING PUSH` or `BLOCKED`, never reported as passed.
