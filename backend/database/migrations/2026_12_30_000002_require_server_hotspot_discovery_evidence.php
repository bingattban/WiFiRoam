<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('router_hotspot_profiles', function (Blueprint $table): void {
            $table->timestamp('server_discovery_verified_at_utc')->nullable();
        });

        // Legacy qualification could be derived from caller-supplied data.
        // Preserve snapshots and history; require server requalification.
        DB::table('router_hotspot_profiles')->where('compatibility_status', 'QUALIFIED')
            ->update(['compatibility_status' => 'UNQUALIFIED']);
    }

    public function down(): void
    {
        // Never restore a historical unverified QUALIFIED state.
        Schema::table('router_hotspot_profiles', function (Blueprint $table): void {
            $table->dropColumn('server_discovery_verified_at_utc');
        });
    }
};
