#!/usr/bin/env python3
"""Static and contract integrity checks for Step 015 (Wallet, Purchase, Funding, Voucher Integrity)."""

from pathlib import Path
import unittest


REPO_ROOT = Path(__file__).resolve().parents[2]


def _method_slice(src: str, signature: str) -> str:
    start = src.index(signature)
    next_pub = src.find("\n    public function ", start + len(signature))
    return src[start:] if next_pub == -1 else src[start:next_pub]


class WalletPurchaseIntegrityTest(unittest.TestCase):
    def test_schema_enforces_non_negative_balances_and_decimal_18_4(self) -> None:
        mig = (
            REPO_ROOT
            / "backend/database/migrations/2026_12_25_000001_create_customer_wallets_and_purchases_tables.php"
        ).read_text(encoding="utf-8")
        self.assertIn("decimal('balance', 18, 4)", mig)
        self.assertIn("chk_customer_wallet_non_negative CHECK (balance >= 0)", mig)
        self.assertIn("chk_cwt_non_negative_after CHECK (balance_after >= 0)", mig)
        self.assertIn("chk_cwt_positive_amount CHECK (amount > 0)", mig)
        self.assertIn("cwrr_approval_idem_uniq", mig)

        reg_mig = (
            REPO_ROOT
            / "backend/database/migrations/2026_12_25_000005_create_wallet_funding_evidence_registry_tables.php"
        ).read_text(encoding="utf-8")
        self.assertIn("wfer_identity_hash_uniq", reg_mig)
        self.assertIn("decimal('amount', 18, 4)", reg_mig)

    def test_evidence_scanning_runs_outside_finance_db_transactions(self) -> None:
        wallet_src = (
            REPO_ROOT / "backend/app/Modules/Customers/Services/CustomerWalletService.php"
        ).read_text(encoding="utf-8")
        submit_body = _method_slice(wallet_src, "function submitRechargeRequest(")
        self.assertLess(
            submit_body.index("prepareAttachmentBatch("),
            submit_body.index("DB::transaction("),
            "Attachment validation/scanning must execute before opening DB::transaction",
        )

        ev_src = (
            REPO_ROOT / "backend/app/Modules/Customers/Services/RechargeEvidenceService.php"
        ).read_text(encoding="utf-8")
        store_body = _method_slice(ev_src, "function storeAttachments(")
        self.assertIn("prepareAttachmentBatch(", store_body)
        self.assertNotIn("DB::transaction(", store_body)

        rescan_body = _method_slice(ev_src, "function rescanLegacyEvidence(")
        self.assertLess(
            rescan_body.index("validateAndInspectFile("),
            rescan_body.index("DB::transaction("),
        )

    def test_funding_reconciliation_is_strictly_read_only(self) -> None:
        recon_src = (
            REPO_ROOT / "backend/app/Modules/Customers/Services/FundingReconciliationService.php"
        ).read_text(encoding="utf-8")
        self.assertIn("'read_only_audit' => true", recon_src)
        self.assertIn("'balances_modified' => false", recon_src)
        for forbidden in ("->update(", "->insert(", "->insertGetId(", "->delete("):
            self.assertNotIn(forbidden, recon_src)

    def test_partner_module_has_no_wallet_or_customer_purchase_access(self) -> None:
        partners_dir = REPO_ROOT / "backend/app/Modules/Partners"
        for php_file in partners_dir.rglob("*.php"):
            text = php_file.read_text(encoding="utf-8")
            for forbidden in (
                "customer_wallets",
                "customer_wallet_transactions",
                "customer_card_purchases",
                "customer_purchase_orders",
                "customer_wallet_recharge_requests",
            ):
                self.assertNotIn(forbidden, text, f"{php_file} must not access {forbidden}")

    def test_funded_issuance_enforces_promotional_grant_idempotency_conflict_check(self) -> None:
        src = (
            REPO_ROOT / "backend/app/Modules/Finance/Services/FundedIssuanceService.php"
        ).read_text(encoding="utf-8")
        self.assertIn("buildPromotionalGrantJournalKey(", src)
        self.assertIn("assertPromotionalGrantReplayMatches(", src)
        self.assertIn("PROMO_GRANT_IDEMPOTENCY_CONFLICT", src)


if __name__ == "__main__":
    unittest.main()
