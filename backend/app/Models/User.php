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
     * Granular permission matrix for operational and customer administration (Step 09.4 v1.4).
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
        'branding.view' => ['super_admin', 'general_manager'],
        'branding.manage' => ['super_admin', 'general_manager'],
        'branding.publish' => ['super_admin', 'general_manager'],
        'customers.view' => ['super_admin', 'finance_admin', 'support_agent'],
        'customers.identity.read' => ['super_admin', 'support_agent'],
        'customers.finance.read' => ['super_admin', 'finance_admin'],
        'customers.audit.read' => ['super_admin'],
        'customers.close' => ['super_admin'],
        'customers.status.manage' => ['super_admin', 'support_agent'],
        'customers.modifications.review' => ['super_admin', 'support_agent'],
        'customers.wallet.fund' => ['super_admin', 'finance_admin'],
    ];

    public const ADMINISTRATION_ROLES = ['super_admin', 'general_manager', 'finance_admin', 'network_ops', 'support_agent'];

    public const PARTNER_ROLES = ['partner_owner', 'partner_operator'];

    public const CUSTOMER_ROLES = ['customer_account', 'customer'];

    /** @return list<string> */
    public static function availablePortalRoles(): array
    {
        $roles = [...self::ADMINISTRATION_ROLES, ...self::PARTNER_ROLES];
        if (config('wifi_roam.release_access.agent_sales_enabled', false) === true) {
            $roles[] = 'sales_agent';
        }
        if (config('wifi_roam.release_access.customer_accounts_enabled', true) === true) {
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
        if (config('wifi_roam.release_access.customer_accounts_enabled', true) === true && array_intersect($roles, self::CUSTOMER_ROLES) !== []) {
            return 'CUSTOMER';
        }

        return null;
    }

    public const USERNAME_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9._-]{2,63}\z/';

    /** @var list<string> */
    protected $fillable = [
        'name',
        'email',
        'username',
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
            ->exists()
            || DB::table('roles')
                ->join('tenant_memberships', 'roles.id', '=', 'tenant_memberships.role_id')
                ->where('tenant_memberships.user_id', $this->id)
                ->where('tenant_memberships.status', 'ACTIVE')
                ->whereNotNull('tenant_memberships.partner_id')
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
            'general_manager',
            'finance_admin',
            'network_ops',
            'support_agent',
        ]);
    }

    public function canReadMonitoringDiagnostics(): bool
    {
        return $this->hasAnyRole(['super_admin', 'network_ops', 'support_agent', 'finance_admin']);
    }

    public function canReadOperationsMetrics(): bool
    {
        return $this->hasAnyRole(['super_admin', 'network_ops', 'finance_admin']);
    }

    public function canReadPartnerFinancials(): bool
    {
        return $this->canManageFinance()
            || ($this->portalLayer() === 'PARTNER_READ_ONLY' && $this->authorizedPartnerIds() !== []);
    }

    public function canManageFinance(): bool
    {
        return $this->hasAnyRole(['super_admin', 'general_manager', 'finance_admin']);
    }

    /**
     * Stage 10: Settlement payment execution & status transitions are strictly restricted
     * to the approved General Manager role (super_admin / general_manager).
     */
    public function canExecuteSettlementPayments(): bool
    {
        return $this->hasAnyRole(['super_admin', 'general_manager']);
    }

    /**
     * Phase VIS-01: Global branding management is strictly restricted to General Manager (super_admin / general_manager).
     */
    public function canManageBranding(): bool
    {
        return $this->hasAnyRole(['super_admin', 'general_manager']);
    }

    public function isCustomerAccount(): bool
    {
        return $this->portalLayer() === 'CUSTOMER';
    }

    /** Read access to the existing administrative customer directory and records. */
    public function canManageCustomers(): bool
    {
        return $this->hasScopedPermission('customers.view');
    }

    public function canReadCustomerIdentity(): bool
    {
        return $this->hasScopedPermission('customers.identity.read');
    }

    public function canReadCustomerFinance(): bool
    {
        return $this->hasScopedPermission('customers.finance.read');
    }

    public function canReadCustomerAudit(): bool
    {
        return $this->hasScopedPermission('customers.audit.read');
    }

    public function canCloseCustomerAccount(): bool
    {
        return $this->hasScopedPermission('customers.close');
    }

    public function canChangeCustomerStatus(): bool
    {
        return $this->hasScopedPermission('customers.status.manage');
    }

    public function canReviewCustomerModifications(): bool
    {
        return $this->hasScopedPermission('customers.modifications.review');
    }

    public function canFundCustomerWallets(): bool
    {
        return $this->hasScopedPermission('customers.wallet.fund');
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
            ->join('roles', 'roles.id', '=', 'tenant_memberships.role_id')
            ->where('tenant_memberships.user_id', $this->id)
            ->where('tenant_memberships.status', 'ACTIVE')
            ->whereNotNull('tenant_memberships.partner_id')
            ->whereIn('roles.slug', self::PARTNER_ROLES)
            ->distinct()
            ->pluck('tenant_memberships.partner_id')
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
