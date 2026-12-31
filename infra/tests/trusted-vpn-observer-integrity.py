#!/usr/bin/env python3
"""Integrity tests for infra/scripts/trusted-vpn-observer.py (PATCH-002 / DEBUG-002)."""

from __future__ import annotations

import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "infra" / "scripts" / "trusted-vpn-observer.py"


class TrustedVpnObserverIntegrityTest(unittest.TestCase):
    def _run(self, secret_path: Path) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            [
                sys.executable,
                str(SCRIPT),
                "--secret-file",
                str(secret_path),
                "--router-id",
                "1",
                "--nas-vpn-ip",
                "10.250.1.10",
                "--peer-generation-sha256",
                "a" * 64,
                "--monotonic-sequence",
                "1",
                "--inventory-complete",
            ],
            capture_output=True,
            text=True,
            check=False,
        )

    def test_rejects_world_readable_0644_secret(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            p = Path(tmp) / "secret"
            p.write_text("x" * 32 + "\n", encoding="utf-8")
            os.chmod(p, 0o644)
            res = self._run(p)
            self.assertNotEqual(res.returncode, 0)
            self.assertIn("INVALID_SECRET_FILE", res.stderr)

    def test_rejects_group_readable_0640_secret(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            p = Path(tmp) / "secret"
            p.write_text("x" * 32 + "\n", encoding="utf-8")
            os.chmod(p, 0o640)
            res = self._run(p)
            self.assertNotEqual(res.returncode, 0)
            self.assertIn("INVALID_SECRET_FILE", res.stderr)

    def test_rejects_symlink_secret(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            real = Path(tmp) / "real_secret"
            real.write_text("x" * 32 + "\n", encoding="utf-8")
            os.chmod(real, 0o600)
            link = Path(tmp) / "link_secret"
            os.symlink(real, link)
            res = self._run(link)
            self.assertNotEqual(res.returncode, 0)
            self.assertIn("INVALID_SECRET_FILE", res.stderr)

    def test_rejects_16_byte_secret(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            p = Path(tmp) / "short_secret"
            p.write_text("a" * 16 + "\n", encoding="utf-8")
            os.chmod(p, 0o600)
            res = self._run(p)
            self.assertNotEqual(res.returncode, 0)
            self.assertIn("WEAK_HMAC_SECRET", res.stderr)

    def test_accepts_0600_32_byte_secret(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            p = Path(tmp) / "good_secret"
            p.write_text("s" * 32 + "\n", encoding="utf-8")
            os.chmod(p, 0o600)
            res = self._run(p)
            self.assertEqual(res.returncode, 0, msg=res.stderr)
            out = json.loads(res.stdout)
            self.assertEqual(out["source"], "TRUSTED_HOST_VPN_COLLECTOR")
            self.assertEqual(len(out["hmac_sha256"]), 64)


if __name__ == "__main__":
    unittest.main()
