<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use DomainException;

/**
 * Safe HotSpot Page Design Validator, Renderer & Minimal Reversible Patch Engine (OD-20261220-HOTSPOT; LP-02, LP-05, LP-06).
 *
 * Guarantees:
 * - Only approved design tokens and sanitized plain strings are accepted (zero arbitrary JS/HTML/CSS injection).
 * - Original local HotSpot page branding, forms, ads, scripts, and authentication variables are preserved verbatim.
 * - Single managed button is inserted/updated/moved/hidden/removed cleanly via unique reversible markers.
 * - Standalone unified page is served locally on the router with zero external CDN dependencies and a return link to original login.html.
 */
final class SafeHotspotPatchEngine
{
    public const MARKER_START = '<!-- WIFI_ROAM_MANAGED_BUTTON_START -->';

    public const MARKER_END = '<!-- WIFI_ROAM_MANAGED_BUTTON_END -->';

    public const QUALIFIED_ANCHORS = [
        'AFTER_BODY_OPEN',
        'BEFORE_FIRST_FORM',
        'AFTER_FIRST_FORM',
        'BEFORE_BODY_CLOSE',
    ];

    public const ANCHOR_ALIASES = [
        'HEADER_BANNER' => 'AFTER_BODY_OPEN',
        'BEFORE_LOCAL_FORM' => 'BEFORE_FIRST_FORM',
        'AFTER_LOCAL_FORM' => 'AFTER_FIRST_FORM',
        'FOOTER_LINK' => 'BEFORE_BODY_CLOSE',
    ];

    public const DEFAULT_TOKENS = [
        'primary_color' => '#0f766e',
        'primary_hover_color' => '#115e59',
        'surface_color' => '#ffffff',
        'background_color' => '#f8fafc',
        'text_color' => '#0f172a',
        'border_radius_px' => 12,
    ];

    public const DEFAULT_STRINGS = [
        'brand_ar' => 'تجوال واي فاي',
        'brand_en' => 'Wi-Fi Roam',
        'button_ar' => 'الدخول بكرت تجوال واي فاي',
        'button_en' => 'Login with Wi-Fi Roam Card',
        'subtitle_ar' => 'الدخول المباشر بكرت تجوال واي فاي الموحد بدون إنشاء حساب',
        'subtitle_en' => 'Direct login with your unified Wi-Fi Roam card — no account required',
        'return_ar' => 'العودة إلى صفحة الشبكة المحلية الأصلية',
        'return_en' => 'Return to original local network page',
    ];

    /**
     * Validate and normalize design tokens and localized strings (LP-06).
     *
     * @param  array<string, mixed>  $tokens
     * @param  array<string, mixed>  $strings
     * @return array{tokens: array<string, int|string>, strings: array<string, string>}
     */
    public function validateDesignPayload(array $tokens, array $strings): array
    {
        $normalizedTokens = self::DEFAULT_TOKENS;
        foreach (['primary_color', 'primary_hover_color', 'surface_color', 'background_color', 'text_color'] as $colorKey) {
            if (isset($tokens[$colorKey])) {
                $val = trim((string) $tokens[$colorKey]);
                if (! preg_match('/^#[0-9a-fA-F]{6}$/', $val)) {
                    throw new DomainException("INVALID_DESIGN_TOKEN: {$colorKey} must be a strict 6-digit hex color (#RRGGBB).");
                }
                $normalizedTokens[$colorKey] = strtolower($val);
            }
        }

        if (isset($tokens['border_radius_px'])) {
            $radius = (int) $tokens['border_radius_px'];
            if ($radius < 0 || $radius > 32) {
                throw new DomainException('INVALID_DESIGN_TOKEN: border_radius_px must be between 0 and 32.');
            }
            $normalizedTokens['border_radius_px'] = $radius;
        }

        $normalizedStrings = self::DEFAULT_STRINGS;
        foreach (array_keys(self::DEFAULT_STRINGS) as $strKey) {
            if (isset($strings[$strKey])) {
                $raw = trim((string) $strings[$strKey]);
                $this->assertSafePlainString($strKey, $raw);
                $normalizedStrings[$strKey] = $raw;
            }
        }

        return [
            'tokens' => $normalizedTokens,
            'strings' => $normalizedStrings,
        ];
    }

