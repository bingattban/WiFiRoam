#!/usr/bin/env python3
"""Step 25.4: owner-key-bound release verification and isolated staging; never deploys."""
import argparse
import fcntl
import hashlib
import json
import os
import re
import shutil
import stat
import subprocess
import sys
import tarfile
import tempfile
from pathlib import Path, PurePosixPath

REPO = "https://github.com/bingattban/WiFiRoam"
MAX_ARCHIVE = 256 * 1024 * 1024
MAX_EXPANDED = 512 * 1024 * 1024
MAX_FILES = 40000
MAX_FILE = 128 * 1024 * 1024
TAG = re.compile(r"v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?")
ROOT_DIRS = {"backend", "frontend", "infra", "hotspot", "docs"}
ROOT_FILES = {
    "Dockerfile", ".dockerignore", "compose.yaml", "docker-compose.yml", "docker-compose.prod.yml",
    ".env.example", "install.sh", "update.sh", "backup.sh", "restore.sh", "rollback.sh", "healthcheck.sh",
    "README.md", "INSTALL.md", "DEPLOYMENT.md", "UPGRADE.md", "RECOVERY.md", "DEVELOPMENT.md",
    "CHANGELOG.md", "PROJECT_STATUS.md", "SECURITY.md", "LICENSE", "NOTICE", "hotspot-templates.sha256",
}
REQUIRED = {
    "Dockerfile", ".dockerignore", "compose.yaml", "docker-compose.prod.yml", ".env.example", "install.sh",
    "update.sh", "backup.sh", "restore.sh", "rollback.sh", "healthcheck.sh", "backend/composer.json",
    "backend/composer.lock", "backend/artisan", "frontend/package.json", "frontend/package-lock.json",
    "frontend/src/main.ts", "frontend/dist/index.html", "infra/docker/php/Dockerfile",
    "infra/docker/nginx/Dockerfile", "hotspot-templates.sha256", "INSTALL.md", "UPGRADE.md", "LICENSE",
    "DEPLOYMENT.md", "RECOVERY.md", "NOTICE",
    "infra/scripts/install-ubuntu.sh", "infra/scripts/validate-env.sh",
    "infra/scripts/healthcheck.sh", "infra/scripts/host-updater.py",
    "infra/scripts/backup-mariadb.sh", "infra/scripts/backup-recovery-bundle.sh",
    "infra/scripts/restore-mariadb.sh", "infra/scripts/restore-mariadb-pitr.sh",
    "infra/scripts/lib-backup-crypto.sh", "infra/scripts/recovery-binlog-chain.py",
    "infra/scripts/verify-backup.sh", "infra/scripts/ship-mariadb-binlogs.sh",
    "infra/freeradius/prod/clients.conf", "infra/freeradius/prod/mods-enabled/rest",
    "infra/freeradius/prod/sites-enabled/wifi-roam",
}

REQUIRED_EXECUTABLE = {
    "install.sh", "update.sh", "backup.sh", "restore.sh", "rollback.sh", "healthcheck.sh",
    "infra/scripts/install-ubuntu.sh", "infra/scripts/healthcheck.sh",
}


class Rejected(Exception):
    pass


def must(condition, code):
    if not condition:
        raise Rejected(code)


def copy_limited(source, target, limit, trusted_key=False):
    # Inspect the opened descriptor, never verify one path then reopen untrusted bytes.
    fd = os.open(source, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, "rb") as stream:
        info = os.fstat(stream.fileno())
        must(stat.S_ISREG(info.st_mode) and 0 < info.st_size <= limit, "INPUT_NOT_BOUNDED_REGULAR_FILE")
        if trusted_key:
            must(info.st_uid == os.geteuid() and not info.st_mode & 0o022, "TRUST_KEY_PERMISSIONS")
        digest = hashlib.sha256()
        size = 0
        with target.open("xb") as out:
            while chunk := stream.read(1024 * 1024):
                size += len(chunk)
                must(size <= limit, "INPUT_TOO_LARGE")
                digest.update(chunk)
                out.write(chunk)
        must(size == info.st_size, "INPUT_CHANGED")
        return size, digest.hexdigest()


def no_duplicate_keys(pairs):
    out = {}
    for key, value in pairs:
        must(key not in out, "DUPLICATE_MANIFEST_KEY")
        out[key] = value
    return out


