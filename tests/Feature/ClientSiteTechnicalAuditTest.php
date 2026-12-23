<?php

namespace Tests\Feature;

use App\Contracts\Outbound\HostResolver;
use App\Contracts\Outbound\OutboundTransport;
use App\Models\Article;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\ProjectSiteAudit;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\ResolvedOutboundTarget;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;
use App\Services\Outbound\SecurePendingRequest;
use App\Services\SiteAudit\SiteAuditMarkdownExporter;
use App\Support\TenantContext;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

class ClientSiteTechnicalAuditTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{method:string,url:string,ip:string,max_bytes:int}> */
    private array $outboundCalls = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['app.tenant_domain' => 'geo.example.test']);
    }

    public function test_ssrf_private_loopback_redirect_and_non_http_schemes_are_blocked_with_zero_persisted_reports(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('ssrf-guard');
        $project = $this->createProjectFor($tenant, $admin, '星河科技', 'https://xinghe.example.com');

        // 域名 redirect.example.com 解析为测试公网 IP，但其 302 Location 跳向内网 10.0.0.8；
        // internal-dns.example.com 直接解析为私网 172.16.10.5。
        $this->bindFakeOutbound(
            dnsMap: [
                'redirect.example.com' => ['93.184.216.34'],
                'internal-dns.example.com' => ['172.16.10.5'],
                'scheme.example.com' => ['93.184.216.34'],
            ],
            routes: [
                'https://redirect.example.com/landing' => [
                    'status' => 302,
                    'headers' => ['Location' => 'http://10.0.0.8/internal-admin'],
                    'body' => '',
                ],
                'https://redirect.example.com/loopback-hop' => [
                    'status' => 301,
                    'headers' => ['Location' => 'http://127.0.0.1:8080/health'],
                    'body' => '',
                ],
            ],
        );

        Sanctum::actingAs($admin, ['*']);

        $blockedCases = [
            ['url' => 'http://127.0.0.1/admin', 'expected_code' => 'private_address', 'expected_calls' => 0],
            ['url' => 'http://10.0.0.1/secret', 'expected_code' => 'private_address', 'expected_calls' => 0],
            ['url' => 'http://169.254.169.254/latest/meta-data/', 'expected_code' => 'private_address', 'expected_calls' => 0],
            ['url' => 'http://[::1]/local', 'expected_code' => 'private_address', 'expected_calls' => 0],
            ['url' => 'https://internal-dns.example.com/page', 'expected_code' => 'private_address', 'expected_calls' => 0],
            ['url' => 'ftp://scheme.example.com/resource.html', 'expected_code' => 'invalid_scheme', 'expected_calls' => 0],
            ['url' => 'file:///etc/passwd', 'expected_code' => 'invalid_scheme', 'expected_calls' => 0],
            ['url' => 'javascript:alert(1)', 'expected_code' => 'invalid_scheme', 'expected_calls' => 0],
            // 第一跳公网允许，第二跳指向内网/回环时在发包前被 SafeOutboundHttpClient 拦死
            ['url' => 'https://redirect.example.com/landing', 'expected_code' => 'private_address', 'expected_calls' => 1],
            ['url' => 'https://redirect.example.com/loopback-hop', 'expected_code' => 'private_address', 'expected_calls' => 1],
        ];

        foreach ($blockedCases as $case) {
            $this->outboundCalls = [];

            $response = $this->forTenant($tenant)->postJson(
                '/api/v1/projects/'.$project->id.'/site-audits',
                ['url' => $case['url']],
            );

            $response->assertStatus(422)
                ->assertJsonPath('error_code', $case['expected_code']);

            $this->assertCount(
                $case['expected_calls'],
                $this->outboundCalls,
                '出站拦截断言不符：'.$case['url'],
            );
            foreach ($this->outboundCalls as $call) {
                $this->assertSame('93.184.216.34', $call['ip'], '绝不能向私网或回环地址发出真实传输请求');
            }
        }

        $this->assertSame(
            0,
            ProjectSiteAudit::withoutGlobalScopes()->count(),
            '被出站安全链拒绝的请求绝不能落库生成任何体检报告',
        );
        Http::assertNothingSent();
    }

    public function test_audit_evaluates_oai_searchbot_vs_gptbot_tiers_and_ready_verdict_without_penalizing_training_block(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('bots-tier');
        $project = $this->createProjectFor($tenant, $admin, '星河协作', 'https://xinghe.example.com');

        $prose = str_repeat('星河协作是面向研发与产品团队的企业级项目协同工作台，提供里程碑追踪与技术文档管理能力。', 6);
        $html = <<<HTML
        <!DOCTYPE html>
        <html lang="zh-CN">
        <head>
          <title>星河协作企业版功能指南 — 星河协作</title>
          <meta name="description" content="星河协作企业版核心功能与部署说明。">
          <link rel="canonical" href="https://www.xinghe.example.com/products/enterprise">
          <script type="application/ld+json">
          {
            "@context": "https://schema.org",
            "@graph": [
              {
                "@type": "Organization",
                "name": "星河协作",
                "url": "https://www.xinghe.example.com/"
              },
              {
                "@type": "Product",
                "name": "星河协作企业版功能指南",
                "description": "星河协作企业版核心功能与部署说明。",
                "url": "https://www.xinghe.example.com/products/enterprise",
                "brand": { "@type": "Brand", "name": "星河协作" }
              }
            ]
          }
          </script>
        </head>
        <body>
          <main>
            <h1>星河协作企业版功能指南</h1>
            <p>{$prose}</p>
          </main>
        </body>
        </html>
        HTML;

        $robotsTxt = <<<'TXT'
User-agent: *
Disallow: /products/
Allow: /products/enterprise

User-agent: OAI-SearchBot
Allow: /products/

User-agent: GPTBot
Disallow: /

User-agent: Google-Extended
Disallow: /

User-agent: ClaudeBot
Disallow: /
TXT;

        $sitemapXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
  <url><loc>https://www.xinghe.example.com/</loc></url>
  <url><loc>https://www.xinghe.example.com/products/enterprise</loc></url>
</urlset>
XML;

        $this->bindFakeOutbound(
            dnsMap: [
                'xinghe.example.com' => ['93.184.216.34'],
                'www.xinghe.example.com' => ['93.184.216.34'],
            ],
            routes: [
                'http://xinghe.example.com/products/enterprise' => [
                    'status' => 301,
                    'headers' => ['Location' => 'https://www.xinghe.example.com/products/enterprise'],
                    'body' => '',
                ],
                'https://www.xinghe.example.com/products/enterprise' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'text/html; charset=UTF-8'],
                    'body' => $html,
                ],
                'https://www.xinghe.example.com/robots.txt' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'text/plain; charset=UTF-8'],
                    'body' => $robotsTxt,
                ],
                'https://www.xinghe.example.com/sitemap.xml' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'application/xml; charset=UTF-8'],
                    'body' => $sitemapXml,
                ],
            ],
        );

        Sanctum::actingAs($admin, ['*']);

        $res = $this->forTenant($tenant)->postJson(
            '/api/v1/projects/'.$project->id.'/site-audits',
            [
                'url' => 'http://xinghe.example.com/products/enterprise',
                'official_same_as_urls' => ['https://github.com/example-org/xinghe'],
            ],
        )->assertCreated();

        $data = $res->json('data');
        $this->assertSame('ready', $data['verdict'], '训练爬虫受限不应导致搜索就绪站点降级');
        $this->assertSame('https://www.xinghe.example.com/products/enterprise', $data['final_url']);
        $this->assertSame(1, $data['crawl_facts']['redirect_count']);
        $this->assertSame('self', $data['crawl_facts']['canonical']['status']);
        $this->assertTrue($data['crawl_facts']['sitemap']['exists']);
        $this->assertTrue($data['crawl_facts']['sitemap']['contains_target_url']);
        $this->assertStringContainsString('成功抓取不等于已被搜索引擎收录', $data['crawl_facts']['crawl_disclaimer']);

        $this->assertSame('all_allowed', $data['robots_diagnosis']['search_status']);
        $this->assertSame('all_restricted', $data['robots_diagnosis']['training_status']);
        $this->assertStringContainsString('无需为提升搜索可见性而放行训练爬虫', $data['robots_diagnosis']['guidance']);

        $searchMap = collect($data['robots_diagnosis']['search_bots'])->keyBy('bot');
        $trainingMap = collect($data['robots_diagnosis']['training_bots'])->keyBy('bot');
        $this->assertTrue($searchMap['OAI-SearchBot']['allowed']);
        $this->assertTrue($searchMap['Googlebot']['allowed']);
        $this->assertFalse($trainingMap['GPTBot']['allowed']);
        $this->assertFalse($trainingMap['Google-Extended']['allowed']);
        $this->assertFalse($trainingMap['ClaudeBot']['allowed']);

        $this->assertSame(['https://github.com/example-org/xinghe'], $data['json_ld_diagnosis']['same_as_links_used']);
        $this->assertStringContainsString('https://github.com/example-org/xinghe', $data['json_ld_diagnosis']['recommended_script_html']);

        // Markdown 导出保留分层提示与免责声明
        $mdExport = $this->forTenant($tenant)
            ->get('/api/v1/projects/'.$project->id.'/site-audits/'.$data['id'].'/export/markdown')
            ->assertOk();
        $markdown = (string) $mdExport->getContent();
        $this->assertStringContainsString('搜索检索爬虫', $markdown);
        $this->assertStringContainsString('模型训练爬虫', $markdown);
        $this->assertStringContainsString('无需为提升搜索可见性而放行训练爬虫', $markdown);
        $this->assertStringContainsString('成功抓取不等于已被搜索引擎收录', $markdown);
    }

    public function test_noindex_canonical_mismatch_and_json_ld_syntax_vs_missing_vs_conflict_separation(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('schema-sep');
        $project = $this->createProjectFor($tenant, $admin, '云帆数据', 'https://yunfan.example.com');

        $html = <<<'HTML'
        <!DOCTYPE html>
        <html lang="zh-CN">
        <head>
          <title>云帆数据 2026 实时湖仓技术白皮书</title>
          <meta name="robots" content="index, nosnippet">
          <link rel="canonical" href="https://yunfan.example.com/legacy-home">
          <script type="application/ld+json">
          { "@context": "https://schema.org", "@type": "Organization", broken_json }
          </script>
          <script type="application/ld+json">
          {
            "@context": "https://schema.org",
            "@graph": [
              {
                "@type": "Organization",
                "name": "毫不相干的外站机构",
                "url": "https://unrelated-vendor.example.org/"
              },
              {
                "@type": "Article",
                "headline": "2019 线下沙龙抽奖活动回顾",
                "url": "https://yunfan.example.com/wrong-article-slug"
              },
              {
                "@type": "FAQPage",
                "mainEntity": [
                  {
                    "@type": "Question",
                    "name": "页面上完全不存在的暗藏刷词问题？",
                    "acceptedAnswer": { "@type": "Answer", "text": "暗藏答案" }
                  }
                ]
              }
            ]
          }
          </script>
        </head>
        <body>
          <article>
            <h1>云帆数据 2026 实时湖仓技术白皮书</h1>
            <p>本文介绍云帆数据实时湖仓架构在金融与制造场景中的流批一体实践细节。</p>
          </article>
        </body>
        </html>
        HTML;

        $this->bindFakeOutbound(
            dnsMap: ['yunfan.example.com' => ['93.184.216.34']],
            routes: [
                'https://yunfan.example.com/whitepaper' => [
                    'status' => 200,
                    'headers' => [
                        'Content-Type' => 'text/html; charset=UTF-8',
                        'X-Robots-Tag' => 'googlebot: noindex',
                    ],
                    'body' => $html,
                ],
                'https://yunfan.example.com/robots.txt' => ['status' => 404, 'body' => ''],
                'https://yunfan.example.com/sitemap.xml' => ['status' => 404, 'body' => ''],
            ],
        );

        Sanctum::actingAs($admin, ['*']);

        $res = $this->forTenant($tenant)->postJson(
            '/api/v1/projects/'.$project->id.'/site-audits',
            ['url' => 'https://yunfan.example.com/whitepaper'],
        )->assertCreated();

        $data = $res->json('data');
        $this->assertSame('blocked', $data['verdict'], 'X-Robots-Tag 含 noindex 必须判为索引阻断');
        $this->assertTrue($data['crawl_facts']['indexability']['has_noindex']);
        $this->assertTrue($data['crawl_facts']['indexability']['has_nosnippet']);
        $this->assertSame('cross_page', $data['crawl_facts']['canonical']['status']);
        $this->assertSame('https://yunfan.example.com/legacy-home', $data['crawl_facts']['canonical']['resolved_url']);

        $jsonLd = $data['json_ld_diagnosis'];
        $this->assertSame(2, $jsonLd['block_count']);
        $this->assertSame(1, $jsonLd['invalid_block_count']);
        $this->assertCount(1, $jsonLd['syntax_errors']);
        $this->assertSame(1, $jsonLd['syntax_errors'][0]['block_index']);

        // 缺失字段与事实冲突严格分离
        $missingFieldNames = array_column($jsonLd['missing_fields'], 'field');
        $conflictFieldNames = array_column($jsonLd['fact_conflicts'], 'field');

        $this->assertContains('Article.datePublished', $missingFieldNames);
        $this->assertContains('Article.author', $missingFieldNames);
        $this->assertContains('Article.publisher', $missingFieldNames);
        $this->assertNotContains('Article.headline', $missingFieldNames);

        $this->assertContains('Organization.name', $conflictFieldNames);
        $this->assertContains('Organization.url', $conflictFieldNames);
        $this->assertContains('Article.headline', $conflictFieldNames);
        $this->assertContains('Article.url', $conflictFieldNames);
        $this->assertContains('FAQPage.mainEntity[0].name', $conflictFieldNames);
        $this->assertNotContains('Article.datePublished', $conflictFieldNames);

        // 修复片段使用已确认品牌与真实可见标题，未传 sameAs 时绝不编造 sameAs，且剔除不可见 FAQ
        $snippet = (string) $jsonLd['recommended_json_ld'];
        $decodedSnippet = json_decode($snippet, true);
        $this->assertIsArray($decodedSnippet);
        $this->assertSame([], $jsonLd['same_as_links_used']);
        $this->assertStringNotContainsString('sameAs', $snippet);
        $this->assertStringContainsString('云帆数据', $snippet);
        $this->assertStringContainsString('云帆数据 2026 实时湖仓技术白皮书', $snippet);
        $this->assertStringNotContainsString('2019 线下沙龙抽奖活动回顾', $snippet);
        $this->assertStringNotContainsString('页面上完全不存在的暗藏刷词问题', $snippet);

        // 可单独下载 JSON-LD 片段文件
        $this->forTenant($tenant)
            ->get('/api/v1/projects/'.$project->id.'/site-audits/'.$data['id'].'/export/jsonld')
            ->assertOk()
            ->assertSee('<script type="application/ld+json">', false);
    }

    public function test_llms_txt_draft_contains_only_user_confirmed_public_urls_and_never_leaks_private_knowledge_base(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('llms-privacy');
        $project = $this->createProjectFor($tenant, $admin, '清流协作', 'https://qingliu-demo.example.com');

        // 预置当前工作区与项目的私有知识库、文档切片和未发布草稿，验证绝不会混入 llms.txt！
        TenantContext::set($tenant);
        $kb = KnowledgeBase::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'name' => 'PRIVATE_KB_内部底价与客户名单',
            'description' => '绝密内部知识库描述',
            'status' => 'active',
        ]);
        $doc = KnowledgeDocument::query()->create([
            'tenant_id' => $tenant->id,
            'knowledge_base_id' => $kb->id,
            'project_id' => $project->id,
            'uploaded_by' => $admin->id,
            'title' => 'PRIVATE_DOC_2026渠道返点协议',
            'source_type' => 'url',
            'source_url' => 'https://internal-wiki.example.com/rebate-secret',
            'status' => 'ready',
            'chunk_count' => 1,
        ]);
        KnowledgeChunk::query()->create([
            'tenant_id' => $tenant->id,
            'document_id' => $doc->id,
            'chunk_index' => 0,
            'content' => 'PRIVATE_CHUNK_核心大客户折扣底线为六五折，严禁对外公开。',
            'token_count' => 24,
        ]);
        Article::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'title' => 'PRIVATE_DRAFT_尚未审核的内部初稿',
            'body_markdown' => '草稿内容不应进入公开导航',
            'status' => 'editing',
        ]);
        TenantContext::forget();

        $this->bindFakeOutbound(
            dnsMap: ['qingliu-demo.example.com' => ['93.184.216.34']],
            routes: [
                'https://qingliu-demo.example.com/' => '<!DOCTYPE html><html><head><title>清流协作官网</title><link rel="canonical" href="https://qingliu-demo.example.com/"></head><body><h1>清流协作</h1><p>公开产品介绍正文。</p></body></html>',
                'https://qingliu-demo.example.com/robots.txt' => "User-agent: *\nAllow: /\n",
                'https://qingliu-demo.example.com/sitemap.xml' => ['status' => 404, 'body' => ''],
            ],
        );

        Sanctum::actingAs($admin, ['*']);

        $auditId = (int) $this->forTenant($tenant)->postJson(
            '/api/v1/projects/'.$project->id.'/site-audits',
            ['url' => 'https://qingliu-demo.example.com/'],
        )->assertCreated()->json('data.id');

        // 未确认公开时拒绝生成
        $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/site-audits/{$auditId}/llms-txt",
            [
                'confirmed_public' => false,
                'entries' => [['url' => 'https://qingliu-demo.example.com/docs', 'title' => '公开文档']],
            ],
        )->assertStatus(422);

        // 混入内网 URL 时拒绝生成
        $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/site-audits/{$auditId}/llms-txt",
            [
                'confirmed_public' => true,
                'entries' => [['url' => 'http://192.168.1.20/internal-doc', 'title' => '内网地址']],
            ],
        )->assertStatus(422);

        // 仅提交用户确认的公开 URL 时成功生成
        $draftRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/site-audits/{$auditId}/llms-txt",
            [
                'confirmed_public' => true,
                'site_title' => '清流协作',
                'site_summary' => '面向敏捷团队的公开文档入口',
                'entries' => [
                    [
                        'url' => 'https://qingliu-demo.example.com/',
                        'title' => '官网首页',
                        'description' => '产品概览与核心能力',
                        'section' => '核心公开页面',
                    ],
                    [
                        'url' => 'https://qingliu-demo.example.com/docs/quickstart',
                        'title' => '快速上手指南',
                        'description' => '公开部署与使用说明',
                        'section' => '产品文档',
                    ],
                ],
            ],
        )->assertOk();

        $draft = $draftRes->json('data');
        $this->assertTrue($draft['is_experimental']);
        $this->assertStringContainsString('可选信息整理实验交付', $draft['experimental_notice']);
        $this->assertStringContainsString('不保证提升收录、排名或引用', $draft['experimental_notice']);

        $llmsDownload = (string) $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/site-audits/{$auditId}/export/llms")
            ->assertOk()
            ->getContent();

        $reportDownload = (string) $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/site-audits/{$auditId}/export/markdown")
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('- [官网首页](https://qingliu-demo.example.com/): 产品概览与核心能力', $llmsDownload);
        $this->assertStringContainsString('- [快速上手指南](https://qingliu-demo.example.com/docs/quickstart): 公开部署与使用说明', $llmsDownload);

        foreach ([
            'PRIVATE_KB_内部底价与客户名单',
            '绝密内部知识库描述',
            'PRIVATE_DOC_2026渠道返点协议',
            'internal-wiki.example.com/rebate-secret',
            'PRIVATE_CHUNK_核心大客户折扣底线',
            'PRIVATE_DRAFT_尚未审核的内部初稿',
        ] as $secretMarker) {
            $this->assertStringNotContainsString($secretMarker, $draft['markdown']);
            $this->assertStringNotContainsString($secretMarker, $llmsDownload);
            $this->assertStringNotContainsString($secretMarker, $reportDownload);
        }
    }

    public function test_cross_tenant_and_cross_project_isolation_and_read_only_token_scopes(): void
    {
        [$tenantA, $adminA] = $this->createTenantAdmin('ws-audit-a');
        [$tenantB, $adminB] = $this->createTenantAdmin('ws-audit-b');

        $projectA1 = $this->createProjectFor($tenantA, $adminA, '甲品牌一', 'https://a1.example.com');
        $projectA2 = $this->createProjectFor($tenantA, $adminA, '甲品牌二', 'https://a2.example.com');
        $projectB1 = $this->createProjectFor($tenantB, $adminB, '乙品牌机密项目', 'https://b1.example.com');

        $this->bindFakeOutbound(
            dnsMap: ['b1.example.com' => ['93.184.216.34'], 'a1.example.com' => ['93.184.216.34']],
            routes: [
                'https://b1.example.com/' => '<!DOCTYPE html><html><head><title>乙工作区站点</title></head><body><h1>乙工作区</h1></body></html>',
                'https://a1.example.com/' => '<!DOCTYPE html><html><head><title>甲项目一站点</title></head><body><h1>甲项目一</h1></body></html>',
            ],
        );

        Sanctum::actingAs($adminB, ['*']);
        $auditBId = (int) $this->forTenant($tenantB)->postJson(
            "/api/v1/projects/{$projectB1->id}/site-audits",
            ['url' => 'https://b1.example.com/'],
        )->assertCreated()->json('data.id');

        Sanctum::actingAs($adminA, ['*']);
        $auditA1Id = (int) $this->forTenant($tenantA)->postJson(
            "/api/v1/projects/{$projectA1->id}/site-audits",
            ['url' => 'https://a1.example.com/'],
        )->assertCreated()->json('data.id');

        // 1. 工作区 A 无法读取、生成 llms.txt 或导出工作区 B 的快照（全部 404）
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectB1->id}/site-audits")->assertNotFound();
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectB1->id}/site-audits/{$auditBId}")->assertNotFound();
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA1->id}/site-audits/{$auditBId}")->assertNotFound();
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectB1->id}/site-audits", ['url' => 'https://a1.example.com/'])->assertNotFound();
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA1->id}/site-audits/{$auditBId}/llms-txt", [
            'confirmed_public' => true,
            'entries' => [['url' => 'https://a1.example.com/']],
        ])->assertNotFound();
        $this->forTenant($tenantA)->get("/api/v1/projects/{$projectB1->id}/site-audits/{$auditBId}/export/markdown")->assertNotFound();
        $this->forTenant($tenantA)->get("/api/v1/projects/{$projectA1->id}/site-audits/{$auditBId}/export/json")->assertNotFound();

        // 2. 同工作区内项目 A2 无法通过路径串读或修改项目 A1 的快照（全部 404）
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA2->id}/site-audits/{$auditA1Id}")->assertNotFound();
        $this->forTenant($tenantA)->get("/api/v1/projects/{$projectA2->id}/site-audits/{$auditA1Id}/export/markdown")->assertNotFound();
        $this->assertSame([], $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA2->id}/site-audits")->assertOk()->json('data'));

        // 3. 机器令牌只读 scope (projects:read) 可读不可写
        $readOnlyToken = $adminA->createToken('audit-reader', ['projects:read'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withHeader('X-Tenant', $tenantA->subdomain)
            ->withToken($readOnlyToken)
            ->getJson("/api/v1/projects/{$projectA1->id}/site-audits/{$auditA1Id}")
            ->assertOk()
            ->assertJsonPath('data.id', $auditA1Id);

        $this->withHeader('X-Tenant', $tenantA->subdomain)
            ->withToken($readOnlyToken)
            ->postJson("/api/v1/projects/{$projectA1->id}/site-audits", ['url' => 'https://a1.example.com/'])
            ->assertForbidden();
    }

    public function test_public_url_transport_timeout_persists_blocked_diagnostic_snapshot_while_ssrf_remains_rejected(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('site-timeout');
        $project = $this->createProjectFor($tenant, $admin, '远航制造', 'https://slow-site.example.com');

        $this->bindFakeOutbound(
            dnsMap: ['slow-site.example.com' => ['93.184.216.34']],
            routes: [
                'https://slow-site.example.com/' => ['throw_failed' => true],
            ],
        );

        Sanctum::actingAs($admin, ['*']);

        $res = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/site-audits",
            ['url' => 'https://slow-site.example.com/'],
        )->assertCreated();

        $auditId = (int) $res->json('data.id');
        $this->assertGreaterThan(0, $auditId);
        $this->assertSame('blocked', $res->json('data.verdict'));
        $this->assertNull($res->json('data.http_status'));
        $this->assertSame('timeout', $res->json('data.fetch_status'));
        $this->assertSame('timeout', $res->json('data.crawl_facts.fetch_status'));
        $this->assertSame('unreachable', $res->json('data.robots_diagnosis.search_status'));
        $this->assertSame('skipped_unavailable_html', $res->json('data.json_ld_diagnosis.status'));
        $this->assertCount(1, $this->outboundCalls, '超时后不应继续探测 robots.txt 或 sitemap.xml');

        // 导出的 Markdown 报告应清晰呈现连接超时诊断证据
        $md = (string) $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/site-audits/{$auditId}/export/markdown")
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('连接超时', $md);
        $this->assertStringContainsString('未核验', $md);

        // 私网地址仍严格拒绝 422 且不增加落库记录
        $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/site-audits",
            ['url' => 'http://127.0.0.1/internal'],
        )->assertStatus(422)->assertJsonPath('error_code', 'private_address');

        $this->assertSame(1, ProjectSiteAudit::withoutGlobalScopes()->where('project_id', $project->id)->count());
    }

    public function test_encoding_and_generic_outbound_blocks_do_not_report_misleading_invalid_url(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('encoding-audit');
        $project = $this->createProjectFor($tenant, $admin, '青岚测试', 'https://encoded-site.example.com/');

        $this->bindFakeOutbound(
            dnsMap: [
                'encoded-site.example.com' => ['93.184.216.34'],
                'blocked-site.example.com' => ['93.184.216.34'],
            ],
            routes: [
                'https://encoded-site.example.com/' => ['throw_blocked' => 'encoded_response_forbidden'],
                'https://blocked-site.example.com/' => ['throw_blocked' => 'unexpected_policy_gate'],
            ],
        );
        Sanctum::actingAs($admin, ['*']);

        $encRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/site-audits",
            ['url' => 'https://encoded-site.example.com/'],
        )->assertStatus(422);
        $encRes->assertJsonPath('error_code', 'unsupported_encoding');
        $this->assertStringContainsString('压缩响应', (string) $encRes->json('message'));
        $this->assertStringNotContainsString('http:// 或 https://', (string) $encRes->json('message'));

        $genRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/site-audits",
            ['url' => 'https://blocked-site.example.com/'],
        )->assertStatus(422);
        $genRes->assertJsonPath('error_code', 'blocked');
        $this->assertStringNotContainsString('http:// 或 https://', (string) $genRes->json('message'));

        // Explicit URL syntax errors still map to invalid_url.
        $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/site-audits",
            ['url' => 'https://user:pass@example.com/'],
        )->assertStatus(422)->assertJsonPath('error_code', 'invalid_url');
    }

    public function test_audit_detects_heavy_script_and_image_blindspots_and_zero_fact_card_plaintext_coverage_without_breaking_legacy_snapshots(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('blindspot-audit');
        $project = $this->createProjectFor($tenant, $admin, '青松智造', 'https://blindspot.example.com');

        TenantContext::set($tenant);
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'qualification',
            'subject' => '青松智造',
            'predicate' => '质量体系认证',
            'fact_value' => 'ISO 9001 质量管理体系认证',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://blindspot.example.com/certs',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
        ]);
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'metric_claim',
            'subject' => '青松智造',
            'predicate' => '年交付产能',
            'fact_value' => '50000 套',
            'numeric_value' => 50000,
            'unit' => '套',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://blindspot.example.com/capacity',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
        ]);
        TenantContext::forget();

        $heavyScript = str_repeat('window.__STATE__ = window.__STATE__ || {};', 5600); // ~230KB inline script
        $images = implode("\n", [
            '<img src="/assets/cert-iso9001.jpg" alt="" class="detail-img">',
            '<img src="/assets/spec-sheet.png" alt="">',
            '<img src="/assets/banner-1.jpg" alt="">',
            '<img src="/assets/banner-2.jpg" alt="">',
            '<img src="/assets/banner-3.jpg" alt="">',
            '<img src="/assets/banner-4.jpg" alt="">',
            '<img src="/assets/banner-5.jpg" alt="">',
            '<img src="/assets/banner-6.jpg" alt="">',
            '<img src="/assets/banner-7.jpg" alt="">',
            '<img src="/assets/logo.png" alt="青松智造 Logo">',
        ]);
        $html = <<<HTML
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <title>青松智造产品页</title>
  <link rel="canonical" href="https://blindspot.example.com/">
  <script type="application/ld+json">{"@context":"https://schema.org","@type":"Organization","name":"青松智造","url":"https://blindspot.example.com/"}</script>
  <script>{$heavyScript}</script>
