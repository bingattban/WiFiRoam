#!/usr/bin/env bash
# Wi-Fi Roam | تجوال واي فاي — Authenticated Backup Crypto Helper (Encrypt-then-MAC)
# Computes and verifies domain-separated HMAC-SHA256 tags over AES-256-CBC ciphertext
# WITHOUT exposing encryption or HMAC keys in CLI arguments (/proc/<pid>/cmdline).

wifi_roam_compute_hmac_file() {
  local target_file="$1"
  local out_hmac_file="$2"
  local key_file="${3:-}"
  local passphrase_env_name="${4:-BACKUP_ENCRYPTION_PASSPHRASE}"

  if [[ ! -f "${target_file}" ]]; then
    echo "ERROR: Target file not found for HMAC computation: ${target_file}" >&2
    return 1
  fi

  local hmac_hex=""
  if command -v php >/dev/null 2>&1; then
    hmac_hex="$(WR_TARGET="${target_file}" WR_KEY_FILE="${key_file}" WR_PASS_ENV="${passphrase_env_name}" php -r '
      $target = getenv("WR_TARGET");
      $keyFile = getenv("WR_KEY_FILE");
      $passEnv = getenv("WR_PASS_ENV");
      if ($keyFile !== false && $keyFile !== "") {
          $raw = @file_get_contents($keyFile);
          if ($raw === false) { fwrite(STDERR, "unreadable key file\n"); exit(2); }
          $raw = rtrim($raw, "\r\n");
      } else {
          $raw = getenv($passEnv);
          if ($raw === false || $raw === "") { fwrite(STDERR, "missing key material\n"); exit(2); }
      }
      $macKey = hash("sha256", "wifi-roam:backup-hmac-v1\0" . $raw, true);
      $ctx = hash_init("sha256", HASH_HMAC, $macKey);
      $fp = @fopen($target, "rb");
      if ($fp === false) { fwrite(STDERR, "unreadable target\n"); exit(3); }
      while (!feof($fp)) {
          $buf = fread($fp, 65536);
          if ($buf !== false && $buf !== "") { hash_update($ctx, $buf); }
      }
      fclose($fp);
      echo hash_final($ctx);
    ')"
  elif command -v python3 >/dev/null 2>&1; then
    hmac_hex="$(WR_TARGET="${target_file}" WR_KEY_FILE="${key_file}" WR_PASS_ENV="${passphrase_env_name}" python3 -c '
import hashlib, hmac, os, sys
target = os.environ["WR_TARGET"]
key_file = os.environ.get("WR_KEY_FILE", "")
pass_env = os.environ.get("WR_PASS_ENV", "BACKUP_ENCRYPTION_PASSPHRASE")
if key_file:
    with open(key_file, "rb") as kf:
        raw = kf.read().rstrip(b"\r\n")
else:
    raw = os.environ.get(pass_env, "").encode("utf-8")
    if not raw:
        sys.exit(2)
mac_key = hashlib.sha256(b"wifi-roam:backup-hmac-v1\x00" + raw).digest()
h = hmac.new(mac_key, digestmod=hashlib.sha256)
with open(target, "rb") as tf:
    while True:
        chunk = tf.read(65536)
        if not chunk:
            break
        h.update(chunk)
sys.stdout.write(h.hexdigest())
    ')"
  else
    echo "ERROR: Neither php nor python3 is available to compute authenticated HMAC-SHA256." >&2
    return 1
  fi

  if [[ ! "${hmac_hex}" =~ ^[0-9a-f]{64}$ ]]; then
    echo "ERROR: Failed to compute valid HMAC-SHA256 tag." >&2
    return 1
  fi

  printf '%s  %s\n' "${hmac_hex}" "$(basename "${target_file}")" > "${out_hmac_file}"
  chmod 0600 "${out_hmac_file}"
}

wifi_roam_verify_hmac_file() {
  local target_file="$1"
  local hmac_file="$2"
  local key_file="${3:-}"
  local passphrase_env_name="${4:-BACKUP_ENCRYPTION_PASSPHRASE}"

  if [[ ! -f "${hmac_file}" ]]; then
    echo "ERROR: Missing HMAC-SHA256 authentication tag file: ${hmac_file}" >&2
    return 1
  fi

  local expected_hmac
  expected_hmac="$(awk '{print $1}' "${hmac_file}")"
  if [[ ! "${expected_hmac}" =~ ^[0-9a-fA-F]{64}$ ]]; then
    echo "ERROR: Malformed HMAC-SHA256 tag file: ${hmac_file}" >&2
    return 1
  fi

  local tmp_hmac
  tmp_hmac="$(mktemp)"
  chmod 0600 "${tmp_hmac}"
  if ! wifi_roam_compute_hmac_file "${target_file}" "${tmp_hmac}" "${key_file}" "${passphrase_env_name}"; then
    rm -f "${tmp_hmac}"
    return 1
  fi
  local actual_hmac
  actual_hmac="$(awk '{print $1}' "${tmp_hmac}")"
  rm -f "${tmp_hmac}"

  if command -v php >/dev/null 2>&1; then
    WR_EXP="${expected_hmac,,}" WR_ACT="${actual_hmac,,}" php -r 'exit(hash_equals(getenv("WR_EXP"), getenv("WR_ACT")) ? 0 : 1);'
  elif command -v python3 >/dev/null 2>&1; then
    WR_EXP="${expected_hmac,,}" WR_ACT="${actual_hmac,,}" python3 -c 'import hmac, os, sys; sys.exit(0 if hmac.compare_digest(os.environ["WR_EXP"], os.environ["WR_ACT"]) else 1)'
  else
    [[ "${expected_hmac,,}" == "${actual_hmac,,}" ]]
  fi
}
