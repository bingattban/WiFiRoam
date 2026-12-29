#!/usr/bin/env python3
"""Narrow signed-release executor. Run as the dedicated Docker host operator, never in the web container."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import tempfile
import fcntl

APP = ("app", "worker", "queue-reports", "scheduler")
SERVICES = (*APP, "nginx")
EDGE = ("nginx", "freeradius", "worker", "queue-reports", "scheduler")
HEX40 = re.compile(r"[a-f0-9]{40}\Z")
HEX64 = re.compile(r"[a-f0-9]{64}\Z")
VERSION = re.compile(r"[0-9]+\.[0-9]+\.[0-9]+(?:-[A-Za-z0-9.-]+)?\Z")
VERIFY = Path(__file__).resolve().with_name("verify-release-artifact.py")


class Blocked(Exception):
    pass


def require(condition, code):
    if not condition:
        raise Blocked(code)


def protected(path, directory=False):
    path = Path(path)
    require(path.is_absolute() and not path.is_symlink(), "PROTECTED_PATH_REQUIRED")
    st = path.lstat()
    require(st.st_uid == os.geteuid() and not st.st_mode & 0o077, "PRIVATE_OWNER_PATH_REQUIRED")
    require(stat.S_ISDIR(st.st_mode) if directory else stat.S_ISREG(st.st_mode), "WRONG_PATH_TYPE")
    return path


def atomic(path, obj):
    fd, tmp = tempfile.mkstemp(dir=path.parent, prefix=".wr-")
    try:
        with os.fdopen(fd, "w") as out:
            json.dump(obj, out, sort_keys=True)
            out.flush()
            os.fsync(out.fileno())
        os.replace(tmp, path)
        dfd = os.open(path.parent, os.O_DIRECTORY)
        try:
            os.fsync(dfd)
        finally:
            os.close(dfd)
    finally:
        if os.path.exists(tmp):
            os.unlink(tmp)


def read_json(path):
    return json.loads(path.read_text())


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def tree_digest(path):
    h = hashlib.sha256()
    for f in sorted(path.rglob("*"), key=lambda f: str(f.relative_to(path))):
        require(not f.is_symlink(), "UNEXPECTED_SOURCE_LINK")
        if f.is_file():
            h.update(str(f.relative_to(path)).encode() + b"\0" + bytes.fromhex(digest(f)))
    return h.hexdigest()


def call(args, *, input=None, timeout=120, cwd=None, env=None):
    p = subprocess.run(args, input=input, capture_output=True, timeout=timeout, cwd=cwd, env=env)
    if p.returncode:
        # No env values, arbitrary script output or credentials reach service logs.
        raise Blocked("HOST_COMMAND_FAILED")
    return p.stdout.decode().strip()


def release_summary(release):
    if release is None:
        return None
    return {k: release[k] for k in ("version", "source_sha", "artifact_sha256")}


def version_parts(version):
    base, _, pre = version.partition("-")
    return tuple(map(int, base.split("."))), not bool(pre), tuple((0, int(x)) if x.isdigit() else (1, x) for x in pre.split("."))


class Host:
    def __init__(self, config):
        cfg = read_json(protected(config))
        self.root = protected(cfg["state_dir"], True)
        self.inbox = protected(cfg["inbox"], True)
        self.app_env = protected(cfg["app_env"])
        self.db_env = protected(cfg["db_env"])
        self.key = protected(cfg["backup_key"])
        self.trust = protected(cfg["trust_key"])
        self.project = cfg["compose_project"]
        require(re.fullmatch(r"[a-z0-9][a-z0-9_-]{0,63}", self.project), "INVALID_PROJECT")
        self.statefile = self.root / "state.json"
        self.releases = self.root / "releases"
        self.releases.mkdir(mode=0o700, exist_ok=True)
        protected(self.releases, True)
        self.conf = cfg
        self.env = {k: v for k, v in os.environ.items() if not k.startswith(("DOCKER_", "COMPOSE_", "WIFI_ROAM_", "RADIUS_", "WG_"))}
        self.env.update(WIFI_ROAM_APP_ENV_FILE=str(self.app_env), WIFI_ROAM_DB_ENV_FILE=str(self.db_env))
        # Explicit local context: do not operate remote Docker engines.
        self.docker = ["docker", "--host", "unix:///var/run/docker.sock"]
        call(self.docker + ["info"], env=self.env, timeout=30)

    def save(self):
        atomic(self.statefile, self.state)

    def verify_release(self, name):
        directory = protected(self.inbox / name, True)
        manifest = protected(directory / "manifest.json")
        signature = protected(directory / "manifest.sig")
        archive = protected(directory / "release.tar.gz")
        m = read_json(manifest)
        version, sha = m.get("version", ""), m.get("source_sha", "")
        require(isinstance(version, str) and VERSION.fullmatch(version) and len(version) <= 32 and isinstance(sha, str) and HEX40.fullmatch(sha), "INVALID_RELEASE_ID")
        final = self.releases / (version + "-" + sha)
        # Reverify trust and exact archive bytes on every use, including a previously staged candidate.
        with tempfile.TemporaryDirectory(dir=self.root) as work:
            stage = Path(work) / "stage"
            stage.mkdir(mode=0o700)
            call([sys.executable, str(VERIFY), "--release-tag", "v" + version, "--source-sha", sha,
                  "--artifact", str(archive), "--manifest", str(manifest), "--signature", str(signature),
                  "--trust-key", str(self.trust), "--stage-dir", str(stage), "--stage"], timeout=180)
            verified = stage / ("v" + version + "-" + sha)
            signed = read_json(verified / "manifest.json")
            if final.exists():
                # Reuse only byte-identical verified release directories, not a mutable source checkout.
                protected(final, True)
                require(digest(final / "release.tar.gz") == signed["artifact_sha256"]
                        and tree_digest(final / "payload") == tree_digest(verified / "payload"), "STAGED_RELEASE_CHANGED")
            else:
                os.rename(verified, final)
        payload = final / "payload"
        return {**release_summary(signed), "root": str(payload), "migrations": tree_digest(payload / "backend/database/migrations")}

    def override(self, release, images):
        root = self.root / ("compose-" + release["source_sha"] + ".json")
        atomic(root, {"services": {s: {"image": images[s], "pull_policy": "never"} for s in SERVICES}})
        return root

    def dc(self, release, *args, override=None, timeout=120, input=None):
        root = Path(release["root"])
        params = self.docker + ["compose", "-p", self.project, "--project-directory", str(root),
                                "--env-file", str(self.app_env), "-f", str(root / "compose.yaml")]
        if override:
            params += ["-f", str(override)]
        return call(params + list(args), cwd=root, input=input, env=self.env, timeout=timeout)

    def command(self, release, action, run=None, payload=None, timeout=120):
        args = ["exec", "-T", "app", "php", "artisan", "wifi-roam:host-update", action]
        if run:
            args += ["--run=" + run]
        value = self.dc(release, *args, input=payload, timeout=timeout)
        return json.loads(value.splitlines()[-1])

    def inspect(self, release, service):
        cid = self.dc(release, "ps", "-q", service)
        require(re.fullmatch(r"[a-f0-9]{12,64}", cid), "SERVICE_NOT_RUNNING")
        return json.loads(call(self.docker + ["inspect", cid], env=self.env))[0]

    def image_ids(self, release):
        return {s: self.inspect(release, s)["Image"] for s in SERVICES}

    def volume_ids(self, release):
        return {s: sorted(m["Name"] for m in self.inspect(release, s)["Mounts"] if m["Type"] == "volume")
                for s in ("app", "mariadb", "freeradius")}

    def tag(self, release, ids):
        tags = {}
        for service, iid in ids.items():
            require(re.fullmatch(r"sha256:[a-f0-9]{64}", iid), "INVALID_IMAGE_ID")
            tag = "wifi-roam-local/" + self.project.replace("_", "-") + "-" + service + ":" + release["source_sha"]
            call(self.docker + ["tag", iid, tag], env=self.env)
            tags[service] = tag
        return tags

    def verify_running(self, release):
        require(self.image_ids(release) == release["ids"], "RUNNING_IMAGE_ID_MISMATCH")
        require(self.volume_ids(release) == self.state["volumes"], "PERSISTENT_VOLUME_CHANGED")
        for s in (*SERVICES, "mariadb", "freeradius"):
            obj = self.inspect(release, s)
            require(obj["State"]["Running"], "SERVICE_NOT_RUNNING")
        call(["curl", "--fail", "--silent", "--max-time", "10", "http://127.0.0.1:8080/api/v1/health/ready"], timeout=20)
        self.dc(release, "exec", "-T", "app", "php", "artisan", "wifi-roam:verify-recovery-state", timeout=180)

    def enroll(self):
        require(not self.statefile.exists(), "ALREADY_ENROLLED")
        active = self.verify_release("initial")
        # Enrollment is explicitly performed by the operator on a signed release already installed
        # from this exact extracted source directory. Do not adopt arbitrary existing project roots.
        installed = protected(self.conf["installed_root"], True)
        require(tree_digest(installed / "backend/app") == tree_digest(Path(active["root"]) / "backend/app")
                and tree_digest(installed / "backend/database/migrations") == active["migrations"]
                and digest(installed / "compose.yaml") == digest(Path(active["root"]) / "compose.yaml"), "INITIAL_SOURCE_MISMATCH")
        active["root"] = str(installed)
        for folder in ("config", "routes", "database"):
            require(tree_digest(installed / "backend" / folder) == tree_digest(Path(self.releases / (active["version"] + "-" + active["source_sha"]) / "payload/backend" / folder)), "INITIAL_SOURCE_MISMATCH")
        # Compare the actual app container's source bytes, not an environment version label.
        for folder in ("app", "config", "routes", "database"):
            php = (r'chdir($argv[1]); $files=[]; foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(".", FilesystemIterator::SKIP_DOTS)) as $f){if($f->isFile()){$files[]=substr($f->getPathname(),2);}} sort($files,SORT_STRING); $h=hash_init("sha256"); foreach($files as $f){hash_update($h,$f."\0".hash_file("sha256",$f,true));} echo hash_final($h);')
            observed = self.dc(active, "exec", "-T", "app", "php", "-r", php, folder)
            require(observed == tree_digest(installed / "backend" / folder), "INITIAL_CONTAINER_SOURCE_MISMATCH")
        for service in SERVICES:
            obj = self.inspect(active, service)
            require(obj["Config"]["Labels"].get("com.docker.compose.project.working_dir") == str(installed), "INITIAL_PROJECT_ROOT_MISMATCH")
        active["ids"] = self.image_ids(active)
        active["tags"] = self.tag(active, active["ids"])
        self.state = {"active": active, "previous": None, "volumes": self.volume_ids(active), "inflight": None}
        self.verify_running(active)
        require("Pending" not in self.dc(active, "exec", "-T", "app", "php", "artisan", "migrate:status", "--no-ansi"), "INITIAL_MIGRATIONS_PENDING")
        self.save()
        print("HOST_ENROLLMENT_VERIFIED")

    def build(self, candidate):
        # Immutable per-release image names: retain old actual image IDs; never overwrite live tags.
        tags = {s: "wifi-roam-local/" + self.project.replace("_", "-") + "-" + ("app" if s in APP else s) + ":" + candidate["source_sha"] for s in SERVICES}
        override = self.override(candidate, tags)
        self.dc(candidate, "build", "app", "nginx", override=override, timeout=1500)
        ids = {s: call(self.docker + ["image", "inspect", "--format", "{{.Id}}", tags[s]], env=self.env) for s in SERVICES}
        candidate["tags"], candidate["ids"] = tags, ids

    def root_sql(self, release, statement):
        # Fixed host operations only; root authenticates at the local DB socket.
        return self.dc(release, "exec", "-T", "mariadb", "sh", "-ec",
                       'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb --protocol=socket --user=root -N -B -e "$1"',
                       "sh", statement)

    def durable_binlog(self, release):
        # Use the named MariaDB variables with explicit boolean normalization,
        # not CONCAT of differently typed system variables.
        observed = self.root_sql(release, "SELECT COUNT(*) FROM information_schema.GLOBAL_VARIABLES WHERE "
                                 "(VARIABLE_NAME='LOG_BIN' AND UPPER(VARIABLE_VALUE) IN ('ON','1')) OR "
                                 "(VARIABLE_NAME='BINLOG_FORMAT' AND UPPER(VARIABLE_VALUE)='ROW') OR "
                                 "(VARIABLE_NAME='BINLOG_ROW_IMAGE' AND UPPER(VARIABLE_VALUE)='FULL') OR "
                                 "(VARIABLE_NAME='SYNC_BINLOG' AND VARIABLE_VALUE='1');")
        return observed == "4"

    def trigger_ddl_policy(self, release):
        return self.root_sql(release, "SELECT CASE WHEN UPPER(VARIABLE_VALUE) IN ('OFF','0') THEN 'CLOSED' "
                             "WHEN UPPER(VARIABLE_VALUE) IN ('ON','1') THEN 'OPEN' ELSE 'UNKNOWN' END "
                             "FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME='LOG_BIN_TRUST_FUNCTION_CREATORS';")

    def set_trigger_ddl_policy(self, release, enabled):
        value = int(enabled)
        self.root_sql(release, f"SET GLOBAL log_bin_trust_function_creators={value};")
        require(self.trigger_ddl_policy(release) == ("OPEN" if enabled else "CLOSED"), "TRIGGER_DDL_POLICY_VERIFICATION_FAILED")

    def migrate_with_binlog(self, release, override):
        pending = self.state["inflight"]
        require(pending is not None and self.edge_stopped(release), "MIGRATION_EDGE_NOT_STOPPED")
        require(self.trigger_ddl_policy(release) == "CLOSED", "TRIGGER_DDL_POLICY_NOT_CLOSED")
        # Record the temporary exception before enabling it. An interruption
        # may close this policy on the next invocation, but never resume DDL.
        pending["trigger_ddl_window_open"] = True
        self.save()
        try:
            self.set_trigger_ddl_policy(release, True)
            self.dc(release, "run", "--rm", "--no-deps", "--pull", "never", "app", "php", "artisan", "migrate", "--force", override=override, timeout=600)
        finally:
            self.set_trigger_ddl_policy(release, False)
            pending["trigger_ddl_window_open"] = False
            self.save()

    def activate(self, release, migrate):
        override = self.override(release, release["tags"])
        if migrate:
            # Append-only trigger DDL needs a bounded policy exception on MariaDB
            # with binlogging; identical migration sets do not execute any DDL.
            if release["migrations"] != self.state["active"]["migrations"]:
                self.migrate_with_binlog(release, override)
            else:
                self.dc(release, "run", "--rm", "--no-deps", "--pull", "never", "app", "php", "artisan", "migrate", "--force", override=override, timeout=600)
        self.dc(release, "up", "-d", "--no-build", "--no-deps", "--force-recreate", "--wait", "--wait-timeout", "180", *SERVICES, override=override, timeout=240)
        # FreeRADIUS uses the unchanged central config and persistent volume; never publish router pages.
        self.dc(release, "start", "freeradius", timeout=60)
        self.verify_running(release)

    def edge_stopped(self, release):
        # Observe every project edge service, including restarting/paused containers.
        ids = self.dc(release, "ps", "--all", "-q", *EDGE).splitlines()
        if not ids:
            return False
        for cid in ids:
            require(re.fullmatch(r"[a-f0-9]{12,64}", cid), "INVALID_EDGE_CONTAINER_ID")
            obj = json.loads(call(self.docker + ["inspect", cid], env=self.env))[0]
            if obj["State"]["Status"] not in ("created", "exited", "dead"):
                return False
        return True

    def recovery_status(self):
        """Read protected host evidence, never restore a database or release a grant hold."""
        self.state = read_json(protected(self.statefile))
        pending = self.state.get("inflight")
        if pending is None:
            print(json.dumps({"state": "NO_INTERRUPTED_HOST_OPERATION"}))
            return
        # Do not expose local paths, credentials, image build output or the backup key.
        result = {k: pending[k] for k in (
            "run", "phase", "operation", "from_release", "target_release",
            "from_migrations", "target_migrations", "backup",
            "edge_shutdown_verified", "recovery_required", "application_failure_recorded", "trigger_ddl_window_open",
        ) if k in pending}
        try:
            result["edge_stopped_now"] = self.edge_stopped(self.state["active"])
        except (Blocked, OSError, ValueError, KeyError, subprocess.SubprocessError):
            result["edge_stopped_now"] = None
        result["automatic_resume_allowed"] = False
        print(json.dumps(result, sort_keys=True))

    def run(self):
        self.state = read_json(protected(self.statefile))
        active, previous = self.state["active"], self.state["previous"]
        pending = self.state["inflight"]
        if pending is not None and pending.get("trigger_ddl_window_open") is True:
            # Fail-closed cleanup only. Never resume a migration or restart edge.
            self.set_trigger_ddl_policy(active, False)
            pending["trigger_ddl_window_open"] = False
            self.save()
        require(pending is None, "INTERRUPTED_RUN_REQUIRES_HOST_REVIEW")
        require(self.trigger_ddl_policy(active) == "CLOSED", "TRIGGER_DDL_POLICY_NOT_CLOSED")
        self.verify_running(active)
        require("Pending" not in self.dc(active, "exec", "-T", "app", "php", "artisan", "migrate:status", "--no-ansi"), "ACTIVE_MIGRATIONS_PENDING")
        candidate = None
        if (self.inbox / "candidate").exists():
            try:
                candidate = self.verify_release("candidate")
            except (Blocked, OSError, ValueError, KeyError):
                # An invalid incoming package never becomes selectable. Keep the healthy current deployment.
                print("HOST_CANDIDATE_REJECTED", file=sys.stderr)
            if candidate is not None and version_parts(candidate["version"]) <= version_parts(active["version"]):
                candidate = None
            if candidate is not None:
                require(candidate["source_sha"] != active["source_sha"], "SOURCE_ID_ALREADY_ACTIVE")
                a, b = Path(active["root"]), Path(candidate["root"])
                require(digest(a / "compose.yaml") == digest(b / "compose.yaml")
                        and tree_digest(a / "infra/freeradius/prod") == tree_digest(b / "infra/freeradius/prod"), "UNSUPPORTED_DEPLOYMENT_TOPOLOGY_CHANGE")
                # Append-only migration files; never edit/delete past migration files.
                for f in (a / "backend/database/migrations").glob("*.php"):
                    target = b / "backend/database/migrations" / f.name
                    require(target.is_file() and digest(f) == digest(target), "UNSUPPORTED_MIGRATION_HISTORY_CHANGE")
                require(version_parts(candidate["version"])[0][0] == version_parts(active["version"])[0][0], "UNSUPPORTED_MAJOR_UPGRADE")
        rollback = previous if previous and previous["migrations"] == active["migrations"] else None
        self.command(active, "publish", payload=json.dumps({"active": release_summary(active), "candidate": release_summary(candidate), "previous": release_summary(rollback)}).encode())
        job = self.command(active, "claim")
        if not job:
            return
        run = job["run_uuid"]
        require(re.fullmatch(r"[a-f0-9-]{36}", run), "INVALID_RUN_ID")
        target = candidate if job["operation"] == "UPDATE" else rollback if job["operation"] == "IMAGE_ROLLBACK" else None
        self.state["inflight"] = {
            "run": run, "phase": "claimed", "operation": job["operation"],
            "from_release": release_summary(active), "target_release": release_summary(target),
            "from_migrations": active["migrations"],
            "target_migrations": target["migrations"] if target else None,
        }
        self.save()
        engaged = False
        switched = False
        receipt_started = False
        try:
            require(target and all(job[k] == target[k] for k in ("version", "source_sha", "artifact_sha256")), "REQUEST_NOT_IN_VERIFIED_CATALOG")
            if job["operation"] == "UPDATE":
                self.build(target)
            self.command(active, "engage", run)
            engaged = True
            self.state["inflight"]["phase"] = "held"
            self.save()
            self.dc(active, "stop", "-t", "45", *EDGE, timeout=180)
            # Drain actual accounting and use the existing encrypted/verified snapshot service.
            proof = self.command(active, "backup", run, self.key.read_bytes(), timeout=900)
            require(HEX64.fullmatch(proof["sha256"]) and re.fullmatch(r"[a-f0-9-]{36}", proof["snapshot_uuid"]),
                    "BACKUP_PROOF_MISSING")
            # Persist the verified backup identity independently of the database before
            # any DDL can commit; a later schema failure must never rewind this record.
            checkpoint = proof.get("checkpoint")
            if target["migrations"] != active["migrations"]:
                require(self.durable_binlog(active), "SCHEMA_UPDATE_REQUIRES_DURABLE_ROW_BINLOG")
                require(isinstance(checkpoint, dict)
                        and isinstance(checkpoint.get("file"), str)
                        and re.fullmatch(r"[A-Za-z0-9_.-]+bin\.[0-9]{1,18}", checkpoint["file"])
                        and type(checkpoint.get("position")) is int and checkpoint["position"] >= 4,
                        "SCHEMA_UPDATE_REQUIRES_AUTHENTICATED_BINLOG_CHECKPOINT")
            self.state["inflight"]["backup"] = {k: proof[k] for k in ("snapshot_uuid", "sha256")}
            self.state["inflight"]["backup"]["checkpoint"] = checkpoint
            self.state["inflight"]["phase"] = "activating"
            self.save()
            switched = True
            self.activate(target, job["operation"] == "UPDATE")
            # Successful execution is tied to actual image IDs, stable volumes and verified backup.
            result = "SUCCEEDED" if job["operation"] == "UPDATE" else "ROLLED_BACK"
            # Persist observed identity before permitting any grant-release receipt.
            self.state.update(active=target, previous=active)
            self.state["inflight"]["phase"] = "activated_receipt_pending"
            self.save()
            receipt_started = True
            self.command(target, "finish", run, json.dumps({"result": result, "healthy": True, "safe_to_release": True,
                         "source_sha": target["source_sha"], "image_ids": target["ids"], "backup_sha256": proof["sha256"]}).encode())
            self.state.update(active=target, previous=active, inflight=None)
            self.save()
            print("HOST_EXECUTION_" + result)
        except Exception:
            # The receipt may have released grants. Never automatically switch images after it starts.
            if receipt_started:
                print("HOST_UPDATE_RECEIPT_REQUIRES_REVIEW", file=sys.stderr)
                raise
            # No schema restore. A potentially changed schema requires a reviewed replay/recovery.
            # Only the preserved, demonstrably same-schema image set is eligible for automatic rollback.
            if switched and target["migrations"] != active["migrations"]:
                pending = self.state["inflight"]
                pending.update(phase="schema_recovery_required", recovery_required=True,
                               edge_shutdown_verified=False)
                self.save()
                try:
                    self.dc(target, "stop", "-t", "45", *EDGE, timeout=180)
                    pending["edge_shutdown_verified"] = self.edge_stopped(target)
                except Exception:
                    pass  # Unknown shutdown is not recovery proof; the grant hold remains in force.
                self.save()
                # Best-effort mirror to the application; the independent host record is
                # authoritative even if the partially migrated database is inaccessible.
                try:
                    self.command(active, "schema-failed", run)
                    pending["application_failure_recorded"] = True
                except Exception:
                    pending["application_failure_recorded"] = False
                self.save()
                print("HOST_UPDATE_HELD_FOR_SCHEMA_RECOVERY", file=sys.stderr)
                raise
            try:
                if engaged:
                    self.activate(active, False)
                else:
                    self.verify_running(active)
                self.state.update(active=active, previous=previous)
                self.state["inflight"]["phase"] = "reverted_receipt_pending"
                self.save()
                self.command(active, "finish", run, json.dumps({"result": "FAILED", "healthy": True,
                             "safe_to_release": engaged, "rolled_back": switched, "source_sha": active["source_sha"]}).encode())
                self.state["inflight"] = None
                self.save()
            except Exception:
                print("HOST_UPDATE_HELD_FOR_RECOVERY", file=sys.stderr)
                raise
            raise Blocked("HOST_UPDATE_FAILED_SAFELY")


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--config", type=Path, required=True)
    action = parser.add_mutually_exclusive_group()
    action.add_argument("--enroll", action="store_true")
    action.add_argument("--recovery-status", action="store_true")
    args = parser.parse_args()
    host = Host(args.config)
    lockfd = os.open(host.root / "execution.lock", os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(lockfd, "w") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        if args.enroll:
            host.enroll()
        elif args.recovery_status:
            host.recovery_status()
        else:
            host.run()


if __name__ == "__main__":
    try:
        main()
    except (Blocked, OSError, ValueError, KeyError, subprocess.SubprocessError) as exc:
        print("HOST_UPDATER_STOPPED: " + (str(exc) if isinstance(exc, Blocked) else "CHECK_PROTECTED_HOST_STATE"), file=sys.stderr)
        sys.exit(1)
