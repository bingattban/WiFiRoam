#!/usr/bin/env bash
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
if [[ $# -eq 1 && ( "$1" == --help || "$1" == -h ) ]]; then
  echo 'Usage: restore.sh --isolated-pitr SNAPSHOT ARCHIVE_DIR NEXT_ACTIVE MANIFEST EXPECTED_SHA256'
  echo 'Requires an explicitly authorized fresh isolated target and independently verified recovery evidence. See RECOVERY.md.'
  exit 0
fi
if [[ $# -ne 6 || "$1" != --isolated-pitr ]]; then
  echo 'RESTORE_REFUSED: direct snapshot overwrite is not supported; use --isolated-pitr. See RECOVERY.md.' >&2
  exit 78
fi
shift
exec bash "${SCRIPT_DIR}/infra/scripts/restore-mariadb-pitr.sh" "$@"
