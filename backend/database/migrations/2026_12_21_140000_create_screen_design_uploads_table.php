<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('screen_design_uploads', function (Blueprint $table): void {
            $table->id();
            $table->uuid('upload_uuid')->unique();
            $table->string('screen_key', 64)->index();
            $table->string('file_name', 160);
            $table->string('file_type', 16); // html | css | json
            $table->char('content_sha256', 64);
            $table->unsignedInteger('size_bytes');
            $table->mediumText('content_body');
            $table->json('validation_report_json')->nullable();
            $table->string('status', 32)->default('DRAFT')->index(); // DRAFT | ACTIVE | ARCHIVED
            $table->foreignId('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('activated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('activated_at_utc')->nullable();
            $table->timestamps();
            $table->index(['screen_key', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('screen_design_uploads');
    }
};
