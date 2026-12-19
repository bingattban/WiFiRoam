# Security policy

## Development status

This is a documentation-stage public repository. No supported production release, device compatibility certification, cloud deployment or security audit is claimed. This policy will be refined at the approved security and operational phases.

## Reporting vulnerabilities

Do not publish credentials, exploit details, real customer or partner data, private network configuration or sensitive operational evidence in public issues, PRs or logs. Inform the repository owner privately, using GitHub's private vulnerability reporting if it is enabled for this repository. If that channel is unavailable, request an agreed private contact channel from the owner without exposing the sensitive details publicly. Do not assume private reporting or a response SLA is already configured.

A report should describe the affected revision, impact, safe reproduction in an isolated environment and redacted evidence. Do not probe systems, devices, customer accounts or production networks without explicit authorization.

## Development security baseline

Keep production and development separate. Use least-privilege access and synthetic data. Exclude credentials, private keys, RADIUS shared secrets, VPN private keys, local environment files and real production backups from Git; ignore rules alone are not a security guarantee. If a secret is exposed, stop affected work, inform the owner privately, and follow an authorized incident and credential-rotation procedure. Do not independently rotate production credentials.

Preserve the authoritative quota, accounting and financial invariants, tenant isolation, authenticated device and service integration, and safe failure/recovery behavior as defined in the [approved specification](docs/reference/Wi-Fi-Roam-Technical-Specification-v2.0.txt) and [mandatory rules](docs/reference/Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.0.txt). Verify applicable security controls at the designated implementation steps.

## Public/private information boundary — Step 00.5

This repository is public. Classify before committing, opening an issue/PR, attaching an artifact, or copying documentation. A real operational value never becomes public merely because a path is ignored or the repository is for development.

| Category | Handling |
| --- | --- |
| Public after review | Original source, approved reference/engineering documentation, schema definitions and migrations, dependency lockfiles, secret-free reviewed examples and genuinely synthetic test fixtures. Sanitized evidence only. |
| Private operational secrets | Account and database credentials, application encryption/signing keys, API/access/refresh tokens, RADIUS shared secrets per device, WireGuard/VPN private and pre-shared keys, recovery codes, populated environment files and private certificates. Store only in an owner-approved protected credential mechanism, never in public Git, examples, logs, issue/PR data or artifacts. |
| Private business and network data | Actual customers, partner identity/contact details, live voucher codes and balances, usage/session/accounting logs, settlements and payment records, production NAS/router addresses/configurations or topology, real exports, database dumps and backups. Restrict separately from public code; tests use invented independent records. Redact identifiers, secrets and sensitive topology from evidence. |
| Public examples | [Root environment template](.env.example) and [illustrative device secret-reference example](docs/security/secret-references.example.yml) contain no operational values. They are non-runnable documentation at this phase, not a finalized runtime contract. |

### Planned protected runtime injection

- Choose exact supported mechanisms in the authorized architecture/environment/security/deployment steps. The production application and services must obtain required credentials at runtime from owner-approved protected environment configuration, restricted secret files or another verified protected store; keep source, build context, container images, packaging and public release artifacts free of secret values. Do not use build arguments/cache layers or committed settings as secret storage.
- Generate each deployment's application encryption key and database/service credentials through the approved secure process. A missing/empty required secret must block the affected service or privileged operation, not enable an insecure default. Configuration examples stay empty; do not load them into production.
- Treat RADIUS shared secrets as per-authorized-device credentials. Store and resolve them via the approved protected device/service path; restrict any generated runtime configuration to authorized service identities. Keep VPN private/pre-shared keys within the corresponding authorized host/device and protected secret path; never publish raw values or real production peer configs. The illustrative reference sample is not the actual schema or integration design.
- Limit read access to only the process/operator/workflow needing each value; separate test from production. Use ephemeral/synthetic secrets for isolated tests; do not expose production secrets to untrusted PRs, test jobs, public logs or artifacts. When CI is authorized, use protected secret configuration only where required (no privileged secrets or write permissions for untrusted PR code).
- Keep operational databases, voucher exports and backups outside public Git; protect authorized independent backups and access to recovery material. Never place a real data dump or backup in test fixtures or release bundles. Log only necessary redacted diagnostic context; never echo environment or key material, or include full device/client details in public debugging output.
- The ignore patterns reserve private paths such as `secrets/`, `credentials/`, `private/`, `ops-local/`, `production-data/`, `customer-data/`, `voucher-exports/`, `data-exports/` and `backups/` at any depth. Live RADIUS client/VPN configurations belong in protected operational storage, not Git. Ignore rules are a convenience, not access control: they cannot protect previously tracked files, forced adds, copies, or logs. Review every staged change and its history.

### Secret-review and incident procedure

Inspect filenames and actual staged/PR content, including new files and changes; check available history when relevant. Use focused pattern/path checks now and the approved real secret-scanning checks when CI is established. A limited pattern review is not proof of no exposure or a full security audit. Do not print suspected credential values in reports, commit messages or issue comments.

If genuine exposure is suspected, immediately stop further disclosure and affected work, inform the owner privately using redacted location/revision evidence, and seek approved revocation/rotation, impact assessment and containment. Deleting a file in a new commit is not removal from previous history. No independent credential rotation, history rewrite or access change; obtain explicit authorization and verify remediation before resuming affected work. Never store secrets in ordinary chat.
