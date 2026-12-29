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
 * Phase 22.6 / File 004: Voucher printing templates and secure non-URL QR code generation.
 * Handles CODE_ONLY, EQUAL_CREDENTIALS, and DISTINCT_CREDENTIALS safely:
 * - Strict authorization: super_admin / network_ops for platform batches, or active sales_agent
 *   (only when release_access.agent_sales_enabled is explicitly true) strictly for vouchers
 *   allocated in their own agent_voucher_inventory.
 * - Decrypts secret_verifier ONLY in memory during print rendering; NEVER logs plaintext codes/passwords.
 * - Never places voucher credentials into HTTP/HTTPS URL query strings or unverified hostnames.
 * - Audits every print event with batch metadata & SHA-256 hash only.
 */
final class VoucherPrintService
{
    public const QR_PAYLOAD_FORMAT = 'OFFLINE_NON_URL_V1';

    /** @var list<string> */
    public const ALLOWED_TEMPLATES = [
        'STANDARD_GRID_A4',
        'THERMAL_80MM',
        'COMPACT_CARD',
    ];

    public function __construct(
        private readonly QrCodeSvgGenerator $qrGenerator,
        private readonly ArabicRtlPdfRenderer $pdfRenderer,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Build a non-URL offline voucher QR payload (File 004 / 11.2-11.8 / 22.6 / 23.4).
     * Never embeds voucher credentials in HTTP/HTTPS URLs, query strings, or unverified hostnames.
     */
    public static function buildSafeQrPayload(string $mode, string $username, ?string $password = null): string
    {
        $cleanMode = strtoupper(trim($mode));
        $cleanUser = trim($username);

        if ($cleanUser === '' || preg_match('/[;\r\n]/', $cleanUser) === 1) {
            throw new InvalidArgumentException('Invalid voucher username for QR payload.');
        }

        return match ($cleanMode) {
            'CODE_ONLY' => 'WIFIROAM:V1;M=CODE;U='.$cleanUser,
            'EQUAL_CREDENTIALS' => 'WIFIROAM:V1;M=EQUAL;U='.$cleanUser,
            'DISTINCT_CREDENTIALS' => self::buildDistinctQrPayload($cleanUser, $password),
            default => throw new InvalidArgumentException("Unsupported voucher credential mode for QR payload: {$mode}"),
        };
    }

    private static function buildDistinctQrPayload(string $username, ?string $password): string
    {
        $cleanPass = trim((string) $password);
        if ($cleanPass === '' || preg_match('/[;\r\n]/', $cleanPass) === 1) {
            throw new InvalidArgumentException('DISTINCT_CREDENTIALS QR payload requires a valid non-empty password.');
        }

        return 'WIFIROAM:V1;M=DISTINCT;U='.$username.';P='.$cleanPass;
    }

    /**
     * Render printable voucher cards (HTML + optional binary PDF) for an authorized batch.
     *
     * @return array{
     *     batch_id: int,
     *     batch_code: string,
     *     template: string,
     *     credential_mode: string,
     *     qr_payload_format: string,
     *     contains_url_credentials: bool,
     *     voucher_count: int,
     *     cards: list<array{
     *         voucher_uuid: string,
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
                'package_versions.rate_limit_up_kbps',
                'package_versions.rate_limit_down_kbps',
                'package_versions.unlimited_speed',
                'package_versions.list_price',
                'package_versions.currency_code',
                'packages.name_ar as package_name_ar',
                'packages.name_en as package_name_en',
                'packages.visual_tier as package_visual_tier',
            )
            ->first();

        if ($batch === null) {
            throw new InvalidArgumentException('Voucher batch not found.');
        }

        $isAdminPrinter = $actor->hasAnyRole(['super_admin', 'network_ops']);
        $agentId = null;

        if (! $isAdminPrinter) {
            if (! (bool) config('wifi_roam.release_access.agent_sales_enabled', false)) {
                throw new AuthorizationException('Agent voucher printing is disabled by release access policy (OD-20261221-RELEASE-ACCESS).');
            }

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

            $qrPayload = self::buildSafeQrPayload($mode, $username, $password);

            $cards[] = [
                'voucher_uuid' => (string) $v->uuid,
                'credential_mode' => $mode,
                'username_display' => $username,
                'password_display' => $password,
                'qr_payload' => $qrPayload,
                'qr_svg' => $this->qrGenerator->generateSvg($qrPayload, moduleSize: 3, quietZone: 4),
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
                'qr_payload_format' => self::QR_PAYLOAD_FORMAT,
                'voucher_count' => count($cards),
                'agent_scope_id' => $agentId,
                'content_sha256' => $sha256,
            ],
        );

        return [
            'batch_id' => (int) $batch->id,
            'batch_code' => (string) $batch->batch_code,
            'template' => $normalizedTemplate,
            'visual_tier' => (string) ($batch->package_visual_tier ?? 'generic'),
            'credential_mode' => (string) $batch->credential_mode,
            'qr_payload_format' => self::QR_PAYLOAD_FORMAT,
            'contains_url_credentials' => false,
            'voucher_count' => count($cards),
            'cards' => $cards,
            'html' => $html,
            'pdf_base64' => $pdfBinary !== null ? base64_encode($pdfBinary) : null,
            'content_sha256' => $sha256,
        ];
    }

    /**
     * @param  list<array{voucher_uuid: string, credential_mode: string, username_display: string, password_display: string|null, qr_payload: string, qr_svg: string}>  $cards
     */
    private function renderCardsHtml(object $batch, array $cards, string $template): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $gridCols = match ($template) {
            'THERMAL_80MM' => '1fr',
            'COMPACT_CARD' => 'repeat(3, 1fr)',
            default => 'repeat(2, 1fr)',
        };

        $dataGb = $batch->data_limit_bytes !== null
            ? number_format(((float) $batch->data_limit_bytes) / 1000000000, 2, '.', '').' GB'
            : 'حسب الباقة';
        $formattedPrice = is_numeric($batch->list_price)
            ? number_format((float) $batch->list_price, 2, '.', '')
            : (string) $batch->list_price;
        $priceLabel = $formattedPrice.' '.(string) $batch->currency_code;
        $visualTier = (string) ($batch->package_visual_tier ?? 'generic');
        $validitySec = (int) ($batch->validity_duration_seconds ?? 0);
        $validityLabel = $validitySec >= 86400 ? ((int) round($validitySec / 86400)).'d' : max(1, (int) round($validitySec / 3600)).'h';
        $speedLabel = (bool) ($batch->unlimited_speed ?? false)
            ? 'Unlimited Speed'
            : ((int) ($batch->rate_limit_down_kbps ?? 0)).' kbps';
        $tierAccent = match ($visualTier) {
            'economy_daily' => '#0284c7',
            'economy_weekly' => '#059669',
            'economy_monthly' => '#d97706',
            'standard_daily' => '#0f766e',
            'standard_weekly' => '#2563eb',
            'standard_monthly' => '#7c3aed',
            default => '#0f766e',
        };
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

            $cardsHtml .= '<article class="voucher-card" data-visual-tier="'.$e($visualTier).'">'
                .'<div class="card-info">'
                .'<div class="card-brand">تجوال واي فاي | Wi-Fi Roam</div>'
                .'<div class="card-pkg">'.$e((string) $batch->package_name_ar).' — '.$e((string) $batch->package_name_en).'</div>'
                .'<div class="card-meta">'.$e($dataGb).' · '.$e($validityLabel).' · '.$e($speedLabel).' · '.$e($priceLabel).'</div>'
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
<meta name="referrer" content="no-referrer">
<title>بطاقات القسائم — {$e((string) $batch->batch_code)}</title>
<style>
  @page { size: A4 portrait; margin: 10mm; }
  @media print { :root, body { color-scheme: light !important; background: #fff !important; color: #0f172a !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; } }
  body { font-family: 'Noto Sans Arabic', 'DejaVu Sans', sans-serif; margin: 0; color: #0f172a; background: #fff; color-scheme: light; }
  .sheet { display: grid; grid-template-columns: {$gridCols}; gap: 10px; }
  .voucher-card {
    border: 1.5px dashed {$tierAccent}; border-inline-start: 4px solid {$tierAccent};
    border-radius: 8px;
    padding: 10px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    page-break-inside: avoid;
  }
  .card-brand { font-weight: 700; font-size: 13px; color: #0f766e; }
  .card-pkg { font-size: 11px; color: #334155; margin-top: 2px; }
  .card-meta { font-size: 10px; color: #475569; margin: 4px 0 8px 0; direction: ltr; text-align: right; }
  .cred-row { font-size: 11px; margin-bottom: 4px; }
  .label { color: #475569; }
  .code { font-family: 'DejaVu Sans Mono', monospace; font-weight: 700; font-size: 13px; background: #f1f5f9; padding: 2px 6px; border-radius: 4px; direction: ltr; display: inline-block; }
  .card-foot { font-size: 9px; color: #64748b; margin-top: 6px; direction: ltr; text-align: right; }
  .card-qr svg { width: 88px; height: 88px; display: block; }
</style>
</head>
<body>
  <main class="sheet">{$cardsHtml}</main>
</body>
</html>
HTML;
    }
}
