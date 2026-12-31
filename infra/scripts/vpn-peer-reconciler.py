#!/usr/bin/env python3
"""
Wi-Fi Roam — Least-Privilege Host-Worker VPN Peer Reconciler (Step 007)

Narrow, separate VPN-authority host worker (distinct from FreeRADIUS authority).
Reads a deterministic versioned desired VPN peer manifest (WireGuard v7 / IKEv2 v6),
validates strict /32 host-only scoping inside 10.250.0.0/16 (rejecting broad subnets,
duplicates, reserved IPs, invalid keys, and symlinks), applies via explicit host commands,
verifies actual runtime readback (including old peer removal), and rolls back or holds
(exit 78: ROLLBACK_HOLD_ALERT) on failure without leaking secrets.
"""

from __future__ import annotations

import argparse
import base64
import fcntl
import hashlib
import ipaddress
import json
import os
import re
import stat
import subprocess
import sys
import tempfile
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

EXIT_OK = 0
EXIT_ERROR = 1
EXIT_HOLD_ALERT = 78

VPN_POOL = ipaddress.IPv4Network("10.250.0.0/16")
RESERVED_IPS = {
    ipaddress.IPv4Address("10.250.0.0"),
    ipaddress.IPv4Address("10.250.0.1"),
    ipaddress.IPv4Address("10.250.255.255"),
}
IKEV2_ID_RE = re.compile(r"^[A-Za-z0-9._@-]{3,128}$")
ALLOWED_HOST_BINARIES = frozenset({"/usr/bin/wg", "/usr/sbin/swanctl", "/usr/bin/systemctl"})


def utc_now_iso() -> str:
    return datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def is_valid_wg_public_key(key: str) -> bool:
    if not isinstance(key, str) or len(key) != 44 or not key.endswith("="):
        return False
    try:
        raw = base64.b64decode(key, validate=True)
    except Exception:
        return False
    if len(raw) != 32 or raw == b"\x00" * 32:
        return False
    return base64.b64encode(raw).decode("ascii") == key


def validate_host_cidr(cidr: str) -> str:
    if not isinstance(cidr, str) or "/" not in cidr:
        raise ValueError("INVALID_ALLOWED_IP_FORMAT")
    if "," in cidr or " " in cidr:
        raise ValueError("BROAD_OR_MULTI_SUBNET_FORBIDDEN")
    net = ipaddress.IPv4Network(cidr, strict=True)
    if net.prefixlen != 32:
        raise ValueError("BROAD_ROUTED_SUBNET_FORBIDDEN")
    addr = net.network_address
    if addr not in VPN_POOL or addr in RESERVED_IPS:
        raise ValueError("ALLOWED_IP_OUTSIDE_ADMITTED_VPN_POOL")
    return f"{addr}/32"


def validate_manifest(data: Any) -> tuple[str, dict[str, dict[str, Any]]]:
    if not isinstance(data, dict):
        raise ValueError("INVALID_MANIFEST_ROOT")
    peers_raw = data.get("peers")
    if not isinstance(peers_raw, list):
        raise ValueError("INVALID_PEERS_LIST")

    normalized: dict[str, dict[str, Any]] = {}
    seen_identities: set[str] = set()

    for idx, entry in enumerate(peers_raw):
        if not isinstance(entry, dict):
            raise ValueError(f"INVALID_PEER_ENTRY_{idx}")
        transport = str(entry.get("transport", "")).upper()
        allowed_ip = validate_host_cidr(str(entry.get("allowed_ip", "")))
        if allowed_ip in normalized:
            raise ValueError("DUPLICATE_ALLOWED_IP")

        router_id = entry.get("router_id")
        if not isinstance(router_id, int) or router_id <= 0:
            raise ValueError("INVALID_ROUTER_ID")

        if transport == "WIREGUARD":
            pub_key = str(entry.get("public_key", ""))
            if not is_valid_wg_public_key(pub_key):
                raise ValueError("INVALID_WIREGUARD_PUBLIC_KEY")
            identity_key = f"wg:{pub_key}"
            if identity_key in seen_identities:
                raise ValueError("DUPLICATE_VPN_IDENTITY")
            seen_identities.add(identity_key)
            normalized[allowed_ip] = {
                "router_id": router_id,
                "transport": "WIREGUARD",
                "allowed_ip": allowed_ip,
                "public_key_sha256": hashlib.sha256(pub_key.encode("utf-8")).hexdigest(),
                "identity_ref": identity_key,
            }
        elif transport == "IPSEC_IKEV2":
            ike_id = str(entry.get("ikev2_identity", ""))
            if not IKEV2_ID_RE.match(ike_id):
                raise ValueError("INVALID_IKEV2_IDENTITY")
            identity_key = f"ikev2:{ike_id}"
            if identity_key in seen_identities:
                raise ValueError("DUPLICATE_VPN_IDENTITY")
            seen_identities.add(identity_key)
            normalized[allowed_ip] = {
                "router_id": router_id,
                "transport": "IPSEC_IKEV2",
                "allowed_ip": allowed_ip,
                "ikev2_identity": ike_id,
                "identity_ref": identity_key,
            }
        else:
            raise ValueError("UNSUPPORTED_VPN_TRANSPORT")

    canonical_json = json.dumps(
        {k: normalized[k] for k in sorted(normalized.keys())},
        sort_keys=True,
        separators=(",", ":"),
    ).encode("utf-8")
    generation_sha = hashlib.sha256(canonical_json).hexdigest()
    return generation_sha, normalized


