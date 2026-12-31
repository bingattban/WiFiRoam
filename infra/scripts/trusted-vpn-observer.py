#!/usr/bin/env python3
"""
Wi-Fi Roam — Least-Privilege Trusted Host VPN Observation Signer (Step 008)

Builds an HMAC-SHA256 authenticated observation payload for
`php artisan wifi-roam:ingest-trusted-device-return`.
Reads the shared HMAC secret from a 0600 file (never CLI args, never printed).
"""

from __future__ import annotations

import argparse
import hashlib
import hmac
import json
import os
import stat
import sys
from datetime import datetime, timezone
from pathlib import Path


def canonical_signing_string(payload: dict) -> str:
    sessions = sorted(str(s) for s in (payload.get("active_acct_session_ids") or []))
    sessions_hash = hashlib.sha256("\n".join(sessions).encode("utf-8")).hexdigest()
    return "|".join(
        [
            "v1",
            str(payload.get("source", "")),
            str(payload.get("router_id", "")),
            str(payload.get("nas_vpn_ip", "")),
            str(payload.get("peer_generation_sha256", "")),
            str(payload.get("monotonic_sequence", "")),
            str(payload.get("observed_at_utc", "")),
            str(payload.get("snapshot_at_utc", "")),
            "1" if payload.get("inventory_complete") is True else "0",
            sessions_hash,
        ]
    )


def sign_observation(payload: dict, secret: str) -> dict:
    out = dict(payload)
    out["source"] = "TRUSTED_HOST_VPN_COLLECTOR"
    msg = canonical_signing_string(out).encode("utf-8")
    out["hmac_sha256"] = hmac.new(secret.encode("utf-8"), msg, hashlib.sha256).hexdigest()
    return out


def main() -> int:
    parser = argparse.ArgumentParser(description="Sign a trusted host VPN/device-return observation")
    parser.add_argument("--secret-file", required=True, help="Path to 0600 HMAC secret file")
    parser.add_argument("--router-id", type=int, required=True)
    parser.add_argument("--nas-vpn-ip", required=True)
    parser.add_argument("--peer-generation-sha256", required=True)
    parser.add_argument("--monotonic-sequence", type=int, required=True)
    parser.add_argument("--inventory-complete", action="store_true")
    parser.add_argument("--session-id", action="append", default=[])
    args = parser.parse_args()

    try:
        fd = os.open(args.secret_file, os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0))
    except OSError:
        print("TRUSTED_OBSERVER_ERROR error=INVALID_SECRET_FILE", file=sys.stderr)
        return 1

    try:
        st = os.fstat(fd)
        if not stat.S_ISREG(st.st_mode) or st.st_uid != os.geteuid() or (stat.S_IMODE(st.st_mode) & 0o077) != 0:
            print("TRUSTED_OBSERVER_ERROR error=INVALID_SECRET_FILE", file=sys.stderr)
            return 1
        with os.fdopen(fd, "r", encoding="utf-8") as fh:
            fd = -1
            secret = fh.read().strip()
    finally:
        if fd >= 0:
            os.close(fd)

    if len(secret) < 32:
        print("TRUSTED_OBSERVER_ERROR error=WEAK_HMAC_SECRET", file=sys.stderr)
        return 1

    now_iso = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
    payload = {
        "source": "TRUSTED_HOST_VPN_COLLECTOR",
        "router_id": args.router_id,
        "nas_vpn_ip": args.nas_vpn_ip,
        "peer_generation_sha256": args.peer_generation_sha256.lower(),
        "monotonic_sequence": args.monotonic_sequence,
        "observed_at_utc": now_iso,
        "snapshot_at_utc": now_iso,
        "inventory_complete": bool(args.inventory_complete),
        "active_acct_session_ids": list(args.session_id),
    }
    signed = sign_observation(payload, secret)
    print(json.dumps(signed, separators=(",", ":")))
    return 0


if __name__ == "__main__":
    sys.exit(main())
