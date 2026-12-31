<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Exports\Services\OoxmlSpreadsheetWriter;
use App\Modules\Exports\Services\ReportExportTabularMapper;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Independent precision, RTL, and formula-safety unit tests for Step 019:
 * Real OOXML (.xlsx) archive generation & tabular mapping.
 */
final class ReportExportPrecisionAndSafetyTest extends TestCase
{
    public function test_ooxml_xlsx_preserves_rtl_four_decimals_large_18_4_strings_and_formula_safety(): void
    {
        $writer = new OoxmlSpreadsheetWriter;

        $binary = $writer->buildXlsx(
            sheetTitle: 'كشف حساب الشريك',
            headers: ['الشبكة', 'المرجع', 'صافي المستحق', 'إجمالي ضخم 18,4'],
            rows: [
                ['=SUM(A1:A2)', '0012345', '1234.5678', '99999999999999.9999'],
                ["\n=CMD|' /C calc'!A0", '+HYPERLINK("http://evil")', '-10.2500', '0.0000'],
            ],
            summaryTotals: [
                'currency_code' => 'YER',
                'total_net_payable' => '1224.3178',
            ],
            rtl: true,
        );

        $tmp = tempnam(sys_get_temp_dir(), 'wfr_test_xlsx_');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, $binary);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmp) === true);
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);

        $this->assertIsString($sheetXml);
        $this->assertStringContainsString('rightToLeft="1"', $sheetXml);
        // Normal 4-decimal numeric literal stays numeric with style 2
        $this->assertStringContainsString('s="2"><v>1234.5678</v>', $sheetXml);
        $this->assertStringContainsString('s="2"><v>-10.2500</v>', $sheetXml);
        // >15 significant digits DECIMAL(18,4) stored as literal inlineStr (zero Excel float precision loss)
        $this->assertStringContainsString('t="inlineStr"><is><t xml:space="preserve">99999999999999.9999</t></is>', $sheetXml);
        // Leading-zero identifier preserved as literal inlineStr
        $this->assertStringContainsString('t="inlineStr"><is><t xml:space="preserve">0012345</t></is>', $sheetXml);
        // Formula injection payloads neutralized with leading apostrophe (including \n-prefixed)
        $this->assertStringContainsString('&apos;=SUM(A1:A2)', $sheetXml);
        $this->assertStringContainsString("&apos;\n=CMD|", $sheetXml);
        $this->assertStringContainsString('&apos;+HYPERLINK(', $sheetXml);
    }

    public function test_tabular_mapper_preserves_null_journal_id_for_zero_rounded_entitlements(): void
    {
        $mapper = new ReportExportTabularMapper;
        [$titleAr, $titleEn, $headers, $rows, $totals] = $mapper->map([
            'report_type' => 'entitlements',
            'currency_code' => 'YER',
            'rows' => [
                [
                    'id' => 501,
                    'partner_name' => 'شريك تجريبي',
                    'period_code' => '2026-12',
                    'billable_bytes' => 100,
                    'gross_amount' => '0.0000',
                    'currency_code' => 'YER',
                    'status' => 'CONFIRMED',
                    'journal_entry_id' => null,
                ],
                [
                    'id' => 502,
                    'partner_name' => 'شريك تجريبي',
                    'period_code' => '2026-12',
                    'billable_bytes' => 1000000000,
                    'gross_amount' => '100.0000',
                    'currency_code' => 'YER',
                    'status' => 'CONFIRMED',
                    'journal_entry_id' => 9001,
                ],
            ],
            'totals' => ['total_gross' => '100.0000'],
        ]);

        $this->assertSame('تقرير استحقاقات الشركاء', $titleAr);
        $this->assertSame('Partner Entitlements Report', $titleEn);
        $this->assertCount(8, $headers);
        $this->assertNull($rows[0][7]);
        $this->assertSame(9001, $rows[1][7]);
        $this->assertSame('YER', $totals['currency_code']);
        $this->assertSame('100.0000', $totals['total_gross']);
    }
}
