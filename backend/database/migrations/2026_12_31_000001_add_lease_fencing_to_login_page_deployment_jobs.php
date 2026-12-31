<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('login_page_deployment_jobs')) {
            return;
        }

        Schema::table('login_page_deployment_jobs', function (Blueprint $table): void {
            if (! Schema::hasColumn('login_page_deployment_jobs', 'lease_owner')) {
                $table->string('lease_owner', 128)->nullable()->after('status');
            }
            if (! Schema::hasColumn('login_page_deployment_jobs', 'lease_expires_at_utc')) {
                $table->timestamp('lease_expires_at_utc', 6)->nullable()->after('lease_owner');
            }
            if (! Schema::hasColumn('login_page_deployment_jobs', 'fencing_generation')) {
                $table->unsignedBigInteger('fencing_generation')->default(1)->after('lease_expires_at_utc');
            }
            if (! Schema::hasColumn('login_page_deployment_jobs', 'phase_checkpoint')) {
                $table->string('phase_checkpoint', 48)->nullable()->after('fencing_generation');
            }
            if (! Schema::hasColumn('login_page_deployment_jobs', 'attempt_count')) {
                $table->unsignedSmallInteger('attempt_count')->default(1)->after('phase_checkpoint');
            }
            $table->index(['status', 'lease_expires_at_utc'], 'lp_jobs_status_lease_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('login_page_deployment_jobs')) {
            return;
        }

        Schema::table('login_page_deployment_jobs', function (Blueprint $table): void {
            $table->dropIndex('lp_jobs_status_lease_idx');
            foreach (['attempt_count', 'phase_checkpoint', 'fencing_generation', 'lease_expires_at_utc', 'lease_owner'] as $col) {
                if (Schema::hasColumn('login_page_deployment_jobs', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
