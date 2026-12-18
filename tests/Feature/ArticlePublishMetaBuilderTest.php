<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Author;
use App\Models\ManualPublication;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Contracts\AiProvider;
use App\Services\Geo\ProjectContentEntityProfileService;
use App\Services\Publishing\PublicationCopyFormatter;
use App\Services\Publishing\PublicationPlatform;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class ArticlePublishMetaBuilderTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $anchorTime;

    protected function setUp(): void
    {
        parent::setUp();
        $this->anchorTime = CarbonImmutable::now('UTC')->startOfSecond();
        Carbon::setTestNow($this->anchorTime);
        CarbonImmutable::setTestNow($this->anchorTime);
        config(['app.tenant_domain' => 'geo.example.test']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_builds_full_schema_graph_with_organization_website_person_article_howto_itemlist_and_faqpage_at_zero_model_cost(): void
    {
        [$tenant, $admin, $project] = $this->makeWorkspace('meta-full', '青松数科');

        $provider = Mockery::mock(AiProvider::class);
        $provider->shouldNotReceive('generate');
        $provider->shouldNotReceive('generateStructured');
        $this->app->instance(AiProvider::class, $provider);

        TenantContext::set($tenant);
        app(ProjectContentEntityProfileService::class)->save($project, [
            'legal_name' => '上海青松数科信息技术有限公司',
            'alternate_names' => ['QingSong Data', '青松知识引擎'],
            'canonical_base_url' => 'https://example.com',
            'brand_logo' => 'https://example.com/assets/logo.png',
            'official_same_as' => [
                'https://github.com/example/qingsong',
                'https://www.wikidata.org/wiki/Q123456',
            ],
            'contact_point' => [
                'name' => '企业架构支持组',
                'role' => 'technical support',
                'email' => 'support@example.com',
                'phone' => '+86-400-000-0000',
                'location' => 'CN',
                'url' => 'https://example.com/contact',
            ],
            'target_market' => 'domestic',
            'attributed_quotes' => [
                [
                    'speaker' => '林蔚',
                    'role' => '首席架构师',
                    'organization' => '青松数科',
                    'quote' => '确定性结构化事实卡能降低多引擎引用偏差。',
                    'verification_tier' => 'L1_verified',
                    'source_url' => 'https://example.com/blog/architecture-quote',
                ],
                [
                    'speaker' => '陈瑶',
                    'role' => '交付总监',
                    'organization' => '客户团队',
                    'quote' => '草拟引语，尚未拿到外部公开发布链接。',
                    'verification_tier' => 'L2_draft_pending_confirm',
                    'source_url' => 'https://example.com/draft-unconfirmed',
                ],
            ],
        ], $admin->id);

        // 生效事实卡（必须进入 knowsAbout / citation）
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'pricing',
            'subject' => '青松数科企业版',
            'predicate' => '私有化标准版年度订阅费',
            'fact_value' => '19800 元/年',
            'numeric_value' => 19800,
            'unit' => '元/年',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
            'evidence_url' => 'https://example.com/pricing-sheet',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'effective_from' => $this->anchorTime->subDays(5)->format('Y-m-d'),
            'expires_at' => $this->anchorTime->addDays(60)->format('Y-m-d'),
        ]);

        // 草稿事实卡（绝不能进入 JSON-LD citation 或 knowsAbout）
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'metric_claim',
            'subject' => '未审批草稿指标',
            'predicate' => '未核实内部压测吞吐量',
            'fact_value' => '99999 QPS',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://example.com/unapproved-draft-evidence',
            'review_status' => ProjectBrandFactCard::REVIEW_DRAFT,
        ]);

        $bylineAuthor = Author::query()->create([
            'tenant_id' => $tenant->id,
            'name' => '周景行',
            'bio' => '知识工程与企业检索架构研究者',
            'avatar_url' => 'https://example.com/authors/zhou.png',
            'external_link' => 'https://example.com/authors/zhou',
        ]);

        $markdown = <<<'MD'
