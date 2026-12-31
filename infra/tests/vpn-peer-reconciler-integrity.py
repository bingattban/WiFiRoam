#!/usr/bin/env python3
"""Integration tests for infra/scripts/vpn-peer-reconciler.py (Step 007)."""

from __future__ import annotations

import base64
import json
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]
RECONCILER = REPO_ROOT / "infra/scripts/vpn-peer-reconciler.py"

WG_KEY_V1 = base64.b64encode(bytes([1] * 32)).decode("ascii")
WG_KEY_V2 = base64.b64encode(bytes([2] * 32)).decode("ascii")


class VpnPeerReconcilerTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = Path(tempfile.mkdtemp(prefix="wr-vpn-rec-test-"))
        self.desired_file = self.tmp / "desired/vpn-peers.json"
        self.live_manifest = self.tmp / "live/vpn-peers.json"
        self.backup_dir = self.tmp / "backups"
        self.state_file = self.tmp / "state/vpn-reconciler.json"
        self.desired_file.parent.mkdir(parents=True, mode=0o700)

    def tearDown(self) -> None:
        shutil.rmtree(self.tmp, ignore_errors=True)

    def write_cfg(self, apply_cmd=None, verify_cmd=None) -> Path:
        cfg_path = self.tmp / "cfg.json"
        cfg_path.write_text(
            json.dumps(
                {
                    "desired_file": str(self.desired_file),
                    "live_manifest_file": str(self.live_manifest),
                    "backup_dir": str(self.backup_dir),
                    "state_file": str(self.state_file),
                    "apply_cmd": apply_cmd,
                    "verify_cmd": verify_cmd,
                }
            ),
            encoding="utf-8",
        )
        os.chmod(cfg_path, 0o600)
        return cfg_path

    def run_rec(self, cfg_path: Path, allow_test_bins: bool = True) -> subprocess.CompletedProcess[str]:
        env = dict(os.environ)
        if allow_test_bins:
            env["WIFI_ROAM_TEST_ALLOW_TRUE_FALSE"] = "1"
        else:
            env.pop("WIFI_ROAM_TEST_ALLOW_TRUE_FALSE", None)
        return subprocess.run(
            ["python3", str(RECONCILER), "--config", str(cfg_path)],
            capture_output=True,
            text=True,
            env=env,
            check=False,
        )

    def test_staged_without_host_apply_stays_unverified(self) -> None:
        self.desired_file.write_text(
            json.dumps({"peers": [{"router_id": 1, "transport": "WIREGUARD", "allowed_ip": "10.250.2.10/32", "public_key": WG_KEY_V1}]}),
            encoding="utf-8",
        )
        res = self.run_rec(self.write_cfg(apply_cmd=None, verify_cmd=None))
        self.assertEqual(res.returncode, 0, res.stdout + res.stderr)
        st = json.loads(self.state_file.read_text(encoding="utf-8"))
        self.assertEqual(st["apply_state"], "STAGED_VALIDATED_NO_HOST_APPLY")
        self.assertFalse(st["runtime_verified"])
        self.assertEqual(os.stat(self.live_manifest).st_mode & 0o777, 0o600)

    def test_rejects_broad_subnets_reserved_ips_duplicates_and_symlinks(self) -> None:
        cfg = self.write_cfg(apply_cmd=["/bin/true"], verify_cmd=["/bin/true"])
        bad_cases = [
            ("BROAD_ROUTED_SUBNET_FORBIDDEN", [{"router_id": 1, "transport": "WIREGUARD", "allowed_ip": "10.250.2.0/24", "public_key": WG_KEY_V1}]),
            ("BROAD_ROUTED_SUBNET_FORBIDDEN", [{"router_id": 1, "transport": "WIREGUARD", "allowed_ip": "0.0.0.0/0", "public_key": WG_KEY_V1}]),
            ("ALLOWED_IP_OUTSIDE_ADMITTED_VPN_POOL", [{"router_id": 1, "transport": "WIREGUARD", "allowed_ip": "10.250.0.1/32", "public_key": WG_KEY_V1}]),
            ("DUPLICATE_ALLOWED_IP", [
                {"router_id": 1, "transport": "WIREGUARD", "allowed_ip": "10.250.2.10/32", "public_key": WG_KEY_V1},
                {"router_id": 2, "transport": "WIREGUARD", "allowed_ip": "10.250.2.10/32", "public_key": WG_KEY_V2},
            ]),
            ("INVALID_WIREGUARD_PUBLIC_KEY", [{"router_id": 1, "transport": "WIREGUARD", "allowed_ip": "10.250.2.10/32", "public_key": "not-a-valid-key"}]),
        ]
        for expected_err, peers in bad_cases:
            self.desired_file.write_text(json.dumps({"peers": peers}), encoding="utf-8")
            res = self.run_rec(cfg)
            self.assertEqual(res.returncode, 1, f"Expected failure for {expected_err}")
            self.assertIn(expected_err, res.stdout)

        # Symlink desired file rejected
        self.desired_file.unlink()
        outside = self.tmp / "outside.json"
        outside.write_text(json.dumps({"peers": []}), encoding="utf-8")
        os.symlink(outside, self.desired_file)
        res_sym = self.run_rec(cfg)
        self.assertEqual(res_sym.returncode, 1)
        self.assertIn("DESIRED_SYMLINK_OR_MISSING", res_sym.stdout)

    def test_apply_rotation_revocation_noop_and_hold_alert(self) -> None:
        cfg_ok = self.write_cfg(apply_cmd=["/bin/true"], verify_cmd=["/bin/true"])

        # 1. Initial apply (v7 WG + v6 IKEv2)
        m1 = {
            "peers": [
                {"router_id": 1, "transport": "WIREGUARD", "allowed_ip": "10.250.3.10/32", "public_key": WG_KEY_V1},
                {"router_id": 2, "transport": "IPSEC_IKEV2", "allowed_ip": "10.250.3.11/32", "ikev2_identity": "nas-v6-02@wifiroam.local"},
            ]
        }
        self.desired_file.write_text(json.dumps(m1), encoding="utf-8")
        r1 = self.run_rec(cfg_ok)
        self.assertEqual(r1.returncode, 0, r1.stdout + r1.stderr)
        s1 = json.loads(self.state_file.read_text(encoding="utf-8"))
        self.assertEqual(s1["apply_state"], "VERIFIED")
        self.assertTrue(s1["runtime_verified"])
        self.assertEqual(s1["peer_count"], 2)
        self.assertNotIn(WG_KEY_V1, r1.stdout + self.state_file.read_text(encoding="utf-8"))

        # 2. Idempotent repeat -> NOOP
        r2 = self.run_rec(cfg_ok)
        self.assertEqual(r2.returncode, 0)
        self.assertIn("VPN_RECONCILE_NOOP", r2.stdout)

        # 3. Rotate WG key + revoke IKEv2 peer -> delta shows 1 updated, 1 removed
        m2 = {"peers": [{"router_id": 1, "transport": "WIREGUARD", "allowed_ip": "10.250.3.10/32", "public_key": WG_KEY_V2}]}
        self.desired_file.write_text(json.dumps(m2), encoding="utf-8")
        r3 = self.run_rec(cfg_ok)
        self.assertEqual(r3.returncode, 0)
        s3 = json.loads(self.state_file.read_text(encoding="utf-8"))
        self.assertEqual(s3["delta"]["updated"], ["10.250.3.10/32"])
        self.assertEqual(s3["delta"]["removed"], ["10.250.3.11/32"])
        self.assertTrue(s3["runtime_verified"])

        # 4. Double failure (apply + rollback fail) -> ROLLBACK_HOLD_ALERT (exit 78)
        m3 = {"peers": []}
        self.desired_file.write_text(json.dumps(m3), encoding="utf-8")
        cfg_fail = self.write_cfg(apply_cmd=["/bin/false"], verify_cmd=["/bin/true"])
        r4 = self.run_rec(cfg_fail)
        self.assertEqual(r4.returncode, 78)
        s4 = json.loads(self.state_file.read_text(encoding="utf-8"))
        self.assertEqual(s4["apply_state"], "ROLLBACK_HOLD_ALERT")
        self.assertFalse(s4["runtime_verified"])

        # 5. Subsequent run stays held (exit 78)
        r5 = self.run_rec(cfg_ok)
        self.assertEqual(r5.returncode, 78)


    def test_rejects_loose_config_untrusted_cmd_and_symlink_lock_target(self) -> None:
        self.desired_file.write_text(json.dumps({"peers": []}), encoding="utf-8")
        # 0644 config rejected
        cfg = self.write_cfg(apply_cmd=None, verify_cmd=None)
        os.chmod(cfg, 0o644)
        res_perm = self.run_rec(cfg, allow_test_bins=False)
        self.assertEqual(res_perm.returncode, 1)
        self.assertIn("INVALID_CONFIG_FILE", res_perm.stdout)

        # Non-allowlisted apply_cmd rejected
        cfg_bad_cmd = self.write_cfg(apply_cmd=["/bin/sh", "-c", "echo pwn"], verify_cmd=["/usr/bin/wg"])
        res_cmd = self.run_rec(cfg_bad_cmd, allow_test_bins=False)
        self.assertEqual(res_cmd.returncode, 1)
        self.assertIn("UNTRUSTED_HOST_COMMAND", res_cmd.stdout)

        # Symlink lock rejected
        self.backup_dir.mkdir(parents=True, exist_ok=True)
        outside_lock = self.tmp / "outside.lock"
        outside_lock.write_text("", encoding="utf-8")
        (self.backup_dir / ".vpn-reconciler.lock").unlink(missing_ok=True)
        os.symlink(outside_lock, self.backup_dir / ".vpn-reconciler.lock")
        cfg_ok = self.write_cfg(apply_cmd=None, verify_cmd=None)
        res_lock = self.run_rec(cfg_ok, allow_test_bins=False)
        self.assertEqual(res_lock.returncode, 1)
        self.assertIn("LOCK_FILE_SYMLINK_OR_UNOPENED", res_lock.stdout)

    def test_staged_preserves_applied_generation_and_noop_detects_live_tampering(self) -> None:
        cfg_ok = self.write_cfg(apply_cmd=["/bin/true"], verify_cmd=["/bin/true"])
        m1 = {"peers": [{"router_id": 1, "transport": "WIREGUARD", "allowed_ip": "10.250.4.10/32", "public_key": WG_KEY_V1}]}
        self.desired_file.write_text(json.dumps(m1), encoding="utf-8")
        r1 = self.run_rec(cfg_ok)
        self.assertEqual(r1.returncode, 0)
        s1 = json.loads(self.state_file.read_text(encoding="utf-8"))
        applied_sha = s1["applied_generation_sha256"]

        # Mutate live_manifest on disk -> must NOT return NOOP
        self.live_manifest.write_text(json.dumps({"peers": []}), encoding="utf-8")
        r_drift = self.run_rec(cfg_ok)
        self.assertEqual(r_drift.returncode, 0)
        self.assertNotIn("VPN_RECONCILE_NOOP", r_drift.stdout)
        self.assertIn("VPN_RECONCILE_VERIFIED", r_drift.stdout)

        # Staged-only run must NOT overwrite applied_generation_sha256
        m2 = {"peers": [{"router_id": 1, "transport": "WIREGUARD", "allowed_ip": "10.250.4.10/32", "public_key": WG_KEY_V2}]}
        self.desired_file.write_text(json.dumps(m2), encoding="utf-8")
        r_staged = self.run_rec(self.write_cfg(apply_cmd=None, verify_cmd=None))
        self.assertEqual(r_staged.returncode, 0)
        s_staged = json.loads(self.state_file.read_text(encoding="utf-8"))
        self.assertEqual(s_staged["applied_generation_sha256"], applied_sha)

    def test_initial_apply_failure_is_retryable_not_hold_alert(self) -> None:
        self.desired_file.write_text(
            json.dumps({"peers": [{"router_id": 1, "transport": "WIREGUARD", "allowed_ip": "10.250.5.10/32", "public_key": WG_KEY_V1}]}),
            encoding="utf-8",
        )
        cfg_fail = self.write_cfg(apply_cmd=["/bin/false"], verify_cmd=["/bin/true"])
        r_fail = self.run_rec(cfg_fail)
        self.assertEqual(r_fail.returncode, 1)
        st = json.loads(self.state_file.read_text(encoding="utf-8"))
        self.assertEqual(st["apply_state"], "INITIAL_APPLY_FAILED_RETRYABLE")
        # Subsequent valid run succeeds without manual hold clear
        r_retry = self.run_rec(self.write_cfg(apply_cmd=["/bin/true"], verify_cmd=["/bin/true"]))
        self.assertEqual(r_retry.returncode, 0)
        self.assertIn("VPN_RECONCILE_VERIFIED", r_retry.stdout)


if __name__ == "__main__":
    unittest.main()
