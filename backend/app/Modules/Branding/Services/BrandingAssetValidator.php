<?php

declare(strict_types=1);

namespace App\Modules\Branding\Services;

use DomainException;
use DOMAttr;
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMProcessingInstruction;
use finfo;
use Illuminate\Http\UploadedFile;

final class BrandingAssetValidator
{
    public const MAX_DECODED_PIXELS = 25_000_000;

    /**
     * Validate and sanitize an uploaded branding asset on the server (Phase VIS-01 Section 10).
     * Never trusts client MIME types or raw filenames.
     *
     * @param  array<string, mixed>  $slot
     * @return array{
     *   binary: string,
     *   extension: string,
     *   mime_type: string,
     *   file_size_bytes: int,
     *   width_px: ?int,
     *   height_px: ?int,
     *   sha256: string
     * }
     */
    public function validateAndSanitize(UploadedFile $file, array $slot): array
    {
        if (! $file->isValid()) {
            throw new DomainException('Uploaded file is not valid.');
        }

        $originalName = (string) $file->getClientOriginalName();
        // Symfony normalizes getClientOriginalName() to a basename. Reject a submitted path instead of silently accepting it.
        $originalPath = $file->getClientOriginalPath();
        if (
            $originalName === ''
            || $originalPath !== $originalName
            || str_contains($originalName, "\0")
            || str_contains($originalName, '..')
            || str_contains($originalName, '/')
            || str_contains($originalName, '\\')
        ) {
            throw new DomainException('Unsafe filename rejected (path traversal or control characters).');
        }

        $parts = explode('.', $originalName);
        if (count($parts) > 2) {
            // Reject double extensions like payload.php.png or shell.svg.jpg
            $suspect = strtolower((string) $parts[count($parts) - 2]);
            if (in_array($suspect, ['php', 'phtml', 'phar', 'sh', 'exe', 'js', 'html', 'htm', 'svg'], true)) {
                throw new DomainException('Double-extension executable filename rejected.');
            }
        }

        $extension = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
        /** @var list<string> $allowedExtensions */
        $allowedExtensions = $slot['approved_extensions'];
        if (! in_array($extension, $allowedExtensions, true)) {
            throw new DomainException("File extension '.{$extension}' is not allowed for slot '{$slot['asset_key']}'.");
        }

        $rawBytes = @file_get_contents($file->getRealPath() ?: $file->getPathname());
        if (! is_string($rawBytes) || $rawBytes === '') {
            throw new DomainException('Uploaded file payload is empty or unreadable.');
        }

        $maxBytes = (int) $slot['max_bytes'];
        if (strlen($rawBytes) > $maxBytes) {
            throw new DomainException("File exceeds maximum allowed size of {$maxBytes} bytes.");
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = strtolower((string) $finfo->buffer($rawBytes));

        if ($extension === 'svg') {
            return $this->validateSvg($rawBytes, $detectedMime, $slot);
        }

        if ($extension === 'ico') {
            return $this->validateIco($rawBytes, $detectedMime, $slot);
        }

        return $this->validateRaster($rawBytes, $detectedMime, $slot);
    }

    /**
     * @param  array<string, mixed>  $slot
     * @return array{binary: string, extension: string, mime_type: string, file_size_bytes: int, width_px: ?int, height_px: ?int, sha256: string}
     */
    private function validateSvg(string $rawBytes, string $detectedMime, array $slot): array
    {
        if (! in_array($detectedMime, ['image/svg+xml', 'text/plain', 'text/xml', 'application/xml'], true)) {
            throw new DomainException("Detected MIME '{$detectedMime}' is invalid for SVG.");
        }

        $trimmed = ltrim($rawBytes);
        if (! str_contains($trimmed, '<svg')) {
            throw new DomainException('Invalid SVG signature: missing <svg> root element.');
        }

        $preParseForbidden = [
            '/<!doctype\b/i' => 'SVG DOCTYPE / entity declarations are rejected for XXE protection.',
            '/<!entity\b/i' => 'SVG ENTITY declarations are rejected for XXE protection.',
            '/<\?php/i' => 'PHP tags inside SVG are forbidden.',
            '/<\?xml-stylesheet\b/i' => 'SVG xml-stylesheet processing instructions are forbidden.',
        ];
        foreach ($preParseForbidden as $pattern => $message) {
            if (preg_match($pattern, $rawBytes) === 1) {
                throw new DomainException($message);
            }
        }

        // Reject embedded large raster images pretending to be scalable SVG vectors.
        if (preg_match('/data:image\/(?:png|jpe?g|webp|gif);base64,[A-Za-z0-9+\/=\s]{4096,}/i', $rawBytes) === 1) {
            throw new DomainException('Embedded large raster payload inside SVG is rejected.');
        }

        if (! class_exists(DOMDocument::class)) {
            throw new DomainException('SVG XML validation is unavailable because the PHP DOM extension is not loaded.');
        }

        $previousUseErrors = libxml_use_internal_errors(true);
        try {
            $doc = new DOMDocument('1.0', 'UTF-8');
            $doc->resolveExternals = false;
            $doc->substituteEntities = false;
            $loaded = $doc->loadXML($rawBytes, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previousUseErrors);
        }

        if (! $loaded || $doc->doctype !== null || ! $doc->documentElement instanceof DOMElement) {
            throw new DomainException('Malformed or unsafe SVG XML structure rejected.');
        }

        if (strtolower($doc->documentElement->localName) !== 'svg') {
            throw new DomainException('Invalid SVG root element: root tag must be <svg>.');
        }

        $this->inspectAndPruneSvgNode($doc->documentElement);

        $serialized = $doc->saveXML($doc->documentElement);
        if (! is_string($serialized) || $serialized === '') {
            throw new DomainException('Failed to serialize sanitized SVG.');
        }

        $sanitized = trim($serialized)."\n";
        if (strlen($sanitized) > (int) $slot['max_bytes']) {
            throw new DomainException('Sanitized SVG exceeds size budget.');
        }

        return [
            'binary' => $sanitized,
            'extension' => 'svg',
            'mime_type' => 'image/svg+xml',
            'file_size_bytes' => strlen($sanitized),
            'width_px' => null,
            'height_px' => null,
            'sha256' => hash('sha256', $sanitized),
        ];
    }

    private function inspectAndPruneSvgNode(DOMNode $node): void
    {
        $forbiddenTags = [
            'script', 'foreignobject', 'iframe', 'object', 'embed', 'applet',
            'meta', 'link', 'audio', 'video', 'canvas', 'animate', 'animatemotion',
            'animatetransform', 'set', 'handler', 'listener', 'base', 'form',
            'input', 'button', 'textarea', 'select',
        ];
        $urlAttributes = ['href', 'src', 'action', 'formaction', 'poster', 'data', 'from', 'to', 'values'];

        if ($node instanceof DOMElement) {
            $tag = strtolower($node->localName);
            if (in_array($tag, $forbiddenTags, true)) {
                throw new DomainException("SVG contains forbidden <{$tag}> element.");
            }

            if ($node->hasAttributes()) {
                /** @var DOMAttr $attr */
                foreach ($node->attributes as $attr) {
                    $attrName = strtolower($attr->localName);
                    $attrValue = $attr->value;
                    $compactValue = preg_replace('/[\x00-\x20]+/', '', strtolower($attrValue)) ?? strtolower($attrValue);

                    if ($attrName === 'base' || strtolower($attr->nodeName) === 'xml:base') {
                        throw new DomainException('SVG xml:base attribute is forbidden.');
                    }

                    if (str_starts_with($attrName, 'on')) {
                        throw new DomainException('SVG contains forbidden inline event handler.');
                    }

                    if (
                        str_contains($compactValue, 'javascript:')
                        || str_contains($compactValue, 'vbscript:')
                        || str_contains($compactValue, 'data:text/html')
                        || str_contains($compactValue, 'data:image/svg+xml')
                        || str_contains($compactValue, 'expression(')
                    ) {
                        throw new DomainException('SVG attribute contains forbidden executable URI or expression.');
                    }

                    if (in_array($attrName, $urlAttributes, true)) {
                        $trimmedUrl = trim($attrValue);
                        if ($trimmedUrl !== '' && ! str_starts_with($trimmedUrl, '#')) {
                            throw new DomainException('SVG external or non-fragment resource references are forbidden.');
                        }
                    }

                    if ($attrName === 'style' || str_contains($compactValue, 'url(') || str_contains($attrValue, '\\')) {
                        $this->assertSafeSvgCss($attrValue);
                    }
                }
            }

            if ($tag === 'style') {
                $this->assertSafeSvgCss($node->textContent);
            }
        }

        $children = [];
        for ($child = $node->firstChild; $child !== null; $child = $child->nextSibling) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction) {
                $node->removeChild($child);

                continue;
            }

            if ($child instanceof DOMElement && strtolower($child->localName) === 'metadata') {
                $node->removeChild($child);

                continue;
            }

            $this->inspectAndPruneSvgNode($child);
        }
    }

    private function assertSafeSvgCss(string $css): void
    {
        // Strip CSS comments and decode CSS backslash escapes before inspecting directives and url() targets.
        $normalized = preg_replace('/\/\*.*?\*\//s', '', $css) ?? $css;
        $normalized = preg_replace_callback(
            '/\\\\([0-9a-fA-F]{1,6})\s?/',
            static function (array $matches): string {
                $codepoint = (int) hexdec($matches[1]);
                if ($codepoint <= 0 || $codepoint > 0x10FFFF) {
                    return '';
                }

                return mb_chr($codepoint, 'UTF-8') ?: '';
            },
            $normalized,
        ) ?? $normalized;
        $normalized = preg_replace('/\\\\([^\r\n\f0-9a-fA-F])/', '$1', $normalized) ?? $normalized;

        $compact = preg_replace('/[\x00-\x20]+/', '', strtolower($normalized)) ?? strtolower($normalized);
        if (
            str_contains($compact, '@import')
            || str_contains($compact, 'expression(')
            || str_contains($compact, 'javascript:')
            || str_contains($compact, 'vbscript:')
            || str_contains($compact, 'data:text/html')
            || str_contains($compact, 'data:image/svg+xml')
        ) {
            throw new DomainException('SVG CSS contains forbidden directive or script URI.');
        }

        if (preg_match_all('/url\(\s*([^)]*)\)/i', $normalized, $matches) > 0) {
            foreach ($matches[1] as $rawTarget) {
                $target = trim($rawTarget, " \t\n\r\0\x0B\"'");
                if ($target === '' || ! str_starts_with($target, '#')) {
                    throw new DomainException('SVG external or non-fragment CSS url() references are forbidden.');
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $slot
     * @return array{binary: string, extension: string, mime_type: string, file_size_bytes: int, width_px: ?int, height_px: ?int, sha256: string}
     */
    private function validateIco(string $rawBytes, string $detectedMime, array $slot): array
    {
        if (strlen($rawBytes) < 6 || substr($rawBytes, 0, 4) !== "\x00\x00\x01\x00") {
            throw new DomainException('Invalid ICO file signature.');
        }

        if (! in_array($detectedMime, ['image/x-icon', 'image/vnd.microsoft.icon', 'application/octet-stream'], true)) {
            throw new DomainException("Detected MIME '{$detectedMime}' is invalid for ICO.");
        }

        return [
            'binary' => $rawBytes,
            'extension' => 'ico',
            'mime_type' => 'image/x-icon',
            'file_size_bytes' => strlen($rawBytes),
            'width_px' => 48,
            'height_px' => 48,
            'sha256' => hash('sha256', $rawBytes),
        ];
    }

    /**
     * @param  array<string, mixed>  $slot
     * @return array{binary: string, extension: string, mime_type: string, file_size_bytes: int, width_px: ?int, height_px: ?int, sha256: string}
     */
    private function validateRaster(string $rawBytes, string $detectedMime, array $slot): array
    {
        /** @var list<string> $allowedMimes */
        $allowedMimes = $slot['approved_mimes'];
        if (! in_array($detectedMime, $allowedMimes, true)) {
            throw new DomainException("Detected MIME '{$detectedMime}' is not allowed for slot '{$slot['asset_key']}'.");
        }

        // Verify magic bytes strictly.
        $validMagic = match ($detectedMime) {
            'image/webp' => strlen($rawBytes) >= 12 && substr($rawBytes, 0, 4) === 'RIFF' && substr($rawBytes, 8, 4) === 'WEBP',
            'image/png' => str_starts_with($rawBytes, "\x89PNG\r\n\x1a\n"),
            'image/jpeg' => str_starts_with($rawBytes, "\xFF\xD8\xFF"),
            default => false,
        };
        if (! $validMagic) {
            throw new DomainException("File signature does not match detected MIME '{$detectedMime}'.");
        }

        $info = @getimagesizefromstring($rawBytes);
        if (! is_array($info) || empty($info[0]) || empty($info[1])) {
            throw new DomainException('Corrupted or undecodable raster image.');
        }

        $width = (int) $info[0];
        $height = (int) $info[1];

        if ($width > (int) $slot['max_width'] || $height > (int) $slot['max_height']) {
            throw new DomainException("Image dimensions ({$width}x{$height}) exceed maximum allowed ({$slot['max_width']}x{$slot['max_height']}).");
        }

        if (($width * $height) > self::MAX_DECODED_PIXELS) {
            throw new DomainException('Decompression bomb rejected: decoded pixel count exceeds safety cap.');
        }

        $ratio = $width / max(1, $height);
        $minRatio = (float) ($slot['min_ratio'] ?? 0.4);
        $maxRatio = (float) ($slot['max_ratio'] ?? 5.0);
        if ($ratio < $minRatio || $ratio > $maxRatio) {
            throw new DomainException(sprintf(
                'Image aspect ratio (%.2f) is outside allowed range [%.2f, %.2f] for slot %s.',
                $ratio,
                $minRatio,
                $maxRatio,
                $slot['asset_key'],
            ));
        }

        // Re-encode through GD when available to strip EXIF/XMP/IPTC metadata and verify decodability.
        $cleanBytes = $rawBytes;
        if (function_exists('imagecreatefromstring')) {
            $gd = @imagecreatefromstring($rawBytes);
            if ($gd === false) {
                throw new DomainException('Image decoding failed during server-side verification.');
            }

            ob_start();
            $encoded = false;
            if ($detectedMime === 'image/webp' && function_exists('imagewebp')) {
                imagealphablending($gd, false);
                imagesavealpha($gd, true);
                $encoded = imagewebp($gd, null, 85);
            } elseif ($detectedMime === 'image/png' && function_exists('imagepng')) {
                imagealphablending($gd, false);
                imagesavealpha($gd, true);
                $encoded = imagepng($gd, null, 6);
            } elseif ($detectedMime === 'image/jpeg' && function_exists('imagejpeg')) {
                $encoded = imagejpeg($gd, null, 85);
            }
            $reencoded = ob_get_clean();
            imagedestroy($gd);

            if ($encoded && is_string($reencoded) && $reencoded !== '') {
                $cleanBytes = $reencoded;
            }
        }

        $canonicalExt = match ($detectedMime) {
            'image/webp' => 'webp',
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
        };

        return [
            'binary' => $cleanBytes,
            'extension' => $canonicalExt,
            'mime_type' => $detectedMime,
            'file_size_bytes' => strlen($cleanBytes),
            'width_px' => $width,
            'height_px' => $height,
            'sha256' => hash('sha256', $cleanBytes),
        ];
    }
}