def read_manifest(file, signature, key, tag, sha):
    result = subprocess.run(
        ["openssl", "dgst", "-sha256", "-verify", str(key), "-signature", str(signature), str(file)],
        capture_output=True, timeout=15, check=False,
    )
    must(result.returncode == 0, "MANIFEST_SIGNATURE_INVALID")
    manifest = json.loads(file.read_text(encoding="utf-8"), object_pairs_hook=no_duplicate_keys)
    must(isinstance(manifest, dict) and set(manifest) == {
        "schema", "repository", "version", "release_tag", "source_sha", "artifact_sha256", "artifact_size"
    }, "MANIFEST_SCHEMA_INVALID")
    must(type(manifest["schema"]) is int and manifest["schema"] == 1, "MANIFEST_SCHEMA_INVALID")
    must(manifest["repository"] == REPO, "UNTRUSTED_REPOSITORY")
    must(manifest["release_tag"] == tag and manifest["version"] == tag[1:], "RELEASE_TAG_MISMATCH")
    must(manifest["source_sha"] == sha, "SOURCE_SHA_MISMATCH")
    must(isinstance(manifest["artifact_sha256"], str) and re.fullmatch("[a-f0-9]{64}", manifest["artifact_sha256"]), "ARTIFACT_DIGEST_INVALID")
    must(type(manifest["artifact_size"]) is int and 0 < manifest["artifact_size"] <= MAX_ARCHIVE, "ARTIFACT_SIZE_INVALID")
    return manifest


def safe_member(name):
    # Tar directories may have a single trailing slash, but no normalized aliases.
    name = name.removesuffix("/")
    must(0 < len(name.encode("utf-8")) <= 512 and not any(ord(c) < 32 or ord(c) == 127 for c in name), "ARCHIVE_PATH_INVALID")
    must(not name.startswith("/") and "\\" not in name, "ARCHIVE_PATH_INVALID")
    parts = name.split("/")
    must(all(part not in {"", ".", ".."} for part in parts), "ARCHIVE_PATH_INVALID")
    must(parts[0] in ROOT_DIRS or (len(parts) == 1 and parts[0] in ROOT_FILES), "ARCHIVE_OUTSIDE_RELEASE_LAYOUT")
    for part in parts:
        lower = part.lower()
        must(lower not in {".git", "vendor", "node_modules", "__pycache__"} and
             not (lower.startswith(".env") and lower != ".env.example") and
             not lower.endswith((".key", ".pem", ".enc", ".p12")), "ARCHIVE_FORBIDDEN_CONTENT")
    runtime_paths = ("backend/storage/app/backups", "backend/storage/app/private",
                     "backend/storage/app/freeradius", "backend/storage/app/branding/overrides")
    must(not any(name == path or name.startswith(path + "/") for path in runtime_paths),
         "ARCHIVE_FORBIDDEN_CONTENT")
    return PurePosixPath(name)


