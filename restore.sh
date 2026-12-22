#!/usr/bin/env bash
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# The public snapshot entry point never overlays an existing database.
export WR_RESTORE_REQUIRE_NEW_DATABASE=true
exec "${SCRIPT_DIR}/infra/scripts/restore-mariadb.sh" "$@"
