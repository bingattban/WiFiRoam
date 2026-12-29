#!/usr/bin/env python3
"""Authenticated snapshot-to-closed-binlog catalog; never connects to a database."""

import argparse
import contextlib
import gzip
import hashlib
import hmac
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile

BINLOG = re.compile(r"([A-Za-z0-9_.-]+bin)\.([0-9]{1,18})\Z")
CHECKPOINT = re.compile(
    rb"^-- CHANGE (?:MASTER TO MASTER_LOG_FILE|REPLICATION SOURCE TO SOURCE_LOG_FILE)"
    rb"\s*=\s*'([^']+)'\s*,\s*(?:MASTER_LOG_POS|SOURCE_LOG_POS)\s*=\s*([0-9]+);\s*$"
)
HEX = re.compile(r"[0-9a-f]{64}\Z")
FORMAT = "wifi-roam/recovery-binlog-chain/v1"


def require(condition, reason):
    if not condition:
        raise ValueError(reason)


def key_material():
    key_file = os.environ.get("BACKUP_ENCRYPTION_KEY_FILE", "")
    if key_file:
        raw = Path(key_file).read_bytes().rstrip(b"\r\n")
        pass_arg = ["-pass", f"file:{key_file}"]
    else:
        raw = os.environ.get("BACKUP_ENCRYPTION_PASSPHRASE", "").encode()
        pass_arg = ["-pass", "env:BACKUP_ENCRYPTION_PASSPHRASE"]
    require(bool(raw), "Backup key material is required")
    return (
        hashlib.sha256(b"wifi-roam:backup-hmac-v1\x00" + raw).digest(),
        hashlib.sha256(b"wifi-roam:recovery-chain-hmac-v1\x00" + raw).digest(),
        pass_arg,
    )


def regular(path):
    require(path.is_file() and not path.is_symlink(), "Required regular recovery file is missing")
    return path


def companion(path, suffix):
    return path.with_name(path.name + suffix)


def tag(path):
    with regular(path).open("rb") as handle:
        raw = handle.read(4097)
    require(len(raw) <= 4096, "Invalid recovery tag size")
    fields = raw.split()
    require(bool(fields), "Invalid recovery tag")
    digest = fields[0].decode("ascii")
    require(HEX.fullmatch(digest), "Invalid recovery tag")
    return digest


def fingerprint(path, key):
    sha = hashlib.sha256()
    mac = hmac.new(key, digestmod=hashlib.sha256)
    with regular(path).open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            sha.update(chunk)
            mac.update(chunk)
    return sha.hexdigest(), mac.hexdigest()


def archive_digest(path, archive_key):
    digest, mac = fingerprint(path, archive_key)
    require(hmac.compare_digest(digest, tag(companion(path, ".sha256"))), "Archive SHA-256 mismatch")
    require(hmac.compare_digest(mac, tag(companion(path, ".hmac"))), "Archive HMAC mismatch")
    return digest


@contextlib.contextmanager
def decrypted(path, pass_arg):
    process = subprocess.Popen(
        ["openssl", "enc", "-d", "-aes-256-cbc", "-pbkdf2", "-iter", "600000",
         *pass_arg, "-in", str(path)],
        stdout=subprocess.PIPE,
    )
    try:
        with gzip.GzipFile(fileobj=process.stdout) as stream:
            yield stream
        require(process.wait() == 0, "Archive decryption failed")
    finally:
        if process.poll() is None:
            process.kill()
        process.wait()
        process.stdout.close()


def coordinate(snapshot, pass_arg):
    matches = []
    with decrypted(snapshot, pass_arg) as stream:
        # Read the complete dump for gzip integrity, but bound memory even for a
        # very long INSERT statement. Only complete line starts can be metadata.
        beginning = True
        while part := stream.readline(65536):
            if beginning and part.startswith(b"-- CHANGE "):
                match = CHECKPOINT.fullmatch(part)
                if match:
                    matches.append((match[1].decode("ascii"), int(match[2])))
                    require(len(matches) == 1, "Ambiguous snapshot coordinates")
            beginning = part.endswith(b"\n")
    require(len(matches) == 1, "Missing authenticated snapshot coordinate")
    name, position = matches[0]
    require(BINLOG.fullmatch(name) and position >= 4, "Invalid snapshot coordinate")
    return name, position


def name_parts(name):
    match = BINLOG.fullmatch(name)
    require(match is not None and int(match[2]) > 0, "Invalid binlog identity")
    return match[1], int(match[2]), len(match[2])


def binlog_size(archive, pass_arg):
    with decrypted(archive, pass_arg) as stream:
        require(stream.read(4) == b"\xfebin", "Invalid MariaDB binlog header")
        size = 4
        for chunk in iter(lambda: stream.read(1024 * 1024), b""):
            size += len(chunk)
    require(size > 4, "Empty binary log")
    return size


