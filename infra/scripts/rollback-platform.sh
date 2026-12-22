#!/usr/bin/env bash
# Wi-Fi Roam — Step 25.4 safety boundary; actual rollback qualification belongs to Step 25.5.
# Never report a Compose restart as an image rollback or restore a snapshot without verified recovery.
set -Eeuo pipefail

if [[ $# -eq 1 && ( "$1" == "-h" || "$1" == "--help" ) ]]; then
  printf '%s\n' 'Host rollback is not qualified; no image or schema rollback is available.' \
    'See RECOVERY.md for the isolated recovery procedure and qualification boundary.'
  exit 0
fi

printf '%s\n' 'HOST_ROLLBACK_NOT_QUALIFIED: no image or schema rollback was applied.' >&2
exit 78
