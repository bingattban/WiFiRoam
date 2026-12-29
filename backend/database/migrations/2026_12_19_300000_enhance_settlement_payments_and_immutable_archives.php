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
        Schema::table('settlement_payments', function (Blueprint $table): void {
            $table->string('payment_source', 64)->default('BANK_TRANSFER')->after('monthly_statement_id');
            $table->foreignId('approved_by_user_id')->nullable()->after('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->text('approval_notes')->nullable()->after('approved_by_user_id');
            $table->string('execution_mode', 48)->default('RECORD_ONLY_NO_AUTO_TRANSFER')->after('approval_notes');

            $table->unique(['partner_id', 'payment_reference'], 'uq_settlement_partner_payment_ref');
        });

        Schema::table('statement_archives', function (Blueprint $table): void {
            $table->uuid('archive_uuid')->nullable()->unique()->after('id');
            $table->foreignId('partner_id')->nullable()->after('monthly_statement_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('accounting_period_id')->nullable()->after('partner_id')->constrained('accounting_periods')->restrictOnDelete();
            $table->string('period_code', 16)->nullable()->after('accounting_period_id');
            $table->string('audit_reference', 128)->nullable()->after('snapshot_sha256');
            $table->dateTime('reconciled_at_utc', 6)->nullable()->after('audit_reference');
            $table->dateTime('retention_until_utc', 6)->nullable()->after('archived_at_utc');

            $table->index(['partner_id', 'period_code'], 'idx_statement_archives_partner_period');
        });

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_statement_archives_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_statement_archives_no_delete');
            DB::unprepared(<<<'SQL'
CREATE TRIGGER trg_statement_archives_no_update
BEFORE UPDATE ON statement_archives
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'IMMUTABLE_ARCHIVE: statement_archives rows cannot be modified once archived.';
END
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER trg_statement_archives_no_delete
BEFORE DELETE ON statement_archives
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'IMMUTABLE_ARCHIVE: statement_archives rows cannot be deleted.';
END
SQL);
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_statement_archives_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_statement_archives_no_delete');
        }

        Schema::table('statement_archives', function (Blueprint $table): void {
            $table->dropForeign(['partner_id']);
            $table->dropForeign(['accounting_period_id']);
            $table->dropIndex('idx_statement_archives_partner_period');
            $table->dropUnique(['archive_uuid']);
            $table->dropColumn([
                'archive_uuid',
                'partner_id',
                'accounting_period_id',
                'period_code',
                'audit_reference',
                'reconciled_at_utc',
                'retention_until_utc',
            ]);
        });

        Schema::table('settlement_payments', function (Blueprint $table): void {
            $table->index('partner_id', 'settlement_payments_partner_id_rollback_idx');
            $table->dropUnique('uq_settlement_partner_payment_ref');
            $table->dropForeign(['approved_by_user_id']);
            $table->dropColumn([
                'payment_source',
                'approved_by_user_id',
                'approval_notes',
                'execution_mode',
            ]);
        });
    }
};
