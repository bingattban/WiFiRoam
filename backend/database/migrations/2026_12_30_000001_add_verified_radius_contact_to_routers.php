<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('routers', function (Blueprint $table): void {
            $table->timestamp('last_radius_contact_utc')->nullable();
            $table->string('last_radius_contact_source', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('routers', function (Blueprint $table): void {
            $table->dropColumn(['last_radius_contact_utc', 'last_radius_contact_source']);
        });
    }
};
