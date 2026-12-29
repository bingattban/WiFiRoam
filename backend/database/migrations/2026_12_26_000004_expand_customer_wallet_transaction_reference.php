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
        Schema::table('customer_wallet_transactions', function (Blueprint $table): void {
            $table->string('reference_id', 128)->change();
        });
    }

    public function down(): void
    {
        // Never truncate a persisted funding reference during a schema rollback.
        if (DB::table('customer_wallet_transactions')->whereRaw('CHAR_LENGTH(reference_id) > 64')->exists()) {
            throw new RuntimeException('Cannot safely narrow wallet transaction references while longer references exist.');
        }

        Schema::table('customer_wallet_transactions', function (Blueprint $table): void {
            $table->string('reference_id', 64)->change();
        });
    }
};
