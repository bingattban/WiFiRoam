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
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE export_jobs MODIFY COLUMN status VARCHAR(32) NOT NULL DEFAULT 'QUEUED'");
        }

        Schema::table('export_jobs', function (Blueprint $table): void {
            $table->string('idempotency_key', 191)->nullable()->unique()->after('job_uuid');
            $table->string('queue_name', 48)->default('reports')->after('format');
            $table->unsignedSmallInteger('attempt_count')->default(0)->after('status');
            $table->string('last_error', 500)->nullable()->after('attempt_count');
            $table->dateTime('started_at_utc', 6)->nullable()->after('completed_at_utc');
            $table->dateTime('retention_until_utc', 6)->nullable()->after('expires_at_utc');

            $table->index(['status', 'retention_until_utc'], 'idx_export_jobs_status_retention');
        });
    }

    public function down(): void
    {
        Schema::table('export_jobs', function (Blueprint $table): void {
            $table->dropIndex('idx_export_jobs_status_retention');
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn([
                'idempotency_key',
                'queue_name',
                'attempt_count',
                'last_error',
                'started_at_utc',
                'retention_until_utc',
            ]);
        });
    }
};
