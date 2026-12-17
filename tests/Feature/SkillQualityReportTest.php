<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Project;
use App\Models\SkillExecution;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\ModelUsageRecorder;
use App\Services\Content\PromptTemplateService;
use App\Services\Contracts\AiProvider;
use App\Services\Contracts\KnowledgeRetrieval;
use App\Services\Contracts\SkillRegistry;
use App\Services\DTOs\AiProviderCallResult;
use App\Services\DTOs\SkillBrief;
use App\Services\DTOs\SkillDefinition;
use App\Services\Enums\SkillCategory;
use App\Services\SkillAgent\RenderBridgeService;
use App\Services\SkillAgent\SkillAgentRunnerService;
use App\Services\SkillAgent\SkillAssetLoader;
use App\Services\SkillAgent\SkillAssets;
use App\Services\SkillAgent\SkillChunkFinalizer;
use App\Services\SkillAgent\SkillChunkPlan;
use App\Services\SkillAgent\SkillQualityReporter;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

/**
 * 产出质量报告 · 特征化测试（计划 §7 第 3 步：`SkillAgentRunnerService` 按职责拆小，「质量」那一块）。
 *
 * 与提示词那份同一个套路：拆分**前**先对一组代表性输入取输出 sha256（下表的 FROZEN），
 * 拆分**后**必须逐字一致。质量报告是"这份内容能不能交付"的判据，改一个阈值就可能让
 * 凭空写的报告重新通过质量门（2026-09 页面审计事故的教训），所以用哈希钉死。
 *
 * 另外几条显式断言记录的是**判据本身**：短内容不给长度分、页面技术类必须有实测证据
 * （状态码/抓取规则/页面结构/结构化数据）才算过、JSON 期望与解析结果要进报告。
 */
class SkillQualityReportTest extends TestCase
{
    use RefreshDatabase;

    /** 拆分前实测冻结的指纹（对 report 结果的 json_encode 取 sha256）。 */
    private const FROZEN = [
        'short_json_missing' => 'f798ef88bc12dcdc7f35b86f9ee707a45c3bdec2aa332d4ee35950187617a440',
        'long_plain_ok' => 'fb028fd80a405b7c722b00963909d0eaef210a0568709e4ac9942f1ca0a46aaf',
        'geo_page_with_evidence' => '6b71d6db55570279b32a270b68f97740d0db754d013f78a78aa4228f8cfd81e5',
        'geo_page_without_evidence' => 'c5cb9a9b87af540f171aa3e8fbe9613f02870010b6c88478dad4a197c3a2b610',
    ];

