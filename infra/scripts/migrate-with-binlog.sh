#!/usr/bin/env bash
# Shared by the isolated Compose smoke and the protected installer. Source only
# in a caller that defines dc() for its own Docker Compose project. Root stays
# in the database container; the application migration account never gets SUPER.
wr_db_root_sql() {
  dc exec -T mariadb sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb --protocol=socket --user=root -N -B -e "$1"' sh "$1"
}

# MariaDB exposes boolean system variables differently in string and numeric
# contexts. Compare named variables, normalize ON/OFF (or 1/0), and count matches
# in SQL rather than comparing a string-concatenated CLI representation.
wr_require_durable_binlog() {
  local observed
  observed="$(wr_db_root_sql "SELECT COUNT(*) FROM information_schema.GLOBAL_VARIABLES WHERE (VARIABLE_NAME='LOG_BIN' AND UPPER(VARIABLE_VALUE) IN ('ON','1')) OR (VARIABLE_NAME='BINLOG_FORMAT' AND UPPER(VARIABLE_VALUE)='ROW') OR (VARIABLE_NAME='BINLOG_ROW_IMAGE' AND UPPER(VARIABLE_VALUE)='FULL') OR (VARIABLE_NAME='SYNC_BINLOG' AND VARIABLE_VALUE='1');")" || {
    echo 'MIGRATION_BINLOG_PREFLIGHT_QUERY_FAILED' >&2
    return 1
  }
  if [[ "$observed" != 4 ]]; then
    echo 'MIGRATION_BINLOG_PREFLIGHT_REJECTED: expected log_bin=ON, ROW, FULL, sync_binlog=1; observed:' >&2
    wr_db_root_sql "SELECT VARIABLE_NAME, VARIABLE_VALUE FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME IN ('LOG_BIN','BINLOG_FORMAT','BINLOG_ROW_IMAGE','SYNC_BINLOG') ORDER BY VARIABLE_NAME;" >&2 || true
    return 1
  fi
}

wr_trigger_ddl_policy() {
  wr_db_root_sql "SELECT CASE WHEN UPPER(VARIABLE_VALUE) IN ('OFF','0') THEN 'CLOSED' WHEN UPPER(VARIABLE_VALUE) IN ('ON','1') THEN 'OPEN' ELSE 'UNKNOWN' END FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME='LOG_BIN_TRUST_FUNCTION_CREATORS';"
}

wr_set_trigger_ddl_policy() {
  local value="$1" expected
  case "$value" in
    0) expected=CLOSED ;;
    1) expected=OPEN ;;
    *) return 1 ;;
  esac
  if ! wr_db_root_sql "SET GLOBAL log_bin_trust_function_creators=$value;" >/dev/null; then
    echo 'MIGRATION_TRIGGER_POLICY_SET_FAILED' >&2
    return 1
  fi
  if [[ "$(wr_trigger_ddl_policy)" != "$expected" ]]; then
    echo "MIGRATION_TRIGGER_POLICY_VERIFICATION_FAILED expected=$expected" >&2
    return 1
  fi
}

wr_migrate_with_binlog() (
  set -Eeuo pipefail
  running="$(dc ps --status running --services)"
  if grep -Eq '^(nginx|freeradius|worker|scheduler|queue-reports)$' <<< "$running"; then
    echo 'MIGRATION_WINDOW_REFUSED_EDGE_RUNNING' >&2
    exit 1
  fi
  wr_require_durable_binlog
  # Reset an interrupted installer window before making the next bounded attempt.
  wr_set_trigger_ddl_policy 0
  close_window() {
    local code=$?
    trap - EXIT
    if ! wr_set_trigger_ddl_policy 0; then
      echo 'MIGRATION_WINDOW_RESTORE_FAILED_KEEP_EDGE_STOPPED' >&2
      exit 1
    fi
    exit "$code"
  }
  trap close_window EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  wr_set_trigger_ddl_policy 1
  echo 'MIGRATION_WINDOW_OPEN (durable ROW/FULL binlogging verified; edge stopped)'
  "$@"
)
