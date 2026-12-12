<?php

namespace Tests\Unit;

use App\Models\ManualPublicationAccount;
use App\Services\Publishing\PublicationPlatform;
use PHPUnit\Framework\TestCase;

/**
 * The publishing platform list lives in four places (model validation, URL registry,
 * language labels and the manual-publish front end). They must never drift apart,
 * otherwise a platform can be saved but not labeled, or offered but rejected.
 */
class PublicationPlatformRegistryTest extends TestCase
{
    private const DOMESTIC_PLATFORMS = ['toutiao', 'baijiahao', 'sohu', 'netease', 'csdn', 'juejin', 'tencent_cloud'];

    public function test_model_and_url_registry_list_the_same_platforms(): void
    {
        $this->assertSame(PublicationPlatform::keys(), ManualPublicationAccount::PLATFORMS);
        foreach (self::DOMESTIC_PLATFORMS as $platform) {
            $this->assertContains($platform, PublicationPlatform::keys());
            $this->assertNotSame($platform, PublicationPlatform::label($platform), "{$platform} must have a display label");
        }
    }

    public function test_language_labels_cover_every_platform(): void
    {
        foreach (['zh-CN', 'en'] as $locale) {
            $labels = (require dirname(__DIR__, 2)."/resources/lang/{$locale}/admin.php")['manual_publications']['platform'] ?? null;
            $this->assertIsArray($labels, "{$locale} platform labels");
            $this->assertSame(PublicationPlatform::keys(), array_keys($labels), "{$locale} platform labels");
        }
    }

    public function test_manual_publish_front_end_offers_every_platform_in_registry_order(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/public/geo-manual-publish.js');
        $this->assertSame(1, preg_match('/var PLATFORMS = \[(.*?)\];/s', $source, $block));
        preg_match_all("/\\['([a-z_]+)',\\s*'[^']+'\\]/u", $block[1], $matches);
        $this->assertSame(PublicationPlatform::keys(), $matches[1]);
    }
}