def build(snapshot, directory, active, archive_key, pass_arg):
    snapshot_sha = archive_digest(snapshot, archive_key)
    first, position = coordinate(snapshot, pass_arg)
    prefix, start, width = name_parts(first)
    active_prefix, stop, _ = name_parts(active)
    require(prefix == active_prefix and start < stop, "Snapshot and closed range do not overlap")
    require(active == f"{prefix}.{stop:0{width}d}", "Ambiguous active sequence spelling")

    # Enumerate actual files first, avoiding an unbounded iteration over a
    # malicious or mistaken terminal sequence. Reject alternate spellings.
    found = []
    for archive in directory.glob("*.gz.enc"):
        name = archive.name.removesuffix(".gz.enc")
        match = BINLOG.fullmatch(name)
        if match and match[1] == prefix and start <= int(match[2]) < stop:
            found.append((int(match[2]), name, archive))
    found.sort()
    require(len(found) == stop - start, "Missing or duplicate snapshot-to-terminal segment")
    segments = []
    for offset, (sequence, name, archive) in enumerate(found):
        expected = start + offset
        require(sequence == expected and name == f"{prefix}.{expected:0{width}d}",
                "Gap or ambiguous binlog filename")
        digest = archive_digest(archive, archive_key)
        size = binlog_size(archive, pass_arg)
        if offset == 0:
            require(position <= size, "Snapshot position exceeds first closed binlog")
        segments.append({"name": name, "sha256": digest, "plaintext_bytes": size})
    return {
        "format": FORMAT,
        "snapshot": {"name": snapshot.name, "sha256": snapshot_sha,
                     "checkpoint": {"file": first, "position": position}},
        "next_active": active,
        "segments": segments,
    }


def encode(manifest):
    return (json.dumps(manifest, sort_keys=True, separators=(",", ":")) + "\n").encode()


def publish_immutable(path, payload):
    # Link a fully written temporary file without replacing a pre-existing
    # catalog. An interrupted pair can only be resumed with identical bytes.
    with tempfile.NamedTemporaryFile(dir=path.parent) as staged:
        staged.write(payload)
        staged.flush()
        os.fsync(staged.fileno())
        try:
            os.link(staged.name, path)
        except FileExistsError:
            require(regular(path).stat().st_size == len(payload) and path.read_bytes() == payload,
                    "Conflicting recovery manifest")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    modes = parser.add_subparsers(dest="mode", required=True)
    for mode in ("create", "verify"):
        command = modes.add_parser(mode)
        command.add_argument("snapshot", type=Path)
        command.add_argument("archive_dir", type=Path)
        command.add_argument("next_active")
        if mode == "verify":
            command.add_argument("manifest", type=Path)
            command.add_argument("expected_sha256", help="Digest from independently retained shipment evidence")
    args = parser.parse_args()
    archive_key, chain_key, pass_arg = key_material()
    require(args.archive_dir.is_dir(), "Missing binlog archive directory")
    require(args.snapshot.name.endswith(".sql.gz.enc"), "Expected encrypted SQL snapshot")
    name_parts(args.next_active)

    if args.mode == "verify":
        require(HEX.fullmatch(args.expected_sha256), "Expected manifest digest is required")
        digest, mac = fingerprint(args.manifest, chain_key)
        require(hmac.compare_digest(digest, args.expected_sha256), "Recovery manifest digest mismatch")
        require(hmac.compare_digest(mac, tag(companion(args.manifest, ".hmac"))),
                "Recovery manifest HMAC mismatch")
        expected = encode(build(args.snapshot, args.archive_dir, args.next_active, archive_key, pass_arg))
        require(hmac.compare_digest(digest, hashlib.sha256(expected).hexdigest()),
                "Recovery manifest does not match snapshot or log chain")
        print("BINLOG_RECOVERY_CHAIN_VERIFIED")
        return

    manifest = build(args.snapshot, args.archive_dir, args.next_active, archive_key, pass_arg)
    payload = encode(manifest)
    name = f"chain-{manifest['snapshot']['sha256']}-{args.next_active}.json"
    path = args.archive_dir / name
    publish_immutable(path, payload)
    mac = hmac.new(chain_key, payload, hashlib.sha256).hexdigest()
    publish_immutable(companion(path, ".hmac"), f"{mac}  {name}\n".encode())
    print(path)


if __name__ == "__main__":
    try:
        main()
    except (ValueError, OSError, EOFError, subprocess.SubprocessError) as error:
        print(f"ERROR: Recovery chain rejected: {error}", file=sys.stderr)
        sys.exit(1)
