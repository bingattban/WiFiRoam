<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_snapshots', function (Blueprint $table): void {
            $table->char('external_scope_hash', 64)->nullable();
            $table->json('external_catalog')->nullable();
            $table->timestamp('external_pruned_at_utc')->nullable();
            $table->index(['external_scope_hash', 'external_status'], 'bs_external_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::table('backup_snapshots', function (Blueprint $table): void {
            $table->dropIndex('bs_external_scope_idx');
            $table->dropColumn(['external_scope_hash', 'external_catalog', 'external_pruned_at_utc']);
        });
    }
};