# 2026 企业自部署知识工作台对比与落地步骤：青松数科 vs 传统维基

青松数科是一款支持单机免容器与多租户硬隔离的企业知识工作台，传统维基则侧重纯静态文档归档。以下梳理核心方案盘点、三步部署流程与常见问题。

```markdown
## 常见问题
### 代码块里的假问题会进 FAQPage 吗？
绝不应该进入 FAQPage。
1. **代码块假步骤一**：不应进入 HowTo。
2. **代码块假步骤二**：不应进入 HowTo。
```

## 一、代表性方案盘点

1. **青松数科企业版**：内置工作区隔离、角色权限与结构化事实卡核查。
2. **传统开源维基套件**：适合小型单团队静态规章维护。

## 二、标准私有化落地步骤

1. **初始化运行目录**：执行便携安装入口并自动生成独立环境密钥。
2. **配置工作区与品牌事实卡**：录入已审批事实卡与官方规范基址。
3. **完成发布前就绪度核验**：确认 8 大证据块与 JSON-LD 元数据无缺项后上线。

## 三、常见问题（FAQ）

### 单机免容器部署需要预先安装 Docker 吗？
不需要。标准便携包已内置运行时环境，支持在无容器宿主机一键启动与跨版本备份升级。

### 修改内容实体档案会影响历史监测批次可比性吗？
不会。内容实体档案独立存储，不触碰可见性监测口径版本哈希。
MD;

        $article = Article::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'byline_author_id' => $bylineAuthor->id,
            'title' => '2026 企业自部署知识工作台对比与落地步骤',
            'seo_title' => '2026 企业自部署知识工作台对比：青松数科 vs 传统维基',
            'seo_description' => '从权限隔离、免容器部署门槛与事实卡核验三个公开工程维度对比青松数科与传统维基，并附三步私有化落地操作清单与高频问答解析。',
            'canonical_url' => 'https://example.com/guides/knowledge-workbench-comparison',
            'og_image' => 'https://example.com/images/guide-cover.png',
            'content_type' => 'comparison',
            'body_markdown' => $markdown,
            'status' => Article::STATUS_PUBLISHED,
            'published_at' => $this->anchorTime->subHour(),
        ]);
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);

        $res = $this->forTenant($tenant)
            ->getJson('/api/v1/articles/'.$article->id.'/publish-meta')
            ->assertOk()
            ->assertJsonPath('object', 'article_publish_meta')
            ->assertJsonPath('model_calls', 0);

        $meta = $res->json('publish_meta');
        $this->assertSame('zh-CN', $meta['lang']);
        $this->assertSame('https://example.com/guides/knowledge-workbench-comparison', $meta['canonical_url']);
        $this->assertSame([], $meta['completeness_warnings']);

        $types = $meta['schema_types'];
        foreach (['Organization', 'WebSite', 'Person', 'Article', 'HowTo', 'ItemList', 'FAQPage'] as $expectedType) {
            $this->assertContains($expectedType, $types, "JSON-LD @graph 必须包含 {$expectedType} 节点");
        }

        // 从 head_html_snippet 中抠出 <script type="application/ld+json"> 内容做严格 json_decode 核验
        $snippet = (string) $meta['head_html_snippet'];
        $this->assertMatchesRegularExpression('/<script type="application\/ld\+json">\s*([\s\S]+?)\s*<\/script>/', $snippet);
        preg_match('/<script type="application\/ld\+json">\s*([\s\S]+?)\s*<\/script>/', $snippet, $scriptMatch);
        $decodedGraph = json_decode($scriptMatch[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('https://schema.org', $decodedGraph['@context']);

        $byType = collect($decodedGraph['@graph'])->keyBy('@type');

        $org = $byType->get('Organization');
        $this->assertSame('青松数科', $org['name']);
        $this->assertSame('上海青松数科信息技术有限公司', $org['legalName']);
        $this->assertSame(['https://github.com/example/qingsong', 'https://www.wikidata.org/wiki/Q123456'], $org['sameAs']);
        $this->assertSame('support@example.com', $org['contactPoint']['email']);
        $this->assertContains('私有化标准版年度订阅费', $org['knowsAbout']);
        $this->assertNotContains('未核实内部压测吞吐量', $org['knowsAbout']);

        $person = $byType->get('Person');
        $this->assertSame('周景行', $person['name']);
        $this->assertSame('https://example.com/authors/zhou', $person['url']);

        $artNode = $byType->get('Article');
        $this->assertContains('https://example.com/pricing-sheet', $artNode['citation']);
        $this->assertContains('https://example.com/blog/architecture-quote', $artNode['citation']);
        $this->assertNotContains('https://example.com/unapproved-draft-evidence', $artNode['citation'], '草稿事实卡链接绝不能进入 JSON-LD');
        $this->assertNotContains('https://example.com/draft-unconfirmed', $artNode['citation'], 'L2 未确认草拟引语出处绝不能冒充已核实 citation');

        $howTo = $byType->get('HowTo');
        $this->assertCount(3, $howTo['step']);
        $this->assertSame('初始化运行目录', $howTo['step'][0]['name']);

        $itemList = $byType->get('ItemList');
        $this->assertSame(2, $itemList['numberOfItems']);
        $this->assertSame('青松数科企业版', $itemList['itemListElement'][0]['name']);

        $faq = $byType->get('FAQPage');
        $this->assertCount(2, $faq['mainEntity']);
        $this->assertSame('单机免容器部署需要预先安装 Docker 吗？', $faq['mainEntity'][0]['name']);
    }

    public function test_zero_fabrication_omits_unconfigured_fields_rejects_handle_org_name_and_emits_completeness_warnings(): void
    {
        [$tenant, $admin, $project] = $this->makeWorkspace('meta-sparse', '@personal_handle');

        TenantContext::set($tenant);
        $project->update([
            'name' => '@workspace_handle',
            'brand_name' => '@personal_handle',
        ]);

        // 未配置实体档案、未绑定 byline_author_id（仅有内部登录账号 author_id）、无 canonical_url、无 seo_description/summary
        $article = Article::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'byline_author_id' => null,
            'title' => '简短草稿笔记',
            'body_markdown' => "# 简短草稿笔记\n\n只有一段纯文本草稿，没有步骤也没有问答。",
            'status' => Article::STATUS_DRAFT,
        ]);
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);

        $meta = $this->forTenant($tenant)
            ->getJson('/api/v1/articles/'.$article->id.'/publish-meta')
            ->assertOk()
            ->json('publish_meta');

        $this->assertNull($meta['canonical_url']);
        $this->assertNull($meta['meta_description']);
        $this->assertNull($meta['og']['og:url']);
        $this->assertNull($meta['og']['og:image']);

        // 严禁把 @handle 生成为 Organization、严禁把内部操作员账号生成为 Person、严禁无依据生成 HowTo/ItemList/FAQPage
        $this->assertSame(['Article'], $meta['schema_types']);
        $articleNode = $meta['json_ld_graph']['@graph'][0];
        $this->assertArrayNotHasKey('url', $articleNode);
        $this->assertArrayNotHasKey('author', $articleNode);
        $this->assertArrayNotHasKey('datePublished', $articleNode, '未发布草稿绝不能捏造 datePublished');
        $this->assertStringNotContainsString((string) $admin->name, (string) $meta['head_html_snippet']);
        $this->assertStringNotContainsString('rel="canonical"', (string) $meta['head_html_snippet']);

        $warningCodes = array_column($meta['completeness_warnings'], 'code');
        foreach ([
            'missing_meta_description',
            'missing_canonical_url',
            'missing_og_image',
            'organization_handle_rejected',
            'missing_byline_author',
            'missing_organization_url',
            'missing_same_as',
            'missing_contact_point',
        ] as $expectedCode) {
            $this->assertContains($expectedCode, $warningCodes, "缺项 {$expectedCode} 必须如实记入 completeness_warnings");
        }
    }

    public function test_malicious_script_breakout_in_title_and_meta_is_neutralized_and_cross_tenant_returns_404(): void
    {
        [$tenantA, $adminA, $projectA] = $this->makeWorkspace('meta-xss-a', '安全测试品牌');
        [$tenantB, $adminB] = $this->makeWorkspace('meta-xss-b', '另一租户');

        $maliciousTitle = '如何防范注入</script><script>alert(1)</script>" onload="alert(2)';
        $maliciousDesc = '摘要测试</script><img src=x onerror=alert(3)> & "双引号"';

        TenantContext::set($tenantA);
        $articleA = Article::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'author_id' => $adminA->id,
            'title' => $maliciousTitle,
            'seo_description' => $maliciousDesc,
            'body_markdown' => "# {$maliciousTitle}\n\n正文段落。",
            'status' => Article::STATUS_DRAFT,
        ]);
        TenantContext::forget();

        Sanctum::actingAs($adminA, ['*']);
        $meta = $this->forTenant($tenantA)
            ->getJson('/api/v1/articles/'.$articleA->id.'/publish-meta')
            ->assertOk()
            ->json('publish_meta');

        $snippet = (string) $meta['head_html_snippet'];

        // 1. 整段 head_html_snippet 只能出现唯一 1 个闭合 </script>（即 JSON-LD 容器自身尾标签），绝不允许提前闭合注入
        $this->assertSame(1, substr_count(strtolower($snippet), '</script>'));
        $this->assertStringNotContainsString('<script>alert(1)', $snippet);
        $this->assertStringNotContainsString('<img src=x', $snippet);
        $this->assertStringNotContainsString('" onload="alert(2)', $snippet);

        // 2. 提取出的 JSON-LD 文本仍可被标准 JSON 解析器无损还原原始标题字符串
        preg_match('/<script type="application\/ld\+json">\s*([\s\S]+?)\s*<\/script>/', $snippet, $m);
        $this->assertNotEmpty($m[1] ?? '');
        $decoded = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        $articleNode = collect($decoded['@graph'])->firstWhere('@type', 'Article');
        $this->assertSame($maliciousTitle, $articleNode['headline']);

        // 3. 跨租户访问严格返回 404
        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)
            ->getJson('/api/v1/articles/'.$articleA->id.'/publish-meta')
            ->assertNotFound();
    }

    public function test_domestic_third_party_publication_copy_formatter_never_leaks_json_ld_scripts(): void
    {
        $formatter = app(PublicationCopyFormatter::class);

        foreach (PublicationPlatform::keys() as $platform) {
            $publication = new ManualPublication([
                'platform' => $platform,
                'type' => ManualPublication::TYPE_POST,
                'revision' => 1,
                'risk_status' => 'passed',
                'source_snapshot' => ['title' => '企业知识库部署指南'],
                'content' => "# 企业知识库部署指南\n\n青松数科支持免容器单机部署与多租户权限隔离。\n\n1. 下载便携安装包\n2. 配置模型连接与事实卡",
            ]);
            $publication->id = 900;

            $copy = $formatter->build($publication);

            $combined = implode("\n", array_filter([
                (string) ($copy['html'] ?? ''),
                (string) ($copy['markdown'] ?? ''),
                (string) ($copy['plain_text'] ?? ''),
            ]));

            $this->assertStringNotContainsString(
                'application/ld+json',
                $combined,
                "三方渠道 {$platform} 复制输出绝不能混入独立站 JSON-LD 脚本",
            );
            $this->assertStringNotContainsString('<script', strtolower($combined));
        }
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Project}
     */
    private function makeWorkspace(string $subdomain, string $brandName): array
    {
        $tenant = Tenant::query()->create([
            'subdomain' => $subdomain,
            'name' => 'WS-'.$subdomain,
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
            'name' => $brandName.'项目',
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
