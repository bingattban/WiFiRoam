#!/usr/bin/env python3
"""Integration tests for infra/scripts/freeradius-reconciler.py using real freeradius -CX."""

from __future__ import annotations

import json
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]
RECONCILER = REPO_ROOT / "infra/scripts/freeradius-reconciler.py"
FREERADIUS_BIN = shutil.which("freeradius") or "/usr/sbin/freeradius"


def make_minimal_raddb(raddb: Path, live_clients_dir: Path) -> None:
    """Create a minimal self-contained FreeRADIUS config tree parsed by real freeradius -CX."""
    raddb.mkdir(parents=True, exist_ok=True)
    clients_conf = raddb / "clients.conf"
    clients_conf.write_text(
        f'client localhost {{\n    ipaddr = 127.0.0.1\n    secret = "testing123"\n}}\n$INCLUDE {live_clients_dir}/\n',
        encoding="utf-8",
    )
    radiusd_conf = raddb / "radiusd.conf"
    d = str(raddb)
    radiusd_conf.write_text(
        f'prefix = /usr\nexec_prefix = /usr\nsysconfdir = /etc\nlocalstatedir = /var\n'
        f'sbindir = /usr/sbin\nlogdir = {d}\nraddbdir = {d}\nradacctdir = {d}\n'
        f'name = freeradius\nconfdir = {d}\nmodconfdir = {d}/mods-config\ncertdir = {d}/certs\n'
        f'cadir = {d}/certs\nrun_dir = {d}\ndb_dir = {d}\nlibdir = /usr/lib/freeradius\n'
        f'pidfile = {d}/freeradius.pid\ncorrect_escapes = true\nmax_request_time = 30\n'
        f'cleanup_delay = 5\nmax_requests = 16384\nhostname_lookups = no\n'
        f'log {{\n  destination = stdout\n}}\n'
        f'security {{\n  allow_core_dumps = no\n  max_attributes = 200\n  reject_delay = 1\n  status_server = yes\n}}\n'
        f'$INCLUDE clients.conf\n'
        f'modules {{\n  always ok {{\n    rcode = ok\n  }}\n}}\n'
        f'policy {{\n}}\n'
        f'server default {{\n  listen {{\n    type = auth\n    ipaddr = 127.0.0.1\n    port = 18120\n  }}\n  authorize {{\n    ok\n  }}\n  authenticate {{\n  }}\n}}\n',
        encoding="utf-8",
    )


class FreeRadiusReconcilerTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = Path(tempfile.mkdtemp(prefix="wr-rad-rec-test-"))
        self.desired_dir = self.tmp / "desired"
        self.live_dir = self.tmp / "live_clients"
        self.backup_dir = self.tmp / "backups"
        self.raddb = self.tmp / "raddb"
        self.state_file = self.tmp / "state/reconciler.json"
        self.desired_file = self.desired_dir / "per-nas-clients.conf"
        self.desired_dir.mkdir(mode=0o700)
        self.live_dir.mkdir(mode=0o700)
        self.backup_dir.mkdir(mode=0o700)
        make_minimal_raddb(self.raddb, self.live_dir)

    def tearDown(self) -> None:
        shutil.rmtree(self.tmp, ignore_errors=True)

    def write_cfg(self, reload_cmd=None, probe_cmd=None) -> Path:
        cfg_path = self.tmp / "cfg.json"
        cfg = {
            "desired_file": str(self.desired_file),
            "live_clients_dir": str(self.live_dir),
            "backup_dir": str(self.backup_dir),
            "freeradius_config_dir": str(self.raddb),
            "freeradius_binary": FREERADIUS_BIN,
            "state_file": str(self.state_file),
            "reload_cmd": reload_cmd,
            "probe_cmd": probe_cmd,
        }
        cfg_path.write_text(json.dumps(cfg), encoding="utf-8")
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

    def test_valid_config_staged_without_reload_stays_runtime_unverified(self) -> None:
        if not Path(FREERADIUS_BIN).exists():
            self.skipTest("freeradius binary not installed")
        self.desired_file.write_text(
            'client nas_one {\n    ipaddr = 10.250.1.10/32\n    secret = "SyntheticSecretAlpha"\n}\n',
            encoding="utf-8",
        )
        cfg = self.write_cfg(reload_cmd=None, probe_cmd=None)
        res = self.run_rec(cfg)
        self.assertEqual(res.returncode, 0, res.stdout + res.stderr)
        state = json.loads(self.state_file.read_text(encoding="utf-8"))
        self.assertEqual(state["apply_state"], "STAGED_VALIDATED_NO_HOST_RELOAD")
        self.assertTrue(state["binary_validated"])
        self.assertFalse(state["runtime_verified"])
        self.assertEqual(os.stat(self.live_dir).st_mode & 0o777, 0o750)
        self.assertEqual(os.stat(self.live_dir / "per-nas-clients.conf").st_mode & 0o777, 0o640)
        self.assertEqual(os.stat(self.backup_dir).st_mode & 0o777, 0o700)

    def test_symlink_desired_file_rejected(self) -> None:
        if not Path(FREERADIUS_BIN).exists():
            self.skipTest("freeradius binary not installed")
        real_file = self.tmp / "outside.conf"
        real_file.write_text('client sym {\n    ipaddr = 10.250.1.99/32\n    secret = "SymlinkSecret"\n}\n', encoding="utf-8")
        os.symlink(real_file, self.desired_file)
        cfg = self.write_cfg(reload_cmd=["/bin/true"], probe_cmd=["/bin/true"])
        res = self.run_rec(cfg)
        self.assertNotEqual(res.returncode, 0)
        self.assertFalse((self.live_dir / "per-nas-clients.conf").exists())

    def test_valid_apply_idempotent_noop_bad_parser_rollback_and_reload_failure_hold(self) -> None:
        if not Path(FREERADIUS_BIN).exists():
            self.skipTest("freeradius binary not installed")
        good_v1 = 'client nas_v1 {\n    ipaddr = 10.250.1.10/32\n    secret = "SyntheticSecretV1"\n}\n'
        self.desired_file.write_text(good_v1, encoding="utf-8")
        cfg = self.write_cfg(reload_cmd=["/bin/true"], probe_cmd=["/bin/true"])

        # 1. Valid apply -> VERIFIED + runtime_verified=True
        r1 = self.run_rec(cfg)
        self.assertEqual(r1.returncode, 0, r1.stdout + r1.stderr)
        s1 = json.loads(self.state_file.read_text(encoding="utf-8"))
        self.assertEqual(s1["apply_state"], "VERIFIED")
        self.assertTrue(s1["runtime_verified"])

        # 2. Idempotent repeat -> NOOP
        r2 = self.run_rec(cfg)
        self.assertEqual(r2.returncode, 0)
        self.assertIn("FREERADIUS_RECONCILE_NOOP", r2.stdout)

        # 3. Bad syntax -> real freeradius -CX rejects, restores good_v1, leaks zero secrets
        bad_secret = os.urandom(24).hex()
        self.desired_file.write_text(f'client broken {{\n    secret = "{bad_secret}"\n    unclosed\n', encoding="utf-8")
        r3 = self.run_rec(cfg)
        self.assertEqual(r3.returncode, 1)
        self.assertNotIn(bad_secret, r3.stdout + r3.stderr)
        self.assertEqual((self.live_dir / "per-nas-clients.conf").read_text(encoding="utf-8"), good_v1)
        s3 = json.loads(self.state_file.read_text(encoding="utf-8"))
        self.assertEqual(s3["apply_state"], "ROLLED_BACK")
        self.assertFalse(s3["runtime_verified"])

        # 4. Reload failure where rollback reload ALSO fails -> ROLLBACK_HOLD_ALERT (exit 78)
        good_v2 = 'client nas_v2 {\n    ipaddr = 10.250.1.11/32\n    secret = "SyntheticSecretV2"\n}\n'
        self.desired_file.write_text(good_v2, encoding="utf-8")
        cfg_fail = self.write_cfg(reload_cmd=["/bin/false"], probe_cmd=["/bin/true"])
        r4 = self.run_rec(cfg_fail)
        self.assertEqual(r4.returncode, 78)
        s4 = json.loads(self.state_file.read_text(encoding="utf-8"))
        self.assertEqual(s4["apply_state"], "ROLLBACK_HOLD_ALERT")
        self.assertFalse(s4["runtime_verified"])

        # 5. Subsequent run stays held (exit 78) until operator clears hold
        r5 = self.run_rec(cfg)
        self.assertEqual(r5.returncode, 78)


    def test_rejects_0644_config_symlink_lock_and_non_allowlisted_binary(self) -> None:
        self.desired_file.write_text('client nas_x {\n    ipaddr = 10.250.1.50/32\n    secret = "SecretX"\n}\n', encoding="utf-8")

        # 0644 config rejected
        cfg = self.write_cfg(reload_cmd=None, probe_cmd=None)
        os.chmod(cfg, 0o644)
        res_perm = self.run_rec(cfg, allow_test_bins=False)
        self.assertEqual(res_perm.returncode, 2)
        self.assertIn("FREERADIUS_RECONCILE_CONFIG_INSECURE_PERMS", res_perm.stderr)

        # Non-allowlisted reload binary rejected
        cfg_bad = self.write_cfg(reload_cmd=["/bin/sh", "-c", "id"], probe_cmd=["/usr/bin/systemctl"])
        res_bin = self.run_rec(cfg_bad, allow_test_bins=False)
        self.assertEqual(res_bin.returncode, 2)
        self.assertIn("UNTRUSTED_COMMAND_BINARY", res_bin.stderr)

        # Symlink lock rejected
        outside = self.tmp / "outside.lock"
        outside.write_text("", encoding="utf-8")
        lock_path = self.backup_dir / ".reconciler.lock"
        lock_path.unlink(missing_ok=True)
        os.symlink(outside, lock_path)
        cfg_ok = self.write_cfg(reload_cmd=None, probe_cmd=None)
        res_lock = self.run_rec(cfg_ok, allow_test_bins=False)
        self.assertEqual(res_lock.returncode, 2)
        self.assertIn("UNSAFE_SYMLINK_LOCK_FILE", res_lock.stderr)


if __name__ == "__main__":
    unittest.main()
