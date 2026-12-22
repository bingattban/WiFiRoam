<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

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

        $writtenPath = null;
        $readyToCommit = false;
        try {
            DB::transaction(function () use ($name, $normalizedEmail, $password, $generated, $writeGeneratedPasswordTo, &$writtenPath, &$readyToCommit): void {
                // Serialize initializers on the existing canonical role row.
                $role = DB::table('roles')->where('slug', 'super_admin')->lockForUpdate()->first();
                if ($role === null) {
                    throw new DomainException('Role super_admin is missing. Run RoleAndPermissionSeeder first.');
                }

                if (DB::table('role_user')->where('role_id', $role->id)->lockForUpdate()->first() !== null) {
                    throw new DomainException('REFUSED_OVERWRITE: A super_admin account already exists. Destructive re-initialization is prohibited.');
                }
                if (DB::table('users')->lockForUpdate()->first() !== null) {
                    throw new DomainException('REFUSED_EXISTING_USERS: Existing accounts require an approved recovery procedure, not initial bootstrap.');
                }

                if ($generated) {
                    $path = (string) $writeGeneratedPasswordTo;
                    if (! str_starts_with($path, '/') || str_contains($path, '://') || ! is_dir(dirname($path))) {
                        throw new DomainException('PASSWORD_OUTPUT_PATH_INVALID: Use an absolute path in an existing protected directory.');
                    }

                    // CLI-only bootstrap: exclusive creation, permissions private from the first write.
                    $oldMask = umask(0077);
                    try {
                        $file = @fopen($path, 'xb');
                    } finally {
                        umask($oldMask);
                    }
                    if ($file === false) {
                        throw new DomainException('PASSWORD_OUTPUT_CREATE_FAILED: Existing files are never overwritten.');
                    }
                    $writtenPath = $path;
                    try {
                        $stat = fstat($file);
                        $payload = $password."\n";
                        if ($stat === false || ($stat['mode'] & 0777) !== 0600 || ($stat['mode'] & 0170000) !== 0100000
                            || fwrite($file, $payload) !== strlen($payload) || ! fflush($file) || ! fsync($file)) {
                            throw new DomainException('PASSWORD_OUTPUT_WRITE_FAILED: No administrator was initialized.');
                        }
                    } finally {
                        if (! fclose($file)) {
                            throw new DomainException('PASSWORD_OUTPUT_CLOSE_FAILED: No administrator was initialized.');
                        }
                    }
                }

                $user = User::create([
                    'name' => trim($name) !== '' ? trim($name) : 'Wi-Fi Roam Administrator',
                    'email' => $normalizedEmail,
                    'password' => $password,
                    'status' => 'ACTIVE',
                ]);

                DB::table('role_user')->insert([
                    'user_id' => $user->id,
                    'role_id' => (int) $role->id,
                ]);
                $readyToCommit = true;
            });
        } catch (Throwable $exception) {
            // A connection loss during COMMIT can leave its outcome unknown. Preserve the
            // protected credential file until an operator confirms the database state.
            if ($readyToCommit) {
                throw new DomainException('BOOTSTRAP_COMMIT_UNCERTAIN: Verify administrator and credential state before retrying.');
            }

            // Only remove a credential file created by this attempt, never a pre-existing file.
            if ($writtenPath !== null && ! @unlink($writtenPath)) {
                throw new DomainException('BOOTSTRAP_CLEANUP_REQUIRED: Secure the generated credential file and inspect database state before retrying.');
            }

            throw $exception;
        }

        return [
            'created' => true,
            'email' => $normalizedEmail,
            'password_written_to' => $writtenPath,
        ];
    }
}
