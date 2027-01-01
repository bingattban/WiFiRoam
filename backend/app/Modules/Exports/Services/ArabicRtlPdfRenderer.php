<?php

declare(strict_types=1);

namespace App\Modules\Exports\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Phase 22.5: Authoritative Arabic RTL PDF Renderer.
 *
 * Renders standards-compliant Arabic RTL HTML (dir="rtl", Noto Sans Arabic / DejaVu Sans embedded fonts,
 * Western digits 0-9, LTR isolation for identifiers/numbers, multi-page A4 @page pagination with repeated headers)
 * to binary PDF exclusively via headless Chromium (HarfBuzz/ICU shaping).
 *
 * Never emits lossy ASCII-stripped or truncated fallback PDFs; fails explicitly with
 * PDF_RENDERER_UNAVAILABLE or PDF_RENDERING_FAILED when real PDF rendering cannot succeed.
 */
final class ArabicRtlPdfRenderer
{
    public const LICENSED_FONT_PROVENANCE = [
        'Noto Sans Arabic' => 'SIL Open Font License 1.1 (Debian package: fonts-noto-core)',
        'Noto Naskh Arabic' => 'SIL Open Font License 1.1 (Debian package: fonts-noto-core)',
        'Noto Kufi Arabic' => 'SIL Open Font License 1.1 (Debian package: fonts-noto-core)',
        'DejaVu Sans' => 'Bitstream Vera / Arev License (Debian package: fonts-dejavu-core)',
    ];

