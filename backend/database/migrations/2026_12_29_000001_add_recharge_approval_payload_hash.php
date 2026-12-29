<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_wallet_recharge_requests', function (Blueprint $table): void {
            $table->char('approval_payload_hash', 64)->nullable()->unique('recharge_approval_payload_unique');
        });
    }

    public function down(): void
    {
        Schema::table('customer_wallet_recharge_requests', function (Blueprint $table): void {
            $table->dropUnique('recharge_approval_payload_unique');
            $table->dropColumn('approval_payload_hash');
        });
    }
};
