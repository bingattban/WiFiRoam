<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Routers\Services\SafeHotspotPatchEngine;
use DomainException;
use PHPUnit\Framework\TestCase;

class SafeHotspotPatchEngineTest extends TestCase
{
    public function test_patch_ignores_example_markup_and_preserves_original_bytes(): void
    {
        $engine = new SafeHotspotPatchEngine;
        $snippet = $engine->renderManagedButtonSnippet([], [], 'test-v1');
        $original = "<html><head><script>var example = '<body><form></form></body>';</script></head>\r\n"
            ."<body data-note=\">\"><!-- <form></form> --><form-x title=\"<form>fake</form>\"></form-x><form>Local login</form>\r\n</body></html>";

        foreach (SafeHotspotPatchEngine::QUALIFIED_ANCHORS as $anchor) {
            $patched = $engine->applyManagedButtonPatch($original, $snippet, $anchor);
            $this->assertSame(1, substr_count($patched, SafeHotspotPatchEngine::MARKER_START));
            $this->assertSame($original, $engine->removeManagedButton($patched));
            $this->assertSame($patched, $engine->applyManagedButtonPatch($patched, $snippet, $anchor));
        }

        $beforeForm = $engine->applyManagedButtonPatch($original, $snippet, 'BEFORE_FIRST_FORM');
        $this->assertStringContainsString("</form-x>\n".$snippet."\n<form>Local login", $beforeForm);
    }

    public function test_missing_form_anchor_cannot_silently_append_to_original(): void
    {
        $engine = new SafeHotspotPatchEngine;
        $snippet = $engine->renderManagedButtonSnippet([], [], 'test-v1');

        $this->expectException(DomainException::class);
        $engine->applyManagedButtonPatch('<html><body>No local form</body></html>', $snippet, 'BEFORE_FIRST_FORM');
    }

    public function test_incomplete_marker_cannot_be_removed_or_duplicated(): void
    {
        $engine = new SafeHotspotPatchEngine;
        $this->expectException(DomainException::class);
        $engine->removeManagedButton('<html><body>'.SafeHotspotPatchEngine::MARKER_START.'</body></html>');
    }

    public function test_marker_inside_script_cannot_erase_original_content(): void
    {
        $engine = new SafeHotspotPatchEngine;
        $snippet = $engine->renderManagedButtonSnippet([], [], 'test-v1');

        $this->expectException(DomainException::class);
        $engine->removeManagedButton("<html><body><script>var example = `\n".$snippet."\n`;</script></body></html>");
    }

    public function test_duplicate_managed_markers_are_not_silently_erased(): void
    {
        $engine = new SafeHotspotPatchEngine;
        $snippet = $engine->renderManagedButtonSnippet([], [], 'test-v1');

        $this->expectException(DomainException::class);
        $engine->removeManagedButton($snippet."\n".$snippet);
    }

    public function test_standalone_unified_page_enforces_zero_cdn_csp_and_dst_sanitization(): void
    {
        $engine = new SafeHotspotPatchEngine;
        $html = $engine->renderStandaloneUnifiedPage([], [], 'test-v1');

        $this->assertStringContainsString(
            '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; script-src \'unsafe-inline\'; img-src \'self\' data:; form-action \'self\' http: https:; base-uri \'none\'" />',
            $html
        );
        $this->assertStringContainsString("var d = f.elements['dst'];", $html);
        $this->assertStringContainsString('!/^https?:/i.test(dstVal)', $html);
        $this->assertStringNotContainsString('http://', $html);
        $this->assertStringNotContainsString('https://', $html);
    }
}
