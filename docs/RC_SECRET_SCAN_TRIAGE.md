# VIS-05 RC — reviewed Gitleaks false positives

Evidence: Core PR run 51923520388, job 160536148638; Gitleaks 8.24.3, 14 findings, all generic-api-key in import commit 25f255cff0599911e6737abee877dfc3063afea6.

Each exact historical finding is recorded in .gitleaksignore after source review. None of the entries exempts an entire path, rule, or future commit. The required scanner still runs against the candidate history. Do not add a fingerprint without reviewing its source and data flow; genuine credentials require revocation/rotation and owner-approved history remediation.

| File | Line(s) | Reason |
|---|---|---|
| BackupAndRecoveryGoogleDriveTest.php | 368 | Deterministic HMAC test vector passed explicitly into isolated receipt verification. |
| CustomerMultiCardPurchaseTest.php | 251 | Test-only idempotency request identifier. |
| CustomerWalletAndAccountingTest.php | 222, 290, 586, 873 | Test-only idempotency request identifiers; not authentication credentials. |
| WalletRechargeEvidenceTest.php | 326 | Test-only idempotency request identifier. |
| HotspotLoginPageManagementTest.php | 447 | Test-only idempotency request identifier. |
| FinancialLedgerIntegrityAndReconciliationStage06Test.php | 505, 522 | Test-only idempotency request identifiers. |
| Stage13ReliabilityAndRecoveryTest.php | 254 | Literal synthetic voucher secret used only to assert redaction; not a provisioned voucher. |
| WiFiRoam-Complete-Screen-Implementation-Prompt-EN-v4.0.txt | 384 | Plain-language screen-flow requirements; no credential material. |
| audit-v4-traceability.py | 65 | Owner-decision document identifiers, not service keys. |
| verify_stage12_customer_roaming.sh | 25 | Synthetic disposable FreeRADIUS lab fixture / shell variable in the lab harness, not live credentials. |

The scanner must still pass on the exact updated candidate. This review is not a production secret inventory or field qualification.
