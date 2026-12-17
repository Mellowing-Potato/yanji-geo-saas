<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Contracts\AiProvider;
use App\Services\Geo\AiVisibility\AiVisibilityEntityConfigService;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

class ProjectContentEntityProfileTest extends TestCase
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

    public function test_crud_persists_profile_and_keeps_visibility_entity_config_version_byte_for_byte_identical(): void
    {
        $aiMock = $this->createMock(AiProvider::class);
        $aiMock->expects($this->never())->method('generate');
        $aiMock->expects($this->never())->method('generateStructured');
        $this->app->instance(AiProvider::class, $aiMock);

        [$tenant, $admin, $confirmedProject] = $this->createTenantProject('entity-prof-a');
        [, , $legacyProject] = $this->createTenantProject('entity-prof-legacy', $tenant, $admin);

        $visService = app(AiVisibilityEntityConfigService::class);

        TenantContext::set($tenant);
        $visService->save($confirmedProject, $admin->id, [
            'brand_name' => '青松智控',
            'brand_aliases' => ['QingSong Control'],
            'brand_domains' => ['qingsong.example.com'],
            'competitors' => [
                ['name' => '远山自动化', 'aliases' => [], 'domains' => ['yuanshan.example.org']],
            ],
        ]);
        $confirmedProject->refresh();
        $legacyProject->update([
            'settings' => [
                'brand_aliases' => ['LegacyAlias'],
                'brand_domains' => ['legacy.example.com'],
            ],
        ]);
        $legacyProject->refresh();

        $confirmedBefore = $visService->resolve($confirmedProject);
        $legacyBefore = $visService->resolve($legacyProject);
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);

        // 1) 初始读取返回默认未配置态与私有安全头
        $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$confirmedProject->id}/content-entity-profile")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertJsonPath('model_calls', 0)
            ->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.target_market', 'domestic');

        // 2) 保存完整内容实体档案与 L1/L2 引语（已确认监测口径项目）
        $payload = [
            'legal_name' => '四川青松智控技术有限公司',
            'alternate_names' => ['青松工业网关', 'QS-Edge'],
            'canonical_base_url' => 'https://www.qingsong.example.com',
            'brand_logo' => 'https://www.qingsong.example.com/static/logo.png',
            'official_same_as' => [
                'https://github.com/example-org/qingsong-edge',
                'https://docs.qingsong.example.com/overview',
                'https://github.com/example-org/qingsong-edge',
            ],
            'contact_point' => [
                'name' => '企业技术支持中心',
                'role' => '售前架构团队',
                'location' => '成都高新区',
                'email' => 'support@example.com',
                'phone' => '+86-28-55550199',
                'url' => 'https://www.qingsong.example.com/contact',
            ],
            'pricing_summary' => '社区版开源免费，企业版 19800 元/年起（含本地高可用组件）。',
            'target_market' => 'bilingual',
            'attributed_quotes' => [
                [
                    'speaker' => '周明远',
                    'role' => '首席系统架构师',
                    'organization' => '四川青松智控技术有限公司',
                    'quote' => '在产线弱网场景下，72 小时本地持久化队列可将断网补传丢包率控制在 0%。',
                    'verification_tier' => 'L1_verified',
                    'source_url' => 'https://docs.qingsong.example.com/benchmarks/2026',
                ],
                [
                    'speaker' => '李工',
                    'role' => '制造产线运维主管',
                    'organization' => '华西精密制造示例厂',
                    'quote' => '改造后单条产线网关点位调试耗时缩短约一半（待客户书面确认）。',
                    'verification_tier' => 'L2_draft_pending_confirm',
                    'source_url' => null,
                ],
            ],
        ];

        $this->forTenant($tenant)
            ->putJson("/api/v1/projects/{$confirmedProject->id}/content-entity-profile", $payload)
            ->assertOk()
            ->assertJsonPath('model_calls', 0)
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.legal_name', '四川青松智控技术有限公司')
            ->assertJsonPath('data.target_market', 'bilingual')
            ->assertJsonCount(2, 'data.official_same_as')
            ->assertJsonCount(2, 'data.attributed_quotes')
            ->assertJsonPath('data.effective_alternate_names', ['青松工业网关', 'QS-Edge', 'QingSong Control']);

        // 3) 保存未确认旧口径项目的内容实体档案，验证 legacy 监测版本哈希同样零漂移
        $this->forTenant($tenant)
            ->putJson("/api/v1/projects/{$legacyProject->id}/content-entity-profile", [
                'legal_name' => '旧口径示例有限公司',
                'alternate_names' => ['NewContentAlias'],
                'target_market' => 'global',
            ])
            ->assertOk()
            ->assertJsonPath('data.target_market', 'global');

        TenantContext::set($tenant);
        $confirmedAfter = $visService->resolve($confirmedProject->fresh());
        $legacyAfter = $visService->resolve($legacyProject->fresh());
        TenantContext::forget();

        $this->assertSame(
            $confirmedBefore['entity_config_version'],
            $confirmedAfter['entity_config_version'],
            '修改 content_entity_profile 后已确认项目的 entity_config_version 必须逐字不变',
        );
        $this->assertSame($confirmedBefore['content_hash'], $confirmedAfter['content_hash']);

        $this->assertSame(
            $legacyBefore['entity_config_version'],
            $legacyAfter['entity_config_version'],
            '修改 content_entity_profile 后 legacy 项目的 entity_config_version 必须逐字不变',
        );
        $this->assertSame($legacyBefore['content_hash'], $legacyAfter['content_hash']);
    }

    public function test_cross_tenant_404_isolation_and_strict_url_and_quote_tier_validation(): void
    {
        [$tenantA, $adminA, $projectA] = $this->createTenantProject('entity-iso-a');
        [$tenantB, , $projectB] = $this->createTenantProject('entity-iso-b');

        $viewerA = User::factory()->create([
            'tenant_id' => $tenantA->id,
            'email' => 'viewer-entity@example.com',
            'phone' => FixtureIdentity::phone('viewer-entity'),
            'role' => 'viewer',
        ]);

        Sanctum::actingAs($adminA, ['*']);

        // 跨租户 GET / PUT 均严格 404
        $this->forTenant($tenantA)
            ->getJson("/api/v1/projects/{$projectB->id}/content-entity-profile")
            ->assertNotFound();

        $this->forTenant($tenantA)
            ->putJson("/api/v1/projects/{$projectB->id}/content-entity-profile", [
                'legal_name' => '越权写入测试',
            ])
            ->assertNotFound();

        // 非法协议 javascript: 拒绝
        $this->forTenant($tenantA)
            ->putJson("/api/v1/projects/{$projectA->id}/content-entity-profile", [
                'canonical_base_url' => 'javascript:alert(1)',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['canonical_base_url']);

        // 内嵌凭据 URL 拒绝
        $this->forTenant($tenantA)
            ->putJson("/api/v1/projects/{$projectA->id}/content-entity-profile", [
                'official_same_as' => ['https://user:token123@example.com/org'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['official_same_as.0']);

        // 私网/回环 URL 拒绝
        $this->forTenant($tenantA)
            ->putJson("/api/v1/projects/{$projectA->id}/content-entity-profile", [
                'brand_logo' => 'http://127.0.0.1:8000/logo.png',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['brand_logo']);

        // 非法引语 tier 拒绝
        $this->forTenant($tenantA)
            ->putJson("/api/v1/projects/{$projectA->id}/content-entity-profile", [
                'attributed_quotes' => [
                    [
                        'speaker' => '张工',
                        'quote' => '测试引语内容',
                        'verification_tier' => 'L3_unverified',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['attributed_quotes.0.verification_tier']);

        // 含匿名/待确认占位符却谎标 L1_verified 拒绝
        $this->forTenant($tenantA)
            ->putJson("/api/v1/projects/{$projectA->id}/content-entity-profile", [
                'attributed_quotes' => [
                    [
                        'speaker' => '某专家',
                        'quote' => '该平台效果显著［待确认］',
                        'verification_tier' => 'L1_verified',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['attributed_quotes.0.verification_tier']);

        // 只读 viewer 角色无权 PUT
        Sanctum::actingAs($viewerA, ['*']);
        $this->forTenant($tenantA)
            ->putJson("/api/v1/projects/{$projectA->id}/content-entity-profile", [
                'legal_name' => '只读成员尝试修改',
            ])
            ->assertForbidden();
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Project}
     */
    private function createTenantProject(string $subdomain, ?Tenant $existingTenant = null, ?User $existingAdmin = null): array
    {
        $tenant = $existingTenant ?? Tenant::query()->create([
            'subdomain' => $subdomain,
            'name' => strtoupper($subdomain),
            'plan' => 'points',
            'status' => 'active',
        ]);

        $admin = $existingAdmin ?? User::factory()->create([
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
