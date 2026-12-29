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
            $table->string('deployment_status', 64)->default('UNMANAGED')->change();
        });
    }

    public function down(): void
    {
        // Preserve quarantined profiles rather than truncating their safety state during rollback.
        if (DB::table('router_hotspot_profiles')->whereRaw('CHAR_LENGTH(deployment_status) > 32')->exists()) {
            throw new RuntimeException('Cannot safely narrow deployment_status while longer HotSpot safety states exist.');
        }

        Schema::table('router_hotspot_profiles', function (Blueprint $table): void {
            $table->string('deployment_status', 32)->default('UNMANAGED')->change();
        });
    }
};
