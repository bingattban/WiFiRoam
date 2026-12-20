<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProductionBootstrapService
{
    /**
     * Validate production configuration invariants before initialization or startup (Phase 25.2).
     *
     * @return list<string>
     */
    public function validateEnvironmentConfig(): array
    {
        $errors = [];

        if (trim((string) config('app.key', '')) === '') {
            $errors[] = 'APP_KEY must be set before starting Wi-Fi Roam.';
        }

        if ((string) config('app.env') === 'production' && (bool) config('app.debug', false) === true) {
            $errors[] = 'APP_DEBUG must be false when APP_ENV=production.';
        }

        $radiusToken = trim((string) config('wifi_roam.radius_internal_token', ''));
        if (strlen($radiusToken) < 24 || str_contains(strtolower($radiusToken), 'change_me')) {
            $errors[] = 'RADIUS_REST_INTERNAL_TOKEN must be at least 24 random characters and never a placeholder.';
        }

        if ((string) config('database.default') !== 'mariadb' && (string) config('app.env') === 'production') {
            $errors[] = 'DB_CONNECTION must be mariadb in production.';
        }

        return $errors;
    }

    /**
     * Safely initialize the first super_admin account without static default passwords
     * and strictly refusing to overwrite an existing super_admin or database state (Phase 25.2).
     *
     * @return array{created: bool, email: string, password_written_to: string|null}
     */
    public function initializeFirstSuperAdmin(
        string $name,
        string $email,
        ?string $password = null,
        ?string $writeGeneratedPasswordTo = null,
    ): array {
        $superRoleId = DB::table('roles')->where('slug', 'super_admin')->value('id');
        if ($superRoleId === null) {
            throw new DomainException('Role super_admin is missing. Run RoleAndPermissionSeeder first.');
        }

        $existingSuperAdmin = DB::table('role_user')
            ->where('role_id', (int) $superRoleId)
            ->exists();

        if ($existingSuperAdmin) {
            throw new DomainException('REFUSED_OVERWRITE: A super_admin account already exists. Destructive re-initialization is prohibited.');
        }

        $normalizedEmail = strtolower(trim($email));
        if (! filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('INVALID_ADMIN_EMAIL: A valid administrator email address is required.');
        }

        $generated = false;
        if ($password === null || trim($password) === '') {
            $password = Str::password(24, letters: true, numbers: true, symbols: true, spaces: false);
            $generated = true;
        } elseif (strlen($password) < 14) {
            throw new DomainException('WEAK_ADMIN_PASSWORD: Initial super_admin password must be at least 14 characters.');
        }

        if ($generated && ($writeGeneratedPasswordTo === null || trim($writeGeneratedPasswordTo) === '')) {
            throw new DomainException('PASSWORD_OUTPUT_FILE_REQUIRED: Generated credentials must be written to a 0600 file, never printed to logs.');
        }

        DB::transaction(function () use ($name, $normalizedEmail, $password, $superRoleId): void {
            $user = User::create([
                'name' => trim($name) !== '' ? trim($name) : 'Wi-Fi Roam Administrator',
                'email' => $normalizedEmail,
                'password' => $password,
                'status' => 'active',
            ]);

            DB::table('role_user')->insert([
                'user_id' => $user->id,
                'role_id' => (int) $superRoleId,
            ]);
        });

        $writtenPath = null;
        if ($generated) {
            $dir = dirname($writeGeneratedPasswordTo);
            if (! is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            file_put_contents($writeGeneratedPasswordTo, $password."\n");
            @chmod($writeGeneratedPasswordTo, 0600);
            $writtenPath = $writeGeneratedPasswordTo;
        }

        return [
            'created' => true,
            'email' => $normalizedEmail,
            'password_written_to' => $writtenPath,
        ];
    }
}
