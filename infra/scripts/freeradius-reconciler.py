#!/usr/bin/env python3
"""
Wi-Fi Roam — Narrow Host-Side FreeRADIUS Configuration Reconciler (Step 006)

Applies a generation-bound desired per-NAS clients file from an isolated staging path
to the live FreeRADIUS clients.d directory with:
- serialized flock lease/fencing and symlink/permission guards,
- owner-private (0600) atomic backup and swap,
- real FreeRADIUS parser validation (-CX) with zero secret/parser-log leakage,
- optional allowlisted daemon reload + protocol probe verification,
- automatic rollback to previous valid generation on parser/reload/probe failure,
- durable hold (exit 78) if rollback itself fails.

Never claims runtime_verified=true from a file write alone.
"""

from __future__ import annotations

import argparse
import datetime as dt
import fcntl
import grp
import hashlib
import json
import os
import stat
import subprocess
import sys
import tempfile
from pathlib import Path
from typing import Any

MANAGED_FILENAME = "per-nas-clients.conf"
BACKUP_FILENAME = "per-nas-clients.conf.bak"
EXIT_HOLD = 78
ALLOWED_BINARIES = frozenset({"/usr/sbin/freeradius", "/usr/sbin/radiusd", "/usr/bin/systemctl"})


def utc_now_iso() -> str:
    return dt.datetime.now(dt.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def sha256_bytes(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def resolve_radius_gid(configured_group: str | None) -> int | None:
    candidates = [configured_group] if configured_group else []
    for fallback in ("freerad", "radiusd"):
        if fallback not in candidates:
            candidates.append(fallback)
    for name in candidates:
        if not name:
            continue
        try:
            return grp.getgrnam(name).gr_gid
        except KeyError:
            continue
    return None


def ensure_private_dir(path: Path, mode: int = 0o700, gid: int | None = None) -> None:
    if path.is_symlink():
        raise RuntimeError("UNSAFE_SYMLINK_DIRECTORY")
    path.mkdir(parents=True, exist_ok=True)
    if gid is not None and os.geteuid() == 0:
        os.chown(path, 0, gid)
    os.chmod(path, mode)


def write_private_atomic(
    target: Path,
    data: bytes,
    file_mode: int = 0o600,
    dir_mode: int = 0o700,
    gid: int | None = None,
) -> None:
    if target.is_symlink():
        raise RuntimeError("UNSAFE_SYMLINK_TARGET")
    ensure_private_dir(target.parent, mode=dir_mode, gid=gid)
    fd, tmp_name = tempfile.mkstemp(prefix=".wr-rad-", dir=str(target.parent))
    tmp_path = Path(tmp_name)
    try:
        if gid is not None and os.geteuid() == 0:
            os.fchown(fd, 0, gid)
        os.fchmod(fd, file_mode)
        os.write(fd, data)
        os.fsync(fd)
        os.close(fd)
        fd = -1
        os.replace(tmp_path, target)
        if gid is not None and os.geteuid() == 0:
            os.chown(target, 0, gid)
        os.chmod(target, file_mode)
    except Exception:
        if fd >= 0:
            os.close(fd)
        if tmp_path.exists():
            tmp_path.unlink(missing_ok=True)
        raise


def write_state(state_file: Path, payload: dict[str, Any]) -> None:
    raw = (json.dumps(payload, indent=2, sort_keys=True) + "\n").encode("utf-8")
    write_private_atomic(state_file, raw)


def read_state(state_file: Path) -> dict[str, Any]:
    if not state_file.exists():
        return {}
    if state_file.is_symlink():
        raise RuntimeError("UNSAFE_SYMLINK_STATE_FILE")
    return json.loads(state_file.read_text(encoding="utf-8"))


def is_allowed_binary(binary: str) -> bool:
    if binary in ALLOWED_BINARIES:
        return True
    if os.geteuid() != 0 and os.environ.get("WIFI_ROAM_TEST_ALLOW_TRUE_FALSE") == "1" and binary in {"/bin/true", "/bin/false"}:
        return True
    return False


def run_sanitized(cmd: list[str], timeout_sec: float = 15.0) -> bool:
    """Execute an allowlisted argv command without shell; never expose stdout/stderr."""
    if not cmd or not all(isinstance(arg, str) and arg != "" for arg in cmd):
        return False
    if not is_allowed_binary(cmd[0]):
        return False
    try:
        proc = subprocess.run(
            cmd,
            shell=False,
            stdin=subprocess.DEVNULL,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
            timeout=timeout_sec,
            check=False,
        )
        return proc.returncode == 0
    except (OSError, subprocess.SubprocessError):
        return False


def assert_isolated_paths(desired_file: Path, live_dir: Path, backup_dir: Path) -> None:
    d_real = desired_file.resolve()
    l_real = live_dir.resolve()
    b_real = backup_dir.resolve()
    if d_real.parent == l_real or l_real in d_real.parents or d_real.parent == b_real:
        raise RuntimeError("DESIRED_PATH_NOT_ISOLATED")
    if l_real == b_real:
        raise RuntimeError("BACKUP_DIR_EQUALS_LIVE_DIR")


def assert_clients_conf_includes_dir(config_dir: Path, live_dir: Path) -> None:
    clients_conf = config_dir / "clients.conf"
    if not clients_conf.is_file() or clients_conf.is_symlink():
        raise RuntimeError("MISSING_CLIENTS_CONF")
    live_resolved = str(live_dir.resolve())
    found = False
    for line in clients_conf.read_text(encoding="utf-8").splitlines():
        stripped = line.strip()
        if stripped.startswith("$INCLUDE"):
            parts = stripped.split()
            if len(parts) >= 2:
                inc = Path(parts[1].rstrip("/"))
                if not inc.is_absolute():
                    inc = (config_dir / inc)
                if str(inc.resolve()) == live_resolved:
                    found = True
                    break
    if not found:
        raise RuntimeError("CLIENTS_CONF_MISSING_INCLUDE")


def reconcile(config: dict[str, Any]) -> int:
    desired_file = Path(config["desired_file"])
    live_dir = Path(config["live_clients_dir"])
    backup_dir = Path(config["backup_dir"])
    config_dir = Path(config["freeradius_config_dir"])
    freeradius_bin = str(config.get("freeradius_binary", "/usr/sbin/freeradius"))
    state_file = Path(config["state_file"])
    lock_file = Path(config.get("lock_file", str(backup_dir / ".reconciler.lock")))
    reload_cmd = config.get("reload_cmd")
    probe_cmd = config.get("probe_cmd")
    radius_gid = resolve_radius_gid(config.get("radius_group"))

    if not is_allowed_binary(freeradius_bin):
        raise RuntimeError("UNTRUSTED_COMMAND_BINARY")
    if reload_cmd and (not isinstance(reload_cmd, list) or not reload_cmd or not is_allowed_binary(str(reload_cmd[0]))):
        raise RuntimeError("UNTRUSTED_COMMAND_BINARY")
    if probe_cmd and (not isinstance(probe_cmd, list) or not probe_cmd or not is_allowed_binary(str(probe_cmd[0]))):
        raise RuntimeError("UNTRUSTED_COMMAND_BINARY")

    ensure_private_dir(live_dir, mode=0o750, gid=radius_gid)
    ensure_private_dir(backup_dir, mode=0o700)
    ensure_private_dir(state_file.parent, mode=0o700)
    ensure_private_dir(lock_file.parent, mode=0o700)

    if desired_file.is_symlink():
        raise RuntimeError("UNSAFE_SYMLINK_DESIRED_FILE")
    if not desired_file.is_file():
        raise RuntimeError("DESIRED_FILE_NOT_FOUND")
    assert_isolated_paths(desired_file, live_dir, backup_dir)

    try:
        lock_fd = os.open(str(lock_file), os.O_CREAT | os.O_RDWR | getattr(os, "O_NOFOLLOW", 0), 0o600)
    except OSError as exc:
        raise RuntimeError("UNSAFE_SYMLINK_LOCK_FILE") from exc
    try:
        os.fchmod(lock_fd, 0o600)
        fcntl.flock(lock_fd, fcntl.LOCK_EX)

        prior_state = read_state(state_file)
        if prior_state.get("apply_state") == "ROLLBACK_HOLD_ALERT":
            print("FREERADIUS_RECONCILE_HELD reason=PRIOR_ROLLBACK_HOLD_ALERT")
            return EXIT_HOLD

        desired_bytes = desired_file.read_bytes()
        desired_sha = sha256_bytes(desired_bytes)
        target_file = live_dir / MANAGED_FILENAME
        backup_file = backup_dir / BACKUP_FILENAME

        if target_file.is_symlink() or backup_file.is_symlink():
            raise RuntimeError("UNSAFE_SYMLINK_RUNTIME_FILE")

        previous_bytes = target_file.read_bytes() if target_file.is_file() else None
        previous_sha = sha256_bytes(previous_bytes) if previous_bytes is not None else None

        # Idempotent no-op if already verified at this exact generation
        if (
            previous_sha == desired_sha
            and prior_state.get("apply_state") == "VERIFIED"
            and prior_state.get("runtime_verified") is True
            and prior_state.get("applied_generation_sha256") == desired_sha
            and probe_cmd and run_sanitized(list(probe_cmd), timeout_sec=15.0)
        ):
            prior_state["verified_at_utc"] = utc_now_iso()
            prior_state["updated_at_utc"] = utc_now_iso()
            write_state(state_file, prior_state)
            print(f"FREERADIUS_RECONCILE_NOOP generation={desired_sha} runtime_verified=true")
            return 0

        write_state(state_file, {
            "apply_state": "PREPARING",
            "desired_generation_sha256": desired_sha,
            "previous_generation_sha256": previous_sha,
            "applied_generation_sha256": prior_state.get("applied_generation_sha256"),
            "runtime_verified": False,
            "binary_validated": False,
            "updated_at_utc": utc_now_iso(),
            "last_error_code": None,
        })

        if previous_bytes is not None and previous_sha != desired_sha:
            write_private_atomic(backup_file, previous_bytes)

        write_private_atomic(target_file, desired_bytes, file_mode=0o640, dir_mode=0o750, gid=radius_gid)

        # Validate with real FreeRADIUS parser (-CX)
        assert_clients_conf_includes_dir(config_dir, live_dir)
        parser_ok = run_sanitized([freeradius_bin, "-CX", "-d", str(config_dir)], timeout_sec=15.0)
        if not parser_ok:
            return rollback_and_record(
                state_file=state_file,
                target_file=target_file,
                previous_bytes=previous_bytes,
                previous_sha=previous_sha,
                desired_sha=desired_sha,
                error_code="FREERADIUS_PARSER_VALIDATION_FAILED",
                reload_cmd=None,
                radius_gid=radius_gid,
            )

        # Fail closed on runtime_verified if host reload + protocol probe are not configured
        if not reload_cmd or not probe_cmd:
            write_state(state_file, {
                "apply_state": "STAGED_VALIDATED_NO_HOST_RELOAD",
                "desired_generation_sha256": desired_sha,
                "previous_generation_sha256": previous_sha,
                "applied_generation_sha256": None,
                "runtime_verified": False,
                "binary_validated": True,
                "updated_at_utc": utc_now_iso(),
                "last_error_code": "HOST_RELOAD_OR_PROBE_UNCONFIGURED",
            })
            print(f"FREERADIUS_RECONCILE_STAGED generation={desired_sha} binary_validated=true runtime_verified=false")
            return 0

        write_state(state_file, {
            "apply_state": "APPLYING",
            "desired_generation_sha256": desired_sha,
            "previous_generation_sha256": previous_sha,
            "applied_generation_sha256": prior_state.get("applied_generation_sha256"),
            "runtime_verified": False,
            "binary_validated": True,
            "updated_at_utc": utc_now_iso(),
            "last_error_code": None,
        })

        reload_ok = run_sanitized(list(reload_cmd), timeout_sec=15.0)
        if not reload_ok:
            return rollback_and_record(
                state_file=state_file,
                target_file=target_file,
                previous_bytes=previous_bytes,
                previous_sha=previous_sha,
                desired_sha=desired_sha,
                error_code="FREERADIUS_RELOAD_FAILED",
                reload_cmd=list(reload_cmd),
                radius_gid=radius_gid,
            )

        probe_ok = run_sanitized(list(probe_cmd), timeout_sec=15.0)
        if not probe_ok:
            return rollback_and_record(
                state_file=state_file,
                target_file=target_file,
                previous_bytes=previous_bytes,
                previous_sha=previous_sha,
                desired_sha=desired_sha,
                error_code="FREERADIUS_PROTOCOL_PROBE_FAILED",
                reload_cmd=list(reload_cmd),
                radius_gid=radius_gid,
            )

        now = utc_now_iso()
        write_state(state_file, {
            "apply_state": "VERIFIED",
            "desired_generation_sha256": desired_sha,
            "previous_generation_sha256": previous_sha,
            "applied_generation_sha256": desired_sha,
            "runtime_verified": True,
            "binary_validated": True,
            "verified_at_utc": now,
            "updated_at_utc": now,
            "last_error_code": None,
        })
        print(f"FREERADIUS_RECONCILE_VERIFIED generation={desired_sha} runtime_verified=true")
        return 0
    finally:
        fcntl.flock(lock_fd, fcntl.LOCK_UN)
        os.close(lock_fd)


def rollback_and_record(
    state_file: Path,
    target_file: Path,
    previous_bytes: bytes | None,
    previous_sha: str | None,
    desired_sha: str,
    error_code: str,
    reload_cmd: list[str] | None,
    radius_gid: int | None = None,
) -> int:
    try:
        if previous_bytes is not None:
            write_private_atomic(target_file, previous_bytes, file_mode=0o640, dir_mode=0o750, gid=radius_gid)
        elif target_file.exists():
            target_file.unlink()
        if reload_cmd is not None:
            if not run_sanitized(reload_cmd, timeout_sec=15.0):
                raise RuntimeError("ROLLBACK_RELOAD_FAILED")
    except Exception:
        write_state(state_file, {
            "apply_state": "ROLLBACK_HOLD_ALERT",
            "desired_generation_sha256": desired_sha,
            "previous_generation_sha256": previous_sha,
            "applied_generation_sha256": None,
            "runtime_verified": False,
            "binary_validated": False,
            "updated_at_utc": utc_now_iso(),
            "last_error_code": f"{error_code}_AND_ROLLBACK_FAILED",
        })
        print(f"FREERADIUS_RECONCILE_HOLD error={error_code}_AND_ROLLBACK_FAILED")
        return EXIT_HOLD

    write_state(state_file, {
        "apply_state": "ROLLED_BACK",
        "desired_generation_sha256": desired_sha,
        "previous_generation_sha256": previous_sha,
        "applied_generation_sha256": previous_sha,
        "runtime_verified": False,
        "binary_validated": False,
        "updated_at_utc": utc_now_iso(),
        "last_error_code": error_code,
    })
    print(f"FREERADIUS_RECONCILE_ROLLED_BACK error={error_code} restored={previous_sha or 'NONE'}")
    return 1


def main() -> int:
    ap = argparse.ArgumentParser(description="Wi-Fi Roam Host FreeRADIUS Configuration Reconciler")
    ap.add_argument("--config", required=True, help="Path to reconciler JSON configuration")
    args = ap.parse_args()
    try:
        cfg_fd = os.open(args.config, os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0))
    except OSError:
        print("FREERADIUS_RECONCILE_CONFIG_INVALID", file=sys.stderr)
        return 2
    try:
        st = os.fstat(cfg_fd)
        if not stat.S_ISREG(st.st_mode) or st.st_uid != os.geteuid():
            print("FREERADIUS_RECONCILE_CONFIG_INVALID", file=sys.stderr)
            return 2
        if stat.S_IMODE(st.st_mode) & 0o077:
            print("FREERADIUS_RECONCILE_CONFIG_INSECURE_PERMS", file=sys.stderr)
            return 2
        with os.fdopen(cfg_fd, "r", encoding="utf-8") as cfg_fh:
            cfg_fd = -1
            config = json.load(cfg_fh)
    finally:
        if cfg_fd >= 0:
            os.close(cfg_fd)
    try:
        return reconcile(config)
    except RuntimeError as exc:
        print(f"FREERADIUS_RECONCILE_ERROR code={exc}", file=sys.stderr)
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
