#!/usr/bin/env bash
set -euo pipefail

# Wi-Fi Roam | تجوال واي فاي — Phase 26 VPS Preflight & Security Hardening Check (Steps 26.3-26.5)
# Strictly READ-ONLY verification script to run on an owner-authorized Ubuntu 22.04/24.04 LTS VPS
# before Phase 27 deployment. Never mutates host firewall, SSH, or Docker state.

PASS=0
WARN=0
FAIL=0

check_ok()   { echo "[PASS] $1"; PASS=$((PASS + 1)); }
check_warn() { echo "[WARN] $1"; WARN=$((WARN + 1)); }
check_fail() { echo "[FAIL] $1"; FAIL=$((FAIL + 1)); }

echo "=== Wi-Fi Roam Phase 26 VPS Preflight & Hardening Check (Read-Only) ==="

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

# 5. SSH hardening check (non-destructive config inspection)
if [[ -d /etc/ssh ]]; then
  if grep -rEq '^[[:space:]]*PermitRootLogin[[:space:]]+no' /etc/ssh/sshd_config /etc/ssh/sshd_config.d/ 2>/dev/null; then
    check_ok "SSH PermitRootLogin no configured"
  else
    check_warn "SSH PermitRootLogin no not detected in /etc/ssh/sshd_config*"
  fi
  if grep -rEq '^[[:space:]]*PasswordAuthentication[[:space:]]+no' /etc/ssh/sshd_config /etc/ssh/sshd_config.d/ 2>/dev/null; then
    check_ok "SSH PasswordAuthentication no configured"
  else
    check_warn "SSH PasswordAuthentication no not detected in /etc/ssh/sshd_config*"
  fi
fi

# 6. Verify no public wildcard exposure of internal/private services (3306, 6379, 1812, 1813, 3799, 9090, 3001)
if command -v ss >/dev/null 2>&1; then
  exposed="$(ss -H -tuln 2>/dev/null | awk '{print $5}' | grep -E '(^0\.0\.0\.0:|^\[::\]:|^\*:)(3306|6379|1812|1813|3799|9090|3001)$' || true)"
  if [[ -z "$exposed" ]]; then
    check_ok "Zero public wildcard listeners on DB/Valkey/RADIUS/Monitoring ports"
  else
    check_fail "Public wildcard listener detected on protected port(s): ${exposed}"
  fi
else
  check_warn "ss binary unavailable; cannot inspect listening sockets"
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
  exit 1
fi
