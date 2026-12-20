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
        // Widen export_type from restrictive enum to varchar(64) for PDF/XLSX/voucher print jobs
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE export_jobs MODIFY COLUMN export_type VARCHAR(64) NOT NULL');
        }

        Schema::table('export_jobs', function (Blueprint $table): void {
            $table->string('report_type', 48)->nullable()->after('export_type');
            $table->string('format', 16)->default('CSV')->after('report_type');
            $table->json('allowed_partner_ids_json')->nullable()->after('partner_id');
            $table->unsignedBigInteger('allowed_agent_id')->nullable()->after('allowed_partner_ids_json');
            $table->string('storage_path', 255)->nullable()->after('content_sha256');
            $table->string('mime_type', 120)->nullable()->after('storage_path');
            $table->string('file_name', 180)->nullable()->after('mime_type');
            $table->char('download_token_hash', 64)->nullable()->unique()->after('file_name');
            $table->dateTime('expires_at_utc', 6)->nullable()->after('completed_at_utc');
        });
    }

    public function down(): void
    {
        Schema::table('export_jobs', function (Blueprint $table): void {
            $table->dropUnique(['download_token_hash']);
            $table->dropColumn([
                'report_type',
                'format',
                'allowed_partner_ids_json',
                'allowed_agent_id',
                'storage_path',
                'mime_type',
                'file_name',
                'download_token_hash',
                'expires_at_utc',
            ]);
        });
    }
};
