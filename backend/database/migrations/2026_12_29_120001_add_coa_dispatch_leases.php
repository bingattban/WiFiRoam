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
        Schema::table('coa_requests', function (Blueprint $table): void {
            $table->unsignedTinyInteger('dispatch_attempt_count')->default(0);
            $table->uuid('dispatch_attempt_uuid')->nullable();
            $table->dateTime('dispatch_lease_until_utc', 6)->nullable();
            $table->index(['status', 'dispatch_lease_until_utc'], 'coa_dispatch_due_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('coa_requests')->where('dispatch_attempt_count', '>', 0)->exists()) {
            throw new RuntimeException('Rollback would discard RADIUS dispatch history. Restore a verified snapshot instead.');
        }

        Schema::table('coa_requests', function (Blueprint $table): void {
            $table->dropIndex('coa_dispatch_due_idx');
            $table->dropColumn(['dispatch_attempt_count', 'dispatch_attempt_uuid', 'dispatch_lease_until_utc']);
        });
    }
};