def extract_release(archive, destination):
    seen = set()
    files = set()
    total = 0
    with tarfile.open(archive, mode="r|gz") as package:
        for count, member in enumerate(package, start=1):
            must(count <= MAX_FILES, "ARCHIVE_TOO_MANY_MEMBERS")
            name = safe_member(member.name)
            must(name not in seen, "ARCHIVE_DUPLICATE_MEMBER")
            seen.add(name)
            must(member.type in (tarfile.REGTYPE, tarfile.AREGTYPE, tarfile.DIRTYPE) and not member.issparse(), "ARCHIVE_UNSAFE_MEMBER_TYPE")
            must(0 <= member.size <= MAX_FILE, "ARCHIVE_MEMBER_TOO_LARGE")
            if str(name) in REQUIRED and not member.isdir():
                must(member.size > 0, "ARCHIVE_REQUIRED_FILE_EMPTY")
            if str(name) in REQUIRED_EXECUTABLE:
                must(member.isreg() and member.mode & stat.S_IXUSR, "ARCHIVE_ENTRYPOINT_NOT_EXECUTABLE")
            total += member.size
            must(total <= MAX_EXPANDED, "ARCHIVE_EXPANSION_LIMIT")
            output = destination.joinpath(*name.parts)
            if member.isdir():
                output.mkdir(parents=True, exist_ok=True)
                continue
            must(len(name.parts) > 1 or name.name in ROOT_FILES, "ARCHIVE_ROOT_FILE_INVALID")
            output.parent.mkdir(parents=True, exist_ok=True)
            data = package.extractfile(member)
            must(data is not None, "ARCHIVE_MEMBER_UNREADABLE")
            with data, output.open("xb") as target:
                shutil.copyfileobj(data, target, 1024 * 1024)
            must(output.stat().st_size == member.size, "ARCHIVE_MEMBER_TRUNCATED")
            # Preserve only owner executable bit needed for entry points; ignore uid, gid and special modes.
            output.chmod(0o700 if member.mode & stat.S_IXUSR else 0o600)
            files.add(str(name))
    must(REQUIRED <= files, "ARCHIVE_REQUIRED_FILES_MISSING")
    must((destination / "compose.yaml").read_bytes() == (destination / "docker-compose.prod.yml").read_bytes(), "COMPOSE_DEFINITIONS_DIFFER")
    must((destination / "Dockerfile").read_bytes() == (destination / "infra/docker/php/Dockerfile").read_bytes(), "DOCKERFILE_DEFINITIONS_DIFFER")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--release-tag", required=True)
    parser.add_argument("--source-sha", required=True)
    parser.add_argument("--artifact", type=Path, required=True)
    parser.add_argument("--manifest", type=Path, required=True)
    parser.add_argument("--signature", type=Path, required=True)
    parser.add_argument("--trust-key", type=Path, required=True)
    parser.add_argument("--stage-dir", type=Path, required=True)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--dry-run", "--verify-only", action="store_true")
    mode.add_argument("--stage", action="store_true")
    args = parser.parse_args()
    os.umask(0o077)
    must(len(args.release_tag) <= 64 and TAG.fullmatch(args.release_tag), "INVALID_RELEASE_TAG")
    must(re.fullmatch("[a-f0-9]{40}", args.source_sha), "INVALID_SOURCE_SHA")
    root = args.stage_dir
    info = root.lstat()
    must(stat.S_ISDIR(info.st_mode) and info.st_uid == os.geteuid() and stat.S_IMODE(info.st_mode) == 0o700, "STAGE_DIR_NOT_PRIVATE")
    # Lock covers verification and final publication; no untrusted files are executed.
    lock_fd = os.open(root / ".verify.lock", os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
    with os.fdopen(lock_fd, "r+") as lock:
        must(stat.S_ISREG(os.fstat(lock.fileno()).st_mode), "INVALID_LOCK")
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise Rejected("CONCURRENT_RELEASE_STAGE") from None
        with tempfile.TemporaryDirectory(prefix=".verify-", dir=root) as work:
            tmp = Path(work)
            copy_limited(args.manifest, tmp / "manifest.json", 65536)
            copy_limited(args.signature, tmp / "manifest.sig", 8192)
            copy_limited(args.trust_key, tmp / "trust.pub", 65536, trusted_key=True)
            manifest = read_manifest(tmp / "manifest.json", tmp / "manifest.sig", tmp / "trust.pub", args.release_tag, args.source_sha)
            size, digest = copy_limited(args.artifact, tmp / "release.tar.gz", MAX_ARCHIVE)
            must(size == manifest["artifact_size"] and digest == manifest["artifact_sha256"], "ARTIFACT_BYTES_MISMATCH")
            payload = tmp / "payload"
            payload.mkdir()
            extract_release(tmp / "release.tar.gz", payload)
            if args.stage:
                final = root / (args.release_tag + "-" + args.source_sha)
                must(not final.exists() and not final.is_symlink(), "STAGE_ALREADY_EXISTS")
                # The signed manifest and exact archive bytes remain together with the extracted payload.
                (tmp / "trust.pub").unlink()
                os.rename(tmp, final)
                print("UPDATE_ARTIFACT_STAGED_NOT_APPLIED")
            else:
                print("UPDATE_ARTIFACT_VERIFIED_ONLY")


if __name__ == "__main__":
    try:
        main()
    except Rejected as exc:
        print("UPDATE_ARTIFACT_REJECTED: " + str(exc), file=sys.stderr)
        sys.exit(1)
    except (OSError, ValueError, tarfile.TarError, subprocess.SubprocessError, UnicodeError):
        # Do not log terminal controls, arbitrary archive names, paths, or secret data.
        print("UPDATE_ARTIFACT_REJECTED: INVALID_OR_UNREADABLE_INPUT", file=sys.stderr)
        sys.exit(1)
