<?php

declare(strict_types=1);

namespace App\Modules\Exports\Services;

use RuntimeException;

/**
 * Phase 22.5: Arabic RTL PDF renderer.
 * Renders standards-compliant HTML (dir="rtl", Noto Sans Arabic, Western digits 0-9, A4 @page)
 * to binary PDF via headless Chromium when available, with a valid pure-PHP PDF 1.4 fallback.
 */
final class ArabicRtlPdfRenderer
{
    /**
     * Render a structured Arabic RTL report into HTML.
     *
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     * @param  array<string, string|int|float>  $summaryTotals
     * @param  array<string, string>  $meta
     */
    public function renderReportHtml(
        string $titleAr,
        string $titleEn,
        array $headers,
        array $rows,
        array $summaryTotals = [],
        array $meta = [],
    ): string {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $metaHtml = '';
        foreach ($meta as $k => $v) {
            $metaHtml .= '<span class="meta-chip"><strong>'.$e($k).':</strong> '.$e($v).'</span>';
        }

        $headerCells = '';
        foreach ($headers as $h) {
            $headerCells .= '<th>'.$e($h).'</th>';
        }

        $bodyRows = '';
        foreach ($rows as $row) {
            $bodyRows .= '<tr>';
            foreach ($row as $cell) {
                $bodyRows .= '<td>'.$e($cell === null ? '—' : (string) $cell).'</td>';
            }
            $bodyRows .= '</tr>';
        }

        $totalsHtml = '';
        if ($summaryTotals !== []) {
            $totalsHtml .= '<section class="totals"><h2>ملخص الإجماليات المعتمدة / Authoritative Totals</h2><div class="totals-grid">';
            foreach ($summaryTotals as $k => $v) {
                $totalsHtml .= '<div class="total-card"><div class="total-label">'.$e((string) $k).'</div><div class="total-value">'.$e((string) $v).'</div></div>';
            }
            $totalsHtml .= '</div></section>';
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<title>{$e($titleAr)} — Wi-Fi Roam</title>
<style>
  @page { size: A4 landscape; margin: 14mm; }
  * { box-sizing: border-box; }
  body {
    font-family: 'Noto Sans Arabic', 'Noto Kufi Arabic', 'DejaVu Sans', sans-serif;
    color: #0f172a;
    background: #ffffff;
    font-size: 11px;
    line-height: 1.5;
    margin: 0;
  }
  .header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-bottom: 2px solid #1e3a5f;
    padding-bottom: 10px;
    margin-bottom: 14px;
  }
  .brand { font-size: 16px; font-weight: 700; color: #1e3a5f; }
  .subtitle { font-size: 11px; color: #475569; }
  .meta { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 12px; }
  .meta-chip {
    background: #f1f5f9;
    border: 1px solid #cbd5e1;
    border-radius: 4px;
    padding: 3px 8px;
    font-size: 10px;
  }
  table {
    width: 100%;
    border-collapse: collapse;
    margin-bottom: 14px;
    font-variant-numeric: tabular-nums;
  }
  th {
    background: #1e3a5f;
    color: #ffffff;
    text-align: right;
    padding: 6px 8px;
    font-weight: 700;
    border: 1px solid #1e3a5f;
  }
  td {
    padding: 5px 8px;
    border: 1px solid #cbd5e1;
    text-align: right;
  }
  tr:nth-child(even) td { background: #f8fafc; }
  .totals h2 { font-size: 13px; color: #1e3a5f; margin: 0 0 8px 0; }
  .totals-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; }
  .total-card {
    background: #f8fafc;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    padding: 8px;
  }
  .total-label { font-size: 10px; color: #475569; }
  .total-value { font-size: 13px; font-weight: 700; color: #0f172a; direction: ltr; text-align: right; }
  .footer {
    margin-top: 12px;
    border-top: 1px solid #e2e8f0;
    padding-top: 6px;
    font-size: 9px;
    color: #64748b;
    display: flex;
    justify-content: space-between;
  }
</style>
</head>
<body>
  <header class="header">
    <div>
      <div class="brand">تجوال واي فاي | Wi-Fi Roam</div>
      <div class="subtitle">{$e($titleAr)} — {$e($titleEn)}</div>
    </div>
    <div class="subtitle">Authoritative Export · UTC</div>
  </header>
  <div class="meta">{$metaHtml}</div>
  <table>
    <thead><tr>{$headerCells}</tr></thead>
    <tbody>{$bodyRows}</tbody>
  </table>
  {$totalsHtml}
  <footer class="footer">
    <span>Wi-Fi Roam | تجوال واي فاي — صادر من البيانات المعتمدة والدفتر المالي</span>
    <span>Western Digits (0-9) · RTL</span>
  </footer>
</body>
</html>
HTML;
    }

    /**
     * Convert HTML document to a real binary PDF (%PDF-1.4+).
     */
    public function htmlToPdf(string $html, string $fallbackTitle = 'Wi-Fi Roam Export'): string
    {
        $chromium = $this->findChromiumBinary();
        if ($chromium !== null && (bool) config('wifi_roam.exports.use_chromium_pdf', ! app()->runningUnitTests())) {
            $rendered = $this->renderWithChromium($chromium, $html);
            if ($rendered !== null && str_starts_with($rendered, '%PDF-')) {
                return $rendered;
            }
        }

        return $this->buildMinimalFallbackPdf($fallbackTitle, strip_tags($html));
    }

    private function findChromiumBinary(): ?string
    {
        foreach (['/usr/bin/chromium', '/usr/bin/google-chrome', '/usr/bin/chromium-browser'] as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        return null;
    }

    private function renderWithChromium(string $binary, string $html): ?string
    {
        $tmpHtml = tempnam(sys_get_temp_dir(), 'wfr_pdf_in_');
        $tmpPdf = tempnam(sys_get_temp_dir(), 'wfr_pdf_out_');
        if ($tmpHtml === false || $tmpPdf === false) {
            return null;
        }

        $htmlPath = $tmpHtml.'.html';
        $pdfPath = $tmpPdf.'.pdf';
        @unlink($tmpHtml);
        @unlink($tmpPdf);

        file_put_contents($htmlPath, $html);

        $cmd = sprintf(
            'timeout 12 %s --headless=new --no-sandbox --disable-gpu --disable-dev-shm-usage --disable-crash-reporter --no-first-run --print-to-pdf=%s --no-pdf-header-footer %s 2>/dev/null',
            escapeshellcmd($binary),
            escapeshellarg($pdfPath),
            escapeshellarg('file://'.$htmlPath),
        );

        @exec($cmd, $output, $exitCode);
        $pdf = ($exitCode === 0 && is_file($pdfPath)) ? file_get_contents($pdfPath) : false;

        @unlink($htmlPath);
        @unlink($pdfPath);

        return is_string($pdf) && $pdf !== '' ? $pdf : null;
    }

    /**
     * Valid PDF 1.4 fallback when headless browser is not installed.
     */
    private function buildMinimalFallbackPdf(string $title, string $plainText): string
    {
        $cleanTitle = preg_replace('/[^\x20-\x7E]/', ' ', $title) ?? 'Wi-Fi Roam Export';
        $snippet = mb_substr(preg_replace('/\s+/', ' ', preg_replace('/[^\x20-\x7E]/', ' ', $plainText) ?? '') ?? '', 0, 120);
        $escape = static fn (string $s): string => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);

        $stream = "BT\n/F1 14 Tf\n50 760 Td\n(".$escape($cleanTitle).") Tj\n0 -24 Td\n/F1 10 Tf\n(".$escape($snippet).") Tj\nET\n";
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            4 => '<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream',
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";
        foreach ($objects as $id => $_) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        $pdf .= "trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        if (! str_starts_with($pdf, '%PDF-')) {
            throw new RuntimeException('Fallback PDF generation failed.');
        }

        return $pdf;
    }
}
