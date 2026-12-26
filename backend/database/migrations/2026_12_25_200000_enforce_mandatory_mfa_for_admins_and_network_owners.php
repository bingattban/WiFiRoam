<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        DB::table('roles')
            ->whereIn('slug', ['super_admin', 'finance_admin', 'network_ops', 'support_agent', 'partner_owner'])
            ->update([
                'requires_mfa' => true,
                'updated_at' => now('UTC'),
            ]);

        DB::table('roles')
            ->where('slug', 'customer_account')
            ->update([
                'requires_mfa' => false,
                'updated_at' => now('UTC'),
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        DB::table('roles')
            ->whereIn('slug', ['support_agent', 'partner_owner'])
            ->update([
                'requires_mfa' => false,
                'updated_at' => now('UTC'),
            ]);
    }
};
