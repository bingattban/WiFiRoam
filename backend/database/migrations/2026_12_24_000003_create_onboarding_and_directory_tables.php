<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_legal_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('version', 64)->unique();
            $table->text('terms_ar');
            $table->text('terms_en');
            $table->text('privacy_ar');
            $table->text('privacy_en');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at')->nullable()->index();
            $table->string('approval_reference', 160)->nullable();
            $table->timestamps();
        });

        Schema::create('partner_applications', function (Blueprint $table): void {
            $table->id();
            $table->uuid('reference')->unique();
            $table->uuid('request_id')->unique();
            $table->char('receipt_hash', 64)->unique();
            $table->string('legal_name', 160);
            $table->string('network_name', 160);
            $table->string('coverage', 160);
            $table->string('contact_name', 160);
            $table->string('contact_email', 254);
            $table->string('contact_phone', 40)->nullable();
            $table->foreignId('terms_version_id')->constrained('public_legal_versions')->restrictOnDelete();
            $table->timestamp('consented_at');
            $table->timestamp('receipt_confirmed_at')->nullable();
            $table->timestamp('receipt_expires_at');
            $table->string('status', 32)->index();
            $table->text('review_reason')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('public_sales_locations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('network_id')->constrained('networks')->restrictOnDelete();
            $table->string('label_ar', 160);
            $table->string('label_en', 160);
            $table->string('address_ar', 255);
            $table->string('address_en', 255);
            $table->boolean('active')->default(false);
            $table->timestamps();
            $table->index(['network_id', 'active']);
        });

        Schema::create('partner_change_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('network_id')->nullable()->constrained('networks')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->uuid('request_id')->unique();
            $table->string('field', 40);
            $table->string('old_value', 160)->nullable();
            $table->string('proposed_value', 160);
            $table->text('reason');
            $table->string('status', 32)->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('review_reason')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['partner_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_change_requests');
        Schema::dropIfExists('public_sales_locations');
        Schema::dropIfExists('partner_applications');
        Schema::dropIfExists('public_legal_versions');
    }
};
