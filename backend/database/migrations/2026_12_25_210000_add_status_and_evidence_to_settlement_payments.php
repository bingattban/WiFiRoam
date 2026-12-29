<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settlement_payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('journal_entry_id')->nullable()->change();
            $table->string('payment_status', 24)->default('EXECUTED')->after('currency_code');
            $table->string('evidence_reference', 191)->nullable()->after('approval_notes');
            $table->dateTime('matched_at_utc', 6)->nullable()->after('evidence_reference');
            $table->foreignId('matched_by_user_id')->nullable()->after('matched_at_utc')->constrained('users')->restrictOnDelete();
            $table->dateTime('reversed_at_utc', 6)->nullable()->after('matched_by_user_id');
            $table->foreignId('reversed_by_user_id')->nullable()->after('reversed_at_utc')->constrained('users')->restrictOnDelete();
            $table->string('reversal_reason', 500)->nullable()->after('reversed_by_user_id');
            $table->foreignId('reversal_journal_entry_id')->nullable()->after('reversal_reason')->constrained('journal_entries')->restrictOnDelete();
            $table->string('failure_or_cancel_reason', 500)->nullable()->after('reversal_journal_entry_id');
            $table->index(['monthly_statement_id', 'payment_status'], 'idx_settlement_payments_stmt_status');
        });
    }

    public function down(): void
    {
        // MariaDB binds the monthly_statement_id FK to idx_settlement_payments_stmt_status if no standalone index exists.
        // Ensure a standalone FK backing index exists before dropping the composite index.
        if (! Schema::hasIndex('settlement_payments', 'settlement_payments_monthly_statement_id_foreign')) {
            Schema::table('settlement_payments', function (Blueprint $table): void {
                $table->index('monthly_statement_id', 'settlement_payments_monthly_statement_id_foreign');
            });
        }

        Schema::table('settlement_payments', function (Blueprint $table): void {
            $table->dropIndex('idx_settlement_payments_stmt_status');
            $table->dropConstrainedForeignId('reversal_journal_entry_id');
            $table->dropConstrainedForeignId('reversed_by_user_id');
            $table->dropConstrainedForeignId('matched_by_user_id');
            $table->dropColumn([
                'payment_status',
                'evidence_reference',
                'matched_at_utc',
                'reversed_at_utc',
                'reversal_reason',
                'failure_or_cancel_reason',
            ]);
        });
    }
};
