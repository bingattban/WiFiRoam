<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table): void {
            $table->boolean('customer_purchase_approved')
                ->default(false)
                ->after('status');
            $table->dateTime('customer_inventory_available_at_utc', 6)
                ->nullable()
                ->after('customer_purchase_approved');
            $table->foreignId('customer_purchase_approved_by_user_id')
                ->nullable()
                ->after('customer_inventory_available_at_utc')
                ->constrained('users', 'id', 'vouchers_customer_purchase_approved_by_fk')
                ->restrictOnDelete();
            $table->dateTime('customer_allocated_at_utc', 6)
                ->nullable()
                ->after('sold_at_utc');

            $table->index(
                [
                    'customer_purchase_approved',
                    'package_version_id',
                    'status',
                    'funding_type',
                    'customer_allocated_at_utc',
                    'customer_inventory_available_at_utc',
                    'id',
                ],
                'idx_vouchers_customer_fifo_alloc',
            );
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table): void {
            $table->dropForeign('vouchers_customer_purchase_approved_by_fk');
            $table->dropIndex('idx_vouchers_customer_fifo_alloc');
            $table->dropColumn([
                'customer_purchase_approved',
                'customer_inventory_available_at_utc',
                'customer_purchase_approved_by_user_id',
                'customer_allocated_at_utc',
            ]);
        });
    }
};
