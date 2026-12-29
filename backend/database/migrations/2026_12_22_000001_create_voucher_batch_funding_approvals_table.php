<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voucher_batch_funding_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id')->unique()->constrained('voucher_batches')->restrictOnDelete();
            $table->string('external_reference', 128)->unique();
            $table->decimal('per_voucher_amount', 18, 4);
            $table->decimal('total_amount', 18, 4);
            $table->string('currency_code', 3);
            $table->foreignId('journal_entry_id')->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('approved_at_utc', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_batch_funding_approvals');
    }
};
