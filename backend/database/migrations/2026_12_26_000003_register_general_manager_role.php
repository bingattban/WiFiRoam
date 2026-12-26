<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now('UTC');

        // Existing installations may have a manually provisioned role. Preserve its ID and assignments.
        DB::table('roles')->insertOrIgnore([
            'slug' => 'general_manager',
            'name_en' => 'General Manager',
            'name_ar' => 'المدير العام',
            'requires_mfa' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('roles')->where('slug', 'general_manager')->update([
            'requires_mfa' => true,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        // The role was already recognized by the authorization model before this migration.
        // Do not remove an existing role, revoke its assigned users, or weaken its MFA policy.
    }
};
