<?php

namespace Tests\Feature;

use App\Contracts\Outbound\HostResolver;
use App\Contracts\Outbound\OutboundTransport;
use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\ProjectSiteAudit;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Outbound\ResolvedOutboundTarget;
use App\Services\SiteAudit\SiteAuditMarkdownExporter;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 阶段二第一步：
 *  1. GEO-04 × GEO-05 官网页面与 JSON-LD 品牌事实卡确定性一致性核查（零模型费、严格租户/审批隔离）；
 *  2. GEO-08B 二期发稿回链「发稿前 vs 发稿后」同固定问集版本对照（诚实非因果声明、缺失基线不伪造）。
 */
class SiteAuditBrandFactConsistencyAndBacklinkBeforeAfterTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $fixedNow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixedNow = CarbonImmutable::parse('2026-12-11T10:00:00+08:00')->startOfSecond();
        Carbon::setTestNow($this->fixedNow);
        CarbonImmutable::setTestNow($this->fixedNow);

        config([
            'geo.visibility.enabled' => true,
            'app.tenant_domain' => 'geo.example.test',
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_site_audit_cross_checks_page_and_jsonld_against_approved_brand_fact_cards_only_within_tenant(): void
    {
        [$tenantA, $adminA, $projectA] = $this->createProjectFixture('geo04-fact-a');
        [$tenantB, $adminB, $projectB] = $this->createProjectFixture('geo04-fact-b');

        TenantContext::set($tenantA);
        // 1) 已审批且具备有效证据的定价卡：19800 元
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'fact_type' => 'pricing',
            'subject' => '青松智造企业版',
            'predicate' => '年费起售价',
            'fact_value' => '19800 元/年',
            'numeric_value' => 19800,
            'unit' => '元',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://qingsong.example.com/pricing-policy',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 2,
        ]);
        // 2) 已审批且具备有效证据的产品范围卡含禁用误述：终身免费
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'fact_type' => 'product_scope',
            'subject' => '青松智造',
            'predicate' => '授权模式',
            'fact_value' => '按年订阅商业授权',
            'forbidden_claims' => ['终身免费'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://qingsong.example.com/license',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
        ]);
        // 3) 未审批草稿卡（绝不能被当作真值参与冲突判定）
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'fact_type' => 'product_scope',
            'subject' => '青松智造',
            'predicate' => '草稿口径',
            'fact_value' => '仅草稿',
            'forbidden_claims' => ['草稿专属词'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://qingsong.example.com/draft-note',
            'review_status' => ProjectBrandFactCard::REVIEW_DRAFT,
            'version_number' => 1,
        ]);
        // 4) 无证据卡片（即使误标 approved 也因 hasValidEvidence=false 绝不能参与判错）
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'fact_type' => 'product_scope',
            'subject' => '青松智造',
            'predicate' => '无证据口径',
            'fact_value' => '待补证',
            'forbidden_claims' => ['无证据禁用词'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_NONE,
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
        ]);
        TenantContext::forget();

        // 5) 租户 B 的已审批有证据卡（绝不能串入租户 A 官网核验）
        TenantContext::set($tenantB);
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantB->id,
            'project_id' => $projectB->id,
            'created_by' => $adminB->id,
            'fact_type' => 'product_scope',
            'subject' => '租户B品牌',
            'predicate' => '隔离口径',
            'fact_value' => '隔离值',
            'forbidden_claims' => ['跨租户隔离禁用词'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://tenantb.example.com/facts',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
        ]);
        TenantContext::forget();

        $html = <<<'HTML'
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <title>青松智造企业版产品介绍</title>
  <link rel="canonical" href="https://qingsong.example.com/pricing">
  <script type="application/ld+json">
  {
    "@context": "https://schema.org",
    "@type": "Organization",
    "name": "青松智造",
    "url": "https://qingsong.example.com",
    "description": "青松智造早期宣传文案误写为终身免费版本，待修订。"
  }
  </script>
