<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Services\AccountPhoneIdentity;
use App\Modules\Identity\Services\TotpMfaService;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

final class IdentityAdminController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TotpMfaService $totp,
    ) {}

    public function indexRoles(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasRole('super_admin')) {
            return ApiResponse::error('FORBIDDEN', 'Super administrator role required.', 403, [], $request);
        }

        $roles = DB::table('roles')
            ->select('id', 'slug', 'name_en', 'name_ar', 'requires_mfa')
            ->whereIn('slug', User::availablePortalRoles())
            ->orderBy('id')
            ->get()
            ->all();

        return ApiResponse::ok(['roles' => $roles], 200, $request);
    }

    public function indexUsers(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasRole('super_admin')) {
            return ApiResponse::error('FORBIDDEN', 'Super administrator role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'after_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $limit = (int) ($validated['limit'] ?? 100);
        $rows = DB::table('users')
            ->select('id', 'name', 'email', 'username', 'status', 'mfa_enabled')
            ->where('id', '>', (int) ($validated['after_id'] ?? 0))
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $roles = DB::table('roles')
            ->join('role_user', 'roles.id', '=', 'role_user.role_id')
            ->whereIn('role_user.user_id', $rows->pluck('id')->all())
            ->select('role_user.user_id', 'roles.slug')
            ->orderBy('roles.slug')
            ->get()
            ->groupBy('user_id');

        $users = $rows->map(static function (object $row) use ($roles): array {
            return [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'email' => $row->email,
                'username' => $row->username,
                'status' => (string) $row->status,
                'mfa_enabled' => (bool) $row->mfa_enabled,
                'roles' => $roles->get($row->id, collect())->pluck('slug')->all(),
            ];
        })->values()->all();

        return ApiResponse::ok([
            'users' => $users,
            'next_after_id' => $hasMore ? (int) $rows->last()->id : null,
        ], 200, $request);
    }

    public function storeUser(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasRole('super_admin')) {
            return ApiResponse::error('FORBIDDEN', 'Super administrator role required.', 403, [], $request);
        }

        if ($request->exists('approved_application_id')) {
            return $this->provisionApprovedOwner($request, $actor);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'username' => [config('wifi_roam.require_username_transition', false) ? 'required' : 'nullable', 'string', 'regex:'.User::USERNAME_PATTERN],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'phone' => ['required_if:role_slug,customer_account', 'nullable', 'string', 'max:32'],
            'password' => ['required', 'string', 'max:128', Password::min(10)->numbers()->symbols(), 'regex:/[\p{P}\p{S}]/u'],
            'role_slug' => ['required', 'string', 'exists:roles,slug', 'in:'.implode(',', User::availablePortalRoles())],
            'status' => ['sometimes', 'in:ACTIVE,SUSPENDED'],
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
        ]);

        if (in_array($validated['role_slug'], User::CUSTOMER_ROLES, true) && ($validated['status'] ?? 'ACTIVE') !== 'ACTIVE') {
            return ApiResponse::error('CUSTOMER_STATUS_WORKFLOW_REQUIRED', 'Use the reviewed customer status workflow after creating the account.', 422, [], $request);
        }

        $role = DB::table('roles')->where('slug', $validated['role_slug'])->first();
        $isPartner = in_array($validated['role_slug'], User::PARTNER_ROLES, true);
        if ($isPartner !== isset($validated['partner_id'])) {
            return ApiResponse::error('VALIDATION_ERROR', 'A partner account requires a partner ID; administration accounts must not specify one.', 422, [], $request);
        }

        $username = isset($validated['username']) ? strtolower((string) $validated['username']) : null;
        if ($username !== null && User::query()->where('username', $username)->exists()) {
            return ApiResponse::error('USERNAME_ALREADY_IN_USE', 'Choose another username.', 409, [], $request);
        }

        try {
            $phone = isset($validated['phone']) ? AccountPhoneIdentity::requireValid((string) $validated['phone']) : null;
            $created = DB::transaction(function () use ($validated, $role, $username, $phone): User {
                $user = User::query()->create([
                    'name' => $validated['name'],
                    'email' => strtolower(trim((string) $validated['email'])),
                    'username' => $username,
                    'password' => Hash::make($validated['password']),
                    'status' => $validated['status'] ?? 'ACTIVE',
                ]);

                DB::table('role_user')->insert([
                    'user_id' => $user->id,
                    'role_id' => $role->id,
                ]);
                if ($phone !== null) {
                    AccountPhoneIdentity::assign((int) $user->id, $phone);
                    if (in_array($validated['role_slug'], User::CUSTOMER_ROLES, true)) {
                        DB::table('customer_profiles')->insert([
                            'user_id' => $user->id,
                            'phone' => $phone,
                            'created_at' => now('UTC'),
                            'updated_at' => now('UTC'),
                        ]);
                    }
                }

                if (isset($validated['partner_id'])) {
                    DB::table('tenant_memberships')->insert([
                        'user_id' => $user->id,
                        'partner_id' => $validated['partner_id'],
                        'role_id' => $role->id,
                        'status' => 'ACTIVE',
                        'created_at' => now('UTC'),
                        'updated_at' => now('UTC'),
                    ]);
                }

                return $user;
            });
        } catch (DomainException $e) {
            return ApiResponse::error('PHONE_INVALID_OR_UNAVAILABLE', $e->getMessage(), str_contains($e->getMessage(), 'PHONE_UNAVAILABLE') ? 409 : 422, [], $request);
        } catch (UniqueConstraintViolationException $e) {
            if ($username !== null && User::query()->where('username', $username)->exists()) {
                return ApiResponse::error('USERNAME_ALREADY_IN_USE', 'Choose another username.', 409, [], $request);
            }
            if (User::query()->where('email', strtolower(trim((string) $validated['email'])))->exists()) {
                return ApiResponse::error('EMAIL_ALREADY_REGISTERED', 'Choose another email address.', 409, [], $request);
            }

            throw $e;
        }

        $this->audit->record(
            action: 'identity.user_created',
            actorUserId: $actor->id,
            actorRole: 'super_admin',
            partnerId: null,
            targetType: 'user',
            targetId: (string) $created->id,
            reasonCode: null,
            metadata: [
                'email' => $created->email,
                'role_slug' => $validated['role_slug'],
                'partner_id' => $validated['partner_id'] ?? null,
                'password' => $validated['password'], // Automatically redacted by SecretRedactor
            ],
            request: $request,
        );

        return ApiResponse::ok([
            'id' => $created->id,
            'name' => $created->name,
            'email' => $created->email,
            'username' => $created->username,
            'status' => $created->status,
            'roles' => [$validated['role_slug']],
        ], 201, $request);
    }

    /**
     * Provision one new owner for an approved application, never an existing
     * customer account and never an automatically created partner/network.
     */
    private function provisionApprovedOwner(Request $request, User $actor): JsonResponse
    {
        // This path requires the already approved, staged privileged MFA policy;
        // never change rollout configuration from an account creation request.
        if (! config('wifi_roam.enforce_privileged_mfa', false) && ! config('wifi_roam.require_username_transition', false)) {
            return ApiResponse::error('OWNER_MFA_POLICY_PENDING', 'Privileged MFA rollout is required before approved owner provisioning.', 409, [], $request);
        }

        $data = $request->validate([
            'approved_application_id' => ['required', 'integer', 'min:1'],
            'partner_id' => ['required', 'integer', 'min:1'],
            'role_slug' => ['required', 'in:partner_owner'],
            'username' => ['required', 'string', 'regex:'.User::USERNAME_PATTERN],
            'email' => ['required', 'email', 'max:190'],
            'password' => ['required', 'string', 'max:128', Password::min(10)->numbers()->symbols(), 'regex:/[\p{P}\p{S}]/u'],
            'phone' => ['nullable', 'string', 'max:32'],
            'status' => ['sometimes', 'in:ACTIVE'],
            'ownership_confirmed' => ['required', 'accepted'],
            'handoff_reference' => ['required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9._:\/-]+\z/'],
            'current_password' => ['required', 'string', 'max:128'],
            'totp_code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/'],
        ]);
        $username = strtolower((string) $data['username']);
        $email = strtolower(trim((string) $data['email']));

        try {
            $phone = isset($data['phone']) ? AccountPhoneIdentity::requireValid((string) $data['phone']) : null;

            return DB::transaction(function () use ($actor, $data, $username, $email, $phone, $request): JsonResponse {
                $reviewer = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $secret = $reviewer->mfa_enabled ? $this->totp->tryDecryptValidSecret($reviewer->mfa_secret_encrypted) : null;
                $lastUsedStep = $reviewer->mfa_last_used_step !== null ? (int) $reviewer->mfa_last_used_step : null;
                $matchedStep = $secret !== null
                    ? $this->totp->verifyAndReturnMatchedStep($secret, (string) $data['totp_code'], $lastUsedStep)
                    : null;
                if (! $reviewer->isActiveAccount() || ! $reviewer->hasRole('super_admin')
                    || ! Hash::check($data['current_password'], $reviewer->password)
                    || $secret === null || $matchedStep === null) {
                    return ApiResponse::error('OWNER_PROVISIONING_REAUTH_REQUIRED', 'Fresh administrator password and MFA required.', 403, [], $request);
                }
                $reviewer->forceFill(['mfa_last_used_step' => $matchedStep])->save();

                $application = DB::table('partner_applications')->where('id', $data['approved_application_id'])->lockForUpdate()->first();
                if ($application === null || $application->status !== 'APPROVED' || $application->receipt_confirmed_at === null || $application->reviewed_by === null || $application->reviewed_at === null) {
                    return ApiResponse::error('APPLICATION_NOT_APPROVED', 'Only a confirmed and reviewed approved application may be provisioned.', 409, [], $request);
                }
                if ($email !== strtolower(trim((string) $application->contact_email))) {
                    return ApiResponse::error('APPROVED_CONTACT_MISMATCH', 'Account email must match the approved contact.', 422, [], $request);
                }

                // The locked application is the idempotency boundary. A retry
                // never resets credentials or associates another tenant.
                $existing = DB::table('partner_application_owner_provisionings')->where('application_id', $application->id)->first();
                if ($existing !== null) {
                    $owner = User::query()->findOrFail($existing->owner_user_id);
                    if ((int) $existing->partner_id !== (int) $data['partner_id'] || $owner->username !== $username || $owner->email !== $email) {
                        return ApiResponse::error('OWNER_ALREADY_PROVISIONED', 'Application already references an owner; no credentials or membership changed.', 409, [], $request);
                    }

                    return ApiResponse::ok([
                        'id' => (int) $existing->owner_user_id,
                        'partner_id' => (int) $existing->partner_id,
                        'already_provisioned' => true,
                    ], 200, $request);
                }

                $partner = DB::table('partners')->where('id', $data['partner_id'])->lockForUpdate()->first();
                if ($partner === null || $partner->status !== 'ACTIVE') {
                    return ApiResponse::error('OWNER_PARTNER_NOT_ACTIVE', 'Select an existing active partner after external ownership review.', 409, [], $request);
                }
                if (User::query()->where('username', $username)->orWhere('email', $email)->exists()) {
                    return ApiResponse::error('OWNER_IDENTITY_UNAVAILABLE', 'Create a separate unique account. Existing accounts cannot be converted.', 409, [], $request);
                }

                $roleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');
                if ($roleId <= 0) {
                    throw new DomainException('Partner owner role unavailable.');
                }
                $user = User::query()->create([
                    'name' => (string) $application->contact_name,
                    'username' => $username,
                    'email' => $email,
                    'password' => Hash::make($data['password']),
                    'status' => 'ACTIVE',
                ]);
                DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => $roleId]);
                if ($phone !== null) {
                    AccountPhoneIdentity::assign((int) $user->id, $phone);
                }
                DB::table('tenant_memberships')->insert([
                    'user_id' => $user->id, 'role_id' => $roleId, 'partner_id' => $partner->id,
                    'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                DB::table('partner_application_owner_provisionings')->insert([
                    'application_id' => $application->id, 'owner_user_id' => $user->id,
                    'partner_id' => $partner->id, 'provisioned_by' => $reviewer->id,
                    'handoff_reference' => $data['handoff_reference'], 'provisioned_at' => now('UTC'),
                ]);
                $this->audit->record(
                    action: 'ONBOARDING_OWNER_PROVISIONED',
                    actorUserId: $reviewer->id,
                    actorRole: 'super_admin',
                    partnerId: (int) $partner->id,
                    targetType: 'partner_application',
                    targetId: (string) $application->id,
                    metadata: [
                        'owner_user_id' => $user->id,
                        'ownership_confirmation_recorded' => true,
                        'handoff_reference_recorded' => true,
                        'credential_delivery_verified' => false,
                    ],
                    request: $request,
                );

                return ApiResponse::ok(['id' => $user->id, 'partner_id' => (int) $partner->id, 'already_provisioned' => false], 201, $request);
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            return ApiResponse::error('OWNER_IDENTITY_UNAVAILABLE', 'Owner account conflicts with an existing account or application record.', 409, [], $request);
        } catch (DomainException $e) {
            return ApiResponse::error('OWNER_PROVISIONING_INVALID', 'Owner provisioning failed validation; no account was created.', 422, [], $request);
        }
    }

    public function updateUser(Request $request, int $userId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasRole('super_admin')) {
            return ApiResponse::error('FORBIDDEN', 'Super administrator role required.', 403, [], $request);
        }

        $target = User::query()->find($userId);
        if (! $target) {
            return ApiResponse::error('NOT_FOUND', 'User not found.', 404, [], $request);
        }

        $validated = $request->validate([
            'role_slug' => ['sometimes', 'string', 'exists:roles,slug', 'in:'.implode(',', User::availablePortalRoles())],
            'status' => ['sometimes', 'in:ACTIVE,SUSPENDED'],
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
        ]);

        if (! isset($validated['role_slug']) && ! isset($validated['status'])) {
            return ApiResponse::error('VALIDATION_ERROR', 'Provide role_slug or status to update.', 422, [], $request);
        }

        if ($target->id === $actor->id) {
            if (($validated['status'] ?? null) === 'SUSPENDED' || (isset($validated['role_slug']) && $validated['role_slug'] !== 'super_admin')) {
                return ApiResponse::error(
                    'SELF_ADMIN_MODIFICATION_FORBIDDEN',
                    'Super administrators cannot suspend or demote their own account.',
                    422,
                    [],
                    $request,
                );
            }
        }

        if (isset($validated['role_slug'])) {
            $isPartnerRole = in_array($validated['role_slug'], User::PARTNER_ROLES, true);
            $hasExistingPartner = $target->authorizedPartnerIds() !== [];
            if ($isPartnerRole && ! isset($validated['partner_id']) && ! $hasExistingPartner) {
                return ApiResponse::error(
                    'VALIDATION_ERROR',
                    'A partner role requires an active partner_id membership.',
                    422,
                    [],
                    $request,
                );
            }
            if (! $isPartnerRole && isset($validated['partner_id'])) {
                return ApiResponse::error(
                    'VALIDATION_ERROR',
                    'Administration accounts must not specify a partner_id.',
                    422,
                    [],
                    $request,
                );
            }
        }

        $updated = DB::transaction(function () use ($target, $validated): bool {
            $target = User::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            // No alternate administrative path may reactivate a held customer or convert roles.
            if ($target->hasAnyRole(User::CUSTOMER_ROLES)
                || (isset($validated['role_slug']) && in_array($validated['role_slug'], User::CUSTOMER_ROLES, true))) {
                return false;
            }

            if (isset($validated['status'])) {
                $target->status = $validated['status'];
                $target->save();
            }

            if (isset($validated['role_slug'])) {
                $roleId = (int) DB::table('roles')->where('slug', $validated['role_slug'])->value('id');
                DB::table('role_user')->where('user_id', $target->id)->delete();
                DB::table('role_user')->insert([
                    'user_id' => $target->id,
                    'role_id' => $roleId,
                ]);

                $isPartnerRole = in_array($validated['role_slug'], User::PARTNER_ROLES, true);
                if (! $isPartnerRole) {
                    DB::table('tenant_memberships')
                        ->where('user_id', $target->id)
                        ->where('status', 'ACTIVE')
                        ->update(['status' => 'SUSPENDED', 'updated_at' => now('UTC')]);
                } else {
                    // A partner account's role change must also update all its existing
                    // active partner-role memberships; otherwise owner privileges persist.
                    DB::table('tenant_memberships')
                        ->where('user_id', $target->id)
                        ->where('status', 'ACTIVE')
                        ->whereNotNull('partner_id')
                        ->whereIn('role_id', DB::table('roles')->whereIn('slug', User::PARTNER_ROLES)->select('id'))
                        ->update(['role_id' => $roleId, 'updated_at' => now('UTC')]);
                    if (isset($validated['partner_id'])) {
                        DB::table('tenant_memberships')->updateOrInsert(
                            ['user_id' => $target->id, 'partner_id' => (int) $validated['partner_id']],
                            ['role_id' => $roleId, 'status' => 'ACTIVE', 'updated_at' => now('UTC'), 'created_at' => now('UTC')],
                        );
                    }
                }
            }
            $target->forceFill(['remember_token' => null])->save();
            $target->tokens()->delete();
            DB::table('sessions')->where('user_id', $target->id)->delete();
            if (is_string($target->email) && $target->email !== '') {
                DB::table('password_reset_tokens')->where('email', $target->email)->delete();
            }
            DB::table('account_recovery_reviews')->where('user_id', $target->id)
                ->whereIn('status', ['PENDING', 'APPROVED'])
                ->update(['status' => 'REVOKED', 'updated_at' => now('UTC')]);

            return true;
        }, 3);

        if (! $updated) {
            return ApiResponse::error('CUSTOMER_STATUS_WORKFLOW_REQUIRED', 'Customer accounts use a separate lifecycle and cannot be converted.', 422, [], $request);
        }
        $target->refresh();

        $this->audit->record(
            action: 'identity.user_updated',
            actorUserId: $actor->id,
            actorRole: 'super_admin',
            partnerId: null,
            targetType: 'user',
            targetId: (string) $target->id,
            reasonCode: null,
            metadata: $validated,
            request: $request,
        );

        return ApiResponse::ok([
            'id' => $target->id,
            'name' => $target->name,
            'email' => $target->email,
            'username' => $target->username,
            'status' => $target->status,
            'roles' => $target->roleSlugs(),
        ], 200, $request);
    }
}
