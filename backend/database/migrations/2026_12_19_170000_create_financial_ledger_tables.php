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
        Schema::create('accounting_periods', function (Blueprint $table): void {
            $table->id();
            $table->char('period_code', 7)->unique(); // YYYY-MM
            $table->string('timezone', 64)->default('Asia/Aden');
            $table->dateTime('period_start_utc', 6);
            $table->dateTime('period_end_utc', 6);
            $table->enum('status', ['OPEN', 'CLOSED'])->default('OPEN');
            $table->timestamps();
        });

        Schema::create('ledger_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 96)->unique();
            $table->string('name', 150);
            $table->enum('account_type', ['ASSET', 'LIABILITY', 'EQUITY', 'REVENUE', 'EXPENSE']);
            $table->enum('owner_type', ['PLATFORM', 'PARTNER', 'AGENT'])->default('PLATFORM');
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->char('currency_code', 3)->default('YER');
            $table->timestamps();

            $table->index(['owner_type', 'owner_id', 'currency_code']);
        });

        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('entry_uuid')->unique();
            $table->string('idempotency_key', 128)->unique();
            $table->string('event_type', 64);
            $table->string('reference_type', 64);
            $table->string('reference_id', 64);
            $table->foreignId('accounting_period_id')->constrained('accounting_periods')->restrictOnDelete();
            $table->char('currency_code', 3)->default('YER');
            $table->string('description', 255);
            $table->foreignId('reverses_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->dateTime('posted_at_utc', 6);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();

            $table->index(['accounting_period_id', 'event_type']);
            $table->index(['reference_type', 'reference_id']);
        });

        Schema::create('journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('ledger_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->decimal('debit_amount', 18, 4)->default(0);
            $table->decimal('credit_amount', 18, 4)->default(0);

            $table->index(['ledger_account_id', 'journal_entry_id']);
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(
                'ALTER TABLE journal_lines ADD CONSTRAINT chk_journal_line_single_side CHECK ((debit_amount > 0 AND credit_amount = 0) OR (credit_amount > 0 AND debit_amount = 0))'
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('ledger_accounts');
        Schema::dropIfExists('accounting_periods');
    }
};
