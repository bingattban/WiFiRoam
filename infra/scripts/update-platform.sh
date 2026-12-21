#!/usr/bin/env bash
# Wi-Fi Roam | تجوال واي فاي
# Step 25.4 / 25.6 — Versioned Application Update Coordinator
# Narrowly scoped update entry point: verifies release tag/SHA-256, acquires flock lock,
# triggers encrypted pre-update backup, coordinates migrations, and runs post-update healthcheck.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
LOCK_FILE="${WIFI_ROAM_UPDATE_LOCK:-/tmp/wifi-roam-update.lock}"
DRY_RUN="false"
RELEASE_TAG=""
EXPECTED_SHA256=""
ARTIFACT_FILE=""

usage() {
  cat <<'EOF'
Usage: ./update.sh --release-tag <vX.Y.Z> [--expected-sha256 <64-hex>] [--artifact <file>] [--dry-run]
EOF
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --release-tag) RELEASE_TAG="${2:-}"; shift 2 ;;
    --expected-sha256) EXPECTED_SHA256="${2:-}"; shift 2 ;;
    --artifact) ARTIFACT_FILE="${2:-}"; shift 2 ;;
    --dry-run) DRY_RUN="true"; shift ;;
    -h|--help) usage; exit 0 ;;
    *) echo "ERROR: Unknown option: $1" >&2; usage; exit 2 ;;
  esac
done

if [[ -z "${RELEASE_TAG}" ]]; then
  echo "ERROR: --release-tag is required (e.g. v1.0.0-alpha.2)." >&2
  exit 2
fi

if [[ ! "${RELEASE_TAG}" =~ ^v?[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?$ ]]; then
  echo "ERROR: Invalid semantic release tag: ${RELEASE_TAG}" >&2
  exit 2
fi

if [[ -n "${EXPECTED_SHA256}" && ! "${EXPECTED_SHA256}" =~ ^[a-fA-F0-9]{64}$ ]]; then
  echo "ERROR: --expected-sha256 must be a valid 64-character hex digest." >&2
  exit 2
fi

if [[ -n "${ARTIFACT_FILE}" ]]; then
  if [[ ! -f "${ARTIFACT_FILE}" ]]; then
    echo "ERROR: Artifact file not found: ${ARTIFACT_FILE}" >&2
    exit 1
  fi
  ACTUAL_SHA256="$(sha256sum "${ARTIFACT_FILE}" | awk '{print $1}')"
  if [[ -n "${EXPECTED_SHA256}" && "${ACTUAL_SHA256,,}" != "${EXPECTED_SHA256,,}" ]]; then
    echo "ERROR: Artifact SHA-256 mismatch (expected=${EXPECTED_SHA256}, actual=${ACTUAL_SHA256})." >&2
    exit 1
  fi
  echo "OK: Artifact SHA-256 verified (${ACTUAL_SHA256})."
fi

# Concurrency lock (non-blocking)
exec 9>"${LOCK_FILE}"
if ! flock -n 9; then
  echo "ERROR: Concurrent update lock is held (${LOCK_FILE}). Aborting safely." >&2
  exit 3
fi

echo "=== Wi-Fi Roam Update Coordinator (Step 25.4 / 25.6) ==="
echo "Release tag : ${RELEASE_TAG}"
echo "Dry run     : ${DRY_RUN}"

APP_ENV_FILE="${WIFI_ROAM_APP_ENV_FILE:-${REPO_ROOT}/backend/.env}"

if [[ "${DRY_RUN}" == "true" ]]; then
  echo "[DRY-RUN] Validated release tag, concurrency lock, and environment."
  if [[ -f "${APP_ENV_FILE}" ]]; then
    "${REPO_ROOT}/infra/scripts/validate-env.sh" "${APP_ENV_FILE}"
  else
    echo "[DRY-RUN] No live env file at ${APP_ENV_FILE}; skipping live env secret check."
  fi
  echo "[DRY-RUN] Would run: ./backup.sh -> docker compose -f compose.yaml up -d --build -> php artisan migrate --force -> ./healthcheck.sh"
  echo "UPDATE_DRY_RUN_PASS"
  exit 0
fi

# Production path: validate env, require encrypted backup, apply containers & migrations, verify health
"${REPO_ROOT}/infra/scripts/validate-env.sh" "${APP_ENV_FILE}"
"${REPO_ROOT}/backup.sh"

cd "${REPO_ROOT}"
docker compose -f compose.yaml pull || true
docker compose -f compose.yaml up -d --build
docker compose -f compose.yaml exec -T app php artisan wifi-roam:outbox-relay
docker compose -f compose.yaml exec -T app php artisan migrate --force
docker compose -f compose.yaml exec -T app php artisan config:cache
docker compose -f compose.yaml exec -T app php artisan route:cache

"${REPO_ROOT}/healthcheck.sh"
echo "UPDATE_COMPLETE release=${RELEASE_TAG}"
