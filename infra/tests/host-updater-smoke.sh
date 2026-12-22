#!/usr/bin/env bash
# One real disposable Compose qualification: signed package -> HTTP queue -> upgrade -> rollback -> failure recovery.
set -Eeuo pipefail
umask 077
[[ "${GITHUB_ACTIONS:-}" == true && "${WR_RUN_DISPOSABLE_UPDATER_TEST:-}" == true ]] || exit 1
archive="$(realpath "$1")"
source_sha="$2"
checkout="$(cd "$(dirname "$0")/../.." && pwd -P)"
lab="$(mktemp -d)"
project="wrupd_${GITHUB_RUN_ID}_${GITHUB_RUN_ATTEMPT}_$(openssl rand -hex 3)"
export WIFI_ROAM_COMPOSE_PROJECT="$project" WIFI_ROAM_SECRETS_DIR="$lab/secrets"
export WIFI_ROAM_APP_ENV_FILE="$lab/secrets/app.env" WIFI_ROAM_DB_ENV_FILE="$lab/secrets/mariadb.env"
mkdir "$lab/initial" "$lab/inbox" "$lab/inbox/initial" "$lab/state" "$lab/secrets"
tar -xzf "$archive" -C "$lab/initial"
cleanup() {
  rc=$?
  if [[ -f "$WIFI_ROAM_APP_ENV_FILE" ]]; then
    docker compose -p "$project" --env-file "$WIFI_ROAM_APP_ENV_FILE" -f "$lab/initial/compose.yaml" down -v --remove-orphans >/dev/null 2>&1 || true
  fi
  rm -rf "$lab"
  exit "$rc"
}
trap cleanup EXIT
trap 'echo "HOST_UPDATER_SMOKE_FAILED line=$LINENO" >&2' ERR
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out "$lab/lab.key" 2>/dev/null
openssl pkey -in "$lab/lab.key" -pubout -out "$lab/trust.pub" 2>/dev/null
openssl rand -hex 32 > "$lab/backup.key"
sign() {
  python3 - "$1" "$2" "$3" <<'PY'
import hashlib,json,pathlib,sys
p=pathlib.Path(sys.argv[1]); version,sha=sys.argv[2:]
a=p/"release.tar.gz"
(p/"manifest.json").write_text(json.dumps(dict(schema=1,repository="https://github.com/bingattban/WiFiRoam",version=version,release_tag="v"+version,source_sha=sha,artifact_sha256=hashlib.sha256(a.read_bytes()).hexdigest(),artifact_size=a.stat().st_size)))
PY
  openssl dgst -sha256 -sign "$lab/lab.key" -out "$1/manifest.sig" "$1/manifest.json"
  chmod 600 "$1/"*
}
cp "$archive" "$lab/inbox/initial/release.tar.gz"
sign "$lab/inbox/initial" 1.0.0-alpha.1 "$source_sha"
python3 - "$lab" "$project" <<'PY'
import json,pathlib,sys
p=pathlib.Path(sys.argv[1])
(p/"config.json").write_text(json.dumps(dict(state_dir=str(p/"state"),inbox=str(p/"inbox"),app_env=str(p/"secrets/app.env"),db_env=str(p/"secrets/mariadb.env"),backup_key=str(p/"backup.key"),trust_key=str(p/"trust.pub"),installed_root=str(p/"initial"),compose_project=sys.argv[2])))
PY
chmod 600 "$lab/config.json" "$lab/trust.pub" "$lab/backup.key"
bash "$lab/initial/install.sh" --admin-email=updater@wifi-roam.test > "$lab/install.log" 2>&1 || { grep '^INSTALLER_FAILED' "$lab/install.log" || true; exit 1; }
dc() { docker compose -p "$project" --env-file "$WIFI_ROAM_APP_ENV_FILE" -f "$lab/initial/compose.yaml" "$@"; }
php_app() { dc exec -T app php -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"; }
# Isolated operator-issued token; normal HTTP authorization middleware still executes.
token="$(php_app '$u=App\Models\User::where("email","updater@wifi-roam.test")->firstOrFail(); echo $u->createToken("disposable-updater-lab")->plainTextToken;')"
php_app '
use Illuminate\Support\Facades\DB;
$p=DB::table("packages")->insertGetId(["code"=>"UPGRADE-LAB","name_ar"=>"Lab","name_en"=>"Lab","status"=>"ACTIVE","created_at"=>now(),"updated_at"=>now()]);
$pv=DB::table("package_versions")->insertGetId(["package_id"=>$p,"version_number"=>1,"data_limit_bytes"=>1000,"time_limit_seconds"=>3600,"validity_duration_seconds"=>86400,"credential_mode"=>"CODE_ONLY","list_price"=>"1.0000","currency_code"=>"YER","created_at"=>now(),"updated_at"=>now()]);
$b=DB::table("voucher_batches")->insertGetId(["batch_code"=>"UPGRADE-LAB","package_version_id"=>$pv,"funding_type"=>"COMMERCIAL_PREPAID","quantity"=>1,"created_at"=>now(),"updated_at"=>now()]);
$v=DB::table("vouchers")->insertGetId(["uuid"=>(string)Illuminate\Support\Str::uuid(),"batch_id"=>$b,"package_version_id"=>$pv,"code_lookup_hash"=>hash("sha256","UPGRADE-LAB"),"username_display"=>"UPGRADE-LAB","secret_verifier"=>"lab","credential_mode"=>"CODE_ONLY","funding_type"=>"COMMERCIAL_PREPAID","status"=>"ACTIVE","activated_at_utc"=>now(),"expires_at_utc"=>now()->addDay(),"created_at"=>now(),"updated_at"=>now()]);
DB::table("voucher_quotas")->insert(["voucher_id"=>$v,"total_bytes_granted"=>1000,"confirmed_bytes_consumed"=>850,"active_bytes_reserved"=>0,"uncertain_bytes_locked"=>0,"total_seconds_granted"=>3600,"confirmed_seconds_consumed"=>1000,"active_seconds_reserved"=>0,"uncertain_seconds_locked"=>0,"created_at"=>now(),"updated_at"=>now()]);
$period=DB::table("accounting_periods")->first(); if(!$period){ $period=(object)["id"=>DB::table("accounting_periods")->insertGetId(["period_code"=>now()->format("Y-m"),"timezone"=>"Asia/Aden","period_start_utc"=>now()->startOfMonth(),"period_end_utc"=>now()->endOfMonth(),"status"=>"OPEN","created_at"=>now(),"updated_at"=>now()])]; }
$a=DB::table("ledger_accounts")->insertGetId(["code"=>"LAB-A","name"=>"Lab asset","account_type"=>"ASSET","currency_code"=>"YER","created_at"=>now(),"updated_at"=>now()]);
$c=DB::table("ledger_accounts")->insertGetId(["code"=>"LAB-L","name"=>"Lab liability","account_type"=>"LIABILITY","currency_code"=>"YER","created_at"=>now(),"updated_at"=>now()]);
$j=DB::table("journal_entries")->insertGetId(["entry_uuid"=>(string)Illuminate\Support\Str::uuid(),"idempotency_key"=>"UPGRADE-LAB","event_type"=>"LAB","reference_type"=>"LAB","reference_id"=>"1","accounting_period_id"=>$period->id,"currency_code"=>"YER","description"=>"Disposable fixture","posted_at_utc"=>now()]);
DB::table("journal_lines")->insert([["journal_entry_id"=>$j,"ledger_account_id"=>$a,"debit_amount"=>"1.2500","credit_amount"=>0],["journal_entry_id"=>$j,"ledger_account_id"=>$c,"debit_amount"=>0,"credit_amount"=>"1.2500"]]);'
fingerprint() {
  # voucher_quotas uses voucher_id as its actual primary key; journal tables use id.
  php_app 'use Illuminate\Support\Facades\DB; echo hash("sha256",json_encode([DB::table("voucher_quotas")->orderBy("voucher_id")->get(),DB::table("journal_entries")->orderBy("id")->get(),DB::table("journal_lines")->orderBy("id")->get()]));'
}
before="$(fingerprint)"
runner() { python3 "$checkout/infra/scripts/host-updater.py" --config "$lab/config.json" "$@"; }
runner --enroll
# Build an actual distinct signed lab artifact from the release bytes. Its source SHA is a real isolated Git commit.
make_candidate() {
  local version="$1" fail_health="$2" src="$lab/source"
  rm -rf "$src" "$lab/inbox/candidate"
  mkdir "$src" "$lab/inbox/candidate"
  tar -xzf "$archive" -C "$src"
  printf '%s\n' "$version" > "$src/backend/app/host-upgrade-lab.txt"
  if [[ "$fail_health" == true ]]; then
    python3 - "$src/backend/app/Modules/Operations/Http/Controllers/MonitoringHealthController.php" <<'PY'
from pathlib import Path
import sys
p=Path(sys.argv[1]); s=p.read_text(); old="public function ready(): JsonResponse\n    {\n        $result = $this->healthService->readiness();"; assert old in s
p.write_text(s.replace(old,old+"\n        $result['http_status'] = 503;",1))
PY
  fi
  git -C "$src" init -q
  git -C "$src" add -f .
  git -C "$src" -c user.name=Lab -c user.email=lab@wifi-roam.test commit -qm "Disposable signed release $version"
  local sha
  sha="$(git -C "$src" rev-parse HEAD)"
  (cd "$src"; shopt -s dotglob; tar --exclude=.git -czf "$lab/inbox/candidate/release.tar.gz" *)
  sign "$lab/inbox/candidate" "$version" "$sha"
}
http() {
  local method="$1" path="$2" body="${3:-}"
  curl --silent --show-error --max-time 20 --request "$method" --header "Authorization: Bearer $token" --header 'Content-Type: application/json' --data "$body" "http://127.0.0.1:8080/api/v1/admin/system/updates/$path"
}
selection() {
  python3 - "$1" "$2" <<'PY'
import json,sys
s=json.loads(sys.argv[2])
r=s["data"]["host_releases"][sys.argv[1]]
print(json.dumps(dict(target_version=r["version"],source_sha=r["source_sha"],artifact_sha256=r["artifact_sha256"],mode="IMAGE_ROLLBACK")))
PY
}
assert_status() { python3 - "$1" "$2" <<'PY'
import json,sys
assert json.loads(sys.argv[1])["data"]["status"]==sys.argv[2]
PY
}
make_candidate 1.0.0-alpha.2 false
# Tamper after signing: the host must not advertise this package. Restore exact bytes afterwards.
cp "$lab/inbox/candidate/release.tar.gz" "$lab/tar.good"
printf x >> "$lab/inbox/candidate/release.tar.gz"
runner
python3 - "$(http GET status)" <<'PY'
import json,sys
assert json.loads(sys.argv[1])["data"]["host_releases"]["candidate"] is None
PY
mv "$lab/tar.good" "$lab/inbox/candidate/release.tar.gz"
runner
payload="$(selection candidate "$(http GET status)")"
assert_status "$(http POST apply "$payload")" PENDING
assert_status "$(http POST apply "$payload")" PREFLIGHT_FAILED
runner
runner
dc exec -T app test -f /var/www/html/app/host-upgrade-lab.txt
[[ "$(dc exec -T app cat /var/www/html/app/host-upgrade-lab.txt)" == 1.0.0-alpha.2 ]]
[[ "$(fingerprint)" == "$before" ]]
payload="$(selection previous "$(http GET status)")"
assert_status "$(http POST rollback "$payload")" PENDING
runner
runner
! dc exec -T app test -f /var/www/html/app/host-upgrade-lab.txt
[[ "$(fingerprint)" == "$before" ]]
# A real unhealthy candidate is built and switched; the retained compatible images must return.
make_candidate 1.0.0-alpha.3 true
runner
payload="$(selection candidate "$(http GET status)")"
assert_status "$(http POST apply "$payload")" PENDING
if runner; then echo 'Expected actual readiness failure' >&2; exit 1; fi
runner
! dc exec -T app test -f /var/www/html/app/host-upgrade-lab.txt
[[ "$(fingerprint)" == "$before" ]]
python3 - "$(http GET status)" <<'PY'
import json,sys
d=json.loads(sys.argv[1])["data"]; runs=d["recent_runs"]
assert d["current_version"]=="1.0.0-alpha.1" and not d["recovery_grant_hold_active"]
assert [r["status"] for r in runs[:3]]==["FAILED","ROLLED_BACK","SUCCEEDED"]
assert all(r["backup_encrypted"] and r["backup_verified"] for r in runs[:3])
PY
echo 'HOST_UPDATER_REAL_UPGRADE_ROLLBACK_FAILURE_DATA_PRESERVATION_PASS (disposable signed lab artifacts)'
