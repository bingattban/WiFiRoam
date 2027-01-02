#!/usr/bin/env bash
set -euo pipefail

# Wi-Fi Roam | تجوال واي فاي — Guarded Native MariaDB Binary Log Purge (Prompt 004 / G-000004)
# Policy reference: OD-20270102-BINLOG-RETENTION (ADR-013 PITR)
# - Default mode is strictly non-destructive (--dry-run).
# - Never deletes native MariaDB binlog files directly from disk; only issues
#   MariaDB native `PURGE BINARY LOGS TO '<validated_cutoff>';`.
# - Serialized with ship-mariadb-binlogs.sh via the shared flock lock file.
# - Fail-closed on any missing/expired/corrupt receipt, host mismatch, remote
#   readback error, unverified archive, held/overlapping snapshot anchor, active
#   replica dump thread, or concurrent binlog rotation.

MODE="dry-run"
for arg in "$@"; do
  case "${arg}" in
    --dry-run) MODE="dry-run" ;;
    --execute) MODE="execute" ;;
    *)
      echo "ERROR: Unknown argument: ${arg} (expected --dry-run or --execute)" >&2
      exit 2
      ;;
  esac
done

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_SOCKET="${DB_SOCKET:-}"
DB_USER="${DB_USER:-wifi_roam}"
DB_PASS="${DB_PASS:-}"

BINLOG_ARCHIVE_DIR="${BINLOG_ARCHIVE_DIR:-/var/backups/wifi-roam/binlog}"
GDRIVE_BINLOG_REMOTE="${GDRIVE_BINLOG_REMOTE:-}"
BACKUP_ENCRYPTION_KEY_FILE="${BACKUP_ENCRYPTION_KEY_FILE:-}"
BACKUP_ENCRYPTION_PASSPHRASE="${BACKUP_ENCRYPTION_PASSPHRASE:-}"
LOCK_FILE="${LOCK_FILE:-${BINLOG_ARCHIVE_DIR}/.wifi_roam_binlog_ship.lock}"
BINLOG_RECEIPT_FILE="${BINLOG_RECEIPT_FILE:-${BINLOG_ARCHIVE_DIR}/latest-host-receipt.json}"
BINLOG_HOST_ID="${BINLOG_HOST_ID:-$(hostname -f 2>/dev/null || hostname 2>/dev/null || echo unknown-host)}"

NATIVE_BINLOG_MIN_RETENTION_DAYS="${NATIVE_BINLOG_MIN_RETENTION_DAYS:-7}"
RECEIPT_MAX_AGE_SECONDS="${RECEIPT_MAX_AGE_SECONDS:-900}"

WR_ALLOW_NATIVE_BINLOG_PURGE="${WR_ALLOW_NATIVE_BINLOG_PURGE:-false}"
WR_BINLOG_RETENTION_POLICY_ID="${WR_BINLOG_RETENTION_POLICY_ID:-}"
WR_EXTERNAL_PITR_VERIFIED="${WR_EXTERNAL_PITR_VERIFIED:-false}"

umask 077

if [[ ! -d "${BINLOG_ARCHIVE_DIR}" ]]; then
  echo "ERROR: BINLOG_ARCHIVE_DIR does not exist: ${BINLOG_ARCHIVE_DIR}" >&2
  exit 1
fi

exec 9>"${LOCK_FILE}"
if ! flock -n 9; then
  echo "BINLOG_NATIVE_PURGE_SKIPPED reason=overlap_lock_active" >&2
  exit 75
fi

if [[ "${MODE}" == "execute" ]]; then
  if [[ "${WR_ALLOW_NATIVE_BINLOG_PURGE}" != "true" ]]; then
    echo "ERROR: Refusing native purge; WR_ALLOW_NATIVE_BINLOG_PURGE=true is required for --execute." >&2
    exit 1
  fi
  if [[ "${WR_BINLOG_RETENTION_POLICY_ID}" != "OD-20270102-BINLOG-RETENTION" ]]; then
    echo "ERROR: Refusing native purge; WR_BINLOG_RETENTION_POLICY_ID must equal OD-20270102-BINLOG-RETENTION." >&2
    exit 1
  fi
  if [[ "${WR_EXTERNAL_PITR_VERIFIED}" != "true" ]]; then
    echo "ERROR: Refusing native purge; WR_EXTERNAL_PITR_VERIFIED=true is required after clean-host PITR proof." >&2
    exit 1
  fi
