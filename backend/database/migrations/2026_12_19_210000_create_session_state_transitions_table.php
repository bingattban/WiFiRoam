<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('session_state_transitions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('roaming_session_id')->constrained('roaming_sessions')->restrictOnDelete();
            $table->string('from_state', 32)->nullable();
            $table->string('to_state', 32);
            $table->string('reservation_state', 32);
            $table->string('reason_code', 64);
            $table->json('evidence_json')->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('transitioned_at_utc', 6);
            $table->index(['roaming_session_id', 'transitioned_at_utc'], 'idx_session_transitions_session_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_state_transitions');
    }
};
