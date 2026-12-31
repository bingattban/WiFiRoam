#!/usr/bin/env python3
"""Static & unit integrity gate for Step 026 (Measured Load, Spike, Soak, and Capacity)."""

from __future__ import annotations

import importlib.util
import pathlib
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]


def fail(msg: str) -> None:
    print(f"FAIL: {msg}", file=sys.stderr)
    sys.exit(1)


def check_k6_workload_integrity() -> None:
    k6 = (ROOT / "infra/loadtest/k6-stage13-workload.js").read_text(encoding="utf-8")
    for token in (
        "WIFI_ROAM_LOADTEST_STAGING !== '1'",
        "new Set(vouchers.map(v => v.username)).size !== RADIUS_VUS",
        "status_type: 'Start'",
        "status_type: 'Interim-Update'",
        "status_type: 'Stop'",
        "data.processing_status === (duplicate ? 'DEDUPLICATED' : 'ACCEPTED')",
        "stage13_http_errors: ['rate<0.01']",
        "stage13_radius_dedup_checks:",
    ):
        if token not in k6:
            fail(f"k6-stage13-workload.js missing required workload safeguard: {token}")
    print("PASS: k6-stage13-workload.js staging opt-in, unique VUs/vouchers, Start/Interim/Replay/Stop & thresholds")


def check_post_load_invariant_evaluator() -> None:
    spec = importlib.util.spec_from_file_location(
        "verify_post_load_invariants",
        ROOT / "infra/loadtest/verify_post_load_invariants.py",
    )
    assert spec and spec.loader
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)

    clean = {k: 0 for k in mod.INVARIANT_QUERIES}
    res_clean = mod.evaluate_invariants(clean, require_drained=True)
    if not res_clean["passed"] or res_clean["violations"] != []:
        fail(f"Clean counts should pass: {res_clean}")

    bad_wallet = dict(clean, negative_wallet_balances=1)
    if mod.evaluate_invariants(bad_wallet)["passed"]:
        fail("Negative wallet balance must fail post-load invariants.")

    bad_quota = dict(clean, quota_conservation_violations=2)
    if mod.evaluate_invariants(bad_quota)["passed"]:
        fail("Quota conservation violation must fail post-load invariants.")

    bad_ledger = dict(clean, unbalanced_journal_entries=1)
    if mod.evaluate_invariants(bad_ledger)["passed"]:
        fail("Unbalanced journal entries must fail post-load invariants.")

    bad_outbox = dict(clean, outbox_failed_or_dead_letter=1)
    if mod.evaluate_invariants(bad_outbox)["passed"]:
        fail("Dead-lettered outbox events must fail post-load invariants.")

    pending_drained = dict(clean, outbox_pending=5)
    if mod.evaluate_invariants(pending_drained, require_drained=True)["passed"]:
        fail("Pending outbox must fail when require_drained=True.")

    print("PASS: verify_post_load_invariants.py evaluator rejects all 5 violation classes & undrained backlog")


def main() -> None:
    check_k6_workload_integrity()
    check_post_load_invariant_evaluator()
    print("LOAD_AND_CAPACITY_INTEGRITY_PASS")


if __name__ == "__main__":
    main()
