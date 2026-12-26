<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('voucher_gift_transfers')) {
            return;
        }

        Schema::create('voucher_gift_transfers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('voucher_id')->unique();
            $table->unsignedBigInteger('purchase_id')->index();
            $table->unsignedBigInteger('from_user_id')->index();
            $table->unsignedBigInteger('to_user_id')->index();
            $table->string('voucher_status_at_gift', 32);
            $table->timestamp('activated_at_utc_at_gift', 6)->nullable();
            $table->timestamp('expires_at_utc_at_gift', 6)->nullable();
            $table->unsignedBigInteger('confirmed_bytes_consumed_at_gift')->default(0);
            $table->unsignedInteger('confirmed_seconds_consumed_at_gift')->default(0);
            $table->string('gift_note', 255)->nullable();
            $table->timestamp('gifted_at_utc', 6);
            $table->timestamp('created_at')->nullable();

            $table->foreign('voucher_id')->references('id')->on('vouchers')->cascadeOnDelete();
            $table->foreign('purchase_id')->references('id')->on('customer_card_purchases')->cascadeOnDelete();
            $table->foreign('from_user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('to_user_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_gift_transfers');
    }
};
