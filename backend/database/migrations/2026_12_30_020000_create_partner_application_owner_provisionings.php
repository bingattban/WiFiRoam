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
        Schema::create('partner_application_owner_provisionings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')->unique()->constrained('partner_applications')->restrictOnDelete();
            $table->foreignId('owner_user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('provisioned_by')->constrained('users')->restrictOnDelete();
            $table->string('handoff_reference', 100);
            $table->timestamp('provisioned_at');
        });
    }

    public function down(): void
    {
        if (DB::table('partner_application_owner_provisionings')->exists()) {
            throw new RuntimeException('Refusing to discard approved owner provisioning history; use reviewed recovery.');
        }

        Schema::dropIfExists('partner_application_owner_provisionings');
    }
};
