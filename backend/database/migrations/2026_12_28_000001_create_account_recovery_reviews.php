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
        Schema::create('account_recovery_reviews', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('claim_digest', 64);
            $table->string('identity_digest', 64);
            $table->string('status', 16);
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('evidence_reference', 100)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status', 'expires_at'], 'recovery_reviews_user_status_expiry');
        });
    }

    public function down(): void
    {
        if (DB::table('account_recovery_reviews')->exists()) {
            throw new RuntimeException('Recovery review history exists; use a reviewed rollback.');
        }

        Schema::dropIfExists('account_recovery_reviews');
    }
};
