#!/usr/bin/env bash
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
if [[ $# -eq 1 && ( "$1" == --help || "$1" == -h ) ]]; then
  echo 'Usage: backup.sh (configuration via DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, BACKUP_ENCRYPTION_KEY_FILE and BACKUP_DIR; see docs/BACKUP_AND_RECOVERY.md)'
  exit 0
fi
[[ $# -eq 0 ]] || { echo 'BACKUP_REFUSED: unexpected arguments; use backup.sh --help.' >&2; exit 2; }
exec bash "${SCRIPT_DIR}/infra/scripts/backup-mariadb.sh"
