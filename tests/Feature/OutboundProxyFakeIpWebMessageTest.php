<?php

namespace Tests\Feature;

use App\Contracts\Outbound\HostResolver;
use App\Contracts\Outbound\OutboundTransport;
use App\Exceptions\IngestionFailure;
use App\Jobs\ProcessUrlImportJob;
use App\Models\Article;
use App\Models\KnowledgeBase;
use App\Models\ManualPublication;
use App\Models\Project;
use App\Models\ProjectPublicationCheck;
use App\Models\Tenant;
use App\Models\UrlImport;
use App\Models\User;
use App\Services\Content\UrlImportProcessingService;
use App\Services\Geo\PublicationCheck\PublicationCheckBlockedException;
use App\Services\Geo\PublicationCheck\PublicationDriftCheckService;
use App\Services\Knowledge\DocumentIngestionService;
use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\ResolvedOutboundTarget;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecurePendingRequest;
use App\Services\SiteAudit\ClientSiteTechnicalAuditService;
use App\Services\SiteAudit\SiteAuditBlockedException;
use App\Services\SkillAgent\PageFetchService;
use App\Support\InstanceKey;
use App\Support\TenantContext;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Concerns\FakesSafeOutbound;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;
use Yanji\Portable\Platform;

class OutboundProxyFakeIpWebMessageTest extends TestCase
{
    use FakesSafeOutbound;
    use RefreshDatabase;

