#!/usr/bin/env bash
set -euo pipefail

# Wi-Fi Roam | تجوال واي فاي — Phase 26 VPS Preflight & Security Hardening Check (Steps 26.3-26.5)
# Strictly READ-ONLY verification script to run on an owner-authorized Ubuntu 22.04/24.04 LTS VPS
# before Phase 27 deployment. Never mutates host firewall, SSH, or Docker state.

require_ready=false
case "${1:-}" in
  "") ;;
  --require-ready) require_ready=true ;;
  *) echo "Usage: $0 [--require-ready]" >&2; exit 2 ;;
esac
if (( $# > 1 )); then echo "Usage: $0 [--require-ready]" >&2; exit 2; fi

PASS=0
WARN=0
FAIL=0

check_ok()   { echo "[PASS] $1"; PASS=$((PASS + 1)); }
check_warn() { echo "[WARN] $1"; WARN=$((WARN + 1)); }
check_fail() { echo "[FAIL] $1"; FAIL=$((FAIL + 1)); }

echo "=== Wi-Fi Roam Phase 26 VPS Preflight & Hardening Check (Read-Only) ==="

# The preflight is a preparation check, not proof of external connectivity.
if [[ -r /etc/os-release ]]; then
  # Only read ID and VERSION_ID from the host's OS metadata.
  os_id="$(awk -F= '$1=="ID" {gsub(/"/,"",$2); print $2}' /etc/os-release)"
  os_version="$(awk -F= '$1=="VERSION_ID" {gsub(/"/,"",$2); print $2}' /etc/os-release)"
  if [[ "$os_id" == ubuntu && ( "$os_version" == 24.04 || "$os_version" == 22.04 ) ]]; then
    check_ok "Supported Ubuntu LTS baseline: $os_version"
  else
    check_warn "OS compatibility/owner approval not established"
  fi
else
  check_warn "Host OS metadata unavailable"
fi

# 1. CPU, RAM & Root Disk Headroom (Step 26.1 Tier 1 baseline: >=2 vCPU, >=4 GB RAM, >=20 GB free)
CORES="$(nproc 2>/dev/null || echo 0)"
MEM_MB="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo 2>/dev/null || echo 0)"
if (( CORES >= 2 )); then check_ok "CPU cores: ${CORES}"; else check_fail "CPU cores too low (${CORES} < 2)"; fi
if (( MEM_MB >= 3500 )); then check_ok "RAM: ${MEM_MB} MB"; else check_warn "RAM below 4 GB Tier 1 recommendation (${MEM_MB} MB)"; fi

FREE_GB="$(df -BG / | awk 'NR==2 {gsub("G","",$4); print $4}')"
if (( FREE_GB >= 20 )); then check_ok "Root disk free: ${FREE_GB} GB"; else check_warn "Root disk free below 20 GB (${FREE_GB} GB)"; fi

# 2. Docker-native & TLS/VPN host binaries
for bin in docker openssl curl nft nginx certbot; do
  if command -v "${bin}" >/dev/null 2>&1; then
    check_ok "Binary present: ${bin}"
  else
    check_warn "Host binary not installed yet: ${bin}"
  fi
done
if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then
  check_ok "Docker Compose plugin available"
else
  check_warn "Docker Compose plugin not verified"
fi

if command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
  check_ok "Docker daemon accessible"
else
  check_warn "Docker daemon not verified"
fi

# 3. Timezone (UTC) & NTP time synchronization
if command -v timedatectl >/dev/null 2>&1; then
  tz="$(timedatectl show -p Timezone --value 2>/dev/null || echo unknown)"
  if [[ "$tz" == "UTC" || "$tz" == "Etc/UTC" ]]; then
    check_ok "Host timezone is UTC (${tz})"
  else
    check_warn "Host timezone is ${tz} (expected UTC; application uses Asia/Aden)"
  fi
  if timedatectl show -p NTPSynchronized --value 2>/dev/null | grep -q "yes"; then
    check_ok "NTP time synchronization active"
  else
    check_warn "NTP time synchronization not confirmed"
  fi
else
  check_warn "timedatectl unavailable; cannot verify host clock"
fi

# 4. Docker-aware nftables firewall check (Step 26.5 / 25.7)
if command -v nft >/dev/null 2>&1; then
  if nft list table inet wifi_roam_filter >/dev/null 2>&1; then
    check_ok "nftables table inet wifi_roam_filter is loaded"
  else
    check_warn "nftables table inet wifi_roam_filter not loaded yet"
  fi
else
  check_warn "nft binary unavailable; cannot inspect nftables ruleset"
fi

# 5. Inspect effective SSH settings (not just matching text in an overridden file).
if command -v sshd >/dev/null 2>&1 && effective_ssh="$(sshd -T 2>/dev/null)"; then
  if grep -qx 'permitrootlogin no' <<< "$effective_ssh"; then
    check_ok "Effective global SSH PermitRootLogin no"
  else
    check_warn "Effective global SSH PermitRootLogin no not verified"
  fi
  if grep -qx 'passwordauthentication no' <<< "$effective_ssh"; then
    check_ok "Effective global SSH PasswordAuthentication no"
  else
    check_warn "Effective global SSH PasswordAuthentication no not verified"
  fi
else
  check_warn "Effective SSH settings unavailable (run authorized preflight with sufficient privileges)"
fi

# 6. Check wildcard listeners. Explicitly bound addresses, Docker NAT rules and
# ingress from outside still require the actual external network acceptance.
if command -v ss >/dev/null 2>&1 && listeners="$(ss -H -tuln 2>/dev/null)"; then
  exposed="$(awk '{print $5}' <<< "$listeners" | grep -E '(^0\.0\.0\.0:|^\[::\]:|^:::|^\*:)(3306|6379|1812|1813|3799|9090|3001)$' || true)"
  if [[ -z "$exposed" ]]; then
    check_ok "No wildcard listener observed on protected DB/Valkey/RADIUS/Monitoring ports"
  else
    check_fail "Wildcard listener detected on protected port(s): ${exposed}"
  fi
else
  check_warn "Socket inspection unavailable or failed"
fi

# 7. Independent backup encryption key permission check (ADR-013)
BACKUP_KEY="${WIFI_ROAM_BACKUP_KEY_FILE:-/etc/wifi-roam/backup.key}"
if [[ -f "$BACKUP_KEY" ]]; then
  perm="$(stat -c '%a' "$BACKUP_KEY" 2>/dev/null || echo 777)"
  if [[ "$perm" == "400" || "$perm" == "600" || "$perm" == "440" || "$perm" == "640" ]]; then
    check_ok "Backup encryption key permissions protected (${BACKUP_KEY} mode ${perm})"
  else
    check_fail "Backup encryption key permissions too permissive (${BACKUP_KEY} mode ${perm})"
  fi
else
  check_warn "Independent backup key not provisioned yet (${BACKUP_KEY})"
fi

echo "=== Summary: PASS=${PASS} WARN=${WARN} FAIL=${FAIL} ==="
if (( FAIL > 0 )); then
  echo "PRECHECK_FAILED (host not ready)"
  exit 1
fi
if (( WARN > 0 )); then
  echo "PREPARATION_REQUIRED (host not qualified)"
  if [[ "$require_ready" == true ]]; then exit 2; fi
else
  echo "HOST_PRECHECK_PASS (not pilot or public production qualification)"
fi
