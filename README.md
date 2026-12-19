# Wi-Fi Roam | تجوال واي فاي

Wi-Fi Roam is a planned centralized Wi-Fi roaming platform for unified Internet vouchers, usage accounting and financial settlement across participating independent MikroTik hotspot networks. Customer Internet traffic remains local to each network.

## Project navigation

- [Current progress and next step](PROJECT_STATUS.md)
- [Authorized roadmap and dependencies](ROADMAP.md)
- [GitHub tasks](https://github.com/bingattban/WiFiRoam/issues) · [Pull requests](https://github.com/bingattban/WiFiRoam/pulls) · [Actions](https://github.com/bingattban/WiFiRoam/actions)
- [Development workflow and repository layout](docs/DEVELOPMENT.md#github-work-organization--step-004)

Start with the status document on a phone; follow the current task and PR links for actual evidence. Actions is for the applicable checks when introduced in Phase 07.

## Repository identity

- English name: Wi-Fi Roam
- Arabic name: تجوال واي فاي
- Technical project slug: `wifi-roam`
- Owner: `bingattban`
- Public repository: https://github.com/bingattban/WiFiRoam
- Default branch: `main`
- Roadmap reference: Phase 00, Step 00.1; requirement A02.

The platform is not yet implemented or deployed. The source distribution license remains pending the approved Phase 02 review.

## Project overview

The approved platform provides shared voucher authorization, verified consumption accounting and partner settlement while preserving each network's independent local Internet access and existing local vouchers. Direct voucher use without a compulsory account and RouterOS v6/v7 support are requirements, not implemented capabilities. The approved architecture is a Linux-hosted Laravel/Vue, MariaDB and FreeRADIUS modular monolith. Exact dependency versions and device compatibility will be established at the designated roadmap steps.

## Governing references (approved revisions)

- [Technical specification v2.0](docs/reference/Wi-Fi-Roam-Technical-Specification-v2.0.txt) — A01–A46; corrected A13 and C-series alignment.
- [Master development roadmap v2.0](docs/reference/Wi-Fi-Roam-Master-Development-Roadmap-v2.0.txt) — B01–B35; 30 phases, 275 canonical steps and dependencies, aligned with the C-series.
- [Mandatory AI development rules v2.0](docs/reference/Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.0.txt) — 38 rules, four appendices, approved C-series decisions.

These are the owner-provided, aligned copies dated 2026-12-19. Do not substitute older similarly named revisions or change plans without owner approval. See [roadmap navigation](ROADMAP.md), [current project status](PROJECT_STATUS.md), [agent instructions](AGENTS.md), [contributing](CONTRIBUTING.md), [security](SECURITY.md) and [changelog](CHANGELOG.md).

Specialized engineering documents will be added under `docs/` as their roadmap steps are authorized. There are no application services, install packages, or software CI yet. Development is performed one explicitly authorized step at a time.
