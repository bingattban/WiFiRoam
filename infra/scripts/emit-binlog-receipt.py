#!/usr/bin/env python3
"""Emit a signed binlog receipt from a destination-verified recovery catalog.

Internal host-runner helper; the shipper calls this only after archive and
catalog readback verification. Does not perform or claim a restore.
"""
import argparse
import datetime
import hashlib
import hmac
import json
import os
from pathlib import Path
import re
import tempfile
import uuid


def require(condition, reason):
    if not condition:
        raise ValueError(reason)


def emit(manifest, expected_digest, output):
    raw = manifest.read_bytes()
    digest = hashlib.sha256(raw).hexdigest()
    require(hmac.compare_digest(expected_digest, digest), "Catalog checksum changed")

    key_file = os.environ.get("BACKUP_ENCRYPTION_KEY_FILE", "")
    key = (Path(key_file).read_bytes().rstrip(b"\r\n") if key_file else
           os.environ.get("BACKUP_ENCRYPTION_PASSPHRASE", "").encode("utf-8"))
    require(bool(key), "Missing backup key material")
    chain_key = hashlib.sha256(b"wifi-roam:recovery-chain-hmac-v1\x00" + key).digest()
    auth = manifest.with_name(manifest.name + ".hmac").read_text().split()
    require(len(auth) == 2 and auth[1] == manifest.name and
            hmac.compare_digest(auth[0], hmac.new(chain_key, raw, hashlib.sha256).hexdigest()),
            "Catalog authentication failed")

    catalog = json.loads(raw)
    require(catalog["format"] == "wifi-roam/recovery-binlog-chain/v1", "Invalid catalog schema")
    segments = catalog["segments"]
    require(isinstance(segments, list) and len(segments) > 0, "Empty catalog range")

    def sequence(segment):
        match = re.fullmatch(r"([A-Za-z0-9_.-]+bin)\.([0-9]{1,18})", segment["name"])
        require(match is not None, "Invalid binlog segment")
        return match[1], int(match[2])

    prefix, first = sequence(segments[0])
    for offset, segment in enumerate(segments):
        require(sequence(segment) == (prefix, first + offset), "Invalid catalog sequence")
    last = segments[-1]
    position = last["plaintext_bytes"]
    require(type(position) is int and position > 4, "Invalid catalog terminal position")
    host = os.environ.get("WR_HOST_ID", "")
    require(re.fullmatch(r"[A-Za-z0-9_.-]{1,190}", host) is not None, "Invalid host identity")

    payload = {
        "binlog_file": last["name"],
        "binlog_position": position,
        "destination_readback_verified": True,
        "first_sequence": first,
        "host_id": host,
        "last_sequence": first + len(segments) - 1,
        "manifest_sha256": digest,
        "receipt_uuid": str(uuid.uuid4()),
        "remote_sha256": digest,
        "schema_version": "wifi-roam.binlog-receipt.v1",
        "shipped_at_utc": datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "shipped_count": len(segments),
    }
    canonical = json.dumps(payload, sort_keys=True, separators=(",", ":")).encode("utf-8")
    receipt_key = hashlib.sha256(b"wifi-roam:binlog-host-receipt-v1\x00" + key).digest()
    payload["hmac_sha256"] = hmac.new(receipt_key, canonical, hashlib.sha256).hexdigest()

    # Unique private temporary file, fsync before atomic replacement; never
    # follow a pre-existing temporary symlink or publish a partially written receipt.
    temporary = None
    try:
        with tempfile.NamedTemporaryFile(mode="w", encoding="utf-8", dir=output.parent,
                                         prefix=".binlog-receipt-", delete=False) as handle:
            temporary = Path(handle.name)
            os.fchmod(handle.fileno(), 0o600)
            json.dump(payload, handle, indent=2, sort_keys=True)
            handle.write("\n")
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(temporary, output)
    finally:
        if temporary is not None:
            temporary.unlink(missing_ok=True)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("manifest", type=Path)
    parser.add_argument("expected_digest")
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    try:
        emit(args.manifest, args.expected_digest, args.output)
    except (ValueError, OSError, KeyError, TypeError) as exc:
        parser.exit(1, "BINLOG_HOST_RECEIPT_FAILED: unable to publish authenticated checkpoint\n")
