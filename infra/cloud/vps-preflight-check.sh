#!/usr/bin/env bash
set -euo pipefail

# Wi-Fi Roam | تجوال واي فاي — Phase 26 VPS Preflight & Security Readiness Check
# Read-only verification script to run on target Ubuntu 24.04 LTS server before Phase 27 deployment.

PASS=0
WARN=0
FAIL=0

check_ok()   { echo "[PASS] $1"; PASS=$((PASS + 1)); }
check_warn() { echo "[WARN] $1"; WARN=$((WARN + 1)); }
check_fail() { echo "[FAIL] $1"; FAIL=$((FAIL + 1)); }

echo "=== Wi-Fi Roam Phase 26 VPS Preflight Check ==="

# 1. CPU & RAM
CORES="$(nproc 2>/dev/null || echo 0)"
MEM_MB="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo 2>/dev/null || echo 0)"
if (( CORES >= 2 )); then check_ok "CPU cores: ${CORES}"; else check_fail "CPU cores too low (${CORES} < 2)"; fi
if (( MEM_MB >= 3500 )); then check_ok "RAM: ${MEM_MB} MB"; else check_warn "RAM below 4 GB recommended (${MEM_MB} MB)"; fi

# 2. Disk free space
FREE_GB="$(df -BG / | awk 'NR==2 {gsub("G","",$4); print $4}')"
if (( FREE_GB >= 20 )); then check_ok "Root disk free: ${FREE_GB} GB"; else check_warn "Root disk free below 20 GB (${FREE_GB} GB)"; fi

# 3. Required runtimes
for bin in php node npm mariadb mariadb-dump openssl freeradius radclient; do
  if command -v "${bin}" >/dev/null 2>&1; then
    check_ok "Binary present: ${bin}"
  else
    check_warn "Binary missing (will be installed in Phase 27): ${bin}"
  fi
done

# 4. Time synchronization
if command -v timedatectl >/dev/null 2>&1; then
  if timedatectl show -p NTPSynchronized --value 2>/dev/null | grep -q "yes"; then
    check_ok "NTP time synchronization active"
  else
    check_warn "NTP time synchronization not confirmed"
  fi
fi

# 5. Firewall check
if command -v ufw >/dev/null 2>&1; then
  if ufw status 2>/dev/null | grep -qi "Status: active"; then
    check_ok "UFW firewall is active"
  else
    check_warn "UFW firewall is not active yet"
  fi
fi

echo "=== Summary: PASS=${PASS} WARN=${WARN} FAIL=${FAIL} ==="
if (( FAIL > 0 )); then
  exit 1
fi
