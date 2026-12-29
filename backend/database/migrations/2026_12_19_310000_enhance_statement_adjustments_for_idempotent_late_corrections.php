<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('statement_adjustments', function (Blueprint $table): void {
            $table->string('idempotency_key', 128)->nullable()->unique()->after('id');
            $table->foreignId('origin_accounting_period_id')->nullable()->after('origin_statement_id')->constrained('accounting_periods')->restrictOnDelete();
            $table->string('source_event_type', 64)->default('FINANCIAL_DISCREPANCY')->after('reason_code');
            $table->string('source_event_id', 128)->nullable()->after('source_event_type');
            $table->text('explanation_text')->nullable()->after('source_event_id');

            $table->index(['source_event_type', 'source_event_id'], 'idx_statement_adjustments_source_event');
        });
    }

    public function down(): void
    {
        Schema::table('statement_adjustments', function (Blueprint $table): void {
            $table->dropIndex('idx_statement_adjustments_source_event');
            $table->dropForeign(['origin_accounting_period_id']);
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn([
                'idempotency_key',
                'origin_accounting_period_id',
                'source_event_type',
                'source_event_id',
                'explanation_text',
            ]);
        });
    }
};
