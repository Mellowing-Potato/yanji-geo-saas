<?php

namespace Tests\Feature;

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
use App\Services\SiteAudit\ClientSiteTechnicalAuditService;
use App\Services\SiteAudit\SiteAuditBlockedException;
use App\Services\SkillAgent\PageFetchService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesSafeOutbound;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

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
}
