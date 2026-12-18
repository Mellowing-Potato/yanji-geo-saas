<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Content\TitleGeoEvaluator;
use App\Services\Contracts\AiProvider;
use App\Services\DTOs\AiProviderCallResult;
use App\Services\DTOs\SkillBrief;
use App\Services\SkillAgent\RenderResult;
use App\Services\SkillAgent\SkillDeliveryAssembler;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class TitlePackagesAndCannibalizationTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $anchorTime;

    protected function setUp(): void
    {
        parent::setUp();
        $this->anchorTime = CarbonImmutable::now('UTC')->startOfSecond();
        Carbon::setTestNow($this->anchorTime);
        CarbonImmutable::setTestNow($this->anchorTime);
        config([
            'app.tenant_domain' => 'geo.example.test',
            'geo.title_generation_claim_required' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_evaluator_computes_equiv_length_pr_tone_absolutes_negative_pivots_and_geolab_weights(): void
    {
        $evaluator = new TitleGeoEvaluator;

        // 1. 等宽字数：20 个汉字/全角符（含全角问号） + 4 个 ASCII 字符 ("GEO2" -> 4 * 0.5 = 2.0) = 22.0，落在 20–32 最佳区间
        $optimalTitle = '企业自部署知识工作台如何提升GEO2检索可见度？';
        $evalOptimal = $evaluator->evaluateTitle($optimalTitle);
        $this->assertSame(22.0, $evalOptimal['zh_equiv_len']);
        $this->assertSame('optimal', $evalOptimal['length_status']);
        $this->assertTrue($evalOptimal['is_optimal_length']);
        $this->assertFalse($evalOptimal['is_pr_tone']);
        $this->assertTrue($evalOptimal['has_query_intent_cue']);
        $this->assertSame([], $evalOptimal['vague_absolutes']);
        $this->assertSame([], $evalOptimal['negative_pivots']);

        // 2. PR 宣发腔 + 模糊绝对词 + 否定转向句式同时检出
        $prHypeTitle = '重磅发布：全网最强知识引擎不是传统维基，而是行业领先平台';
        $evalBad = $evaluator->evaluateTitle($prHypeTitle);
        $this->assertTrue($evalBad['is_pr_tone'], '缺少用户提问词的“重磅发布”必须识别为 PR 宣发腔');
        $this->assertContains('重磅发布', $evalBad['pr_tone_hits']);
        $this->assertContains('全网最强', $evalBad['vague_absolutes']);
        $this->assertContains('行业领先', $evalBad['vague_absolutes']);
        $this->assertNotEmpty($evalBad['negative_pivots'], '“不是…而是…”否定转向句式必须被拦截');

        // 含明确用户提问词时，即使出现“正式发布”也不误判为纯自嗨 PR 标题
        $queryWithRelease = '正式发布后的私有化知识库如何配置多租户权限？';
        $this->assertFalse($evaluator->isPrSelfCongratulatoryTitle($queryWithRelease));

        // 3. GEOLab 实证 6 维权重（intent_match 占 30%）精确核验
        $weightedIntentOnly = $evaluator->computeGeolabWeightedScore([
            'intent_match' => 5,
            'citation_potential' => 0,
            'entity_clarity' => 0,
            'differentiation' => 0,
            'compliance' => 0,
            'freshness' => 0,
        ]);
        $this->assertNotNull($weightedIntentOnly);
        $this->assertSame(1.5, $weightedIntentOnly['score_5']);
        $this->assertSame(30, $weightedIntentOnly['score_100']);

        $weightedFull = $evaluator->computeGeolabWeightedScore([
            'intent_match' => 5,        // 1.50
            'citation_potential' => 4,  // 0.72
            'entity_clarity' => 5,      // 0.80
            'differentiation' => 4,     // 0.64
            'compliance' => 5,          // 0.60
            'freshness' => 3,           // 0.24 => sum 4.50 => 90
        ]);
        $this->assertNotNull($weightedFull);
        $this->assertSame(4.5, $weightedFull['score_5']);
        $this->assertSame(90, $weightedFull['score_100']);

        // 4. UTF-8 尾字节防截断回归：「一」(0xE4 0xB8 0x80) 尾字节与「。」含重叠字节，严禁字节级 rtrim 破坏 UTF-8
        $utf8Pkg = $evaluator->buildPackage('企业知识库选型清单标题一');
        $this->assertTrue(mb_check_encoding($utf8Pkg['meta_description'], 'UTF-8'));
        $this->assertNotFalse(json_encode($utf8Pkg, JSON_THROW_ON_ERROR));
    }

    public function test_cannibalization_flags_same_project_active_articles_and_excludes_recycled_deleted_other_projects_and_tenants(): void
    {
        [$tenantA, $userA, $projectA1] = $this->makeWorkspace('alpha', '青松数科');
        TenantContext::set($tenantA);
        $projectA2 = Project::query()->create([
            'tenant_id' => $tenantA->id,
            'owner_id' => $userA->id,
            'name' => '同租户另一项目',
        ]);

        // 同项目生效文章（title 命中 + seo_title 命中）
        $activeByTitle = Article::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA1->id,
            'author_id' => $userA->id,
            'title' => '企业私有化知识库如何配置多租户权限隔离？',
            'body_markdown' => '# 正文',
            'status' => Article::STATUS_PUBLISHED,
        ]);

        $activeBySeoTitle = Article::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA1->id,
            'author_id' => $userA->id,
            'title' => '部署操作笔记',
            'seo_title' => '离线免容器环境怎么升级言及工作台？',
            'body_markdown' => '# 正文',
            'status' => Article::STATUS_DRAFT,
        ]);

        // 同项目已进回收站（status=recycled）与已软删除文章：绝不能误报蚕食
        Article::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA1->id,
            'author_id' => $userA->id,
            'title' => '回收站旧稿：企业知识库审计日志如何导出？',
            'body_markdown' => '# 废弃稿',
            'status' => Article::STATUS_RECYCLED,
        ]);

        $softDeleted = Article::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA1->id,
            'author_id' => $userA->id,
            'title' => '软删旧稿：知识库检索召回率怎么评测？',
            'body_markdown' => '# 已删稿',
            'status' => Article::STATUS_DRAFT,
        ]);
        $softDeleted->delete();

        // 同租户其他项目文章：绝不跨项目误报
        Article::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA2->id,
            'author_id' => $userA->id,
            'title' => '跨项目同题：工业网关边缘采集延迟怎么排查？',
            'body_markdown' => '# 另一项目',
            'status' => Article::STATUS_PUBLISHED,
        ]);
        TenantContext::forget();

        // 跨租户文章：绝不跨租户泄露
        [$tenantB, $userB, $projectB] = $this->makeWorkspace('beta', '外部租户');
        TenantContext::set($tenantB);
        Article::query()->create([
            'tenant_id' => $tenantB->id,
            'project_id' => $projectB->id,
            'author_id' => $userB->id,
            'title' => '跨租户机密选题：供应链安全审计清单怎么落地？',
            'body_markdown' => '# 跨租户',
            'status' => Article::STATUS_PUBLISHED,
        ]);
        TenantContext::forget();

        $evaluator = new TitleGeoEvaluator;
        $packages = $evaluator->buildPackages([
            '中小企业私有化知识库如何配置多租户权限隔离？',
            '离线免容器环境如何升级言及工作台？',
            '回收站旧稿：企业知识库审计日志如何导出？',
            '软删旧稿：知识库检索召回率怎么评测？',
            '跨项目同题：工业网关边缘采集延迟怎么排查？',
            '跨租户机密选题：供应链安全审计清单怎么落地？',
            '青松数科与传统维基在备份恢复窗口上有哪些区别？',
        ], [
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA1->id,
            'brand_name' => '青松数科',
        ]);

        // 1) 命中同项目 active title
        $this->assertTrue($packages[0]['geo_eval']['cannibalization']['has_conflict']);
        $this->assertSame($activeByTitle->id, $packages[0]['geo_eval']['cannibalization']['conflicts'][0]['article_id']);
        $this->assertSame('title', $packages[0]['geo_eval']['cannibalization']['conflicts'][0]['matched_field']);
        $this->assertGreaterThanOrEqual(0.65, $packages[0]['geo_eval']['cannibalization']['conflicts'][0]['similarity']);

        // 2) 命中同项目 active seo_title
        $this->assertTrue($packages[1]['geo_eval']['cannibalization']['has_conflict']);
        $this->assertSame($activeBySeoTitle->id, $packages[1]['geo_eval']['cannibalization']['conflicts'][0]['article_id']);
        $this->assertSame('seo_title', $packages[1]['geo_eval']['cannibalization']['conflicts'][0]['matched_field']);

        // 3) 回收站、软删除、跨项目、跨租户与不同主题均不得误报
        foreach ([2, 3, 4, 5, 6] as $idx) {
            $this->assertFalse(
                $packages[$idx]['geo_eval']['cannibalization']['has_conflict'],
                "索引 {$idx} 的标题不应触发防蚕食告警",
            );
            $this->assertSame([], $packages[$idx]['geo_eval']['cannibalization']['conflicts']);
        }

        // 对比型标题自动推荐 comparison 技能与 M5 对比表证据块
        $this->assertSame('comparison', $packages[6]['recommended_content_type']);
        $this->assertSame('yao-geo-comparison-builder', $packages[6]['recommended_skill_id']);
        $this->assertContains('M5_comparison_table', $packages[6]['required_evidence_blocks']);
    }

    public function test_material_title_generation_and_listing_return_packages_while_preserving_claim_contract_and_zero_extra_calls(): void
    {
        [$tenant, $admin, $project] = $this->makeWorkspace('gamma', '青松数科');
        [$otherTenant, $otherAdmin, $otherProject] = $this->makeWorkspace('delta', '其他工作区');

        TenantContext::set($tenant);
        $existingArticle = Article::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => '企业知识库权限隔离怎么配置？',
            'body_markdown' => '# 已有文章',
            'status' => Article::STATUS_DRAFT,
        ]);
        TenantContext::forget();

        $provider = Mockery::mock(AiProvider::class);
        $provider->shouldReceive('generate')->once()->andReturn(new AiProviderCallResult(
            success: true,
            provider: 'fake',
            model: 'fake-text',
            content: "企业知识库权限隔离如何配置？\n青松数科 vs 传统文档库：离线部署成本怎么对比？",
            totalTokens: 96,
        ));
        $this->app->instance(AiProvider::class, $provider);

        Sanctum::actingAs($admin, ['*']);

        $payload = [
            'project_id' => $project->id,
            'keywords' => ['知识库', '权限隔离'],
            'count' => 2,
            'style' => 'question',
            'category' => 'geo',
        ];

        // 1. 严格遵循 claim -> generate -> seen 付费确认契约
        $claim = $this->forTenant($tenant)
            ->postJson('/api/v1/materials/titles/generate/claim', [
                'payload' => $payload,
                'request_key' => 'm4-title-pkg-claim-1',
            ])
            ->assertOk()
            ->assertJsonPath('request_key', 'm4-title-pkg-claim-1');

        $gen = $this->forTenant($tenant)
            ->withHeader('X-Idempotency-Key', $claim->json('request_key'))
            ->postJson('/api/v1/materials/titles/generate', $payload)
            ->assertCreated()
            ->assertJsonPath('object', 'title_generation')
            ->assertJsonPath('count', 2)
            ->assertJsonCount(2, 'data')
            ->assertJsonCount(2, 'packages');

        $pkg0 = $gen->json('packages.0');
        $pkg1 = $gen->json('packages.1');
        $this->assertSame($gen->json('data.0.id'), $pkg0['material_title_id']);
        $this->assertSame('企业知识库权限隔离如何配置？', $pkg0['h1']);
        $this->assertNotEmpty($pkg0['seo_title']);
        $this->assertNotEmpty($pkg0['meta_description']);
        $this->assertNotEmpty($pkg0['og_title']);
        $this->assertNotEmpty($pkg0['og_description']);
        $this->assertTrue($pkg0['geo_eval']['cannibalization']['has_conflict']);
        $this->assertSame($existingArticle->id, $pkg0['geo_eval']['cannibalization']['conflicts'][0]['article_id']);

        $this->assertSame('yao-geo-comparison-builder', $pkg1['recommended_skill_id']);
        $this->assertFalse($pkg1['geo_eval']['cannibalization']['has_conflict']);

        $this->forTenant($tenant)
            ->postJson('/api/v1/materials/titles/generate/seen', [
                'request_key' => 'm4-title-pkg-claim-1',
            ])
            ->assertOk();

        // 2. 列表只读评估 0 模型调用（AiProvider 已断言只收到上方唯一 1 次调用）
        $listRes = $this->forTenant($tenant)
            ->getJson('/api/v1/materials/titles?project_id='.$project->id)
            ->assertOk()
            ->assertJsonPath('object', 'title_list')
            ->assertJsonPath('model_calls', 0)
            ->assertJsonCount(2, 'data')
            ->assertJsonCount(2, 'packages');

        $conflictsFound = collect($listRes->json('packages'))
            ->contains(fn (array $p): bool => ($p['geo_eval']['cannibalization']['has_conflict'] ?? false) === true);
        $this->assertTrue($conflictsFound, '列表带 project_id 时必须零费用检出同项目防蚕食冲突');

        // 3. 跨租户 project_id 严格返回 404
        $this->forTenant($tenant)
            ->getJson('/api/v1/materials/titles?project_id='.$otherProject->id)
            ->assertNotFound();
    }

    public function test_skill_delivery_assembler_enriches_title_optimizer_with_packages_and_preserves_compact_gate(): void
    {
        [$tenant, $admin, $project] = $this->makeWorkspace('epsilon', '示例品牌');

        TenantContext::set($tenant);
        $existing = Article::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => '库存预警阈值怎么设置？',
            'body_markdown' => '# 库存预警阈值',
            'status' => Article::STATUS_PUBLISHED,
        ]);

        $raw = json_decode(
            file_get_contents(base_path('skill-overlays/yao-geo-title-optimizer/examples/compact/report_input.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $assembler = app(SkillDeliveryAssembler::class);
        $prepared = $assembler->prepareStructuredInput(
            $raw,
            new SkillBrief('yao-geo-title-optimizer', $project->id, $admin->id, ['brand_name' => '示例品牌']),
        );

        $rendered = new RenderResult(true, [
            'markdown' => 'a.md',
            'html' => 'a.html',
            'docx' => 'a.docx',
            'pdf' => 'a.pdf',
            'quality-report' => 'quality-report.json',
        ], ['passed' => true]);

        $this->assertSame([], $assembler->titleDeliveryIssues($prepared, $rendered));
        $this->assertCount(5, $prepared['title_packages']);
        $this->assertSame('T3', $prepared['title_packages'][2]['id']);
        $this->assertTrue($prepared['title_packages'][2]['geo_eval']['cannibalization']['has_conflict']);
        $this->assertSame($existing->id, $prepared['title_packages'][2]['geo_eval']['cannibalization']['conflicts'][0]['article_id']);
        $this->assertSame(90, $prepared['title_packages'][2]['geo_eval']['weighted_score_100']);
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Project}
     */
    private function makeWorkspace(string $subdomain, string $brandName): array
    {
        $tenant = Tenant::query()->create([
            'subdomain' => $subdomain,
            'name' => $brandName,
            'plan' => 'basic',
            'status' => 'active',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'admin',
        ]);

        TenantContext::set($tenant);
        $project = Project::query()->create([
            'tenant_id' => $tenant->id,
            'owner_id' => $user->id,
            'name' => $brandName.'官网项目',
            'brand_name' => $brandName,
            'settings' => [],
        ]);
        TenantContext::forget();

        return [$tenant, $user, $project];
    }

    private function forTenant(Tenant $tenant): self
    {
        return $this->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain);
    }
}
