<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table): void {
            $table->string('agent_code', 48)->nullable()->unique()->after('id');
            $table->json('allowed_package_ids_json')->nullable()->after('currency_code');
            $table->json('commercial_config_json')->nullable()->after('allowed_package_ids_json');
            $table->string('suspended_reason', 255)->nullable()->after('commercial_config_json');
        });

        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->string('sale_reference', 64)->nullable()->unique()->after('idempotency_key');
            $table->string('payment_reference', 64)->nullable()->unique()->after('sale_reference');
            $table->string('payment_method', 32)->default('CASH')->after('payment_reference');
            $table->string('batch_sale_reference', 64)->nullable()->index()->after('payment_method');
        });

        Schema::create('agent_voucher_inventory', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('voucher_id')->unique()->constrained('vouchers')->restrictOnDelete();
            $table->foreignId('agent_id')->constrained('agents')->restrictOnDelete();
            $table->foreignId('batch_id')->constrained('voucher_batches')->restrictOnDelete();
            $table->string('allocation_reference', 64)->index();
            $table->enum('status', ['ALLOCATED', 'SOLD', 'RETURNED', 'CANCELLED'])->default('ALLOCATED');
            $table->foreignId('allocated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('allocated_at_utc', 6);
            $table->dateTime('sold_at_utc', 6)->nullable();
            $table->timestamps();

            $table->index(['agent_id', 'status'], 'idx_agent_inventory_agent_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_voucher_inventory');

        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->dropUnique(['sale_reference']);
            $table->dropUnique(['payment_reference']);
            $table->dropIndex(['batch_sale_reference']);
            $table->dropColumn(['sale_reference', 'payment_reference', 'payment_method', 'batch_sale_reference']);
        });

        Schema::table('agents', function (Blueprint $table): void {
            $table->dropUnique(['agent_code']);
            $table->dropColumn(['agent_code', 'allowed_package_ids_json', 'commercial_config_json', 'suspended_reason']);
        });
    }
};