    private function assertFrozen(string $key, array $payload): void
    {
        $this->assertSame(
            self::FROZEN[$key],
            hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE)),
            "{$key}：质量报告内容变了（阈值或被检查项被动过）",
        );
    }

    private function cases(): array
    {
        return [
            'short_json_missing' => [str_repeat('短内容。', 20), SkillCategory::GeoContentProduction, false, true],
            'long_plain_ok' => [str_repeat('这是一段普通内容，用于评分。', 60), SkillCategory::GeoContentProduction, true, false],
            'geo_page_with_evidence' => ["HTTP 200\ncanonical: https://example.test/\nJSON-LD 结构化数据齐备。".str_repeat('审计细节。', 60), SkillCategory::GeoPageTechnical, true, true],
            'geo_page_without_evidence' => [str_repeat('没有技术证据的段落。', 60), SkillCategory::GeoPageTechnical, true, false],
        ];
    }

    public function test_quality_reporter_keeps_its_frozen_reports(): void
    {
        $reporter = app(SkillQualityReporter::class);

        foreach ($this->cases() as $name => [$content, $category, $jsonParsed, $expectsJson]) {
            $payload = $reporter->report($content, $category, $jsonParsed, $expectsJson);
            $this->assertFrozen($name, $payload);
            $this->assertArrayHasKey('passed', $payload);
            $this->assertArrayHasKey('score', $payload);
            $this->assertArrayHasKey('checks', $payload);
        }
    }

    public function test_quality_thresholds_keep_their_meaning(): void
    {
        $reporter = app(SkillQualityReporter::class);

        // 短内容不给长度分，也不该因为"看着还行"就给高分。
        $this->assertSame(50, $reporter->evaluateQuality('短', SkillCategory::GeoContentProduction));
        $this->assertSame(70, $reporter->evaluateQuality(str_repeat('长内容。', 400), SkillCategory::GeoContentProduction));
        $this->assertSame(
            65,
            $reporter->evaluateQuality('HTTP 200 canonical sitemap'.str_repeat('细节。', 200), SkillCategory::GeoPageTechnical),
        );

        // 页面技术类：没有实测证据的检查项必须判 false（这条是 2026-09 事故的直接产物）。
        $withEvidence = $reporter->report("HTTP 200\ncanonical: https://example.test/\nJSON-LD 结构化数据齐备。".str_repeat('细节。', 60), SkillCategory::GeoPageTechnical, true, true);
        $evidenceCheck = collect($withEvidence['checks'])->firstWhere('name', '页面实测证据');
        $this->assertNotNull($evidenceCheck);
        $this->assertTrue($evidenceCheck['passed']);

        $withoutEvidence = $reporter->report(str_repeat('没有技术证据的段落。', 60), SkillCategory::GeoPageTechnical, true, false);
        $evidenceCheck = collect($withoutEvidence['checks'])->firstWhere('name', '页面实测证据');
        $this->assertNotNull($evidenceCheck);
        $this->assertFalse($evidenceCheck['passed'], '没有实测证据时不能判通过');

        // JSON 期望与解析结果都要进报告：期望 JSON 却没解析出来时必须出现「未检测到有效 JSON」。
        $jsonCheck = collect($reporter->report(...$this->cases()['short_json_missing'])['checks'])
            ->firstWhere('name', 'JSON 解析');
        $this->assertNotNull($jsonCheck);
        $this->assertFalse($jsonCheck['passed']);
        $this->assertSame('未检测到有效 JSON', $jsonCheck['note'] ?? null);
    }

    public function test_content_source_check_accepts_traceable_links_but_not_bare_percentages(): void
    {
        $reporter = app(SkillQualityReporter::class);
        $withSource = $reporter->report(
            "# 产品说明\n\n官网来源：https://scholarclue.com/download.html",
            SkillCategory::GeoContentProduction,
            false,
            false,
        );
        $unsupportedMetric = $reporter->report(
            "# 产品说明\n\nAI 引用率提升 30%，没有来源。",
            SkillCategory::GeoContentProduction,
            false,
            false,
        );

        $this->assertTrue(collect($withSource['checks'])->firstWhere('name', '数据引用')['passed']);
        $this->assertFalse(collect($unsupportedMetric['checks'])->firstWhere('name', '数据引用')['passed']);
    }

    public function test_geo_research_checks_structured_coverage_instead_of_requiring_fabricated_urls(): void
    {
        $reporter = app(SkillQualityReporter::class);
        $structuredResearch = "# 意图挖掘\n\n| 关键词 | 意图 |\n| --- | --- |\n| 文献工具 | 选型 |\n| 统计软件 | 对比 |";
        $report = $reporter->report($structuredResearch, SkillCategory::GeoResearch, false, false);
        $check = collect($report['checks'])->firstWhere('name', '研究结构覆盖');
        $this->assertNotNull($check);
        $this->assertTrue($check['passed']);
        $this->assertNull(collect($report['checks'])->firstWhere('name', '数据引用'));

        $unstructured = $reporter->report('一行没有结构的草稿。', SkillCategory::GeoResearch, false, false);
        $this->assertFalse(collect($unstructured['checks'])->firstWhere('name', '研究结构覆盖')['passed']);
    }

    /** 服务侧同样可见（两个调用点 + 评分调用都走转发方法）。 */
    public function test_service_quality_entry_points_are_unchanged(): void
    {
        $service = app(SkillAgentRunnerService::class);
        $ref = new \ReflectionClass($service);

        $report = $ref->getMethod('buildQualityReport');
        $report->setAccessible(true);
        [$content, $category, $jsonParsed, $expectsJson] = $this->cases()['geo_page_with_evidence'];
        $this->assertFrozen('geo_page_with_evidence', $report->invoke($service, $content, $category, $jsonParsed, $expectsJson));

        $evaluate = $ref->getMethod('evaluateQuality');
        $evaluate->setAccessible(true);
        $this->assertSame(50, $evaluate->invoke($service, '短', SkillCategory::GeoContentProduction));
    }

    public function test_content_skills_attach_readonly_geo_readiness_and_preserve_explainer_blocking_gates(): void
    {
        $tenant = Tenant::query()->create([
            'subdomain' => 'qr-readiness',
            'name' => 'QR Readiness',
            'plan' => 'points',
            'status' => 'active',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'qr-readiness@example.com',
            'phone' => FixtureIdentity::phone('qr-readiness'),
            'role' => 'admin',
        ]);
        TenantContext::set($tenant);
        $project = Project::query()->create([
            'owner_id' => $user->id,
            'name' => 'Readiness Project',
            'brand_name' => '青松数科',
        ]);

        try {
            $comparisonOutput = "# 2026 私有化知识库对比：青松数科 vs 传统维基\n\n"
                ."青松数科是一款支持免容器自部署的企业知识协同平台，内置 8 类细粒度权限角色与多工作区隔离机制，适用于 10–500 人研发与交付团队构建可审计知识底座。\n\n"
                ."## 核心能力对比是什么？\n\n"
                ."| 对比维度 | 青松数科 | 传统维基 |\n"
                ."| --- | --- | --- |\n"
                ."| 部署耗时 | 15 分钟完成单机初始化 | 约 2 天配置数据库与插件 |\n"
                ."| 租户隔离 | 原生多工作区硬隔离 | 需二次开发插件 |\n\n"
                ."## 选型实施有哪些步骤？\n\n"
                ."1. 梳理团队现有文档目录与敏感级别。\n"
                ."2. 在测试环境导入 20 篇高频问答核验检索命中率。\n"
                ."3. 配置审批流并按版本归档正式知识条目。\n\n"
                ."## 补充说明与参考来源\n\n"
                ."本节为内部核验附录，不应写入文章库正文。\n";

            $provider = $this->createMock(AiProvider::class);
            $provider->method('generate')->willReturn(new AiProviderCallResult(
                success: true,
                content: $comparisonOutput,
                provider: 'mock',
                model: 'mock-model',
                promptTokens: 200,
                completionTokens: 300,
                totalTokens: 500,
                finishReason: 'stop',
            ));

            $loader = $this->createMock(SkillAssetLoader::class);
            $loader->method('loadAll')->willReturn(new SkillAssets(
                skillId: 'yao-geo-comparison-builder',
                skillMd: '# Comparison Skill',
                references: [],
                renderScript: null,
                exampleJsonSchema: null,
                hasAssets: true,
            ));

            $bridge = $this->createMock(RenderBridgeService::class);
            $bridge->method('hasRenderScript')->willReturn(false);

            $runner = new SkillAgentRunnerService(
                app(SkillRegistry::class),
                $provider,
                $this->createMock(KnowledgeRetrieval::class),
                $loader,
                $bridge,
                app(PromptTemplateService::class),
                app(ModelUsageRecorder::class),
            );

            $compExec = SkillExecution::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'user_id' => $user->id,
                'skill_id' => 'yao-geo-comparison-builder',
                'skill_name' => '品牌对比文章',
                'category' => SkillCategory::GeoContentProduction->value,
                'stage_index' => 1,
                'status' => 'running',
                'execution_mode' => 'sync',
                'input_data' => [],
            ]);

            $comparisonResult = $runner->execute(new SkillBrief(
                skillId: 'yao-geo-comparison-builder',
                projectId: $project->id,
                userId: $user->id,
                fields: ['product_a' => '青松数科', 'product_b' => '传统维基'],
                executionId: $compExec->id,
            ));

            $this->assertTrue($comparisonResult->success, (string) $comparisonResult->errorMessage);
            $this->assertIsArray($comparisonResult->qualityReport);
            $this->assertIsArray($comparisonResult->qualityReport['geo_readiness'] ?? null);
            $this->assertTrue($comparisonResult->qualityReport['geo_readiness']['read_only']);
            $this->assertGreaterThan(0, $comparisonResult->qualityReport['geo_readiness']['overall_score']);
            $this->assertArrayHasKey('dimensions', $comparisonResult->qualityReport['geo_readiness']);
            $this->assertArrayHasKey('evidence_blocks_completed', $comparisonResult->qualityReport['geo_readiness']);

            // 创建进文章库的正文已剥离「补充说明与参考来源」附录
            $articleId = $comparisonResult->intermediateData['article_id'] ?? null;
            $this->assertNotNull($articleId);
            $savedArticle = Article::query()->findOrFail($articleId);
            $this->assertStringNotContainsString('本节为内部核验附录', (string) $savedArticle->body_markdown);

            // 分段收尾路径（SkillChunkFinalizer）同样附挂只读 geo_readiness
            $chunkPlan = new SkillChunkPlan;
            $specs = [['key' => 'sec_main', 'label' => '对比正文', 'format' => 'markdown', 'fields' => ['sec_main']]];
            $state = $chunkPlan->newChunkState($specs, '', microtime(true));
            $state['pending'] = [];
            $state['call_count'] = 1;
            $state['token_sum'] = 320;
            $state['chunk_outputs']['sec_main'] = ['sec_main' => $comparisonOutput];
            $state['merged']['sec_main'] = $comparisonOutput;
            $state['chunk_meta']['sec_main'] = ['complete' => true];

            $chunkResult = app(SkillChunkFinalizer::class)->finish(
                $state,
                new SkillDefinition(
                    id: 'yao-geo-ranking-article-builder',
                    name: '榜单文章',
                    category: SkillCategory::GeoContentProduction,
                    maturity: 'stable',
                    requiresWeb: false,
                    stageIndex: 1,
                    description: '',
                ),
                new SkillAssets('yao-geo-ranking-article-builder', '# Ranking', [], null, null, true),
                new SkillBrief('yao-geo-ranking-article-builder', $project->id, $user->id, ['topic' => '知识库盘点']),
                (string) $tenant->id,
                null,
            );
            $this->assertTrue($chunkResult->success);
            $this->assertIsArray($chunkResult->qualityReport['geo_readiness'] ?? null);
            $this->assertTrue($chunkResult->qualityReport['geo_readiness']['read_only']);

            // 严格红线：explainer 字数不足 2000 字时，即使附挂了 geo_readiness 也绝不放宽 passed=false / blocking=true 门禁
            $articleCountBefore = Article::query()->count();
            $coreAnswer95 = str_repeat('核', 95);
            $shortExplainerMd = "# 什么是企业知识库\n\n{$coreAnswer95}\n\n## 一、核心定义\n\n".str_repeat('企业知识库用于统一管理结构化文档与权限。', 20);

            $explainerProvider = $this->createMock(AiProvider::class);
            $explainerProvider->method('generate')->willReturn(new AiProviderCallResult(
                success: true,
                content: $shortExplainerMd,
                provider: 'mock',
                model: 'mock-model',
                promptTokens: 100,
                completionTokens: 200,
                totalTokens: 300,
                finishReason: 'stop',
            ));
            $explainerLoader = $this->createMock(SkillAssetLoader::class);
            $explainerLoader->method('loadAll')->willReturn(new SkillAssets(
                skillId: 'yao-geo-explainer-builder',
                skillMd: '# Explainer Skill',
                references: [],
                renderScript: null,
                exampleJsonSchema: null,
                hasAssets: true,
            ));

            $explainerRunner = new SkillAgentRunnerService(
                app(SkillRegistry::class),
                $explainerProvider,
                $this->createMock(KnowledgeRetrieval::class),
                $explainerLoader,
                $bridge,
                app(PromptTemplateService::class),
                app(ModelUsageRecorder::class),
            );

            $expExec = SkillExecution::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'user_id' => $user->id,
                'skill_id' => 'yao-geo-explainer-builder',
                'skill_name' => '解释型文章',
                'category' => SkillCategory::GeoContentProduction->value,
                'stage_index' => 1,
                'status' => 'running',
                'execution_mode' => 'sync',
                'input_data' => [],
            ]);

            $blockedResult = $explainerRunner->execute(new SkillBrief(
                skillId: 'yao-geo-explainer-builder',
                projectId: $project->id,
                userId: $user->id,
                fields: ['topic' => '企业知识库定义'],
                executionId: $expExec->id,
            ));

            $this->assertFalse($blockedResult->success, 'explainer 低于 2000 字必须维持阻断失败');
            $this->assertFalse($blockedResult->qualityReport['passed']);
            $this->assertTrue($blockedResult->qualityReport['blocking']);
            $this->assertIsArray($blockedResult->qualityReport['geo_readiness'] ?? null);
            $this->assertSame($articleCountBefore, Article::query()->count(), '阻断失败不得创建文章');
        } finally {
            TenantContext::forget();
        }
    }
}
