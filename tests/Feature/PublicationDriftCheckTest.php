<?php

namespace Tests\Feature;

use App\Contracts\Outbound\HostResolver;
use App\Contracts\Outbound\OutboundTransport;
use App\Models\Article;
use App\Models\ArticlePublication;
use App\Models\ManualPublication;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\ProjectPublicationCheck;
use App\Models\ProjectRemediationBrief;
use App\Models\PublishingChannel;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\ResolvedOutboundTarget;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;
use App\Services\Outbound\SecurePendingRequest;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

class PublicationDriftCheckTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $anchorTime;

    private bool $previousAutoDistribution = true;

    /** @var list<array{method:string,url:string,ip:string,max_bytes:int}> */
    private array $outboundCalls = [];

    /** @var array<string, array<string, mixed>|string> */
    private array $outboundRoutes = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['app.tenant_domain' => 'geo.example.test']);
        $this->anchorTime = CarbonImmutable::now('UTC')->startOfSecond();
        $this->previousAutoDistribution = Article::$autoDistributionEnabled;
        Article::$autoDistributionEnabled = false;
    }

    protected function tearDown(): void
    {
        Article::$autoDistributionEnabled = $this->previousAutoDistribution;
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_draft_urls_and_outbound_unsafe_targets_are_rejected_without_persisting_snapshots(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('pubcheck-guard');
        $project = $this->createProjectFor($tenant, $admin, '青岚协作', 'https://qinglan.example.com');

        [$article, $channel] = $this->createArticleAndChannel($tenant, $project, $admin, '青岚协作私有化指南');
        $articlePrivate = $this->createExtraArticle($tenant, $project, $admin, '私网测试文');
        $articleRedirect = $this->createExtraArticle($tenant, $project, $admin, '重定向测试文');
        $articleOversize = $this->createExtraArticle($tenant, $project, $admin, '超体积测试文');

        TenantContext::set($tenant);
        // 1. 仅草稿箱 draft_url 的人工发布（status=draft）——绝不可进入公开核查
        $draftManual = ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $article->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'zhihu',
            'content' => '草稿内容',
            'content_fingerprint' => hash('sha256', 'geo08-draft-1'),
            'status' => ManualPublication::STATUS_DRAFT,
            'draft_url' => 'https://zhuanlan.example.com/p/draft-only',
            'created_at' => $this->anchorTime->subHours(3),
            'updated_at' => $this->anchorTime->subHours(3),
        ]);
        // 2. 渠道待审 accepted 记录（非 published）
        $acceptedPub = ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $article->id,
            'publishing_channel_id' => $channel->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_ACCEPTED,
            'remote_url' => 'https://blog.qinglan.example.com/preview-only',
            'created_at' => $this->anchorTime->subHours(2),
            'updated_at' => $this->anchorTime->subHours(2),
        ]);
        // 3. 私网 IP 公开记录（模拟篡改或误填）
        $privateIpPub = ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $articlePrivate->id,
            'publishing_channel_id' => $channel->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_PUBLISHED,
            'remote_url' => 'http://127.0.0.1/internal-secret',
            'published_at' => $this->anchorTime->subHours(2),
            'created_at' => $this->anchorTime->subHours(2),
            'updated_at' => $this->anchorTime->subHours(2),
        ]);
        // 4. 重定向至云元数据内网 IP 的公开记录
        $redirectToMetaPub = ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $articleRedirect->id,
            'publishing_channel_id' => $channel->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_PUBLISHED,
            'remote_url' => 'https://redirect.example.com/to-metadata',
            'published_at' => $this->anchorTime->subHours(1),
            'created_at' => $this->anchorTime->subHours(1),
            'updated_at' => $this->anchorTime->subHours(1),
        ]);
        // 5. 超过 2MB 上限的响应体
        $oversizePub = ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $articleOversize->id,
            'publishing_channel_id' => $channel->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_PUBLISHED,
            'remote_url' => 'https://oversize.example.com/huge',
            'published_at' => $this->anchorTime->subMinutes(30),
            'created_at' => $this->anchorTime->subMinutes(30),
            'updated_at' => $this->anchorTime->subMinutes(30),
        ]);
        TenantContext::forget();

        $this->bindFakeOutbound(
            dnsMap: [
                'redirect.example.com' => ['93.184.216.34'],
                'oversize.example.com' => ['93.184.216.34'],
            ],
            routes: [
                'https://redirect.example.com/to-metadata' => [
                    'status' => 302,
                    'headers' => ['Location' => 'http://169.254.169.254/latest/meta-data/'],
                    'body' => '',
                ],
                'https://oversize.example.com/huge' => [
                    'oversize' => true,
                ],
            ],
        );

        Sanctum::actingAs($admin, ['*']);

        // 目标列表必须排除草稿与 accepted 记录
        $targetsRes = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/publication-checks/targets")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->assertSame(2, $targetsRes->json('excluded_draft_count'));
        $targetUrls = array_column($targetsRes->json('targets'), 'url');
        $this->assertNotContains('https://zhuanlan.example.com/p/draft-only', $targetUrls);
        $this->assertNotContains('https://blog.qinglan.example.com/preview-only', $targetUrls);

        // 草稿与非 published 记录直接 422 拒绝且 0 次出站请求
        $this->outboundCalls = [];
        $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/publication-checks", [
            'source_type' => ProjectPublicationCheck::SOURCE_MANUAL_PUBLICATION,
            'source_id' => $draftManual->id,
        ])->assertStatus(422)->assertJsonPath('error_code', 'draft_not_allowed');

        $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/publication-checks", [
            'source_type' => ProjectPublicationCheck::SOURCE_ARTICLE_PUBLICATION,
            'source_id' => $acceptedPub->id,
        ])->assertStatus(422)->assertJsonPath('error_code', 'draft_not_allowed');
        $this->assertCount(0, $this->outboundCalls);

        // 私网 IP 被出站防线拒绝，0 次传输
        $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/publication-checks", [
            'source_type' => ProjectPublicationCheck::SOURCE_ARTICLE_PUBLICATION,
            'source_id' => $privateIpPub->id,
        ])->assertStatus(422)->assertJsonPath('error_code', 'private_address');
        $this->assertCount(0, $this->outboundCalls);

        // 重定向至云元数据内网 IP 在第二跳前拦截
        $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/publication-checks", [
            'source_type' => ProjectPublicationCheck::SOURCE_ARTICLE_PUBLICATION,
            'source_id' => $redirectToMetaPub->id,
        ])->assertStatus(422)->assertJsonPath('error_code', 'private_address');
        $this->assertCount(1, $this->outboundCalls);
        $this->assertSame('93.184.216.34', $this->outboundCalls[0]['ip']);

        // 超体积响应被拒绝
        $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/publication-checks", [
            'source_type' => ProjectPublicationCheck::SOURCE_ARTICLE_PUBLICATION,
            'source_id' => $oversizePub->id,
        ])->assertStatus(422)->assertJsonPath('error_code', 'too_large');

        $this->assertSame(
            0,
            ProjectPublicationCheck::withoutGlobalScopes()->count(),
            '被草稿边界或安全出站拦截的请求绝不得落库生成复核快照',
        );
        Http::assertNothingSent();
    }

    public function test_http_403_and_captcha_pages_are_marked_unverifiable_never_missing_content(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('pubcheck-unverifiable');
        $project = $this->createProjectFor($tenant, $admin, '远山工控', 'https://yuanshan.example.com');
        [$article, $channel] = $this->createArticleAndChannel($tenant, $project, $admin, '远山工控选型文章');

        TenantContext::set($tenant);
        $pub403 = ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $article->id,
            'publishing_channel_id' => $channel->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_PUBLISHED,
            'remote_url' => 'https://blog.yuanshan.example.com/posts/protected-403',
            'published_at' => $this->anchorTime->subHours(2),
            'created_at' => $this->anchorTime->subHours(2),
            'updated_at' => $this->anchorTime->subHours(2),
        ]);
        $pubCaptcha = ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $article->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'zhihu',
            'content' => '已发布公开文章',
            'content_fingerprint' => hash('sha256', 'geo08-captcha'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://zhuanlan.example.com/p/captcha-gate',
            'completed_at' => $this->anchorTime->subHours(1),
            'created_at' => $this->anchorTime->subHours(1),
            'updated_at' => $this->anchorTime->subHours(1),
        ]);
        TenantContext::forget();

        $this->bindFakeOutbound(
            dnsMap: [
                'blog.yuanshan.example.com' => ['93.184.216.34'],
                'zhuanlan.example.com' => ['93.184.216.34'],
            ],
            routes: [
                'https://blog.yuanshan.example.com/posts/protected-403' => [
                    'status' => 403,
                    'headers' => ['Content-Type' => 'text/html; charset=UTF-8'],
                    'body' => '<html><body>Access Denied</body></html>',
                ],
                'https://zhuanlan.example.com/p/captcha-gate' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'text/html; charset=UTF-8'],
                    'body' => '<html><head><title>Just a moment...</title></head><body><div class="cf-turnstile">Please verify you are a human</div></body></html>',
                ],
            ],
        );

        Sanctum::actingAs($admin, ['*']);

        $res403 = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/publication-checks", [
            'source_type' => ProjectPublicationCheck::SOURCE_ARTICLE_PUBLICATION,
            'source_id' => $pub403->id,
        ])->assertCreated();

        $this->assertSame(ProjectPublicationCheck::STATUS_UNVERIFIABLE_BLOCKED, $res403->json('data.check_status'));
        $this->assertSame(403, $res403->json('data.http_status'));
        $this->assertStringContainsString('不可验证', (string) $res403->json('data.diff_summary.summary_text'));

        $resCaptcha = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/publication-checks", [
            'source_type' => ProjectPublicationCheck::SOURCE_MANUAL_PUBLICATION,
            'source_id' => $pubCaptcha->id,
        ])->assertCreated();

        $this->assertSame(ProjectPublicationCheck::STATUS_UNVERIFIABLE_BLOCKED, $resCaptcha->json('data.check_status'));
        $this->assertSame('captcha_or_login_wall', $resCaptcha->json('data.status_reason'));

        // 不可验证状态不得强行生成内容故障简报
        $checkId = (int) $res403->json('data.id');
        $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/publication-checks/{$checkId}/remediation-brief", [])
            ->assertStatus(422);
    }

    public function test_drift_detection_brand_fact_conflicts_immutable_snapshot_and_geo03_handoff(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('pubcheck-drift');
        $project = $this->createProjectFor($tenant, $admin, '青岚协作', 'https://qinglan.example.com');
        [$article, $channel] = $this->createArticleAndChannel($tenant, $project, $admin, '青岚协作部署与价格说明');

        TenantContext::set($tenant);
        $pub = ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $article->id,
            'publishing_channel_id' => $channel->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_PUBLISHED,
            'remote_url' => 'https://docs.qinglan.example.com/guides/pricing',
            'published_at' => $this->anchorTime->subDays(3),
            'created_at' => $this->anchorTime->subDays(3),
            'updated_at' => $this->anchorTime->subDays(3),
        ]);

        // 录入一条已审批生效的 GEO-05 品牌事实卡（定价 0 元开源自部署 + 禁用误述“按月付费订阅”）
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'pricing',
            'subject' => '青岚协作',
            'predicate' => '基础版授权价格',
            'fact_value' => '0 元（开源免费自部署）',
            'numeric_value' => 0,
            'unit' => '元',
            'locale' => 'zh-CN',
            'aliases' => ['QingLanWork'],
            'forbidden_claims' => ['按月付费订阅'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://qinglan.example.com/license',
            'evidence_source_status' => ProjectBrandFactCard::SOURCE_STATUS_INTACT,
            'effective_from' => $this->anchorTime->subDays(10)->format('Y-m-d'),
            'expires_at' => $this->anchorTime->addDays(60)->format('Y-m-d'),
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
            'reviewed_by' => $admin->id,
            'reviewed_at' => $this->anchorTime->subDays(5),
            'is_public_exportable' => true,
        ]);
        TenantContext::forget();

        // 第 1 次复核：页面健康可读，canonical 自指，无 noindex，与事实卡一致
        $healthyHtml = '<!doctype html><html lang="zh-CN"><head>'
            .'<title>青岚协作部署与价格说明</title>'
            .'<link rel="canonical" href="https://docs.qinglan.example.com/guides/pricing">'
            .'</head><body><main><h1>青岚协作部署与价格说明</h1>'
            .'<p>青岚协作支持企业自部署，基础版授权价格为 0 元（开源免费自部署），无需依赖任何中心化云端服务，提供完整数据主权、权限隔离与本地备份恢复能力。</p>'
            .'</main></body></html>';

        $this->bindFakeOutbound(
            dnsMap: ['docs.qinglan.example.com' => ['93.184.216.34']],
            routes: ['https://docs.qinglan.example.com/guides/pricing' => $healthyHtml],
        );

        Sanctum::actingAs($admin, ['*']);

        $firstRes = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/publication-checks", [
            'source_type' => ProjectPublicationCheck::SOURCE_ARTICLE_PUBLICATION,
            'source_id' => $pub->id,
        ])->assertCreated();

        $firstId = (int) $firstRes->json('data.id');
        $this->assertSame(ProjectPublicationCheck::STATUS_OK, $firstRes->json('data.check_status'));
        $this->assertFalse($firstRes->json('data.has_noindex'));
        $this->assertSame('self', $firstRes->json('data.canonical_status'));
        $this->assertStringContainsString('不等于已被搜索引擎收录或被 AI 引用', (string) $firstRes->json('data.disclaimer'));

        // 第 2 次复核：目标页被误加 noindex、canonical 偏离、标题改动、且出现 GEO-05 禁用误述与错误价格
        $driftedHtml = '<!doctype html><html lang="zh-CN"><head>'
            .'<title>青岚协作旧版收费说明</title>'
            .'<meta name="robots" content="noindex, follow">'
            .'<link rel="canonical" href="https://other.example.com/archived">'
            .'</head><body><main><h1>青岚协作旧版收费说明</h1>'
            .'<p>青岚协作当前采用按月付费订阅模式，起步费用为 299 元，适用于小型团队在线体验并需要联系客服开通远程托管环境。</p>'
            .'</main></body></html>';

        // 更新可变路由桩内容（Laravel Route 会缓存控制器实例，必须更新共享引用）
        $this->outboundRoutes['https://docs.qinglan.example.com/guides/pricing'] = $driftedHtml;

        $secondRes = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/publication-checks", [
            'source_type' => ProjectPublicationCheck::SOURCE_ARTICLE_PUBLICATION,
            'source_id' => $pub->id,
        ])->assertCreated();

        $secondId = (int) $secondRes->json('data.id');
        $this->assertSame(ProjectPublicationCheck::STATUS_DRIFT_DETECTED, $secondRes->json('data.check_status'));
        $this->assertTrue($secondRes->json('data.has_noindex'));
        $this->assertSame('cross_page', $secondRes->json('data.canonical_status'));
        $this->assertSame($firstId, $secondRes->json('data.previous_check_id'));

        $diffCodes = array_column($secondRes->json('data.diff_summary.items'), 'code');
        $this->assertContains('noindex_detected', $diffCodes);
        $this->assertContains('canonical_cross_page', $diffCodes);
        $this->assertContains('title_changed', $diffCodes);

        $factCodes = array_column($secondRes->json('data.fact_drift_findings'), 'code');
        $this->assertContains('forbidden_claim_present', $factCodes);
        $this->assertContains('numeric_fact_drift', $factCodes);

        // 一键转入 GEO-03 待审翻新简报（绝不自动修改文章状态、零模型调用）
        $briefRes = $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/publication-checks/{$secondId}/remediation-brief", [])
            ->assertCreated();

        $briefId = (int) $briefRes->json('data.id');
        $this->assertSame(ProjectRemediationBrief::SOURCE_PUBLICATION_DRIFT, $briefRes->json('data.source_type'));
        $this->assertSame(ProjectRemediationBrief::INSIGHT_PUBLICATION_DRIFT, $briefRes->json('data.insight_type'));
        $this->assertSame(ProjectRemediationBrief::STATUS_DRAFT, $briefRes->json('data.status'));
        $this->assertSame($secondId, $briefRes->json('data.evidence_snapshot.publication_check_id'));
        $this->assertSame(Article::STATUS_PUBLISHED, $article->fresh()->status);

        // 历史列表自动关联新建的 GEO-03 简报 ID（无需原地 UPDATE 快照）
        $listRes = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/publication-checks")
            ->assertOk();
        $secondFromList = collect($listRes->json('data'))->firstWhere('id', $secondId);
        $this->assertSame($briefId, $secondFromList['remediation_brief_id']);

        // 验证旧快照严格不可变
        $this->expectException(LogicException::class);
        $firstModel = ProjectPublicationCheck::withoutGlobalScopes()->findOrFail($firstId);
        $firstModel->update(['has_noindex' => true]);
    }

    public function test_cross_tenant_and_cross_project_isolation_returns_404_on_all_endpoints(): void
    {
        [$tenantA, $adminA] = $this->createTenantAdmin('pubcheck-iso-a');
        [$tenantB, $adminB] = $this->createTenantAdmin('pubcheck-iso-b');

        $projectA1 = $this->createProjectFor($tenantA, $adminA, '甲一', 'https://a1.example.com');
        $projectA2 = $this->createProjectFor($tenantA, $adminA, '甲二', 'https://a2.example.com');
        $projectB = $this->createProjectFor($tenantB, $adminB, '乙一', 'https://b1.example.com');

        [$articleA1, $channelA] = $this->createArticleAndChannel($tenantA, $projectA1, $adminA, '甲一公开文章');

        TenantContext::set($tenantA);
        $pubA1 = ArticlePublication::forceCreate([
            'tenant_id' => $tenantA->id,
            'article_id' => $articleA1->id,
            'publishing_channel_id' => $channelA->id,
            'requested_by' => $adminA->id,
            'status' => ArticlePublication::STATUS_PUBLISHED,
            'remote_url' => 'https://a1.example.com/posts/1',
            'published_at' => $this->anchorTime->subHour(),
            'created_at' => $this->anchorTime->subHour(),
            'updated_at' => $this->anchorTime->subHour(),
        ]);
        $checkA1 = ProjectPublicationCheck::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA1->id,
            'created_by' => $adminA->id,
            'source_type' => ProjectPublicationCheck::SOURCE_ARTICLE_PUBLICATION,
            'source_id' => $pubA1->id,
            'article_id' => $articleA1->id,
            'article_version' => 1,
            'requested_url' => 'https://a1.example.com/posts/1',
            'final_url' => 'https://a1.example.com/posts/1',
            'http_status' => 404,
            'check_status' => ProjectPublicationCheck::STATUS_MISSING_OR_ERROR,
            'status_reason' => 'http_404_not_found',
            'has_noindex' => false,
            'canonical_status' => 'not_applicable',
            'word_count' => 0,
            'diff_summary' => ['has_drift' => true, 'items' => [['code' => 'http_404', 'severity' => 'high', 'message' => '404']], 'summary_text' => '404'],
            'fact_drift_findings' => [],
            'checked_at' => $this->anchorTime,
        ]);
        TenantContext::forget();

        // 同租户跨项目全部 404
        Sanctum::actingAs($adminA, ['*']);
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA2->id}/publication-checks", [
            'source_type' => ProjectPublicationCheck::SOURCE_ARTICLE_PUBLICATION,
            'source_id' => $pubA1->id,
        ])->assertNotFound();
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA2->id}/publication-checks/{$checkA1->id}/remediation-brief", [])
            ->assertNotFound();

        // 跨租户全部端点 404
        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)->getJson("/api/v1/projects/{$projectA1->id}/publication-checks/targets")->assertNotFound();
        $this->forTenant($tenantB)->getJson("/api/v1/projects/{$projectA1->id}/publication-checks")->assertNotFound();
        $this->forTenant($tenantB)->postJson("/api/v1/projects/{$projectA1->id}/publication-checks", [
            'source_type' => ProjectPublicationCheck::SOURCE_ARTICLE_PUBLICATION,
            'source_id' => $pubA1->id,
        ])->assertNotFound();
        $this->forTenant($tenantB)->postJson("/api/v1/projects/{$projectB->id}/publication-checks/{$checkA1->id}/remediation-brief", [])
            ->assertNotFound();
    }

    /**
     * @param  array<string, list<string>>  $dnsMap
     * @param  array<string, array<string, mixed>|string>  $routes
     */
    private function bindFakeOutbound(array $dnsMap, array $routes): void
    {
        $resolver = new class($dnsMap) implements HostResolver
        {
            /** @param array<string, list<string>> $dnsMap */
            public function __construct(private readonly array $dnsMap) {}

            public function resolve(string $host): array
            {
                return $this->dnsMap[strtolower($host)] ?? [];
            }
        };

        $this->outboundRoutes = $routes;
        $calls = &$this->outboundCalls;
        $sharedRoutes = &$this->outboundRoutes;
        $transport = new class($sharedRoutes, $calls) implements OutboundTransport
        {
            /**
             * @param  array<string, array<string, mixed>|string>  $routes
             * @param  list<array{method:string,url:string,ip:string,max_bytes:int}>  $calls
             */
            public function __construct(private array &$routes, private array &$calls) {}

            public function send(
                PendingRequest $request,
                string $method,
                ResolvedOutboundTarget $target,
                array $data,
                int $maxBytes,
                bool $crossOrigin = false,
            ): Response {
                if (! $request instanceof SecurePendingRequest) {
                    throw new OutboundRequestBlockedException('secure_pending_request_required');
                }

                $this->calls[] = [
                    'method' => $method,
                    'url' => $target->url,
                    'ip' => $target->selectedIp,
                    'max_bytes' => $maxBytes,
                ];

                $spec = $this->routes[$target->url] ?? ['status' => 404, 'body' => ''];
                if (is_string($spec)) {
                    $spec = [
                        'status' => 200,
                        'headers' => ['Content-Type' => 'text/html; charset=UTF-8'],
                        'body' => $spec,
                    ];
                }
                if (($spec['oversize'] ?? false) === true) {
                    throw new OutboundRequestBlockedException('response_too_large');
                }

                return new Response(new PsrResponse(
                    $spec['status'] ?? 200,
                    $spec['headers'] ?? ['Content-Type' => 'text/html; charset=UTF-8'],
                    $spec['body'] ?? '',
                ));
            }
        };

        $this->app->instance(HostResolver::class, $resolver);
        $this->app->instance(OutboundTransport::class, $transport);
        $this->app->instance(SafeOutboundHttpClient::class, new SafeOutboundHttpClient($resolver, $transport, true));
        $this->app->forgetInstance(SecureHttpFactory::class);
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
                'name' => '官方技术博客',
                'type' => PublishingChannel::TYPE_WORDPRESS_REST,
                'endpoint_url' => 'https://blog.example.com/wp-json',
                'encrypted_secret' => 'sk-test-channel-secret',
                'is_active' => true,
            ]);

            return [$article, $channel];
        } finally {
            TenantContext::forget();
        }
    }

    private function createExtraArticle(Tenant $tenant, Project $project, User $author, string $title): Article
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

    public function test_publication_check_records_brand_fact_presence_in_immutable_snapshot(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('pubcheck-presence');
        $project = $this->createProjectFor($tenant, $admin, '青松智造', 'https://qingsong.example.com');
        [$article, $channel] = $this->createArticleAndChannel($tenant, $project, $admin, '青松智造ISO认证与产能说明');

        TenantContext::set($tenant);
        $pub = ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $article->id,
            'publishing_channel_id' => $channel->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_PUBLISHED,
            'remote_url' => 'https://blog.qingsong.example.com/posts/iso-note',
            'published_at' => $this->anchorTime->subHour(),
            'created_at' => $this->anchorTime->subHour(),
            'updated_at' => $this->anchorTime->subHour(),
        ]);
        $matchedCard = ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'qualification',
            'subject' => '青松智造',
            'predicate' => '质量认证',
            'fact_value' => 'ISO 9001 质量管理体系认证',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
            'evidence_url' => 'https://certs.example.com/iso9001',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
        ]);
        $missingCard = ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'metric_claim',
            'subject' => '青松智造',
            'predicate' => '交付响应时间',
            'fact_value' => '4 小时内',
            'numeric_value' => 4,
            'unit' => '小时',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://qingsong.example.com/sla',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
        ]);
        TenantContext::forget();

        $html = <<<'HTML'
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <title>青松智造ISO认证与产能说明</title>
  <link rel="canonical" href="https://blog.qingsong.example.com/posts/iso-note">
