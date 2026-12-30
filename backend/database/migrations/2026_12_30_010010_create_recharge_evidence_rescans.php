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
        Schema::create('customer_wallet_recharge_evidence_rescans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('evidence_id')->unique('cwre_rescan_evidence_unique')
                ->constrained('customer_wallet_recharge_evidences', 'id', 'cwre_rescan_evidence_fk')->restrictOnDelete();
            $table->char('sha256_checksum', 64);
            $table->string('scanner_engine', 64);
            $table->dateTime('scanned_at_utc', 6);
            $table->string('change_reference', 100);
        });
    }

    public function down(): void
    {
        if (DB::table('customer_wallet_recharge_evidence_rescans')->exists()) {
            throw new RuntimeException('Verified evidence rescan history exists; use a verified forward migration or recovery.');
        }

        Schema::dropIfExists('customer_wallet_recharge_evidence_rescans');
    }
};
