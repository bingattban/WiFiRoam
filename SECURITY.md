# Security policy

## Development status

This is a documentation-stage public repository. No supported production release, device compatibility certification, cloud deployment or security audit is claimed. This policy will be refined at the approved security and operational phases.

## Reporting vulnerabilities

Do not publish credentials, exploit details, real customer or partner data, private network configuration or sensitive operational evidence in public issues, PRs or logs. Inform the repository owner privately, using GitHub's private vulnerability reporting if it is enabled for this repository. If that channel is unavailable, request an agreed private contact channel from the owner without exposing the sensitive details publicly. Do not assume private reporting or a response SLA is already configured.

A report should describe the affected revision, impact, safe reproduction in an isolated environment and redacted evidence. Do not probe systems, devices, customer accounts or production networks without explicit authorization.

## Development security baseline

Keep production and development separate. Use least-privilege access and synthetic data. Exclude credentials, private keys, RADIUS shared secrets, VPN private keys, local environment files and real production backups from Git; ignore rules alone are not a security guarantee. If a secret is exposed, stop affected work, inform the owner privately, and follow an authorized incident and credential-rotation procedure. Do not independently rotate production credentials.

Preserve the authoritative quota, accounting and financial invariants, tenant isolation, authenticated device and service integration, and safe failure/recovery behavior as defined in the [approved specification](docs/reference/Wi-Fi-Roam-Technical-Specification-v2.0.txt) and [mandatory rules](docs/reference/Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.0.txt). Verify applicable security controls at the designated implementation steps.
