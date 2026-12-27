<?php

declare(strict_types=1);

use App\Modules\Identity\Services\AccountPhoneIdentity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('phone_normalized', 16)->nullable()->index();
        });
        Schema::create('account_phone_claims', function (Blueprint $table): void {
            $table->string('phone', 16)->primary();
            // NULL is a reserved conflict, not an unclaimed phone.
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
        });

        DB::transaction(static function (): void {
            AccountPhoneIdentity::backfillLegacy();
        });
    }

    public function down(): void
    {
        // The old schema cannot preserve phone identities belonging to accounts
        // without a customer profile; refuse a lossy rollback.
        if (DB::table('users')->whereNotNull('phone_normalized')->exists()) {
            throw new RuntimeException('Cannot roll back reserved account phones without reviewed recovery.');
        }

        Schema::dropIfExists('account_phone_claims');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['phone_normalized']);
            $table->dropColumn('phone_normalized');
        });
    }
};
