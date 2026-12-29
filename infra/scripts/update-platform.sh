#!/usr/bin/env bash
# Step 25.4: artifact verification/staging only. Never run the former in-place migration path.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
exec python3 "$ROOT/infra/scripts/verify-release-artifact.py" "$@"
