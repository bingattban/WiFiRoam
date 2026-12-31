<?php

declare(strict_types=1);

namespace App\Modules\Customers\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use App\Modules\Identity\Services\AccountPhoneIdentity;
use App\Modules\Identity\Services\IdentityReadiness;
use App\Modules\Identity\Services\LoginThrottleService;
use App\Modules\Identity\Services\TotpMfaService;
use App\Modules\Notifications\Services\NotificationService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Customer Account Lifecycle, Self-Registration, Modification Requests & Admin Management.
 * Strictly separates ordinary customer accounts from administration and partner roles.
 */
final class CustomerAccountService
{
    public const EVIDENCE_REFERENCE_PATTERN = '/\A[A-Za-z0-9._:\/-]+\z/';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DoubleEntryLedgerService $ledger,
        private readonly NotificationService $notifications,
        private readonly CustomerStatusEmailService $statusEmails,
        private readonly TotpMfaService $totp,
        private readonly LoginThrottleService $loginThrottle,
    ) {}

    /**
     * Public self-registration for ordinary customer accounts.
     * Phone ownership is not required; staged account readiness is enforced on the server.
     * Always assigns ONLY the restricted `customer_account` role and initializes a zero-balance internal wallet.
     *
     * @return array{user: User, token: string, expires_at_utc: string, wallet: array<string, mixed>}
     */
    public function registerCustomer(
        string $name,
        ?string $email,
        string $password,
        ?string $phone = null,
        ?string $address = null,
        ?Request $request = null,
        ?string $username = null,
        ?int $termsVersionId = null,
    ): array {
        $normalizedEmail = $email !== null && trim($email) !== '' ? strtolower(trim($email)) : null;
        $normalizedUsername = $username !== null ? strtolower(trim($username)) : null;
        if (($normalizedUsername === null && ($normalizedEmail === null || config('wifi_roam.require_username_transition', false)))
            || ($normalizedUsername !== null && preg_match(User::USERNAME_PATTERN, $normalizedUsername) !== 1)) {
            throw new DomainException('INVALID_USERNAME: A valid username is required.');
        }
        if ($normalizedUsername !== null && User::query()->where('username', $normalizedUsername)->exists()) {
            throw new DomainException('USERNAME_ALREADY_IN_USE: Choose another username.');
        }
        $trimmedName = trim($name);
        $trimmedPhone = AccountPhoneIdentity::requireValid($phone);
        $trimmedAddress = $address !== null && trim($address) !== '' ? trim($address) : null;

        if ($trimmedName === '') {
            throw new DomainException('Name is required.');
        }
        if ($normalizedEmail !== null && ! filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('INVALID_EMAIL: A valid email address is required when provided.');
        }

        if ($normalizedEmail !== null && User::query()->where('email', $normalizedEmail)->exists()) {
            throw new DomainException('EMAIL_ALREADY_REGISTERED: An account with this email already exists.');
        }

        $currency = (string) config('wifi_roam.default_currency', 'YER');

        [$user, $wallet] = DB::transaction(function () use (
            $trimmedName,
            $normalizedEmail,
            $normalizedUsername,
            $password,
            $trimmedPhone,
            $trimmedAddress,
            $currency,
            $request,
            $termsVersionId
        ): array {
            $roleId = $this->ensureCustomerRoleId();
            $nowUtc = Carbon::now('UTC');

            $user = User::query()->create([
                'name' => $trimmedName,
                'email' => $normalizedEmail,
                'username' => $normalizedUsername,
                'password' => $password,
                'status' => 'ACTIVE',
                'mfa_enabled' => false,
            ]);

            DB::table('role_user')->insert([
                'user_id' => $user->id,
                'role_id' => $roleId,
            ]);

            if (($termsVersionId !== null || IdentityReadiness::enforced())
                && ($termsVersionId === null || ! IdentityReadiness::acceptCurrent($user, $termsVersionId))) {
                throw new DomainException('LEGAL_VERSION_UNAVAILABLE: Accept the current published terms.');
            }

            AccountPhoneIdentity::assign((int) $user->id, $trimmedPhone);

            DB::table('customer_profiles')->insert([
                'user_id' => $user->id,
                'phone' => $trimmedPhone,
                'address' => $trimmedAddress,
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ]);

            $wallet = $this->ensureWalletForUser((int) $user->id, $currency);

            $this->audit->record(
                action: 'customer.registered',
                actorUserId: (int) $user->id,
                actorRole: 'customer_account',
                targetType: 'user',
                targetId: (string) $user->id,
                metadata: [
                    'email' => $normalizedEmail,
                    'wallet_id' => (int) $wallet->id,
                    'currency_code' => $currency,
                    'terms_version_id' => $termsVersionId,
                ],
                request: $request,
            );

            return [$user, $wallet];
        });

        $expiresAt = now('UTC')->addHours(12);
        $token = $user->createToken('wifi-roam-customer', ['customer_account'], $expiresAt)->plainTextToken;

        return [
            'user' => $user,
            'token' => $token,
            'expires_at_utc' => $expiresAt->toIso8601String(),
            'wallet' => $this->formatWallet($wallet),
        ];
    }

    /**
     * Ensure an existing customer user has an initialized restricted internal wallet.
     */
    public function ensureWalletForUser(int $userId, ?string $currencyCode = null): object
    {
        $existing = DB::table('customer_wallets')->where('user_id', $userId)->first();
        if ($existing) {
            return $existing;
        }

        $currency = strtoupper(trim($currencyCode ?? (string) config('wifi_roam.default_currency', 'YER')));
        $liabilityAccountId = $this->ledger->ensureAccount(
            code: "LIABILITY:CUSTOMER_WALLET_LIABILITY:{$currency}",
            name: "Customer Internal Wallet Liability ({$currency})",
            accountType: 'LIABILITY',
            ownerType: 'PLATFORM',
            ownerId: null,
            currencyCode: $currency,
        );

        $nowUtc = Carbon::now('UTC');
        DB::table('customer_wallets')->insertOrIgnore([
            'user_id' => $userId,
            'currency_code' => $currency,
            'balance' => '0.0000',
            'status' => 'ACTIVE',
            'ledger_account_id' => $liabilityAccountId,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);

        return DB::table('customer_wallets')->where('user_id', $userId)->sharedLock()->firstOrFail();
    }

    /**
     * Submit an account information modification request for an authenticated customer.
     *
     * @return array<string, mixed>
     */
    public function submitModificationRequest(
        int $customerUserId,
        ?string $requestedName,
        ?string $requestedEmail,
        ?string $requestedPhone,
        ?string $requestedAddress,
        string $reason,
        ?Request $request = null,
    ): array {
        $name = $requestedName !== null && trim($requestedName) !== '' ? trim($requestedName) : null;
        $email = $requestedEmail !== null && trim($requestedEmail) !== '' ? strtolower(trim($requestedEmail)) : null;
        $phone = $requestedPhone !== null && trim($requestedPhone) !== '' ? AccountPhoneIdentity::requireValid($requestedPhone) : null;
        $address = $requestedAddress !== null && trim($requestedAddress) !== '' ? trim($requestedAddress) : null;
        $trimmedReason = trim($reason);

        if ($name === null && $email === null && $phone === null && $address === null) {
            throw new DomainException('At least one field to modify must be provided.');
        }
        if ($trimmedReason === '') {
            throw new DomainException('A reason for the account modification request is required.');
        }

        if ($email !== null && User::query()->where('email', $email)->where('id', '!=', $customerUserId)->exists()) {
            throw new DomainException('EMAIL_ALREADY_IN_USE: Requested email address is already registered to another account.');
        }

        return DB::transaction(function () use ($customerUserId, $name, $email, $phone, $address, $trimmedReason, $request): array {
            $customer = User::query()->where('id', $customerUserId)->sharedLock()->first();
            if (! $customer || ! $customer->isActiveAccount() || ! $customer->hasAnyRole(User::CUSTOMER_ROLES)) {
                throw new DomainException('CUSTOMER_NOT_ELIGIBLE: Active customer account required.');
            }

            $nowUtc = Carbon::now('UTC');
            $id = DB::table('customer_account_modification_requests')->insertGetId([
                'user_id' => $customerUserId,
                'requested_name' => $name,
                'requested_email' => $email,
                'requested_phone' => $phone,
                'requested_address' => $address,
                'reason' => $trimmedReason,
                'status' => 'PENDING',
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ]);

            $this->audit->record(
                action: 'customer.modification_request_submitted',
                actorUserId: $customerUserId,
                actorRole: 'customer_account',
                targetType: 'customer_account_modification_request',
                targetId: (string) $id,
                metadata: ['reason' => $trimmedReason],
                request: $request,
            );

            return (array) DB::table('customer_account_modification_requests')->where('id', $id)->firstOrFail();
        }, 3);
    }

    /**
     * Review (approve or reject) a customer account modification request atomically.
     *
     * @return array<string, mixed>
     */
    public function reviewModificationRequest(
        int $requestId,
        string $decision,
        int $actorUserId,
        ?string $reviewNotes = null,
        ?Request $request = null,
        ?string $evidenceReference = null,
        ?string $currentPassword = null,
        ?string $totpCode = null,
    ): array {
        $normalizedDecision = strtoupper(trim($decision));
        if (! in_array($normalizedDecision, ['APPROVED', 'REJECTED'], true)) {
            throw new DomainException('Decision must be APPROVED or REJECTED.');
        }

        $normalizedEvidenceRef = $evidenceReference !== null ? trim($evidenceReference) : null;
        if ($normalizedEvidenceRef === '') {
            $normalizedEvidenceRef = null;
        }
        if ($normalizedEvidenceRef !== null
            && (strlen($normalizedEvidenceRef) > 100 || preg_match(self::EVIDENCE_REFERENCE_PATTERN, $normalizedEvidenceRef) !== 1)) {
            throw new DomainException('INVALID_EVIDENCE_REFERENCE: Protected ownership evidence reference format is invalid.');
        }

        return DB::transaction(function () use (
            $requestId,
            $normalizedDecision,
            $actorUserId,
            $reviewNotes,
            $request,
            $normalizedEvidenceRef,
            $currentPassword,
            $totpCode,
        ): array {
            $customerId = DB::table('customer_account_modification_requests')->where('id', $requestId)->value('user_id');
            if ($customerId === null) {
                throw new DomainException('Account modification request not found.');
            }
            if ($actorUserId === (int) $customerId) {
                throw new DomainException('SELF_REVIEW_FORBIDDEN: Reviewers cannot review their own account modification requests.');
            }

            // Lock reviewer and customer in deterministic ascending ID order to avoid deadlocks.
            if ($actorUserId < (int) $customerId) {
                $reviewer = User::query()->whereKey($actorUserId)->lockForUpdate()->first();
                $user = User::query()->whereKey((int) $customerId)->lockForUpdate()->first();
            } else {
                $user = User::query()->whereKey((int) $customerId)->lockForUpdate()->first();
                $reviewer = User::query()->whereKey($actorUserId)->lockForUpdate()->first();
            }

            if (! $reviewer || ! $reviewer->isActiveAccount() || ! $reviewer->canReviewCustomerModifications()) {
                throw new DomainException('REVIEWER_NOT_AUTHORIZED: An active authorized reviewer is required.');
            }

            $modReq = DB::table('customer_account_modification_requests')
                ->where('id', $requestId)
                ->where('user_id', $customerId)
                ->lockForUpdate()
                ->first();

            if (! $modReq) {
                throw new DomainException('Account modification request not found.');
            }
            if ((string) $modReq->status !== 'PENDING') {
                throw new DomainException("MODIFICATION_REQUEST_ALREADY_PROCESSED: Request #{$requestId} is already {$modReq->status}.");
            }

            $nowUtc = Carbon::now('UTC');

            $emailChanged = false;
            $phoneChanged = false;
            $identityChanged = false;
            $reviewerReauthenticated = false;
            $reviewerMfaVerified = false;
            $notificationChannelState = 'NOT_APPLICABLE';

            if ($normalizedDecision === 'APPROVED') {
                if (! $user || $user->portalLayer() !== 'CUSTOMER' || $user->status === 'CLOSED') {
                    throw new DomainException('Customer account not found or no longer eligible for customer account modification.');
                }

                $oldEmail = (string) $user->email;
                $profile = DB::table('customer_profiles')->where('user_id', $user->id)->lockForUpdate()->first();
                $emailChanged = $modReq->requested_email !== null
                    && strtolower(trim((string) $modReq->requested_email)) !== strtolower($oldEmail);
                $newPhone = $modReq->requested_phone !== null ? AccountPhoneIdentity::requireValid((string) $modReq->requested_phone) : null;
                // A request to keep a conflicted number also requires reviewed ownership.
                $phoneChanged = $newPhone !== null;
                $identityChanged = $emailChanged || $phoneChanged;

                if ($identityChanged) {
                    if (trim((string) $reviewNotes) === '') {
                        throw new DomainException('IDENTITY_REVIEW_REQUIRED: Record the result of the ownership review before approving changes to email or phone.');
                    }
                    if ($normalizedEvidenceRef === null) {
                        throw new DomainException('IDENTITY_EVIDENCE_REQUIRED: A protected ownership evidence reference is required before approving changes to email or phone.');
                    }
                    if ($currentPassword === null || $currentPassword === '' || ! Hash::check($currentPassword, (string) $reviewer->password)) {
                        throw new DomainException('REVIEWER_REAUTH_REQUIRED: Reauthenticate with your current password before approving sensitive identity changes.');
                    }
                    if ((bool) $reviewer->mfa_enabled) {
                        $reviewerSecret = $this->totp->tryDecryptValidSecret($reviewer->mfa_secret_encrypted);
                        $trimmedTotp = $totpCode !== null ? trim($totpCode) : '';
                        if ($reviewerSecret === null || preg_match('/\A[0-9]{6}\z/', $trimmedTotp) !== 1 || ! $this->totp->verify($reviewerSecret, $trimmedTotp)) {
                            throw new DomainException('REVIEWER_MFA_REQUIRED: Valid 6-digit MFA code is required before approving sensitive identity changes.');
                        }
                        $reviewerMfaVerified = true;
                    }
                    $reviewerReauthenticated = true;
                }

                $userUpdates = [];
                if ($modReq->requested_name !== null) {
                    $userUpdates['name'] = (string) $modReq->requested_name;
                }
                if ($modReq->requested_email !== null) {
                    $newEmail = strtolower(trim((string) $modReq->requested_email));
                    if (User::query()->where('email', $newEmail)->where('id', '!=', $user->id)->exists()) {
                        throw new DomainException('EMAIL_ALREADY_IN_USE: Requested email address is already registered to another account.');
                    }
                    $userUpdates['email'] = $newEmail;
                }
                if ($emailChanged) {
                    // Verification belongs to the previous address, not the user record alone.
                    $user->email_verified_at = null;
                    DB::table('email_verification_tokens')->where('user_id', $user->id)->delete();
                }
                if ($identityChanged) {
                    $user->forceFill(['remember_token' => null]);
                }
                if ($userUpdates !== [] || $identityChanged) {
                    $user->fill($userUpdates)->save();
                }

                $profileExists = $profile !== null;
                $profileUpdates = ['updated_at' => $nowUtc];
                if ($newPhone !== null) {
                    AccountPhoneIdentity::assign((int) $user->id, $newPhone, reviewed: true);
                    $profileUpdates['phone'] = $newPhone;
                }
                if ($modReq->requested_address !== null) {
                    $profileUpdates['address'] = (string) $modReq->requested_address;
                }

                if ($profileExists) {
                    DB::table('customer_profiles')->where('user_id', $user->id)->update($profileUpdates);
                } else {
                    DB::table('customer_profiles')->insert(array_merge([
                        'user_id' => $user->id,
                        'phone' => $modReq->requested_phone,
                        'address' => $modReq->requested_address,
                        'created_at' => $nowUtc,
                        'updated_at' => $nowUtc,
                    ], $profileUpdates));
                }

                if ($identityChanged) {
                    // Invalidate active API sessions and any recovery credentials bound to
                    // the prior (or newly assigned) identity in the same transaction.
                    $user->tokens()->delete();
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                    DB::table('password_reset_tokens')->whereIn('email', [$oldEmail, (string) $user->email])->delete();
                    DB::table('account_recovery_reviews')->where('user_id', $user->id)
                        ->whereIn('status', ['PENDING', 'APPROVED'])
                        ->update(['status' => 'REVOKED', 'updated_at' => $nowUtc]);

                    $bodyAr = 'تم تحديث بيانات الهوية المرتبطة بحسابك وإلغاء الجلسات النشطة لحمايتك.';
                    $bodyEn = 'Your account identity details were updated and active sessions were revoked for your security.';
                    $noticeId = $this->notifications->send(
                        userId: (int) $user->id,
                        eventType: 'CUSTOMER_IDENTITY_MODIFIED',
                        titleAr: 'تحديث بيانات الحساب',
                        titleEn: 'Account identity updated',
                        bodyAr: $bodyAr,
                        bodyEn: $bodyEn,
                    );
                    $emailEnqueued = ! $emailChanged
                        && $this->statusEmails->enqueue(
                            $user,
                            $noticeId,
                            $bodyAr,
                            $bodyEn,
                            'تحديث بيانات الحساب',
                            'Account identity updated',
                        );
                    $notificationChannelState = $emailEnqueued
                        ? 'VERIFIED_EMAIL_QUEUED'
                        : 'MANUAL_REVIEW_REQUIRED_NO_VERIFIED_EMAIL';
                }
            }

            DB::table('customer_account_modification_requests')
                ->where('id', $requestId)
                ->update([
                    'status' => $normalizedDecision,
                    'reviewed_by_user_id' => $actorUserId,
                    'reviewed_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'review_notes' => $reviewNotes !== null ? trim($reviewNotes) : null,
                    'evidence_reference' => $normalizedEvidenceRef,
                    'updated_at' => $nowUtc,
                ]);

            $this->audit->record(
                action: 'customer.modification_request_'.strtolower($normalizedDecision),
                actorUserId: $actorUserId,
                targetType: 'customer_account_modification_request',
                targetId: (string) $requestId,
                metadata: [
                    'customer_user_id' => (int) $modReq->user_id,
                    'decision' => $normalizedDecision,
                    'email_changed' => $emailChanged,
                    'phone_changed' => $phoneChanged,
                    'sessions_revoked' => $identityChanged,
                    'evidence_reference' => $normalizedEvidenceRef,
                    'reviewer_reauthenticated' => $reviewerReauthenticated,
                    'reviewer_mfa_verified' => $reviewerMfaVerified,
                    'notification_channel_state' => $notificationChannelState,
                    'review_notes_recorded' => trim((string) $reviewNotes) !== '',
                ],
                request: $request,
            );

            return (array) DB::table('customer_account_modification_requests')->where('id', $requestId)->firstOrFail();
        }, 3);
    }

    /**
     * Suspend or reactivate a customer account with mandatory reason and audit trail.
     *
     * @return array<string, mixed>
     */
    public function updateCustomerStatus(
        int $customerUserId,
        string $status,
        string $reason,
        int $actorUserId,
        ?Request $request = null,
        ?string $reviewAtUtc = null,
        ?string $ownershipEvidenceReference = null,
        bool $ownershipReviewConfirmed = false,
    ): array {
        $normalizedStatus = strtoupper(trim($status));
        if (! in_array($normalizedStatus, ['ACTIVE', 'SUSPENDED', 'SECURITY_SUSPENDED', 'CLOSED'], true)) {
            throw new DomainException('Invalid customer account status.');
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new DomainException('A reason is required for administrative account status changes.');
        }

        $reviewAt = null;
        if ($reviewAtUtc !== null) {
            if (! Carbon::canBeCreatedFromFormat($reviewAtUtc, 'Y-m-d\TH:i:s\Z')) {
                throw new DomainException('Invalid UTC review date.');
            }
            $reviewAt = Carbon::createFromFormat('Y-m-d\TH:i:s\Z', $reviewAtUtc, 'UTC');
            if (! $reviewAt || $reviewAt->format('Y-m-d\TH:i:s\Z') !== $reviewAtUtc || $reviewAt->lte(Carbon::now('UTC')) || in_array($normalizedStatus, ['ACTIVE', 'CLOSED'], true)) {
                throw new DomainException('A future UTC review date is only valid for suspension.');
            }
        }

        return DB::transaction(function () use ($customerUserId, $normalizedStatus, $trimmedReason, $actorUserId, $request, $reviewAt, $ownershipEvidenceReference, $ownershipReviewConfirmed): array {
            /** @var User|null $customer */
            $customer = User::query()->where('id', $customerUserId)->lockForUpdate()->first();
            if (! $customer || ! $customer->hasAnyRole(User::CUSTOMER_ROLES)) {
                throw new DomainException('Customer account not found.');
            }
            if ($customer->hasAnyRole(User::ADMINISTRATION_ROLES) || $customer->hasAnyRole(User::PARTNER_ROLES)) {
                throw new DomainException('TARGET_IS_NOT_CUSTOMER_ONLY: Administrative or partner accounts cannot be managed via customer status endpoint.');
            }

            $previousStatus = (string) $customer->status;
            if (! in_array($previousStatus, ['ACTIVE', 'SUSPENDED', 'SECURITY_SUSPENDED'], true)) {
                throw new DomainException('This account state requires a separate authorized workflow.');
            }

            if ($previousStatus === 'SECURITY_SUSPENDED' && $normalizedStatus === 'SUSPENDED') {
                throw new DomainException('Security suspension cannot be downgraded to administrative suspension.');
            }
            $securityReactivation = $previousStatus === 'SECURITY_SUSPENDED' && $normalizedStatus === 'ACTIVE';
            $evidenceReference = trim($ownershipEvidenceReference ?? '');
            if ($securityReactivation) {
                if (! $ownershipReviewConfirmed || $evidenceReference === '' || strlen($evidenceReference) > 100
                    || preg_match(self::EVIDENCE_REFERENCE_PATTERN, $evidenceReference) !== 1) {
                    throw new DomainException('Security reactivation requires an authorized ownership review and evidence reference.');
                }
                // Clear account-specific failed-login state only after explicit review.
                // Keep IP-wide abuse protection and do not restore any old session.
                foreach (array_unique(array_filter([$customer->username, $customer->email])) as $identifier) {
                    $this->loginThrottle->resetReviewedIdentifier(strtolower(trim((string) $identifier)));
                }
            }

            $clearedVoucherIds = $normalizedStatus === 'CLOSED'
                ? $this->assertClosureEligible($customerUserId)
                : [];

            $customer->forceFill([
                'status' => $normalizedStatus,
                'customer_status_review_at_utc' => $reviewAt?->format('Y-m-d H:i:s'),
                'remember_token' => null,
            ])->save();

            // The customer row is locked before revocation, matching purchase lock order.
            // Never restore previously issued sessions or touch purchased vouchers.
            $customer->tokens()->delete();
            DB::table('sessions')->where('user_id', $customer->id)->delete();
            if ($customer->email !== null) {
                DB::table('password_reset_tokens')->where('email', $customer->email)->delete();
            }
            DB::table('email_verification_tokens')->where('user_id', $customer->id)->delete();
            DB::table('account_recovery_reviews')->where('user_id', $customer->id)
                ->whereIn('status', ['PENDING', 'APPROVED'])
                ->update(['status' => 'REVOKED', 'updated_at' => now('UTC')]);

            // In-app notice plus durable email request, atomically with the status.
            $emailEnqueued = false;
            if ($previousStatus !== $normalizedStatus) {
                $bodyAr = match ($normalizedStatus) {
                    'ACTIVE' => 'تم تفعيل حسابك.',
                    'CLOSED' => 'تم إغلاق حسابك. احتفظنا بسجلاتك.',
                    default => 'تم تعليق حسابك. تواصل مع الدعم للمراجعة.',
                };
                $bodyEn = match ($normalizedStatus) {
                    'ACTIVE' => 'Your account has been reactivated.',
                    'CLOSED' => 'Your account has been closed. Records have been retained.',
                    default => 'Your account is suspended. Contact support for review.',
                };
                $noticeId = $this->notifications->send(
                    userId: (int) $customer->id,
                    eventType: 'CUSTOMER_ACCOUNT_STATUS_CHANGED',
                    titleAr: 'تحديث حالة الحساب',
                    titleEn: 'Account status changed',
                    bodyAr: $bodyAr,
                    bodyEn: $bodyEn,
                );
                $emailEnqueued = $this->statusEmails->enqueue($customer, $noticeId, $bodyAr, $bodyEn);
            }

            $manualNoticeRequired = $previousStatus !== $normalizedStatus && ! $emailEnqueued;
            $notificationChannelState = $previousStatus === $normalizedStatus
                ? 'NO_TRANSITION'
                : ($emailEnqueued ? 'VERIFIED_EMAIL_QUEUED' : 'MANUAL_REVIEW_REQUIRED_NO_VERIFIED_EMAIL');

            $this->audit->record(
                action: match ($normalizedStatus) {
                    'ACTIVE' => 'customer.account_reactivated',
                    'CLOSED' => 'customer.account_closed',
                    default => 'customer.account_suspended',
                },
                actorUserId: $actorUserId,
                targetType: 'user',
                targetId: (string) $customer->id,
                reasonCode: $normalizedStatus,
                metadata: [
                    'previous_status' => $previousStatus,
                    'new_status' => $normalizedStatus,
                    'reason' => $trimmedReason,
                    'review_at_utc' => $reviewAt?->toIso8601ZuluString(),
                    'email_notification_enqueued' => $emailEnqueued,
                    'manual_notification_review_required' => $manualNoticeRequired,
                    'notification_channel_state' => $notificationChannelState,
                    ...($securityReactivation ? [
                        'ownership_review_confirmed' => true,
                        'ownership_evidence_reference' => $evidenceReference,
                        'identifier_failure_state_reset' => true,
                    ] : []),
                    ...($normalizedStatus === 'CLOSED' ? ['cleared_voucher_ids' => $clearedVoucherIds] : []),
                ],
                request: $request,
            );

            return [
                'id' => (int) $customer->id,
                'name' => (string) $customer->name,
                'email' => $customer->email,
                'username' => $customer->username,
                'status' => (string) $customer->status,
                'previous_status' => $previousStatus,
                'review_at_utc' => $reviewAt?->toIso8601ZuluString(),
                'reason' => $trimmedReason,
                'manual_notification_review_required' => $manualNoticeRequired,
                'notification_channel_state' => $notificationChannelState,
            ];
        }, 3);
    }

    /**
     * Fail closed while financial or ownership obligations remain unresolved.
     * Called only with the customer row locked inside the status transaction.
     *
     * @return list<int>
     */
    private function assertClosureEligible(int $customerUserId): array
    {
        if (DB::table('customer_account_modification_requests')->where('user_id', $customerUserId)
            ->where('status', 'PENDING')->sharedLock()->exists()
            || DB::table('customer_wallet_recharge_requests')->where('user_id', $customerUserId)
                ->whereIn('status', ['PENDING', 'UNDER_REVIEW'])->sharedLock()->exists()) {
            throw new DomainException('ACCOUNT_CLOSURE_PENDING_REQUESTS: Resolve outstanding account and recharge requests first.');
        }

        $this->ensureWalletForUser($customerUserId);
        $wallet = DB::table('customer_wallets')->where('user_id', $customerUserId)->lockForUpdate()->firstOrFail();
        if (bccomp((string) $wallet->balance, '0.0000', 4) !== 0) {
            throw new DomainException('ACCOUNT_CLOSURE_NONZERO_BALANCE: Wallet balance must be settled before closure.');
        }

        // Voluntary guest bindings have no customer purchase-price proof.
        $purchases = DB::table('customer_card_purchases')->where('user_id', $customerUserId)
            ->orderBy('voucher_id')->sharedLock()->get()->keyBy('voucher_id');
        $links = DB::table('voucher_customer_links')->where('customer_user_id', $customerUserId)
            ->orderBy('voucher_id')->sharedLock()->pluck('voucher_id');
        foreach ($links as $voucherId) {
            if (! $purchases->has($voucherId)) {
                throw new DomainException('ACCOUNT_CLOSURE_CARD_REVIEW_REQUIRED: Linked card has no customer purchase proof.');
            }
        }
        $clearedVoucherIds = [];
        foreach ($purchases as $purchase) {
            if (! $links->contains($purchase->voucher_id) || ! $this->isPurchasedCardObligationCleared($purchase)) {
                throw new DomainException('ACCOUNT_CLOSURE_CARD_REVIEW_REQUIRED: Purchased card obligation is not fully evidenced.');
            }
            $clearedVoucherIds[] = (int) $purchase->voucher_id;
        }

        if (DB::table('wallet_funding_duplicate_flags')->where('status', 'OPEN')
            ->where(function ($query) use ($customerUserId): void {
                $query->where('customer_user_id', $customerUserId)->orWhere('conflicting_customer_user_id', $customerUserId);
            })->sharedLock()->exists()) {
            throw new DomainException('ACCOUNT_CLOSURE_FUNDING_REVIEW_REQUIRED: Resolve open funding flags first.');
        }

        DB::table('customer_wallets')->where('id', $wallet->id)->update([
            'status' => 'FROZEN',
            'updated_at' => Carbon::now('UTC'),
        ]);

        return $clearedVoucherIds;
    }

    /**
     * Conservative settlement proof for purchased data-capped prepaid cards.
     * No accounting mutation, breakage recognition or inference from expiry.
     * The voucher lock serializes quota/late accounting writers.
     */
    private function isPurchasedCardObligationCleared(object $purchase): bool
    {
        $voucherId = (int) $purchase->voucher_id;
        $currency = (string) $purchase->currency_code;
        $price = (string) $purchase->price_amount;
        $voucher = DB::table('vouchers')->where('id', $voucherId)->lockForUpdate()->first();
        $quota = DB::table('voucher_quotas')->where('voucher_id', $voucherId)->sharedLock()->first();
        if (! $voucher || $voucher->status !== 'EXHAUSTED' || $voucher->funding_type !== 'COMMERCIAL_PREPAID'
            || ! $quota || (int) $quota->total_bytes_granted <= 0
            || (int) $quota->confirmed_bytes_consumed !== (int) $quota->total_bytes_granted
            || (int) $quota->active_bytes_reserved !== 0 || (int) $quota->uncertain_bytes_locked !== 0
            || (int) $quota->active_seconds_reserved !== 0 || (int) $quota->uncertain_seconds_locked !== 0
            || $purchase->status !== 'COMPLETED' || bccomp($price, '0', 4) <= 0) {
            return false;
        }

        if (DB::table('quota_reservations')->where('voucher_id', $voucherId)
            ->where('state', '!=', 'RELEASED_VERIFIED')->sharedLock()->exists()
            || DB::table('roaming_sessions')->where('voucher_id', $voucherId)
                ->where('state', '!=', 'CLOSED_VERIFIED')->sharedLock()->exists()
            || DB::table('raw_accounting_observations AS raw')
                ->join('roaming_sessions AS session', 'session.id', '=', 'raw.roaming_session_id')
                ->where('session.voucher_id', $voucherId)
                ->whereIn('raw.processing_status', ['QUARANTINED_CONFLICT', 'LATE_OVERAGE_QUARANTINED'])
                ->sharedLock()->exists()) {
            return false;
        }

        // Purchase journal must still be original and match its complete order
        // (one journal can cover multiple purchased cards, including later gifts).
        $order = DB::table('customer_purchase_orders')->where('id', $purchase->purchase_order_id)->sharedLock()->first();
        if (! $order || $order->status !== 'COMPLETED' || $order->currency_code !== $currency
            || (int) $order->journal_entry_id !== (int) $purchase->journal_entry_id
            || bccomp((string) $order->unit_price_amount, $price, 4) !== 0
            || bccomp(bcmul($price, (string) $order->quantity, 4), (string) $order->total_price_amount, 4) !== 0
            || ! $this->hasExactUncorrectedLiabilityPosting((int) $purchase->journal_entry_id, 'CUSTOMER_CARD_PURCHASE', 'customer_purchase_order', (string) $order->order_number, $currency, (string) $order->total_price_amount, false)) {
            return false;
        }

        $consumed = '0.0000';
        $bytes = 0;
        $usageRows = DB::table('accepted_usage_records')->where('voucher_id', $voucherId)
            ->orderBy('id')->sharedLock()->get();
        foreach ($usageRows as $usage) {
            if (! DB::table('outbox_events')->where('idempotency_key', 'usage:'.$usage->id)
                ->where('status', 'COMPLETED')->sharedLock()->exists()) {
                return false;
            }
            $bytes += (int) $usage->delta_bytes;
            $entitlement = DB::table('partner_entitlements')->where('accepted_usage_id', $usage->id)->sharedLock()->first();
            if ((int) $usage->delta_bytes === 0) {
                if ($entitlement !== null) {
                    return false;
                }

                continue;
            }

            if (! $entitlement || $entitlement->status !== 'CONFIRMED' || $entitlement->currency_code !== $currency
                || (int) $entitlement->voucher_id !== $voucherId
                || (int) $entitlement->partner_id !== (int) $usage->partner_id
                || (int) $entitlement->network_id !== (int) $usage->network_id
                || (int) $entitlement->billable_bytes !== (int) $usage->delta_bytes
                || ! DB::table('tariff_versions')->where('id', $entitlement->tariff_version_id)
                    ->where('pricing_basis', 'PER_GB')->sharedLock()->exists()
                || DB::table('billing_anomaly_holds')->where('partner_entitlement_id', $entitlement->id)
                    ->where('status', '!=', 'RELEASED')->sharedLock()->exists()
                || (! ($entitlement->journal_entry_id === null
                    && bccomp((string) $entitlement->gross_amount, '0', 4) === 0
                    && bccomp((string) $entitlement->platform_commission_amount, '0', 4) === 0
                    && $entitlement->net_partner_amount !== null
                    && bccomp((string) $entitlement->net_partner_amount, '0', 4) === 0)
                    && ! $this->hasExactUncorrectedLiabilityPosting((int) $entitlement->journal_entry_id, 'PARTNER_USAGE_ENTITLEMENT', 'accepted_usage_record', (string) $usage->id, $currency, (string) $entitlement->gross_amount, true))) {
                return false;
            }

            $consumed = bcadd($consumed, (string) $entitlement->gross_amount, 4);
        }

        // Over-posting and partial posting both remain review cases. Partner
        // payables remain platform liabilities independent of account closure.
        return $bytes === (int) $quota->confirmed_bytes_consumed && bccomp($consumed, $price, 4) === 0;
    }

    /**
     * Check the immutable journal and its exact debit/credit on the prepaid
     * liability account; any correction requires separate financial review.
     */
    private function hasExactUncorrectedLiabilityPosting(int $journalId, string $event, string $referenceType, string $referenceId, string $currency, string $amount, bool $debit): bool
    {
        $journal = DB::table('journal_entries')->where('id', $journalId)->sharedLock()->first();
        if (! $journal || $journal->event_type !== $event || $journal->reference_type !== $referenceType
            || $journal->reference_id !== $referenceId || $journal->currency_code !== $currency
            || $journal->reverses_journal_entry_id !== null || bccomp($amount, '0', 4) <= 0
            || DB::table('journal_entries')->where('reverses_journal_entry_id', $journalId)->sharedLock()->exists()
            || DB::table('journal_entries')->where('reference_type', $referenceType)->where('reference_id', $referenceId)
                ->where('id', '!=', $journalId)->sharedLock()->exists()) {
            return false;
        }

        $accountId = DB::table('ledger_accounts')->where('code', 'LIABILITY:DEFERRED_VOUCHER_LIABILITY:'.$currency)
            ->sharedLock()->value('id');
        if ($accountId === null) {
            return false;
        }

        $lines = DB::table('journal_lines')->where('journal_entry_id', $journalId)->where('ledger_account_id', $accountId)
            ->sharedLock()->get();
        if ($lines->count() !== 1) {
            return false;
        }
        $line = $lines->first();

        return $line !== null && bccomp((string) ($debit ? $line->debit_amount : $line->credit_amount), $amount, 4) === 0
            && bccomp((string) ($debit ? $line->credit_amount : $line->debit_amount), '0', 4) === 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function getCustomerProfile(int $customerUserId, bool $includeWallet = true): array
    {
        $user = DB::table('users')->where('id', $customerUserId)->first();
        if (! $user) {
            throw new DomainException('Customer account not found.');
        }

        $profile = DB::table('users AS u')
            ->leftJoin('customer_profiles AS cp', 'cp.user_id', '=', 'u.id')
            ->leftJoin('account_phone_claims AS pc', 'pc.phone', '=', 'u.phone_normalized')
            ->where('u.id', $customerUserId)
            ->first(['cp.phone', 'cp.address', 'u.phone_normalized', 'pc.user_id AS phone_owner']);
        $wallet = $includeWallet ? $this->ensureWalletForUser($customerUserId) : null;

        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'email' => $user->email,
            'username' => $user->username,
            'status' => (string) $user->status,
            'account_status' => $user->status === 'SUSPENDED' ? 'ADMIN_SUSPENDED' : (string) $user->status,
            'review_at_utc' => $user->customer_status_review_at_utc === null ? null : Carbon::parse($user->customer_status_review_at_utc, 'UTC')->toIso8601ZuluString(),
            'email_verification_status' => $user->email === null ? 'NOT_REQUIRED' : ($user->email_verified_at !== null ? 'VERIFIED' : 'PENDING'),
            'phone' => $profile->phone_normalized ?? $profile?->phone,
            'phone_status' => AccountPhoneIdentity::status($profile?->phone, $profile?->phone_normalized, isset($profile->phone_owner) ? (int) $profile->phone_owner : null, $customerUserId),
            'address' => $profile?->address,
            'created_at' => (string) $user->created_at,
            'wallet' => $wallet !== null ? $this->formatWallet($wallet) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatWallet(object $wallet): array
    {
        return [
            'id' => (int) $wallet->id,
            'user_id' => (int) $wallet->user_id,
            'currency_code' => (string) $wallet->currency_code,
            'balance' => bcadd((string) $wallet->balance, '0', 4),
            'status' => (string) $wallet->status,
            'updated_at' => (string) $wallet->updated_at,
        ];
    }

    private function ensureCustomerRoleId(): int
    {
        $roleId = DB::table('roles')->where('slug', 'customer_account')->value('id');
        if ($roleId !== null) {
            return (int) $roleId;
        }

        $nowUtc = Carbon::now('UTC');

        return (int) DB::table('roles')->insertGetId([
            'slug' => 'customer_account',
            'name_en' => 'Customer Account',
            'name_ar' => 'حساب عميل',
            'requires_mfa' => false,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);
    }
}
