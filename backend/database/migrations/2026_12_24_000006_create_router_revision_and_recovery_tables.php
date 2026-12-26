<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('router_configuration_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('router_id')->constrained('routers')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->char('sha256', 64);
            $table->json('desired_json');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['router_id', 'version']);
        });
        Schema::create('router_recovery_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('router_id')->constrained('routers')->restrictOnDelete();
            $table->uuid('request_id')->unique();
            $table->string('goal', 32);
            $table->string('status', 32)->default('AWAITING_EVIDENCE');
            $table->json('evidence_json')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['router_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('router_recovery_reviews');
        Schema::dropIfExists('router_configuration_revisions');
    }
};
