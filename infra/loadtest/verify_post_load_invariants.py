#!/usr/bin/env python3
"""
Step 026 — Independent Post-Load Invariant Verifier (Read-Only MariaDB 10.11.19).

Run after k6-stage13-workload.js or run_stage13_benchmark.py on an isolated staging DB
to verify that fast load results never dropped work or violated financial/quota invariants:
  1. Zero negative customer wallet balances
  2. Zero byte/time quota conservation violations and conflicting active grants
  3. Zero duplicate accepted_usage_records per raw_observation_id
  4. Zero unbalanced or empty double-entry journal entries
  5. Zero FAILED / DEAD_LETTER outbox events
  6. Explicit reporting of pending and review-required outbox items (--require-drained rejects both)
"""

from __future__ import annotations

import argparse
import json
import shutil
import subprocess
import sys
from typing import Dict


INVARIANT_QUERIES: Dict[str, str] = {
    "negative_wallet_balances": (
        "SELECT COUNT(*) FROM customer_wallets WHERE balance < 0"
    ),
    "quota_conservation_violations": (
        "SELECT COUNT(*) FROM voucher_quotas "
        "WHERE (confirmed_bytes_consumed + active_bytes_reserved + uncertain_bytes_locked) > total_bytes_granted"
    ),
    "quota_time_conservation_violations": (
        "SELECT COUNT(*) FROM voucher_quotas "
        "WHERE (confirmed_seconds_consumed + active_seconds_reserved + uncertain_seconds_locked) > total_seconds_granted"
    ),
    "duplicate_active_grants": (
        "SELECT COUNT(*) FROM (SELECT voucher_id FROM quota_reservations "
        "WHERE state IN ('ACTIVE', 'UNCERTAIN') GROUP BY voucher_id HAVING COUNT(*) > 1) AS dup"
    ),
    "duplicate_accepted_usage_observations": (
        "SELECT COUNT(*) FROM ("
        "  SELECT raw_observation_id FROM accepted_usage_records "
        "  GROUP BY raw_observation_id HAVING COUNT(*) > 1"
        ") AS dup"
    ),
    "unbalanced_journal_entries": (
        "SELECT COUNT(*) FROM ("
        "  SELECT journal_entry_id FROM journal_lines "
        "  GROUP BY journal_entry_id HAVING SUM(debit_amount) <> SUM(credit_amount)"
        ") AS unbal"
    ),
    "journal_entries_without_lines": (
        "SELECT COUNT(*) FROM journal_entries AS je "
        "WHERE NOT EXISTS (SELECT 1 FROM journal_lines AS jl WHERE jl.journal_entry_id = je.id)"
    ),
    "outbox_failed_or_dead_letter": (
        "SELECT COUNT(*) FROM outbox_events WHERE status IN ('FAILED', 'DEAD_LETTER')"
    ),
    "outbox_pending": (
        "SELECT COUNT(*) FROM outbox_events WHERE status = 'PENDING'"
    ),
    "outbox_needs_review": (
        "SELECT COUNT(*) FROM outbox_events WHERE status = 'NEEDS_REVIEW'"
    ),
}


def parse_counts(output: str) -> Dict[str, int]:
    counts: Dict[str, int] = {}
    for line in output.splitlines():
        name, sep, value = line.partition("\t")
        if not sep or name not in INVARIANT_QUERIES or name in counts or not value.isascii() or not value.isdecimal():
            raise ValueError("Malformed, unexpected or duplicate invariant result.")
        counts[name] = int(value)
    if set(counts) != set(INVARIANT_QUERIES):
        raise ValueError("Incomplete invariant results.")
    return counts


def query_counts(host: str, port: str, user: str, db: str) -> Dict[str, int]:
    # All observations come from one read-only InnoDB snapshot, not separate
    # autocommit reads while workers are still changing the dataset.
    sql = (
        "SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ;\n"
        "START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY;\n"
        + "".join(f"SELECT '{name}', ({query});\n" for name, query in INVARIANT_QUERIES.items())
        + "COMMIT;\n"
    )
    result = subprocess.run(
        ["mariadb", "--protocol=TCP", "-h", host, "-P", port, "-u", user, "-D", db, "-N", "-B", "--raw"],
        input=sql, text=True, capture_output=True, check=True,
    )
    return parse_counts(result.stdout)


def evaluate_invariants(counts: Dict[str, int], require_drained: bool = False) -> Dict[str, object]:
    violations = []
    for key in INVARIANT_QUERIES:
        value = counts.get(key)
        if type(value) is not int or value < 0:
            violations.append(f"{key}=missing_or_invalid")
        elif value != 0 and (require_drained or key not in ("outbox_pending", "outbox_needs_review")):
            violations.append(f"{key}={value}")
    if set(counts) - set(INVARIANT_QUERIES):
        violations.append("unexpected_invariant_counts")
    return {
        "passed": len(violations) == 0,
        "counts": counts,
        "violations": violations,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description="Verify post-load MariaDB invariants (read-only).")
    parser.add_argument("--host", default="127.0.0.1")
    parser.add_argument("--port", default="3306")
    parser.add_argument("--user", required=False, default="")
    parser.add_argument("--db", required=False, default="")
    parser.add_argument("--require-drained", action="store_true")
    args = parser.parse_args()

    if not args.user or not args.db or shutil.which("mariadb") is None:
        print(
            json.dumps(
                {
                    "status": "BLOCKED",
                    "reason": "Live staging MariaDB client/credentials (--user, --db) unavailable.",
                },
                indent=2,
            )
        )
        return 2

    try:
        counts = query_counts(args.host, args.port, args.user, args.db)
    except (OSError, subprocess.CalledProcessError, ValueError):
        # Never publish SQL-client stderr (which may include connection details).
        print(json.dumps({"status": "BLOCKED", "reason": "Read-only MariaDB invariant query failed or returned incomplete results."}, indent=2))
        return 2
    report = evaluate_invariants(counts, require_drained=args.require_drained)
    print(json.dumps(report, indent=2))
    return 0 if report["passed"] else 1


if __name__ == "__main__":
    sys.exit(main())
