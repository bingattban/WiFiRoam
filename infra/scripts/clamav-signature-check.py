#!/usr/bin/env python3
"""
Wi-Fi Roam — ClamAV Signature Freshness & Non-Root Readability Verifier (Step 016).

- Mirrors RechargeEvidenceService::assertFreshScannerDatabase() exact UTC build-date policy (<= 7 days, <= +300s skew).
- Emits structured JSON status for monitoring/alerting:
    exit 0  -> HEALTHY (fresh signatures within warn threshold, non-root readable)
    exit 10 -> WARN_AGE (valid & within 7-day fail-closed cutoff, but older than warn threshold)
    exit 2  -> FAIL_STALE / FAIL_INVALID_OUTPUT / FAIL_MISSING (fail-closed cutoff exceeded or unverifiable)
    exit 3  -> FAIL_PERMISSIONS (signature directory/files unreadable by non-root scanner or unsafe symlink/mode)
- Read-only: never modifies signature files, never reads app .env, DB, or customer evidence.
"""

from __future__ import annotations

import argparse
import datetime
import json
import os
import re
import stat
import subprocess
import sys
from pathlib import Path
from typing import Any

VERSION_PATTERN = re.compile(r"^ClamAV [^/\r\n]+/([1-9][0-9]*)/([^\r\n]+)$")
SIGNATURE_EXTENSIONS = (".cvd", ".cld", ".cud")
FUTURE_SKEW_SECONDS = 300


def parse_clamscan_version(output: str) -> tuple[int, datetime.datetime]:
    text = output.strip()
    match = VERSION_PATTERN.fullmatch(text)
    if not match:
        raise ValueError("No verifiable ClamAV signature version/build date in output.")

    db_version = int(match.group(1))
    stamp = re.sub(r" +", " ", match.group(2).strip())
    try:
        parsed = datetime.datetime.strptime(stamp, "%a %b %d %H:%M:%S %Y").replace(
            tzinfo=datetime.timezone.utc
        )
    except ValueError as exc:
        raise ValueError(f"Unparseable ClamAV signature UTC timestamp: {stamp!r}") from exc

    # Verify round-trip formatting without leading-zero day mismatch
    expected = f"{parsed.strftime('%a %b')} {parsed.day} {parsed.strftime('%H:%M:%S %Y')}"
    if expected != stamp:
        raise ValueError(f"Non-canonical ClamAV signature timestamp: {stamp!r}")

    return db_version, parsed


def check_signature_directory(sig_dir: Path) -> tuple[bool, list[str], int]:
    errors: list[str] = []
    if sig_dir.is_symlink():
        return False, [f"Signature directory must not be a symlink: {sig_dir}"], 0
    if not sig_dir.exists() or not sig_dir.is_dir():
        return False, [f"Signature directory does not exist: {sig_dir}"], 0

    dir_lstat = sig_dir.lstat()
    if stat.S_ISLNK(dir_lstat.st_mode):
        return False, [f"Signature directory must not be a symlink: {sig_dir}"], 0
    dir_mode = stat.S_IMODE(dir_lstat.st_mode)
    if (dir_mode & 0o005) != 0o005:
        errors.append(f"Signature directory {sig_dir} mode {oct(dir_mode)} is not traversable/readable by non-root scanner (need o+rx).")
    if (dir_mode & 0o002) != 0:
        errors.append(f"Signature directory {sig_dir} mode {oct(dir_mode)} must not be world-writable.")

    sig_files = 0
    root_resolved = sig_dir.resolve()
    for entry in sorted(sig_dir.iterdir()):
        if entry.is_symlink():
            errors.append(f"Symlink prohibited inside signature directory: {entry.name}")
            continue
        if not entry.is_file():
            continue
        if entry.suffix.lower() not in SIGNATURE_EXTENSIONS:
            continue
        try:
            entry.resolve().relative_to(root_resolved)
        except ValueError:
            errors.append(f"Signature file escapes directory: {entry.name}")
            continue

        file_stat = entry.lstat()
        if stat.S_ISLNK(file_stat.st_mode) or not stat.S_ISREG(file_stat.st_mode):
            errors.append(f"Symlink or non-regular file prohibited inside signature directory: {entry.name}")
            continue
        file_mode = stat.S_IMODE(file_stat.st_mode)
        if (file_mode & 0o004) != 0o004:
            errors.append(f"Signature file {entry.name} mode {oct(file_mode)} is not readable by non-root scanner (need o+r).")
        if (file_mode & 0o002) != 0:
            errors.append(f"Signature file {entry.name} mode {oct(file_mode)} must not be world-writable.")
        if file_stat.st_size <= 0:
            errors.append(f"Signature file {entry.name} is empty.")
        sig_files += 1

    if sig_files == 0:
        errors.append(f"No ClamAV signature database files ({', '.join(SIGNATURE_EXTENSIONS)}) found in {sig_dir}.")

    return len(errors) == 0, errors, sig_files


