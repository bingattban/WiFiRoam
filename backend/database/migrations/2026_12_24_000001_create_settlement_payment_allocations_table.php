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
        // Do not backfill historic partner-level payments: allocation requires actual evidence.
        Schema::create('settlement_payment_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('settlement_payment_id')->constrained('settlement_payments')->restrictOnDelete();
            $table->foreignId('network_id')->constrained('networks')->restrictOnDelete();
            $table->decimal('amount', 18, 4);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['settlement_payment_id', 'network_id'], 'uq_settlement_payment_network');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE settlement_payment_allocations ADD CONSTRAINT chk_settlement_allocation_positive CHECK (amount > 0)');
        }
    }

    public function down(): void
    {
        // Dropping recorded allocations would destroy the attribution evidence.
        if (DB::table('settlement_payment_allocations')->exists()) {
            throw new RuntimeException('Settlement payment allocations exist; schema rollback requires approved evidence-preserving recovery.');
        }

        Schema::dropIfExists('settlement_payment_allocations');
    }
};
