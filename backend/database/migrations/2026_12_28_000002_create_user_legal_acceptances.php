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
        Schema::create('user_legal_acceptances', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('legal_version_id')->constrained('public_legal_versions')->restrictOnDelete();
            $table->timestamp('accepted_at');
            $table->primary(['user_id', 'legal_version_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('user_legal_acceptances')->exists()) {
            throw new RuntimeException('Cannot discard account consent history; use reviewed recovery.');
        }

        Schema::dropIfExists('user_legal_acceptances');
    }
};
