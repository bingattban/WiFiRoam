# Contributing

Wi-Fi Roam is developed on the owner-approved [roadmap](ROADMAP.md), [specification](docs/reference/Wi-Fi-Roam-Technical-Specification-v2.0.txt) and [mandatory rules](docs/reference/Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.0.txt). Read the [agent guidance](AGENTS.md) and [status record](PROJECT_STATUS.md) before starting.

1. Confirm the owner-authorized roadmap step and prerequisites. Do not expand scope or implement another step without permission. Inspect [existing task issues](https://github.com/bingattban/WiFiRoam/issues) and PRs by canonical ID; use the [work organization guide](docs/DEVELOPMENT.md#github-work-organization--step-004) and [roadmap task template](.github/ISSUE_TEMPLATE/roadmap-task.md) if a separate task record is useful. Do not recreate existing tasks.
2. Inspect actual `main`, relevant code, documentation, tests and open PRs; record the verified base SHA. Reuse working functionality.
3. Use a dedicated feature/fix/documentation branch and coherent commits. Include only relevant changes. Never push routine development changes directly to main.
4. Open a PR with step/requirement IDs, summary, changes, dependencies, risks, limitations and applicable verification evidence. Link the existing task issue (if any) and predecessor evidence. Use only necessary tests; never weaken valid assertions or create fictitious tests. Docs-only changes receive focused document and repository checks.
5. From Phase 07, run Linux Core and Release paths concurrently. Ensure Release required checks pass before final artifacts when packing is available. Verify candidate SHA/base, compatibility, security and licensing, correct relevant failures, and merge only when authorized, permitted and all applicable required checks pass.
6. Verify the merged state, record actual evidence, close the associated task issue as completed only after acceptance (if applicable), and stop at the authorization boundary; the next step requires the owner to send it.

Do not commit secrets, production data, backups or unreviewed third-party code. Follow [security guidance](SECURITY.md); a final source license will be established during Phase 02. Do not promise a distribution license in advance.

App setup, test commands and precise dependency versions will be added by the authorized development environment and CI steps; nonexistent commands are intentionally not documented as runnable here.
