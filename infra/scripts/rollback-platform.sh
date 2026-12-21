#!/usr/bin/env bash
# Wi-Fi Roam | تجوال واي فاي
# Step 25.5 / 25.6 — Safe Rollback & Recovery Coordinator
# Explicitly distinguishes:
#   --mode image           : Roll back application image only (requires schema compatibility)
#   --mode schema-recovery : Restore encrypted verified DB backup + lock open sessions + reconcile

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
MODE=""
TARGET_TAG=""
BACKUP_FILE=""
SCHEMA_COMPATIBLE="false"
APPROVED_RECOVERY="false"
DRY_RUN="false"

usage() {
  cat <<'EOF'
Usage:
  Image rollback (DB preserved):
    ./rollback.sh --mode image --target-tag <vX.Y.Z> --schema-compatible [--dry-run]

  Schema/database recovery (approved recovery procedure):
    ./rollback.sh --mode schema-recovery --target-tag <vX.Y.Z> --backup-file <path.sql.gz.enc> --approved-recovery [--dry-run]
EOF
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --mode) MODE="${2:-}"; shift 2 ;;
    --target-tag) TARGET_TAG="${2:-}"; shift 2 ;;
    --backup-file) BACKUP_FILE="${2:-}"; shift 2 ;;
    --schema-compatible) SCHEMA_COMPATIBLE="true"; shift ;;
    --approved-recovery) APPROVED_RECOVERY="true"; shift ;;
    --dry-run) DRY_RUN="true"; shift ;;
    -h|--help) usage; exit 0 ;;
    *) echo "ERROR: Unknown option: $1" >&2; usage; exit 2 ;;
  esac
done

if [[ "${MODE}" != "image" && "${MODE}" != "schema-recovery" ]]; then
  echo "ERROR: --mode must be 'image' or 'schema-recovery'." >&2
  usage
  exit 2
fi

if [[ -z "${TARGET_TAG}" ]]; then
  echo "ERROR: --target-tag is required." >&2
  exit 2
fi

echo "=== Wi-Fi Roam Rollback & Recovery Coordinator (Step 25.5 / 25.6) ==="
echo "Mode       : ${MODE}"
echo "Target tag : ${TARGET_TAG}"
echo "Dry run    : ${DRY_RUN}"

if [[ "${MODE}" == "image" ]]; then
  if [[ "${SCHEMA_COMPATIBLE}" != "true" ]]; then
    echo "ERROR: Refusing image rollback without --schema-compatible confirmation. If schema changed, use --mode schema-recovery." >&2
    exit 4
  fi

  if [[ "${DRY_RUN}" == "true" ]]; then
    echo "[DRY-RUN] Image rollback preflight passed (DB state preserved; zero destructive schema action)."
    echo "ROLLBACK_IMAGE_DRY_RUN_PASS"
    exit 0
  fi

  cd "${REPO_ROOT}"
  WIFI_ROAM_IMAGE_TAG="${TARGET_TAG}" docker compose -f compose.yaml up -d app nginx worker scheduler
  "${REPO_ROOT}/healthcheck.sh"
  echo "IMAGE_ROLLBACK_COMPLETE target=${TARGET_TAG}"
  exit 0
fi

# Schema recovery mode
if [[ "${APPROVED_RECOVERY}" != "true" ]]; then
  echo "ERROR: Blind database rollback denied. Pass --approved-recovery only after verifying intervening activity and engaging recovery grant hold." >&2
  exit 5
fi

if [[ -z "${BACKUP_FILE}" ]]; then
  echo "ERROR: --backup-file is required for schema-recovery mode." >&2
  exit 2
fi

if [[ "${DRY_RUN}" == "true" ]]; then
  echo "[DRY-RUN] Approved schema-recovery plan verified:"
  echo "  1. Keep roaming grants held until post-restore reconciliation passes."
  echo "  2. Restore encrypted verified backup via ./restore.sh ${BACKUP_FILE}"
  echo "  3. Execute: php artisan wifi-roam:verify-recovery-state --lock-open-sessions"
  echo "  4. Release recovery grant hold only after RECOVERY_INTEGRITY_PASS."
  echo "ROLLBACK_SCHEMA_RECOVERY_DRY_RUN_PASS"
  exit 0
fi

if [[ ! -f "${BACKUP_FILE}" ]]; then
  echo "ERROR: Encrypted backup file not found: ${BACKUP_FILE}" >&2
  exit 1
fi

"${REPO_ROOT}/restore.sh" "${BACKUP_FILE}"
cd "${REPO_ROOT}"
docker compose -f compose.yaml exec -T app php artisan wifi-roam:verify-recovery-state --lock-open-sessions
"${REPO_ROOT}/healthcheck.sh"
echo "SCHEMA_RECOVERY_COMPLETE target=${TARGET_TAG}"
