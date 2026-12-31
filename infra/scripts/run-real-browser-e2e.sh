#!/usr/bin/env bash
set -euo pipefail

# Step 023 — Disposable Real-Stack Browser + Laravel + MariaDB 10.11.19 E2E Orchestrator
# Never fabricates mocked passes; fails closed when E2E_BASE_URL or frontend/node_modules is missing.

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
BASE_URL="${E2E_BASE_URL:-}"
ARTIFACTS_DIR="${E2E_ARTIFACTS_DIR:-${ROOT_DIR}/artifacts/e2e-real}"

if [[ -z "${BASE_URL}" ]]; then
  echo "BLOCKED: E2E_BASE_URL is not set. Point E2E_BASE_URL at a disposable Nginx+Laravel+MariaDB 10.11.19 instance." >&2
  exit 2
fi

if [[ ! -d "${ROOT_DIR}/frontend/node_modules/playwright-core" ]]; then
  echo "BLOCKED: frontend/node_modules/playwright-core is not installed. Run 'npm ci' inside frontend/ first." >&2
  exit 2
fi

mkdir -p "${ARTIFACTS_DIR}"

echo "[E2E-REAL] Waiting deterministically for ${BASE_URL}/api/v1/health/ready ..."
ready=0
for _ in $(seq 1 60); do
  if curl -fsS -H "Accept: application/json" "${BASE_URL%/}/api/v1/health/ready" >/dev/null 2>&1; then
    ready=1
    break
  fi
  sleep 1
done

if [[ "${ready}" -ne 1 ]]; then
  echo "FAIL: Live stack did not become healthy at ${BASE_URL%/}/api/v1/health/ready within 60s." >&2
  exit 1
fi

echo "[E2E-REAL] Running Playwright-core real-stack acceptance suite ..."
cd "${ROOT_DIR}/frontend"
E2E_BASE_URL="${BASE_URL}" \
E2E_ARTIFACTS_DIR="${ARTIFACTS_DIR}" \
npm run test:e2e:real
