<?php

declare(strict_types=1);

// Invoked only via stdin in the production-image disposable CI stack.
use App\Models\User;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Customers\Services\CustomerAccountService;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Customers\Services\CustomerWalletService;
use App\Modules\Identity\Services\TotpMfaService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\SyntheticRoamingFixtures;

if (getenv('WR_RUN_DISPOSABLE_COMPOSE_TEST') !== 'true' || getenv('GITHUB_ACTIONS') !== 'true') {
    exit(2);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require_once 'tests/Support/SyntheticRoamingFixtures.php';

if (User::query()->exists()) {
    throw new RuntimeException('Browser fixture setup requires a fresh empty disposable user database.');
}

$password = bin2hex(random_bytes(16)).'Aa#7';
$totp = app(TotpMfaService::class);
$secret = $totp->generateSecret();
$makeUser = static function (string $name, string $email, string $role) use ($password): User {
    $user = User::query()->create([
        'name' => $name,
        'email' => $email,
        'password' => Hash::make($password),
        'status' => 'ACTIVE',
    ]);
    DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('slug', $role)->value('id')]);

    return $user;
};
$admin = $makeUser('CI Administrator', 'admin@browser-ci.example.com', 'super_admin');
$admin->forceFill(['mfa_enabled' => true, 'mfa_secret_encrypted' => $totp->encryptSecret($secret)])->save();
$partner = $makeUser('CI Network Operator', 'partner@browser-ci.example.com', 'partner_operator');
$partnerId = SyntheticRoamingFixtures::createPartner('BROWSER-CI');
SyntheticRoamingFixtures::createNetwork($partnerId, 'BROWSER-CI-NET');
DB::table('tenant_memberships')->insert([
    'user_id' => $partner->id,
    'partner_id' => $partnerId,
    'role_id' => DB::table('roles')->where('slug', 'partner_operator')->value('id'),
    'status' => 'ACTIVE',
    'created_at' => now('UTC'),
    'updated_at' => now('UTC'),
]);
$customer = app(CustomerAccountService::class)->registerCustomer(
    name: 'CI Customer',
    email: 'customer@browser-ci.example.com',
    password: $password,
    phone: '770009999',
);
app(CustomerWalletService::class)->fundWalletByAdmin((int) $customer['user']->id, '2000.0000', 'CI-BROWSER-RECEIPT', 'ci-browser-funding', (int) $admin->id);
$versionId = SyntheticRoamingFixtures::createPackageVariant('CI-BROWSER-PKG', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
$packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');
// Use the actual production tariff policy, including immutable funded exposure.
app(TariffManagerService::class)->publishTariffVersion(null, $packageId, '100.0000', 'YER', now('UTC')->subDay(), (int) $admin->id);
$batch = app(VoucherGeneratorService::class)->generateBatch($versionId, 2, 'COMMERCIAL_PREPAID', markAsSold: false);
app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase((int) $batch['batch_id'], (int) $admin->id);

echo json_encode([
    'E2E_CUSTOMER_EMAIL' => 'customer@browser-ci.example.com',
    'E2E_CUSTOMER_PASSWORD' => $password,
    'E2E_PARTNER_EMAIL' => $partner->email,
    'E2E_PARTNER_PASSWORD' => $password,
    'E2E_ADMIN_EMAIL' => $admin->email,
    'E2E_ADMIN_PASSWORD' => $password,
    'E2E_ADMIN_TOTP_SECRET' => $secret,
    'E2E_GUEST_VOUCHER_CODE' => $batch['vouchers'][0]['username'],
    'E2E_PURCHASE_PACKAGE_ID' => (string) $packageId,
], JSON_THROW_ON_ERROR);
