#!/usr/bin/env python3
"""Static integrity gate for Step 024 (Durable Outbox and Database Scalability)."""

from __future__ import annotations

import pathlib
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]


def fail(msg: str) -> None:
    print(f"FAIL: {msg}", file=sys.stderr)
    sys.exit(1)


def check_outbox_billing_worker() -> None:
    src = (ROOT / "backend/app/Modules/Billing/Services/UsageBillingService.php").read_text(encoding="utf-8")
    for token in (
        "min($batchLimit, 1000)",
        "billing_lease_token",
        "billing_lease_until_utc",
        "DEAD_LETTER",
        "NEEDS_REVIEW",
        "OUTBOX_LEASE_LOST:",
    ):
        if token not in src:
            fail(f"UsageBillingService.php missing durable outbox safeguard: {token}")
    print("PASS: UsageBillingService bounded outbox relay, lease fencing, backoff & poison isolation")


def check_disconnect_and_email_workers() -> None:
    coa = (ROOT / "backend/app/Modules/RadiusGateway/Services/RadiusDisconnectDispatcher.php").read_text(encoding="utf-8")
    for token in ("min(100, $limit)", "dispatch_lease_until_utc", "dispatch_attempt_uuid", "MAX_ATTEMPTS = 3"):
        if token not in coa:
            fail(f"RadiusDisconnectDispatcher.php missing bounded lease safeguard: {token}")

    mail = (ROOT / "backend/app/Modules/Customers/Services/CustomerStatusEmailService.php").read_text(encoding="utf-8")
    for token in ("->limit(20)", "MAX_ATTEMPTS = 3", "lockForUpdate()", "DELIVERY_UNCONFIRMED"):
        if token not in mail:
            fail(f"CustomerStatusEmailService.php missing bounded claim-before-IO safeguard: {token}")
    print("PASS: RadiusDisconnectDispatcher & CustomerStatusEmailService bounded leases & claim-before-I/O")


def check_chunked_sweeps_and_reconciliation() -> None:
    sess = (ROOT / "backend/app/Modules/Roaming/Services/SessionLifecycleRecoveryService.php").read_text(encoding="utf-8")
    if "->chunkById(200," not in sess:
        fail("SessionLifecycleRecoveryService.php must use chunkById(200) for session sweeps.")

    recon = (ROOT / "backend/app/Modules/Finance/Services/IndependentFinancialReconciliationService.php").read_text(encoding="utf-8")
    if "runScopedReconciliation" not in recon or "->limit($chunkSize)" not in recon:
        fail("IndependentFinancialReconciliationService.php must preserve keyset-chunked reconciliation.")

    exports = (ROOT / "backend/app/Modules/Exports/Services/BackgroundReportSchedulerService.php").read_text(encoding="utf-8")
    if "count($batch) === 200" not in exports:
        fail("BackgroundReportSchedulerService.php must preserve 200-item orphan purge batching.")
    print("PASS: Keyset chunking preserved across SessionLifecycleRecovery, FinancialReconciliation & Exports")


def check_composite_worker_indexes() -> None:
    outbox_mig = (ROOT / "backend/database/migrations/2026_12_30_010002_add_billing_outbox_leases.php").read_text(encoding="utf-8")
    for idx in ("ix_billing_outbox_pending", "ix_billing_outbox_voucher_order"):
        if idx not in outbox_mig:
            fail(f"Missing billing outbox composite index: {idx}")

    worker_mig = (ROOT / "backend/database/migrations/2026_12_31_000002_add_durable_worker_polling_indexes.php").read_text(encoding="utf-8")
    for idx in ("ix_notifications_worker_due", "ix_roaming_sessions_state_interim"):
        if idx not in worker_mig:
            fail(f"Missing durable worker polling index: {idx}")
    print("PASS: Composite worker-polling indexes present on outbox_events, notifications & roaming_sessions")


def main() -> None:
    check_outbox_billing_worker()
    check_disconnect_and_email_workers()
    check_chunked_sweeps_and_reconciliation()
    check_composite_worker_indexes()
    print("DURABLE_OUTBOX_AND_SCALABILITY_INTEGRITY_PASS")


if __name__ == "__main__":
    main()
