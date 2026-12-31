#!/usr/bin/env python3
"""Static & contract integrity checks for Step 017: Usage Rating, Commission, and Precision."""

from pathlib import Path
import re
import sys

ROOT = Path(__file__).resolve().parents[2]


def read(rel: str) -> str:
    p = ROOT / rel
    assert p.is_file(), f"Missing required anchor: {rel}"
    return p.read_text(encoding="utf-8")


def test_zero_float_bcmath_precision() -> None:
    money = read("backend/app/Modules/Core/Services/MoneyCalculatorService.php")
    agg = read("backend/app/Modules/Billing/Services/BillingRoundingAggregatorService.php")

    assert "bcadd(" in money and "bcsub(" in money and "bcmul(" in money and "bcdiv(" in money
    assert "ROUND_HALF_UP" in money and "ROUND_HALF_EVEN" in money
    assert re.search(r"\(float\)|floatval\(", money) is None, "Float cast forbidden in MoneyCalculatorService"
    assert re.search(r"\(float\)|floatval\(", agg) is None, "Float cast forbidden in BillingRoundingAggregatorService"
    assert "DECIMAL_BYTES_PER_GB = '1000000000'" in agg
    assert "SECONDS_PER_HOUR = '3600'" in agg
    assert "where('status', '!=', 'REVERSED')" in agg


def test_usage_billing_lock_order_zero_rounded_and_time_only_guard() -> None:
    src = read("backend/app/Modules/Billing/Services/UsageBillingService.php")

    # Canonical lock order markers
    for marker in [
        "from('packages')",
        "from('vouchers')",
        "from('accepted_usage_records')",
        "from('outbox_events')",
        "from('partners')",
        "from('monthly_statements')",
    ]:
        assert marker in src or marker.replace("from(", "table(") in src, f"Missing table lock marker {marker}"

    # Zero-rounded usage skips fake journal entry
    assert "$zeroRounded" in src
    assert "'journal_entry_id' => $journalEntryId" in src
    assert "TIME_ONLY_TARIFF_NOT_APPROVED" in src
    assert "OUTBOX_LEASE_SECONDS" in src
    assert "MAX_OUTBOX_ATTEMPTS" in src


def test_tariff_manager_immutability_and_scope_guards() -> None:
    src = read("backend/app/Modules/Billing/Services/TariffManagerService.php")

    for required in [
        "OPEN_PLAN",
        "TIME_ONLY_APPROVED",
        "assertNetworkOwner",
        "assertNoRatedHistoryAfter",
        "RATED_HISTORY_REWRITE_REJECTED",
        "AMBIGUOUS_TARIFF_SCOPE",
        "AMBIGUOUS_COMMISSION_SCOPE",
        "NETWORK_SCOPE_INVALID",
    ]:
        assert required in src, f"Missing tariff guard: {required}"


def test_anomaly_hold_lock_order_and_idempotency_conflict() -> None:
    src = read("backend/app/Modules/Billing/Services/BillingAnomalyHoldService.php")

    ent_pos = src.find("DB::table('partner_entitlements')->where('id', $entitlementId)->lockForUpdate()")
    hold_pos = src.find("DB::table('billing_anomaly_holds')")
    assert ent_pos != -1 and hold_pos != -1 and ent_pos < hold_pos, "Canonical lock order broken in BillingAnomalyHoldService"
    assert "->orderBy('id')" in src
    assert "ANOMALY_HOLD_IDEMPOTENCY_CONFLICT" in src
    assert "(int) $existingGlobal->partner_entitlement_id !== $entitlementId" in src


def test_preview_posting_and_reconciliation_contracts() -> None:
    ctrl = read("backend/app/Modules/Billing/Http/Controllers/BillingController.php")
    tpl = read("backend/app/Modules/Finance/Services/FinancialPostingTemplateService.php")
    rec = read("backend/app/Modules/Billing/Services/BillingReconciliationService.php")

    assert "public function previewEffectiveBillingRules" in ctrl
    assert "denyUnlessFinanceAuthorized" in ctrl
    assert "resolveApprovedTariffAt" in ctrl
    assert "resolvePlatformCommissionAt" in ctrl

    assert "CUSTOMER_REFUND_DISABLED_BY_POLICY" in tpl
    assert "PARTNER_USAGE_ENTITLEMENT" in rec
    assert "ledger_reconciled" in rec


def main() -> int:
    tests = [
        test_zero_float_bcmath_precision,
        test_usage_billing_lock_order_zero_rounded_and_time_only_guard,
        test_tariff_manager_immutability_and_scope_guards,
        test_anomaly_hold_lock_order_and_idempotency_conflict,
        test_preview_posting_and_reconciliation_contracts,
    ]
    for fn in tests:
        fn()
        print(f"PASS: {fn.__name__}")
    print(f"BILLING_PRECISION_INTEGRITY_PASS ({len(tests)}/{len(tests)})")
    return 0


if __name__ == "__main__":
    sys.exit(main())
