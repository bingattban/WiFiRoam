<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Exports\Services\ArabicRtlPdfRenderer;
use App\Modules\Exports\Services\OoxmlSpreadsheetWriter;
use App\Modules\Operations\Services\ScopedQueryFilterService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

final class Phase22Part2ExportsAndVoucherPrintTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $email, string $roleSlug): User
    {
        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        if ($roleId === null) {
            $roleId = DB::table('roles')->insertGetId([
                'slug' => $roleSlug,
                'name_en' => ucfirst(str_replace('_', ' ', $roleSlug)),
                'name_ar' => $roleSlug,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }

        $user = User::factory()->create([
            'email' => $email,
            'status' => 'ACTIVE',
        ]);

        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }

    /**
     * @return array{partnerA: int, partnerB: int, userA: User, userB: User}
     */
    private function seedTwoPartnersWithStatements(): array
    {
        $userA = $this->createUserWithRole('exp_pa@wifiroam.test', 'partner_owner');
        $userB = $this->createUserWithRole('exp_pb@wifiroam.test', 'partner_owner');
        $partnerRoleId = DB::table('roles')->where('slug', 'partner_owner')->value('id');

        $partnerA = DB::table('partners')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'legal_name' => 'Alpha Telecom LLC',
            'display_name_ar' => 'شركة ألفا للاتصالات',
            'display_name_en' => 'Alpha Telecom',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $partnerB = DB::table('partners')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'legal_name' => 'Beta Networks LLC',
            'display_name_ar' => 'شركة بيتا للشبكات',
            'display_name_en' => 'Beta Networks',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('tenant_memberships')->insert([
            ['user_id' => $userA->id, 'partner_id' => $partnerA, 'role_id' => $partnerRoleId, 'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC')],
            ['user_id' => $userB->id, 'partner_id' => $partnerB, 'role_id' => $partnerRoleId, 'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC')],
        ]);

        $periodId = DB::table('accounting_periods')->insertGetId([
            'period_code' => '2026-12',
            'period_start_utc' => '2026-12-01 00:00:00.000000',
            'period_end_utc' => '2026-12-31 23:59:59.000000',
            'status' => 'OPEN',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('monthly_statements')->insert([
            [
                'statement_uuid' => (string) Str::uuid(),
                'partner_id' => $partnerA,
                'accounting_period_id' => $periodId,
                'lifecycle_status' => 'RECONCILED',
                'payment_status' => 'PARTIAL',
                'total_confirmed_bytes' => 5000000,
                'gross_entitlement_amount' => '1250.5000',
                'adjustments_amount' => '0.0000',
                'holds_amount' => '100.0000',
                'net_payable_amount' => '1150.5000',
                'paid_amount' => '500.0000',
                'currency_code' => 'YER',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ],
            [
                'statement_uuid' => (string) Str::uuid(),
                'partner_id' => $partnerB,
                'accounting_period_id' => $periodId,
                'lifecycle_status' => 'RECONCILED',
                'payment_status' => 'UNPAID',
                'total_confirmed_bytes' => 9000000,
                'gross_entitlement_amount' => '9999.7500',
                'adjustments_amount' => '0.0000',
                'holds_amount' => '0.0000',
                'net_payable_amount' => '9999.7500',
                'paid_amount' => '0.0000',
                'currency_code' => 'YER',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ],
        ]);

        return [
            'partnerA' => $partnerA,
            'partnerB' => $partnerB,
            'userA' => $userA,
            'userB' => $userB,
        ];
    }

    // Real Chromium shares the private renderer lock and should not compete with ParaTest workers.
    #[Group('serial')]
    public function test_pdf_and_xlsx_exports_render_arabic_rtl_and_exact_financial_totals(): void
    {
        $seed = $this->seedTwoPartnersWithStatements();
        Sanctum::actingAs($seed['userA']);

        // 1. Export Partner A statements to XLSX
        $xlsxRes = $this->postJson('/api/v1/exports/reports/statements', [
            'format' => 'xlsx',
        ]);
        $xlsxRes->assertStatus(201)
            ->assertJsonPath('data.format', 'XLSX')
            ->assertJsonPath('data.row_count', 1)
            ->assertJsonPath('data.totals.confirmed_net_payable_amount', '1150.5000');

        $downloadPath = (string) $xlsxRes->json('data.download_path');
        $dlXlsx = $this->get($downloadPath);
        $dlXlsx->assertStatus(200)
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $xlsxBinary = $dlXlsx->getContent();
        $this->assertIsString($xlsxBinary);
        $this->assertSame((string) $xlsxRes->json('data.content_sha256'), hash('sha256', $xlsxBinary));

        // Inspect real OOXML structure, RTL flag, Arabic headers, exact amount & zero Partner B leakage
        $tmp = tempnam(sys_get_temp_dir(), 'test_xlsx_');
        $this->assertIsString($tmp);
        file_put_contents($tmp, $xlsxBinary);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmp) === true);
        $sheetXml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);

        $this->assertStringContainsString('rightToLeft="1"', $sheetXml);
        $this->assertStringContainsString('الصافي المستحق / Net Payable', $sheetXml);
        $this->assertStringContainsString('1150.5000', $sheetXml);
        $this->assertStringContainsString('Alpha Telecom', $sheetXml);
        $this->assertStringNotContainsString('Beta Networks', $sheetXml);
        $this->assertStringNotContainsString('9999.7500', $sheetXml);

        // 2. Export Partner A statements to PDF
        $pdfRes = $this->postJson('/api/v1/exports/reports/statements', [
            'format' => 'pdf',
        ]);
        $this->assertSame(201, $pdfRes->getStatusCode(), 'PDF export failed: '.(string) $pdfRes->json('error.code').' '.(string) $pdfRes->json('error.message'));
        $pdfRes
            ->assertJsonPath('data.format', 'PDF')
            ->assertJsonPath('data.row_count', 1);

        $dlPdf = $this->get((string) $pdfRes->json('data.download_path'));
        $dlPdf->assertStatus(200)
            ->assertHeader('Content-Type', 'application/pdf');
        $pdfBinary = (string) $dlPdf->getContent();
        $this->assertStringStartsWith('%PDF-', $pdfBinary);
    }

    public function test_complete_statement_export_is_stable_beyond_one_page_and_never_combines_currencies(): void
    {
        $seed = $this->seedTwoPartnersWithStatements();
        Sanctum::actingAs($seed['userA']);
        $period = Carbon::parse('2000-01-01', 'UTC');
        $statementIds = [];
        for ($i = 0; $i < 100; $i++) {
            $periodId = DB::table('accounting_periods')->insertGetId([
                'period_code' => $period->format('Y-m'),
                'period_start_utc' => $period->copy()->startOfMonth(),
                'period_end_utc' => $period->copy()->endOfMonth(),
                'status' => 'OPEN',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $statementIds[] = DB::table('monthly_statements')->insertGetId([
                'statement_uuid' => (string) Str::uuid(),
                'partner_id' => $seed['partnerA'],
                'accounting_period_id' => $periodId,
                'lifecycle_status' => 'RECONCILED',
                'payment_status' => 'UNPAID',
                'gross_entitlement_amount' => '1.2345',
                'net_payable_amount' => '1.2345',
                'currency_code' => 'YER',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $period->addMonth();
        }

        $this->getJson('/api/v1/reports/statements?sort_by=net_payable_amount&sort_dir=asc&per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data.rows.0.id', $statementIds[1])
            ->assertJsonPath('data.pagination.total', 101)
            ->assertJsonPath('data.totals.confirmed_net_payable_amount', '1273.9500');
        $this->postJson('/api/v1/exports/reports/statements', [
            'format' => 'csv',
            'page' => 2,
            'per_page' => 1,
        ])->assertCreated()
            ->assertJsonPath('data.row_count', 101)
            ->assertJsonPath('data.totals.confirmed_net_payable_amount', '1273.9500');

        DB::table('monthly_statements')->where('id', $statementIds[0])->update(['currency_code' => 'SAR']);
        $this->getJson('/api/v1/reports/statements')->assertUnprocessable();
        $this->postJson('/api/v1/exports/reports/statements', ['format' => 'csv'])->assertUnprocessable();
        $this->getJson('/api/v1/reports/statements?currency_code=SAR')->assertOk()
            ->assertJsonPath('data.currency_code', 'SAR')
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.totals.confirmed_net_payable_amount', '1.2345');
        $this->postJson('/api/v1/exports/reports/statements', [
            'format' => 'csv',
            'currency_code' => 'YER',
        ])->assertCreated()
            ->assertJsonPath('data.row_count', 100)
            ->assertJsonPath('data.currency_code', 'YER')
            ->assertJsonPath('data.totals.confirmed_net_payable_amount', '1272.7155');
    }

    public function test_complete_export_row_limit_rejects_excess_instead_of_truncating(): void
    {
        // Generate a bounded dataset in the real MariaDB engine without inserting
        // thousands of unrelated financial fixtures.
        $digits = '(SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
        $numbers = DB::query()->fromRaw($digits.' AS a')
            ->crossJoin(DB::raw($digits.' AS b'))
            ->crossJoin(DB::raw($digits.' AS c'))
            ->crossJoin(DB::raw($digits.' AS d'))
            ->crossJoin(DB::raw($digits.' AS e'))
            ->selectRaw('a.n + 10*b.n + 100*c.n + 1000*d.n + 10000*e.n AS id');
        $query = DB::query()->fromSub($numbers, 'numbers');
        $filter = app(ScopedQueryFilterService::class);
        $atLimit = $filter->paginate((clone $query)->where('id', '<', 10000), 'id', 'asc', 1, 100, completeExport: true);
        $this->assertCount(10000, $atLimit['items']);
        $this->assertSame(10000, $atLimit['pagination']['total']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('EXPORT_ROW_LIMIT_EXCEEDED');
        $filter->paginate((clone $query)->where('id', '<=', 10000), 'id', 'asc', 1, 100, completeExport: true);
    }

    #[Group('serial')]
    public function test_voucher_printing_all_three_credential_modes_qr_codes_audit_redaction_and_scope(): void
    {
        config(['wifi_roam.release_access.agent_sales_enabled' => true]); // Retained deferred agent print contract.
        // Real Chromium Arabic RTL PDF rendering required (no lossy ASCII fallback)
        config()->set('wifi_roam.exports.use_chromium_pdf', true);

        $opsAdmin = $this->createUserWithRole('ops_print@wifiroam.test', 'network_ops');
        $partnerUser = $this->createUserWithRole('partner_print@wifiroam.test', 'partner_owner');
        $agentUser1 = $this->createUserWithRole('ag1_print@wifiroam.test', 'sales_agent');
        $agentUser2 = $this->createUserWithRole('ag2_print@wifiroam.test', 'sales_agent');

        $agent1Id = DB::table('agents')->insertGetId([
            'agent_code' => 'AG-PRT-1',
            'user_id' => $agentUser1->id,
            'display_name' => 'Printer Agent 1',
            'status' => 'ACTIVE',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        DB::table('agents')->insertGetId([
            'agent_code' => 'AG-PRT-2',
            'user_id' => $agentUser2->id,
            'display_name' => 'Printer Agent 2',
            'status' => 'ACTIVE',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        /** @var VoucherGeneratorService $generator */
        $generator = app(VoucherGeneratorService::class);
        $pkgId = DB::table('packages')->insertGetId([
            'code' => 'PKG-PRINT-22',
            'name_ar' => 'باقة 5 جيجا',
            'name_en' => '5GB Roaming Pack',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $batchByMode = [];
        $vouchersByMode = [];
        foreach (['CODE_ONLY' => 1, 'EQUAL_CREDENTIALS' => 2, 'DISTINCT_CREDENTIALS' => 3] as $mode => $ver) {
            $pvId = DB::table('package_versions')->insertGetId([
                'package_id' => $pkgId,
                'version_number' => $ver,
                'data_limit_bytes' => 5000000000,
                'time_limit_seconds' => 86400,
                'validity_duration_seconds' => 604800,
                'credential_mode' => $mode,
                'list_price' => '1500.0000',
                'currency_code' => 'YER',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $generated = $generator->generateBatch($pvId, 2, 'COMMERCIAL_PREPAID', null, $opsAdmin->id);
            $batchByMode[$mode] = $generated['batch_id'];
            $vouchersByMode[$mode] = $generated['vouchers'];
        }

        // 1. Ops Admin prints all 3 credential modes with QR SVGs and PDF output
        Sanctum::actingAs($opsAdmin);

        // CODE_ONLY
        $codeOnly = $this->postJson('/api/v1/vouchers/print', [
            'batch_id' => $batchByMode['CODE_ONLY'],
            'template' => 'STANDARD_GRID_A4',
        ]);
        $codeOnly->assertStatus(200)
            ->assertJsonPath('data.credential_mode', 'CODE_ONLY')
            ->assertJsonPath('data.voucher_count', 2)
            ->assertJsonPath('data.cards.0.password_display', null);
        $codeOnly->assertJsonPath('data.qr_payload_format', 'OFFLINE_NON_URL_V1')
            ->assertJsonPath('data.contains_url_credentials', false)
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $codeOnly->headers->get('Cache-Control'));
        $this->assertStringContainsString('<meta name="referrer" content="no-referrer">', (string) $codeOnly->json('data.html'));
        $this->assertStringContainsString('<svg', (string) $codeOnly->json('data.cards.0.qr_svg'));
        $codeOnlyQr = (string) $codeOnly->json('data.cards.0.qr_payload');
        $this->assertSame('WIFIROAM:V1;M=CODE;U='.$codeOnly->json('data.cards.0.username_display'), $codeOnlyQr);
        $this->assertStringNotContainsString('http://', $codeOnlyQr);
        $this->assertStringNotContainsString('https://', $codeOnlyQr);
        $this->assertStringNotContainsString('?username=', $codeOnlyQr);
        $this->assertStringNotContainsString('&password=', $codeOnlyQr);
        $this->assertStringNotContainsString('hotspot.wifiroam.local', $codeOnlyQr);
        $this->assertStringStartsWith('%PDF-', (string) base64_decode((string) $codeOnly->json('data.pdf_base64'), true));

        // EQUAL_CREDENTIALS
        $equal = $this->postJson('/api/v1/vouchers/print', [
            'batch_id' => $batchByMode['EQUAL_CREDENTIALS'],
            'template' => 'THERMAL_80MM',
        ]);
        $equal->assertStatus(200)
            ->assertJsonPath('data.credential_mode', 'EQUAL_CREDENTIALS');
        $this->assertSame(
            $equal->json('data.cards.0.username_display'),
            $equal->json('data.cards.0.password_display'),
        );
        $equalQr = (string) $equal->json('data.cards.0.qr_payload');
        $this->assertSame('WIFIROAM:V1;M=EQUAL;U='.$equal->json('data.cards.0.username_display'), $equalQr);
        $this->assertStringNotContainsString('http://', $equalQr);
        $this->assertStringNotContainsString('https://', $equalQr);
        $this->assertStringNotContainsString('&password=', $equalQr);

        // DISTINCT_CREDENTIALS
        $distinct = $this->postJson('/api/v1/vouchers/print', [
            'batch_id' => $batchByMode['DISTINCT_CREDENTIALS'],
            'template' => 'COMPACT_CARD',
        ]);
        $distinct->assertStatus(200)
            ->assertJsonPath('data.credential_mode', 'DISTINCT_CREDENTIALS');
        $distinctUser = (string) $distinct->json('data.cards.0.username_display');
        $distinctPass = (string) $distinct->json('data.cards.0.password_display');
        $this->assertNotEmpty($distinctPass);
        $this->assertNotSame($distinctUser, $distinctPass);
        $distinctQr = (string) $distinct->json('data.cards.0.qr_payload');
        $this->assertSame('WIFIROAM:V1;M=DISTINCT;U='.$distinctUser.';P='.$distinctPass, $distinctQr);
        $this->assertStringNotContainsString('http://', $distinctQr);
        $this->assertStringNotContainsString('https://', $distinctQr);
        $this->assertStringNotContainsString('?username=', $distinctQr);

        // Verify ZERO credential material in audit_logs!
        $auditRows = DB::table('audit_logs')->where('action', 'vouchers.print_batch')->get();
        $this->assertCount(3, $auditRows);
        foreach ($auditRows as $log) {
            $meta = (string) ($log->metadata_redacted_json ?? '');
            $this->assertStringNotContainsString($distinctUser, $meta);
            $this->assertStringNotContainsString($distinctPass, $meta);
        }

        // 2. Partner Admin cannot print vouchers (403)
        Sanctum::actingAs($partnerUser);
        $this->postJson('/api/v1/vouchers/print', [
            'batch_id' => $batchByMode['DISTINCT_CREDENTIALS'],
        ])->assertStatus(403);

        // 3. Allocate 1 voucher to Agent 1 -> Agent 1 can print ONLY that 1 allocated voucher; Agent 2 denied!
        DB::table('agent_voucher_inventory')->insert([
            'voucher_id' => $vouchersByMode['DISTINCT_CREDENTIALS'][0]['id'],
            'agent_id' => $agent1Id,
            'batch_id' => $batchByMode['DISTINCT_CREDENTIALS'],
            'allocation_reference' => 'ALLOC-PRT-01',
            'status' => 'ALLOCATED',
            'allocated_at_utc' => now('UTC')->format('Y-m-d H:i:s.u'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        Sanctum::actingAs($agentUser1);
        $this->postJson('/api/v1/vouchers/print', [
            'batch_id' => $batchByMode['DISTINCT_CREDENTIALS'],
        ])->assertStatus(200)
            ->assertJsonPath('data.voucher_count', 1);

        Sanctum::actingAs($agentUser2);
        $this->postJson('/api/v1/vouchers/print', [
            'batch_id' => $batchByMode['DISTINCT_CREDENTIALS'],
        ])->assertStatus(403);
    }

    public function test_scoped_partner_export_denies_manipulated_filters_cross_partner_download_and_expired_links(): void
    {
        $seed = $this->seedTwoPartnersWithStatements();

        // 1. Partner A tries to export Partner B's statements via manipulated partner_id -> 403
        Sanctum::actingAs($seed['userA']);
        $this->postJson('/api/v1/exports/reports/statements', [
            'format' => 'xlsx',
            'partner_id' => $seed['partnerB'],
        ])->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_SCOPE');

        // 2. Partner A creates own export
        $created = $this->postJson('/api/v1/exports/reports/statements', [
            'format' => 'xlsx',
        ])->assertStatus(201);

        $jobUuid = (string) $created->json('data.job_uuid');
        $downloadPath = (string) $created->json('data.download_path');

        // 3. Partner B attempts to download Partner A's export EVEN WITH Partner A's valid token -> 403!
        Sanctum::actingAs($seed['userB']);
        $this->get($downloadPath)
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_CROSS_TENANT');

        // 4. Partner A with wrong token -> 403
        Sanctum::actingAs($seed['userA']);
        $this->get("/api/v1/exports/jobs/{$jobUuid}/download?token=invalid-token")
            ->assertStatus(403);

        $this->get($downloadPath)->assertOk();

        // A valid token and matching tenant still cannot retrieve tampered bytes.
        $path = (string) DB::table('export_jobs')->where('job_uuid', $jobUuid)->value('storage_path');
        $original = Storage::disk('local')->get($path);
        $this->assertIsString($original);
        try {
            Storage::disk('local')->put($path, 'tampered');
            $this->get($downloadPath)->assertStatus(500)->assertJsonPath('error.code', 'EXPORT_ERROR');
        } finally {
            Storage::disk('local')->put($path, $original);
        }
        $this->get($downloadPath)->assertOk();

        // A multi-partner export cannot be shared with a user holding only one of those partners.
        DB::table('tenant_memberships')->insert([
            'user_id' => $seed['userA']->id,
            'partner_id' => $seed['partnerB'],
            'role_id' => DB::table('roles')->where('slug', 'partner_owner')->value('id'),
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $multi = $this->postJson('/api/v1/exports/reports/statements', ['format' => 'xlsx'])
            ->assertCreated()->assertJsonPath('data.row_count', 2);
        $multiPath = (string) $multi->json('data.download_path');
        $multiUuid = (string) $multi->json('data.job_uuid');

        Sanctum::actingAs($seed['userB']);
        $this->get($multiPath)->assertForbidden();
        $this->getJson("/api/v1/exports/jobs/{$multiUuid}")->assertForbidden();

        Sanctum::actingAs($seed['userA']);
        $this->get($multiPath)->assertOk();
        DB::table('tenant_memberships')->where('user_id', $seed['userA']->id)
            ->where('partner_id', $seed['partnerB'])->update(['status' => 'SUSPENDED']);
        $this->get($multiPath)->assertForbidden();
        $this->getJson("/api/v1/exports/jobs/{$multiUuid}")->assertForbidden();

        // Global visibility alone must not grant access to financial reports or the legacy CSV route.
        $support = $this->createUserWithRole('export-support@wifiroam.test', 'support_agent');
        Sanctum::actingAs($support);
        $this->postJson('/api/v1/exports/statements')->assertForbidden();
        $this->get($downloadPath)->assertForbidden();
        $this->getJson("/api/v1/exports/jobs/{$jobUuid}")->assertForbidden();

        Sanctum::actingAs($seed['userA']);
        // 5. Expired download link -> 410 GONE
        DB::table('export_jobs')
            ->where('job_uuid', $jobUuid)
            ->update(['expires_at_utc' => Carbon::now('UTC')->subMinutes(5)->format('Y-m-d H:i:s.u')]);

        $this->get($downloadPath)
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'EXPORT_LINK_EXPIRED');
    }

    public function test_file004_agent_voucher_print_fails_closed_when_release_access_disabled(): void
    {
        config(['wifi_roam.release_access.agent_sales_enabled' => false]);

        $opsAdmin = $this->createUserWithRole('ops_f004@wifiroam.test', 'network_ops');
        $agentUser = $this->createUserWithRole('ag_f004@wifiroam.test', 'sales_agent');
        $agentId = DB::table('agents')->insertGetId([
            'agent_code' => 'AG-F004-1',
            'user_id' => $agentUser->id,
            'display_name' => 'Deferred Agent',
            'status' => 'ACTIVE',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $pkgId = DB::table('packages')->insertGetId([
            'code' => 'PKG-F004-01',
            'name_ar' => 'باقة اختبار QR',
            'name_en' => 'QR Security Pack',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $pvId = DB::table('package_versions')->insertGetId([
            'package_id' => $pkgId,
            'version_number' => 1,
            'data_limit_bytes' => 1000000000,
            'time_limit_seconds' => 3600,
            'validity_duration_seconds' => 86400,
            'credential_mode' => 'DISTINCT_CREDENTIALS',
            'list_price' => '500.0000',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        /** @var VoucherGeneratorService $generator */
        $generator = app(VoucherGeneratorService::class);
        $generated = $generator->generateBatch($pvId, 1, 'COMMERCIAL_PREPAID', null, $opsAdmin->id);

        DB::table('agent_voucher_inventory')->insert([
            'voucher_id' => $generated['vouchers'][0]['id'],
            'agent_id' => $agentId,
            'batch_id' => $generated['batch_id'],
            'allocation_reference' => 'ALLOC-F004',
            'status' => 'ALLOCATED',
            'allocated_at_utc' => now('UTC')->format('Y-m-d H:i:s.u'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        // Even with allocated inventory, agent printing is denied fail-closed when agent_sales_enabled=false
        Sanctum::actingAs($agentUser);
        $this->postJson('/api/v1/vouchers/print', [
            'batch_id' => $generated['batch_id'],
        ])->assertStatus(403);
    }

    public function test_file012_forced_pdf_renderer_failure_returns_503_and_never_fake_pdf(): void
    {
        $seed = $this->seedTwoPartnersWithStatements();
        Sanctum::actingAs($seed['userA']);

        // Force PDF renderer unavailable -> MUST return 503 PDF_RENDERER_UNAVAILABLE, NEVER a fake 201 PDF
        config()->set('wifi_roam.exports.use_chromium_pdf', false);
        $res = $this->postJson('/api/v1/exports/reports/statements', [
            'format' => 'pdf',
        ]);
        $res->assertStatus(503)
            ->assertJsonPath('error.code', 'PDF_RENDERER_UNAVAILABLE');
    }

    #[Group('serial')]
    public function test_pdf_render_retries_a_transient_process_exit_with_real_chromium(): void
    {
        $renderer = app(ArabicRtlPdfRenderer::class);
        $chromium = $renderer->findChromiumBinary();
        $this->assertNotNull($chromium);

        $directory = sys_get_temp_dir().'/wr_pdf_retry_test_'.bin2hex(random_bytes(16));
        $this->assertTrue(mkdir($directory, 0700));
        $wrapper = $directory.'/chromium-wrapper';

        try {
            // Only the startup failure is synthetic; the second invocation must
            // execute the real binary and produce a real Arabic RTL PDF.
            $probe = '$lock = fopen($argv[1], "r+b"); if ($lock === false) { exit(2); } $busy = 0; $acquired = flock($lock, LOCK_EX | LOCK_NB, $busy); fclose($lock); exit(! $acquired && $busy === 1 ? 0 : 3);';
            $script = "#!/bin/sh\nset -eu\n"
                .escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($probe).' '.escapeshellarg(storage_path('app/private/.pdf-render.lock'))."\n"
                ."printf 'attempt\\n' >> \"\$0.attempts\"\n"
                .'if [ "$(wc -l < "$0.attempts")" -eq 1 ]; then exit 75; fi'."\n"
                .'exec '.escapeshellarg($chromium).' "$@"'."\n";
            $this->assertNotFalse(file_put_contents($wrapper, $script));
            $this->assertTrue(chmod($wrapper, 0700));
            config()->set('wifi_roam.exports.chromium_binary', $wrapper);
            config()->set('wifi_roam.exports.use_chromium_pdf', true);

            $html = $renderer->renderReportHtml('تقرير تجريبي', 'Synthetic report', ['القيمة'], [['123.45']]);
            $pdf = $renderer->htmlToPdf($html);

            $this->assertStringStartsWith('%PDF-', $pdf);
            $this->assertGreaterThanOrEqual(512, strlen($pdf));
            $this->assertSame("attempt\nattempt\n", file_get_contents($wrapper.'.attempts'));
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_pdf_render_persistent_process_failure_never_returns_fake_pdf(): void
    {
        $renderer = app(ArabicRtlPdfRenderer::class);
        $directory = sys_get_temp_dir().'/wr_pdf_failure_test_'.bin2hex(random_bytes(16));
        $this->assertTrue(mkdir($directory, 0700));
        $wrapper = $directory.'/chromium-wrapper';

        try {
            $this->assertNotFalse(file_put_contents($wrapper, "#!/bin/sh\nprintf 'attempt\\n' >> \"\$0.attempts\"\nexit 75\n"));
            $this->assertTrue(chmod($wrapper, 0700));
            config()->set('wifi_roam.exports.chromium_binary', $wrapper);
            config()->set('wifi_roam.exports.use_chromium_pdf', true);

            try {
                $renderer->htmlToPdf('<html lang="ar" dir="rtl"><body>تقرير تجريبي</body></html>');
                $this->fail('Persistent Chromium failure must not return a PDF.');
            } catch (RuntimeException $exception) {
                $this->assertStringStartsWith('PDF_RENDERING_FAILED:', $exception->getMessage());
            }

            $this->assertSame("attempt\nattempt\n", file_get_contents($wrapper.'.attempts'));
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_pdf_render_attempt_timeout_preserves_retry_budget_even_near_deadline(): void
    {
        $renderer = app(ArabicRtlPdfRenderer::class);

        $firstFull = $renderer->attemptTimeoutSeconds(45.0, 1, 2);
        $this->assertGreaterThanOrEqual(25.0, $firstFull);
        $this->assertLessThan(45.0, $firstFull);
        $this->assertSame(18.0, $renderer->attemptTimeoutSeconds(18.0, 2, 2));

        $firstTight = $renderer->attemptTimeoutSeconds(4.0, 1, 2);
        $this->assertGreaterThan(0.0, $firstTight);
        $this->assertLessThan(4.0, $firstTight);
    }

    public function test_file012_spreadsheet_formula_injection_safeguards_in_xlsx_and_csv(): void
    {
        $writer = new OoxmlSpreadsheetWriter;
        $xlsx = $writer->buildXlsx(
            sheetTitle: 'تقرير الشركاء',
            headers: ['الشريك / Partner', 'الصافي / Net', 'العملة'],
            rows: [
                ['=CMD|" /C calc"!A0', '1250.5000', 'YER'],
                ['+1+1', '-45.2500', 'YER'],
                ['@SUM(A1:A2)', '100', 'YER'],
                ['شركة عدن للاتصالات', '999.0000', 'YER'],
                ['00123', '12345678901234.5678', 'YER'],
                [1234567890123456, '-12345678901234.5678', 'YER'],
            ],
            summaryTotals: ['الإجمالي' => '2204.2500'],
            rtl: true,
        );

        $tmp = tempnam(sys_get_temp_dir(), 'test_f012_xlsx_');
        $this->assertIsString($tmp);
        file_put_contents($tmp, $xlsx);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmp) === true);
        $sheetXml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);

        $decodedXml = html_entity_decode($sheetXml, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString('rightToLeft="1"', $sheetXml);
        $this->assertStringContainsString("'=CMD|", $decodedXml);
        $this->assertStringContainsString("'+1+1", $decodedXml);
        $this->assertStringContainsString("'@SUM(A1:A2)", $decodedXml);
        $this->assertStringContainsString('<v>-45.2500</v>', $sheetXml);
        $this->assertStringContainsString('r="B6" s="0" t="inlineStr"><is><t xml:space="preserve">12345678901234.5678</t>', $sheetXml);
        $this->assertStringContainsString('r="B7" s="0" t="inlineStr"><is><t xml:space="preserve">-12345678901234.5678</t>', $sheetXml);
        $this->assertStringContainsString('r="A6" s="0" t="inlineStr"><is><t xml:space="preserve">00123</t>', $sheetXml);
        $this->assertStringContainsString('r="A7" s="0" t="inlineStr"><is><t xml:space="preserve">1234567890123456</t>', $sheetXml);

        $this->assertStringContainsString('شركة عدن للاتصالات', $sheetXml);
    }
}
