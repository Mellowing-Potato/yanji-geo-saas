<?php

namespace Tests\Feature;

use App\Contracts\Outbound\HostResolver;
use App\Models\Tenant;
use App\Models\TenantAiKey;
use App\Models\User;
use App\Services\AI\AiProviderServiceImpl;
use App\Services\AI\ModelConfiguration;
use App\Services\Outbound\SecureHttpFactory;
use App\Support\InstanceKey;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Yanji\Portable\Platform;

class DirectModelDiscoveryAndTokenPlanTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(HostResolver::class, fn () => new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::swap($this->app->make(SecureHttpFactory::class));
        Http::preventStrayRequests();
        $this->tenant = Tenant::create(['name' => '模型发现测试工作区', 'subdomain' => 'discover-test', 'status' => 'active']);
        TenantContext::set($this->tenant);
        $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'admin']);
        Sanctum::actingAs($this->user, ['*']);
        config(['app.tenant_domain' => 'geo.example.test']);
        $this->withServerVariables(['HTTP_HOST' => 'geo.example.test'])->withHeader('X-Tenant', $this->tenant->subdomain);
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        parent::tearDown();
    }

    private function sampleTokenPlanModels(): array
    {
        return [
            'object' => 'list',
            'data' => [
                ['id' => 'wan2.7-image-pro', 'object' => 'model', 'owned_by' => 'wan'],
                ['id' => 'wan3.0-video', 'object' => 'model', 'owned_by' => 'wan'],
                ['id' => 'qwen-audio-3.0-asr-flash', 'object' => 'model', 'owned_by' => 'qwen'],
                ['id' => 'text-embedding-v4', 'object' => 'model', 'owned_by' => 'qwen'],
                ['id' => 'decision-model', 'object' => 'model', 'owned_by' => 'qwen'],
                ['id' => 'qwen3.8-flash', 'object' => 'model', 'owned_by' => 'qwen'],
                ['id' => 'qwen4-max', 'object' => 'model', 'owned_by' => 'qwen'],
                ['id' => 'qwen3.7-plus', 'object' => 'model', 'owned_by' => 'qwen'],
                ['id' => 'deepseek-v4-pro', 'object' => 'model', 'owned_by' => 'deepseek'],
                ['id' => 'qwen4-max-preview-20261201', 'object' => 'model', 'owned_by' => 'qwen'],
            ],
        ];
    }

    private function fakeTokenPlanKey(string $suffix): string
    {
        return implode('-', ['sk', 'sp', 'test', $suffix]);
    }

    public function test_token_plan_key_auto_adapts_base_url_discovers_models_and_never_leaks_key(): void
    {
        $fakeKey = $this->fakeTokenPlanKey('token-plan-key');
        Http::fake([
            'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1/models' => Http::response($this->sampleTokenPlanModels(), 200),
            '*' => Http::response(['error' => ['code' => 'unexpected_host', 'message' => 'Should not hit this host']], 500),
        ]);

        $response = $this->postJson('/api/v1/ai-keys/models', [
            'slot' => 'text',
            'provider' => 'dashscope',
            'base_url' => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
            'api_key' => $fakeKey,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('provider', 'dashscope_token_plan')
            ->assertJsonPath('base_url', 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1')
            ->assertJsonPath('auto_adapted', true)
            ->assertJsonPath('recommended_model', 'qwen4-max')
            ->assertJsonPath('recommended_slots.text', 'qwen4-max')
            ->assertJsonPath('recommended_slots.vision', 'qwen4-max')
            ->assertJsonPath('recommended_slots.image', 'wan2.7-image-pro');

        $this->assertStringNotContainsString($fakeKey, $response->getContent());

        $ids = array_column($response->json('models'), 'id');
        $this->assertNotContains('wan2.7-image-pro', $ids);
        $this->assertNotContains('wan3.0-video', $ids);
        $this->assertNotContains('qwen-audio-3.0-asr-flash', $ids);
        $this->assertNotContains('text-embedding-v4', $ids);
        $this->assertSame('qwen4-max', $ids[0]);
        $this->assertTrue($response->json('models.0.recommended'));
        $this->assertSame(['deepseek-v4-pro', 'qwen3.7-plus'], array_values(array_intersect($ids, ['deepseek-v4-pro', 'qwen3.7-plus'])));
        $this->assertGreaterThan(array_search('qwen3.8-flash', $ids, true), array_search('decision-model', $ids, true));
        $this->assertGreaterThan(array_search('qwen3.8-flash', $ids, true), array_search('qwen4-max-preview-20261201', $ids, true));

        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => $req->url() === 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1/models'
            && $req->hasHeader('Authorization', 'Bearer '.$fakeKey));
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'dashscope.aliyuncs.com/compatible-mode/v1/models'));
    }

    public function test_token_plan_discovery_falls_back_to_official_coding_plan_endpoint_on_401(): void
    {
        $fakeKey = $this->fakeTokenPlanKey('coding-plan-key');
        Http::fake([
            'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1/models' => Http::response([
                'error' => ['code' => 'invalid_api_key', 'message' => 'Invalid API key'],
            ], 401),
            'https://coding.dashscope.aliyuncs.com/v1/models' => Http::response([
                'data' => [
                    ['id' => 'qwen3.7-plus', 'object' => 'model'],
                    ['id' => 'qwen3.8-flash', 'object' => 'model'],
                ],
            ], 200),
            '*' => Http::response([], 401),
        ]);

        $response = $this->postJson('/api/v1/ai-keys/models', [
            'slot' => 'text',
            'provider' => 'dashscope',
            'base_url' => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
            'api_key' => $fakeKey,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('provider', 'dashscope_token_plan')
            ->assertJsonPath('base_url', 'https://coding.dashscope.aliyuncs.com/v1')
            ->assertJsonPath('auto_adapted', true)
            ->assertJsonPath('recommended_model', 'qwen3.7-plus');

        $this->assertStringNotContainsString($fakeKey, $response->getContent());
        Http::assertSentCount(2);
    }

    public function test_custom_non_dashscope_host_with_sk_sp_key_never_probes_official_hosts(): void
    {
        Http::fake([
            'https://my-proxy.example.test/v1/models' => Http::response([
                'data' => [['id' => 'proxy-chat', 'object' => 'model']],
            ], 200),
            '*' => Http::response([], 500),
        ]);

        $response = $this->postJson('/api/v1/ai-keys/models', [
            'slot' => 'text',
            'provider' => 'custom',
            'base_url' => 'https://my-proxy.example.test/v1',
            'api_key' => $this->fakeTokenPlanKey('custom'),
        ]);

        $response->assertOk()
            ->assertJsonPath('provider', 'custom')
            ->assertJsonPath('base_url', 'https://my-proxy.example.test/v1')
            ->assertJsonPath('auto_adapted', false)
            ->assertJsonPath('recommended_model', 'proxy-chat');

        Http::assertSentCount(1);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'aliyuncs.com'));
    }

    public function test_saving_text_key_syncs_only_unconfigured_vision_and_image_slots(): void
    {
        $fakeKey = $this->fakeTokenPlanKey('global-sync');
        $config = app(ModelConfiguration::class);
        $config->save($this->tenant->id, [
            'slot' => 'vision',
            'provider' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-4.1-mini',
            'api_key' => 'sk-test-existing-vision',
        ]);

        $response = $this->postJson('/api/v1/ai-keys', [
            'slot' => 'text',
            'provider' => 'dashscope_token_plan',
            'base_url' => 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1',
            'model' => 'qwen4-max',
            'api_key' => $fakeKey,
            'sync_slots' => [
                'vision' => 'qwen4-max',
                'image' => 'wan2.7-image-pro',
                'embedding' => 'text-embedding-v4',
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('slot', 'text')
            ->assertJsonPath('synced_slots', ['image']);
        $this->assertStringNotContainsString($fakeKey, $response->getContent());

        $vision = TenantAiKey::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('slot', 'vision')->firstOrFail();
        $this->assertSame('openai', $vision->provider);
        $this->assertSame('gpt-4.1-mini', $vision->metadata['model']);
        $this->assertSame('sk-test-existing-vision', $vision->getDecryptedKey());

        $image = TenantAiKey::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('slot', 'image')->firstOrFail();
        $this->assertSame('dashscope_token_plan', $image->provider);
        $this->assertSame('wan2.7-image-pro', $image->metadata['model']);
        $this->assertSame('https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1', $image->metadata['base_url']);
        $this->assertSame($fakeKey, $image->getDecryptedKey());

        $this->assertNull(TenantAiKey::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('slot', 'embedding')->first());
    }

    public function test_token_plan_structured_output_disables_thinking_and_strips_if_rejected(): void
    {
        app(ModelConfiguration::class)->save($this->tenant->id, [
            'slot' => 'text',
            'provider' => 'dashscope_token_plan',
            'base_url' => 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1',
            'model' => 'qwen4-max',
            'api_key' => $this->fakeTokenPlanKey('structured'),
        ]);

        Http::fake([
            'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1/chat/completions' => Http::sequence()
                ->push(['error' => ['message' => 'does not support parameter enable_thinking']], 400)
                ->push(['choices' => [['message' => ['content' => '{"ok":true}']]]], 200),
        ]);

        $result = app(AiProviderServiceImpl::class)->generateStructured(
            'Return ok',
            '{"type":"object","properties":{"ok":{"type":"boolean"}},"required":["ok"]}',
        );

        $this->assertTrue($result->success);
        Http::assertSentCount(2);
        $recorded = Http::recorded();
        $this->assertFalse($recorded[0][0]['enable_thinking']);
        $this->assertArrayNotHasKey('enable_thinking', $recorded[1][0]->data());
    }

    public function test_model_configuration_validate_auto_adapts_sk_sp_key_on_default_dashscope_url(): void
    {
        $validated = app(ModelConfiguration::class)->validate([
            'slot' => 'text',
            'provider' => 'dashscope',
            'base_url' => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
            'model' => 'qwen3.7-plus',
            'api_key' => $this->fakeTokenPlanKey('validate-adapt'),
        ], $this->tenant->id);

        $this->assertSame('dashscope_token_plan', $validated['provider']);
        $this->assertSame('https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1', $validated['base_url']);
        $this->assertTrue($validated['json_mode']);
    }

    public function test_discover_models_never_uses_another_workspaces_saved_key(): void
    {
        $other = Tenant::create(['name' => '其他工作区', 'subdomain' => 'discover-other', 'status' => 'active']);
        app(ModelConfiguration::class)->save($other->id, [
            'slot' => 'text',
            'provider' => 'dashscope_token_plan',
            'base_url' => 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1',
            'model' => 'qwen4-max',
            'api_key' => $this->fakeTokenPlanKey('other-tenant'),
        ]);

        Http::fake();

        $this->postJson('/api/v1/ai-keys/models', [
            'slot' => 'text',
            'provider' => 'dashscope_token_plan',
            'base_url' => 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1',
            'api_key' => '',
        ])->assertUnprocessable()->assertJsonValidationErrors('api_key');

        Http::assertNothingSent();
    }

    public function test_token_plan_discovery_skips_fake_ip_candidate_and_succeeds_on_public_official_candidate(): void
    {
        $this->app->bind(HostResolver::class, fn () => new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'token-plan.cn-beijing.maas.aliyuncs.com' => ['198.18.6.28'],
                    'coding.dashscope.aliyuncs.com' => ['93.184.216.34'],
                    default => ['198.18.6.99'],
                };
            }
        });
        Http::swap($this->app->make(SecureHttpFactory::class));
        Http::preventStrayRequests();
        Http::fake([
            'https://coding.dashscope.aliyuncs.com/v1/models' => Http::response([
                'data' => [['id' => 'qwen3.7-plus', 'object' => 'model']],
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/ai-keys/models', [
            'slot' => 'text',
            'provider' => 'dashscope',
            'base_url' => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
            'api_key' => $this->fakeTokenPlanKey('skip-fake-ip'),
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('provider', 'dashscope_token_plan')
            ->assertJsonPath('base_url', 'https://coding.dashscope.aliyuncs.com/v1')
            ->assertJsonPath('auto_adapted', true)
            ->assertJsonPath('recommended_model', 'qwen3.7-plus');

        Http::assertSentCount(1);
    }

    public function test_all_candidates_blocked_by_ipv6_fake_ip_returns_structured_proxy_fake_ip_error(): void
    {
        $this->app->bind(HostResolver::class, fn () => new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return ['fdfe:dcba:9876::5a4'];
            }
        });
        Http::swap($this->app->make(SecureHttpFactory::class));
        Http::preventStrayRequests();
        Http::fake();

        $response = $this->postJson('/api/v1/ai-keys/models', [
            'slot' => 'text',
            'provider' => 'dashscope_token_plan',
            'base_url' => 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1',
            'api_key' => $this->fakeTokenPlanKey('all-v6-fake'),
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error_code', 'proxy_fake_ip')
            ->assertJsonPath('proxy_fake_ip', true);
        $this->assertStringContainsString('Fake-IP', (string) $response->json('message'));
        Http::assertNothingSent();
    }

    public function test_provider_returning_404_on_models_returns_unsupported_catalog_error_code(): void
    {
        Http::fake([
            'https://api.deepseek.com/models' => Http::response(['error' => ['message' => 'Not found']], 404),
        ]);

        $response = $this->postJson('/api/v1/ai-keys/models', [
            'slot' => 'text',
            'provider' => 'deepseek',
            'base_url' => 'https://api.deepseek.com',
            'api_key' => 'sk-test-deepseek-no-catalog',
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error_code', 'unsupported_catalog');
    }

    /** @param callable(): void $callback */
    private function withPortableDesktopMode(callable $callback): void
    {
        $root = storage_path('framework/testing/discovery-desktop-'.bin2hex(random_bytes(8)));
        $previous = [
            'instance.portable' => config('instance.portable'),
            'instance.desktop_mode' => config('instance.desktop_mode'),
            'instance.portable_root' => config('instance.portable_root'),
            'app.url' => config('app.url'),
            'geo.magpie_targets' => config('geo.magpie_targets'),
        ];
        $previousEnvPath = $this->app->environmentPath();
        $previousEnvFile = $this->app->environmentFile();

        $previousRole = $this->user->role;
        $this->user->update(['role' => 'platform_admin']);
        DB::table('instance_settings')->updateOrInsert(['id' => 1], ['key_verification' => null]);

        File::ensureDirectoryExists($root, 0700, true);
        require_once base_path('portable/src/Platform.php');
        Platform::protectPrivate($root, true);
        file_put_contents($root.'/.portable-layout', "yanji-portable-v1\n");
        $envPath = $root.'/.env';
        file_put_contents($envPath, 'APP_KEY='.config('app.key')."\nYANJI_INSTANCE_ID=".str_repeat('a', 32)."\nGEO_MAGPIE_TARGETS='{}'\n");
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
            $callback();
        } finally {
            $this->user->update(['role' => $previousRole]);
            $this->app->useEnvironmentPath($previousEnvPath)->loadEnvironmentFrom($previousEnvFile);
            config($previous);
            File::deleteDirectory($root);
        }
    }

    public function test_desktop_mode_token_plan_discovery_succeeds_when_official_host_resolves_to_tun_fake_ip(): void
    {
        $this->withPortableDesktopMode(function (): void {
            $this->app->bind(HostResolver::class, fn () => new class implements HostResolver
            {
                public function resolve(string $host): array
                {
                    return ['198.18.6.28', 'fdfe:dcba:9876::5a4'];
                }
            });
            Http::swap($this->app->make(SecureHttpFactory::class));
            Http::preventStrayRequests();
            Http::fake([
                'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1/models' => Http::response($this->sampleTokenPlanModels(), 200),
            ]);

            $response = $this->postJson('/api/v1/ai-keys/models', [
                'slot' => 'text',
                'provider' => 'dashscope',
                'base_url' => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
                'api_key' => $this->fakeTokenPlanKey('desktop-tun'),
            ]);

            $response->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('provider', 'dashscope_token_plan')
                ->assertJsonPath('base_url', 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1')
                ->assertJsonPath('recommended_model', 'qwen4-max');
            Http::assertSentCount(1);
        });
    }

    public function test_desktop_mode_custom_host_behind_tun_fake_ip_remains_blocked(): void
    {
        $this->withPortableDesktopMode(function (): void {
            $this->app->bind(HostResolver::class, fn () => new class implements HostResolver
            {
                public function resolve(string $host): array
                {
                    return ['198.18.6.40'];
                }
            });
            Http::swap($this->app->make(SecureHttpFactory::class));
            Http::preventStrayRequests();
            Http::fake();

            $response = $this->postJson('/api/v1/ai-keys/models', [
                'slot' => 'text',
                'provider' => 'custom',
                'base_url' => 'https://custom-proxy.example.test/v1',
                'api_key' => 'sk-test-custom-tun',
            ]);

            $response->assertUnprocessable()
                ->assertJsonPath('success', false)
                ->assertJsonPath('error_code', 'proxy_fake_ip')
                ->assertJsonPath('proxy_fake_ip', true);
            Http::assertNothingSent();
        });
    }
}
