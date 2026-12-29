#!/usr/bin/env bash
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
if [[ "${1:-}" == --host-execute ]]; then
  [[ $# -eq 3 && "$2" == --config && -n "$3" ]] || {
    echo 'Usage: update.sh --host-execute --config PROTECTED_HOST_CONFIG' >&2
    exit 2
  }
  exec python3 "${SCRIPT_DIR}/infra/scripts/host-updater.py" --config "$3"
fi
# Preserve the existing signed artifact verification/staging interface.
exec bash "${SCRIPT_DIR}/infra/scripts/update-platform.sh" "$@"
