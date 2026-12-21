<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Routers\Services\SafeHotspotPatchEngine;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ScreenDesignUploadService
{
    public const MAX_BYTES = 524_288; // 512 KB

    /** @var list<string> */
    public const ALLOWED_WEB_HTML_TAGS = [
        'html', 'head', 'meta', 'title', 'style', 'body',
        'header', 'nav', 'main', 'section', 'article', 'aside', 'footer',
        'div', 'span', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'ul', 'ol', 'li', 'dl', 'dt', 'dd',
        'a', 'strong', 'em', 'b', 'i', 'small', 'br', 'hr',
        'img', 'figure', 'figcaption',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
        'blockquote', 'pre', 'code', 'button', 'label',
    ];

    /**
     * Authoritative catalog of all application screens supporting drag-and-drop design upload.
     *
     * @var array<string, array{label_ar: string, label_en: string, allowed_types: list<string>, require_hotspot_markers: bool}>
     */
    public const SCREEN_CATALOG = [
        'landing_website' => [
            'label_ar' => 'الصفحة الرئيسية / صفحة الهبوط (رابط الدومين)',
            'label_en' => 'Main Landing Page (Root Domain)',
            'allowed_types' => ['html', 'css', 'json'],
            'require_hotspot_markers' => false,
        ],
        'login_screen' => [
            'label_ar' => 'شاشة تسجيل الدخول',
            'label_en' => 'Sign-In Screen',
            'allowed_types' => ['html', 'css', 'json'],
            'require_hotspot_markers' => false,
        ],
        'partner_register' => [
            'label_ar' => 'شاشة إنشاء حساب مالك شبكة',
            'label_en' => 'Network Owner Registration Screen',
            'allowed_types' => ['html', 'css', 'json'],
            'require_hotspot_markers' => false,
        ],
        'guest_voucher' => [
            'label_ar' => 'بوابة فحص رصيد الكرت (الزائر)',
            'label_en' => 'Guest Voucher Balance Screen',
            'allowed_types' => ['html', 'css', 'json'],
            'require_hotspot_markers' => false,
        ],
        'partner_portal' => [
            'label_ar' => 'بوابة مالك الشبكة (الشريك)',
            'label_en' => 'Partner Portal Screen',
            'allowed_types' => ['html', 'css', 'json'],
            'require_hotspot_markers' => false,
        ],
        'agent_portal' => [
            'label_ar' => 'بوابة الوكيل ونقاط البيع',
            'label_en' => 'Agent Portal Screen',
            'allowed_types' => ['html', 'css', 'json'],
            'require_hotspot_markers' => false,
        ],
        'hotspot_unified_login' => [
            'label_ar' => 'شاشة الدخول الموحد للكرت (MikroTik Hotspot)',
            'label_en' => 'Unified Voucher Login Screen (MikroTik Hotspot)',
            'allowed_types' => ['html'],
            'require_hotspot_markers' => true,
        ],
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SafeHotspotPatchEngine $patchEngine,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function uploadDesign(
        User $actor,
        string $screenKey,
        string $fileName,
        string $content,
        ?Request $request = null,
    ): array {
        if (! $actor->hasAnyRole(['super_admin', 'network_ops'])) {
            throw new DomainException('FORBIDDEN: Only super_admin or network_ops can upload screen designs.');
        }

        if (! isset(self::SCREEN_CATALOG[$screenKey])) {
            throw new DomainException("INVALID_SCREEN_KEY: Unsupported screen '{$screenKey}'.");
        }

        $spec = self::SCREEN_CATALOG[$screenKey];
        $cleanName = basename(trim($fileName));
        if ($cleanName === '') {
            throw new DomainException('INVALID_FILE_NAME: File name is required.');
        }

        $ext = strtolower(pathinfo($cleanName, PATHINFO_EXTENSION));
        if ($ext === 'htm') {
            $ext = 'html';
        }
        if (! in_array($ext, $spec['allowed_types'], true)) {
            throw new DomainException(
                sprintf('UNSUPPORTED_FILE_TYPE: Screen %s accepts only: %s.', $screenKey, implode(', ', $spec['allowed_types']))
            );
        }

        $sizeBytes = strlen($content);
        if ($sizeBytes === 0 || $sizeBytes > self::MAX_BYTES) {
            throw new DomainException('INVALID_FILE_SIZE: Design file must be between 1 byte and 512 KB.');
        }

        if (! mb_check_encoding($content, 'UTF-8')) {
            throw new DomainException('INVALID_ENCODING: Design file must be valid UTF-8 text.');
        }

        $validation = $this->validateDesignContent($screenKey, $ext, $content, $spec['require_hotspot_markers']);
        $sha256 = hash('sha256', $content);
        $uuid = (string) Str::uuid();
        $now = now('UTC');

        $id = (int) DB::table('screen_design_uploads')->insertGetId([
            'upload_uuid' => $uuid,
            'screen_key' => $screenKey,
            'file_name' => mb_substr($cleanName, 0, 160),
            'file_type' => $ext,
            'content_sha256' => $sha256,
            'size_bytes' => $sizeBytes,
            'content_body' => $content,
            'validation_report_json' => json_encode($validation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => 'DRAFT',
            'uploaded_by_user_id' => $actor->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'screen_design.uploaded',
            actorUserId: $actor->id,
            actorRole: $actor->roleSlugs()[0] ?? null,
            targetType: 'screen_design_upload',
            targetId: $uuid,
            metadata: [
                'screen_key' => $screenKey,
                'file_name' => $cleanName,
                'file_type' => $ext,
                'size_bytes' => $sizeBytes,
                'content_sha256' => $sha256,
            ],
            request: $request,
        );

        return [
            'id' => $id,
            'upload_uuid' => $uuid,
            'screen_key' => $screenKey,
            'file_name' => $cleanName,
            'file_type' => $ext,
            'content_sha256' => $sha256,
            'size_bytes' => $sizeBytes,
            'status' => 'DRAFT',
            'validation' => $validation,
            'preview_html' => $ext === 'html' ? $content : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function activateDesign(User $actor, int $uploadId, ?Request $request = null): array
    {
        if (! $actor->hasAnyRole(['super_admin', 'network_ops'])) {
            throw new DomainException('FORBIDDEN: Only super_admin or network_ops can activate screen designs.');
        }

        return DB::transaction(function () use ($actor, $uploadId, $request): array {
            $row = DB::table('screen_design_uploads')->where('id', $uploadId)->lockForUpdate()->first();
            if (! $row) {
                throw new DomainException('UPLOAD_NOT_FOUND: Screen design upload not found.');
            }

            $now = now('UTC');
            DB::table('screen_design_uploads')
                ->where('screen_key', $row->screen_key)
                ->where('status', 'ACTIVE')
                ->update(['status' => 'ARCHIVED', 'updated_at' => $now]);

            DB::table('screen_design_uploads')
                ->where('id', $row->id)
                ->update([
                    'status' => 'ACTIVE',
                    'activated_by_user_id' => $actor->id,
                    'activated_at_utc' => $now,
                    'updated_at' => $now,
                ]);

            $this->audit->record(
                action: 'screen_design.activated',
                actorUserId: $actor->id,
                actorRole: $actor->roleSlugs()[0] ?? null,
                targetType: 'screen_design_upload',
                targetId: (string) $row->upload_uuid,
                metadata: [
                    'screen_key' => (string) $row->screen_key,
                    'file_name' => (string) $row->file_name,
                    'content_sha256' => (string) $row->content_sha256,
                ],
                request: $request,
            );

            return [
                'id' => (int) $row->id,
                'screen_key' => (string) $row->screen_key,
                'status' => 'ACTIVE',
                'activated_at_utc' => $now->toIso8601String(),
                'requires_separate_router_deploy' => $row->screen_key === 'hotspot_unified_login',
            ];
        });
    }

    /**
     * Promote a validated hotspot_unified_login HTML upload into an immutable APPROVED
     * login_page_releases record so admins can publish it to MikroTik routers via ADR-014.
     * Promotion NEVER mutates any router directly.
     *
     * @return array<string, mixed>
     */
    public function promoteHotspotUploadToLoginRelease(User $actor, int $uploadId, ?Request $request = null): array
    {
        if (! $actor->hasAnyRole(['super_admin', 'network_ops'])) {
            throw new DomainException('FORBIDDEN: Only super_admin or network_ops can promote hotspot designs.');
        }

        return DB::transaction(function () use ($actor, $uploadId, $request): array {
            $row = DB::table('screen_design_uploads')->where('id', $uploadId)->lockForUpdate()->first();
            if (! $row) {
                throw new DomainException('UPLOAD_NOT_FOUND: Screen design upload not found.');
            }

            if ((string) $row->screen_key !== 'hotspot_unified_login' || (string) $row->file_type !== 'html') {
                throw new DomainException('INVALID_PROMOTION_TARGET: Only hotspot_unified_login HTML uploads can be promoted to MikroTik login releases.');
            }

            $unifiedHtml = (string) $row->content_body;
            $this->validateDesignContent('hotspot_unified_login', 'html', $unifiedHtml, true);

            $now = now('UTC');
            $slug = 'uploaded-hotspot-unified';
            $design = DB::table('login_page_designs')->where('slug', $slug)->lockForUpdate()->first();
            $tokens = SafeHotspotPatchEngine::DEFAULT_TOKENS;
            $strings = SafeHotspotPatchEngine::DEFAULT_STRINGS;

            if ($design) {
                $designId = (int) $design->id;
                DB::table('login_page_designs')->where('id', $designId)->update([
                    'updated_by_user_id' => $actor->id,
                    'updated_at' => $now,
                ]);
            } else {
                $designId = (int) DB::table('login_page_designs')->insertGetId([
                    'slug' => $slug,
                    'name_ar' => 'تصميم الدخول الموحد المرفوع (ملف جاهز)',
                    'name_en' => 'Uploaded Ready-Made Unified Login Design',
                    'button_label_ar' => (string) $strings['button_ar'],
                    'button_label_en' => (string) $strings['button_en'],
                    'layout_variant' => 'CARD_CENTERED',
                    'design_tokens_json' => json_encode($tokens, JSON_THROW_ON_ERROR),
                    'strings_json' => json_encode($strings, JSON_THROW_ON_ERROR),
                    'status' => 'APPROVED',
                    'created_by_user_id' => $actor->id,
                    'updated_by_user_id' => $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $latestVersion = (int) DB::table('login_page_releases')->where('design_id', $designId)->max('version_number');
            $nextVersion = $latestVersion + 1;
            $releaseTag = sprintf('%s-v%d', $slug, $nextVersion);
            $buttonHtml = $this->patchEngine->renderManagedButtonSnippet($tokens, $strings, $releaseTag, true);
            $contentSha = hash('sha256', $unifiedHtml."\n".$buttonHtml);

            $releaseId = (int) DB::table('login_page_releases')->insertGetId([
                'design_id' => $designId,
                'version_number' => $nextVersion,
                'release_tag' => $releaseTag,
                'rendered_unified_page_html' => $unifiedHtml,
                'rendered_button_snippet_html' => $buttonHtml,
                'design_tokens_json' => json_encode($tokens, JSON_THROW_ON_ERROR),
                'content_sha256' => $contentSha,
                'status' => 'APPROVED',
                'approved_by_user_id' => $actor->id,
                'approved_at_utc' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'screen_design.promoted_to_login_release',
                actorUserId: $actor->id,
                actorRole: $actor->roleSlugs()[0] ?? null,
                targetType: 'login_page_release',
                targetId: (string) $releaseId,
                reasonCode: 'ADR_014_PROMOTE_UPLOAD_NO_ROUTER_MUTATION',
                metadata: [
                    'upload_id' => (int) $row->id,
                    'upload_uuid' => (string) $row->upload_uuid,
                    'file_name' => (string) $row->file_name,
                    'release_tag' => $releaseTag,
                    'content_sha256' => $contentSha,
                    'router_mutated' => false,
                ],
                request: $request,
            );

            return [
                'upload_id' => (int) $row->id,
                'release_id' => $releaseId,
                'release_tag' => $releaseTag,
                'content_sha256' => $contentSha,
                'status' => 'APPROVED',
                'router_mutated' => false,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function resetToDefault(User $actor, string $screenKey, ?Request $request = null): array
    {
        if (! $actor->hasAnyRole(['super_admin', 'network_ops'])) {
            throw new DomainException('FORBIDDEN: Only super_admin or network_ops can reset screen designs.');
        }
        if (! isset(self::SCREEN_CATALOG[$screenKey])) {
            throw new DomainException("INVALID_SCREEN_KEY: Unsupported screen '{$screenKey}'.");
        }

        $now = now('UTC');
        $archived = DB::table('screen_design_uploads')
            ->where('screen_key', $screenKey)
            ->where('status', 'ACTIVE')
            ->update(['status' => 'ARCHIVED', 'updated_at' => $now]);

        $this->audit->record(
            action: 'screen_design.reset_default',
            actorUserId: $actor->id,
            actorRole: $actor->roleSlugs()[0] ?? null,
            targetType: 'screen_design_key',
            targetId: $screenKey,
            metadata: ['archived_count' => $archived],
            request: $request,
        );

        return [
            'screen_key' => $screenKey,
            'status' => 'DEFAULT_RESTORED',
            'archived_count' => $archived,
        ];
    }

    /**
     * @return array{catalog: array<string, mixed>, uploads: list<array<string, mixed>>}
     */
    public function listDesigns(?string $screenKey = null): array
    {
        $query = DB::table('screen_design_uploads')->orderByDesc('id');
        if ($screenKey !== null && trim($screenKey) !== '') {
            $query->where('screen_key', trim($screenKey));
        }

        $uploads = $query->limit(100)->get()->map(static fn (object $r): array => [
            'id' => (int) $r->id,
            'upload_uuid' => (string) $r->upload_uuid,
            'screen_key' => (string) $r->screen_key,
            'file_name' => (string) $r->file_name,
            'file_type' => (string) $r->file_type,
            'content_sha256' => (string) $r->content_sha256,
            'size_bytes' => (int) $r->size_bytes,
            'status' => (string) $r->status,
            'validation' => is_string($r->validation_report_json) ? json_decode($r->validation_report_json, true) : null,
            'activated_at_utc' => $r->activated_at_utc,
            'created_at' => $r->created_at,
        ])->values()->all();

        return [
            'catalog' => self::SCREEN_CATALOG,
            'uploads' => $uploads,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getActiveDesign(string $screenKey): ?array
    {
        if (! isset(self::SCREEN_CATALOG[$screenKey])) {
            return null;
        }

        $row = DB::table('screen_design_uploads')
            ->where('screen_key', $screenKey)
            ->where('status', 'ACTIVE')
            ->orderByDesc('id')
            ->first();

        if (! $row) {
            return null;
        }

        return [
            'upload_uuid' => (string) $row->upload_uuid,
            'screen_key' => (string) $row->screen_key,
            'file_name' => (string) $row->file_name,
            'file_type' => (string) $row->file_type,
            'content_sha256' => (string) $row->content_sha256,
            'content_body' => (string) $row->content_body,
            'activated_at_utc' => $row->activated_at_utc,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateDesignContent(string $screenKey, string $ext, string $content, bool $requireHotspotMarkers): array
    {
        if ($ext === 'json') {
            $decoded = json_decode($content, true);
            if (! is_array($decoded)) {
                throw new DomainException('INVALID_JSON_DESIGN: Uploaded JSON file could not be parsed.');
            }

            return ['valid' => true, 'format' => 'json', 'keys_count' => count($decoded), 'warnings' => []];
        }

        // Security checks for HTML/CSS
        $forbidden = [
            '/<iframe\b/i' => 'Embedded <iframe> elements are forbidden.',
            '/<object\b|<embed\b|<applet\b/i' => 'Embedded <object>/<embed>/<applet> elements are forbidden.',
            '/<base\b/i' => '<base> elements are forbidden.',
            '/javascript\s*:/i' => 'javascript: URLs are forbidden.',
            '/vbscript\s*:/i' => 'vbscript: URLs are forbidden.',
            '/data\s*:\s*text\/html/i' => 'data:text/html URLs are forbidden.',
            '/http-equiv\s*=\s*["\']?refresh/i' => 'Meta refresh redirects are forbidden.',
            '/\beval\s*\(|new\s+Function\s*\(/i' => 'Dynamic code execution (eval / new Function) is forbidden.',
            '/document\.cookie/i' => 'Access to document.cookie is forbidden.',
        ];
        foreach ($forbidden as $pattern => $msg) {
            if (preg_match($pattern, $content) === 1) {
                throw new DomainException('UNSAFE_DESIGN_CONTENT: '.$msg);
            }
        }

        // Strict HTML tag allowlist & zero inline scripts/event handlers for web screens (non-hotspot)
        if ($ext === 'html' && ! $requireHotspotMarkers) {
            if (preg_match('/<script\b/i', $content) === 1) {
                throw new DomainException('UNSAFE_DESIGN_CONTENT: <script> tags are forbidden in web screen HTML uploads.');
            }
            if (preg_match('/\bon[a-z]{2,24}\s*=/i', $content) === 1) {
                throw new DomainException('UNSAFE_DESIGN_CONTENT: Inline HTML event handlers (on*=) are forbidden.');
            }
            if (preg_match_all('/<\s*([a-z][a-z0-9:-]*)\b/i', $content, $tagMatches) > 0) {
                foreach (array_unique(array_map('strtolower', $tagMatches[1])) as $tag) {
                    if (! in_array($tag, self::ALLOWED_WEB_HTML_TAGS, true)) {
                        throw new DomainException("UNSAFE_DESIGN_CONTENT: HTML tag <{$tag}> is not in the safe allowlist.");
                    }
                }
            }
        }

        $warnings = [];
        if ($requireHotspotMarkers) {
            // Strict ADR-014 Zero-CDN enforcement for offline MikroTik captive portal
            if (preg_match('/https?:\/\//i', $content) === 1) {
                throw new DomainException('HOTSPOT_EXTERNAL_URL_FORBIDDEN: Unified hotspot login page must have zero external HTTP/HTTPS CDN links.');
            }
            if (! str_contains($content, '$(link-login-only)') || stripos($content, '<form') === false) {
                throw new DomainException('HOTSPOT_MARKERS_MISSING: Unified hotspot login page must include <form> and $(link-login-only).');
            }
            if (! str_contains($content, '$(chap-id)')) {
                $warnings[] = 'Template does not include $(chap-id) for MikroTik http-chap; ensure HTTPS or http-pap policy matches.';
            }
        }

        return [
            'valid' => true,
            'format' => $ext,
            'screen_key' => $screenKey,
            'zero_cdn_verified' => preg_match('/https?:\/\//i', $content) !== 1,
            'warnings' => $warnings,
        ];
    }
}
