#!/usr/bin/env bash
# Synthetic protected environment; no service or credential is provisioned.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
umask 077
config="$TMP/app.env"
# Use the production template with disposable test secrets.
sed -e "s|^APP_KEY=$|APP_KEY=base64:$(openssl rand -base64 32)|" \
    -e "s|^DB_PASSWORD=$|DB_PASSWORD=$(openssl rand -hex 24)|" \
    -e "s|^RADIUS_REST_INTERNAL_TOKEN=$|RADIUS_REST_INTERNAL_TOKEN=$(openssl rand -hex 32)|" \
    -e "s|^WIFI_ROAM_METRICS_SCRAPE_TOKEN=$|WIFI_ROAM_METRICS_SCRAPE_TOKEN=$(openssl rand -hex 32)|" \
    "$ROOT/.env.example" > "$config"
validator="$ROOT/infra/scripts/validate-env.sh"
bash "$validator" "$config" >/dev/null
chmod 640 "$config"
bash "$validator" "$config" >/dev/null
for mode in 644 660 602 604 700; do
  chmod "$mode" "$config"
  if bash "$validator" "$config" >/dev/null 2>&1; then
    echo "FAIL: accepted unsafe mode $mode" >&2; exit 1
  fi
done
chmod 600 "$config"
ln -s "$config" "$TMP/symlink.env"
if bash "$validator" "$TMP/symlink.env" >/dev/null 2>&1; then
  echo "FAIL: accepted symlink" >&2; exit 1
fi
for bad in APP_DEBUG=1 APP_DEBUG=true APP_ENV=local DB_CONNECTION=mysql \
           WIFI_ROAM_ENFORCE_PRIVILEGED_MFA=false WIFI_ROAM_REQUIRE_LEDGER_BACKED_FUNDING=false \
           WIFI_ROAM_RADIUS_REQUIRE_NAS_SOURCE_IP=false WIFI_ROAM_UPDATER_REQUIRE_DISK_ARTIFACT=false \
           BACKUP_REQUIRE_BINLOG_COORDINATES=false WIFI_ROAM_INTERIM_UPDATE_SECONDS=60; do
  sed "s/^${bad%%=*}=.*/$bad/" "$config" > "$TMP/bad.env"
  if bash "$validator" "$TMP/bad.env" >/dev/null 2>&1; then
    echo "FAIL: accepted disabled production policy ${bad%%=*}" >&2; exit 1
  fi
done
printf 'APP_DEBUG=true\n' > "$TMP/duplicate.env"
cat "$config" >> "$TMP/duplicate.env"
if bash "$validator" "$TMP/duplicate.env" >/dev/null 2>&1; then
  echo "FAIL: duplicate assignment accepted" >&2; exit 1
fi
cp "$config" "$TMP/missing-flag.env"
sed -i '/^WIFI_ROAM_RADIUS_REQUIRE_NAS_SOURCE_IP=/d' "$TMP/missing-flag.env"
if bash "$validator" "$TMP/missing-flag.env" >/dev/null 2>&1; then
  echo "FAIL: missing default-deny setting accepted" >&2; exit 1
fi
echo 'PRODUCTION_ENV_INTEGRITY_PASS'
