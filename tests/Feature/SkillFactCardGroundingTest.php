<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\SkillExecution;
use App\Models\SkillExecutionRelay;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\ModelUsageRecorder;
use App\Services\Content\ContentPipelineService;
use App\Services\Content\PromptTemplateService;
use App\Services\Contracts\AiProvider;
use App\Services\Contracts\KnowledgeRetrieval;
use App\Services\Contracts\SkillRegistry;
use App\Services\DTOs\AiProviderCallResult;
use App\Services\DTOs\ContentBrief;
use App\Services\DTOs\SkillBrief;
use App\Services\Enums\SkillCategory;
use App\Services\Geo\ProjectContentEntityProfileService;
use App\Services\Geo\ProjectWritingGroundTruthBuilder;
use App\Services\SkillAgent\RenderBridgeService;
use App\Services\SkillAgent\SkillAgentRunnerService;
use App\Services\SkillAgent\SkillAssetLoader;
use App\Services\SkillAgent\SkillAssets;
use App\Services\SkillAgent\SkillPromptBuilder;
use App\Services\SkillAgent\SkillRunPreparer;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

class SkillFactCardGroundingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'geo.skills_repo_path' => '',
            'geo.skill_overlay_path' => base_path('skill-overlays'),
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_active_fact_cards_enter_all_four_writing_skills_while_inactive_or_foreign_cards_never_leak(): void
    {
        [$tenantA, $userA, $projectA] = $this->seedTenantProject('tenant-a', '青松数科');
        [, , $otherProjectInTenantA] = $this->seedTenantProjectForExistingTenant($tenantA, $userA, '赤峰工业');
        [$tenantB, $userB, $projectB] = $this->seedTenantProject('tenant-b', '海岳智能');

        // 1. 当前项目有效 approved 第三方证据事实卡（必须注入）
        ProjectBrandFactCard::create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $userA->id,
            'fact_type' => 'pricing',
            'subject' => '青松数科企业版',
            'predicate' => '标准年费定价',
            'fact_value' => '19800 元/年（支持私有化部署）',
            'numeric_value' => 19800,
            'unit' => '元/年',
            'aliases' => ['青松企业版'],
            'forbidden_claims' => ['永久免费无限制', '承诺 100% 霸榜收录'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
            'evidence_url' => 'https://example.com/pricing-audit',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'effective_from' => now()->subDays(10)->format('Y-m-d'),
            'expires_at' => now()->addDays(60)->format('Y-m-d'),
        ]);

        // 2. 当前项目 draft 草稿事实卡（绝不注入）
        ProjectBrandFactCard::create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $userA->id,
            'fact_type' => 'metric_claim',
            'subject' => '青松草稿指标',
            'predicate' => '未审草稿转化率',
            'fact_value' => 'DRAFT_SECRET_98765',
            'forbidden_claims' => ['DRAFT_FORBIDDEN_LEAK'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_NONE,
            'review_status' => ProjectBrandFactCard::REVIEW_DRAFT,
        ]);

        // 3. 当前项目已过期 approved 事实卡（绝不注入）
        ProjectBrandFactCard::create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $userA->id,
            'fact_type' => 'pricing',
            'subject' => '青松旧促销价',
            'predicate' => '历史限时价',
            'fact_value' => 'EXPIRED_SECRET_2022',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://example.com/old-promo',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'expires_at' => now()->subDays(2)->format('Y-m-d'),
        ]);

        // 4. 当前项目 needs_revalidation 待复核事实卡（绝不注入）
        ProjectBrandFactCard::create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $userA->id,
            'fact_type' => 'qualification',
            'subject' => '青松旧证书',
            'predicate' => '待复核资质',
            'fact_value' => 'REVALIDATE_SECRET_555',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://example.com/cert',
            'review_status' => ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION,
        ]);

        // 5. 当前项目绑定知识文档已删除的 approved 卡（hasValidEvidence=false，绝不注入）
        ProjectBrandFactCard::create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $userA->id,
            'fact_type' => 'product_scope',
            'subject' => '失效源文档事实',
            'predicate' => '范围',
            'fact_value' => 'DELETED_DOC_SECRET_404',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_document_id' => null,
            'evidence_source_status' => ProjectBrandFactCard::SOURCE_STATUS_DELETED,
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
        ]);

        // 6. 同租户其他项目 approved 事实卡（跨项目绝不注入）
        ProjectBrandFactCard::create([
            'tenant_id' => $tenantA->id,
            'project_id' => $otherProjectInTenantA->id,
            'created_by' => $userA->id,
            'fact_type' => 'official_website',
            'subject' => '赤峰工业',
            'predicate' => '官网',
            'fact_value' => 'CROSS_PROJECT_SECRET_777',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
            'evidence_url' => 'https://example.com/chifeng',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
        ]);

        // 7. 跨租户 approved 事实卡（跨租户绝不注入）
        TenantContext::set($tenantB);
        ProjectBrandFactCard::create([
            'tenant_id' => $tenantB->id,
            'project_id' => $projectB->id,
            'created_by' => $userB->id,
            'fact_type' => 'official_website',
            'subject' => '海岳智能',
            'predicate' => '官网',
            'fact_value' => 'CROSS_TENANT_SECRET_999',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
            'evidence_url' => 'https://example.com/haiyue',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
        ]);

        TenantContext::set($tenantA);

        $article = Article::create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'title' => '待优化旧稿',
            'slug' => 'old-draft-for-refiner',
            'body_markdown' => "# 待优化旧稿\n\n这里是需要精修的旧文章正文，长度超过四十字符。",
            'status' => 'draft',
            'source_type' => 'draft',
        ]);

        $preparer = app(SkillRunPreparer::class);
        $builder = app(SkillPromptBuilder::class);

        $writingSkills = [
            'yao-geo-explainer-builder' => ['topic' => '私有化知识库选型指南'],
            'yao-geo-comparison-builder' => ['product_a' => '青松数科', 'product_b' => '传统方案'],
            'yao-geo-ranking-article-builder' => ['topic' => '企业知识工作台盘点'],
            'yao-geo-content-refiner' => ['article_id' => $article->id],
        ];

        foreach ($writingSkills as $skillId => $fields) {
            $brief = new SkillBrief(
                skillId: $skillId,
                projectId: $projectA->id,
                userId: $userA->id,
                fields: $fields,
            );

            $prepared = $preparer->prepare($brief);
            $userPrompt = $prepared['userPrompt'];
            $snapshot = $prepared['groundTruthSnapshot'] ?? null;

            $this->assertIsArray($snapshot, "{$skillId} 必须组装 groundTruthSnapshot");
            $this->assertStringContainsString('## 项目已审批品牌事实卡（写作真值基线，严禁违背）', $userPrompt, $skillId);
            $this->assertStringContainsString('19800 元/年（支持私有化部署）', $userPrompt, $skillId);
            $this->assertStringContainsString('永久免费无限制', $userPrompt, $skillId);
            $this->assertStringContainsString('承诺 100% 霸榜收录', $userPrompt, $skillId);
            $this->assertStringContainsString('### 通用 GEO 实证写作与反幻觉纪律', $userPrompt, $skillId);
            $this->assertStringContainsString('FAQ 字数占比 <= 25%', $userPrompt, $skillId);
            // 未配置引语时处于 L3，显式禁止编造发言人
            $this->assertStringContainsString('L3', $userPrompt, $skillId);
            $this->assertStringContainsString('严禁编造', $userPrompt, $skillId);

            // 所有非生效、跨项目、跨租户卡片内容一字不得泄入
            foreach ([
                'DRAFT_SECRET_98765',
                'DRAFT_FORBIDDEN_LEAK',
                'EXPIRED_SECRET_2022',
                'REVALIDATE_SECRET_555',
                'DELETED_DOC_SECRET_404',
                'CROSS_PROJECT_SECRET_777',
                'CROSS_TENANT_SECRET_999',
            ] as $forbiddenLeak) {
                $this->assertStringNotContainsString($forbiddenLeak, $userPrompt, "{$skillId} 泄露了非生效或越界卡片 {$forbiddenLeak}");
            }

            // 同步验证 fallbackUserPrompt 与 chunkUserPrompt 三条路径一致注入
            $fallbackPrompt = $builder->fallbackUserPrompt($skillId, $brief, '', '', $snapshot);
            $this->assertStringContainsString('19800 元/年（支持私有化部署）', $fallbackPrompt, "{$skillId} fallback 路径漏注入事实卡");
            $this->assertStringContainsString('### 通用 GEO 实证写作与反幻觉纪律', $fallbackPrompt, "{$skillId} fallback 路径漏注入反幻觉纪律");

            $chunkPrompt = $builder->chunkUserPrompt(
                $prepared['assets'],
                $brief,
                '',
                ['key' => 'article_core', 'label' => '正文', 'format' => 'json', 'fields' => ['title', 'core_answer']],
                '',
                null,
                $snapshot,
            );
            $this->assertStringContainsString('19800 元/年（支持私有化部署）', $chunkPrompt, "{$skillId} chunk 路径漏注入事实卡");
            $this->assertStringContainsString('### 通用 GEO 实证写作与反幻觉纪律', $chunkPrompt, "{$skillId} chunk 路径漏注入反幻觉纪律");
        }
    }

    public function test_entity_profile_l1_l2_quotes_and_global_market_switch_thresholds_and_platforms(): void
    {
        [$tenant, $user, $project] = $this->seedTenantProject('global-quote-tenant', 'QingSong Cloud');
        TenantContext::set($tenant);

        app(ProjectContentEntityProfileService::class)->save($project, [
            'legal_name' => 'QingSong Digital Technology Co., Ltd.',
            'alternate_names' => ['QingSong GEO'],
            'canonical_base_url' => 'https://example.com',
            'official_same_as' => ['https://github.com/example/qingsong'],
            'pricing_summary' => 'USD 299/year self-hosted license',
            'target_market' => 'global',
            'contact_point' => [
                'name' => 'Global Support',
                'email' => 'support@example.com',
            ],
            'attributed_quotes' => [
                [
                    'speaker' => 'Lin Wei',
                    'role' => 'Chief Architect',
                    'organization' => 'QingSong Cloud',
                    'quote' => 'Deterministic schema and verified fact cards cut citation drift across answer engines.',
                    'verification_tier' => 'L1_verified',
                    'source_url' => 'https://example.com/blog/architecture',
                ],
                [
                    'speaker' => 'Sara Chen',
                    'role' => 'VP of Product',
                    'organization' => 'Northwind Labs',
                    'quote' => 'Self-hosted deployment simplified our internal compliance review.',
                    'verification_tier' => 'L2_draft_pending_confirm',
                ],
            ],
        ], $user->id);

        $brief = new SkillBrief(
            skillId: 'yao-geo-comparison-builder',
            projectId: $project->id,
            userId: $user->id,
            fields: [
                'product_a' => 'QingSong Cloud',
                'product_b' => 'Legacy Wiki',
            ],
        );

        $prepared = app(SkillRunPreparer::class)->prepare($brief);
        $prompt = $prepared['userPrompt'];

        $this->assertStringContainsString('QingSong Digital Technology Co., Ltd.', $prompt);
        $this->assertStringContainsString('USD 299/year self-hosted license', $prompt);
        $this->assertStringContainsString('[L1_verified 已核实可直引] Lin Wei / Chief Architect / QingSong Cloud', $prompt);
        $this->assertStringContainsString('Deterministic schema and verified fact cards cut citation drift across answer engines.', $prompt);
        $this->assertStringContainsString('[L2_draft_pending_confirm 待确认引语', $prompt);
        $this->assertStringContainsString('Sara Chen / VP of Product / Northwind Labs', $prompt);

        // target_market=global 切到英文词数阈值与海外生成式引擎指引
        $this->assertStringContainsString('40–64 chars', $prompt);
        $this->assertStringContainsString('150–250 words', $prompt);
        $this->assertStringContainsString('ChatGPT Search', $prompt);
        $this->assertStringContainsString('Perplexity', $prompt);
        $this->assertStringContainsString('Google AI Overviews', $prompt);
        $this->assertStringContainsString('Claude', $prompt);
    }

    public function test_relay_execution_persists_ground_truth_snapshot_and_every_chunk_receives_identical_baseline(): void
    {
        config([
            'geo.analysis_chunked' => true,
            'geo.chunk_strict' => false,
            'geo.chunk_recovery_max_calls' => 0,
        ]);

        [$tenant, $user, $project] = $this->seedTenantProject('relay-gt-tenant', '云帆智造');
        TenantContext::set($tenant);

        $card = ProjectBrandFactCard::create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $user->id,
            'fact_type' => 'product_scope',
            'subject' => '云帆智造 MES',
            'predicate' => '标准实施周期',
            'fact_value' => '冻结前原始周期：14 个工作日上线',
            'forbidden_claims' => ['零配置当天全厂上线'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
            'evidence_url' => 'https://example.com/mes-delivery',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
        ]);

        $execution = SkillExecution::create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'user_id' => $user->id,
            'skill_id' => 'yao-geo-explainer-builder',
            'skill_name' => '解释型文章',
            'category' => SkillCategory::GeoContentProduction->value,
            'stage_index' => 1,
            'status' => 'running',
            'execution_mode' => 'async',
            'input_data' => ['topic' => '离散制造 MES 实施周期拆解'],
            'started_at' => now(),
        ]);

        $capturedPrompts = [];
        $mockAi = $this->createMock(AiProvider::class);
        $mockAi->method('generate')->willReturnCallback(function (string $prompt) use (&$capturedPrompts): AiProviderCallResult {
            $capturedPrompts[] = $prompt;

            return new AiProviderCallResult(
                success: true,
                content: json_encode(['title' => '测试分段输出', 'topic' => 'MES', 'target_brand' => '云帆智造', 'target_audience' => '制造总监', 'use_case' => '选型'], JSON_UNESCAPED_UNICODE),
                provider: 'mock',
                model: 'mock-model',
                promptTokens: 100,
                completionTokens: 80,
                totalTokens: 180,
                finishReason: 'stop',
            );
        });

        $stubAssets = new SkillAssets(
            'yao-geo-explainer-builder',
            '# 解释型文章方法论',
            [],
            '/skills/render_yao_geo_explainer_builder.py',
            '{"title":"示例"}',
            true,
        );
        $mockAssetLoader = $this->createMock(SkillAssetLoader::class);
        $mockAssetLoader->method('loadAll')->willReturn($stubAssets);

        $mockRenderBridge = $this->createMock(RenderBridgeService::class);
        $mockRenderBridge->method('hasRenderScript')->willReturn(true);

        $runner = new SkillAgentRunnerService(
            app(SkillRegistry::class),
            $mockAi,
            $this->createMock(KnowledgeRetrieval::class),
            $mockAssetLoader,
            $mockRenderBridge,
            app(PromptTemplateService::class),
            app(ModelUsageRecorder::class),
        );

        $brief = new SkillBrief(
            skillId: 'yao-geo-explainer-builder',
            projectId: $project->id,
            userId: $user->id,
            fields: ['topic' => '离散制造 MES 实施周期拆解'],
            executionId: $execution->id,
        );

        $progress0 = $runner->beginRelay($brief);
        $this->assertNotNull($progress0);

        $relayRow = SkillExecutionRelay::where('skill_execution_id', $execution->id)->firstOrFail();
        $this->assertIsArray($relayRow->state['ground_truth_snapshot'] ?? null);
        $this->assertSame(
            '冻结前原始周期：14 个工作日上线',
            $relayRow->state['ground_truth_snapshot']['active_fact_cards'][0]['fact_value'] ?? null,
        );

        // 第 1 段执行
        $runner->advanceRelay($brief);

        // 模拟接力中途有人在数据库篡改/撤回了事实卡并新增了另一张卡
        $card->update([
            'fact_value' => '中途漂移新周期：99 个工作日',
        ]);
        ProjectBrandFactCard::create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $user->id,
            'fact_type' => 'pricing',
            'subject' => '中途插入新卡',
            'predicate' => '价格',
            'fact_value' => 'MID_RELAY_DRIFT_CARD',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
            'evidence_url' => 'https://example.com/new-card',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
        ]);

        // 第 2 段执行：必须继续使用接力启动时冻结的 ground_truth_snapshot，绝不中途漂移
        $runner->advanceRelay($brief);

        $this->assertGreaterThanOrEqual(2, count($capturedPrompts));
        foreach ([$capturedPrompts[0], $capturedPrompts[1]] as $idx => $chunkPrompt) {
            $this->assertStringContainsString('冻结前原始周期：14 个工作日上线', $chunkPrompt, "第 {$idx} 段未收到冻结事实卡快照");
            $this->assertStringContainsString('零配置当天全厂上线', $chunkPrompt, "第 {$idx} 段未收到禁用误述红线");
            $this->assertStringNotContainsString('中途漂移新周期：99 个工作日', $chunkPrompt, "第 {$idx} 段发生了中途数据库漂移");
            $this->assertStringNotContainsString('MID_RELAY_DRIFT_CARD', $chunkPrompt, "第 {$idx} 段混入了接力启动后新增的事实卡");
        }
    }

    public function test_content_pipeline_generate_and_refine_consume_active_ground_truth_and_discipline(): void
    {
        [$tenant, $user, $project] = $this->seedTenantProject('pipeline-gt-tenant', '星河算力');
        TenantContext::set($tenant);

        ProjectBrandFactCard::create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $user->id,
            'fact_type' => 'qualification',
            'subject' => '星河算力平台',
            'predicate' => '合规认证',
            'fact_value' => '已通过等保三级备案',
            'forbidden_claims' => ['已获批国家级涉密甲级资质'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
            'evidence_url' => 'https://example.com/compliance',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
        ]);

        $capturedPrompts = [];
        $mockAi = $this->createMock(AiProvider::class);
        $mockAi->expects($this->exactly(2))
            ->method('generateStructured')
            ->willReturnCallback(function (string $prompt) use (&$capturedPrompts): AiProviderCallResult {
                $capturedPrompts[] = $prompt;

                return new AiProviderCallResult(
                    success: true,
                    content: '{"title":"标题","summary":"摘要","body":"# 正文","changes_summary":"已优化"}',
                    provider: 'mock',
                    model: 'mock-model',
                    structuredOutput: [
                        'title' => '标题',
                        'summary' => '摘要',
                        'body' => '# 正文',
                        'changes_summary' => '已优化',
                    ],
                );
            });

        $mockRag = $this->createMock(KnowledgeRetrieval::class);
        $mockRag->method('retrieve')->willReturn([]);

        $pipeline = new ContentPipelineService(
            $mockAi,
            $mockRag,
            null,
            app(ProjectWritingGroundTruthBuilder::class),
        );

        $pipeline->generate(new ContentBrief(
            projectId: $project->id,
            userId: $user->id,
            contentType: 'explainer',
            targetKeyword: '企业算力平台合规选型',
            brandName: '星河算力',
        ));

        $pipeline->refine("# 旧稿\n\n星河算力平台介绍。", ['补充清晰定义'], $project->id);

        $this->assertCount(2, $capturedPrompts);
        foreach ($capturedPrompts as $idx => $prompt) {
            $this->assertStringContainsString('已通过等保三级备案', $prompt, "ContentPipeline 调用 {$idx} 未注入生效事实卡");
            $this->assertStringContainsString('已获批国家级涉密甲级资质', $prompt, "ContentPipeline 调用 {$idx} 未注入禁用误述");
            $this->assertStringContainsString('### 通用 GEO 实证写作与反幻觉纪律', $prompt, "ContentPipeline 调用 {$idx} 未注入反幻觉纪律");
        }
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Project}
     */
    private function seedTenantProject(string $subdomain, string $brandName): array
    {
        $tenant = Tenant::query()->create([
            'subdomain' => $subdomain,
            'name' => $brandName.'工作区',
            'plan' => 'points',
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $brandName.'管理员',
            'email' => $subdomain.'@example.com',
            'phone' => FixtureIdentity::phone($subdomain),
            'role' => 'admin',
        ]);

        TenantContext::set($tenant);
        $project = Project::query()->create([
            'owner_id' => $user->id,
            'name' => $brandName.'项目',
            'brand_name' => $brandName,
            'brand_url' => 'https://example.com',
            'settings' => [],
        ]);
        TenantContext::forget();

        return [$tenant, $user, $project];
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Project}
     */
    private function seedTenantProjectForExistingTenant(Tenant $tenant, User $user, string $brandName): array
    {
        TenantContext::set($tenant);
        $project = Project::query()->create([
            'owner_id' => $user->id,
            'name' => $brandName.'项目',
            'brand_name' => $brandName,
            'brand_url' => 'https://example.com',
            'settings' => [],
        ]);
        TenantContext::forget();

        return [$tenant, $user, $project];
    }
}
