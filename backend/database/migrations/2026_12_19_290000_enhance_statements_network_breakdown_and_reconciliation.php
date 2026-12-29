<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monthly_statements', function (Blueprint $table): void {
            $table->unsignedInteger('distinct_vouchers_count')->default(0)->after('total_confirmed_bytes');
            $table->unsignedInteger('known_registered_customers_count')->default(0)->after('distinct_vouchers_count');
            $table->unsignedInteger('guest_vouchers_count')->default(0)->after('known_registered_customers_count');
            $table->decimal('provisional_amount', 18, 4)->default(0)->after('gross_entitlement_amount');
            $table->dateTime('reconciled_at_utc', 6)->nullable()->after('reconciled_by_user_id');
            $table->char('reconciled_snapshot_hash', 64)->nullable()->after('reconciled_at_utc');
        });

        Schema::create('monthly_statement_network_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('monthly_statement_id')->constrained('monthly_statements')->restrictOnDelete();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('network_id')->constrained('networks')->restrictOnDelete();
            $table->unsignedBigInteger('accepted_bytes')->default(0);
            $table->unsignedInteger('distinct_vouchers_count')->default(0);
            $table->unsignedInteger('known_registered_customers_count')->default(0);
            $table->unsignedInteger('guest_vouchers_count')->default(0);
            $table->decimal('confirmed_entitlement_amount', 18, 4)->default(0);
            $table->decimal('provisional_amount', 18, 4)->default(0);
            $table->char('currency_code', 3)->default('YER');
            $table->timestamps();

            $table->unique(['monthly_statement_id', 'network_id'], 'uq_stmt_network_line');
            $table->index(['partner_id', 'network_id'], 'idx_stmt_network_partner');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_statement_network_lines');

        Schema::table('monthly_statements', function (Blueprint $table): void {
            $table->dropColumn([
                'distinct_vouchers_count',
                'known_registered_customers_count',
                'guest_vouchers_count',
                'provisional_amount',
                'reconciled_at_utc',
                'reconciled_snapshot_hash',
            ]);
        });
    }
};