    private bool $previousAutoDistribution = true;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.tenant_domain' => 'geo.example.test']);
        $this->previousAutoDistribution = Article::$autoDistributionEnabled;
        Article::$autoDistributionEnabled = false;
    }

    protected function tearDown(): void
    {
        Article::$autoDistributionEnabled = $this->previousAutoDistribution;
        TenantContext::forget();
        parent::tearDown();
    }

    /** @return array{0: Tenant, 1: User, 2: Project} */
    private function makeFixture(string $slug): array
    {
        $tenant = Tenant::query()->create([
            'subdomain' => $slug,
            'name' => strtoupper($slug),
            'plan' => 'basic',
            'status' => 'active',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'phone' => FixtureIdentity::phone($slug),
            'role' => 'admin',
        ]);
        TenantContext::set($tenant);
        $project = Project::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Fake-IP 提示测试项目',
            'brand_name' => '青岚测试',
            'brand_url' => 'https://docs.example.test',
            'owner_id' => $user->id,
        ]);

        return [$tenant, $user, $project];
    }

    public function test_publication_drift_check_reports_proxy_fake_ip_guidance_instead_of_intranet_error(): void
    {
        [$tenant, $user, $project] = $this->makeFixture('fakeip-geo08');
        $article = Article::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $user->id,
            'title' => '公开文章',
            'body_markdown' => '正文',
            'status' => 'published',
        ]);
        $manual = ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $article->id,
            'persona_id' => 1,
            'created_by_user_id' => $user->id,
            'platform' => 'juejin',
            'content' => '正文',
            'content_fingerprint' => hash('sha256', 'fakeip-geo08-body'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://docs.example.test/post/123',
        ]);

        $this->fakeSafeOutbound(resolvesTo: ['198.18.2.225']);

        try {
            app(PublicationDriftCheckService::class)->runCheck(
                $project,
                ProjectPublicationCheck::SOURCE_MANUAL_PUBLICATION,
                $manual->id,
                $user->id,
            );
            $this->fail('Fake-IP 198.18.2.225 必须被出站安全策略拦截。');
        } catch (PublicationCheckBlockedException $e) {
            $this->assertSame('private_address', $e->errorCode);
            $this->assertStringContainsString('Fake-IP', $e->getMessage());
            $this->assertStringContainsString('TUN', $e->getMessage());
            $this->assertStringNotContainsString('内网或本机', $e->getMessage());
            $this->assertOutboundRequestCount(0);
        }

        // 真实内网 IP 仍走私网文案，不误报成 Fake-IP。
        $this->fakeSafeOutbound(resolvesTo: ['10.0.0.8']);

        try {
            app(PublicationDriftCheckService::class)->runCheck(
                $project,
                ProjectPublicationCheck::SOURCE_MANUAL_PUBLICATION,
                $manual->id,
                $user->id,
            );
            $this->fail('真实私网 10.0.0.8 必须被拦截。');
        } catch (PublicationCheckBlockedException $e) {
            $this->assertStringContainsString('内网', $e->getMessage());
            $this->assertStringNotContainsString('Fake-IP', $e->getMessage());
        }
    }

    public function test_site_audit_and_page_fetch_report_proxy_fake_ip_guidance(): void
    {
        [, $user, $project] = $this->makeFixture('fakeip-audit');
        $this->fakeSafeOutbound(resolvesTo: ['198.18.1.99']);

        try {
            app(ClientSiteTechnicalAuditService::class)->runAudit(
                $project,
                'https://docs.example.test/about',
                ['created_by' => $user->id],
            );
            $this->fail('GEO-04 遇到 Fake-IP 必须被安全策略拦截。');
        } catch (SiteAuditBlockedException $e) {
            $this->assertSame('private_address', $e->errorCode);
            $this->assertStringContainsString('Fake-IP', $e->getMessage());
            $this->assertStringContainsString('TUN', $e->getMessage());
            $this->assertStringNotContainsString('内网或本机', $e->getMessage());
        }

        $observation = app(PageFetchService::class)->fetch('https://docs.example.test/about');
        $this->assertFalse($observation->ok);
        $this->assertSame('private_address', $observation->failureCode);
        $this->assertStringContainsString('Fake-IP', (string) $observation->failureMessage);
        $this->assertStringContainsString('TUN', (string) $observation->failureMessage);
        $this->assertStringNotContainsString('内网或本机', (string) $observation->failureMessage);
        $this->assertOutboundRequestCount(0);
    }

    public function test_url_import_and_knowledge_url_ingest_report_proxy_fake_ip_guidance(): void
    {
        [$tenant, , $project] = $this->makeFixture('fakeip-import');
        $this->fakeSafeOutbound(resolvesTo: ['198.18.5.12']);

        $import = UrlImport::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'url' => 'https://docs.example.test/guide',
            'status' => 'pending',
        ]);
        (new ProcessUrlImportJob($tenant->id, $import->id))->handle(app(UrlImportProcessingService::class));

        $fresh = $import->fresh();
        $this->assertSame('failed', $fresh->status);
        $this->assertStringContainsString('Fake-IP', (string) $fresh->error_message);
        $this->assertStringContainsString('TUN', (string) $fresh->error_message);
        $this->assertStringNotContainsString('内网地址', (string) $fresh->error_message);

        TenantContext::set($tenant);
        $kb = KnowledgeBase::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'name' => 'Fake-IP 知识库',
            'status' => 'active',
        ]);

        try {
            app(DocumentIngestionService::class)->stageUrl(
                $kb->id,
                'https://docs.example.test/guide',
                '指南',
                $project->id,
            );
            $this->fail('知识库 URL 登记遇到 Fake-IP 必须被安全策略拦截。');
        } catch (IngestionFailure $e) {
            $this->assertStringContainsString('Fake-IP', $e->getMessage());
            $this->assertStringContainsString('TUN', $e->getMessage());
            $this->assertStringNotContainsString('内网地址', $e->getMessage());
        }
        $this->assertOutboundRequestCount(0);
    }

    public function test_publication_drift_check_allows_official_platform_fake_ip_only_in_desktop_mode(): void
    {
        [$tenant, $user, $project] = $this->makeFixture('fakeip-desktop-pub');
        $article = Article::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $user->id,
            'title' => '测试公开文章',
            'body_markdown' => '青岚测试正文内容用于只读复核基线快照验证。',
            'status' => 'published',
        ]);
        $juejinManual = ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $article->id,
            'persona_id' => 1,
            'created_by_user_id' => $user->id,
            'platform' => 'juejin',
            'content' => '青岚测试正文内容',
            'content_fingerprint' => hash('sha256', 'fakeip-desktop-juejin-body'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://juejin.cn/post/123456',
        ]);
        $customManual = ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $article->id,
            'persona_id' => 1,
            'created_by_user_id' => $user->id,
            'platform' => 'custom',
            'custom_platform' => '测试站点',
            'content' => '自定义站点正文',
            'content_fingerprint' => hash('sha256', 'fakeip-desktop-custom-body'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://docs.example.test/post/123',
        ]);

        $recorded = [];
        $html = '<html><head><title>测试公开文章</title><link rel="canonical" href="https://juejin.cn/post/123456"></head><body><main><h1>测试公开文章</h1><p>青岚测试正文内容用于只读复核基线快照验证，确保正文长度达到静态可读阈值，并且验证桌面单人模式下内置官方发布平台在代理 Fake-IP 环境中仍能安全完成只读复核。</p></main></body></html>';
        $resolver = new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return ['fdfe:dcba:9876::5d8', '198.18.6.72'];
            }
        };
        $transport = new class($html, $recorded) implements OutboundTransport
        {
            /** @param list<array{url: string, selectedIp: string}> $recorded */
            public function __construct(
                private readonly string $html,
                private array &$recorded,
            ) {}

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
                $this->recorded[] = [
                    'url' => $target->url,
                    'selectedIp' => $target->selectedIp,
                ];

                return new Response(new PsrResponse(200, ['Content-Type' => 'text/html; charset=utf-8'], $this->html));
            }
        };
        $this->app->instance(HostResolver::class, $resolver);
        $this->app->instance(OutboundTransport::class, $transport);
        $this->app->instance(SafeOutboundHttpClient::class, new SafeOutboundHttpClient($resolver, $transport, true));

        // 1. Multi-tenant / non-desktop mode stays blocked.
        try {
            app(PublicationDriftCheckService::class)->runCheck(
                $project,
                ProjectPublicationCheck::SOURCE_MANUAL_PUBLICATION,
                $juejinManual->id,
                $user->id,
            );
            $this->fail('非桌面单人模式下官方发布平台 Fake-IP 必须继续被拦截。');
        } catch (PublicationCheckBlockedException $e) {
            $this->assertSame('private_address', $e->errorCode);
            $this->assertStringContainsString('Fake-IP', $e->getMessage());
            $this->assertCount(0, $recorded);
        }

        // 2. Desktop mode allows built-in official publishing platform over HTTPS:443, preferring IPv4 Fake-IP.
        $root = storage_path('framework/testing/fakeip-pub-desktop-'.bin2hex(random_bytes(8)));
        $previous = [
            'instance.portable' => config('instance.portable'),
            'instance.desktop_mode' => config('instance.desktop_mode'),
            'instance.portable_root' => config('instance.portable_root'),
            'app.url' => config('app.url'),
            'geo.magpie_targets' => config('geo.magpie_targets'),
        ];
        $previousEnvPath = $this->app->environmentPath();
        $previousEnvFile = $this->app->environmentFile();
        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'phone' => FixtureIdentity::phone('fakeip-desktop-admin'),
            'role' => 'platform_admin',
        ]);
        DB::table('instance_settings')->updateOrInsert(['id' => 1], ['key_verification' => null]);

        File::ensureDirectoryExists($root, 0700, true);
        require_once base_path('portable/src/Platform.php');
        Platform::protectPrivate($root, true);
        file_put_contents($root.'/.portable-layout', "yanji-portable-v1\n");
        $envPath = $root.'/.env';
        file_put_contents($envPath, 'APP_KEY='.config('app.key')."\nYANJI_INSTANCE_ID=".str_repeat('b', 32)."\nGEO_MAGPIE_TARGETS='{}'\n");
        Platform::protectPrivate($envPath, false);
        $this->app->useEnvironmentPath($root)->loadEnvironmentFrom('.env');
        InstanceKey::bind($envPath);
        config([
            'instance.portable' => true,
            'instance.desktop_mode' => true,
            'instance.portable_root' => $root,
            'app.url' => 'http://127.0.0.1:8005',
            'geo.magpie_targets' => [],
        ]);

        try {
            $check = app(PublicationDriftCheckService::class)->runCheck(
                $project,
                ProjectPublicationCheck::SOURCE_MANUAL_PUBLICATION,
                $juejinManual->id,
                $admin->id,
            );
            $this->assertSame(200, $check->http_status);
            $this->assertSame(ProjectPublicationCheck::STATUS_OK, $check->check_status);
            $this->assertSame('测试公开文章', $check->page_title);
            $this->assertCount(1, $recorded);
            $this->assertSame('198.18.6.72', $recorded[0]['selectedIp']);

            // 3. Non-platform arbitrary domain stays blocked even in desktop mode.
            try {
                app(PublicationDriftCheckService::class)->runCheck(
                    $project,
                    ProjectPublicationCheck::SOURCE_MANUAL_PUBLICATION,
                    $customManual->id,
                    $admin->id,
                );
                $this->fail('非内置官方发布平台域名在桌面模式下遇到 Fake-IP 仍必须拦截。');
            } catch (PublicationCheckBlockedException $e) {
                $this->assertSame('private_address', $e->errorCode);
                $this->assertStringContainsString('Fake-IP', $e->getMessage());
                $this->assertCount(1, $recorded);
            }
        } finally {
            $this->app->useEnvironmentPath($previousEnvPath)->loadEnvironmentFrom($previousEnvFile);
            config($previous);
            File::deleteDirectory($root);
        }
    }

    public function test_fake_ip_error_surfaces_terminal_cname_host_when_present(): void
    {
        $resolver = new \App\Services\Outbound\SystemHostResolver(
            dnsLookup: static function (string $host, int $type): array {
                if ($type === DNS_A && $host === 'www.example.test') {
                    return [['type' => 'A', 'ip' => '198.18.6.109']];
                }
                if ($type === DNS_CNAME && $host === 'www.example.test') {
                    return [['type' => 'CNAME', 'target' => 'edge-1.cdn.example.net']];
                }
                if ($type === DNS_CNAME && $host === 'edge-1.cdn.example.net') {
                    return [['type' => 'CNAME', 'target' => 'origin.faipod.example']];
                }

                return [];
            },
        );
        $client = new SafeOutboundHttpClient(
            $resolver,
            app(OutboundTransport::class),
            enforce: true,
        );

        try {
            $client->resolveTarget('https://www.example.test/');
            $this->fail('CNAME 解析到 Fake-IP 必须被拦截。');
        } catch (OutboundRequestBlockedException $e) {
            $this->assertTrue($e->proxyFakeIp);
            $this->assertSame('origin.faipod.example', $e->proxyFakeIpCnameHost);
            $this->assertStringContainsString('origin.faipod.example', $e->proxyFakeIpWebHint());
            $this->assertStringContainsString('origin.faipod.example', $e->proxyFakeIpHint());
        }

        // 无 CNAME 记录时保持原提示，不附带空括号。
        $plain = new OutboundRequestBlockedException('unsafe_address', proxyFakeIp: true);
        $this->assertNull($plain->proxyFakeIpCnameHost);
        $this->assertStringNotContainsString('CNAME', $plain->proxyFakeIpWebHint());
    }
}
