#!/usr/bin/env bash
# Shared by the isolated Compose smoke and the protected installer. Source only
# in a caller that defines dc() for its own Docker Compose project. Root stays
# in the database container; the application migration account never gets SUPER.
wr_db_root_sql() {
  dc exec -T mariadb sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb --protocol=socket --user=root -N -B -e "$1"' sh "$1"
}

wr_migrate_with_binlog() (
  set -Eeuo pipefail
  running="$(dc ps --status running --services)"
  if grep -Eq '^(nginx|freeradius|worker|scheduler|queue-reports)$' <<< "$running"; then
    echo 'MIGRATION_WINDOW_REFUSED_EDGE_RUNNING' >&2
    exit 1
  fi
  [[ "$(wr_db_root_sql 'SELECT CONCAT(@@GLOBAL.log_bin,"|",@@GLOBAL.binlog_format,"|",@@GLOBAL.binlog_row_image,"|",@@GLOBAL.sync_binlog);')" == '1|ROW|FULL|1' ]]
  # Reset an interrupted installer window before making the next bounded attempt.
  [[ "$(wr_db_root_sql 'SET GLOBAL log_bin_trust_function_creators=0; SELECT @@GLOBAL.log_bin_trust_function_creators;')" == 0 ]]
  close_window() {
    local code=$?
    trap - EXIT
    if [[ "$(wr_db_root_sql 'SET GLOBAL log_bin_trust_function_creators=0; SELECT @@GLOBAL.log_bin_trust_function_creators;')" != 0 ]]; then
      echo 'MIGRATION_WINDOW_RESTORE_FAILED_KEEP_EDGE_STOPPED' >&2
      exit 1
    fi
    exit "$code"
  }
  trap close_window EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  [[ "$(wr_db_root_sql 'SET GLOBAL log_bin_trust_function_creators=1; SELECT @@GLOBAL.log_bin_trust_function_creators;')" == 1 ]]
  "$@"
)