def evaluate_signatures(
    version_output: str,
    sig_dir: Path | None,
    *,
    now_utc: datetime.datetime | None = None,
    warn_age_days: float = 5.0,
    max_age_days: float = 7.0,
) -> tuple[int, dict[str, Any]]:
    now = now_utc or datetime.datetime.now(datetime.timezone.utc)
    result: dict[str, Any] = {
        "checked_at_utc": now.strftime("%Y-%m-%dT%H:%M:%SZ"),
        "warn_age_days": warn_age_days,
        "max_age_days": max_age_days,
        "signature_dir": str(sig_dir) if sig_dir is not None else None,
    }

    if sig_dir is not None:
        ok_perms, perm_errors, file_count = check_signature_directory(sig_dir)
        result["signature_files_count"] = file_count
        if not ok_perms:
            result["status"] = "FAIL_PERMISSIONS"
            result["errors"] = perm_errors
            return 3, result

    try:
        db_version, build_utc = parse_clamscan_version(version_output)
    except ValueError as exc:
        result["status"] = "FAIL_INVALID_OUTPUT"
        result["errors"] = [str(exc)]
        return 2, result

    age_seconds = (now - build_utc).total_seconds()
    age_days = round(age_seconds / 86400.0, 3)
    result["db_version"] = db_version
    result["signature_build_utc"] = build_utc.strftime("%Y-%m-%dT%H:%M:%SZ")
    result["age_days"] = age_days

    if age_seconds < -FUTURE_SKEW_SECONDS:
        result["status"] = "FAIL_STALE"
        result["errors"] = ["Signature build timestamp is in the future beyond 300s clock skew."]
        return 2, result

    if age_seconds > max_age_days * 86400.0:
        result["status"] = "FAIL_STALE"
        result["errors"] = [f"Signature age ({age_days} days) exceeds fail-closed maximum ({max_age_days} days)."]
        return 2, result

    if age_seconds > warn_age_days * 86400.0:
        result["status"] = "WARN_AGE"
        result["warnings"] = [f"Signature age ({age_days} days) exceeds warning threshold ({warn_age_days} days)."]
        return 10, result

    result["status"] = "HEALTHY"
    return 0, result


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Verify ClamAV signature freshness and non-root readability.")
    parser.add_argument("--binary", default="clamscan", help="Path or name of clamscan binary.")
    parser.add_argument("--signature-dir", default="/var/lib/clamav", help="ClamAV signature directory to inspect.")
    parser.add_argument("--warn-age-days", type=float, default=5.0, help="Warning threshold in days (default: 5).")
    parser.add_argument("--max-age-days", type=float, default=7.0, help="Fail-closed max age in days (default: 7).")
    args = parser.parse_args(argv)

    env = {"PATH": os.environ.get("PATH", "/usr/bin:/bin"), "LC_ALL": "C", "TZ": "UTC"}
    try:
        proc = subprocess.run(
            [args.binary, "--version"],
            capture_output=True,
            text=True,
            timeout=5,
            env=env,
            check=False,
        )
    except (OSError, subprocess.SubprocessError) as exc:
        payload = {
            "status": "FAIL_MISSING",
            "errors": [f"Unable to execute {args.binary} --version: {exc}"],
        }
        print(json.dumps(payload, sort_keys=True))
        return 2

    if proc.returncode != 0:
        payload = {
            "status": "FAIL_INVALID_OUTPUT",
            "errors": [f"{args.binary} --version exited with code {proc.returncode}"],
        }
        print(json.dumps(payload, sort_keys=True))
        return 2

    code, payload = evaluate_signatures(
        proc.stdout,
        Path(args.signature_dir) if args.signature_dir else None,
        warn_age_days=args.warn_age_days,
        max_age_days=args.max_age_days,
    )
    print(json.dumps(payload, sort_keys=True))
    return code


if __name__ == "__main__":
    sys.exit(main())
