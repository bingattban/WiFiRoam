#!/usr/bin/env python3
"""Isolated signature, digest and archive safety tests. CI keys are ephemeral, never release authority."""
import argparse
import hashlib
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tarfile
import tempfile
import unittest

SCRIPT = Path(__file__).resolve().parents[1] / "scripts" / "verify-release-artifact.py"
if not SCRIPT.is_file():
    SCRIPT = Path(__file__).with_name("verify-release-artifact.py")  # standalone local drafting
SHA = "a" * 40
TAG = "v1.0.0-alpha.2"
REQUIRED = [
    "Dockerfile", ".dockerignore", "compose.yaml", "docker-compose.prod.yml", ".env.example",
    "install.sh", "update.sh", "backup.sh", "restore.sh", "rollback.sh", "healthcheck.sh",
    "backend/composer.json", "backend/composer.lock", "backend/artisan", "frontend/package.json",
    "frontend/package-lock.json", "frontend/src/main.ts", "frontend/dist/index.html",
    "infra/docker/php/Dockerfile", "infra/docker/nginx/Dockerfile", "hotspot-templates.sha256",
    "INSTALL.md", "UPGRADE.md", "LICENSE",
    "DEPLOYMENT.md", "RECOVERY.md", "NOTICE",
    "infra/scripts/install-ubuntu.sh", "infra/scripts/validate-env.sh",
    "infra/scripts/healthcheck.sh", "infra/scripts/host-updater.py",
    "infra/scripts/backup-mariadb.sh", "infra/scripts/backup-recovery-bundle.sh",
    "infra/scripts/restore-mariadb.sh", "infra/scripts/restore-mariadb-pitr.sh",
    "infra/scripts/lib-backup-crypto.sh", "infra/scripts/recovery-binlog-chain.py",
    "infra/scripts/verify-backup.sh", "infra/scripts/ship-mariadb-binlogs.sh",
    "infra/freeradius/prod/clients.conf", "infra/freeradius/prod/mods-enabled/rest",
    "infra/freeradius/prod/sites-enabled/wifi-roam",
]


class Harness:
    def __init__(self, root):
        self.root = root
        self.stage = root / "stage"
        self.stage.mkdir(mode=0o700)
        self.private = root / "test.key"
        self.public = root / "test.pub"
        self.manifest = root / "manifest.json"
        self.signature = root / "manifest.sig"
        self.archive = root / "fixture.tar.gz"
        subprocess.run(["openssl", "genpkey", "-algorithm", "RSA", "-pkeyopt", "rsa_keygen_bits:2048",
                        "-out", str(self.private)], check=True, capture_output=True)
        subprocess.run(["openssl", "pkey", "-in", str(self.private), "-pubout", "-out", str(self.public)],
                       check=True, capture_output=True)

    def build(self, extra=None, missing=None, empty=None, non_executable=None):
        with tarfile.open(self.archive, "w:gz") as package:
            for name in REQUIRED:
                if name == missing:
                    continue
                data = b"" if name == empty else b"isolated test fixture\n"
                entry = tarfile.TarInfo(name)
                if name.endswith(".sh") and name != non_executable:
                    entry.mode = 0o755
                entry.size = len(data)
                package.addfile(entry, io.BytesIO(data))
            if extra is not None:
                entry = tarfile.TarInfo(extra[0])
                entry.type = extra[1]
                if entry.issym() or entry.islnk():
                    entry.linkname = "/tmp/forbidden"
                package.addfile(entry, io.BytesIO(b"") if entry.isreg() else None)

    def sign(self, sha=SHA, **overrides):
        data = {
            "schema": 1, "repository": "https://github.com/bingattban/WiFiRoam",
            "version": TAG[1:], "release_tag": TAG, "source_sha": sha,
            "artifact_sha256": hashlib.sha256(self.archive.read_bytes()).hexdigest(),
            "artifact_size": self.archive.stat().st_size,
        }
        data.update(overrides)
        self.manifest.write_text(json.dumps(data), encoding="utf-8")
        subprocess.run(["openssl", "dgst", "-sha256", "-sign", str(self.private),
                        "-out", str(self.signature), str(self.manifest)], check=True, capture_output=True)

    def invoke(self, stage=False, sha=SHA, tag=TAG):
        return subprocess.run([sys.executable, str(SCRIPT), "--release-tag", tag, "--source-sha", sha,
                               "--artifact", str(self.archive), "--manifest", str(self.manifest),
                               "--signature", str(self.signature), "--trust-key", str(self.public),
                               "--stage-dir", str(self.stage), "--stage" if stage else "--dry-run"],
                              capture_output=True, text=True, timeout=90)


class IntegrityTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory()
        cls.h = Harness(Path(cls.tmp.name))

    @classmethod
    def tearDownClass(cls):
        cls.tmp.cleanup()

    def setUp(self):
        self.h.build()
        self.h.sign()

    def reject(self, code, **kwargs):
        result = self.h.invoke(**kwargs)
        self.assertNotEqual(result.returncode, 0, result.stdout)
        self.assertIn(code, result.stderr)
        self.assertNotIn("UPDATE_ARTIFACT_STAGED_NOT_APPLIED", result.stdout)

    def test_verified_archive_and_no_overwrite(self):
        result = self.h.invoke()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("VERIFIED_ONLY", result.stdout)
        final = self.h.stage / (TAG + "-" + SHA)
        self.assertFalse(final.exists())
        result = self.h.invoke(stage=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("STAGED_NOT_APPLIED", result.stdout)
        self.assertTrue((final / "payload" / "frontend/dist/index.html").is_file())
        self.assertEqual((final / "payload" / "backend/artisan").stat().st_mode & 0o777, 0o600)
        self.reject("STAGE_ALREADY_EXISTS", stage=True)

    def test_changed_signed_manifest(self):
        self.h.manifest.write_text("{}", encoding="utf-8")
        self.reject("MANIFEST_SIGNATURE_INVALID")

    def test_changed_archive(self):
        with self.h.archive.open("ab") as out:
            out.write(b"x")
        self.reject("ARTIFACT_BYTES_MISMATCH")

    def test_wrong_source_and_repository(self):
        self.reject("SOURCE_SHA_MISMATCH", sha="b" * 40)
        self.h.sign(repository="https://untrusted.example")
        self.reject("UNTRUSTED_REPOSITORY")

    def test_wrong_tag(self):
        self.reject("RELEASE_TAG_MISMATCH", tag="v1.0.0-alpha.3")

    def test_unsafe_path_and_symlink(self):
        for path, member_type, code in [
            ("../escape", tarfile.REGTYPE, "ARCHIVE_PATH_INVALID"),
            ("/tmp/escape", tarfile.REGTYPE, "ARCHIVE_PATH_INVALID"),
            ("backend/link", tarfile.SYMTYPE, "ARCHIVE_UNSAFE_MEMBER_TYPE"),
            ("backend/link", tarfile.LNKTYPE, "ARCHIVE_UNSAFE_MEMBER_TYPE"),
            ("backend/.env", tarfile.REGTYPE, "ARCHIVE_FORBIDDEN_CONTENT"),
            ("backend/storage/app/freeradius/clients.d/per-nas-clients.conf", tarfile.REGTYPE, "ARCHIVE_FORBIDDEN_CONTENT"),
            ("backend/storage/app/freeradius/backups/per-nas-clients.conf.bak", tarfile.REGTYPE, "ARCHIVE_FORBIDDEN_CONTENT"),
            ("backend/storage/app/branding/overrides/logo.svg", tarfile.REGTYPE, "ARCHIVE_FORBIDDEN_CONTENT"),
            ("backend/artisan", tarfile.REGTYPE, "ARCHIVE_DUPLICATE_MEMBER"),
        ]:
            with self.subTest(path=path, member_type=member_type):
                self.h.build(extra=(path, member_type))
                self.h.sign()
                self.reject(code)

    def test_incomplete_release(self):
        for path in ("backend/artisan", "RECOVERY.md", "infra/scripts/restore-mariadb-pitr.sh",
                     "infra/scripts/host-updater.py", "infra/freeradius/prod/clients.conf"):
            with self.subTest(path=path):
                self.h.build(missing=path)
                self.h.sign()
                self.reject("ARCHIVE_REQUIRED_FILES_MISSING")

    def test_required_entrypoint_must_be_nonempty_and_executable(self):
        self.h.build(empty="infra/scripts/restore-mariadb-pitr.sh")
        self.h.sign()
        self.reject("ARCHIVE_REQUIRED_FILE_EMPTY")
        self.h.build(non_executable="infra/scripts/install-ubuntu.sh")
        self.h.sign()
        self.reject("ARCHIVE_ENTRYPOINT_NOT_EXECUTABLE")

    def test_world_writable_trust_key_refused(self):
        self.h.public.chmod(0o666)
        try:
            self.reject("TRUST_KEY_PERMISSIONS")
        finally:
            self.h.public.chmod(0o644)


class HostRollbackBoundaryTest(unittest.TestCase):
    def test_unqualified_rollback_cannot_execute_or_report_success(self):
        script = Path(__file__).resolve().parents[2] / "rollback.sh"
        with tempfile.TemporaryDirectory() as work:
            marker = Path(work) / "docker-called"
            fake_docker = Path(work) / "docker"
            fake_docker.write_text("#!/bin/sh\nprintf called > \"$ROLLBACK_TEST_MARKER\"\n", encoding="utf-8")
            fake_docker.chmod(0o700)
            env = dict(os.environ, PATH=work + os.pathsep + os.environ["PATH"],
                       ROLLBACK_TEST_MARKER=str(marker))
            for flags in [
                ["--mode", "image", "--target-tag", TAG, "--schema-compatible"],
                ["--mode", "schema-recovery", "--target-tag", TAG,
                 "--backup-file", str(Path(work) / "absent.sql.gz.enc"), "--approved-recovery"],
            ]:
                for dry_run in ([], ["--dry-run"]):
                    with self.subTest(flags=flags, dry_run=dry_run):
                        result = subprocess.run(["bash", str(script), *flags, *dry_run],
                                                capture_output=True, text=True, timeout=10, env=env)
                        self.assertEqual(result.returncode, 78, result.stdout + result.stderr)
                        self.assertIn("HOST_ROLLBACK_NOT_QUALIFIED", result.stderr)
                        self.assertEqual(result.stdout, "")
                        self.assertFalse(marker.exists())


def actual_artifact(archive, sha):
    # This tests the real CI package layout; the ephemeral signature has no production authority.
    with tempfile.TemporaryDirectory() as work:
        h = Harness(Path(work))
        h.archive = Path(archive).resolve()
        h.sign(sha=sha)
        result = h.invoke(sha=sha)
        if result.returncode:
            print(result.stderr.strip(), file=sys.stderr)
            return result.returncode
        print("RELEASE_PACKAGE_LAYOUT_AND_SIGNATURE_LAB_PASS (ephemeral key; not a production signature)")
        return 0


if __name__ == "__main__":
    os.umask(0o077)
    if len(sys.argv) > 1 and sys.argv[1] == "--actual":
        parser = argparse.ArgumentParser()
        parser.add_argument("--actual", required=True)
        parser.add_argument("--sha", required=True)
        args = parser.parse_args()
        sys.exit(actual_artifact(args.actual, args.sha))
    unittest.main(verbosity=2)