    /**
     * Render the single standardized managed button snippet (LP-02).
     *
     * @param  array<string, int|string>  $tokens
     * @param  array<string, string>  $strings
     */
    public function renderManagedButtonSnippet(
        array $tokens,
        array $strings,
        string $releaseTag,
        bool $visible = true,
        string $unifiedPageHref = 'wifi-roam-login.html',
    ): string {
        $primary = (string) ($tokens['primary_color'] ?? self::DEFAULT_TOKENS['primary_color']);
        $radius = (int) ($tokens['border_radius_px'] ?? self::DEFAULT_TOKENS['border_radius_px']);
        $labelAr = htmlspecialchars((string) ($strings['button_ar'] ?? self::DEFAULT_STRINGS['button_ar']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $labelEn = htmlspecialchars((string) ($strings['button_en'] ?? self::DEFAULT_STRINGS['button_en']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeTag = htmlspecialchars($releaseTag, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeHref = htmlspecialchars($unifiedPageHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $displayStyle = $visible ? 'display:block;' : 'display:none;';

        return self::MARKER_START."\n"
            .'<div id="wifi-roam-managed-entry" data-wr-release="'.$safeTag.'" data-wr-visible="'.($visible ? 'true' : 'false').'" style="'.$displayStyle.'margin:12px auto;max-width:420px;text-align:center;">'
            .'<a href="'.$safeHref.'" style="display:inline-block;width:100%;padding:12px 16px;background:'.$primary.';color:#ffffff;text-decoration:none;font-weight:700;border-radius:'.$radius.'px;font-family:system-ui,-apple-system,sans-serif;">'
            .$labelAr.' — '.$labelEn
            .'</a>'
            .'</div>'."\n"
            .self::MARKER_END;
    }

    /**
     * Render the standalone locally stored unified Wi-Fi Roam HotSpot login page (LP-02, LP-06).
     * Zero external CDN resources; supports all 3 voucher credential modes; includes return link to original login.html.
     *
     * @param  array<string, int|string>  $tokens
     * @param  array<string, string>  $strings
     */
    public function renderStandaloneUnifiedPage(array $tokens, array $strings, string $releaseTag): string
    {
        $primary = (string) ($tokens['primary_color'] ?? self::DEFAULT_TOKENS['primary_color']);
        $hover = (string) ($tokens['primary_hover_color'] ?? self::DEFAULT_TOKENS['primary_hover_color']);
        $surface = (string) ($tokens['surface_color'] ?? self::DEFAULT_TOKENS['surface_color']);
        $bg = (string) ($tokens['background_color'] ?? self::DEFAULT_TOKENS['background_color']);
        $ink = (string) ($tokens['text_color'] ?? self::DEFAULT_TOKENS['text_color']);
        $radius = (int) ($tokens['border_radius_px'] ?? self::DEFAULT_TOKENS['border_radius_px']);

        $brandAr = htmlspecialchars((string) ($strings['brand_ar'] ?? self::DEFAULT_STRINGS['brand_ar']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $brandEn = htmlspecialchars((string) ($strings['brand_en'] ?? self::DEFAULT_STRINGS['brand_en']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $subtitleAr = htmlspecialchars((string) ($strings['subtitle_ar'] ?? self::DEFAULT_STRINGS['subtitle_ar']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $returnAr = htmlspecialchars((string) ($strings['return_ar'] ?? self::DEFAULT_STRINGS['return_ar']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $returnEn = htmlspecialchars((string) ($strings['return_en'] ?? self::DEFAULT_STRINGS['return_en']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeTag = htmlspecialchars($releaseTag, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return <<<HTML
<!doctype html>
<html lang="ar" dir="rtl" data-wr-release="{$safeTag}">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta http-equiv="pragma" content="no-cache" />
    <meta http-equiv="expires" content="-1" />
    <meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; img-src 'self' data:; form-action 'self' http: https:; base-uri 'none'" />
    <title>{$brandAr} | {$brandEn}</title>
    <style>
      :root{--wr-primary:{$primary};--wr-hover:{$hover};--wr-surface:{$surface};--wr-bg:{$bg};--wr-ink:{$ink};--wr-r:{$radius}px}
      *{box-sizing:border-box}
      body{margin:0;font-family:system-ui,-apple-system,sans-serif;background:var(--wr-bg);color:var(--wr-ink);min-height:100vh;display:flex;align-items:center;justify-content:center;padding:16px}
      .card{width:100%;max-width:420px;background:var(--wr-surface);border:1px solid #cbd5e1;border-radius:var(--wr-r);padding:20px}
      h1{margin:0 0 8px;font-size:1.15rem}
      .sub{margin:0 0 14px;font-size:.85rem;opacity:.85}
      .field{margin-bottom:12px}
      label{display:block;font-size:.82rem;font-weight:600;margin-bottom:4px}
      input{width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font-size:.95rem;direction:ltr}
      button{width:100%;padding:11px 14px;border:0;border-radius:var(--wr-r);background:var(--wr-primary);color:#fff;font-weight:700;cursor:pointer}
      button:hover{background:var(--wr-hover)}
      .back{display:block;margin-top:14px;text-align:center;font-size:.82rem;color:var(--wr-primary);text-decoration:underline}
      .err{background:#fff1f2;color:#be123c;padding:10px;border-radius:8px;margin-bottom:12px;font-size:.82rem}
    </style>
  </head>
  <body>
    <main class="card" role="main">
      <h1>{$brandAr} — {$brandEn}</h1>
      <p class="sub">{$subtitleAr}</p>
      \$(if error)<div class="err" role="alert">\$(error)</div>\$(endif)
      <form name="login" action="\$(link-login-only)" method="post" autocomplete="off">
        <input type="hidden" name="dst" value="\$(link-orig)" />
        <input type="hidden" name="popup" value="true" />
        <div class="field">
          <label for="username">رمز الكرت / Voucher Code</label>
          <input id="username" name="username" type="text" value="\$(username)" required />
        </div>
        <div class="field">
          <label for="password">كلمة المرور (اختياري لنمط الرمز فقط) / Password (optional for code-only)</label>
          <input id="password" name="password" type="password" />
        </div>
        <button type="submit">اتصال بكرت تجوال واي فاي / Connect</button>
      </form>
      <a class="back" href="login.html">{$returnAr} / {$returnEn}</a>
      <p class="sub" style="margin-top:12px">دليل الشبكات والباقات ومواقع البيع متاح عبر الموقع العام بعد الاتصال بالإنترنت. / Network, package and sales location directories are available on the public website after connecting to the internet.</p>
    </main>
    <script>
      (function () {
        var f = document.forms['login'];
        if (!f) return;
        f.addEventListener('submit', function () {
          var u = document.getElementById('username');
          var p = document.getElementById('password');
          var d = f.elements['dst'];
          if (d) {
            var dstVal = (d.value || '').trim();
            if (dstVal && !/^https?:/i.test(dstVal)) {
              d.value = '';
            }
          }
          if (u) u.value = u.value.trim();
          if (p && p.value === '' && u && u.value !== '') p.value = u.value;
        });
      })();
    </script>
  </body>
</html>
HTML;
    }

    /**
     * Idempotently inject, update, move, or hide/show the managed button inside an original HotSpot HTML page (LP-05).
     */
    public function normalizePlacementAnchor(string $placementAnchor): string
    {
        $normalized = strtoupper(trim($placementAnchor));
        if (isset(self::ANCHOR_ALIASES[$normalized])) {
            $normalized = self::ANCHOR_ALIASES[$normalized];
        }
        if (! in_array($normalized, self::QUALIFIED_ANCHORS, true)) {
            throw new DomainException("UNQUALIFIED_PLACEMENT_ANCHOR: {$placementAnchor}.");
        }

        return $normalized;
    }

    public function applyManagedButtonPatch(
        string $originalOrCurrentHtml,
        string $snippetHtml,
        string $placementAnchor = 'BEFORE_BODY_CLOSE',
    ): string {
        $placementAnchor = $this->normalizePlacementAnchor($placementAnchor);

        // Strip any prior managed block first so ADD/UPDATE/MOVE are strictly duplicate-resistant (LP-05)
        $cleanHtml = $this->removeManagedButton($originalOrCurrentHtml);

        if (substr_count($snippetHtml, self::MARKER_START) !== 1 || substr_count($snippetHtml, self::MARKER_END) !== 1
            || ! str_starts_with($snippetHtml, self::MARKER_START) || ! str_ends_with($snippetHtml, self::MARKER_END)) {
            throw new DomainException('AMBIGUOUS_MANAGED_BUTTON: Invalid generated snippet boundaries.');
        }

        $block = "\n".$snippetHtml."\n";
        $offset = $this->qualifiedInsertionOffset($cleanHtml, $placementAnchor);

        return substr($cleanHtml, 0, $offset).$block.substr($cleanHtml, $offset);
    }

    /**
     * Remove only the managed button block while preserving all surrounding original page bytes (LP-05).
     */
    public function removeManagedButton(string $html): string
    {
        $startCount = substr_count($html, self::MARKER_START);
        $endCount = substr_count($html, self::MARKER_END);
        if ($startCount === 0 && $endCount === 0) {
            return $html;
        }
        if ($startCount !== 1 || $endCount !== 1) {
            throw new DomainException('AMBIGUOUS_MANAGED_BUTTON: Expected one complete managed button block.');
        }

        $start = strpos($html, self::MARKER_START);
        $end = strpos($html, self::MARKER_END);
        if ($start === false || $end === false || $end < $start) {
            throw new DomainException('AMBIGUOUS_MANAGED_BUTTON: Invalid marker order.');
        }

        $standaloneMarkers = [];
        foreach ($this->htmlTokens($html) as [$tag, $offset]) {
            if ($tag === self::MARKER_START || $tag === self::MARKER_END) {
                $standaloneMarkers[] = $offset;
            }
        }
        $managedMarkup = substr($html, $start + strlen(self::MARKER_START), $end - $start - strlen(self::MARKER_START));
        if ($standaloneMarkers !== [$start, $end] || ! str_starts_with($managedMarkup, "\n".'<div id="wifi-roam-managed-entry"')
            || ! str_ends_with($managedMarkup, "</div>\n")) {
            throw new DomainException('AMBIGUOUS_MANAGED_BUTTON: Marker content does not match the managed entry structure.');
        }

        $end += strlen(self::MARKER_END);
        // applyManagedButtonPatch owns exactly one LF on each side of its block.
        // Never consume an adjoining CR (part of the original page's bytes).
        if ($start > 0 && $html[$start - 1] === "\n" && ($html[$end] ?? '') === "\n") {
            $start--;
            $end++;
        } else {
            throw new DomainException('AMBIGUOUS_MANAGED_BUTTON: Managed block boundaries must be verified before removal.');
        }

        return substr($html, 0, $start).substr($html, $end);
    }

    public function hasManagedButton(string $html): bool
    {
        return str_contains($html, self::MARKER_START) && str_contains($html, self::MARKER_END);
    }

    public function computeUnifiedDiff(string $before, string $after): string
    {
        $beforeLines = preg_split('/\r?\n/', $before) ?: [];
        $afterLines = preg_split('/\r?\n/', $after) ?: [];

        $diff = ['--- original/login.html', '+++ patched/login.html'];
        $max = max(count($beforeLines), count($afterLines));
        for ($i = 0; $i < $max; $i++) {
            $b = $beforeLines[$i] ?? null;
            $a = $afterLines[$i] ?? null;
            if ($b === $a) {
                continue;
            }
            if ($b !== null) {
                $diff[] = '-'.$b;
            }
            if ($a !== null) {
                $diff[] = '+'.$a;
            }
        }

        return implode("\n", $diff);
    }

    public function detectExternalDrift(string $observedHtml, ?string $expectedHash): bool
    {
        if ($expectedHash === null || $expectedHash === '') {
            return false;
        }

        return ! hash_equals(strtolower($expectedHash), hash('sha256', $observedHtml));
    }

    /**
     * Locate real HTML tag boundaries without reserializing the partner's page.
     * Comments and raw-text elements can contain example markup; they are never
     * valid anchors. Missing or ambiguous structure requires operator review.
     */
    private function qualifiedInsertionOffset(string $html, string $anchor): int
    {
        $bodyOpen = [];
        $bodyClose = [];
        $formOpen = [];
        $formClose = [];

        foreach ($this->htmlTokens($html) as [$tag, $offset]) {
            if (preg_match('~^<body(?=[\s/>])~i', $tag) === 1) {
                $bodyOpen[] = [$offset, $offset + strlen($tag)];
            } elseif (preg_match('/^<\/body\s*>$/i', $tag) === 1) {
                $bodyClose[] = $offset;
            } elseif (preg_match('~^<form(?=[\s/>])~i', $tag) === 1) {
                $formOpen[] = $offset;
            } elseif (preg_match('/^<\/form\s*>$/i', $tag) === 1) {
                $formClose[] = [$offset, $offset + strlen($tag)];
            }
        }

        if (count($bodyOpen) !== 1 || count($bodyClose) !== 1 || $bodyOpen[0][1] > $bodyClose[0]) {
            throw new DomainException('UNQUALIFIED_PLACEMENT_ANCHOR: A single ordered body is required.');
        }

        if ($anchor === 'AFTER_BODY_OPEN') {
            return $bodyOpen[0][1];
        }
        if ($anchor === 'BEFORE_BODY_CLOSE') {
            return $bodyClose[0];
        }

        if ($formOpen === [] || count($formOpen) !== count($formClose)) {
            throw new DomainException('UNQUALIFIED_PLACEMENT_ANCHOR: A complete local form is required.');
        }

        foreach ($formOpen as $i => $offset) {
            if ($offset < $bodyOpen[0][1] || $offset >= $formClose[$i][0] || $formClose[$i][1] > $bodyClose[0]
                || (isset($formOpen[$i + 1]) && $formOpen[$i + 1] < $formClose[$i][1])) {
                throw new DomainException('UNQUALIFIED_PLACEMENT_ANCHOR: Ambiguous local form boundaries.');
            }
        }

        return $anchor === 'BEFORE_FIRST_FORM' ? $formOpen[0] : $formClose[0][1];
    }

    /** @return list<array{string, int}> */
    private function htmlTokens(string $html): array
    {
        $pattern = <<<'REGEX'
~<!--.*?(?:-->|\z)|<(script|style|textarea|title|template)(?=[\s/>])(?:[^>"']|"[^"]*"|'[^']*')*>.*?(?:</\1\s*>|\z)|</?[a-z][a-z0-9:-]*(?:\s+(?:[^>"']|"[^"]*"|'[^']*')*)?\s*/?>~is
REGEX;
        if (preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE) === false) {
            throw new DomainException('UNQUALIFIED_PLACEMENT_ANCHOR: Unable to inspect original HTML.');
        }

        return $matches[0];
    }

    private function assertSafePlainString(string $field, string $value): void
    {
        if ($value === '' || mb_strlen($value) > 200) {
            throw new DomainException("INVALID_DESIGN_STRING: {$field} must be 1..200 characters.");
        }

        $forbidden = [
            '/<script\b/i',
            '/javascript:/i',
            '/\bon[a-z]+\s*=/i',
            '/<iframe\b/i',
            '/https?:\/\//i',
        ];
        foreach ($forbidden as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                throw new DomainException("UNSAFE_DESIGN_CONTENT_BLOCKED: {$field} contains disallowed markup, script, or external URL.");
            }
        }
    }
}
