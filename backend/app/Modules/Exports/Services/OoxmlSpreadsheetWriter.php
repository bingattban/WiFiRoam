<?php

declare(strict_types=1);

namespace App\Modules\Exports\Services;

use RuntimeException;
use ZipArchive;

/**
 * Phase 22.5: Standards-compliant OOXML (.xlsx) writer using native PHP ZipArchive.
 * Supports UTF-8 Arabic text, RTL worksheet direction (rightToLeft="1"),
 * Western digits (0-9), exact numeric financial formatting (0.0000),
 * and spreadsheet formula-injection neutralization (OWASP CSV/Excel Injection defense).
 */
final class OoxmlSpreadsheetWriter
{
    /**
     * Neutralize Excel/LibreOffice formula injection in text cells.
     * Any non-numeric string starting with '=', '+', '-', '@', TAB, or CR is prefixed with a single quote.
     */
    public function sanitizeSpreadsheetText(string $text): string
    {
        if ($text === '') {
            return '';
        }

        if (in_array($text[0], ['=', '+', '-', '@', "\t", "\r", "\n"], true)
            || preg_match('/\A[\s\t\r\n]*[=+\-@]/u', $text) === 1) {
            return "'".$text;
        }

        return $text;
    }

    /**
     * Build a complete .xlsx binary string.
     *
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     * @param  array<string, string|int|float>  $summaryTotals
     */
    public function buildXlsx(
        string $sheetTitle,
        array $headers,
        array $rows,
        array $summaryTotals = [],
        bool $rtl = true,
    ): string {
        $tmpFile = tempnam(sys_get_temp_dir(), 'wfr_xlsx_');
        if ($tmpFile === false) {
            throw new RuntimeException('Failed to create temporary file for XLSX generation.');
        }
        @chmod($tmpFile, 0600);

        $zip = new ZipArchive;
        if ($zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpFile);
            throw new RuntimeException('Failed to open ZipArchive for XLSX generation.');
        }

        $safeTitle = mb_substr(preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/', '-', $sheetTitle) ?? 'Report', 0, 31);
        if ($safeTitle === '') {
            $safeTitle = 'Report';
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypesXml());
        $zip->addFromString('_rels/.rels', $this->rootRelsXml());
        $zip->addFromString('xl/workbook.xml', $this->workbookXml($safeTitle));
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelsXml());
        $zip->addFromString('xl/styles.xml', $this->stylesXml());
        $zip->addFromString('xl/worksheets/sheet1.xml', $this->worksheetXml($headers, $rows, $summaryTotals, $rtl));
        $zip->close();

        $binary = file_get_contents($tmpFile);
        @unlink($tmpFile);

        if ($binary === false) {
            throw new RuntimeException('Failed to read generated XLSX binary.');
        }

        return $binary;
    }

    private function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>';
    }

    private function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function workbookXml(string $sheetTitle): string
    {
        $escaped = htmlspecialchars($sheetTitle, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.$escaped.'" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';
    }

    private function workbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    private function stylesXml(): string
    {
        // Style 0: default, Style 1: bold header fill, Style 2: decimal 4 places (0.0000), Style 3: integer (#,##0), Style 4: bold summary label
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="2">'
            .'<numFmt numFmtId="164" formatCode="#,##0.0000"/>'
            .'<numFmt numFmtId="165" formatCode="#,##0"/>'
            .'</numFmts>'
            .'<fonts count="2">'
            .'<font><sz val="11"/><name val="Noto Sans Arabic"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Noto Sans Arabic"/></font>'
            .'</fonts>'
            .'<fills count="3">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF1E3A5F"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="5">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'</cellXfs>'
            .'</styleSheet>';
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     * @param  array<string, string|int|float>  $summaryTotals
     */
    private function worksheetXml(array $headers, array $rows, array $summaryTotals, bool $rtl): string
    {
        $rtlAttr = $rtl ? ' rightToLeft="1"' : '';
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView tabSelected="1" workbookViewId="0"'.$rtlAttr.'/></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="20"/>'
            .'<sheetData>';

        $rowNum = 1;
        // Header row
        $xml .= '<row r="'.$rowNum.'">';
        foreach ($headers as $colIdx => $header) {
            $cellRef = $this->colLetter($colIdx).$rowNum;
            $xml .= $this->inlineStringCell($cellRef, $header, 1);
        }
        $xml .= '</row>';
        $rowNum++;

        // Data rows
        foreach ($rows as $row) {
            $xml .= '<row r="'.$rowNum.'">';
            foreach ($row as $colIdx => $value) {
                $cellRef = $this->colLetter($colIdx).$rowNum;
                $xml .= $this->typedCell($cellRef, $value);
            }
            $xml .= '</row>';
            $rowNum++;
        }

        // Summary Totals block
        if ($summaryTotals !== []) {
            $rowNum++; // blank separator row
            foreach ($summaryTotals as $label => $val) {
                $xml .= '<row r="'.$rowNum.'">';
                $xml .= $this->inlineStringCell('A'.$rowNum, (string) $label, 1);
                $xml .= $this->typedCell('B'.$rowNum, $val);
                $xml .= '</row>';
                $rowNum++;
            }
        }

        $xml .= '</sheetData></worksheet>';

        return $xml;
    }

    private function typedCell(string $ref, string|int|float|null $value): string
    {
        if ($value === null || $value === '') {
            return '<c r="'.$ref.'" t="inlineStr"><is><t></t></is></c>';
        }

        if (is_int($value)) {
            return $this->exactNumberCell($ref, (string) $value, 3);
        }

        if (is_float($value)) {
            return '<c r="'.$ref.'" s="2"><v>'.sprintf('%.4f', $value).'</v></c>';
        }

        // Excel has at most 15 significant digits. Never allow an exact
        // DECIMAL(18,4) value or a large integer to be rounded on opening.
        if (preg_match('/^-?\d+\.\d{4}$/', $value) === 1) {
            return $this->exactNumberCell($ref, $value, 2);
        }

        if (preg_match('/^-?\d+$/', $value) === 1) {
            return $this->exactNumberCell($ref, $value, 3);
        }

        return $this->inlineStringCell($ref, $value, 0);
    }

    /**
     * Only called with validated decimal/integer literals. Large values and
     * identifiers with leading zeros are literal text, never formulas.
     */
    private function exactNumberCell(string $ref, string $value, int $styleIndex): string
    {
        $unsigned = ltrim($value, '-');
        $digits = ltrim(str_replace('.', '', $unsigned), '0');
        if (strlen($digits) > 15 || preg_match('/^0\d+$/', $unsigned) === 1) {
            return '<c r="'.$ref.'" s="0" t="inlineStr"><is><t xml:space="preserve">'.$value.'</t></is></c>';
        }

        return '<c r="'.$ref.'" s="'.$styleIndex.'"><v>'.$value.'</v></c>';
    }

    private function inlineStringCell(string $ref, string $text, int $styleIndex): string
    {
        $safe = $this->sanitizeSpreadsheetText($text);
        $escaped = htmlspecialchars($safe, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<c r="'.$ref.'" s="'.$styleIndex.'" t="inlineStr"><is><t xml:space="preserve">'.$escaped.'</t></is></c>';
    }

    private function colLetter(int $index): string
    {
        $letter = '';
        $num = $index + 1;
        while ($num > 0) {
            $mod = ($num - 1) % 26;
            $letter = chr(65 + $mod).$letter;
            $num = intdiv($num - $mod, 26);
        }

        return $letter;
    }
}
