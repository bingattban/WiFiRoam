#!/usr/bin/env bash
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

echo "==> Running Backend Quality Gates (Pint, PHPStan, PHPUnit)"
(
  cd "${REPO_ROOT}/backend"
  ./vendor/bin/pint --test
  ./vendor/bin/phpstan analyse --memory-limit=512M
  php artisan test
)

echo "==> Running Frontend Quality Gates (Prettier, ESLint, typecheck, vitest, build)"
(
  cd "${REPO_ROOT}/frontend"
  npm run format:check
  npm run lint
  npm run typecheck
  npm test
  npm run build
)

echo "==> Checking All Shell Scripts Syntax"
for script in \
  "${REPO_ROOT}"/*.sh \
  "${REPO_ROOT}"/infra/scripts/*.sh \
  "${REPO_ROOT}"/infra/freeradius/*.sh \
  "${REPO_ROOT}"/infra/network/*.sh \
  "${REPO_ROOT}"/infra/poc-radius-07-9/*.sh; do
  if [[ -f "${script}" ]]; then
    bash -n "${script}"
  fi
done

echo "==> Verifying Step 25.7 Secure Network Templates"
bash "${REPO_ROOT}/infra/network/verify-templates.sh"

echo "==> Verifying OpenAPI Contract Sync"
python3 "${REPO_ROOT}/infra/scripts/verify-openapi-sync.py"

echo "RELEASE_VERIFY_OK"
