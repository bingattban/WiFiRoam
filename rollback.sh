#!/usr/bin/env bash
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
if [[ $# -eq 1 && ( "$1" == --help || "$1" == -h ) ]]; then
  echo 'Usage: rollback.sh --process-approved-queue --config PROTECTED_HOST_CONFIG'
  echo '       rollback.sh --recovery-status --config PROTECTED_HOST_CONFIG'
  echo 'The shared host executor processes authorized queued update OR compatible image rollback requests; this is not a direct rollback command.'
  echo 'Schema recovery is separate; see RECOVERY.md and restore.sh --help.'
  exit 0
fi
if [[ $# -eq 3 && "$2" == --config && -n "$3" ]]; then
  case "$1" in
    --process-approved-queue) exec python3 "${SCRIPT_DIR}/infra/scripts/host-updater.py" --config "$3" ;;
    --recovery-status) exec python3 "${SCRIPT_DIR}/infra/scripts/host-updater.py" --config "$3" --recovery-status ;;
  esac
fi
echo 'HOST_ROLLBACK_NOT_QUALIFIED: direct rollback refused; use the authorized host queue or read-only recovery status. See RECOVERY.md.' >&2
exit 78
