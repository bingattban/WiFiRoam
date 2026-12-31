#!/usr/bin/env python3
"""Static & contract integrity checks for Step 018: Independent Historical Reconciliation & Settlement."""

from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parents[2]


def read(rel: str) -> str:
    p = ROOT / rel
    assert p.is_file(), f"Missing required anchor: {rel}"
    return p.read_text(encoding="utf-8")


def test_independent_reconciliation_source_derivation_and_keyset_chunking() -> None:
    src = read("backend/app/Modules/Finance/Services/IndependentFinancialReconciliationService.php")

    # Read-only guarantee: zero INSERT/UPDATE/DELETE statements on financial tables
    for forbidden in ["->insert(", "->insertGetId(", "->update(", "->delete("]:
        assert forbidden not in src, f"Reconciliation must be strictly read-only, found {forbidden}"

    for required in [
        "public function runScopedReconciliation(",
        "public static function deriveExpectedStatementTotals(",
        "where('id', '>', $lastId)->orderBy('id')->limit($chunkSize)",
        "STATEMENT_GROSS_ENTITLEMENT_MISMATCH",
        "STATEMENT_ADJUSTMENTS_MISMATCH",
        "STATEMENT_HOLDS_MISMATCH",
        "STATEMENT_NET_PAYABLE_MISMATCH",
        "STATEMENT_NETWORK_LINE_MISMATCH",
        "STATEMENT_NETWORK_LINE_MISSING",
        "STATEMENT_ARCHIVE_MISSING",
        "STATEMENT_ARCHIVE_INTEGRITY_MISMATCH",
        "LEGACY_UNASSIGNED_PAYMENT",
    ]:
        assert required in src, f"Missing required reconciliation guard: {required}"


def test_legacy_unallocated_payments_and_network_allocation_guards() -> None:
    src = read("backend/app/Modules/Settlement/Services/NetworkPaymentAllocationService.php")

    for required in [
        "NETWORK_ALLOCATIONS_REQUIRED",
        "INVALID_NETWORK_ALLOCATION",
        "ALLOCATION_SUM_MISMATCH",
        "NETWORK_ALLOCATION_REVIEW_REQUIRED",
        "NETWORK_ALLOCATION_EXCEEDS_BALANCE",
        "unallocated_legacy_paid_amount",
    ]:
        assert required in src, f"Missing network allocation guard: {required}"


def test_cross_month_attribution_and_late_zero_rounded_usage() -> None:
    src = read("backend/app/Modules/Settlement/Services/CrossMonthAttributionService.php")

    for required in [
        "CLASSIFICATION_CROSS_MONTH_MEASURED_SPLIT",
        "CLASSIFICATION_CROSS_MONTH_STOP_OBSERVED_UNSPLIT",
        "OBSERVATION_TIMESTAMP_NO_SYNTHETIC_SPLIT",
        "zero_rounded_usage",
        "late_origin_statement_id",
        "reconcileLateAcceptedUsageAfterArchival",
    ]:
        assert required in src, f"Missing cross-month attribution guard: {required}"


def test_immutable_statement_archive_sha256_integrity() -> None:
    src = read("backend/app/Modules/Settlement/Services/StatementArchiveManagerService.php")

    for required in [
        "IMMUTABLE_ARCHIVE",
        "ARCHIVE_INTEGRITY_MISMATCH",
        "hash_equals((string) $row->snapshot_sha256, $computedSha256)",
        "verifyArchiveIntegrity",
        "restoreSnapshotPayload",
    ]:
        assert required in src, f"Missing statement archive guard: {required}"


def main() -> int:
    tests = [
        test_independent_reconciliation_source_derivation_and_keyset_chunking,
        test_legacy_unallocated_payments_and_network_allocation_guards,
        test_cross_month_attribution_and_late_zero_rounded_usage,
        test_immutable_statement_archive_sha256_integrity,
    ]
    for fn in tests:
        fn()
        print(f"PASS: {fn.__name__}")
    print(f"RECONCILIATION_SETTLEMENT_INTEGRITY_PASS ({len(tests)}/{len(tests)})")
    return 0


if __name__ == "__main__":
    sys.exit(main())