def atomic_write_private(target: Path, content: bytes) -> None:
    if target.is_symlink():
        raise ValueError("TARGET_SYMLINK_FORBIDDEN")
    target.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(prefix=".vpn-rec-", dir=str(target.parent))
    try:
        os.fchmod(fd, 0o600)
        os.write(fd, content)
        os.fsync(fd)
        os.close(fd)
        os.replace(tmp_name, target)
    except Exception:
        try:
            os.close(fd)
        except OSError:
            pass
        try:
            os.unlink(tmp_name)
        except OSError:
            pass
        raise


def write_state(state_file: Path, payload: dict[str, Any]) -> None:
    atomic_write_private(state_file, (json.dumps(payload, indent=2, sort_keys=True) + "\n").encode("utf-8"))


def read_json_if_exists(path: Path) -> dict[str, Any] | None:
    if not path.exists() or path.is_symlink():
        return None
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else None
    except Exception:
        return None


def compute_delta(
    previous: dict[str, dict[str, Any]],
    desired: dict[str, dict[str, Any]],
) -> dict[str, list[str]]:
    prev_ips = set(previous.keys())
    des_ips = set(desired.keys())
    added = sorted(des_ips - prev_ips)
    removed = sorted(prev_ips - des_ips)
    updated = sorted(
        ip for ip in (prev_ips & des_ips)
        if previous[ip].get("identity_ref") != desired[ip].get("identity_ref")
        or previous[ip].get("transport") != desired[ip].get("transport")
    )
    return {"added": added, "updated": updated, "removed": removed}


def is_allowed_host_cmd(cmd: Any) -> bool:
    if not isinstance(cmd, list) or not cmd or not all(isinstance(arg, str) and arg != "" for arg in cmd):
        return False
    binary = cmd[0]
    if binary in ALLOWED_HOST_BINARIES:
        return True
    if os.geteuid() != 0 and os.environ.get("WIFI_ROAM_TEST_ALLOW_TRUE_FALSE") == "1" and binary in {"/bin/true", "/bin/false"}:
        return True
    return False


def run_host_cmd(cmd: list[str], timeout_sec: int = 30) -> bool:
    if not is_allowed_host_cmd(cmd):
        raise ValueError("UNTRUSTED_HOST_COMMAND")
    try:
        res = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout_sec, check=False)
        return res.returncode == 0
    except Exception:
        return False


