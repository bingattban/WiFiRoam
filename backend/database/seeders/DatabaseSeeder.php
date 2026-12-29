<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed production-safe, idempotent system reference data (Step 05.8 / 25.2).
     * Never creates static admin credentials or synthetic demo accounts.
     */
    public function run(): void
    {
        $this->call([
            RoleAndPermissionSeeder::class,
        ]);
    }
}
