# Wi-Fi Roam — Development Roadmap Index

The authoritative execution plan is [docs/governance/Wi-Fi-Roam-Master-Development-Roadmap-v2.3.txt](docs/governance/Wi-Fi-Roam-Master-Development-Roadmap-v2.3.txt) (30 phases, 00–29; 275 steps; owner decisions B01–B35). This file serves as a concise mobile-friendly index without duplicating or altering the governing roadmap text.

## Phase Groups & Planned Milestones

| Group | Phases | Focus | Target Milestone |
| :--- | :--- | :--- | :--- |
| **A** | `00`–`05` | Repository Foundation, Requirements, Open-Source Analysis, Business Rules, Architecture, Database Design | `v0.0.1` |
| **B** | `06`–`09` | Development Environment, CI & Early RADIUS Proof, Core Foundation, Identity & Security | `v0.1.0` |
| **C** | `10`–`15` | Partners/Networks, Users/Packages/Vouchers, Quota Engine, Roaming/Sessions, Accounting, FreeRADIUS & MikroTik | `v0.2.0` – `v0.4.0` |
| **D** | `16`–`19` | Financial Ledger, Billing Engine, Sales/Agents/Rewards, Settlement & Immutable Archives | `v0.5.0` – `v0.6.0` |
| **E** | `20`–`22` | Design System, Dashboards & Portals, Notifications/Reports/Printing | `v0.7.0` |
| **F** | `23`–`25` | Security/Quality/Integration Review, Monitoring/Backup/Recovery, Installer/Updater/Packaging | `v0.8.0` – `v1.0.0-alpha` |
| **G** | `26`–`29` | Cloud Infrastructure, Deployment & Device Integration, Field Testing & Pilot, Production Release | `v1.0.0-beta` → `v1.0.0` |

## Key Non-Numeric Dependency Rules (Appendix D)

- **Phase 06**: Execute `06.4` (pin compatible versions/lockfiles) before `06.1`, `06.2`, and `06.3`.
- **Phase 12**: Execute `12.5` (MariaDB/InnoDB transaction & row-level locking) before `12.2`, `12.3`, and `12.4`.
- **Phase 16 → 17**: Complete `16.9` (funded sale/issue ledger posting) and `14.9` (cumulative accounting) before `17.1`.

For live progress, verified SHAs, and blockers, see [PROJECT_STATUS.md](PROJECT_STATUS.md).
