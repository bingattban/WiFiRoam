#!/usr/bin/env python3
"""Static & contract integrity checks for Step 019: Reports, Exports & Scoped Settlement Operations."""

from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parents[2]


def read(rel: str) -> str:
    p = ROOT / rel
    assert p.is_file(), f"Missing required anchor: {rel}"
    return p.read_text(encoding="utf-8")


def test_export_scope_and_reauthorization_guards() -> None:
    guard = read("backend/app/Modules/Exports/Services/ExportScopeGuard.php")
    scoped = read("backend/app/Modules/Exports/Services/ScopedReportExportService.php")
    bg = read("backend/app/Modules/Exports/Services/BackgroundReportSchedulerService.php")

    for req in ["public function snapshot(", "public function assertUnchanged(", "public function assertCanRead(", "array_diff($saved['partner_ids'], $current['partner_ids'])"]:
        assert req in guard, f"Missing ExportScopeGuard check: {req}"

    for req in ["assertUnchanged(", "assertCanRead(", "EXPORT_LINK_EXPIRED", "EXPORT_INTEGRITY_MISMATCH", "Storage::disk('local')", '"\\n"']:
        assert req in scoped, f"Missing ScopedReportExportService check: {req}"
    # Audit metadata must never dump tableRows or report binary
    audit_block = scoped[scoped.find("$this->audit->record("):scoped.find(");", scoped.find("$this->audit->record("))]
    assert "'rows' =>" not in audit_block and "'binary' =>" not in audit_block and "tableRows" not in audit_block.replace("count($tableRows)", "")

    for req in [
        "EXPORT_ROW_LIMIT_EXCEEDED",
        "EXPORT_IDEMPOTENCY_CONFLICT",
        "EXPORT_LINK_EXPIRED",
        "REPORT_QUEUE_REQUIRES_SHARED_DATABASE",
        "issueDownloadTicket(",
        "purgeExpiredArtifacts(",
        "lazyById(200)",
    ]:
        assert req in bg, f"Missing BackgroundReportSchedulerService check: {req}"


def test_ooxml_and_tabular_mapper_precision_and_safety() -> None:
    xlsx = read("backend/app/Modules/Exports/Services/OoxmlSpreadsheetWriter.php")
    mapper = read("backend/app/Modules/Exports/Services/ReportExportTabularMapper.php")

    for req in ['rightToLeft="1"', 'strlen($digits) > 15', '"\\n"', "0.0000"]:
        assert req in xlsx, f"Missing OoxmlSpreadsheetWriter check: {req}"

    assert "$r->journal_entry_id !== null ? (int) $r->journal_entry_id : null" in mapper
    assert "(int) $r->journal_entry_id," not in mapper


def test_authoritative_report_and_settlement_controller_guards() -> None:
    rep = read("backend/app/Modules/Operations/Services/AuthoritativeReportService.php")
    ctrl = read("backend/app/Modules/Settlement/Http/Controllers/FinanceSettlementController.php")

    for req in ["SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY", "EXPORT_REQUIRES_REPEATABLE_READ", "authorizeReportType("]:
        assert req in rep, f"Missing AuthoritativeReportService check: {req}"

    for req in ["canManageFinance()", "canReadPartnerFinancials()", "FORBIDDEN_TENANT_SCOPE"]:
        assert req in ctrl, f"Missing FinanceSettlementController check: {req}"


def main() -> int:
    tests = [
        test_export_scope_and_reauthorization_guards,
        test_ooxml_and_tabular_mapper_precision_and_safety,
        test_authoritative_report_and_settlement_controller_guards,
    ]
    for fn in tests:
        fn()
        print(f"PASS: {fn.__name__}")
    print(f"REPORT_EXPORT_SETTLEMENT_OPS_INTEGRITY_PASS ({len(tests)}/{len(tests)})")
    return 0


if __name__ == "__main__":
    sys.exit(main())