    /**
     * Render a structured Arabic RTL report into print-ready multi-page HTML.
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
            $metaHtml .= '<span class="meta-chip"><strong>'.$e($k).':</strong> <span class="bidi-isolate">'.$e($v).'</span></span>';
        }

        $headerCells = '';
        foreach ($headers as $h) {
            $headerCells .= '<th>'.$e($h).'</th>';
        }

        $bodyRows = '';
        foreach ($rows as $row) {
            $bodyRows .= '<tr>';
            foreach ($row as $cell) {
                if ($cell === null || $cell === '') {
                    $bodyRows .= '<td>—</td>';
                } elseif (is_int($cell) || is_float($cell) || preg_match('/^-?\d+(?:\.\d+)?$/', (string) $cell) === 1) {
                    $bodyRows .= '<td class="num-cell"><span dir="ltr" class="bidi-isolate">'.$e((string) $cell).'</span></td>';
                } else {
                    $bodyRows .= '<td>'.$e((string) $cell).'</td>';
                }
            }
            $bodyRows .= '</tr>';
        }

        $totalsHtml = '';
        if ($summaryTotals !== []) {
            $totalsHtml .= '<section class="totals"><h2>ملخص الإجماليات المعتمدة / Authoritative Totals</h2><div class="totals-grid">';
            foreach ($summaryTotals as $k => $v) {
                $totalsHtml .= '<div class="total-card"><div class="total-label">'.$e((string) $k).'</div><div class="total-value"><span dir="ltr" class="bidi-isolate">'.$e((string) $v).'</span></div></div>';
            }
            $totalsHtml .= '</div></section>';
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="referrer" content="no-referrer">
<title>{$e($titleAr)} — Wi-Fi Roam</title>
<style>
  @page {
    size: A4 landscape;
    margin: 14mm 12mm 16mm 12mm;
  }
  * { box-sizing: border-box; }
  body {
    font-family: 'Noto Sans Arabic', 'Noto Naskh Arabic', 'Noto Kufi Arabic', 'DejaVu Sans', sans-serif;
    color: #0f172a;
    background: #ffffff;
    font-size: 11px;
    line-height: 1.5;
    margin: 0;
  }
  .bidi-isolate {
    unicode-bidi: isolate;
  }
  .header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-bottom: 2px solid #1e3a5f;
    padding-bottom: 10px;
    margin-bottom: 14px;
    break-after: avoid;
    page-break-after: avoid;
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
  thead {
    display: table-header-group;
  }
  tr {
    break-inside: avoid;
    page-break-inside: avoid;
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
    vertical-align: top;
  }
  td.num-cell {
    text-align: left;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }
  tr:nth-child(even) td { background: #f8fafc; }
  .totals {
    break-inside: avoid;
    page-break-inside: avoid;
    margin-top: 10px;
  }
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
    <div class="subtitle"><span dir="ltr" class="bidi-isolate">Authoritative Export · UTC</span></div>
  </header>
  <div class="meta">{$metaHtml}</div>
  <table>
    <thead><tr>{$headerCells}</tr></thead>
    <tbody>{$bodyRows}</tbody>
  </table>
  {$totalsHtml}
  <footer class="footer">
    <span>Wi-Fi Roam | تجوال واي فاي — صادر من البيانات المعتمدة والدفتر المالي</span>
    <span dir="ltr" class="bidi-isolate">Western Digits (0-9) · RTL</span>
  </footer>
</body>
</html>
HTML;
    }

    /**
     * Convert Arabic RTL HTML document to a real binary PDF (%PDF-1.4+) with embedded fonts via Chromium.
     *
     * Fails explicitly (never returns lossy ASCII-stripped fallback PDFs) if Chromium is unavailable or fails.
     *
     * @throws RuntimeException
     */
    public function htmlToPdf(string $html, string $fallbackTitle = 'Wi-Fi Roam Export'): string
    {
        $enabled = function_exists('config')
            ? (bool) config('wifi_roam.exports.use_chromium_pdf', true)
            : true;

        if (! $enabled) {
            throw new RuntimeException(
                'PDF_RENDERER_UNAVAILABLE: Headless Chromium PDF rendering is disabled; lossy ASCII fallback PDFs are forbidden.'
            );
        }

        $chromium = $this->findChromiumBinary();
        if ($chromium === null) {
            throw new RuntimeException(
                'PDF_RENDERER_UNAVAILABLE: Headless Chromium binary not found. Install chromium + fonts-noto-core for faithful Arabic RTL PDF rendering.'
            );
        }

        // A browser is a shared, resource-intensive subprocess. A private,
        // stable filesystem lock also coordinates test workers and the app /
        // reports containers on the same storage volume. Reserve a 45-second
        // total budget so attempt 1 preserves up to 27s for large valid renders
        // while always keeping a strict share of remaining time for attempt 2.
        $deadline = hrtime(true) / 1_000_000_000 + 45.0;
        $lock = $this->acquireRenderLock($deadline);
        try {
            $maxAttempts = 2;
            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                $remaining = $deadline - hrtime(true) / 1_000_000_000;
                if ($remaining <= 0.0) {
                    break;
                }

                $attemptTimeout = $this->attemptTimeoutSeconds($remaining, $attempt, $maxAttempts);

                $rendered = $this->renderWithChromium($chromium, $html, $attemptTimeout, $attempt);
                if ($rendered !== null && str_starts_with($rendered, '%PDF-') && strlen($rendered) >= 512) {
                    return $rendered;
                }

                if ($rendered !== null) {
                    Log::warning('PDF rendering produced invalid output.', ['attempt' => $attempt]);
                }
            }
        } finally {
            fclose($lock);
        }

