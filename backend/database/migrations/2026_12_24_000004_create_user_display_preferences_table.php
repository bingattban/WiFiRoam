<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_display_preferences', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('locale', 2)->nullable();
            $table->unsignedTinyInteger('audit_rows_per_page')->default(25);
            $table->boolean('audit_show_partner')->default(true);
            $table->boolean('audit_show_target')->default(true);
            $table->timestamp('updated_at_utc');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_display_preferences');
    }
};