fi

if [[ -z "${GDRIVE_BINLOG_REMOTE}" ]]; then
  echo "ERROR: GDRIVE_BINLOG_REMOTE is required for independent off-host readback verification." >&2
  exit 1
fi
if ! command -v rclone >/dev/null 2>&1; then
  echo "ERROR: rclone is required for off-host readback verification." >&2
  exit 1
fi
if [[ ! "${NATIVE_BINLOG_MIN_RETENTION_DAYS}" =~ ^[0-9]+$ ]]; then
  echo "ERROR: Invalid NATIVE_BINLOG_MIN_RETENTION_DAYS." >&2
  exit 1
fi
if [[ ! "${RECEIPT_MAX_AGE_SECONDS}" =~ ^[0-9]+$ ]] || (( RECEIPT_MAX_AGE_SECONDS < 1 )); then
  echo "ERROR: Invalid RECEIPT_MAX_AGE_SECONDS." >&2
  exit 1
fi

if [[ -n "${BACKUP_ENCRYPTION_KEY_FILE}" ]]; then
  if [[ ! -f "${BACKUP_ENCRYPTION_KEY_FILE}" || ! -r "${BACKUP_ENCRYPTION_KEY_FILE}" || ! -s "${BACKUP_ENCRYPTION_KEY_FILE}" ]]; then
    echo "ERROR: BACKUP_ENCRYPTION_KEY_FILE is missing, unreadable, or empty." >&2
    exit 1
  fi
  key_mode="$(stat -c '%a' "${BACKUP_ENCRYPTION_KEY_FILE}" 2>/dev/null || echo '777')"
  if (( (8#${key_mode} & 0007) != 0 )); then
    echo "ERROR: BACKUP_ENCRYPTION_KEY_FILE must not be world-readable (mode ${key_mode})." >&2
    exit 1
  fi
elif [[ -z "${BACKUP_ENCRYPTION_PASSPHRASE}" ]]; then
  echo "ERROR: Backup encryption key material is required to authenticate receipts and catalogs." >&2
  exit 1
fi

MARIADB_BIN="$(command -v mariadb || command -v mysql || true)"
if [[ -z "${MARIADB_BIN}" ]]; then
  echo "ERROR: mariadb client not found." >&2
  exit 1
fi

mariadb_exec() {
  local sql="$1"
  if [[ -n "${DB_SOCKET}" ]]; then
    MYSQL_PWD="${DB_PASS}" "${MARIADB_BIN}" --socket="${DB_SOCKET}" --user="${DB_USER}" -N -B -e "${sql}"
  else
    MYSQL_PWD="${DB_PASS}" "${MARIADB_BIN}" --host="${DB_HOST}" --port="${DB_PORT}" --user="${DB_USER}" -N -B -e "${sql}"
  fi
}

ACTIVE_BINLOG="$(mariadb_exec "SHOW MASTER STATUS;" | awk 'NR == 1 {print $1}')"
if [[ ! "${ACTIVE_BINLOG}" =~ ^[A-Za-z0-9_.-]+bin\.[0-9]{1,18}$ ]]; then
  echo "ERROR: Could not identify active MariaDB binary log." >&2
  exit 1
fi

NATIVE_BINLOGS="$(mariadb_exec "SHOW BINARY LOGS;" | awk '{print $1}')"
if [[ -z "${NATIVE_BINLOGS}" ]]; then
  echo "ERROR: SHOW BINARY LOGS returned no binary logs." >&2
  exit 1
fi

# Fail-closed if any replica binlog dump thread is connected.
REPLICA_DUMPS="$(mariadb_exec "SHOW PROCESSLIST;" | awk -F'\t' '$5 ~ /^Binlog Dump/ {print $1}')"
if [[ -n "${REPLICA_DUMPS}" ]]; then
  echo "ERROR: Active replica Binlog Dump thread detected; refusing native purge (fail-closed)." >&2
  exit 1
fi

# Compute and independently verify the safe watermark cutoff in Python.
EVAL_OUTPUT="$(
  BINLOG_ARCHIVE_DIR="${BINLOG_ARCHIVE_DIR}" \
  BINLOG_RECEIPT_FILE="${BINLOG_RECEIPT_FILE}" \
  BINLOG_HOST_ID="${BINLOG_HOST_ID}" \
  GDRIVE_BINLOG_REMOTE="${GDRIVE_BINLOG_REMOTE}" \
  BACKUP_ENCRYPTION_KEY_FILE="${BACKUP_ENCRYPTION_KEY_FILE}" \
  BACKUP_ENCRYPTION_PASSPHRASE="${BACKUP_ENCRYPTION_PASSPHRASE}" \
  NATIVE_BINLOG_MIN_RETENTION_DAYS="${NATIVE_BINLOG_MIN_RETENTION_DAYS}" \
  RECEIPT_MAX_AGE_SECONDS="${RECEIPT_MAX_AGE_SECONDS}" \
  ACTIVE_BINLOG="${ACTIVE_BINLOG}" \
  NATIVE_BINLOGS="${NATIVE_BINLOGS}" \
  python3 - <<'PY'
import datetime
import hashlib
import hmac
import json
import os
import re
import stat
import subprocess
import sys
import time
from pathlib import Path

BINLOG_RE = re.compile(r"^([A-Za-z0-9_.-]+bin)\.([0-9]{1,18})$")
HEX64_RE = re.compile(r"^[0-9a-f]{64}$")


def fail(msg: str) -> None:
    print(f"ERROR: {msg}", file=sys.stderr)
    sys.exit(1)


def regular_file(path: Path, label: str) -> Path:
    if not path.exists() or path.is_symlink() or not path.is_file():
        fail(f"Required regular {label} missing or unsafe: {path}")
    return path


def sha256_bytes(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as fh:
        for chunk in iter(lambda: fh.read(1024 * 1024), b""):
            h.update(chunk)
    return h.hexdigest()


def hmac_file(path: Path, key: bytes) -> str:
    m = hmac.new(key, digestmod=hashlib.sha256)
    with path.open("rb") as fh:
        for chunk in iter(lambda: fh.read(1024 * 1024), b""):
            m.update(chunk)
    return m.hexdigest()


def rclone_cat(remote_path: str) -> bytes:
    proc = subprocess.run(
        ["rclone", "cat", remote_path],
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        check=False,
    )
    if proc.returncode != 0:
        fail(f"Remote readback failed for {remote_path}: {proc.stderr.decode('utf-8', 'replace').strip()}")
    return proc.stdout


def parse_binlog(name: str) -> tuple[str, int]:
    m = BINLOG_RE.fullmatch(name)
    if not m or int(m[2]) <= 0:
        fail(f"Invalid binlog name: {name}")
    return m[1], int(m[2])


archive_dir = Path(os.environ["BINLOG_ARCHIVE_DIR"])
receipt_path = Path(os.environ["BINLOG_RECEIPT_FILE"])
expected_host = os.environ["BINLOG_HOST_ID"]
remote_base = os.environ["GDRIVE_BINLOG_REMOTE"].rstrip("/")
min_ret_days = int(os.environ["NATIVE_BINLOG_MIN_RETENTION_DAYS"])
max_receipt_age = int(os.environ["RECEIPT_MAX_AGE_SECONDS"])
active_binlog = os.environ["ACTIVE_BINLOG"].strip()
native_logs = [ln.strip() for ln in os.environ["NATIVE_BINLOGS"].splitlines() if ln.strip()]

key_file = os.environ.get("BACKUP_ENCRYPTION_KEY_FILE", "")
if key_file:
    raw_key = Path(key_file).read_bytes().rstrip(b"\r\n")
else:
    raw_key = os.environ.get("BACKUP_ENCRYPTION_PASSPHRASE", "").encode("utf-8")
if not raw_key:
    fail("Missing backup key material")

archive_key = hashlib.sha256(b"wifi-roam:backup-hmac-v1\x00" + raw_key).digest()
chain_key = hashlib.sha256(b"wifi-roam:recovery-chain-hmac-v1\x00" + raw_key).digest()
receipt_key = hashlib.sha256(b"wifi-roam:binlog-host-receipt-v1\x00" + raw_key).digest()

active_prefix, active_seq = parse_binlog(active_binlog)
native_parsed: list[tuple[int, str]] = []
for name in native_logs:
    pfx, seq = parse_binlog(name)
    if pfx != active_prefix:
        fail(f"Native binlog prefix mismatch: {name} vs {active_binlog}")
    native_parsed.append((seq, name))
native_parsed.sort()
if not any(name == active_binlog for _, name in native_parsed):
    fail(f"Active binlog {active_binlog} not listed in SHOW BINARY LOGS")

# 1. Verify authenticated host receipt.
regular_file(receipt_path, "host receipt")
if stat.S_IMODE(receipt_path.stat().st_mode) & 0o077:
    fail("Host receipt file permissions must be 0600")
try:
    receipt = json.loads(receipt_path.read_text(encoding="utf-8"))
except (ValueError, OSError) as exc:
    fail(f"Unable to parse host receipt: {exc}")
if not isinstance(receipt, dict):
    fail("Host receipt must be a JSON object")

receipt_tag = receipt.pop("hmac_sha256", None)
if not isinstance(receipt_tag, str) or not HEX64_RE.fullmatch(receipt_tag):
    fail("Host receipt missing valid hmac_sha256")
canonical_receipt = json.dumps(receipt, sort_keys=True, separators=(",", ":")).encode("utf-8")
expected_receipt_tag = hmac.new(receipt_key, canonical_receipt, hashlib.sha256).hexdigest()
if not hmac.compare_digest(receipt_tag, expected_receipt_tag):
    fail("Host receipt HMAC verification failed")

if receipt.get("schema_version") != "wifi-roam.binlog-receipt.v1":
    fail("Unsupported host receipt schema_version")
if receipt.get("destination_readback_verified") is not True:
    fail("Host receipt does not attest destination_readback_verified=true")
if receipt.get("host_id") != expected_host:
    fail(f"Stale or mismatched host_id in receipt: {receipt.get('host_id')!r} != {expected_host!r}")

shipped_at_raw = receipt.get("shipped_at_utc")
if not isinstance(shipped_at_raw, str):
    fail("Host receipt missing shipped_at_utc")
try:
    shipped_at = datetime.datetime.strptime(shipped_at_raw, "%Y-%m-%dT%H:%M:%SZ").replace(
        tzinfo=datetime.timezone.utc
    )
except ValueError:
    fail(f"Invalid shipped_at_utc format: {shipped_at_raw}")
now_utc = datetime.datetime.now(datetime.timezone.utc)
receipt_age = (now_utc - shipped_at).total_seconds()
if receipt_age < -60 or receipt_age > max_receipt_age:
    fail(f"Host receipt expired or clock-skewed (age={receipt_age:.1f}s, max={max_receipt_age}s)")

manifest_sha = receipt.get("manifest_sha256")
remote_sha = receipt.get("remote_sha256")
if (
    not isinstance(manifest_sha, str)
    or not isinstance(remote_sha, str)
    or not HEX64_RE.fullmatch(manifest_sha)
    or not hmac.compare_digest(manifest_sha, remote_sha)
):
    fail("Host receipt manifest_sha256 / remote_sha256 invalid or mismatched")

receipt_last_seq = receipt.get("last_sequence")
if type(receipt_last_seq) is not int or receipt_last_seq < 1:
    fail("Host receipt has invalid last_sequence")

# 2. Validate ALL retained recovery chain manifests in archive_dir and compute
#    the earliest protected snapshot anchor sequence.
catalog_paths = sorted(archive_dir.glob("chain-*.json"))
if not catalog_paths:
    fail("No authenticated chain-*.json recovery catalog found in BINLOG_ARCHIVE_DIR")

matched_primary_catalog: Path | None = None
earliest_anchor_seq: int | None = None

for cat_path in catalog_paths:
    regular_file(cat_path, "chain manifest")
    hmac_path = regular_file(cat_path.with_name(cat_path.name + ".hmac"), "chain manifest hmac")
    raw_cat = cat_path.read_bytes()
    cat_digest = sha256_bytes(raw_cat)
    auth_fields = hmac_path.read_text(encoding="utf-8").split()
    if len(auth_fields) != 2 or auth_fields[1] != cat_path.name:
        fail(f"Malformed chain manifest HMAC file: {hmac_path.name}")
    expected_cat_mac = hmac.new(chain_key, raw_cat, hashlib.sha256).hexdigest()
    if not hmac.compare_digest(auth_fields[0], expected_cat_mac):
        fail(f"Chain manifest HMAC mismatch: {cat_path.name}")
    try:
        cat_obj = json.loads(raw_cat.decode("utf-8"))
    except ValueError as exc:
        fail(f"Corrupt chain manifest JSON {cat_path.name}: {exc}")
    if cat_obj.get("format") != "wifi-roam/recovery-binlog-chain/v1":
        fail(f"Unsupported chain manifest format in {cat_path.name}")
    ckpt_file = cat_obj.get("snapshot", {}).get("checkpoint", {}).get("file")
    if not isinstance(ckpt_file, str):
        fail(f"Missing snapshot checkpoint file in {cat_path.name}")
    ckpt_pfx, ckpt_seq = parse_binlog(ckpt_file)
    if ckpt_pfx != active_prefix:
        fail(f"Chain manifest prefix mismatch in {cat_path.name}")
    if earliest_anchor_seq is None or ckpt_seq < earliest_anchor_seq:
        earliest_anchor_seq = ckpt_seq
    if hmac.compare_digest(cat_digest, manifest_sha):
        matched_primary_catalog = cat_path

if matched_primary_catalog is None or earliest_anchor_seq is None:
    fail("Host receipt manifest_sha256 does not match any retained chain manifest")

# 3. Independently read back the primary chain manifest and its HMAC from remote.
remote_cat_bytes = rclone_cat(f"{remote_base}/{matched_primary_catalog.name}")
if not hmac.compare_digest(sha256_bytes(remote_cat_bytes), manifest_sha):
    fail("Remote chain manifest SHA-256 readback mismatch")
remote_cat_hmac = rclone_cat(f"{remote_base}/{matched_primary_catalog.name}.hmac")
local_cat_hmac = matched_primary_catalog.with_name(matched_primary_catalog.name + ".hmac").read_bytes()
if not hmac.compare_digest(remote_cat_hmac, local_cat_hmac):
    fail("Remote chain manifest HMAC readback mismatch")

# 4. Derive conservative protected watermark sequence:
#    A native log is ONLY eligible for purge if its sequence is strictly less than:
#      min(active_seq, earliest_anchor_seq, receipt_last_seq + 1)
#    AND every eligible log in the contiguous prefix is archived, authenticated,
#    older than min_ret_days, and verified via live remote readback.
protected_floor = min(active_seq, earliest_anchor_seq, receipt_last_seq + 1)

now_epoch = time.time()
min_age_seconds = min_ret_days * 86400
eligible: list[tuple[int, str]] = []

for idx, (seq, name) in enumerate(native_parsed):
    if seq >= protected_floor:
        break
    # Verify contiguous native sequence (no gap).
    if idx > 0 and seq != native_parsed[idx - 1][0] + 1:
        fail(f"Gap detected in native binlog sequence before {name}")

    archive_file = archive_dir / f"{name}.gz.enc"
    sha_file = archive_dir / f"{name}.gz.enc.sha256"
    hmac_file_path = archive_dir / f"{name}.gz.enc.hmac"
    regular_file(archive_file, f"archived binlog {name}")
    regular_file(sha_file, f"archived binlog sha256 {name}")
    regular_file(hmac_file_path, f"archived binlog hmac {name}")

    # Enforce minimum local retention days strictly on contiguous prefix.
    age_seconds = now_epoch - archive_file.stat().st_mtime
    if age_seconds < min_age_seconds:
        break

    local_sha = sha256_file(archive_file)
    expected_sha_fields = sha_file.read_text(encoding="utf-8").split()
    if not expected_sha_fields or not hmac.compare_digest(local_sha, expected_sha_fields[0]):
        fail(f"Local archive SHA-256 mismatch for {name}")
    local_mac = hmac_file(archive_file, archive_key)
    expected_mac_fields = hmac_file_path.read_text(encoding="utf-8").split()
    if not expected_mac_fields or not hmac.compare_digest(local_mac, expected_mac_fields[0]):
        fail(f"Local archive HMAC mismatch for {name}")

    # Independent remote readback of ciphertext + .sha256 + .hmac before purge.
    remote_cipher = rclone_cat(f"{remote_base}/{archive_file.name}")
    if not hmac.compare_digest(sha256_bytes(remote_cipher), local_sha):
        fail(f"Remote archive SHA-256 readback mismatch for {name}")
    if not hmac.compare_digest(rclone_cat(f"{remote_base}/{sha_file.name}"), sha_file.read_bytes()):
        fail(f"Remote archive .sha256 readback mismatch for {name}")
    if not hmac.compare_digest(rclone_cat(f"{remote_base}/{hmac_file_path.name}"), hmac_file_path.read_bytes()):
        fail(f"Remote archive .hmac readback mismatch for {name}")

    eligible.append((seq, name))

if not eligible:
    print("NOOP")
    sys.exit(0)

# Cutoff for `PURGE BINARY LOGS TO '<cutoff>'` is the next native log strictly
# after the last eligible log (which is guaranteed <= protected_floor <= active_seq).
last_eligible_idx = len(eligible) - 1
if last_eligible_idx + 1 >= len(native_parsed):
    fail("Internal guard: cutoff would reach or exceed active binlog")
cutoff_seq, cutoff_name = native_parsed[last_eligible_idx + 1]
if cutoff_seq > protected_floor or cutoff_seq >= active_seq:
    fail(f"Internal guard: unsafe cutoff {cutoff_name} vs active {active_binlog}")

print(f"CUTOFF {cutoff_name} {len(eligible)}")
PY
)"

if [[ "${EVAL_OUTPUT}" == "NOOP" ]]; then
  echo "BINLOG_NATIVE_PURGE_NOOP reason=no_eligible_segments_before_watermark active=${ACTIVE_BINLOG}"
  exit 0
fi

read -r ACTION CUTOFF_BINLOG ELIGIBLE_COUNT <<< "${EVAL_OUTPUT}"
if [[ "${ACTION}" != "CUTOFF" || ! "${CUTOFF_BINLOG}" =~ ^[A-Za-z0-9_.-]+bin\.[0-9]{1,18}$ ]]; then
  echo "ERROR: Unexpected cutoff verifier output: ${EVAL_OUTPUT}" >&2
  exit 1
fi

if [[ "${MODE}" == "dry-run" ]]; then
  echo "BINLOG_NATIVE_PURGE_DRY_RUN cutoff=${CUTOFF_BINLOG} eligible_count=${ELIGIBLE_COUNT} active=${ACTIVE_BINLOG} policy=${WR_BINLOG_RETENTION_POLICY_ID:-OD-20270102-BINLOG-RETENTION}"
  exit 0
fi

# Revalidate active binlog immediately before issuing native PURGE (concurrent rotation guard).
RECHECK_ACTIVE="$(mariadb_exec "SHOW MASTER STATUS;" | awk 'NR == 1 {print $1}')"
if [[ "${RECHECK_ACTIVE}" != "${ACTIVE_BINLOG}" ]]; then
  echo "ERROR: Concurrent binlog rotation detected (${ACTIVE_BINLOG} -> ${RECHECK_ACTIVE}); aborting native purge." >&2
  exit 1
fi

mariadb_exec "PURGE BINARY LOGS TO '${CUTOFF_BINLOG}';" >/dev/null

echo "BINLOG_NATIVE_PURGE_OK cutoff=${CUTOFF_BINLOG} purged_count=${ELIGIBLE_COUNT} active=${ACTIVE_BINLOG} policy=${WR_BINLOG_RETENTION_POLICY_ID}"
