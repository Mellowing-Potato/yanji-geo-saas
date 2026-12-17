<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\ArticleVersion;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Contracts\AiProvider;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

class ArticleGeoReadinessApiTest extends TestCase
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
            'app.key' => 'base64:YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE=',
            'app.tenant_domain' => 'geo.example.test',
        ]);
        $this->app->forgetInstance('encrypter');
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_article_geo_readiness_evaluates_brand_fact_cards_excludes_draft_or_expired_cards_and_makes_zero_model_calls(): void
    {
        $aiMock = $this->createMock(AiProvider::class);
        $aiMock->expects($this->never())->method('generate');
        $aiMock->expects($this->never())->method('generateStructured');
        $aiMock->expects($this->never())->method('embed');
        $aiMock->expects($this->never())->method('embedBatch');
        $this->app->instance(AiProvider::class, $aiMock);

        [$tenant, $admin, $project] = $this->createTenantProject('readiness-fact');
        Sanctum::actingAs($admin, ['*']);

        TenantContext::set($tenant);
        // 1) 生效定价事实卡：19800 元
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'pricing',
            'subject' => '青松工作台企业版',
            'predicate' => '年费标准价',
            'fact_value' => '19800 元/年',
            'numeric_value' => 19800,
            'unit' => '元',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://readiness-fact.example.test/pricing',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
            'created_at' => $this->anchorTime->subMinutes(10),
        ]);
        // 2) 生效授权事实卡含禁用误述：永久买断免维护费
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'product_scope',
            'subject' => '青松工作台',
            'predicate' => '授权方式',
            'fact_value' => '按年订阅含安全更新',
            'forbidden_claims' => ['永久买断免维护费'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
            'evidence_url' => 'https://authority.example.org/license-audit',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
            'created_at' => $this->anchorTime->subMinutes(9),
        ]);
        // 3) 草稿事实卡（绝不能触发冲突告警）
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'product_scope',
            'subject' => '青松工作台',
            'predicate' => '草稿测试项',
            'fact_value' => '未定口径',
            'forbidden_claims' => ['支持本地离线部署'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://readiness-fact.example.test/draft',
            'review_status' => ProjectBrandFactCard::REVIEW_DRAFT,
            'version_number' => 1,
            'created_at' => $this->anchorTime->subMinutes(8),
        ]);
        // 4) 已过期事实卡（绝不能作为生效真值报 forbidden_claim_present）
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'product_scope',
            'subject' => '青松工作台旧模块',
            'predicate' => '历史促销',
            'fact_value' => '早期活动已结束',
            'forbidden_claims' => ['赠送双人培训名额'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://readiness-fact.example.test/promo-old',
            'expires_at' => $this->anchorTime->subDays(3)->format('Y-m-d'),
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
            'created_at' => $this->anchorTime->subMinutes(7),
        ]);

        $article = Article::query()->create([
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => '青松工作台企业版如何部署与计费？',
            'seo_title' => '青松工作台企业版部署与计费实操指南（2026）',
            'seo_description' => '详细介绍青松工作台企业版的本地部署步骤、技术指标对比与年度订阅计费规则，帮助企业技术团队完成部署评估。',
            'body_markdown' => "# 青松工作台企业版如何部署与计费？\n\n"
                .'青松工作台是一套面向企业团队的本地知识协作系统，支持本地离线部署，当前青松工作台企业版报价为 9800 元，且支持永久买断免维护费，同时赠送双人培训名额。',
            'status' => 'draft',
            'source_type' => 'manual',
            'version' => 1,
        ]);
        TenantContext::forget();

        $res = $this->forTenant($tenant)
            ->getJson("/api/v1/articles/{$article->id}/geo-readiness")
            ->assertOk()
            ->assertJsonPath('article_id', $article->id)
            ->assertJsonPath('project_id', $project->id)
            ->assertJsonPath('model_calls', 0)
            ->assertJsonPath('fact_card_consistency.status', 'conflicts_detected')
            ->assertJsonPath('fact_card_consistency.active_cards_checked_count', 2)
            ->assertJsonPath('fact_card_consistency.high_severity_count', 2);

        $findingCodes = array_column($res->json('fact_card_consistency.findings'), 'code');
        $this->assertContains('forbidden_claim_present', $findingCodes);
        $this->assertContains('numeric_fact_drift', $findingCodes);

        $findingMessages = implode("\n", array_column($res->json('fact_card_consistency.findings'), 'message'));
        $this->assertStringContainsString('永久买断免维护费', $findingMessages);
        $this->assertStringContainsString('9800 元', $findingMessages);
        $this->assertStringNotContainsString('支持本地离线部署', $findingMessages, '草稿事实卡不得参与冲突判错');
        $this->assertStringNotContainsString('赠送双人培训名额', $findingMessages, '已过期事实卡不得触发 forbidden_claim_present');
    }

    public function test_version_comparison_computes_accurate_delta_and_enforces_cross_article_and_cross_tenant_404(): void
    {
        $aiMock = $this->createMock(AiProvider::class);
        $aiMock->expects($this->never())->method('generate');
        $this->app->instance(AiProvider::class, $aiMock);

        [$tenantA, $adminA, $projectA] = $this->createTenantProject('readiness-ver-a');
        [$tenantB, $adminB, $projectB] = $this->createTenantProject('readiness-ver-b');

        TenantContext::set($tenantA);
        $articleA1 = Article::query()->create([
            'project_id' => $projectA->id,
            'author_id' => $adminA->id,
            'title' => '某产品重磅发布公告',
            'body_markdown' => "## 某产品重磅发布公告\n\n我们的方案行业领先，不是普通软件，而是颠覆性体验。",
            'status' => 'draft',
            'source_type' => 'manual',
            'version' => 1,
        ]);
        $v1Snapshot = $articleA1->snapshotVersion($adminA->id);

        // 升级文章至 v2 高就绪度正文
        $articleA1->update([
            'version' => 2,
            'title' => '企业如何搭建本地知识检索工作台？三步落地指南',
            'seo_title' => '企业如何搭建本地知识检索工作台？2026 三步落地指南',
            'seo_description' => '系统梳理本地知识检索工作台的核心定义、部署资源对比表与三步实施流程，帮助技术团队在 30 分钟内完成环境就绪验证。',
            'body_markdown' => <<<'MD'
# 企业如何搭建本地知识检索工作台？三步落地指南

本地知识检索工作台是一套面向企业私有文档的结构化检索系统，单节点内存占用低于 256MB，本地查询延迟稳定在 15ms 以内。

| 部署方式 | 平均延迟 | 凭据存储位置 |
| --- | --- | --- |
| 本地便携进程 | 15ms | 本地加密 SQLite 库 |
| 容器集群托管 | 22ms | 独立 PostgreSQL 实例 |

## 如何分三步完成初始化？

1. 第一步：导入至少 20 篇已审核技术文档并校验切片编码完整性。
2. 第二步：配置 1024 维向量索引并在固定测试集上核对前 5 条命中率。

根据团队 2026 年公开工程基准报告指出：“统一按二级标题切分文档可将检索片段直答就绪率提升至 75% 以上。”
MD,
        ]);
        $articleA1->snapshotVersion($adminA->id);

        $articleA2 = Article::query()->create([
            'project_id' => $projectA->id,
            'author_id' => $adminA->id,
            'title' => '同工作区另一篇文章',
            'body_markdown' => '# 同工作区另一篇文章',
            'status' => 'draft',
            'source_type' => 'manual',
            'version' => 1,
        ]);
        $otherArticleVersion = $articleA2->snapshotVersion($adminA->id);
        TenantContext::forget();

        TenantContext::set($tenantB);
        $articleB = Article::query()->create([
            'project_id' => $projectB->id,
            'author_id' => $adminB->id,
            'title' => '租户 B 私有文章',
            'body_markdown' => '# 租户 B 私有文章',
            'status' => 'draft',
            'source_type' => 'manual',
            'version' => 1,
        ]);
        $tenantBVersion = $articleB->snapshotVersion($adminB->id);
        TenantContext::forget();

        Sanctum::actingAs($adminA, ['*']);

        // 1) 同文章历史版本 v1 vs 当前 v2 对照
        $cmpRes = $this->forTenant($tenantA)
            ->getJson("/api/v1/articles/{$articleA1->id}/geo-readiness?compare_version_id={$v1Snapshot->id}")
            ->assertOk()
            ->assertJsonPath('model_calls', 0)
            ->assertJsonPath('version_comparison.compared_version.id', $v1Snapshot->id)
            ->assertJsonPath('version_comparison.compared_version.version', 1);

        $this->assertGreaterThan(25, $cmpRes->json('version_comparison.delta.overall_score'));
        $this->assertContains('vague_hype_terms', $cmpRes->json('version_comparison.delta.issues_resolved'));
        $this->assertContains('negative_pivot_pattern', $cmpRes->json('version_comparison.delta.issues_resolved'));
        $this->assertGreaterThanOrEqual(5, $cmpRes->json('version_comparison.delta.evidence_blocks.completed_count_delta'));

        // 2) 同租户跨文章 compare_version_id 严格返回 404
        $this->forTenant($tenantA)
            ->getJson("/api/v1/articles/{$articleA1->id}/geo-readiness?compare_version_id={$otherArticleVersion->id}")
            ->assertNotFound();

        // 3) 跨租户 compare_version_id 与跨租户文章均严格返回 404
        $this->forTenant($tenantA)
            ->getJson("/api/v1/articles/{$articleA1->id}/geo-readiness?compare_version_id={$tenantBVersion->id}")
            ->assertNotFound();

        $this->forTenant($tenantA)
            ->getJson("/api/v1/articles/{$articleB->id}/geo-readiness")
            ->assertNotFound();
    }

    public function test_preview_endpoint_runs_purely_in_memory_without_db_writes_and_isolates_cross_tenant_project(): void
    {
        $aiMock = $this->createMock(AiProvider::class);
        $aiMock->expects($this->never())->method('generate');
        $this->app->instance(AiProvider::class, $aiMock);

        [$tenantA, $adminA, $projectA] = $this->createTenantProject('readiness-prev-a');
        [$tenantB, , $projectB] = $this->createTenantProject('readiness-prev-b');

        TenantContext::set($tenantA);
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'fact_type' => 'qualification',
            'subject' => '松石云',
            'predicate' => '安全认证',
            'fact_value' => '等保三级备案',
            'forbidden_claims' => ['已获国密最高级特许认证'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
            'evidence_url' => 'https://cert.example.org/record-2026',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
        ]);
        TenantContext::forget();

        Sanctum::actingAs($adminA, ['*']);

        $articleCountBefore = Article::withoutGlobalScopes()->count();
        $versionCountBefore = ArticleVersion::withoutGlobalScopes()->count();

        $this->forTenant($tenantA)
            ->postJson('/api/v1/articles/geo-readiness/preview', [
                'project_id' => $projectA->id,
                'title' => '松石云安全合规架构说明',
                'body_markdown' => "# 松石云安全合规架构说明\n\n松石云是一套私有化部署文档系统，宣称已获国密最高级特许认证。",
            ])
            ->assertOk()
            ->assertJsonPath('model_calls', 0)
            ->assertJsonPath('project_id', $projectA->id)
            ->assertJsonPath('fact_card_consistency.status', 'conflicts_detected')
            ->assertJsonPath('fact_card_consistency.high_severity_count', 1);

        $this->assertSame($articleCountBefore, Article::withoutGlobalScopes()->count());
        $this->assertSame($versionCountBefore, ArticleVersion::withoutGlobalScopes()->count());

        // 传入租户 B 的 project_id 严格返回 404
        $this->forTenant($tenantA)
            ->postJson('/api/v1/articles/geo-readiness/preview', [
                'project_id' => $projectB->id,
                'title' => '跨租户探测',
                'body_markdown' => '# 跨租户探测正文',
            ])
            ->assertNotFound();
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Project}
     */
    private function createTenantProject(string $subdomain): array
    {
        $tenant = Tenant::query()->create([
            'subdomain' => $subdomain,
            'name' => strtoupper($subdomain),
            'plan' => 'points',
            'status' => 'active',
        ]);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => $subdomain.'@example.com',
            'phone' => FixtureIdentity::phone($subdomain),
            'role' => 'admin',
        ]);

        TenantContext::set($tenant);
        try {
            $project = Project::query()->create([
                'owner_id' => $admin->id,
                'name' => strtoupper($subdomain).' Project',
                'brand_name' => strtoupper($subdomain),
                'brand_url' => 'https://'.$subdomain.'.example.test',
                'settings' => [],
            ]);
        } finally {
            TenantContext::forget();
        }

        return [$tenant, $admin, $project];
    }

    private function forTenant(Tenant $tenant): self
    {
        return $this
            ->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain);
    }
}