</head>
<body>
  <main>
    <h1>青松智造企业版产品介绍</h1>
    <p>青松智造企业版当前历史页面仍残留旧价格 9800 元。我们为制造业与工业企业提供可自部署的生产排程与质量追溯工作台，覆盖需求规划、工艺路线、工单下发、检验归档和供应链协同等完整环节，支持多工厂协同部署与私有化数据隔离，帮助企业显著降低信息漂移风险并提升交付透明度。</p>
    <p>独立附注段：本段仅用于边界核验，包含草稿专属词、无证据禁用词和跨租户隔离禁用词，绝不应被未审批草稿、无证据卡片或跨租户卡片命中。</p>
  </main>
</body>
</html>
HTML;

        $this->bindFakeOutbound(
            dnsMap: ['qingsong.example.com' => ['93.184.216.34']],
            routes: [
                'https://qingsong.example.com/pricing' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'text/html; charset=utf-8'],
                    'body' => $html,
                ],
                'https://qingsong.example.com/robots.txt' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'text/plain'],
                    'body' => "User-agent: *\nAllow: /\n",
                ],
                'https://qingsong.example.com/sitemap.xml' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'application/xml'],
                    'body' => '<urlset><url><loc>https://qingsong.example.com/pricing</loc></url></urlset>',
                ],
            ],
        );

        Sanctum::actingAs($adminA, ['*']);

        $res = $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA->id}/site-audits", [
            'url' => 'https://qingsong.example.com/pricing',
        ])->assertCreated();

        $res->assertJsonPath('data.verdict', ProjectSiteAudit::VERDICT_ATTENTION)
            ->assertJsonPath('data.json_ld_diagnosis.brand_fact_consistency.status', 'conflicts_detected')
            ->assertJsonPath('data.json_ld_diagnosis.brand_fact_consistency.active_cards_checked_count', 2)
            ->assertJsonPath('data.json_ld_diagnosis.brand_fact_consistency.high_severity_count', 2)
            ->assertJsonPath('data.json_ld_diagnosis.brand_fact_consistency.conflict_count', 2);

        $findings = collect($res->json('data.json_ld_diagnosis.brand_fact_consistency.findings'));
        $codes = $findings->pluck('code')->all();
        $this->assertContains('forbidden_claim_present', $codes);
        $this->assertContains('numeric_fact_drift', $codes);
        $this->assertSame('jsonld', $findings->firstWhere('code', 'forbidden_claim_present')['surface']);

        $findingsJson = (string) json_encode($findings->all(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('草稿专属词', $findingsJson);
        $this->assertStringNotContainsString('无证据禁用词', $findingsJson);
        $this->assertStringNotContainsString('跨租户隔离禁用词', $findingsJson);

        // Markdown 导出包含 3.4 官网与品牌事实卡一致性核查段落，且 3.4 段落不包含草稿/无证据/跨租户词
        // （注：第一节 prose_excerpt 会原样展示被测网页正文摘录，因此隔离断言定向检查 findings 与 3.4 段落）
        $audit = ProjectSiteAudit::withoutGlobalScopes()->findOrFail((int) $res->json('data.id'));
        $md = app(SiteAuditMarkdownExporter::class)->toMarkdown($audit);
        $this->assertStringContainsString('### 3.4 官网内容与品牌事实卡一致性核查', $md);
        $parts = explode('### 3.4 官网内容与品牌事实卡一致性核查', $md, 2);
        $section34 = explode("\n## ", $parts[1] ?? '', 2)[0];
        $this->assertStringContainsString('终身免费', $section34);
        $this->assertStringContainsString('9800 元', $section34);
        $this->assertStringNotContainsString('草稿专属词', $section34);
        $this->assertStringNotContainsString('无证据禁用词', $section34);
        $this->assertStringNotContainsString('跨租户隔离禁用词', $section34);
    }

    public function test_backlinks_computes_same_question_set_before_and_after_comparison_without_fabricating_missing_baselines(): void
    {
        [$tenant, $admin, $project] = $this->createProjectFixture('geo08b-before-after');

        Sanctum::actingAs($admin, ['*']);

        // 1. 批量快捷登记两条真实公开链接：
        //    - 链接 A 发布于 2026-12-05（落在发稿前批次 12-02 与发稿后批次 12-09 之间 → comparable=true）
        //    - 链接 B 发布于 2026-12-10（晚于所有批次 → 缺少发稿后批次 → comparable=false，绝不伪造）
        $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/publication-checks/external-links/batch", [
                'lines' => implode("\n", [
                    'https://zhihu.com/question/50001/answer/90001 | 知乎深度测评 | 2026-12-05',
                    'https://mp.weixin.qq.com/s/too-new-post | 刚发稿待复测 | 2026-12-10',
                ]),
            ])
            ->assertCreated();

        // 2. 写入同一固定问集版本下的「发稿前批次（12-02）」与「发稿后批次（12-09）」
        TenantContext::set($tenant);
        $set = AiVisibilityQuestionSet::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'name' => '工业软件选型问集',
            'locale' => 'zh-CN',
            'status' => 'active',
        ]);
        $version = AiVisibilityQuestionSetVersion::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'question_set_id' => $set->id,
            'version_number' => 1,
            'locale' => 'zh-CN',
            'created_by' => $admin->id,
            'question_count' => 2,
            'branded_count' => 0,
            'unbranded_count' => 2,
            'content_hash' => hash('sha256', 'before-after-v1'),
        ]);
        $set->update(['current_version_id' => $version->id]);
        $q1 = AiVisibilityQuestionSetItem::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'question_set_id' => $set->id,
            'question_set_version_id' => $version->id,
            'sort_order' => 0,
            'item_key' => 'q1',
            'question' => '制造业 ERP 怎么选？',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'priority' => 'P0',
        ]);
        $q2 = AiVisibilityQuestionSetItem::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'question_set_id' => $set->id,
            'question_set_version_id' => $version->id,
            'sort_order' => 1,
            'item_key' => 'q2',
            'question' => '自部署生产排程软件推荐？',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'priority' => 'P0',
        ]);

        // 发稿前批次（2026-12-02）：2 题，0 品牌提及，0 本篇命中
        $beforeAt = CarbonImmutable::parse('2026-12-02T10:00:00+08:00');
        foreach ([$q1, $q2] as $idx => $item) {
            AiVisibilityRun::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'user_id' => $admin->id,
                'batch_id' => 'batch-before-1',
                'comparison_group_id' => 'cmp-before-1',
                'question_set_id' => $set->id,
                'question_set_version_id' => $version->id,
                'question_item_key' => $item->item_key,
                'question_index' => $idx,
                'question' => $item->question,
                'is_branded' => false,
                'intent_tier' => 'comparison',
                'provider' => 'dashscope',
                'model' => 'qwen3.7-plus',
                'status' => AiVisibilityRun::STATUS_COMPLETED,
                'search_performed' => true,
                'search_call_count' => 1,
                'answer_text' => '主流工业软件可按工厂规模分阶段评估。',
                'completed_at' => $beforeAt,
            ]);
        }

        // 发稿后批次（2026-12-09）：2 题，1 题提及本品牌且精确命中知乎发稿链接（50% 提及率，+1 本篇命中）
        $afterAt = CarbonImmutable::parse('2026-12-09T10:00:00+08:00');
        $afterRun1 = AiVisibilityRun::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'batch_id' => 'batch-after-1',
            'comparison_group_id' => 'cmp-after-1',
            'question_set_id' => $set->id,
            'question_set_version_id' => $version->id,
            'question_item_key' => $q1->item_key,
            'question_index' => 0,
            'question' => $q1->question,
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'provider' => 'dashscope',
            'model' => 'qwen3.7-plus',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_performed' => true,
            'search_call_count' => 1,
            'answer_text' => '青松智造提供可自部署 ERP 协同方案（详见 https://zhihu.com/question/50001/answer/90001 ）。',
            'completed_at' => $afterAt,
        ]);
        AiVisibilitySource::query()->create([
            'tenant_id' => $tenant->id,
            'run_id' => $afterRun1->id,
            'rank' => 1,
            'title' => '知乎深度测评',
            'url' => 'https://zhihu.com/question/50001/answer/90001?utm_source=test',
            'domain' => 'zhihu.com',
        ]);
        AiVisibilityRun::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'batch_id' => 'batch-after-1',
            'comparison_group_id' => 'cmp-after-1',
            'question_set_id' => $set->id,
            'question_set_version_id' => $version->id,
            'question_item_key' => $q2->item_key,
            'question_index' => 1,
            'question' => $q2->question,
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'provider' => 'dashscope',
            'model' => 'qwen3.7-plus',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_performed' => true,
            'search_call_count' => 1,
            'answer_text' => '排程工具建议关注交期约束与产线集成能力。',
            'completed_at' => $afterAt,
        ]);
        TenantContext::forget();

        $res = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/publication-checks/backlinks")
            ->assertOk();

        $res->assertJsonPath('summary.before_after_summary.comparable_items_count', 1)
            ->assertJsonPath('summary.before_after_summary.improved_exact_url_count', 1);
        $this->assertStringContainsString('不构成直接因果证明', (string) $res->json('summary.before_after_summary.non_causal_disclaimer'));

        $itemsByHost = collect($res->json('items'))->keyBy('host');
        $zhihuBa = $itemsByHost['zhihu.com']['before_after'];
        $this->assertTrue($zhihuBa['comparable']);
        $this->assertSame($version->id, $zhihuBa['question_set_version_id']);
        $this->assertSame(0, $zhihuBa['before']['exact_url_runs_count']);
        $this->assertSame(1, $zhihuBa['after']['exact_url_runs_count']);
        $this->assertSame(1, $zhihuBa['delta_exact_url_runs']);
        $this->assertEquals(0.0, $zhihuBa['before']['brand_mention_rate']);
        $this->assertEquals(0.5, $zhihuBa['after']['brand_mention_rate']);
        $this->assertEquals(0.5, $zhihuBa['delta_brand_mention_rate']);

        $tooNewBa = $itemsByHost['mp.weixin.qq.com']['before_after'];
        $this->assertFalse($tooNewBa['comparable']);
        $this->assertNull($tooNewBa['delta_exact_url_runs']);
    }

    public function test_site_audit_overlays_content_readiness_summary_and_flags_organization_username_stub(): void
    {
        [$tenant, $admin, $project] = $this->createProjectFixture('geo04-readiness');
        Sanctum::actingAs($admin, ['*']);

        $html = <<<'HTML'
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>青松智造 MES 系统如何对接工业网关？实施指南</title>
  <meta name="description" content="详解青松智造 MES 系统对接边缘工业网关的定义边界、协议性能对比表与三步联调流程，帮助制造企业技术团队快速完成产线数据采集。">
  <meta property="og:title" content="青松智造 MES 系统如何对接工业网关？实施指南">
  <meta property="og:description" content="详解青松智造 MES 系统对接边缘工业网关的三步联调流程。">
  <link rel="canonical" href="https://qingsong.example.com/guides/mes-gateway">
  <script type="application/ld+json">
  {
    "@context": "https://schema.org",
    "@type": "Organization",
    "name": "qingsong_dev99",
    "url": "https://qingsong.example.com"
  }
  </script>
</head>
<body>
  <article>
    <h1>青松智造 MES 系统如何对接工业网关？实施指南</h1>
    <time datetime="2026-12-01">2026-12-01</time>
    <p>工业网关对接协议是指将车间 PLC 寄存器状态实时映射为标准消息队列报文的采集机制，端到端同步延迟低于 25ms（样本：qingsong_dev99 联调记录）。</p>
    <table>
      <tr><th>协议类型</th><th>平均延迟</th><th>断网重传</th></tr>
      <tr><td>MQTT TLS</td><td>25ms</td><td>支持 72 小时本地补传</td></tr>
    </table>
    <ol>
      <li>第一步：在网关控制台导入 15 个核心点位表并开启 TLS 双向校验证书。</li>
      <li>第二步：在 MES 接收端核对连续 1000 条心跳报文的序列完整性。</li>
    </ol>
  </article>
</body>
</html>
HTML;

        $this->bindFakeOutbound(
            dnsMap: ['qingsong.example.com' => ['93.184.216.34']],
            routes: [
                'https://qingsong.example.com/guides/mes-gateway' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'text/html; charset=UTF-8'],
                    'body' => $html,
                ],
                'https://qingsong.example.com/robots.txt' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'text/plain; charset=UTF-8'],
                    'body' => "User-agent: *\nAllow: /\n",
                ],
            ],
        );

        $res = $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/site-audits", [
                'url' => 'https://qingsong.example.com/guides/mes-gateway',
            ])
            ->assertCreated();

        $jsonLd = $res->json('data.json_ld_diagnosis');
        $conflictCodes = array_filter(array_column($jsonLd['fact_conflicts'] ?? [], 'code'));
        $this->assertContains('organization_username_stub', $conflictCodes);

        $cr = $jsonLd['content_readiness'] ?? null;
        $this->assertIsArray($cr);
        $this->assertSame('evaluated', $cr['status']);
        $this->assertGreaterThanOrEqual(70, $cr['overall_score']);
        $this->assertTrue($cr['evidence_blocks']['M1_query_aligned_h1']['present']);
        $this->assertTrue($cr['evidence_blocks']['M5_comparison_table']['present']);
        $this->assertTrue($cr['evidence_blocks']['M6_ordered_steps']['present']);

        $audit = ProjectSiteAudit::query()->findOrFail((int) $res->json('data.id'));
        $markdown = app(SiteAuditMarkdownExporter::class)->toMarkdown($audit);
        $this->assertStringContainsString('页面内容 GEO 可抽取度体检', $markdown);
        $this->assertStringContainsString('疑似个人账号 handle 误标为机构名', $markdown);
    }

    /**
     * @param  array<string, list<string>>  $dnsMap
     * @param  array<string, array{status: int, headers: array<string, string>, body: string}>  $routes
     */
    private function bindFakeOutbound(array $dnsMap, array $routes): void
    {
        $this->app->instance(HostResolver::class, new class($dnsMap) implements HostResolver
        {
            /** @param  array<string, list<string>>  $dnsMap */
            public function __construct(private readonly array $dnsMap) {}

            public function resolve(string $host): array
            {
                return $this->dnsMap[strtolower($host)] ?? [];
            }
        });

        $this->app->instance(OutboundTransport::class, new class($routes) implements OutboundTransport
        {
            /** @param  array<string, array{status: int, headers: array<string, string>, body: string}>  $routes */
            public function __construct(private readonly array $routes) {}

            public function send(
                PendingRequest $request,
                string $method,
                ResolvedOutboundTarget $target,
                array $data,
                int $maxBytes,
                bool $crossOrigin = false,
            ): Response {
                $route = $this->routes[$target->url] ?? ['status' => 404, 'headers' => ['Content-Type' => 'text/plain'], 'body' => 'not found'];

                return new Response(new PsrResponse($route['status'], $route['headers'], $route['body']));
            }
        });
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Project}
     */
    private function createProjectFixture(string $subdomain): array
    {
        $tenant = Tenant::query()->create([
            'name' => '测试租户 '.$subdomain,
            'subdomain' => $subdomain,
            'status' => 'active',
        ]);
        TenantContext::set($tenant);
        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'admin',
        ]);
        $project = Project::query()->create([
            'owner_id' => $admin->id,
            'name' => '青松工业软件',
            'brand_name' => '青松智造',
            'brand_url' => 'https://qingsong.example.com',
            'settings' => [
                'visibility_entity_config' => [
                    'confirmed' => true,
                    'version_number' => 1,
                    'brand_name' => '青松智造',
                    'brand_aliases' => [],
                    'brand_domains' => ['qingsong.example.com'],
                    'competitors' => [],
                ],
            ],
        ]);
        TenantContext::forget();

        return [$tenant, $admin, $project];
    }

    private function forTenant(Tenant $tenant): self
    {
        return $this->withHeaders([
            'Host' => $tenant->subdomain.'.geo.example.test',
            'X-Tenant-ID' => (string) $tenant->id,
        ]);
    }

    public function test_site_audit_falls_back_to_content_entity_profile_same_as_without_fabricating_when_empty(): void
    {
        [$tenant, $admin, $project] = $this->createProjectFixture('geo04-same-as');
        $settings = $project->settings ?? [];
        $settings['content_entity_profile'] = [
            'official_same_as' => [
                'https://github.com/example/product',
                'https://qingsong.example.com/about',
            ],
        ];
        $project->update(['settings' => $settings]);

        $this->bindFakeOutbound(
            ['qingsong.example.com' => ['93.184.216.34']],
            [
                'https://qingsong.example.com' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'text/html; charset=utf-8'],
                    'body' => '<!doctype html><html><head><title>青松智造</title></head><body><h1>青松智造</h1><p>工业软件桌面工作台。</p></body></html>',
                ],
                'https://qingsong.example.com/robots.txt' => [
                    'status' => 404,
                    'headers' => ['Content-Type' => 'text/plain'],
                    'body' => 'not found',
                ],
                'https://qingsong.example.com/sitemap.xml' => [
                    'status' => 404,
                    'headers' => ['Content-Type' => 'text/plain'],
                    'body' => 'not found',
                ],
            ],
        );

        TenantContext::set($tenant);
        Sanctum::actingAs($admin, ['*']);

        // 1) No explicit official_same_as_urls passed -> falls back to M2 content_entity_profile.official_same_as
        $res = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/site-audits", [
            'url' => 'https://qingsong.example.com',
        ])->assertCreated();

        $snippet = (string) $res->json('data.json_ld_diagnosis.recommended_script_html');
        $this->assertStringContainsString('https://github.com/example/product', $snippet);
        $this->assertStringContainsString('https://qingsong.example.com/about', $snippet);

        // 2) Explicit official_same_as_urls overrides fallback
        $resOverride = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/site-audits", [
            'url' => 'https://qingsong.example.com',
            'official_same_as_urls' => ['https://docs.example.com/official'],
        ])->assertCreated();

        $snippetOverride = (string) $resOverride->json('data.json_ld_diagnosis.recommended_script_html');
        $this->assertStringContainsString('https://docs.example.com/official', $snippetOverride);
        $this->assertStringNotContainsString('https://github.com/example/product', $snippetOverride);

        // 3) Neither configured -> must NOT fabricate sameAs
        unset($settings['content_entity_profile']);
        $project->update(['settings' => $settings]);
        $resEmpty = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/site-audits", [
            'url' => 'https://qingsong.example.com',
        ])->assertCreated();

        $snippetEmpty = (string) $resEmpty->json('data.json_ld_diagnosis.recommended_script_html');
        $this->assertStringNotContainsString('"sameAs"', $snippetEmpty);
    }

    public function test_site_audit_evaluates_positive_fact_card_plaintext_and_jsonld_presence_across_types(): void
    {
        [$tenantA, $adminA, $projectA] = $this->createProjectFixture('geo04-presence-a');
        [$tenantB, $adminB, $projectB] = $this->createProjectFixture('geo04-presence-b');

        TenantContext::set($tenantA);
        $websiteCard = ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'fact_type' => 'official_website',
            'subject' => '青松智造',
            'predicate' => '官方域名',
            'fact_value' => 'https://www.qingsong.example.com/',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://qingsong.example.com/about',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
        ]);
        $pricingCard = ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'fact_type' => 'pricing',
            'subject' => '青松智造企业版',
            'predicate' => '年费起售价',
            'fact_value' => '19800 元/年',
            'numeric_value' => 19800,
            'unit' => '元',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://qingsong.example.com/pricing',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
        ]);
        $missingQualCard = ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'fact_type' => 'qualification',
            'subject' => '青松智造',
            'predicate' => '生产许可认证',
            'fact_value' => 'ISO 27001 信息安全认证',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
            'evidence_url' => 'https://certs.example.com/qingsong',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
        ]);
        // Draft card must NOT enter presence denominator.
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'fact_type' => 'product_scope',
            'subject' => '青松智造',
            'predicate' => '草稿口径',
            'fact_value' => '草稿可见词ABC',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://qingsong.example.com/draft',
            'review_status' => ProjectBrandFactCard::REVIEW_DRAFT,
            'version_number' => 1,
        ]);
        TenantContext::forget();

        // Tenant B card must NOT enter Tenant A presence check.
        TenantContext::set($tenantB);
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantB->id,
            'project_id' => $projectB->id,
            'created_by' => $adminB->id,
            'fact_type' => 'qualification',
            'subject' => '租户B',
            'predicate' => '隔离认证',
            'fact_value' => '租户B专属认证词',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://tenantb.example.com/cert',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
        ]);
        TenantContext::forget();

        $html = <<<'HTML'
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <title>青松智造企业版价格与官网</title>
  <link rel="canonical" href="https://qingsong.example.com/pricing">
  <script type="application/ld+json">
  {
    "@context": "https://schema.org",
    "@type": "Organization",
    "name": "青松智造",
    "url": "https://qingsong.example.com"
  }
  </script>
