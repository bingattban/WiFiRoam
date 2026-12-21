<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('partner_registration_requests') && ! Schema::hasColumn('partner_registration_requests', 'internal_review_notes')) {
            Schema::table('partner_registration_requests', function (Blueprint $table): void {
                $table->text('internal_review_notes')->nullable()->after('rejection_reason');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('partner_registration_requests') && Schema::hasColumn('partner_registration_requests', 'internal_review_notes')) {
            Schema::table('partner_registration_requests', function (Blueprint $table): void {
                $table->dropColumn('internal_review_notes');
            });
        }
    }
};
