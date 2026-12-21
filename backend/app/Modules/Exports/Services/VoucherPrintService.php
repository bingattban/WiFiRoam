<?php

declare(strict_types=1);

namespace App\Modules\Exports\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Phase 22.6: Voucher printing templates and QR code generation.
 * Handles CODE_ONLY, EQUAL_CREDENTIALS, and DISTINCT_CREDENTIALS safely:
 * - Strict authorization: super_admin / network_ops for platform batches, or active sales_agent
 *   strictly for vouchers allocated in their own agent_voucher_inventory.
 * - Decrypts secret_verifier ONLY in memory during print rendering; NEVER logs plaintext codes/passwords.
 * - Audits every print event with batch metadata & SHA-256 hash only.
 */
final class VoucherPrintService
{
    /** @var list<string> */
    public const ALLOWED_TEMPLATES = [
        'STANDARD_GRID_A4',
        'A4_10_PER_PAGE',
        'A4_20_PER_PAGE',
        'THERMAL_80MM',
        'COMPACT_CARD',
    ];

    public function __construct(
        private readonly QrCodeSvgGenerator $qrGenerator,
        private readonly ArabicRtlPdfRenderer $pdfRenderer,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Render printable voucher cards (HTML + optional binary PDF) for an authorized batch.
     *
     * @return array{
     *     batch_id: int,
     *     batch_code: string,
     *     template: string,
     *     credential_mode: string,
     *     voucher_count: int,
     *     cards: list<array{
     *         voucher_uuid: string,
     *         serial_number: string,
     *         credential_mode: string,
     *         username_display: string,
     *         password_display: string|null,
     *         qr_payload: string,
     *         qr_svg: string
     *     }>,
     *     html: string,
     *     pdf_base64: string|null,
     *     content_sha256: string
     * }
     *
     * @throws AuthorizationException
     */
    public function renderBatchPrint(
        User $actor,
        int $batchId,
        string $template = 'STANDARD_GRID_A4',
        bool $includePdf = true,
        int $limit = 50,
    ): array {
        $normalizedTemplate = strtoupper(trim($template));
        if (! in_array($normalizedTemplate, self::ALLOWED_TEMPLATES, true)) {
            throw new InvalidArgumentException("Unsupported print template: {$template}");
        }

        $batch = DB::table('voucher_batches')
            ->join('package_versions', 'voucher_batches.package_version_id', '=', 'package_versions.id')
            ->join('packages', 'package_versions.package_id', '=', 'packages.id')
            ->where('voucher_batches.id', $batchId)
            ->select(
                'voucher_batches.id',
                'voucher_batches.batch_code',
                'package_versions.credential_mode',
                'package_versions.data_limit_bytes',
                'package_versions.time_limit_seconds',
                'package_versions.validity_duration_seconds',
                'package_versions.list_price',
                'package_versions.currency_code',
                'packages.name_ar as package_name_ar',
                'packages.name_en as package_name_en',
            )
            ->first();

        if ($batch === null) {
            throw new InvalidArgumentException('Voucher batch not found.');
        }

        $isAdminPrinter = $actor->hasAnyRole(['super_admin', 'network_ops']);
        $agentId = null;

        if (! $isAdminPrinter) {
            $agent = DB::table('agents')
                ->where('user_id', $actor->id)
                ->where('status', 'ACTIVE')
                ->first();

            if ($agent === null) {
                throw new AuthorizationException('Only authorized operations administrators or active agents may print vouchers.');
            }
            $agentId = (int) $agent->id;
        }

        $voucherQuery = DB::table('vouchers')
            ->where('vouchers.batch_id', $batchId)
            ->whereIn('vouchers.status', ['GENERATED', 'SOLD', 'ACTIVE'])
            ->orderBy('vouchers.id')
            ->limit(max(1, min(100, $limit)));

        if ($agentId !== null) {
            // Agent can ONLY print vouchers allocated to their own inventory
            $voucherQuery->join('agent_voucher_inventory', function ($join) use ($agentId): void {
                $join->on('agent_voucher_inventory.voucher_id', '=', 'vouchers.id')
                    ->where('agent_voucher_inventory.agent_id', '=', $agentId)
                    ->whereIn('agent_voucher_inventory.status', ['ALLOCATED', 'SOLD']);
            });
        }

        $vouchers = $voucherQuery->select(
            'vouchers.id',
            'vouchers.uuid',
            'vouchers.username_display',
            'vouchers.secret_verifier',
            'vouchers.credential_mode',
        )->get();

        if ($vouchers->isEmpty()) {
            throw new AuthorizationException('No authorized printable vouchers found in this batch for your scope.');
        }

        $portalBase = rtrim((string) config('wifi_roam.hotspot_login_url', 'https://hotspot.wifiroam.local/login'), '/');
        $cards = [];

        foreach ($vouchers as $v) {
            $mode = (string) $v->credential_mode;
            $username = (string) $v->username_display;
            $password = null;

            if ($mode === 'EQUAL_CREDENTIALS') {
                $password = $username;
            } elseif ($mode === 'DISTINCT_CREDENTIALS') {
                $password = Crypt::decryptString((string) $v->secret_verifier);
            }

            $qrPayload = match ($mode) {
                'CODE_ONLY' => "{$portalBase}?username=".rawurlencode($username),
                'EQUAL_CREDENTIALS' => "{$portalBase}?username=".rawurlencode($username).'&password='.rawurlencode($username),
                'DISTINCT_CREDENTIALS' => "{$portalBase}?username=".rawurlencode($username).'&password='.rawurlencode((string) $password),
                default => "{$portalBase}?username=".rawurlencode($username),
            };

            $cards[] = [
                'voucher_uuid' => (string) $v->uuid,
                'serial_number' => sprintf('WR-%06d', (int) $v->id),
                'credential_mode' => $mode,
                'username_display' => $username,
                'password_display' => $password,
                'qr_payload' => $qrPayload,
                'qr_svg' => $this->qrGenerator->generateSvg($qrPayload, moduleSize: 3, quietZone: 2),
            ];
        }

        $html = $this->renderCardsHtml($batch, $cards, $normalizedTemplate);
        $pdfBinary = $includePdf ? $this->pdfRenderer->htmlToPdf($html, "Vouchers {$batch->batch_code}") : null;
        $sha256 = hash('sha256', $pdfBinary ?? $html);

        // Audit strictly WITHOUT any voucher code or password material (Step 22.6)
        $this->audit->record(
            action: 'vouchers.print_batch',
            actorUserId: (int) $actor->id,
            partnerId: null,
            targetType: 'voucher_batch',
            targetId: (string) $batchId,
            reasonCode: $normalizedTemplate,
            metadata: [
                'batch_code' => (string) $batch->batch_code,
                'credential_mode' => (string) $batch->credential_mode,
                'voucher_count' => count($cards),
                'agent_scope_id' => $agentId,
                'content_sha256' => $sha256,
            ],
        );

        return [
            'batch_id' => (int) $batch->id,
            'batch_code' => (string) $batch->batch_code,
            'template' => $normalizedTemplate,
            'credential_mode' => (string) $batch->credential_mode,
            'voucher_count' => count($cards),
            'cards' => $cards,
            'html' => $html,
            'pdf_base64' => $pdfBinary !== null ? base64_encode($pdfBinary) : null,
            'content_sha256' => $sha256,
        ];
    }

    /**
     * @param  list<array{voucher_uuid: string, serial_number: string, credential_mode: string, username_display: string, password_display: string|null, qr_payload: string, qr_svg: string}>  $cards
     */
    private function renderCardsHtml(object $batch, array $cards, string $template): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $gridCols = match ($template) {
            'THERMAL_80MM' => '1fr',
            'A4_20_PER_PAGE' => 'repeat(4, 1fr)',
            'COMPACT_CARD' => 'repeat(3, 1fr)',
            'A4_10_PER_PAGE' => 'repeat(2, 1fr)',
            default => 'repeat(2, 1fr)',
        };
        $isDenseA4 = $template === 'A4_20_PER_PAGE';
        $isTenA4 = $template === 'A4_10_PER_PAGE';
        $qrSize = $isDenseA4 ? '54px' : ($isTenA4 ? '76px' : '88px');
        $cardPadding = $isDenseA4 ? '6px' : ($isTenA4 ? '9px' : '10px');
        $cardMinHeight = $isDenseA4 ? '48mm' : ($isTenA4 ? '49mm' : 'auto');

        $dataGb = $batch->data_limit_bytes !== null
            ? number_format(((float) $batch->data_limit_bytes) / 1000000000, 2, '.', '').' GB'
            : 'حسب الباقة';
        $priceLabel = (string) $batch->list_price.' '.(string) $batch->currency_code;
        $issued = Carbon::now('UTC')->format('Y-m-d H:i').' UTC';

        $cardsHtml = '';
        foreach ($cards as $card) {
            $credHtml = match ($card['credential_mode']) {
                'CODE_ONLY' => '<div class="cred-row"><span class="label">رمز الدخول / Code:</span> <span class="code">'.$e($card['username_display']).'</span></div>',
                'EQUAL_CREDENTIALS' => '<div class="cred-row"><span class="label">اسم المستخدم وكلمة المرور / User = Pass:</span> <span class="code">'.$e($card['username_display']).'</span></div>',
                'DISTINCT_CREDENTIALS' => '<div class="cred-row"><span class="label">اسم المستخدم / User:</span> <span class="code">'.$e($card['username_display']).'</span></div>'
                    .'<div class="cred-row"><span class="label">كلمة المرور / Pass:</span> <span class="code">'.$e((string) $card['password_display']).'</span></div>',
                default => '<div class="cred-row"><span class="code">'.$e($card['username_display']).'</span></div>',
            };

            $serial = $card['serial_number'];
            $cardsHtml .= '<article class="voucher-card">'
                .'<div class="card-info">'
                .'<div class="card-top"><span class="card-brand">تجوال واي فاي | Wi-Fi Roam</span>'
                .($serial !== '' ? '<span class="card-serial">SN: '.$e($serial).'</span>' : '')
                .'</div>'
                .'<div class="card-pkg">'.$e((string) $batch->package_name_ar).' — '.$e((string) $batch->package_name_en).'</div>'
                .'<div class="card-meta">'.$e($dataGb).' · '.$e($priceLabel).'</div>'
                .$credHtml
                .'<div class="card-foot">Batch: '.$e((string) $batch->batch_code).' · '.$e($issued).'</div>'
                .'</div>'
                .'<div class="card-qr">'.$card['qr_svg'].'</div>'
                .'</article>';
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<title>بطاقات القسائم — {$e((string) $batch->batch_code)}</title>
<style>
  @page { size: A4 portrait; margin: 10mm; }
  body { font-family: 'Noto Sans Arabic', 'DejaVu Sans', sans-serif; margin: 0; color: #0f172a; background: #fff; }
  .sheet { display: grid; grid-template-columns: {$gridCols}; gap: 10px; }
  .voucher-card {
    border: 1.5px dashed #1e3a5f;
    border-radius: 8px;
    padding: {$cardPadding};
    min-height: {$cardMinHeight};
    box-sizing: border-box;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    page-break-inside: avoid;
    break-inside: avoid;
  }
  .card-top { display: flex; justify-content: space-between; align-items: center; gap: 6px; flex-wrap: wrap; }
  .card-brand { font-weight: 700; font-size: 12px; color: #1e3a5f; }
  .card-serial { font-family: 'DejaVu Sans Mono', monospace; font-size: 9px; color: #334155; background: #e2e8f0; padding: 1px 5px; border-radius: 3px; direction: ltr; }
  .card-pkg { font-size: 11px; color: #334155; margin-top: 2px; }
  .card-meta { font-size: 10px; color: #475569; margin: 4px 0 8px 0; direction: ltr; text-align: right; }
  .cred-row { font-size: 11px; margin-bottom: 4px; }
  .label { color: #475569; }
  .code { font-family: 'DejaVu Sans Mono', monospace; font-weight: 700; font-size: 13px; background: #f1f5f9; padding: 2px 6px; border-radius: 4px; direction: ltr; display: inline-block; }
  .card-foot { font-size: 9px; color: #64748b; margin-top: 6px; direction: ltr; text-align: right; }
  .card-qr svg { width: {$qrSize}; height: {$qrSize}; display: block; }
</style>
</head>
<body>
  <main class="sheet">{$cardsHtml}</main>
</body>
</html>
HTML;
    }
}
