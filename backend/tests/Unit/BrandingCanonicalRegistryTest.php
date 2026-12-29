<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Branding\Services\BrandingAssetRegistry;
use PHPUnit\Framework\TestCase;

final class BrandingCanonicalRegistryTest extends TestCase
{
    public function test_only_canonical_packaged_assets_are_advertised(): void
    {
        $slots = BrandingAssetRegistry::slots();
        $this->assertCount(30, $slots);

        $filenames = array_column($slots, 'canonical_filename');
        $this->assertCount(30, array_unique($filenames));

        foreach ($slots as $key => $slot) {
            $this->assertSame($key, $slot['asset_key']);
            $this->assertArrayHasKey('legacy_filename', $slot);
            $this->assertNull($slot['legacy_filename']);
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+\.(svg|png|webp|ico)$/', $slot['canonical_filename']);
        }
    }
}
