<?php

namespace Tests\Feature;

use App\Contracts\Outbound\HostResolver;
use App\Contracts\Outbound\OutboundTransport;
use App\Models\Article;
use App\Models\ImageLibrary;
use App\Models\ModelCallLog;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\ResolvedOutboundTarget;
use App\Support\TenantContext;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ImageGenerationMaterialTest extends TestCase
{
    use RefreshDatabase;

    private const ONE_PIXEL_PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0S8AAAAASUVORK5CYII=';

    private Tenant $tenant;

    private User $user;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->tenant = Tenant::create(['name' => 'Image Workspace', 'subdomain' => 'image-gen-ws', 'status' => 'active']);
        TenantContext::set($this->tenant);
        $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'admin']);
        $this->project = Project::create(['owner_id' => $this->user->id, 'name' => 'Image Project']);
        config(['app.tenant_domain' => 'geo.example.test', 'geo.magpie_targets' => [
            'local' => [
                'origin' => 'http://127.0.0.1:3425',
                'tenant_ids' => [$this->tenant->id],
                'auth_mode' => 'loopback',
                'enabled' => true,
                'revision' => 1,
            ],
        ]]);
        $this->app->bind(HostResolver::class, fn () => new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        $this->loginAs($this->tenant, $this->user);
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_unconfigured_image_model_returns_honest_422_without_fake_asset(): void
    {
        $transport = $this->installTransport(fn () => throw new \LogicException('Must not send outbound request when unconfigured.'));

        $this->postJson('/api/v1/materials/images/generate', [
            'prompt' => 'Minimalist technical illustration of GEO search graph',
            'size' => '1024x1024',
        ])->assertUnprocessable()
            ->assertJsonPath('code', 'image_model_not_configured');

        $this->assertSame([], $transport->calls);
        $this->assertDatabaseCount('image_libraries', 0);
    }

    public function test_magpie_auto_image_falls_back_once_on_404_saves_private_file_and_enforces_tenant_isolation(): void
    {
        $imageAttempts = 0;
        $transport = $this->installTransport(function (string $method, string $fullPath, array $data) use (&$imageAttempts): Response {
            if ($fullPath === '/api/hello') {
                return $this->jsonResponse(['name' => 'magpie', 'version' => '0.1.5588']);
            }
            if ($fullPath === '/v1/models') {
                return $this->jsonResponse(['data' => [
                    ['id' => 'qwen-token-plan/auto', 'owned_by' => 'qwen-token-plan'],
                    ['id' => 'qwen-token-plan/qwen3.7-plus', 'owned_by' => 'qwen-token-plan', 'modalities' => ['input' => ['text', 'image']]],
                ]]);
            }
            if ($fullPath === '/v1/models?kind=image') {
                return $this->jsonResponse(['data' => [
                    ['id' => 'qwen-token-plan/wan2.7-image', 'kind' => 'image', 'owned_by' => 'qwen-token-plan'],
                    ['id' => 'qwen-token-plan/qwen-image-3.0-pro', 'kind' => 'image', 'owned_by' => 'qwen-token-plan'],
                ]]);
            }
            if ($fullPath === '/v1/images/generations') {
                $imageAttempts++;
                if (($data['model'] ?? '') === 'auto') {
                    return $this->jsonResponse(['error' => ['message' => 'auto route unavailable for images']], 404);
                }

                return $this->jsonResponse([
                    'id' => 'img_req_001',
                    'data' => [[
                        'b64_json' => self::ONE_PIXEL_PNG_B64,
                        'revised_prompt' => 'Refined minimalist graph illustration',
                    ]],
                ]);
            }

            throw new \LogicException('Unexpected path: '.$fullPath);
        });

        $this->postJson('/api/v1/ai-keys/magpie/apply-all', [
            'target_alias' => 'local',
            'model' => 'qwen-token-plan/auto',
            'sync_slots' => ['vision', 'image'],
        ])->assertOk();

        TenantContext::set($this->tenant);
        $article = Article::create([
            'project_id' => $this->project->id,
            'title' => 'GEO Article',
            'body_markdown' => 'Body content',
            'status' => 'draft',
        ]);

        $response = $this->postJson('/api/v1/materials/images/generate', [
            'prompt' => 'Minimalist green knowledge graph diagram',
            'size' => '1536x1024',
            'title' => '知识图谱配图',
            'article_id' => $article->id,
        ])->assertCreated();

        $response->assertJsonPath('provider', 'magpie');
        $response->assertJsonPath('model', 'qwen-token-plan/qwen-image-3.0-pro');
        $response->assertJsonPath('attached_article_id', $article->id);
        $this->assertSame(2, $imageAttempts, 'Auto 404 must fallback at most once to preferred owner image model.');

        $imageId = (int) $response->json('data.id');
        $image = ImageLibrary::withoutGlobalScopes()->findOrFail($imageId);
        $this->assertSame('/api/v1/materials/images/'.$imageId.'/file', $image->url);
        $this->assertSame('ai_generated', $image->source);
        $relativePath = substr((string) $image->storage, strlen('local:'));
        Storage::disk('local')->assertExists($relativePath);

        $this->assertDatabaseHas('model_call_logs', [
            'tenant_id' => $this->tenant->id,
            'provider' => 'magpie',
            'model' => 'qwen-token-plan/qwen-image-3.0-pro',
            'status' => 'completed',
        ]);

        // Authorized tenant can read private image file.
        $fileRes = $this->get('/api/v1/materials/images/'.$imageId.'/file')->assertOk();
        $fileRes->assertHeader('Content-Type', 'image/png');
        $fileRes->assertHeader('X-Content-Type-Options', 'nosniff');

        // Cross-tenant read must return 404.
        $otherTenant = Tenant::create(['name' => 'Other Workspace', 'subdomain' => 'other-img-ws', 'status' => 'active']);
        $otherUser = User::factory()->create(['tenant_id' => $otherTenant->id, 'role' => 'admin']);
        $this->loginAs($otherTenant, $otherUser);
        $this->get('/api/v1/materials/images/'.$imageId.'/file')->assertNotFound();

        // Deleting image as owning tenant cleans up local storage file.
        $this->loginAs($this->tenant, $this->user);
        $this->deleteJson('/api/v1/materials/images/'.$imageId)->assertOk();
        Storage::disk('local')->assertMissing($relativePath);
    }

    public function test_unknown_timeout_or_500_never_auto_retries_image_generation(): void
    {
        $imageAttempts = 0;
        $this->installTransport(function (string $method, string $fullPath) use (&$imageAttempts): Response {
            if ($fullPath === '/api/hello') {
                return $this->jsonResponse(['name' => 'magpie', 'version' => '0.1.5588']);
            }
            if ($fullPath === '/v1/models?kind=image') {
                return $this->jsonResponse(['data' => [
                    ['id' => 'qwen-token-plan/qwen-image-3.0-pro', 'kind' => 'image', 'owned_by' => 'qwen-token-plan'],
                ]]);
            }
            if ($fullPath === '/v1/images/generations') {
                $imageAttempts++;
                throw new OutboundRequestFailedException('timeout after send', beforeSend: false);
            }

            throw new \LogicException('Unexpected path: '.$fullPath);
        });

        $profile = $this->postJson('/api/v1/ai-keys/magpie/profiles', [
            'slot' => 'image',
            'target_alias' => 'local',
            'model' => 'auto',
        ])->assertCreated();
        $this->putJson('/api/v1/ai-keys/magpie/bindings/image', [
            'source_type' => 'profile',
            'profile_id' => $profile->json('id'),
        ])->assertOk();

        $this->postJson('/api/v1/materials/images/generate', [
            'prompt' => 'Clean architectural diagram',
        ])->assertStatus(503)
            ->assertJsonPath('code', 'image_generation_unknown');

        $this->assertSame(1, $imageAttempts, 'Unknown outcome must NEVER auto-retry image generation.');
        $this->assertDatabaseHas('model_call_logs', [
            'tenant_id' => $this->tenant->id,
            'status' => 'unknown',
        ]);
        $this->assertDatabaseCount('image_libraries', 0);
    }

    public function test_direct_third_party_image_rejects_non_image_mime_payload(): void
    {
        $this->installTransport(function (string $method, string $fullPath): Response {
            if ($fullPath === '/v1/images/generations') {
                return $this->jsonResponse([
                    'data' => [[
                        'b64_json' => base64_encode('<html><body>not an image</body></html>'),
                    ]],
                ]);
            }

            throw new \LogicException('Unexpected path: '.$fullPath);
        });

        $this->postJson('/api/v1/ai-keys', [
            'slot' => 'image',
            'provider' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-image-1',
            'api_key' => 'sk-test-direct-image',
        ])->assertCreated();

        $this->postJson('/api/v1/materials/images/generate', [
            'prompt' => 'Valid prompt with malformed provider payload',
        ])->assertUnprocessable()
            ->assertJsonPath('code', 'invalid_image_payload');

        $this->assertDatabaseCount('image_libraries', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_image_generation_requests_b64_json_and_accepts_data_uri_url(): void
    {
        $seenPayloads = [];
        $this->installTransport(function (string $method, string $fullPath, array $data) use (&$seenPayloads): Response {
            if ($fullPath === '/v1/images/generations') {
                $seenPayloads[] = $data;

                return $this->jsonResponse([
                    'data' => [[
                        'url' => 'data:image/png;base64,'.self::ONE_PIXEL_PNG_B64,
                    ]],
                ]);
            }

            throw new \LogicException('Unexpected path: '.$fullPath);
        });

        $this->postJson('/api/v1/ai-keys', [
            'slot' => 'image',
            'provider' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-image-1',
            'api_key' => 'sk-test-direct-image',
        ])->assertCreated();

        $created = $this->postJson('/api/v1/materials/images/generate', [
            'prompt' => 'Data URI image test',
        ])->assertCreated();

        $this->assertSame('b64_json', $seenPayloads[0]['response_format'] ?? null);
        $savedStorage = (string) ImageLibrary::withoutGlobalScopes()->findOrFail((int) $created->json('data.id'))->storage;
        $this->assertGreaterThan(60, strlen($savedStorage), 'Local generated image storage path (>60 chars) must persist on strict SQL engines.');
    }

    private function installTransport(\Closure $handler): object
    {
        $transport = new class($handler) implements OutboundTransport
        {
            public array $calls = [];

            public function __construct(private readonly \Closure $handler) {}

            public function send(PendingRequest $request, string $method, ResolvedOutboundTarget $target,
                array $data, int $maxBytes, bool $crossOrigin = false): Response
            {
                $path = (string) parse_url($target->url, PHP_URL_PATH);
                $query = (string) parse_url($target->url, PHP_URL_QUERY);
                $full = $query !== '' ? $path.'?'.$query : $path;
                $this->calls[] = [$method, $full, $data];

                return ($this->handler)($method, $full, $data);
            }
        };
        $this->app->instance(OutboundTransport::class, $transport);

        return $transport;
    }

    private function jsonResponse(array $body, int $status = 200): Response
    {
        return new Response(new PsrResponse($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR)));
    }

    private function loginAs(Tenant $tenant, User $user): void
    {
        TenantContext::set($tenant);
        Sanctum::actingAs($user, ['*']);
        $this->withServerVariables(['HTTP_HOST' => 'geo.example.test'])->withHeader('X-Tenant', $tenant->subdomain);
    }
}
