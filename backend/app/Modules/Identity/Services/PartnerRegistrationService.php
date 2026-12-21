<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Contracts\EmailOtpGatewayInterface;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class PartnerRegistrationService
{
    public const STATUS_PENDING_EMAIL = 'PENDING_EMAIL_VERIFICATION';

    public const STATUS_PENDING_ADMIN = 'PENDING_ADMIN_APPROVAL';

    public const STATUS_APPROVED = 'APPROVED';

    public const STATUS_REJECTED = 'REJECTED';

    public const OTP_TTL_SECONDS = 300;

    public const OTP_MAX_ATTEMPTS = 5;

    public const OTP_RESEND_COOLDOWN_SECONDS = 60;

    public function __construct(
        private readonly EmailOtpGatewayInterface $otpGateway,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function submitRegistration(array $payload, ?Request $request = null): array
    {
        $ownerName = trim((string) ($payload['owner_name'] ?? ''));
        $networkName = trim((string) ($payload['network_name'] ?? ''));
        $coverageAreas = trim((string) ($payload['coverage_areas'] ?? ''));
        $username = strtolower(trim((string) ($payload['username'] ?? '')));
        $password = (string) ($payload['password'] ?? '');
        $passwordConfirmation = (string) ($payload['password_confirmation'] ?? '');
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $alomqiAccount = trim((string) ($payload['alomqi_account_number'] ?? ''));
        $acceptedTerms = (bool) ($payload['accepted_terms'] ?? false);
        $locale = ($payload['locale'] ?? 'ar') === 'en' ? 'en' : 'ar';

        if ($ownerName === '' || $networkName === '' || $coverageAreas === '') {
            throw new DomainException('REQUIRED_NETWORK_DETAILS_MISSING: Owner name, network name, and coverage areas are required.');
        }

        if (! preg_match('/^[a-z0-9._-]{3,64}$/', $username)) {
            throw new DomainException('INVALID_USERNAME: Username must be 3-64 characters using lowercase English letters, digits, dot, underscore, or hyphen.');
        }

        if (strlen($password) < 6 || preg_match_all('/[A-Za-z]/', $password) < 3) {
            throw new DomainException('WEAK_PASSWORD_POLICY: Password must be at least 6 characters and contain at least 3 English letters.');
        }

        if (! hash_equals($password, $passwordConfirmation)) {
            throw new DomainException('PASSWORD_CONFIRMATION_MISMATCH: Password confirmation does not match.');
        }

        if ($email === '' || mb_strlen($email) > 160 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new DomainException('INVALID_EMAIL_ADDRESS: Please enter a valid email address.');
        }

        if (! preg_match('/^[0-9A-Za-z\-]{4,64}$/', $alomqiAccount)) {
            throw new DomainException('INVALID_ALOMQI_ACCOUNT: Please enter a valid Al-Omqi account number.');
        }

        if (! $acceptedTerms) {
            throw new DomainException('TERMS_NOT_ACCEPTED: You must accept the platform terms and conditions.');
        }

        $usernameTakenInUsers = DB::table('users')->where('username', $username)->exists();
        $usernameTakenInReqs = DB::table('partner_registration_requests')
            ->where('username', $username)
            ->whereIn('status', [self::STATUS_PENDING_EMAIL, self::STATUS_PENDING_ADMIN, self::STATUS_APPROVED])
            ->exists();
        if ($usernameTakenInUsers || $usernameTakenInReqs) {
            throw new DomainException('USERNAME_ALREADY_TAKEN: This username is already registered.');
        }

        $emailTakenInUsers = DB::table('users')->where('email', $email)->exists();
        $emailTakenInReqs = DB::table('partner_registration_requests')
            ->where('email', $email)
            ->whereIn('status', [self::STATUS_PENDING_EMAIL, self::STATUS_PENDING_ADMIN, self::STATUS_APPROVED])
            ->exists();
        if ($emailTakenInUsers || $emailTakenInReqs) {
            throw new DomainException('EMAIL_ALREADY_TAKEN: This email address is already registered.');
        }

        $otpCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $now = now('UTC');
        $uuid = (string) Str::uuid();

        $delivery = $this->otpGateway->sendOtp($email, $otpCode, $locale);

        DB::table('partner_registration_requests')->insert([
            'registration_uuid' => $uuid,
            'owner_name' => $ownerName,
            'network_name' => $networkName,
            'coverage_areas' => $coverageAreas,
            'username' => $username,
            'password_hash' => Hash::make($password),
            'email' => $email,
            'phone' => null,
            'alomqi_account_number' => $alomqiAccount,
            'accepted_terms' => true,
            'accepted_terms_at_utc' => $now,
            'accepted_terms_version' => (int) (Schema::hasTable('portal_content_settings')
                ? (DB::table('portal_content_settings')->where('setting_key', 'partner_terms')->value('version') ?? 1)
                : 1),
            'status' => self::STATUS_PENDING_EMAIL,
            'otp_code_hash' => Hash::make($otpCode),
            'otp_expires_at_utc' => $now->copy()->addSeconds(self::OTP_TTL_SECONDS),
            'otp_attempts' => 0,
            'otp_last_sent_at_utc' => $now,
            'otp_delivery_channel' => $delivery['channel'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'partner_registration.submitted',
            targetType: 'partner_registration_request',
            targetId: $uuid,
            metadata: [
                'username' => $username,
                'network_name' => $networkName,
                'email_masked' => LaravelMailOtpGateway::maskEmail($email),
                'otp_channel' => $delivery['channel'],
                'email_provider_configured' => $this->otpGateway->isLiveDeliveryConfigured(),
            ],
            request: $request,
        );

        return [
            'registration_uuid' => $uuid,
            'status' => self::STATUS_PENDING_EMAIL,
            'email_masked' => LaravelMailOtpGateway::maskEmail($email),
            'otp_expires_in_seconds' => self::OTP_TTL_SECONDS,
            'email_provider_configured' => $this->otpGateway->isLiveDeliveryConfigured(),
            'otp_delivered' => $delivery['delivered'],
            'otp_channel' => $delivery['channel'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function verifyEmailOtp(string $registrationUuid, string $otpCode, ?Request $request = null): array
    {
        $cleanCode = trim($otpCode);
        if (! preg_match('/^[0-9]{6}$/', $cleanCode)) {
            throw new DomainException('INVALID_OTP_FORMAT: Verification code must be 6 digits.');
        }

        $outcome = DB::transaction(function () use ($registrationUuid, $cleanCode, $request): array {
            $row = DB::table('partner_registration_requests')
                ->where('registration_uuid', $registrationUuid)
                ->lockForUpdate()
                ->first();

            if (! $row) {
                throw new DomainException('REGISTRATION_NOT_FOUND: Registration request not found.');
            }

            if ($row->status === self::STATUS_PENDING_ADMIN) {
                return [
                    '_ok' => true,
                    'payload' => [
                        'registration_uuid' => $registrationUuid,
                        'status' => self::STATUS_PENDING_ADMIN,
                        'message_ar' => 'تم التحقق من البريد الإلكتروني مسبقاً. طلبك الآن في انتظار تأكيد الإدارة على انضمام الشبكة.',
                        'message_en' => 'Email already verified. Your request is awaiting administrator approval.',
                    ],
                ];
            }

            if ($row->status !== self::STATUS_PENDING_EMAIL) {
                throw new DomainException('REGISTRATION_NOT_VERIFYABLE: Registration request is no longer awaiting email verification.');
            }

            if ((int) $row->otp_attempts >= self::OTP_MAX_ATTEMPTS) {
                throw new DomainException('OTP_MAX_ATTEMPTS_EXCEEDED: Maximum verification attempts exceeded. Please request a new code.');
            }

            $now = now('UTC');
            if ($row->otp_expires_at_utc === null || $now->greaterThan($row->otp_expires_at_utc)) {
                throw new DomainException('OTP_EXPIRED: Verification code has expired. Please request a new code.');
            }

            if (! is_string($row->otp_code_hash) || ! Hash::check($cleanCode, $row->otp_code_hash)) {
                // Commit the attempt increment BEFORE throwing so DB::transaction() does not roll back otp_attempts.
                DB::table('partner_registration_requests')
                    ->where('id', $row->id)
                    ->update([
                        'otp_attempts' => (int) $row->otp_attempts + 1,
                        'updated_at' => $now,
                    ]);

                return [
                    '_ok' => false,
                    'error' => 'INVALID_OTP_CODE: Incorrect verification code.',
                ];
            }

            DB::table('partner_registration_requests')
                ->where('id', $row->id)
                ->update([
                    'status' => self::STATUS_PENDING_ADMIN,
                    'email_verified_at_utc' => $now,
                    'otp_code_hash' => null,
                    'otp_expires_at_utc' => null,
                    'updated_at' => $now,
                ]);

            $this->audit->record(
                action: 'partner_registration.email_verified',
                targetType: 'partner_registration_request',
                targetId: $registrationUuid,
                metadata: [
                    'username' => $row->username,
                    'network_name' => $row->network_name,
                    'email_masked' => LaravelMailOtpGateway::maskEmail((string) $row->email),
                ],
                request: $request,
            );

            return [
                '_ok' => true,
                'payload' => [
                    'registration_uuid' => $registrationUuid,
                    'status' => self::STATUS_PENDING_ADMIN,
                    'message_ar' => 'تم التحقق من البريد الإلكتروني بنجاح. طلبك الآن في انتظار تأكيد الإدارة على انضمام الشبكة.',
                    'message_en' => 'Email verified successfully. Your network request is now pending administrator approval.',
                ],
            ];
        });

        if (($outcome['_ok'] ?? false) !== true) {
            throw new DomainException((string) ($outcome['error'] ?? 'INVALID_OTP_CODE: Incorrect verification code.'));
        }

        return $outcome['payload'];
    }

    /**
     * @return array<string, mixed>
     */
    public function resendOtp(string $registrationUuid, string $locale = 'ar', ?Request $request = null): array
    {
        return DB::transaction(function () use ($registrationUuid, $locale, $request): array {
            $row = DB::table('partner_registration_requests')
                ->where('registration_uuid', $registrationUuid)
                ->lockForUpdate()
                ->first();

            if (! $row) {
                throw new DomainException('REGISTRATION_NOT_FOUND: Registration request not found.');
            }

            if ($row->status !== self::STATUS_PENDING_EMAIL) {
                throw new DomainException('REGISTRATION_NOT_VERIFYABLE: Registration request is not awaiting email verification.');
            }

            $now = now('UTC');
            if ($row->otp_last_sent_at_utc !== null && $now->diffInSeconds($row->otp_last_sent_at_utc, true) < self::OTP_RESEND_COOLDOWN_SECONDS) {
                throw new DomainException('OTP_RESEND_COOLDOWN: Please wait 60 seconds before requesting another verification code.');
            }

            $otpCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $delivery = $this->otpGateway->sendOtp((string) $row->email, $otpCode, $locale);

            DB::table('partner_registration_requests')
                ->where('id', $row->id)
                ->update([
                    'otp_code_hash' => Hash::make($otpCode),
                    'otp_expires_at_utc' => $now->copy()->addSeconds(self::OTP_TTL_SECONDS),
                    'otp_attempts' => 0,
                    'otp_last_sent_at_utc' => $now,
                    'otp_delivery_channel' => $delivery['channel'],
                    'updated_at' => $now,
                ]);

            $this->audit->record(
                action: 'partner_registration.otp_resent',
                targetType: 'partner_registration_request',
                targetId: $registrationUuid,
                metadata: [
                    'email_masked' => LaravelMailOtpGateway::maskEmail((string) $row->email),
                    'otp_channel' => $delivery['channel'],
                ],
                request: $request,
            );

            return [
                'registration_uuid' => $registrationUuid,
                'status' => self::STATUS_PENDING_EMAIL,
                'email_masked' => LaravelMailOtpGateway::maskEmail((string) $row->email),
                'otp_expires_in_seconds' => self::OTP_TTL_SECONDS,
                'email_provider_configured' => $this->otpGateway->isLiveDeliveryConfigured(),
                'otp_delivered' => $delivery['delivered'],
            ];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRegistrations(?string $status = null): array
    {
        $query = DB::table('partner_registration_requests')->orderByDesc('id');
        if ($status !== null && trim($status) !== '') {
            $query->where('status', strtoupper(trim($status)));
        }

        return $query->limit(200)->get()->map(static fn (object $row): array => [
            'id' => (int) $row->id,
            'registration_uuid' => (string) $row->registration_uuid,
            'owner_name' => (string) $row->owner_name,
            'network_name' => (string) $row->network_name,
            'coverage_areas' => (string) $row->coverage_areas,
            'username' => (string) $row->username,
            'email' => (string) ($row->email ?? ''),
            'alomqi_account_number' => (string) $row->alomqi_account_number,
            'status' => (string) $row->status,
            'email_verified_at_utc' => $row->email_verified_at_utc ?? null,
            'reviewed_by_user_id' => $row->reviewed_by_user_id !== null ? (int) $row->reviewed_by_user_id : null,
            'reviewed_at_utc' => $row->reviewed_at_utc,
            'rejection_reason' => $row->rejection_reason,
            'internal_review_notes' => $row->internal_review_notes ?? null,
            'approved_partner_id' => $row->approved_partner_id !== null ? (int) $row->approved_partner_id : null,
            'approved_user_id' => $row->approved_user_id !== null ? (int) $row->approved_user_id : null,
            'created_at' => $row->created_at,
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function approveRegistration(int $registrationId, User $admin, ?Request $request = null, ?string $internalNotes = null): array
    {
        if (! $admin->hasRole('super_admin')) {
            throw new DomainException('FORBIDDEN: Only super_admin can approve partner network registrations.');
        }

        $result = DB::transaction(function () use ($registrationId, $admin, $request, $internalNotes): array {
            $row = DB::table('partner_registration_requests')
                ->where('id', $registrationId)
                ->lockForUpdate()
                ->first();

            if (! $row) {
                throw new DomainException('REGISTRATION_NOT_FOUND: Registration request not found.');
            }

            if ($row->status !== self::STATUS_PENDING_ADMIN) {
                throw new DomainException('REGISTRATION_NOT_PENDING_APPROVAL: Only email-verified requests in PENDING_ADMIN_APPROVAL can be approved.');
            }

            if (DB::table('users')->where('username', $row->username)->exists()) {
                throw new DomainException('USERNAME_ALREADY_TAKEN: Username is already assigned to an existing user.');
            }

            $email = strtolower(trim((string) $row->email));
            if (DB::table('users')->where('email', $email)->exists()) {
                throw new DomainException('EMAIL_ALREADY_TAKEN: Email address is already assigned to an existing user.');
            }

            $now = now('UTC');

            $partnerId = (int) DB::table('partners')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'legal_name' => (string) $row->network_name,
                'display_name_ar' => (string) $row->network_name,
                'display_name_en' => (string) $row->network_name,
                'owner_name' => (string) $row->owner_name,
                'coverage_areas' => (string) $row->coverage_areas,
                'email' => $email,
                'alomqi_account_number' => (string) $row->alomqi_account_number,
                'default_currency' => 'YER',
                'status' => 'ACTIVE',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $userId = (int) DB::table('users')->insertGetId([
                'name' => (string) $row->owner_name,
                'username' => (string) $row->username,
                'email' => $email,
                'email_verified_at_utc' => $row->email_verified_at_utc,
                'password' => (string) $row->password_hash,
                'status' => 'ACTIVE',
                'mfa_enabled' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $roleId = DB::table('roles')->where('slug', 'partner_owner')->value('id');
            if ($roleId !== null) {
                DB::table('role_user')->insert([
                    'user_id' => $userId,
                    'role_id' => (int) $roleId,
                ]);
                DB::table('tenant_memberships')->insert([
                    'user_id' => $userId,
                    'partner_id' => $partnerId,
                    'agent_id' => null,
                    'role_id' => (int) $roleId,
                    'status' => 'ACTIVE',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            DB::table('partner_registration_requests')
                ->where('id', $row->id)
                ->update([
                    'status' => self::STATUS_APPROVED,
                    'reviewed_by_user_id' => $admin->id,
                    'reviewed_at_utc' => $now,
                    'approved_partner_id' => $partnerId,
                    'approved_user_id' => $userId,
                    'internal_review_notes' => $internalNotes !== null && trim($internalNotes) !== '' ? trim($internalNotes) : ($row->internal_review_notes ?? null),
                    'updated_at' => $now,
                ]);

            $this->audit->record(
                action: 'partner_registration.approved',
                actorUserId: $admin->id,
                actorRole: 'super_admin',
                partnerId: $partnerId,
                targetType: 'partner_registration_request',
                targetId: (string) $row->registration_uuid,
                metadata: [
                    'approved_partner_id' => $partnerId,
                    'approved_user_id' => $userId,
                    'username' => (string) $row->username,
                    'network_name' => (string) $row->network_name,
                ],
                request: $request,
            );

            return [
                'registration_id' => (int) $row->id,
                'status' => self::STATUS_APPROVED,
                'partner_id' => $partnerId,
                'user_id' => $userId,
                'username' => (string) $row->username,
                'email' => $email,
                '_notify_network_name' => (string) $row->network_name,
            ];
        });

        $networkNameForMail = (string) ($result['_notify_network_name'] ?? '');
        unset($result['_notify_network_name']);
        $this->otpGateway->sendStatusNotification((string) $result['email'], $networkNameForMail, self::STATUS_APPROVED);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function rejectRegistration(int $registrationId, User $admin, string $reason, ?Request $request = null, ?string $internalNotes = null): array
    {
        if (! $admin->hasRole('super_admin')) {
            throw new DomainException('FORBIDDEN: Only super_admin can reject partner network registrations.');
        }

        $cleanReason = trim($reason) !== '' ? trim($reason) : 'Rejected by administration';

        $result = DB::transaction(function () use ($registrationId, $admin, $cleanReason, $request): array {
            $row = DB::table('partner_registration_requests')
                ->where('id', $registrationId)
                ->lockForUpdate()
                ->first();

            if (! $row) {
                throw new DomainException('REGISTRATION_NOT_FOUND: Registration request not found.');
            }

            if (! in_array($row->status, [self::STATUS_PENDING_EMAIL, self::STATUS_PENDING_ADMIN], true)) {
                throw new DomainException('REGISTRATION_ALREADY_FINALIZED: Registration request has already been processed.');
            }

            $now = now('UTC');
            DB::table('partner_registration_requests')
                ->where('id', $row->id)
                ->update([
                    'status' => self::STATUS_REJECTED,
                    'reviewed_by_user_id' => $admin->id,
                    'reviewed_at_utc' => $now,
                    'rejection_reason' => mb_substr($cleanReason, 0, 255),
                    'updated_at' => $now,
                ]);

            $this->audit->record(
                action: 'partner_registration.rejected',
                actorUserId: $admin->id,
                actorRole: 'super_admin',
                targetType: 'partner_registration_request',
                targetId: (string) $row->registration_uuid,
                reasonCode: 'REGISTRATION_REJECTED',
                metadata: [
                    'username' => (string) $row->username,
                    'rejection_reason' => mb_substr($cleanReason, 0, 255),
                ],
                request: $request,
            );

            return [
                'registration_id' => (int) $row->id,
                'status' => self::STATUS_REJECTED,
                'rejection_reason' => mb_substr($cleanReason, 0, 255),
                '_notify_email' => (string) ($row->email ?? ''),
                '_notify_network_name' => (string) $row->network_name,
            ];
        });

        $notifyEmail = (string) ($result['_notify_email'] ?? '');
        $notifyNetwork = (string) ($result['_notify_network_name'] ?? '');
        unset($result['_notify_email'], $result['_notify_network_name']);
        if ($notifyEmail !== '') {
            $this->otpGateway->sendStatusNotification($notifyEmail, $notifyNetwork, self::STATUS_REJECTED, (string) $result['rejection_reason']);
        }

        return $result;
    }

    /**
     * Re-send approval or rejection email notification for a reviewed registration request.
     *
     * @return array<string, mixed>
     */
    public function resendStatusNotification(int $registrationId, User $admin, ?Request $request = null): array
    {
        if (! $admin->hasRole('super_admin')) {
            throw new DomainException('FORBIDDEN: Only super_admin can resend partner registration notifications.');
        }

        $row = DB::table('partner_registration_requests')->where('id', $registrationId)->first();
        if (! $row) {
            throw new DomainException('REGISTRATION_NOT_FOUND: Registration request not found.');
        }

        if (! in_array((string) $row->status, [self::STATUS_APPROVED, self::STATUS_REJECTED], true)) {
            throw new DomainException('REGISTRATION_NOT_REVIEWED: Only APPROVED or REJECTED requests can resend status notifications.');
        }

        $sent = $this->otpGateway->sendStatusNotification(
            email: (string) $row->email,
            networkName: (string) $row->network_name,
            status: (string) $row->status,
            reason: $row->rejection_reason !== null ? (string) $row->rejection_reason : null,
            locale: 'ar',
        );

        $this->audit->record(
            action: 'partner_registration.notification_resent',
            actorUserId: $admin->id,
            actorRole: 'super_admin',
            targetType: 'partner_registration_request',
            targetId: (string) $row->registration_uuid,
            metadata: [
                'status' => (string) $row->status,
                'delivered' => $sent,
            ],
            request: $request,
        );

        return [
            'registration_id' => $registrationId,
            'status' => (string) $row->status,
            'notification_sent' => $sent,
        ];
    }
}
