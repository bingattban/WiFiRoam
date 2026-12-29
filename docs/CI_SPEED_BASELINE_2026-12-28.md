# CI/release performance baseline — 2026-12-28

Scope: workflow-only optimization, no application or test changes. Current merged main: `013d91d40ebdee7e23470f5e965b9f85acc3dabb`. Baseline successful PR #63 head: `c8a9240abddf22b1f3a09fa868d4efdd33631941`.

- Core: [52303843301](https://github.com/bingattban/WiFiRoam/actions/runs/52303843301)
- Release: [52303843169](https://github.com/bingattban/WiFiRoam/actions/runs/52303843169)
- Each workflow: PHPUnit **329 passed, 5,269 assertions**; Vitest **27 files, 104 tests passed**. Vitest does not report an assertion count in the baseline log.
- Timings below are approximate elapsed wall-clock seconds from GitHub log timestamps (first/last line for job, successive top-level step starts for commands, including overhead). Queue wait excluded. The release path is sequential from candidate verification to package; it is not the sum of parallel Core jobs.

## Linux Scripts, Network Templates & Secret Hygiene Check

Job [161757113828](https://github.com/bingattban/WiFiRoam/actions/runs/52303843301/job/161757113828): 60.1 s; success.

| Step start (log label) | Approx. seconds to next logged command |
|---|---:|
| `actions/checkout@v4` | 1.6 |
| `for f in *.sh infra/scripts/*.sh infra/freeradius/*.sh infra/network/*.sh infra/poc-radius-07-9/*.sh; do` | 0.1 |
| `python3 infra/tests/release-artifact-integrity.py` | 1.3 |
| `bash infra/tests/backup-mirror-integrity.sh` | 5.9 |
| `sudo apt-get update` | 44.6 |
| `bash infra/tests/production-env-integrity.sh` | 1.1 |
| `python3 infra/tests/radius-rest-json-contract.py` | 0.1 |
| `bash infra/network/verify-templates.sh` | 0.5 |
| `python3 infra/scripts/verify-vis-gates.py` | 0.0 |
| `gitleaks/gitleaks-action@v2` | 3.1 |
| `if git grep -nE 'BEGIN (RSA\|OPENSSH\|EC\|PGP) PRIVATE KEY\|ghp_[A-Za-z0-9]{20,}\|github_pat_[A-Za-z0-9_]{20,}' -- ':!docs/SECURITY_REVIEW_REPORT.md'; then` | 0.2 |
| `python3 infra/scripts/verify-openapi-sync.py` | 0.5 |

## Frontend Core (Vue 3 + TS + ESLint + Prettier + Vitest)

Job [161757114342](https://github.com/bingattban/WiFiRoam/actions/runs/52303843301/job/161757114342): 71.3 s; success.

| Step start (log label) | Approx. seconds to next logged command |
|---|---:|
| `actions/checkout@v4` | 1.4 |
| `actions/setup-node@v4` | 6.5 |
| `npm ci` | 4.7 |
| `node --check public/theme-init.js` | 0.0 |
| `npm run format:check` | 6.3 |
| `npm run lint` | 5.7 |
| `npm run typecheck` | 10.6 |
| `npm test` | 16.1 |
| `npm run build` | 16.2 |
| `npm audit --omit=dev --audit-level=high` | 0.4 |
| `npm audit --audit-level=high --json > "$RUNNER_TEMP/npm-audit-full.json"` | 0.5 |
| `actions/upload-artifact@v4` | 1.8 |

## Backend Core (PHP 8.2 + MariaDB 10.11.19)

Job [161757114376](https://github.com/bingattban/WiFiRoam/actions/runs/52303843301/job/161757114376): 194.6 s; success.

| Step start (log label) | Approx. seconds to next logged command |
|---|---:|
| `actions/checkout@v4` | 1.2 |
| `shivammathur/setup-php@v2` | 2.1 |
| `set -euo pipefail` | 20.0 |
| `composer install --no-interaction --prefer-dist` | 6.1 |
| `cp .env.example .env` | 0.2 |
| `./vendor/bin/pint --test` | 23.4 |
| `./vendor/bin/phpstan analyse --no-progress --memory-limit=512M` | 8.4 |
| `php artisan test` | 81.7 |
| `WR_RUN_DISPOSABLE_RESTORE_TEST=true bash infra/tests/backup-restore-mariadb.sh` | 30.6 |
| `composer audit --no-interaction` | 1.2 |

## Verify Candidate (Backend + Frontend + Infra Gates)

Job [161757113659](https://github.com/bingattban/WiFiRoam/actions/runs/52303843169/job/161757113659): 244.6 s; success.

| Step start (log label) | Approx. seconds to next logged command |
|---|---:|
| `actions/checkout@v4` | 2.6 |
| `shivammathur/setup-php@v2` | 2.4 |
| `actions/setup-node@v4` | 6.1 |
| `set -euo pipefail` | 33.0 |
| `composer install --no-interaction --prefer-dist` | 79.9 |
| `composer audit --no-interaction` | 0.6 |
| `WR_RUN_DISPOSABLE_RESTORE_TEST=true bash infra/tests/backup-restore-mariadb.sh` | 22.1 |
| `npm ci` | 39.6 |
| `npm audit --omit=dev --audit-level=high` | 0.3 |
| `npm audit --audit-level=high --json > "$RUNNER_TEMP/npm-audit-full.json"` | 0.3 |
| `actions/upload-artifact@v4` | 1.5 |
| `for f in *.sh infra/scripts/*.sh infra/freeradius/*.sh infra/network/*.sh infra/poc-radius-07-9/*.sh; do` | 34.6 |

## Build & Verify Linux Release Artifact (Gated by verify-candidate)

Job [161759532038](https://github.com/bingattban/WiFiRoam/actions/runs/52303843169/job/161759532038): 820.0 s; success.

| Step start (log label) | Approx. seconds to next logged command |
|---|---:|
| `actions/checkout@v4` | 1.5 |
| `cmp Dockerfile infra/docker/php/Dockerfile` | 114.3 |
| `docker build --pull -f infra/docker/nginx/Dockerfile -t wifi-roam-nginx:candidate .` | 30.8 |
| `aquasecurity/trivy-action@ed142fd0673e97e23eac54620cfb913e5ce36c25` | 0.0 |
| `aquasecurity/setup-trivy@3fb12ec12f41e471780db15c232d5dd185dcb514` | 0.0 |
| `echo "dir=$HOME/.local/bin/trivy-bin" >> $GITHUB_OUTPUT` | 0.0 |
| `actions/cache/restore@9255dc7a253b0ccc959486e2bca901246202afeb` | 1.8 |
| `echo /home/runner/.local/bin/trivy-bin >> $GITHUB_PATH` | 0.0 |
| `echo "date=$(date +'%Y-%m-%d')" >> $GITHUB_OUTPUT` | 0.0 |
| `actions/cache@27d5ce7f107fe9357f9df03efb73ab90386fccae` | 4.6 |
| `echo "$GITHUB_ACTION_PATH" >> $GITHUB_PATH` | 0.4 |
| `rm -f trivy_envs.txt` | 0.0 |
| `# Note: There is currently no way to distinguish between undefined variables and empty strings in GitHub Actions.` | 0.0 |
| `entrypoint.sh` | 12.0 |
| `rm -f trivy_envs.txt` | 0.0 |
| `aquasecurity/trivy-action@ed142fd0673e97e23eac54620cfb913e5ce36c25` | 0.0 |
| `aquasecurity/setup-trivy@3fb12ec12f41e471780db15c232d5dd185dcb514` | 0.0 |
| `echo "dir=$HOME/.local/bin/trivy-bin" >> $GITHUB_OUTPUT` | 0.0 |
| `actions/cache/restore@9255dc7a253b0ccc959486e2bca901246202afeb` | 1.7 |
| `echo /home/runner/.local/bin/trivy-bin >> $GITHUB_PATH` | 0.0 |
| `echo "date=$(date +'%Y-%m-%d')" >> $GITHUB_OUTPUT` | 0.0 |
| `actions/cache@27d5ce7f107fe9357f9df03efb73ab90386fccae` | 4.9 |
| `echo "$GITHUB_ACTION_PATH" >> $GITHUB_PATH` | 0.3 |
| `rm -f trivy_envs.txt` | 0.2 |
| `# Note: There is currently no way to distinguish between undefined variables and empty strings in GitHub Actions.` | 0.0 |
| `entrypoint.sh` | 4.0 |
| `rm -f trivy_envs.txt` | 0.0 |
| `bash infra/tests/production-compose-smoke.sh` | 62.9 |
| `bash infra/tests/production-installer-smoke.sh` | 121.7 |
| `actions/setup-node@v4` | 6.4 |
| `if grep -rnEi 'https?://(cdn\.\|unpkg\.com\|jsdelivr\.net\|cdnjs\.\|fonts\.googleapis\.com)' hotspot/; then` | 22.3 |
| `php_id="$(docker image inspect --format '{{.Id}}' wifi-roam-php:candidate 2>/dev/null \|\| true)"` | 0.1 |
| `python3 infra/tests/release-artifact-integrity.py --actual "wifi-roam-linux-${GITHUB_SHA::7}.tar.gz" --sha "$GITHUB_SHA"` | 0.8 |
| `bash infra/tests/host-updater-smoke.sh "wifi-roam-linux-${GITHUB_SHA::7}.tar.gz" "$GITHUB_SHA"` | 423.2 |
| `actions/upload-artifact@v4` | 2.9 |

## Candidate acceptance

Compare the new Core and Release logs against the counts above on the unchanged test sources. All five original named checks must succeed; any constituent failure, cancellation or skip must fail its aggregate check. Confirm the original full MariaDB 10.11.19 service and recovery checks remain mandatory. Confirm artifact verification, signing, clean/interrupted installation, Trivy, Gitleaks and updater/rollback continue to pass. Record actual cold and warm wall-clock timings before taking the next optimization step; do not claim a speedup just from this patch. No static baseline count is made permanent, since future application development legitimately adds tests.

Current batch: fan-out checks (all old check names preserved by fail-closed aggregate jobs), same-run checksum-verified frontend dist reuse, Composer download and exact-source PHPStan cache, superseded non-main run cancellation (main and tags use unique run IDs). Existing npm caching and Trivy action's own dated database cache already active. ParaTest and MariaDB durability tuning require separate evaluation against concurrency and backup/recovery semantics; do not weaken crash/recovery durability. Docker cache needs separate measurement with fresh OS security updates and full scans retained.

Sources: [GitHub workflow concurrency](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#concurrency), [GitHub artifacts](https://docs.github.com/en/actions/concepts/workflows-and-actions/workflow-artifacts), [PHPStan result cache](https://phpstan.org/user-guide/result-cache), [Docker Actions cache](https://docs.docker.com/build/cache/backends/gha/), [Laravel parallel testing](https://laravel.com/docs/12.x/testing#running-tests-in-parallel).

