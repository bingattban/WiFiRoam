# Step 03 Account Lifecycle Governance & Verification Record (`R-007`, `R-008`, `R-009`)

- **Date**: 2026-12-28
- **Base `main` SHA**: `1d1d72d0d3ca2c34709a0203bb98daebd215aac9`
- **Scope**: `05-Step-03-Account-Lifecycle.md` (exclusively `R-007`, `R-008`, `R-009`)

## R-007 — Sensitive Account Modification Ownership Proof (`P0`)
- **Enforced controls**:
  - Protected `evidence_reference` column (`VARCHAR(100)`, strict pattern `/\A[A-Za-z0-9._:\/-]+\z/`) stored on `customer_account_modification_requests` and audited (no raw identity document storage, no phone OTP).
  - Mandatory `evidence_reference` and reviewer reauthentication (`current_password`, plus 6-digit `totp_code` when reviewer MFA is enabled) on sensitive identity (`email` / `phone`) approvals.
  - Deterministic deadlock-free locking of reviewer and customer rows; explicit rejection of `SELF_REVIEW_FORBIDDEN`, unauthorized/inactive reviewers, duplicate canonical email/phone collisions inside transaction, and `MODIFICATION_REQUEST_ALREADY_PROCESSED` replays.
  - Atomic revocation of Sanctum tokens, sessions, `remember_token`, `password_reset_tokens`, `email_verification_tokens`, and `PENDING`/`APPROVED` `account_recovery_reviews` on sensitive identity change, with controlled in-app + verified-email notification (no SMTP to unverified addresses).

## R-008 — Account Suspension, Closure & Partially-Used Expired Card Rule (`P1`)
- **Verified lifecycle invariants**:
  - `SUSPENDED` / `SECURITY_SUSPENDED` with optional future UTC `review_at_utc` never auto-reactivates when due; explicit authorized reactivation with reason and audit record is required.
  - Purchased vouchers continue operating normally during customer suspension and are never altered by account status changes.
  - Closure fails closed on pending modification/recharge requests, non-zero wallet balance, open `wallet_funding_duplicate_flags`, unverified voucher links, or uncleared purchased card obligations; wallet is frozen and journal/card history is preserved.
- **Partially-used expired card closure rule (ADR-011 aligned)**:
  - Any purchased prepaid card that is `EXPIRED` with partial usage (`confirmed_bytes_consumed < total_bytes_granted`) or unexhausted liability MUST **fail closed** with `ACCOUNT_CLOSURE_CARD_REVIEW_REQUIRED`.
  - The system MUST NOT issue an automatic wallet refund, MUST NOT recognize breakage revenue, and MUST NOT mutate historical journal entries during account closure; any exceptional resolution requires a separate authorized accounting/governance decision outside the account-closure endpoint.

## R-009 — Status Notification Decoupling, Retries & Unverified Channel Visibility (`P1`)
- **Verified notification invariants**:
  - Status commit and in-app notification + durable `EMAIL` queue row commit atomically without performing network I/O inside the DB transaction.
  - SMTP delivery (`wifi-roam:deliver-customer-status-emails`) is strictly decoupled, deduplicated per transition event, redacted (no plaintext email or admin reason in payload/body), and bounded at `MAX_ATTEMPTS = 3` with 10-minute backoff.
  - When a customer has no verified email address, no SMTP email is sent and the status response + audit log explicitly record `manual_notification_review_required = true` and `notification_channel_state = MANUAL_REVIEW_REQUIRED_NO_VERIFIED_EMAIL` so operators never assume delivery.
