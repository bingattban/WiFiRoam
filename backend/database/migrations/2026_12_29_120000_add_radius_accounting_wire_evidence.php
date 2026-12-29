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
        Schema::table('raw_accounting_observations', function (Blueprint $table): void {
            $table->unsignedInteger('acct_delay_time_seconds')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('raw_accounting_observations')->whereNotNull('acct_delay_time_seconds')->exists()) {
            throw new RuntimeException('Rollback would remove recorded RADIUS wire evidence. Restore a verified snapshot instead.');
        }

        Schema::table('raw_accounting_observations', function (Blueprint $table): void {
            $table->dropColumn('acct_delay_time_seconds');
        });
    }
};
