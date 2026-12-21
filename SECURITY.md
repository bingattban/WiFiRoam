# Security Policy — Wi-Fi Roam | تجوال واي فاي

## 1. Public vs. Private Information Separation (Step 00.5 & Rule 21)

This repository (`https://github.com/bingattban/WiFiRoam`) is **public**.

### Allowed in this Repository
- Application source code, database migrations, and configuration templates (`.env.example`).
- Architecture, requirements, business rules, and operational documentation.
- Synthetic test fixtures and non-production sample configs with clearly marked dummy values.
- Installation, update, backup, and recovery scripts (without embedded secrets).

### Strictly Prohibited in this Repository
- Live `.env` files, API tokens, passwords, MFA secrets, or encryption keys.
- Google Drive OAuth 2.0 client secrets, authorization codes, access/refresh tokens, and backup recovery keys (`ADR-013`).
- Production RADIUS shared secrets (`clients.conf` with live secrets).
- WireGuard or IPsec/L2TP private keys and peer configurations for live routers.
- Live or commercially sold voucher codes and unredacted voucher batch exports.
- Real customer, partner, or agent personal/financial data.
- Production database dumps, MariaDB binary logs, or encrypted/unencrypted operational backups.

## 2. Secret Handling & Least Privilege

- All runtime secrets MUST be injected via protected environment variables, restricted host secret files (`chmod 600`), or GitHub Actions Secrets (scoped to minimal permissions).
- Backup recovery keys (`ADR-013`) must be stored independently by the project owner, separate from both the primary VPS and this GitHub repository.
- Never paste tokens, private keys, OAuth secrets, or passwords into issues, pull requests, commit messages, logs, or chat transcripts.
- If accidental secret exposure is detected:
  1. Immediately stop further propagation and notify the project owner.
  2. Revoke and rotate the exposed credential/key immediately.
  3. Do not assume deleting a file in a new commit removes Git history; coordinate any history rewrite only with explicit owner approval (Rule 29.2).

## 3. Reporting a Vulnerability

Do **not** open a public GitHub issue for security vulnerabilities. Report suspected vulnerabilities privately to the repository owner (`bingattban`) with:
- Affected component, version, or commit SHA.
- Reproduction steps and impact assessment (e.g., tenant isolation bypass, quota double-spend, credential exposure).
- Any suggested mitigation.

For detailed application security architecture (RBAC, tenant isolation, MFA, RADIUS/VPN hardening, audit logs), see [docs/SECURITY.md](docs/SECURITY.md).