</head>
<body>
  <article>
    <h1>青松智造ISO认证与产能说明</h1>
    <p>青松智造已通过 ISO9001 质量管理体系认证，面向制造业客户持续提供生产排程与质量追溯软件解决方案，支持私有化部署、多工厂数据隔离与全链路版本审计，帮助企业提升信息透明度与交付稳定性。</p>
  </article>
</body>
</html>
HTML;

        $this->bindFakeOutbound(
            dnsMap: ['blog.qingsong.example.com' => ['93.184.216.34']],
            routes: [
                'https://blog.qingsong.example.com/posts/iso-note' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'text/html; charset=UTF-8'],
                    'body' => $html,
                ],
            ],
        );

        Sanctum::actingAs($admin, ['*']);

        $res = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/publication-checks", [
            'source_type' => ProjectPublicationCheck::SOURCE_ARTICLE_PUBLICATION,
            'source_id' => $pub->id,
        ])->assertCreated();

        $res->assertJsonPath('data.check_status', ProjectPublicationCheck::STATUS_OK)
            ->assertJsonPath('data.brand_fact_presence.matched_cards_count', 1)
            ->assertJsonPath('data.brand_fact_presence.missing_cards_count', 1)
            ->assertJsonPath('data.brand_fact_presence.matched_cards.0.fact_card_id', $matchedCard->id)
            ->assertJsonPath('data.brand_fact_presence.matched_cards.0.surface', 'page_text')
            ->assertJsonPath('data.brand_fact_presence.missing_cards.0.fact_card_id', $missingCard->id);

        $this->assertEquals(0.5, (float) $res->json('data.brand_fact_presence.coverage_rate'));

        $stored = ProjectPublicationCheck::withoutGlobalScopes()->findOrFail((int) $res->json('data.id'));
        $this->assertSame(1, $stored->diff_summary['brand_fact_presence']['matched_cards_count'] ?? null);
        $this->assertSame(1, $stored->diff_summary['brand_fact_presence']['missing_cards_count'] ?? null);
    }
}
