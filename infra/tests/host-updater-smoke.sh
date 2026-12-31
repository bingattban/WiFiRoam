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
recovery_id=""
cleanup() {
  rc=$?
  [[ -z "$recovery_id" ]] || docker rm -fv "$recovery_id" >/dev/null 2>&1 || true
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
bash "$lab/initial/install.sh" --admin-email=updater@wifi-roam.test --admin-username=updater.admin > "$lab/install.log" 2>&1 || { grep '^INSTALLER_FAILED' "$lab/install.log" || true; exit 1; }
dc() { docker compose -p "$project" --env-file "$WIFI_ROAM_APP_ENV_FILE" -f "$lab/initial/compose.yaml" "$@"; }
php_app() { dc exec -T app php -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"; }
# Exercise the real installer credential, mandatory MFA, and HTTP authorization.
# Keep secrets in protected files/process memory; stdout is captured as the full token.
token="$(python3 - "$WIFI_ROAM_SECRETS_DIR/initial_super_admin.pass" <<'PYAUTH'
import base64
import hashlib
import hmac
import json
import pathlib
import struct
import sys
import time
import urllib.error
import urllib.request

base = "http://127.0.0.1:8080/api/v1"
password = pathlib.Path(sys.argv[1]).read_text().rstrip("\r\n")

def request(path, payload=None, token=None, expected=200):
    headers = {"Accept": "application/json", "Content-Type": "application/json"}
    if token is not None:
        headers["Authorization"] = "Bearer " + token
    req = urllib.request.Request(base + path, data=None if payload is None else json.dumps(payload).encode(),
                                 headers=headers, method="GET" if payload is None else "POST")
    try:
        with urllib.request.urlopen(req, timeout=20) as response:
            status, raw = response.status, response.read()
    except urllib.error.HTTPError as response:
        status, raw = response.code, response.read()
    try:
        result = json.loads(raw)
    except (ValueError, UnicodeError):
        raise SystemExit(f"UPDATER_AUTH_NON_JSON path={path} status={status}")
    if status != expected:
        # Do not print response bodies, tokens, secrets or user identifiers.
        raise SystemExit(f"UPDATER_AUTH_UNEXPECTED_STATUS path={path} status={status} expected={expected}")
    return result

def totp(secret):
    key = base64.b32decode(secret + "=" * (-len(secret) % 8))
    digest = hmac.new(key, struct.pack(">Q", int(time.time()) // 30), hashlib.sha1).digest()
    offset = digest[-1] & 15
    return f"{(struct.unpack('>I', digest[offset:offset + 4])[0] & 0x7fffffff) % 1000000:06d}"

login = {"username": "updater.admin", "password": password}
first = request("/auth/login", login)["data"]
assert first["mfa_enrollment_required"] is True
restricted = first["token"]
denied = request("/admin/system/updates/status", token=restricted, expected=403)
assert denied["error"]["code"] == "MFA_ENROLLMENT_REQUIRED"
enrollment = request("/auth/mfa/enroll", {}, restricted)["data"]
secret = enrollment["provisioning_secret"]
confirmed = request("/auth/mfa/confirm", {
    "challenge_id": enrollment["challenge_id"], "totp_code": totp(secret)
}, restricted)["data"]
assert confirmed["mfa_enabled"] is True and confirmed["relogin_required"] is True
full = request("/auth/login", {**login, "totp_code": totp(secret)})["data"]
assert full["mfa_enrollment_required"] is False
assert full["user"]["mfa_enabled"] is True and "super_admin" in full["user"]["roles"]
token = full["token"]
request("/admin/system/updates/status", token=token)
print(token)
PYAUTH
)"
echo 'HOST_UPDATER_MFA_AUTHORIZATION_PASS'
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
DB::table("journal_lines")->insert([["journal_entry_id"=>$j,"ledger_account_id"=>$a,"debit_amount"=>"1.2500","credit_amount"=>0],["journal_entry_id"=>$j,"ledger_account_id"=>$c,"debit_amount"=>0,"credit_amount"=>"1.2500"]]);
// Store actual page revision/profile/job rows independently of application release version.
$partner=DB::table("partners")->insertGetId(["uuid"=>(string)Illuminate\Support\Str::uuid(),"legal_name"=>"Lab","display_name_ar"=>"Lab","display_name_en"=>"Lab","created_at"=>now(),"updated_at"=>now()]);
$network=DB::table("networks")->insertGetId(["partner_id"=>$partner,"code"=>"UPDATER-LAB","name"=>"Lab","created_at"=>now(),"updated_at"=>now()]);
$router=DB::table("routers")->insertGetId(["partner_id"=>$partner,"network_id"=>$network,"nas_identifier"=>"updater-lab","nas_vpn_ip"=>"192.0.2.55","routeros_generation"=>"V7","vpn_transport_type"=>"WIREGUARD","radius_secret_encrypted"=>Illuminate\Support\Facades\Crypt::encryptString("isolated-lab-only"),"created_at"=>now(),"updated_at"=>now()]);
$design=DB::table("login_page_designs")->insertGetId(["slug"=>"updater-lab","name_ar"=>"Lab","name_en"=>"Lab","design_tokens_json"=>"{}","strings_json"=>"{}","created_at"=>now(),"updated_at"=>now()]);
$release=DB::table("login_page_releases")->insertGetId(["design_id"=>$design,"version_number"=>1,"release_tag"=>"updater-lab-page-v1","rendered_unified_page_html"=>"Lab fixture","rendered_button_snippet_html"=>"Login fixture","design_tokens_json"=>"{}","content_sha256"=>hash("sha256","Lab fixture"),"created_at"=>now(),"updated_at"=>now()]);
$profile=DB::table("router_hotspot_profiles")->insertGetId(["partner_id"=>$partner,"network_id"=>$network,"router_id"=>$router,"profile_name"=>"lab","routeros_version"=>"7.0","desired_release_id"=>$release,"observed_release_id"=>$release,"observed_content_hash"=>hash("sha256","Lab fixture"),"deployment_status"=>"VERIFIED","created_at"=>now(),"updated_at"=>now()]);
DB::table("login_page_deployment_jobs")->insert(["job_uuid"=>(string)Illuminate\Support\Str::uuid(),"idempotency_key"=>"updater-lab-page-job","router_hotspot_profile_id"=>$profile,"operation_type"=>"VERIFY","target_release_id"=>$release,"status"=>"AWAITING_VERIFICATION","started_at_utc"=>now(),"created_at"=>now(),"updated_at"=>now()]);'
page_fingerprint() {
  "${1:-php_app}" 'use Illuminate\Support\Facades\DB; $rows=[]; foreach(["login_page_designs","login_page_releases","router_hotspot_profiles","router_page_snapshots","login_page_deployment_jobs"] as $table){$rows[$table]=DB::table($table)->orderBy("id")->get();} echo hash("sha256",json_encode($rows));'
}
pages_before="$(page_fingerprint)"
fingerprint() {
  # voucher_quotas uses voucher_id as its actual primary key; journal tables use id.
  "${1:-php_app}" 'use Illuminate\Support\Facades\DB; echo hash("sha256",json_encode([DB::table("voucher_quotas")->orderBy("voucher_id")->get(),DB::table("journal_entries")->orderBy("id")->get(),DB::table("journal_lines")->orderBy("id")->get()]));'
}
before="$(fingerprint)"
runner() {
  if [[ $# -eq 0 ]]; then
    bash "$checkout/update.sh" --host-execute --config "$lab/config.json"
  elif [[ $# -eq 1 && "$1" == --recovery-status ]]; then
    bash "$checkout/rollback.sh" --recovery-status --config "$lab/config.json"
  else
    python3 "$checkout/infra/scripts/host-updater.py" --config "$lab/config.json" "$@"
  fi
}
runner --enroll
# Build an actual distinct signed lab artifact from the release bytes. Its source SHA is a real isolated Git commit.
make_candidate() {
  local version="$1" fail_health="$2" fail_migration="${3:-false}" src="$lab/source"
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
  if [[ "$fail_migration" == true ]]; then
    # Disposable signed migration: DDL and committed post-snapshot activity, then forced failure.
    cat > "$src/backend/database/migrations/2099_01_01_000000_lab_failure.php" <<'PHP'
<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('lab_partial_migration', function ($table) { $table->id(); });
        DB::transaction(function () {
            $voucher=DB::table('vouchers')->where('username_display','UPGRADE-LAB')->first();
            DB::table('voucher_quotas')->where('voucher_id',$voucher->id)->increment('confirmed_bytes_consumed',50);
            $prior=DB::table('journal_entries')->where('idempotency_key','UPGRADE-LAB')->first();
            $j=DB::table('journal_entries')->insertGetId([
                'entry_uuid'=>(string)Illuminate\Support\Str::uuid(),'idempotency_key'=>'UPGRADE-LAB-AFTER-BACKUP',
                'event_type'=>'LAB','reference_type'=>'LAB','reference_id'=>'2','accounting_period_id'=>$prior->accounting_period_id,
                'currency_code'=>'YER','description'=>'Disposable post-backup fixture','posted_at_utc'=>now(),
            ]);
            foreach (DB::table('journal_lines')->where('journal_entry_id',$prior->id)->get() as $line) {
                DB::table('journal_lines')->insert(['journal_entry_id'=>$j,'ledger_account_id'=>$line->ledger_account_id,
                    'debit_amount'=>$line->debit_amount,'credit_amount'=>$line->credit_amount]);
            }
        });
        throw new RuntimeException('DISPOSABLE_LAB_MIGRATION_FAILURE');
    }
};
PHP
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
[[ "$(page_fingerprint)" == "$pages_before" ]]
payload="$(selection previous "$(http GET status)")"
assert_status "$(http POST rollback "$payload")" PENDING
bash "$checkout/rollback.sh" --process-approved-queue --config "$lab/config.json"
runner
! dc exec -T app test -f /var/www/html/app/host-upgrade-lab.txt
[[ "$(fingerprint)" == "$before" ]]
[[ "$(page_fingerprint)" == "$pages_before" ]]
# A real unhealthy candidate is built and switched; the retained compatible images must return.
make_candidate 1.0.0-alpha.3 true
runner
payload="$(selection candidate "$(http GET status)")"
assert_status "$(http POST apply "$payload")" PENDING
if runner; then echo 'Expected actual readiness failure' >&2; exit 1; fi
runner
! dc exec -T app test -f /var/www/html/app/host-upgrade-lab.txt
[[ "$(fingerprint)" == "$before" ]]
[[ "$(page_fingerprint)" == "$pages_before" ]]
python3 - "$(http GET status)" <<'PY'
import json,sys
d=json.loads(sys.argv[1])["data"]; runs=d["recent_runs"]
assert d["current_version"]=="1.0.0-alpha.1" and not d["recovery_grant_hold_active"]
assert [r["status"] for r in runs[:3]]==["FAILED","ROLLED_BACK","SUCCEEDED"]
assert all(r["backup_encrypted"] and r["backup_verified"] for r in runs[:3])
PY
echo 'HOST_UPDATER_REAL_UPGRADE_ROLLBACK_FAILURE_DATA_PRESERVATION_PASS (disposable signed lab artifacts)'

# Step 25.5: a real non-atomic MariaDB migration failure must not auto-rewind data or clear the hold.
make_candidate 1.0.0-alpha.4 false true
runner
payload="$(selection candidate "$(http GET status)")"
assert_status "$(http POST apply "$payload")" PENDING
if runner; then echo 'Expected actual migration failure' >&2; exit 1; fi
report="$(runner --recovery-status)"
python3 - "$report" <<'PY'
import json,re,sys
r=json.loads(sys.argv[1])
assert r["phase"]=="schema_recovery_required" and r["recovery_required"] is True
assert r["edge_shutdown_verified"] is True and r["edge_stopped_now"] is True
assert r["automatic_resume_allowed"] is False and r["application_failure_recorded"] is True
assert r["trigger_ddl_window_open"] is False
assert r["from_release"]["version"]=="1.0.0-alpha.1" and r["target_release"]["version"]=="1.0.0-alpha.4"
assert r["from_migrations"] != r["target_migrations"]
assert re.fullmatch(r"[a-f0-9-]{36}",r["backup"]["snapshot_uuid"])
assert re.fullmatch(r"[a-f0-9]{64}",r["backup"]["sha256"])
assert re.fullmatch(r"wifi-roam-bin\.[0-9]+",r["backup"]["checkpoint"]["file"])
assert r["backup"]["checkpoint"]["position"] >= 4
PY
# Old app container remains locally inspectable; edge and worker containers remain stopped.
[[ -z "$(dc ps --status running -q nginx freeradius worker queue-reports scheduler)" ]]
php_app '
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Modules\Operations\Services\RollbackRecoveryService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
$assert=static function ($ok) { if (!$ok) { throw new RuntimeException("RECOVERY_ASSERTION_FAILED"); } };
$hold=Cache::get(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY);
$assert(is_array($hold) && ($hold["reason"]??null)==="HOST_UPDATE");
$run=DB::table("system_update_runs")->where("run_uuid",$hold["run_uuid"])->first();
$assert($run->status==="RUNNING" && $run->failure_code==="HOST_SCHEMA_RECOVERY_REQUIRED" && $run->backup_encrypted && $run->backup_verified);
$assert(Illuminate\Support\Facades\Schema::hasTable("lab_partial_migration"));
$assert((int)DB::table("voucher_quotas")->where("voucher_id",DB::table("vouchers")->where("username_display","UPGRADE-LAB")->value("id"))->value("confirmed_bytes_consumed")===900);
$entry=DB::table("journal_entries")->where("idempotency_key","UPGRADE-LAB-AFTER-BACKUP")->first();
$assert($entry && DB::table("journal_lines")->where("journal_entry_id",$entry->id)->count()===2);
$assert(DB::table("journal_entries")->where("idempotency_key","UPGRADE-LAB")->exists());
$decision=app(QuotaRoamingEngine::class)->authorize("updater-lab","UPGRADE-LAB","","lab-held");
$assert($decision["decision"]==="REJECT" && $decision["reason_code"]==="RECOVERY_RECONCILIATION_REQUIRED");
$actor=App\Models\User::where("email","updater@wifi-roam.test")->firstOrFail();
$release=app(RollbackRecoveryService::class)->completeReconciliationAndReleaseHold($actor);
$assert($release["http_status"]===409 && $release["data"]["released"]===false);
$assert(Cache::get(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY)["run_uuid"]===$hold["run_uuid"]);
$blocked=false;
try { app(App\Modules\Operations\Services\HostUpdateCoordinator::class)->finish($hold["run_uuid"],["result"=>"FAILED","healthy"=>true,"safe_to_release"=>true]); } catch (RuntimeException $e) { $blocked=$e->getMessage()==="HOST_SCHEMA_RECOVERY_REQUIRES_SEPARATE_PROCEDURE"; }
$assert($blocked);'
[[ "$(page_fingerprint)" == "$pages_before" ]]
if runner; then echo 'Interrupted schema operation must not resume automatically' >&2; exit 1; fi
[[ -z "$(dc ps --status running -q nginx freeradius worker queue-reports scheduler)" ]]
echo 'HOST_SCHEMA_FAILURE_HELD_POST_BACKUP_DATA_AND_PAGE_METADATA_PASS (disposable signed migration; no restore or cutover)'

# Rehearse recovery using the actual pre-migration encrypted snapshot and the
# actual authenticated MariaDB logs of that failed migration, not a fresh dump.
# The isolated target never joins the source Compose network or serves traffic.
mkdir "$lab/recovery-snapshot" "$lab/raw-binlogs" "$lab/recovery-binlogs"
read -r snapshot_uuid snapshot_sha checkpoint_file < <(python3 - "$report" <<'PY'
import json,sys
b=json.loads(sys.argv[1])["backup"]
print(b["snapshot_uuid"],b["sha256"],b["checkpoint"]["file"])
PY
)
snapshot_path="$(php_app 'echo Illuminate\Support\Facades\DB::table("backup_snapshots")->where("snapshot_uuid","'"$snapshot_uuid"'")->value("local_path");')"
[[ "$snapshot_path" == /var/www/html/storage/app/backups/db/*.sql.gz.enc ]]
for ext in '' .sha256 .hmac; do
  dc cp "app:$snapshot_path$ext" "$lab/recovery-snapshot/"
done
snapshot="$lab/recovery-snapshot/$(basename "$snapshot_path")"
[[ "$(sha256sum "$snapshot" | cut -d' ' -f1)" == "$snapshot_sha" ]]
expected_finance="$(fingerprint)"
expected_pages="$(page_fingerprint)"
source_app_image="$(docker inspect -f '{{.Image}}' "$(dc ps -q app)")"
export WR_REPLAY_SOURCE_ID="$(dc ps -q mariadb)"
export WR_REPLAY_FIRST_FILE="$checkpoint_file" BINLOG_SOURCE_DIR="$lab/raw-binlogs"
export BINLOG_ARCHIVE_DIR="$lab/recovery-binlogs" BINLOG_RECOVERY_SNAPSHOT="$snapshot"
export BACKUP_ENCRYPTION_KEY_FILE="$lab/backup.key" BACKUP_ENCRYPTION_PASSPHRASE='' GDRIVE_BINLOG_REMOTE=''
export LOCK_FILE="$lab/replay-shipping.lock"
# Adapt only the database transport for the existing shipper: its two real
# queries use the disposable database's local root socket. Copy only closed
# logs, after its actual rotation. No plaintext database/logs leave the lab.
wr_source_sql() {
  docker exec "$WR_REPLAY_SOURCE_ID" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb --protocol=socket --user=root -N -B -e "$1"' sh "$1"
}
[[ "$(wr_source_sql "SELECT COUNT(*) FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME='LOG_BIN_TRUST_FUNCTION_CREATORS' AND UPPER(VARIABLE_VALUE) IN ('OFF','0');")" == 1 ]]
source_trigger_identity="$(wr_source_sql "SELECT CONCAT(TRIGGER_NAME,'|',DEFINER) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='wifi_roam' AND TRIGGER_NAME IN ('trg_statement_archives_no_update','trg_statement_archives_no_delete') ORDER BY TRIGGER_NAME;")"
[[ "$(wc -l <<< "$source_trigger_identity")" == 2 && "$source_trigger_identity" == *'wifi_roam_app@%'* ]]
mariadb() {
  local current seq first i name
  case "${*: -1}" in
    'FLUSH BINARY LOGS;')
      wr_source_sql 'FLUSH BINARY LOGS;' || return
      current="$(wr_source_sql 'SHOW MASTER STATUS;' | awk 'NR==1 {print $1}')" || return
      [[ "$current" =~ ^wifi-roam-bin\.[0-9]{6}$ && "$WR_REPLAY_FIRST_FILE" =~ ^wifi-roam-bin\.[0-9]{6}$ ]] || return 1
      seq=$((10#${current##*.})); first=$((10#${WR_REPLAY_FIRST_FILE##*.}))
      (( seq > first && seq - first < 50 )) || return 1
      for ((i=first; i<seq; i++)); do
        printf -v name 'wifi-roam-bin.%06d' "$i"
        docker cp "$WR_REPLAY_SOURCE_ID:/var/lib/mysql/$name" "$BINLOG_SOURCE_DIR/$name" || return
      done
      ;;
    'SHOW MASTER STATUS;') wr_source_sql 'SHOW MASTER STATUS;' ;;
    *) return 1 ;;
  esac
}
export -f mariadb wr_source_sql
bash "$checkout/infra/scripts/ship-mariadb-binlogs.sh"
expected_active="$(wr_source_sql 'SHOW MASTER STATUS;' | awk 'NR==1 {print $1}')"
mapfile -t manifests < <(find "$BINLOG_ARCHIVE_DIR" -maxdepth 1 -name 'chain-*.json' -type f)
[[ ${#manifests[@]} == 1 ]]
manifest="${manifests[0]}"
manifest_sha="$(sha256sum "$manifest" | cut -d' ' -f1)"
unset -f mariadb wr_source_sql
# Pin the client and server versions; no host mysql packages or public port.
export DB_HOST=127.0.0.1 DB_USER=root DB_NAME=wifi_roam
export DB_PASS="$(openssl rand -hex 24)"
recovery_id="$(MARIADB_ROOT_PASSWORD="$DB_PASS" docker run -d --name "${project}_recovery" -p 127.0.0.1::3306 -e MARIADB_ROOT_PASSWORD mariadb:10.11.19 --server-id=90243)"
export DB_PORT="$(docker port "$recovery_id" 3306/tcp | awk -F: 'NR==1 {print $NF}')"
mariadb() { docker run --rm -i --pull=never --network host -e MYSQL_PWD mariadb:10.11.19 mariadb "$@"; }
export -f mariadb
for attempt in {1..60}; do
  if [[ "$(MYSQL_PWD="$DB_PASS" mariadb --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" -N -B -e 'SELECT @@server_id;' 2>/dev/null || true)" == 90243 ]]; then break; fi
  sleep 1
done
# Preserve the source trigger DEFINER identity without copying any secret or
# exposing the recovery root to application code. The DB remains nonexistent
# until the authenticated restore runner creates it.
recovery_app_pass="$(openssl rand -hex 32)"
{
  printf "CREATE USER 'wifi_roam_app'@'%%' IDENTIFIED BY '%s';\n" "$recovery_app_pass"
  printf "%s\n" "GRANT ALL PRIVILEGES ON wifi_roam.* TO 'wifi_roam_app'@'%';"
} | MYSQL_PWD="$DB_PASS" mariadb --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" >/dev/null 2>&1
WR_ISOLATED_RECOVERY_TARGET=true WR_RECOVERY_TARGET_SERVER_ID=90243 bash "$checkout/restore.sh" --isolated-pitr "$snapshot" "$BINLOG_ARCHIVE_DIR" "$expected_active" "$manifest" "$manifest_sha"
# Boot only the old application code in a transient process, never an edge service.
# Its network namespace is the isolated target's, not the production lab's.
recovered_php() {
  DB_PASSWORD="$recovery_app_pass" docker run --rm --pull=never --network "container:$recovery_id" --env-file "$WIFI_ROAM_APP_ENV_FILE" \
    -e DB_HOST=127.0.0.1 -e DB_PORT=3306 -e DB_USERNAME=wifi_roam_app -e DB_PASSWORD --entrypoint php "$source_app_image" \
    -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"
}
[[ "$(MYSQL_PWD="$DB_PASS" mariadb --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" -N -B -e "SELECT CONCAT(TRIGGER_NAME,'|',DEFINER) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='wifi_roam' AND TRIGGER_NAME IN ('trg_statement_archives_no_update','trg_statement_archives_no_delete') ORDER BY TRIGGER_NAME;")" == "$source_trigger_identity" ]]
[[ "$(fingerprint recovered_php)" == "$expected_finance" ]]
[[ "$(page_fingerprint recovered_php)" == "$expected_pages" ]]
recovered_php '
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Modules\Operations\Services\RecoveryReconciliationService;
use App\Modules\Operations\Services\RollbackRecoveryService;
$state=app(RecoveryReconciliationService::class)->verifyAndReconcile();
if (!$state["passed"] || $state["quotas"]["total_confirmed_bytes_consumed"] < 900 || !Illuminate\Support\Facades\Schema::hasTable("lab_partial_migration") || !is_array(Cache::get(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY))) { throw new RuntimeException("ISOLATED_REPLAY_RECONCILIATION_FAILED"); }
if (DB::table("lab_partial_migration")->exists()) { throw new RuntimeException("UNEXPECTED_DISPOSABLE_MARKER_DATA"); }
// Only this known synthetic, empty DDL marker is safe to undo in the lab.
Illuminate\Support\Facades\Schema::drop("lab_partial_migration");
if (!app(RecoveryReconciliationService::class)->verifyAndReconcile()["passed"]) { throw new RuntimeException("ISOLATED_REPAIR_RECONCILIATION_FAILED"); }'
[[ "$(fingerprint recovered_php)" == "$expected_finance" ]]
[[ "$(page_fingerprint recovered_php)" == "$expected_pages" ]]
[[ "$(fingerprint)" == "$expected_finance" && "$(page_fingerprint)" == "$expected_pages" ]]
[[ -z "$(dc ps --status running -q nginx freeradius worker queue-reports scheduler)" ]]
echo 'HOST_SCHEMA_AUTHENTICATED_REPLAY_AND_ISOLATED_REPAIR_PASS (disposable; source retained and hold unchanged)'