        throw new RuntimeException(
            "PDF_RENDERING_FAILED: Headless Chromium failed to render valid PDF output for '{$fallbackTitle}'."
        );
    }

    public function attemptTimeoutSeconds(float $remainingSeconds, int $attempt, int $maxAttempts = 2): float
    {
        if ($remainingSeconds <= 0.0) {
            return 0.0;
        }

        $attemptsLeft = max(1, $maxAttempts - $attempt + 1);
        if ($attemptsLeft <= 1) {
            return $remainingSeconds;
        }

        return min(30.0, $remainingSeconds * 0.6);
    }

    /** @return resource */
    private function acquireRenderLock(float $deadline)
    {
        $directory = storage_path('app/private');
        if ((! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) || is_link($directory)) {
            throw new RuntimeException('PDF_RENDERING_FAILED: Private rendering lock directory is unavailable.');
        }

        $path = $directory.'/.pdf-render.lock';
        if (is_link($path)) {
            throw new RuntimeException('PDF_RENDERING_FAILED: Unsafe rendering lock path.');
        }

        $previousMask = umask(0077);
        try {
            $lock = @fopen($path, 'c+be');
        } finally {
            umask($previousMask);
        }
        if ($lock === false) {
            throw new RuntimeException('PDF_RENDERING_FAILED: Unable to open the rendering lock.');
        }

        try {
            if (! @chmod($path, 0600)) {
                throw new RuntimeException('PDF_RENDERING_FAILED: Unable to protect the rendering lock.');
            }

            while (hrtime(true) / 1_000_000_000 < $deadline) {
                $wouldBlock = 0;
                if (flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                    return $lock;
                }
                if ($wouldBlock !== 1) {
                    break;
                }
                usleep(50_000);
            }
        } catch (\Throwable $exception) {
            fclose($lock);

            throw $exception;
        }

        fclose($lock);
        // Never unlink a lock inode: another worker may already be waiting on it.
        Log::warning('PDF rendering lock unavailable within the rendering budget.');

        throw new RuntimeException('PDF_RENDERING_FAILED: Rendering capacity is unavailable.');
    }

    public function findChromiumBinary(): ?string
    {
        $configured = function_exists('config')
            ? trim((string) config('wifi_roam.exports.chromium_binary', ''))
            : '';

        if ($configured !== '') {
            return (is_file($configured) && is_executable($configured)) ? $configured : null;
        }

        foreach (['/usr/bin/chromium', '/usr/bin/google-chrome', '/usr/bin/chromium-browser'] as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        return null;
    }

    private function renderWithChromium(string $binary, string $html, float $timeout, int $attempt): ?string
    {
        // A private directory protects both source and generated financial/voucher
        // exports, including temporary Chromium profile files, until cleanup.
        $directory = sys_get_temp_dir().'/wr_pdf_'.bin2hex(random_bytes(16));
        if (! mkdir($directory, 0700)) {
            Log::warning('PDF rendering could not create private workspace.', ['attempt' => $attempt]);

            return null;
        }

        $htmlPath = $directory.'/source.html';
        $pdfPath = $directory.'/output.pdf';

        try {
            if (file_put_contents($htmlPath, $html, LOCK_EX) === false || ! chmod($htmlPath, 0600)) {
                Log::warning('PDF rendering could not prepare private source.', ['attempt' => $attempt]);

                return null;
            }

            $process = new Process([
                $binary,
                '--headless=new',
                '--no-sandbox',
                '--disable-gpu',
                '--disable-dev-shm-usage',
                '--disable-crash-reporter',
                '--no-first-run',
                '--disable-background-networking',
                '--disable-extensions',
                '--disable-sync',
                '--disable-default-apps',
                '--user-data-dir='.$directory.'/profile',
                '--print-to-pdf='.$pdfPath,
                '--no-pdf-header-footer',
                'file://'.$htmlPath,
            ]);
            $process->setTimeout($timeout);
            $process->disableOutput();
            $process->run();

            if (! $process->isSuccessful()) {
                // Never log Chromium output, commands, HTML, titles, or voucher data.
                Log::warning('PDF rendering process exited unsuccessfully.', [
                    'attempt' => $attempt,
                    'exit_code' => $process->getExitCode(),
                ]);

                return null;
            }

            $pdf = is_file($pdfPath) ? file_get_contents($pdfPath) : false;
            if (! is_string($pdf) || $pdf === '') {
                Log::warning('PDF rendering produced no readable artifact.', ['attempt' => $attempt]);

                return null;
            }

            return $pdf;
        } catch (\Throwable $exception) {
            Log::warning('PDF rendering process failed.', [
                'attempt' => $attempt,
                'exception_type' => $exception::class,
            ]);

            return null;
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
