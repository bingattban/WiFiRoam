#!/usr/bin/env python3
"""Step 016 integrity tests: isolated FreshClam updater, signature freshness/permissions, and multipart/Dockerfile parity."""

from __future__ import annotations

import datetime
import importlib.util
import os
import stat
import tempfile
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]
SCRIPT_PATH = REPO_ROOT / "infra/scripts/clamav-signature-check.py"

spec = importlib.util.spec_from_file_location("clamav_signature_check", SCRIPT_PATH)
assert spec is not None and spec.loader is not None
checker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(checker)


class ClamAvUpdaterAndEvidenceIntegrityTest(unittest.TestCase):
    def test_dockerfile_and_compose_parity_and_php_limits(self) -> None:
        root_df = (REPO_ROOT / "Dockerfile").read_bytes()
        canon_df = (REPO_ROOT / "infra/docker/php/Dockerfile").read_bytes()
        self.assertEqual(root_df, canon_df, "Root and canonical Dockerfiles must stay identical")

        df_text = canon_df.decode("utf-8")
        for expected in (
            "clamav clamav-freshclam",
            "upload_max_filesize=5M",
            "post_max_size=64M",
            "max_file_uploads=11",
            "USER www-data",
        ):
            self.assertIn(expected, df_text)

        compose = (REPO_ROOT / "compose.yaml").read_bytes()
        prod_compose = (REPO_ROOT / "docker-compose.prod.yml").read_bytes()
        self.assertEqual(compose, prod_compose, "compose.yaml and docker-compose.prod.yml must stay identical")

    def test_isolated_clamav_updater_has_zero_app_secrets_or_storage_mounts(self) -> None:
        compose_text = (REPO_ROOT / "docker-compose.prod.yml").read_text(encoding="utf-8")
        start = compose_text.index("  clamav-updater:\n")
        end = compose_text.index("\nnetworks:\n", start)
        block = "\n".join(line for line in compose_text[start:end].splitlines() if not line.lstrip().startswith("#"))

        for required in (
            'profiles: ["clamav-updater"]',
            'restart: "no"',
            'user: "clamav:clamav"',
            "clamav_signatures:/var/lib/clamav",
            "./infra/clamav/freshclam.conf:/etc/clamav/wifi-roam-freshclam.conf:ro",
            "wifi_roam_edge",
            "cap_drop:",
            "- ALL",
            "no-new-privileges:true",
            "umask 022 && freshclam --config-file=/etc/clamav/wifi-roam-freshclam.conf --stdout",
        ):
            self.assertIn(required, block)

        for forbidden in (
            "env_file",
            "WIFI_ROAM_APP_ENV_FILE",
            "WIFI_ROAM_DB_ENV_FILE",
            "wifi_roam_internal",
            "app_storage_data",
            "backup.key",
            "mariadb",
            "freeradius",
        ):
            self.assertNotIn(forbidden, block, f"clamav-updater must not reference {forbidden}")

    def test_freshclam_conf_uses_official_mirror_only(self) -> None:
        conf = (REPO_ROOT / "infra/clamav/freshclam.conf").read_text(encoding="utf-8")
        self.assertIn("DatabaseMirror database.clamav.net", conf)
        self.assertIn("DNSDatabaseInfo current.cvd.clamav.net", conf)
        self.assertIn("DatabaseOwner clamav", conf)
        for forbidden in ("DatabaseCustomURL", "PrivateMirror"):
            self.assertNotIn(forbidden, conf)

    def test_nginx_64m_limit_scoped_strictly_to_two_evidence_upload_routes(self) -> None:
        nginx_conf = (REPO_ROOT / "infra/docker/nginx/default.conf").read_text(encoding="utf-8")
        self.assertIn("client_max_body_size 16m;", nginx_conf)
        self.assertIn("location = /api/v1/customer/wallet/recharge-requests {", nginx_conf)
        self.assertIn("location ~ ^/api/v1/customer/wallet/recharge-requests/[0-9]+/evidences$ {", nginx_conf)
        self.assertEqual(nginx_conf.count("client_max_body_size 64m;"), 3)

    def test_signature_checker_enforces_freshness_skew_and_nonroot_permissions(self) -> None:
        now = datetime.datetime(2026, 12, 31, 12, 0, 0, tzinfo=datetime.timezone.utc)
        with tempfile.TemporaryDirectory() as tmp:
            sig_dir = Path(tmp) / "clamav"
            sig_dir.mkdir(mode=0o755)
            os.chmod(sig_dir, 0o755)
            db_file = sig_dir / "daily.cld"
            db_file.write_bytes(b"ClamAV-VDB:test-fixture")
            os.chmod(db_file, 0o644)

            # 1. Fresh signature (2 days old) -> HEALTHY (0)
            code, payload = checker.evaluate_signatures(
                "ClamAV 1.0.7/27500/Tue Dec 29 12:00:00 2026\n", sig_dir, now_utc=now
            )
            self.assertEqual(code, 0)
            self.assertEqual(payload["status"], "HEALTHY")
            self.assertEqual(payload["db_version"], 27500)

            # 2. Aging signature (6 days old) -> WARN_AGE (10)
            code, payload = checker.evaluate_signatures(
                "ClamAV 1.0.7/27490/Fri Dec 25 12:00:00 2026\n", sig_dir, now_utc=now
            )
            self.assertEqual(code, 10)
            self.assertEqual(payload["status"], "WARN_AGE")

            # 3. Stale signature (8 days old) -> FAIL_STALE (2)
            code, payload = checker.evaluate_signatures(
                "ClamAV 1.0.7/27480/Wed Dec 23 11:00:00 2026\n", sig_dir, now_utc=now
            )
            self.assertEqual(code, 2)
            self.assertEqual(payload["status"], "FAIL_STALE")

            # 4. Future signature beyond +300s skew -> FAIL_STALE (2)
            code, payload = checker.evaluate_signatures(
                "ClamAV 1.0.7/27501/Thu Dec 31 12:10:00 2026\n", sig_dir, now_utc=now
            )
            self.assertEqual(code, 2)
            self.assertEqual(payload["status"], "FAIL_STALE")

            # 5. Missing/unverifiable version output -> FAIL_INVALID_OUTPUT (2)
            code, payload = checker.evaluate_signatures("ClamAV 1.0.7\n", sig_dir, now_utc=now)
            self.assertEqual(code, 2)
            self.assertEqual(payload["status"], "FAIL_INVALID_OUTPUT")

            # 6. Non-world-readable signature file (0600) -> FAIL_PERMISSIONS (3)
            os.chmod(db_file, 0o600)
            code, payload = checker.evaluate_signatures(
                "ClamAV 1.0.7/27500/Tue Dec 29 12:00:00 2026\n", sig_dir, now_utc=now
            )
            self.assertEqual(code, 3)
            self.assertEqual(payload["status"], "FAIL_PERMISSIONS")
            os.chmod(db_file, 0o644)

            # 7. Symlink inside signature directory -> FAIL_PERMISSIONS (3)
            symlink_path = sig_dir / "main.cvd"
            symlink_path.symlink_to("/etc/passwd")
            code, payload = checker.evaluate_signatures(
                "ClamAV 1.0.7/27500/Tue Dec 29 12:00:00 2026\n", sig_dir, now_utc=now
            )
            self.assertEqual(code, 3)
            self.assertEqual(payload["status"], "FAIL_PERMISSIONS")
            symlink_path.unlink()

            # 8. Dangling symlink passed as sig_dir -> FAIL_PERMISSIONS with 'must not be a symlink'
            dangling = Path(tmp) / "dangling-clamav"
            dangling.symlink_to(Path(tmp) / "does-not-exist")
            code, payload = checker.evaluate_signatures(
                "ClamAV 1.0.7/27500/Tue Dec 29 12:00:00 2026\n", dangling, now_utc=now
            )
            self.assertEqual(code, 3)
            self.assertEqual(payload["status"], "FAIL_PERMISSIONS")
            self.assertTrue(any("must not be a symlink" in e for e in payload["errors"]), payload["errors"])

            # 9. World-writable signature file (0666) -> FAIL_PERMISSIONS (3)
            os.chmod(db_file, 0o666)
            code, payload = checker.evaluate_signatures(
                "ClamAV 1.0.7/27500/Tue Dec 29 12:00:00 2026\n", sig_dir, now_utc=now
            )
            self.assertEqual(code, 3)
            self.assertEqual(payload["status"], "FAIL_PERMISSIONS")
            os.chmod(db_file, 0o644)

            # 10. 0-byte signature file -> FAIL_PERMISSIONS (3)
            empty_db = sig_dir / "bytecode.cld"
            empty_db.write_bytes(b"")
            os.chmod(empty_db, 0o644)
            code, payload = checker.evaluate_signatures(
                "ClamAV 1.0.7/27500/Tue Dec 29 12:00:00 2026\n", sig_dir, now_utc=now
            )
            self.assertEqual(code, 3)
            self.assertEqual(payload["status"], "FAIL_PERMISSIONS")
            empty_db.unlink()



if __name__ == "__main__":
    unittest.main()
