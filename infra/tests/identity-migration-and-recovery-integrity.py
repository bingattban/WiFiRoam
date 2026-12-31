#!/usr/bin/env python3
"""Static & contract integrity checks for Step 020: Identity Migration, Onboarding & Recovery."""

from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parents[2]


def read(rel: str) -> str:
    p = ROOT / rel
    assert p.is_file(), f"Missing required anchor: {rel}"
    return p.read_text(encoding="utf-8")


def test_staged_flags_remain_off_by_default_and_preflight_complete() -> None:
    cfg = read("backend/config/wifi_roam.php")
    readiness = read("backend/app/Modules/Identity/Services/IdentityReadiness.php")
    console = read("backend/routes/console.php")

    assert "'require_username_transition' => (bool) env('WIFI_ROAM_REQUIRE_USERNAME_TRANSITION', false)" in cfg
    assert "'require_identity_readiness' => (bool) env('WIFI_ROAM_REQUIRE_IDENTITY_READINESS', false)" in cfg

    for field in [
        "'legacy_users_without_username_count'",
        "'legacy_customers_missing_phone_count'",
        "'reserved_duplicate_phone_conflicts_count'",
        "'users_with_unverified_email_count'",
        "'users_missing_current_legal_consent_count'",
        "'external_smtp_delivery_qualified' => false",
        "'owner_rollout_authorization_required' => true",
        "$reservedDuplicatePhones === 0",
    ]:
        assert field in readiness, f"Missing preflight field/guard in IdentityReadiness: {field}"

    assert "wifi-roam:identity-rollout-preflight" in console


def test_owner_provisioning_vs_membership_and_recovery_guards() -> None:
    admin = read("backend/app/Modules/Identity/Http/Controllers/IdentityAdminController.php")
    auth = read("backend/app/Modules/Identity/Http/Controllers/AuthController.php")
    rec = read("backend/app/Modules/Identity/Http/Controllers/AdministrativeRecoveryController.php")
    mail = read("backend/app/Modules/Identity/Services/SecureAccountMail.php")
    cred = read("backend/app/Modules/Identity/Services/AccountCredentialMutationService.php")

    for req in [
        "provisionApprovedOwner",
        "OWNER_PROVISIONING_REAUTH_REQUIRED",
        "APPLICATION_NOT_APPROVED",
        "OWNER_ALREADY_PROVISIONED",
        "'credential_delivery_verified' => false",
    ]:
        assert req in admin, f"Missing IdentityAdminController guard: {req}"

    assert "mfa:enroll" in auth and "require_username_transition" in auth
    assert "hash('sha256'" in rec and "totp" in rec
    assert "config('mail.mailers.smtp.scheme') === 'smtps'" in mail
    assert "$target->tokens()->delete();" in cred


def main() -> int:
    tests = [
        test_staged_flags_remain_off_by_default_and_preflight_complete,
        test_owner_provisioning_vs_membership_and_recovery_guards,
    ]
    for fn in tests:
        fn()
        print(f"PASS: {fn.__name__}")
    print(f"IDENTITY_MIGRATION_RECOVERY_INTEGRITY_PASS ({len(tests)}/{len(tests)})")
    return 0


if __name__ == "__main__":
    sys.exit(main())