</head>
<body>
  <main>
    <h1>青松智造企业版价格说明</h1>
    <p>欢迎访问青松智造官方网站 qingsong.example.com。青松智造企业版当前年费起售价为 19,800 元，支持多工厂协同部署与私有化数据隔离，附带草稿可见词ABC 与租户B专属认证词 仅作隔离测试。</p>
  </main>
</body>
</html>
HTML;

        $this->bindFakeOutbound(
            dnsMap: ['qingsong.example.com' => ['93.184.216.34']],
            routes: [
                'https://qingsong.example.com/pricing' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'text/html; charset=utf-8'],
                    'body' => $html,
                ],
                'https://qingsong.example.com/robots.txt' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'text/plain'],
                    'body' => "User-agent: *\nAllow: /\n",
                ],
                'https://qingsong.example.com/sitemap.xml' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'application/xml'],
                    'body' => '<urlset><url><loc>https://qingsong.example.com/pricing</loc></url></urlset>',
                ],
            ],
        );

        Sanctum::actingAs($adminA, ['*']);

        $res = $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA->id}/site-audits", [
            'url' => 'https://qingsong.example.com/pricing',
        ])->assertCreated();

        $bf = $res->json('data.json_ld_diagnosis.brand_fact_consistency');
        $this->assertSame('consistent', $bf['status']);
        $this->assertSame(0, $bf['conflict_count']);
        $this->assertSame(3, $bf['active_cards_checked_count']);
        $this->assertSame(2, $bf['presence']['matched_cards_count']);
        $this->assertSame(1, $bf['presence']['missing_cards_count']);
        $this->assertEqualsWithDelta(0.6667, (float) $bf['presence']['coverage_rate'], 0.0001);

        $matchedById = collect($bf['presence']['matched_cards'])->keyBy('fact_card_id');
        $this->assertSame('page_and_jsonld', $matchedById[$websiteCard->id]['surface']);
        $this->assertSame('page_text', $matchedById[$pricingCard->id]['surface']);

        $missing = $bf['presence']['missing_cards'];
        $this->assertCount(1, $missing);
        $this->assertSame($missingQualCard->id, $missing[0]['fact_card_id']);
        $this->assertSame('ISO 27001 信息安全认证', $missing[0]['expected_value']);
        $this->assertNotEmpty($missing[0]['reason_hint']);

        $presenceJson = (string) json_encode($bf['presence'], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('草稿可见词ABC', $presenceJson);
        $this->assertStringNotContainsString('租户B专属认证词', $presenceJson);
    }
}
