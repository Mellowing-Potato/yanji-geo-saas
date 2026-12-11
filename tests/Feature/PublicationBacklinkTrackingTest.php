<?php

namespace Tests\Feature;

use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Article;
use App\Models\ArticlePublication;
use App\Models\ManualPublication;
use App\Models\Project;
use App\Models\PublishingChannel;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

class PublicationBacklinkTrackingTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $anchorTime;

    private bool $previousAutoDistribution;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousAutoDistribution = Article::$autoDistributionEnabled;
        Article::$autoDistributionEnabled = false;
        Storage::fake('local');
        Http::preventStrayRequests();
        config([
            'app.tenant_domain' => 'geo.example.test',
            'geo.visibility_panel_enabled' => true,
        ]);

        $this->anchorTime = CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC');
    }

    protected function tearDown(): void
    {
        Article::$autoDistributionEnabled = $this->previousAutoDistribution;
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_tracks_exact_backlinks_across_official_accounts_vertical_media_and_site_without_conflating_domain_only_or_drafts(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('backlink-ok');
        $project = $this->createProjectFor($tenant, $admin, '青岚智造', 'https://qinglan.example.com');
        $otherProject = $this->createProjectFor($tenant, $admin, '邻近项目', 'https://other.example.com');

        [$artWechat, $channel] = $this->createArticleAndChannel($tenant, $project, $admin, '公众号深度白皮书');
        $artVertical = $this->createArticle($tenant, $project, $admin, '垂媒评测投稿');
        $artZhihuUncited = $this->createArticle($tenant, $project, $admin, '知乎专栏未命中篇');
        $artSiteUncited = $this->createArticle($tenant, $project, $admin, '官网完全未命中篇');

        TenantContext::set($tenant);
        // 1. 微信公众号已发公开文章（带 utm 追踪参数，发稿 2.5 天后被正文直接引用）
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $artWechat->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'wechat',
            'content' => '公众号正文',
            'content_fingerprint' => hash('sha256', 'bl-wechat-1'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://mp.weixin.qq.com/s?__biz=MzA1&mid=888&idx=1&sn=abc123&utm_source=editorial',
            'status_changed_at' => $this->anchorTime->subDays(3),
            'completed_at' => $this->anchorTime->subDays(3),
        ]);

        // 2. 行业垂媒（PropertyGuru SG）已发文章，仅在检索参考中精确命中（未正文直引）
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $artVertical->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'custom',
            'custom_platform' => 'PropertyGuru SG',
            'content' => '垂媒投稿内容',
            'content_fingerprint' => hash('sha256', 'bl-pg-1'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://www.propertyguru.com.sg/property-guides/qinglan-review-2026/',
            'status_changed_at' => $this->anchorTime->subDays(4),
            'completed_at' => $this->anchorTime->subDays(4),
        ]);

        // 3. 知乎已发文章 A：知乎域名被引用了其他帖子，但本篇链接未命中 -> 必须标为 domain_only_seen，绝不冒充已命中！
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $artZhihuUncited->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'zhihu',
            'content' => '知乎未命中文章',
            'content_fingerprint' => hash('sha256', 'bl-zhihu-1'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://zhuanlan.zhihu.com/p/9990001',
            'status_changed_at' => $this->anchorTime->subDays(2),
            'completed_at' => $this->anchorTime->subDays(2),
        ]);

        // 4. 官网已发文章：尚未在监测中出现 -> not_yet_cited
        ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $artSiteUncited->id,
            'publishing_channel_id' => $channel->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_PUBLISHED,
            'remote_url' => 'https://qinglan.example.com/blog/new-release-2026',
            'published_at' => $this->anchorTime->subDay(),
        ]);

        // 5. 草稿记录：即使 URL 恰好出现在监测中，也必须被排除，绝不计入已发稿回链
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $artWechat->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'zhihu',
            'content' => '草稿内容',
            'content_fingerprint' => hash('sha256', 'bl-draft-only'),
            'status' => ManualPublication::STATUS_DRAFT,
            'draft_url' => 'https://zhuanlan.zhihu.com/p/draft-777',
        ]);

        // 本项目监测 Run 1（豆包）：正文直接引用微信公众号（参数顺序不同且含 chksm 分享参数，应归一化匹配！）+ 检索出现垂媒与知乎其他帖子
        $run1 = AiVisibilityRun::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'batch_id' => 'batch-bl-1',
            'question_index' => 0,
            'question' => '青岚智造有哪些权威实测报道？',
            'sample_no' => 1,
            'planned_samples' => 1,
            'locale' => 'zh-CN',
            'provider' => 'volces',
            'model' => 'doubao-seed-test',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => '参考公众号白皮书 https://mp.weixin.qq.com/s?sn=abc123&idx=1&mid=888&__biz=MzA1&chksm=999#rd 。',
            'completed_at' => $this->anchorTime->subHours(12), // 发稿 3 天前，引用 0.5 天前 => 2.5 天
            'created_at' => $this->anchorTime->subHours(12),
            'updated_at' => $this->anchorTime->subHours(12),
        ]);
        AiVisibilitySource::forceCreate([
            'tenant_id' => $tenant->id,
            'run_id' => $run1->id,
            'source_type' => 'url_citation',
            'title' => '公众号深度白皮书',
            'url' => 'https://mp.weixin.qq.com/s?__biz=MzA1&mid=888&idx=1&sn=abc123&from=timeline',
            'domain' => 'mp.weixin.qq.com',
            'rank' => 1,
        ]);
        AiVisibilitySource::forceCreate([
            'tenant_id' => $tenant->id,
            'run_id' => $run1->id,
            'source_type' => 'url_citation',
            'title' => 'PropertyGuru 深度评测',
            'url' => 'https://propertyguru.com.sg/property-guides/qinglan-review-2026?utm_medium=ai',
            'domain' => 'propertyguru.com.sg',
            'rank' => 2,
        ]);
        AiVisibilitySource::forceCreate([
            'tenant_id' => $tenant->id,
            'run_id' => $run1->id,
            'source_type' => 'url_citation',
            'title' => '知乎另一篇无关帖子',
            'url' => 'https://zhuanlan.zhihu.com/p/555555',
            'domain' => 'zhuanlan.zhihu.com',
            'rank' => 3,
        ]);

        // 另一项目（同租户）的 Run 恰好引用了官网 URL：严禁跨项目串入本项目回链统计！
        $otherRun = AiVisibilityRun::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $otherProject->id,
            'user_id' => $admin->id,
            'batch_id' => 'batch-other-proj',
            'question_index' => 0,
            'question' => '其他项目问题',
            'sample_no' => 1,
            'planned_samples' => 1,
            'locale' => 'zh-CN',
            'provider' => 'openai',
            'model' => 'gpt-4.1',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => 'https://qinglan.example.com/blog/new-release-2026',
            'completed_at' => $this->anchorTime->subHours(2),
            'created_at' => $this->anchorTime->subHours(2),
            'updated_at' => $this->anchorTime->subHours(2),
        ]);
        AiVisibilitySource::forceCreate([
            'tenant_id' => $tenant->id,
            'run_id' => $otherRun->id,
            'source_type' => 'url_citation',
            'title' => '跨项目来源',
            'url' => 'https://qinglan.example.com/blog/new-release-2026',
            'domain' => 'qinglan.example.com',
            'rank' => 1,
        ]);
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);

        $res = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/publication-checks/backlinks")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $res->assertJsonPath('summary.published_url_count', 4)
            ->assertJsonPath('summary.excluded_draft_count', 1)
            ->assertJsonPath('summary.visibility_runs_scanned', 1)
            ->assertJsonPath('summary.exact_cited_count', 2)
            ->assertJsonPath('summary.exact_answer_cited_count', 1)
            ->assertJsonPath('summary.exact_retrieval_only_count', 1)
            ->assertJsonPath('summary.domain_only_seen_count', 1)
            ->assertJsonPath('summary.not_yet_cited_count', 2);

        $items = collect($res->json('items'))->keyBy('article_title');

        // 1. 微信公众号文章：正文精确引用 + 2.5 天首次命中 + 豆包
        $wechatItem = $items['公众号深度白皮书'];
        $this->assertSame('exact_answer_cited', $wechatItem['attribution_status']);
        $this->assertSame('official_account_social', $wechatItem['platform_category']);
        $this->assertSame('微信公众号', $wechatItem['platform_label']);
        $this->assertSame(1, $wechatItem['answer_citation_run_count']);
        $this->assertSame(1, $wechatItem['retrieval_run_count']);
        $this->assertSame(['豆包'], $wechatItem['cited_engines']);
        $this->assertSame(2.5, (float) $wechatItem['days_to_first_citation']);

        // 2. 垂媒文章：检索精确命中（正文引用为 0）
        $pgItem = $items['垂媒评测投稿'];
        $this->assertSame('exact_retrieval_cited', $pgItem['attribution_status']);
        $this->assertSame('vertical_industry_media', $pgItem['platform_category']);
        $this->assertSame(0, $pgItem['answer_citation_run_count']);
        $this->assertSame(1, $pgItem['retrieval_run_count']);

        // 3. 知乎未命中篇：仅同域名出现，本篇精确命中为 0
        $zhihuItem = $items['知乎专栏未命中篇'];
        $this->assertSame('domain_only_seen', $zhihuItem['attribution_status']);
        $this->assertSame(0, $zhihuItem['total_matched_run_count']);
        $this->assertSame(1, $zhihuItem['domain_only_run_count']);

        // 4. 官网未命中篇：不得被其他项目的 Run 污染
        $siteItem = $items['官网完全未命中篇'];
        $this->assertSame('not_yet_cited', $siteItem['attribution_status']);
        $this->assertSame(0, $siteItem['total_matched_run_count']);

        // 5. 跨租户隔离：租户 B 访问返回 404
        [$tenantB, $adminB] = $this->createTenantAdmin('backlink-other');
        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)
            ->getJson("/api/v1/projects/{$project->id}/publication-checks/backlinks")
            ->assertNotFound();
    }

    /** @return array{0: Tenant, 1: User} */
    private function createTenantAdmin(string $subdomain): array
    {
        $tenant = Tenant::query()->create([
            'subdomain' => $subdomain,
            'name' => '工作区-'.$subdomain,
            'plan' => 'basic',
            'status' => 'active',
        ]);
        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'phone' => FixtureIdentity::phone($subdomain),
            'role' => 'admin',
        ]);

        return [$tenant, $admin];
    }

    private function createProjectFor(Tenant $tenant, User $owner, string $brandName, string $brandUrl): Project
    {
        TenantContext::set($tenant);
        try {
            return Project::query()->create([
                'owner_id' => $owner->id,
                'name' => $brandName.' GEO 项目',
                'brand_name' => $brandName,
                'brand_url' => $brandUrl,
                'status' => 'active',
                'settings' => [],
            ]);
        } finally {
            TenantContext::forget();
        }
    }

    /** @return array{0: Article, 1: PublishingChannel} */
    private function createArticleAndChannel(Tenant $tenant, Project $project, User $author, string $title): array
    {
        TenantContext::set($tenant);
        try {
            $article = Article::forceCreate([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'author_id' => $author->id,
                'title' => $title,
                'body_markdown' => '# '.$title,
                'content_type' => 'explainer',
                'status' => Article::STATUS_PUBLISHED,
                'version' => 1,
                'word_count' => 800,
                'metadata' => [],
            ]);
            $channel = PublishingChannel::forceCreate([
                'tenant_id' => $tenant->id,
                'name' => '官方博客',
                'type' => PublishingChannel::TYPE_WORDPRESS_REST,
                'endpoint_url' => 'https://qinglan.example.com/wp-json',
                'encrypted_secret' => 'sk-test-channel-secret',
                'is_active' => true,
            ]);

            return [$article, $channel];
        } finally {
            TenantContext::forget();
        }
    }

    private function createArticle(Tenant $tenant, Project $project, User $author, string $title): Article
    {
        TenantContext::set($tenant);
        try {
            return Article::forceCreate([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'author_id' => $author->id,
                'title' => $title,
                'body_markdown' => '# '.$title,
                'content_type' => 'explainer',
                'status' => Article::STATUS_PUBLISHED,
                'version' => 1,
                'word_count' => 800,
                'metadata' => [],
            ]);
        } finally {
            TenantContext::forget();
        }
    }

    private function forTenant(Tenant $tenant): self
    {
        return $this
            ->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain);
    }
}
