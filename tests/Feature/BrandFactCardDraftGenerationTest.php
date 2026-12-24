<?php

namespace Tests\Feature;

use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\ModelCallLog;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Contracts\AiProvider;
use App\Services\DTOs\AiProviderCallResult;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

class BrandFactCardDraftGenerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();
        config([
            'app.tenant_domain' => 'geo.example.test',
            'geo.visibility_panel_enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_extracts_draft_fact_cards_bound_to_document_without_auto_approval_and_deduplicates(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('facts-ai-ok');
        $project = $this->createProjectFor($tenant, $admin, '青岚储能', 'https://qinglan.example.com');
        $doc = $this->seedDocumentWithChunks($tenant, $project, $admin, '青岚工商业储能产品手册.pptx', 'ready', [
            '青岚储能官方网址为 https://qinglan.example.com，主打工商业液冷储能柜。',
            '标准版 215kWh 储能柜参考起步价为 18.8 万元/台，已通过 ISO9001 与 UL9540A 认证。',
        ]);

        // 预先存在一条相同主谓值卡片，应被自动去重跳过。
        TenantContext::set($tenant);
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'official_website',
            'subject' => '青岚储能',
            'predicate' => '官方网站',
            'fact_value' => 'https://qinglan.example.com',
            'locale' => 'zh-CN',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_document_id' => $doc->id,
            'evidence_document_title' => $doc->title,
            'evidence_source_status' => ProjectBrandFactCard::SOURCE_STATUS_INTACT,
            'review_status' => ProjectBrandFactCard::REVIEW_DRAFT,
            'version_number' => 1,
            'is_public_exportable' => false,
        ]);
        TenantContext::forget();

        $fakeProvider = $this->bindFakeAiProvider(
            fn (): AiProviderCallResult => new AiProviderCallResult(
                success: true,
                provider: 'openai',
                model: 'gpt-4.1-mini',
                content: json_encode([
                    'cards' => [
                        [
                            'fact_type' => 'official_website',
                            'subject' => '青岚储能',
                            'predicate' => '官方网站',
                            'fact_value' => 'https://qinglan.example.com',
                            'evidence_excerpt' => '青岚储能官方网址为 https://qinglan.example.com',
                        ],
                        [
                            'fact_type' => 'pricing',
                            'subject' => '青岚储能',
                            'predicate' => '标准版 215kWh 起步价',
                            'fact_value' => '18.8 万元/台',
                            'numeric_value' => 18.8,
                            'unit' => '万元/台',
                            'forbidden_claims' => ['免费赠送储能柜'],
                            'evidence_excerpt' => '标准版 215kWh 储能柜参考起步价为 18.8 万元/台',
                        ],
                        [
                            'fact_type' => 'qualification',
                            'subject' => '青岚储能',
                            'predicate' => '安全与质量认证',
                            'fact_value' => 'ISO9001 与 UL9540A',
                            'evidence_excerpt' => '已通过 ISO9001 与 UL9540A 认证',
                        ],
                    ],
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                promptTokens: 320,
                completionTokens: 180,
                totalTokens: 500,
                durationSeconds: 1.2,
                gateway: ['status' => 'completed', 'request_sent' => true, 'usage_available' => true],
            ),
        );

        Sanctum::actingAs($admin, ['*']);

        $res = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/fact-cards/generate-drafts", [
            'document_id' => $doc->id,
            'max_cards' => 8,
            'focus_hint' => '价格与认证',
        ])->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->assertSame(1, $fakeProvider->calls);
        $this->assertSame(2, (int) $res->json('data.created_count'));
        $this->assertSame(1, (int) $res->json('data.skipped_duplicate_count'));
        $this->assertSame($doc->id, (int) $res->json('data.document.id'));

        $cards = $res->json('data.cards');
        $this->assertCount(2, $cards);
        foreach ($cards as $card) {
            $this->assertSame('draft', $card['review_status']);
            $this->assertFalse($card['is_active_ground_truth']);
            $this->assertFalse($card['is_public_exportable']);
            $this->assertSame('self_reported', $card['evidence_tier']);
            $this->assertSame($doc->id, (int) $card['evidence_document_id']);
            $this->assertNotEmpty($card['evidence_excerpt']);
        }

        $this->assertSame(1, ModelCallLog::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
    }

    public function test_returns_422_without_fabricating_cards_when_model_unconfigured(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('facts-ai-unconf');
        $project = $this->createProjectFor($tenant, $admin, '青岚储能', 'https://qinglan.example.com');
        $doc = $this->seedDocumentWithChunks($tenant, $project, $admin, '客户简介.pptx', 'ready', [
            '青岚储能专注于工商业液冷储能。',
        ]);

        $fakeProvider = $this->bindFakeAiProvider(
            fn (): AiProviderCallResult => AiProviderCallResult::failure(
                '',
                '',
                '当前工作区尚未配置文本对话模型。',
                ['pre_send_rejection' => true, 'status' => 'failed', 'request_sent' => false, 'usage_available' => false],
            ),
        );

        Sanctum::actingAs($admin, ['*']);

        $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/fact-cards/generate-drafts", [
            'document_id' => $doc->id,
        ])->assertStatus(422)
            ->assertJsonPath('message', '当前工作区尚未配置文本对话模型。');

        $this->assertSame(1, $fakeProvider->calls);
        $this->assertSame(0, ProjectBrandFactCard::withoutGlobalScopes()->where('project_id', $project->id)->count());
        $this->assertSame(0, ModelCallLog::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
    }

    public function test_never_auto_retries_on_unknown_outcome_or_transport_exception(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('facts-ai-unknown');
        $project = $this->createProjectFor($tenant, $admin, '青岚储能', 'https://qinglan.example.com');
        $doc = $this->seedDocumentWithChunks($tenant, $project, $admin, '客户简介.pptx', 'ready', [
            '青岚储能提供 10 年质保。',
        ]);

        $fakeProvider = $this->bindFakeAiProvider(
            fn (): AiProviderCallResult => throw new RuntimeException('socket timeout after send'),
        );

        Sanctum::actingAs($admin, ['*']);

        $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/fact-cards/generate-drafts", [
            'document_id' => $doc->id,
        ])->assertStatus(503)
            ->assertJsonPath('action', 'model_call_result_unknown');

        $this->assertSame(1, $fakeProvider->calls);
        $this->assertSame(0, ProjectBrandFactCard::withoutGlobalScopes()->where('project_id', $project->id)->count());
    }

    public function test_returns_422_on_malformed_model_json_without_creating_cards(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('facts-ai-badjson');
        $project = $this->createProjectFor($tenant, $admin, '青岚储能', 'https://qinglan.example.com');
        $doc = $this->seedDocumentWithChunks($tenant, $project, $admin, '客户简介.pptx', 'ready', [
            '青岚储能提供 10 年质保。',
        ]);

        $this->bindFakeAiProvider(
            fn (): AiProviderCallResult => new AiProviderCallResult(
                success: true,
                provider: 'openai',
                model: 'gpt-4.1-mini',
                content: '抱歉，这里不是合法 JSON 输出。',
                promptTokens: 50,
                completionTokens: 20,
                totalTokens: 70,
                gateway: ['status' => 'completed', 'request_sent' => true, 'usage_available' => true],
            ),
        );

        Sanctum::actingAs($admin, ['*']);

        $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/fact-cards/generate-drafts", [
            'document_id' => $doc->id,
        ])->assertStatus(422);

        $this->assertSame(0, ProjectBrandFactCard::withoutGlobalScopes()->where('project_id', $project->id)->count());
    }

    public function test_enforces_tenant_project_and_ready_document_isolation_before_calling_model(): void
    {
        [$tenantA, $adminA] = $this->createTenantAdmin('facts-iso-a');
        [$tenantB, $adminB] = $this->createTenantAdmin('facts-iso-b');

        $projectA1 = $this->createProjectFor($tenantA, $adminA, '甲项目', 'https://a1.example.com');
        $projectA2 = $this->createProjectFor($tenantA, $adminA, '乙项目', 'https://a2.example.com');
        $docA2 = $this->seedDocumentWithChunks($tenantA, $projectA2, $adminA, '乙项目机密文档', 'ready', ['机密内容']);
        $processingDoc = $this->seedDocumentWithChunks($tenantA, $projectA1, $adminA, '解析中文档', 'processing', ['临时文本']);

        $fakeProvider = $this->bindFakeAiProvider(
            fn (): AiProviderCallResult => throw new RuntimeException('should never be invoked'),
        );

        // 1. 跨项目文档禁止引用，且不能触发模型调用。
        Sanctum::actingAs($adminA, ['*']);
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA1->id}/fact-cards/generate-drafts", [
            'document_id' => $docA2->id,
        ])->assertStatus(422);

        // 2. 未解析就绪的文档禁止抽取，且不能触发模型调用。
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA1->id}/fact-cards/generate-drafts", [
            'document_id' => $processingDoc->id,
        ])->assertStatus(422);

        // 3. 跨租户调用返回 404，且不能触发模型调用。
        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)->postJson("/api/v1/projects/{$projectA1->id}/fact-cards/generate-drafts", [
            'document_id' => $docA2->id,
        ])->assertNotFound();

        $this->assertSame(0, $fakeProvider->calls);
    }

    public function test_parse_model_candidates_filters_negative_observation_drafts(): void
    {
        $raw = json_encode([
            'cards' => [
                ['fact_type' => 'brand_identity', 'subject' => '星海传媒', 'predicate' => '企业全称', 'fact_value' => '星海文化传媒有限公司'],
                ['fact_type' => 'custom', 'subject' => '星海传媒', 'predicate' => '独立官网状态', 'fact_value' => '公网未检索到独立企业官网'],
                ['fact_type' => 'custom', 'subject' => '星海传媒', 'predicate' => '案例状态', 'fact_value' => '暂无公开客户案例'],
                ['fact_type' => 'custom', 'subject' => '星海传媒', 'predicate' => '报价明细', 'fact_value' => '待首访补采'],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $parsed = \App\Services\Geo\FactCards\BrandFactCardDraftGenerator::parseModelCandidates($raw, '星海传媒');
        $this->assertCount(1, $parsed);
        $this->assertSame('星海文化传媒有限公司', $parsed[0]['fact_value']);
    }

    /**
     * @param  callable(): AiProviderCallResult  $handler
     */
    private function bindFakeAiProvider(callable $handler): object
    {
        $fake = new class($handler) implements AiProvider
        {
            public int $calls = 0;

            /** @var callable(): AiProviderCallResult */
            private $handler;

            public function __construct(callable $handler)
            {
                $this->handler = $handler;
            }

            public function generate(string $prompt, ?string $system = null, array $options = []): AiProviderCallResult
            {
                $this->calls++;

                return ($this->handler)();
            }

            public function generateStructured(string $prompt, string $schema, ?string $system = null, array $options = []): AiProviderCallResult
            {
                return $this->generate($prompt, $system, $options);
            }

            public function availableProviders(Tenant $tenant): array
            {
                return [];
            }

            public function pickBestModel(Tenant $tenant, ?string $preferred = null): array
            {
                return [];
            }

            public function getTenantApiKey(Tenant $tenant, string $provider): ?string
            {
                return null;
            }

            public function embed(string $text, string $model = 'embedding', array $options = []): array
            {
                return ['embedding' => [], 'tokens' => 0];
            }

            public function embedBatch(array $texts, string $model = 'embedding', array $options = []): array
            {
                return ['embeddings' => [], 'tokens' => 0, 'error' => null];
            }
        };

        $this->app->instance(AiProvider::class, $fake);

        return $fake;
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

    /**
     * @param  list<string>  $chunkTexts
     */
    private function seedDocumentWithChunks(
        Tenant $tenant,
        Project $project,
        User $uploader,
        string $title,
        string $status,
        array $chunkTexts,
    ): KnowledgeDocument {
        TenantContext::set($tenant);
        try {
            $base = KnowledgeBase::query()
                ->where('tenant_id', $tenant->id)
                ->where('project_id', $project->id)
                ->first();
            if (! $base) {
                $base = KnowledgeBase::query()->create([
                    'tenant_id' => $tenant->id,
                    'project_id' => $project->id,
                    'name' => $project->name.' 知识库',
                    'status' => 'active',
                ]);
            }

            $doc = KnowledgeDocument::query()->create([
                'tenant_id' => $tenant->id,
                'knowledge_base_id' => $base->id,
                'project_id' => $project->id,
                'uploaded_by' => $uploader->id,
                'title' => $title,
                'source_type' => 'file',
                'status' => $status,
                'review_status' => 'approved',
                'chunk_count' => count($chunkTexts),
                'metadata' => [],
            ]);

            foreach ($chunkTexts as $idx => $text) {
                KnowledgeChunk::query()->create([
                    'tenant_id' => $tenant->id,
                    'document_id' => $doc->id,
                    'chunk_index' => $idx,
                    'content' => $text,
                    'token_count' => mb_strlen($text, 'UTF-8'),
                ]);
            }

            return $doc;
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
