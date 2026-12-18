<?php

namespace Tests\Unit;

use App\Services\SiteAudit\JsonLdConsistencyAnalyzer;
use PHPUnit\Framework\TestCase;

class JsonLdConsistencyAnalyzerTest extends TestCase
{
    private JsonLdConsistencyAnalyzer $analyzer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->analyzer = new JsonLdConsistencyAnalyzer;
    }

    public function test_exact_confirmed_lowercase_brand_name_is_not_misflagged_as_username_stub(): void
    {
        $result = $this->analyzer->analyze(
            extractedFacts: $this->organizationExtractedFacts('yanji', 'yanji content workbench'),
            finalUrl: 'https://yanji.example.com/',
            resolvedCanonicalUrl: 'https://yanji.example.com/',
            projectContext: [
                'brand_name' => 'yanji',
                'brand_url' => 'https://yanji.example.com',
            ],
        );

        $conflictCodes = array_filter(array_column($result['fact_conflicts'], 'code'));
        $this->assertNotContains(
            'organization_username_stub',
            $conflictCodes,
            '与项目已确认品牌名精确一致的合法全小写品牌名（如 yanji）不得误判为个人账号 handle',
        );
        $this->assertSame([], $result['fact_conflicts']);
        $this->assertSame('consistent', $result['status']);
    }

    public function test_at_handle_and_unconfirmed_lowercase_handles_are_flagged_as_organization_username_stub(): void
    {
        // 1) @handle 即使去掉 @ 与品牌同名，仍始终报 organization_username_stub
        $atHandleResult = $this->analyzer->analyze(
            extractedFacts: $this->organizationExtractedFacts('@yanji', '@yanji official page'),
            finalUrl: 'https://yanji.example.com/',
            resolvedCanonicalUrl: 'https://yanji.example.com/',
            projectContext: [
                'brand_name' => '@yanji',
                'brand_url' => 'https://yanji.example.com',
            ],
        );
        $this->assertContains(
            'organization_username_stub',
            array_filter(array_column($atHandleResult['fact_conflicts'], 'code')),
            '@handle 形式必须始终拦截为 organization_username_stub',
        );

        // 2) 未在项目确认品牌中精确匹配的陌生全小写 handle（即便出现在页面可见文本中）仍报 organization_username_stub
        $unmatchedLowerResult = $this->analyzer->analyze(
            extractedFacts: $this->organizationExtractedFacts('alice_dev99', 'alice_dev99 technical notes'),
            finalUrl: 'https://yanji.example.com/',
            resolvedCanonicalUrl: 'https://yanji.example.com/',
            projectContext: [
                'brand_name' => 'yanji',
                'brand_url' => 'https://yanji.example.com',
            ],
        );
        $this->assertContains(
            'organization_username_stub',
            array_filter(array_column($unmatchedLowerResult['fact_conflicts'], 'code')),
            '与项目确认品牌名不精确匹配的陌生全小写短串仍须拦截',
        );

        // 3) 项目未配置 brand_name 时的全小写 handle 仍报 organization_username_stub
        $emptyBrandResult = $this->analyzer->analyze(
            extractedFacts: $this->organizationExtractedFacts('bob_coder', 'bob_coder home'),
            finalUrl: 'https://bob.example.com/',
            resolvedCanonicalUrl: 'https://bob.example.com/',
            projectContext: [],
        );
        $this->assertContains(
            'organization_username_stub',
            array_filter(array_column($emptyBrandResult['fact_conflicts'], 'code')),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function organizationExtractedFacts(string $orgName, string $visibleTitle): array
    {
        return [
            'lang' => 'en',
            'head' => [
                'title' => $visibleTitle,
                'meta_description' => 'Official overview page.',
                'og' => [
                    'og:title' => $visibleTitle,
                    'og:site_name' => $orgName,
                ],
            ],
            'heading_outline' => [
                'h1_texts' => [$visibleTitle],
            ],
            'visible_prose_text' => $visibleTitle.' documentation and guides.',
            'landmarks' => ['has_article' => false],
            'json_ld_blocks_detail' => [
                [
                    'block_index' => 1,
                    'valid_json' => true,
                    'decoded' => [
                        '@context' => 'https://schema.org',
                        '@type' => 'Organization',
                        'name' => $orgName,
                        'url' => 'https://yanji.example.com/',
                    ],
                ],
            ],
        ];
    }
}
