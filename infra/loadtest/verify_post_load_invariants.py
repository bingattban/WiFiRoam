#!/usr/bin/env python3
"""
Step 026 — Independent Post-Load Invariant Verifier (Read-Only MariaDB 10.11.19).

Run after k6-stage13-workload.js or run_stage13_benchmark.py on an isolated staging DB
to verify that fast load results never dropped work or violated financial/quota invariants:
  1. Zero negative customer wallet balances
  2. Zero voucher quota conservation violations
  3. Zero duplicate accepted_usage_records per raw_observation_id
  4. Zero unbalanced double-entry journal entries
  5. Zero FAILED / DEAD_LETTER outbox events
  6. Explicit reporting of pending outbox & anomaly counts (optional --require-drained)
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
        "SELECT COUNT(*) FROM customer_wallets WHERE available_balance < 0"
    ),
    "quota_conservation_violations": (
        "SELECT COUNT(*) FROM voucher_quotas "
        "WHERE (confirmed_bytes_consumed + active_bytes_reserved + uncertain_bytes_locked) > total_bytes_granted"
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


def query_scalar(host: str, port: str, user: str, db: str, sql: str) -> int:
    out = subprocess.check_output(
        ["mariadb", "-h", host, "-P", port, "-u", user, "-D", db, "-N", "-B", "-e", sql],
        text=True,
    ).strip()
    return int(out)


def evaluate_invariants(counts: Dict[str, int], require_drained: bool = False) -> Dict[str, object]:
    violations = []
    for key in (
        "negative_wallet_balances",
        "quota_conservation_violations",
        "duplicate_accepted_usage_observations",
        "unbalanced_journal_entries",
        "outbox_failed_or_dead_letter",
    ):
        if counts.get(key, 0) != 0:
            violations.append(f"{key}={counts.get(key)}")
    if require_drained and counts.get("outbox_pending", 0) != 0:
        violations.append(f"outbox_pending={counts.get('outbox_pending')}")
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

    counts = {
        name: query_scalar(args.host, args.port, args.user, args.db, sql)
        for name, sql in INVARIANT_QUERIES.items()
    }
    report = evaluate_invariants(counts, require_drained=args.require_drained)
    print(json.dumps(report, indent=2))
    return 0 if report["passed"] else 1


if __name__ == "__main__":
    sys.exit(main())