</head>
<body>
  <main>
    <h1>青松智造</h1>
    <p>欢迎访问青松智造官网，详情请见下方图片。</p>
    {$images}
  </main>
</body>
</html>
HTML;

        $this->bindFakeOutbound(
            dnsMap: ['blindspot.example.com' => ['93.184.216.34']],
            routes: [
                'https://blindspot.example.com/' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'text/html; charset=UTF-8'],
                    'body' => $html,
                ],
                'https://blindspot.example.com/robots.txt' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'text/plain'],
                    'body' => "User-agent: *\nAllow: /\n",
                ],
                'https://blindspot.example.com/sitemap.xml' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'application/xml'],
                    'body' => '<urlset><url><loc>https://blindspot.example.com/</loc></url></urlset>',
                ],
            ],
        );

        Sanctum::actingAs($admin, ['*']);

        $res = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/site-audits",
            ['url' => 'https://blindspot.example.com/'],
        )->assertCreated();

        $res->assertJsonPath('data.verdict', ProjectSiteAudit::VERDICT_ATTENTION)
            ->assertJsonPath('data.crawl_facts.media_and_density.img_total_count', 10)
            ->assertJsonPath('data.crawl_facts.media_and_density.img_empty_alt_count', 9)
            ->assertJsonPath('data.crawl_facts.media_and_density.img_with_text_hint_count', 2)
            ->assertJsonPath('data.crawl_facts.media_and_density.script_tag_count', 1)
            ->assertJsonPath('data.json_ld_diagnosis.brand_fact_consistency.status', 'consistent')
            ->assertJsonPath('data.json_ld_diagnosis.brand_fact_consistency.conflict_count', 0)
            ->assertJsonPath('data.json_ld_diagnosis.brand_fact_consistency.active_cards_checked_count', 2)
            ->assertJsonPath('data.json_ld_diagnosis.brand_fact_consistency.presence.matched_cards_count', 0)
            ->assertJsonPath('data.json_ld_diagnosis.brand_fact_consistency.presence.missing_cards_count', 2);

        $media = $res->json('data.crawl_facts.media_and_density');
        $this->assertContains('heavy_html_low_text', $media['blindspot_flags']);
        $this->assertContains('image_heavy_low_alt', $media['blindspot_flags']);
        $this->assertLessThan(0.03, $media['text_to_html_ratio']);
        $this->assertGreaterThan(0.90, $media['script_to_html_ratio']);
        $this->assertSame(0.9, (float) $media['img_missing_alt_ratio']);

        $presence = $res->json('data.json_ld_diagnosis.brand_fact_consistency.presence');
        $this->assertEquals(0.0, (float) $presence['coverage_rate']);
        $this->assertCount(2, $presence['missing_cards']);

        $audit = ProjectSiteAudit::withoutGlobalScopes()->findOrFail((int) $res->json('data.id'));
        $md = app(SiteAuditMarkdownExporter::class)->toMarkdown($audit);
        $this->assertStringContainsString('### 1.1 AI 可读盲区（图片化与脚本占比）', $md);
        $this->assertStringContainsString('重脚本低文本盲区', $md);
        $this->assertStringContainsString('图片化低 alt 盲区', $md);
        $this->assertStringContainsString('#### 生效品牌事实卡官网纯文本命中清单', $md);
        $this->assertStringContainsString('ISO 9001 质量管理体系认证', $md);
        $this->assertStringContainsString('50000 套', $md);

        // Legacy snapshot without media_and_density / presence must still return 200 OK without error.
        TenantContext::set($tenant);
        $legacy = ProjectSiteAudit::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'requested_url' => 'https://blindspot.example.com/legacy',
            'final_url' => 'https://blindspot.example.com/legacy',
            'http_status' => 200,
            'verdict' => ProjectSiteAudit::VERDICT_READY,
            'crawl_facts' => [
                'http_status' => 200,
                'first_paint_char_count' => 500,
                'readability_label' => '静态 HTML 正文可读',
            ],
            'robots_diagnosis' => [
                'target_path' => '/legacy',
                'search_status' => 'all_allowed',
                'training_status' => 'all_allowed',
            ],
            'json_ld_diagnosis' => [
                'status' => 'ok',
                'brand_fact_consistency' => [
                    'status' => 'consistent',
                    'active_cards_checked_count' => 1,
                    'conflict_count' => 0,
                    'high_severity_count' => 0,
                    'stale_reference_count' => 0,
                    'findings' => [],
                ],
            ],
            'llms_txt_draft' => null,
            'audited_at' => now(),
        ]);
        TenantContext::forget();

        $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/site-audits/{$legacy->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $legacy->id);

        $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/site-audits/{$legacy->id}/export/markdown")
            ->assertOk();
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

        $calls = &$this->outboundCalls;
        $transport = new class($routes, $calls) implements OutboundTransport
        {
            /**
             * @param  array<string, array<string, mixed>|string>  $routes
             * @param  list<array{method:string,url:string,ip:string,max_bytes:int}>  $calls
             */
            public function __construct(private readonly array $routes, private array &$calls) {}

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
                if (is_array($spec) && ! empty($spec['throw_failed'])) {
                    throw new OutboundRequestFailedException('Simulated transport timeout');
                }
                if (is_array($spec) && ! empty($spec['throw_blocked'])) {
                    throw new OutboundRequestBlockedException((string) $spec['throw_blocked']);
                }
                if (is_string($spec)) {
                    $spec = [
                        'status' => 200,
                        'headers' => ['Content-Type' => 'text/html; charset=UTF-8'],
                        'body' => $spec,
                    ];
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

    /** @return array{0:Tenant,1:User} */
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
                'settings' => [
                    'product_description' => $brandName.' 官方公开产品说明。',
                ],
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
