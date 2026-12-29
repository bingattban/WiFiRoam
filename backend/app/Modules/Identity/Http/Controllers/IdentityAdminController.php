<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Services\AccountPhoneIdentity;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

final class IdentityAdminController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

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

        $users = DB::table('users')
            ->select('id', 'name', 'email', 'username', 'status', 'mfa_enabled', 'created_at')
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->map(function (object $row): array {
                $roles = DB::table('roles')
                    ->join('role_user', 'roles.id', '=', 'role_user.role_id')
                    ->where('role_user.user_id', $row->id)
                    ->pluck('roles.slug')
                    ->map(static fn (mixed $slug): string => (string) $slug)
                    ->values()
                    ->all();

                return [
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'email' => $row->email,
                    'username' => $row->username,
                    'status' => (string) $row->status,
                    'mfa_enabled' => (bool) $row->mfa_enabled,
                    'roles' => $roles,
                ];
            })
            ->all();

        return ApiResponse::ok(['users' => $users], 200, $request);
    }

    public function storeUser(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasRole('super_admin')) {
            return ApiResponse::error('FORBIDDEN', 'Super administrator role required.', 403, [], $request);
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
                } elseif (isset($validated['partner_id'])) {
                    DB::table('tenant_memberships')->updateOrInsert(
                        ['user_id' => $target->id, 'partner_id' => (int) $validated['partner_id']],
                        ['role_id' => $roleId, 'status' => 'ACTIVE', 'updated_at' => now('UTC'), 'created_at' => now('UTC')],
                    );
                }
            }
            $target->tokens()->delete();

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
