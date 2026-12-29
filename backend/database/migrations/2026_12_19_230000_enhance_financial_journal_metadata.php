<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ledger_accounts', function (Blueprint $table): void {
            $table->enum('status', ['ACTIVE', 'INACTIVE'])->default('ACTIVE')->after('currency_code');
        });

        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->date('effective_date')->nullable()->after('accounting_period_id');
            $table->json('audit_metadata_json')->nullable()->after('description');
            $table->index(['effective_date', 'event_type']);
        });
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->dropIndex(['effective_date', 'event_type']);
            $table->dropColumn(['effective_date', 'audit_metadata_json']);
        });

        Schema::table('ledger_accounts', function (Blueprint $table): void {
            $table->dropColumn('status');
        });
    }
};
