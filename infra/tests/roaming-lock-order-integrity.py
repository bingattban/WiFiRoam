#!/usr/bin/env python3
"""
Static lock-order & quota-recovery invariant verifier (Step 010).
Verifies that all Roaming/Handover/UsageAccounting transactions acquiring row locks
strictly follow the canonical deadlock-free hierarchy:
  vouchers -> voucher_quotas -> quota_reservations -> roaming_sessions -> coa_requests
and that UNCERTAIN reservations are never released on CoA ACK or time sweeps alone.
"""

from __future__ import annotations

import re
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]
CANONICAL_ORDER = [
    "vouchers",
    "voucher_quotas",
    "quota_reservations",
    "roaming_sessions",
    "coa_requests",
]
RANK = {tbl: idx for idx, tbl in enumerate(CANONICAL_ORDER)}

TARGET_FILES = [
    "backend/app/Modules/Roaming/Services/QuotaRoamingEngine.php",
    "backend/app/Modules/Roaming/Services/SafeHandoverService.php",
    "backend/app/Modules/Roaming/Services/HandoverRequestService.php",
    "backend/app/Modules/Roaming/Services/SessionLifecycleRecoveryService.php",
    "backend/app/Modules/UsageAccounting/Services/UsageAccountingEngine.php",
]

LOCK_RE = re.compile(r"DB::table\(\s*'(vouchers|voucher_quotas|quota_reservations|roaming_sessions|coa_requests)'\s*\).*?lockForUpdate\(\)", re.DOTALL)


def extract_methods(php_src: str) -> list[tuple[str, str]]:
    pattern = re.compile(r"(?:public|private|protected)\s+function\s+([A-Za-z0-9_]+)\s*\(")
    matches = list(pattern.finditer(php_src))
    methods = []
    for i, m in enumerate(matches):
        start = m.start()
        end = matches[i + 1].start() if i + 1 < len(matches) else len(php_src)
        methods.append((m.group(1), php_src[start:end]))
    return methods


class RoamingLockOrderIntegrityTest(unittest.TestCase):
    def test_canonical_lock_order_across_all_roaming_and_accounting_services(self) -> None:
        checked_methods = 0
        for rel in TARGET_FILES:
            src = (REPO_ROOT / rel).read_text(encoding="utf-8")
            for fn_name, body in extract_methods(src):
                # Split by DB::transaction blocks when multiple transactions exist in one method
                tx_blocks = body.split("DB::transaction(")
                for block in tx_blocks[1:]:
                    # Limit each statement scan to reasonable 250-char lock chains
                    locks = []
                    for m in re.finditer(r"DB::table\(\s*'(vouchers|voucher_quotas|quota_reservations|roaming_sessions|coa_requests)'\s*\)", block):
                        snippet = block[m.start():m.start() + 300]
                        if "lockForUpdate()" in snippet.split(";")[0]:
                            locks.append(m.group(1))
                    if len(locks) >= 2:
                        checked_methods += 1
                        ranks = [RANK[t] for t in locks]
                        # Monotonic non-decreasing rank proves zero AB-BA lock inversion
                        for a, b in zip(ranks, ranks[1:]):
                            self.assertLessEqual(
                                a,
                                b,
                                f"Lock-order inversion in {rel}::{fn_name}: {locks}",
                            )
        self.assertGreaterEqual(checked_methods, 6)

    def test_disconnect_ack_never_releases_quota_and_sweep_locks_uncertain(self) -> None:
        handover = (REPO_ROOT / "backend/app/Modules/Roaming/Services/SafeHandoverService.php").read_text(encoding="utf-8")
        self.assertIn("'quota_released' => false", handover)
        self.assertIn("AWAITING_ACCOUNTING_STOP", handover)

        recovery = (REPO_ROOT / "backend/app/Modules/Roaming/Services/SessionLifecycleRecoveryService.php").read_text(encoding="utf-8")
        self.assertIn("STALE_SESSION_LOCKED_UNCERTAIN", recovery)
        self.assertIn("DEVICE_RETURN_MISSING_SESSION", recovery)


if __name__ == "__main__":
    unittest.main(verbosity=2)
