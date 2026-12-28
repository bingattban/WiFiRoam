<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('customer_account_modification_requests', 'evidence_reference')) {
            Schema::table('customer_account_modification_requests', function (Blueprint $table): void {
                $table->string('evidence_reference', 100)->nullable()->after('review_notes');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('customer_account_modification_requests', 'evidence_reference')) {
            Schema::table('customer_account_modification_requests', function (Blueprint $table): void {
                $table->dropColumn('evidence_reference');
            });
        }
    }
};