def reconcile(cfg: dict[str, Any]) -> int:
    desired_file = Path(cfg["desired_file"])
    live_manifest = Path(cfg["live_manifest_file"])
    backup_dir = Path(cfg["backup_dir"])
    state_file = Path(cfg["state_file"])
    apply_cmd = cfg.get("apply_cmd")
    verify_cmd = cfg.get("verify_cmd")

    backup_dir.mkdir(parents=True, exist_ok=True)
    lock_path = backup_dir / ".vpn-reconciler.lock"
    try:
        lock_fd = os.open(
            str(lock_path),
            os.O_CREAT | os.O_RDWR | getattr(os, "O_NOFOLLOW", 0),
            0o600,
        )
    except OSError:
        print("VPN_RECONCILE_ERROR error=LOCK_FILE_SYMLINK_OR_UNOPENED")
        return EXIT_ERROR
    os.fchmod(lock_fd, 0o600)
    with os.fdopen(lock_fd, "a+", encoding="utf-8") as lock_fh:
        fcntl.flock(lock_fh.fileno(), fcntl.LOCK_EX)

        prior_state = read_json_if_exists(state_file) or {}
        if prior_state.get("apply_state") == "ROLLBACK_HOLD_ALERT":
            print("VPN_RECONCILE_HOLD_ACTIVE reason=ROLLBACK_HOLD_ALERT")
            return EXIT_HOLD_ALERT

        if desired_file.is_symlink() or not desired_file.is_file():
            write_state(
                state_file,
                {
                    "apply_state": "REJECTED_INVALID_DESIRED",
                    "runtime_verified": False,
                    "applied_generation_sha256": prior_state.get("applied_generation_sha256"),
                    "verified_at_utc": None,
                    "last_error_code": "DESIRED_SYMLINK_OR_MISSING",
                    "updated_at_utc": utc_now_iso(),
                },
            )
            print("VPN_RECONCILE_REJECTED error=DESIRED_SYMLINK_OR_MISSING")
            return EXIT_ERROR

        raw_bytes = desired_file.read_bytes()
        try:
            parsed = json.loads(raw_bytes.decode("utf-8"))
            generation_sha, desired_norm = validate_manifest(parsed)
        except Exception as exc:
            err_code = str(exc) if re.match(r"^[A-Z0-9_]+$", str(exc)) else "MANIFEST_VALIDATION_FAILED"
            write_state(
                state_file,
                {
                    "apply_state": "REJECTED_INVALID_MANIFEST",
                    "runtime_verified": False,
                    "applied_generation_sha256": prior_state.get("applied_generation_sha256"),
                    "verified_at_utc": None,
                    "last_error_code": err_code,
                    "updated_at_utc": utc_now_iso(),
                },
            )
            print(f"VPN_RECONCILE_REJECTED error={err_code}")
            return EXIT_ERROR

        if (apply_cmd and not is_allowed_host_cmd(apply_cmd)) or (verify_cmd and not is_allowed_host_cmd(verify_cmd)):
            print("VPN_RECONCILE_REJECTED error=UNTRUSTED_HOST_COMMAND")
            return EXIT_ERROR

        # Idempotent NOOP only if on-disk live_manifest actually hashes to generation_sha
        live_matches_generation = False
        if live_manifest.is_file() and not live_manifest.is_symlink():
            try:
                live_fd = os.open(str(live_manifest), os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0))
                with os.fdopen(live_fd, "rb") as live_fh:
                    live_parsed = json.loads(live_fh.read().decode("utf-8"))
                live_gen_sha, _ = validate_manifest(live_parsed)
                live_matches_generation = live_gen_sha == generation_sha
            except Exception:
                live_matches_generation = False

        if (
            prior_state.get("apply_state") == "VERIFIED"
            and prior_state.get("runtime_verified") is True
            and prior_state.get("applied_generation_sha256") == generation_sha
            and live_matches_generation
            and isinstance(prior_state.get("verified_peers"), list)
            and verify_cmd and run_host_cmd(list(verify_cmd))
        ):
            prior_state["verified_at_utc"] = utc_now_iso()
            prior_state["updated_at_utc"] = utc_now_iso()
            write_state(state_file, prior_state)
            print(f"VPN_RECONCILE_NOOP generation={generation_sha[:12]}")
            return EXIT_OK

        previous_norm: dict[str, dict[str, Any]] = {}
        backup_file = backup_dir / "vpn-peers.last-valid.json"
        had_live = live_manifest.is_file() and not live_manifest.is_symlink()
        if had_live:
            prev_raw = live_manifest.read_bytes()
            atomic_write_private(backup_file, prev_raw)
            try:
                _, previous_norm = validate_manifest(json.loads(prev_raw.decode("utf-8")))
            except Exception:
                previous_norm = {}

        if live_manifest.is_symlink():
            print("VPN_RECONCILE_REJECTED error=TARGET_SYMLINK_FORBIDDEN")
            return EXIT_ERROR
        delta = compute_delta(previous_norm, desired_norm)
        atomic_write_private(live_manifest, raw_bytes)

        if not apply_cmd or not verify_cmd:
            write_state(
                state_file,
                {
                    "apply_state": "STAGED_VALIDATED_NO_HOST_APPLY",
                    "runtime_verified": False,
                    "applied_generation_sha256": prior_state.get("applied_generation_sha256"),
                    "staged_generation_sha256": generation_sha,
                    "verified_at_utc": None,
                    "peer_count": len(desired_norm),
                    "delta": delta,
                    "last_error_code": None,
                    "updated_at_utc": utc_now_iso(),
                },
            )
            print(f"VPN_RECONCILE_STAGED generation={generation_sha[:12]} runtime_verified=false")
            return EXIT_OK

        apply_ok = run_host_cmd(list(apply_cmd))
        verify_ok = apply_ok and run_host_cmd(list(verify_cmd))
        if verify_ok:
            write_state(
                state_file,
                {
                    "apply_state": "VERIFIED",
                    "runtime_verified": True,
                    "applied_generation_sha256": generation_sha,
                    "verified_at_utc": utc_now_iso(),
                    "peer_count": len(desired_norm),
                    "verified_peers": [{"router_id": row["router_id"], "allowed_ip": row["allowed_ip"], "transport": row["transport"], "public_key_sha256": row.get("public_key_sha256")} for row in desired_norm.values()],
                    "delta": delta,
                    "last_error_code": None,
                    "updated_at_utc": utc_now_iso(),
                },
            )
            print(f"VPN_RECONCILE_VERIFIED generation={generation_sha[:12]} peers={len(desired_norm)}")
            return EXIT_OK

        # Apply or verify failed -> restore previous valid snapshot & re-apply/re-verify
        error_code = "VPN_APPLY_FAILED" if not apply_ok else "VPN_RUNTIME_VERIFY_FAILED"
        rollback_ok = False
        if had_live and backup_file.is_file():
            atomic_write_private(live_manifest, backup_file.read_bytes())
            rollback_ok = run_host_cmd(list(apply_cmd)) and run_host_cmd(list(verify_cmd))
        elif not had_live:
            try:
                live_manifest.unlink(missing_ok=True)
            except OSError:
                pass
            write_state(
                state_file,
                {
                    "apply_state": "INITIAL_APPLY_FAILED_RETRYABLE",
                    "runtime_verified": False,
                    "applied_generation_sha256": prior_state.get("applied_generation_sha256"),
                    "verified_at_utc": None,
                    "last_error_code": error_code,
                    "updated_at_utc": utc_now_iso(),
                },
            )
            print(f"VPN_RECONCILE_INITIAL_APPLY_FAILED error={error_code}")
            return EXIT_ERROR

        if rollback_ok:
            write_state(
                state_file,
                {
                    "apply_state": "ROLLED_BACK",
                    "runtime_verified": False,
                    "applied_generation_sha256": prior_state.get("applied_generation_sha256"),
                    "verified_at_utc": None,
                    "last_error_code": error_code,
                    "updated_at_utc": utc_now_iso(),
                },
            )
            print(f"VPN_RECONCILE_ROLLED_BACK error={error_code}")
            return EXIT_ERROR

        write_state(
            state_file,
            {
                "apply_state": "ROLLBACK_HOLD_ALERT",
                "runtime_verified": False,
                "applied_generation_sha256": prior_state.get("applied_generation_sha256"),
                "verified_at_utc": None,
                "last_error_code": f"{error_code}_AND_ROLLBACK_FAILED",
                "updated_at_utc": utc_now_iso(),
            },
        )
        print(f"VPN_RECONCILE_HOLD_ALERT error={error_code}_AND_ROLLBACK_FAILED")
        return EXIT_HOLD_ALERT


def main() -> int:
    parser = argparse.ArgumentParser(description="Wi-Fi Roam VPN Peer Reconciler")
    parser.add_argument("--config", required=True, help="Path to JSON reconciler config")
    args = parser.parse_args()
    try:
        cfg_fd = os.open(args.config, os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0))
    except OSError:
        print("VPN_RECONCILE_ERROR error=INVALID_CONFIG_FILE")
        return EXIT_ERROR
    try:
        st = os.fstat(cfg_fd)
        if not stat.S_ISREG(st.st_mode) or st.st_uid != os.geteuid() or (stat.S_IMODE(st.st_mode) & 0o077) != 0:
            print("VPN_RECONCILE_ERROR error=INVALID_CONFIG_FILE")
            return EXIT_ERROR
        with os.fdopen(cfg_fd, "r", encoding="utf-8") as cfg_fh:
            cfg_fd = -1
            cfg = json.load(cfg_fh)
    finally:
        if cfg_fd >= 0:
            os.close(cfg_fd)
    return reconcile(cfg)


if __name__ == "__main__":
    sys.exit(main())
