<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Granular permission matrix for Login Page Management (LP-01..LP-07) and Backup & Recovery (Q23..Q29) (Step 09.4 v1.4).
     * Never grants customer refund or deferred commercial plan activation permissions.
     *
     * @var array<string, list<string>>
     */
    public const SCOPED_PERMISSION_ROLES = [
        'login_pages.view' => ['super_admin', 'network_ops'],
        'login_pages.design.edit' => ['super_admin', 'network_ops'],
        'login_pages.release.approve' => ['super_admin', 'network_ops'],
        'login_pages.publish' => ['super_admin', 'network_ops'],
        'login_pages.verify' => ['super_admin', 'network_ops'],
        'login_pages.router.operate' => ['super_admin', 'network_ops'],
        'login_pages.recover' => ['super_admin', 'network_ops'],
        'login_pages.partner_status.read' => ['super_admin', 'network_ops', 'partner_owner', 'partner_operator'],
        'backups.view' => ['super_admin', 'network_ops'],
        'backups.configure' => ['super_admin', 'network_ops'],
        'backups.oauth.manage' => ['super_admin', 'network_ops'],
        'backups.run' => ['super_admin', 'network_ops'],
        'backups.verify' => ['super_admin', 'network_ops'],
        'backups.restore' => ['super_admin', 'network_ops'],
    ];

    public const ADMINISTRATION_ROLES = ['super_admin', 'finance_admin', 'network_ops', 'support_agent'];

    public const PARTNER_ROLES = ['partner_owner', 'partner_operator'];

    /** @return list<string> */
    public static function availablePortalRoles(): array
    {
        $roles = [...self::ADMINISTRATION_ROLES, ...self::PARTNER_ROLES];
        if (config('wifi_roam.release_access.agent_sales_enabled', false) === true) {
            $roles[] = 'sales_agent';
        }
        if (config('wifi_roam.release_access.customer_accounts_enabled', false) === true) {
            $roles[] = 'customer_account';
        }

        return $roles;
    }

    public function isActiveAccount(): bool
    {
        return strtoupper((string) $this->status) === 'ACTIVE';
    }

    public function portalLayer(): ?string
    {
        $roles = $this->roleSlugs();
        if (array_intersect($roles, self::ADMINISTRATION_ROLES) !== []) {
            return 'ADMINISTRATION';
        }

        if (array_intersect($roles, self::PARTNER_ROLES) !== [] || DB::table('tenant_memberships')
            ->join('roles', 'roles.id', '=', 'tenant_memberships.role_id')
            ->where('tenant_memberships.user_id', $this->id)
            ->where('tenant_memberships.status', 'ACTIVE')
            ->whereNotNull('tenant_memberships.partner_id')
            ->whereIn('roles.slug', self::PARTNER_ROLES)
            ->exists()) {
            return 'PARTNER_READ_ONLY';
        }

        // Retained for a future approved release, never enabled by default.
        if (config('wifi_roam.release_access.agent_sales_enabled', false) === true && in_array('sales_agent', $roles, true)) {
            return 'DEFERRED_AGENT';
        }
        if (config('wifi_roam.release_access.customer_accounts_enabled', false) === true && array_intersect($roles, ['customer_account', 'customer']) !== []) {
            return 'DEFERRED_CUSTOMER';
        }

        return null;
    }

    /** @var list<string> */
    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'status',
        'mfa_enabled',
        'mfa_secret_encrypted',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
        'mfa_secret_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'mfa_enabled' => 'boolean',
        ];
    }

    /**
     * @return list<string>
     */
    public function roleSlugs(): array
    {
        return DB::table('roles')
            ->join('role_user', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $this->id)
            ->pluck('roles.slug')
            ->map(static fn (mixed $slug): string => (string) $slug)
            ->values()
            ->all();
    }

    public function hasRole(string $slug): bool
    {
        return in_array($slug, $this->roleSlugs(), true);
    }

    /**
     * @param  list<string>  $slugs
     */
    public function hasAnyRole(array $slugs): bool
    {
        $roles = $this->roleSlugs();

        foreach ($slugs as $slug) {
            if (in_array($slug, $roles, true)) {
                return true;
            }
        }

        return false;
    }

    public function hasScopedPermission(string $permission): bool
    {
        $allowedRoles = self::SCOPED_PERMISSION_ROLES[$permission] ?? null;
        if ($allowedRoles === null) {
            return false;
        }

        return $this->hasAnyRole($allowedRoles);
    }

    /**
     * Whether any assigned role requires MFA under Step 09.3 / A39 policy.
     */
    public function requiresMfa(): bool
    {
        return DB::table('roles')
            ->join('role_user', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $this->id)
            ->where('roles.requires_mfa', true)
            ->exists();
    }

    /**
     * Global read/visibility across partner tenants (Super Admin, Finance, Network Ops, Support).
     * Never use this alone for write/privileged mutations — use capability-specific checks below.
     */
    public function hasGlobalTenantAccess(): bool
    {
        return $this->hasAnyRole([
            'super_admin',
            'finance_admin',
            'network_ops',
            'support_agent',
        ]);
    }

    public function canManageFinance(): bool
    {
        return $this->hasAnyRole(['super_admin', 'finance_admin']);
    }

    public function canManagePartnersAndRouters(): bool
    {
        return $this->hasAnyRole(['super_admin', 'network_ops']);
    }

    public function canManageMaintenance(): bool
    {
        return $this->hasAnyRole(['super_admin', 'network_ops']);
    }

    public function canManageLoginPages(): bool
    {
        return $this->hasScopedPermission('login_pages.publish');
    }

    public function canManageBackups(): bool
    {
        return $this->hasScopedPermission('backups.run');
    }

    /**
     * @return list<int>
     */
    public function authorizedPartnerIds(): array
    {
        return DB::table('tenant_memberships')
            ->where('user_id', $this->id)
            ->where('status', 'ACTIVE')
            ->whereNotNull('partner_id')
            ->pluck('partner_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    public function canAccessPartner(int $partnerId): bool
    {
        if ($this->hasGlobalTenantAccess()) {
            return true;
        }

        return in_array($partnerId, $this->authorizedPartnerIds(), true);
    }
}
