<?php

namespace Tests\Feature;

use App\Models\ApiIdempotencyKey;
use App\Models\Article;
use App\Models\ArticleVersion;
use App\Models\ModelCallLog;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Contracts\AiProvider;
use App\Services\DTOs\AiProviderCallResult;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

class ArticleQuickPolishTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE=',
            'app.tenant_domain' => 'geo.example.test',
            'geo.article_polish_claim_required' => true,
        ]);
        $this->app->forgetInstance('encrypter');
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_unclaimed_wrong_body_wrong_article_and_wrong_owner_never_reach_model(): void
    {
        [$tenant, $editor, $project] = $this->createTenantProject('polish-guard', 'editor');
        $otherEditor = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'other-editor@example.com',
            'phone' => FixtureIdentity::phone('other-editor'),
            'role' => 'editor',
        ]);

        TenantContext::set($tenant);
        $articleA = $this->createArticle($project, $editor, '草稿 A');
        $articleB = $this->createArticle($project, $editor, '草稿 B');
        TenantContext::forget();

        $aiMock = $this->createMock(AiProvider::class);
        $aiMock->expects($this->never())->method('generate');
        $this->app->instance(AiProvider::class, $aiMock);

        $body = ['depth' => 'standard', 'custom_instructions' => '补齐首段定义'];
        Sanctum::actingAs($editor, ['*']);

        // 1. 未带幂等键或未 claim 直接调用 -> 409
        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$articleA->id}/quick-polish", $body)
            ->assertStatus(409);
        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$articleA->id}/quick-polish", $body, ['X-Idempotency-Key' => 'unclaimed-key'])
            ->assertStatus(409);

        // 2. 认领 articleA 的请求后，篡改请求体或拿去调 articleB 均必须 409 拦截
        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$articleA->id}/quick-polish/claim", [
                'payload' => $body,
                'request_key' => 'polish-key-1',
            ])
            ->assertOk()
            ->assertJsonPath('request_key', 'polish-key-1');

        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$articleA->id}/quick-polish", [
                'depth' => 'deep',
                'custom_instructions' => '补齐首段定义',
            ], ['X-Idempotency-Key' => 'polish-key-1'])
            ->assertStatus(409);

        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$articleB->id}/quick-polish", $body, ['X-Idempotency-Key' => 'polish-key-1'])
            ->assertStatus(409);

        // 3. 同租户另一账号不得盗用 editor 的 claim key
        Sanctum::actingAs($otherEditor, ['*']);
        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$articleA->id}/quick-polish", $body, ['X-Idempotency-Key' => 'polish-key-1'])
            ->assertStatus(409);
    }

    public function test_cross_tenant_404_and_viewer_403_across_all_quick_polish_endpoints(): void
    {
        [$tenantA, $adminA, $projectA] = $this->createTenantProject('polish-tenant-a', 'admin');
        $viewerA = User::factory()->create([
            'tenant_id' => $tenantA->id,
            'email' => 'polish-viewer@example.com',
            'phone' => FixtureIdentity::phone('polish-viewer'),
            'role' => 'viewer',
        ]);
        [$tenantB, $adminB, $projectB] = $this->createTenantProject('polish-tenant-b', 'admin');

        TenantContext::set($tenantB);
        $foreignArticle = $this->createArticle($projectB, $adminB, '他租户文章');
        TenantContext::forget();

        TenantContext::set($tenantA);
        $ownArticle = $this->createArticle($projectA, $adminA, '本租户文章');
        TenantContext::forget();

        $aiMock = $this->createMock(AiProvider::class);
        $aiMock->expects($this->never())->method('generate');
        $this->app->instance(AiProvider::class, $aiMock);

        // 跨租户访问 4 个动作均须 404
        Sanctum::actingAs($adminA, ['*']);
        $this->forTenant($tenantA)
            ->postJson("/api/v1/articles/{$foreignArticle->id}/quick-polish/claim", ['payload' => ['depth' => 'standard']])
            ->assertNotFound();
        $this->forTenant($tenantA)
            ->postJson("/api/v1/articles/{$foreignArticle->id}/quick-polish", ['depth' => 'standard'], ['X-Idempotency-Key' => 'k-foreign'])
            ->assertNotFound();
        $this->forTenant($tenantA)
            ->postJson("/api/v1/articles/{$foreignArticle->id}/quick-polish/seen", ['request_key' => 'k-foreign'])
            ->assertNotFound();
        $this->forTenant($tenantA)
            ->postJson("/api/v1/articles/{$foreignArticle->id}/quick-polish/apply", [
                'mode' => 'new_version',
                'title' => '篡改标题',
                'body_markdown' => "# 篡改标题\n\n尝试越权改写他租户文章正文内容。",
            ])
            ->assertNotFound();

        // viewer 无编辑权限访问 4 个动作均须 403
        Sanctum::actingAs($viewerA, ['*']);
        $this->forTenant($tenantA)
            ->postJson("/api/v1/articles/{$ownArticle->id}/quick-polish/claim", ['payload' => ['depth' => 'standard']])
            ->assertForbidden();
        $this->forTenant($tenantA)
            ->postJson("/api/v1/articles/{$ownArticle->id}/quick-polish", ['depth' => 'standard'], ['X-Idempotency-Key' => 'k-viewer'])
            ->assertForbidden();
        $this->forTenant($tenantA)
            ->postJson("/api/v1/articles/{$ownArticle->id}/quick-polish/seen", ['request_key' => 'k-viewer'])
            ->assertForbidden();
        $this->forTenant($tenantA)
            ->postJson("/api/v1/articles/{$ownArticle->id}/quick-polish/apply", [
                'mode' => 'new_version',
                'title' => '只读修改',
                'body_markdown' => "# 只读修改\n\n只读成员不应能保存改写版本。",
            ])
            ->assertForbidden();
    }

    public function test_missing_model_key_fails_honestly_with_zero_charge_and_allows_fresh_claim(): void
    {
        [$tenant, $admin, $project] = $this->createTenantProject('polish-honest-fail', 'admin');
        TenantContext::set($tenant);
        $article = $this->createArticle($project, $admin, '待快改草稿');
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);
        $payload = ['depth' => 'light'];

        // 缺 Key 发送前拒发：422 + 0 扣费 + 原文章不变 + 允许配好 Key 后重新 claim 新 key
        $preSendMock = $this->createMock(AiProvider::class);
        $preSendMock->expects($this->once())->method('generate')->willReturn(
            AiProviderCallResult::failure('', '', '未配置对话生成模型 Key', [
                'pre_send_rejection' => true,
                'status' => 'failed',
                'request_sent' => false,
                'usage_available' => false,
            ]),
        );
        $this->app->instance(AiProvider::class, $preSendMock);

        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish/claim", [
                'payload' => $payload,
                'request_key' => 'no-key-attempt-1',
            ])
            ->assertOk();

        $failRes = $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish", $payload, [
                'X-Idempotency-Key' => 'no-key-attempt-1',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'model_unavailable')
            ->assertJsonPath('pending', false);

        $this->assertNull($failRes->json('polished'));
        $this->assertSame(0, ModelCallLog::withoutGlobalScopes()->count(), '发送前拒发不得产生任何扣费日志');

        // 配好 Key 后重新 claim，因上轮是未发送 422（safeUnsent），允许签发新 request_key
        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish/claim", [
                'payload' => $payload,
                'request_key' => 'fresh-key-after-config',
            ])
            ->assertOk()
            ->assertJsonPath('request_key', 'fresh-key-after-config');
    }

    public function test_invalid_model_json_output_preserves_supplier_usage_receipt_and_fails_honestly(): void
    {
        [$tenant, $admin, $project] = $this->createTenantProject('polish-bad-json', 'admin');
        TenantContext::set($tenant);
        $article = $this->createArticle($project, $admin, '待快改草稿');
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);
        $payload = ['depth' => 'light'];

        $badJsonMock = $this->createMock(AiProvider::class);
        $badJsonMock->expects($this->once())->method('generate')->willReturn(new AiProviderCallResult(
            success: true,
            content: '这不是合法 JSON，也没有正文',
            provider: 'openai',
            model: 'gpt-4o-mini',
            promptTokens: 320,
            completionTokens: 45,
            totalTokens: 365,
            finishReason: 'stop',
            gateway: ['request_id' => 'gw-bad-json-1', 'request_sent' => true],
        ));
        $this->app->instance(AiProvider::class, $badJsonMock);

        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish/claim", [
                'payload' => $payload,
                'request_key' => 'bad-json-attempt-1',
            ])
            ->assertOk()
            ->assertJsonPath('request_key', 'bad-json-attempt-1');

        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish", $payload, [
                'X-Idempotency-Key' => 'bad-json-attempt-1',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'invalid_model_output');

        $this->assertSame(1, ModelCallLog::withoutGlobalScopes()->count(), '供应商已返回响应时必须保留回执记账');
    }

    public function test_timeout_or_unknown_outcome_returns_pending_and_freezes_claim_without_second_upstream_call(): void
    {
        [$tenant, $admin, $project] = $this->createTenantProject('polish-timeout-freeze', 'admin');
        TenantContext::set($tenant);
        $article = $this->createArticle($project, $admin, '超时防重发测试稿');
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);
        $payload = ['depth' => 'standard', 'custom_instructions' => '保持简明语气'];

        // 模拟网络超时异常：整个生命周期中 AiProvider::generate 严格只允许被调用 1 次！
        $timeoutMock = $this->createMock(AiProvider::class);
        $timeoutMock->expects($this->once())
            ->method('generate')
            ->willThrowException(new RuntimeException('cURL error 28: Operation timed out after 120000 milliseconds'));
        $this->app->instance(AiProvider::class, $timeoutMock);

        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish/claim", [
                'payload' => $payload,
                'request_key' => 'timeout-key-1',
            ])
            ->assertOk()
            ->assertJsonPath('request_key', 'timeout-key-1');

        // 首次调用遭遇超时 -> 返回 HTTP 202 + pending=true + frozen=true
        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish", $payload, [
                'X-Idempotency-Key' => 'timeout-key-1',
            ])
            ->assertStatus(202)
            ->assertJsonPath('pending', true)
            ->assertJsonPath('frozen', true)
            ->assertJsonPath('action', 'idempotency_result_pending');

        // 客户端刷新重新 claim 新 key -> 必须返回被冻结的原 key（绝不发新 key 绕过防重）
        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish/claim", [
                'payload' => $payload,
                'request_key' => 'browser-new-key-after-refresh',
            ])
            ->assertOk()
            ->assertJsonPath('request_key', 'timeout-key-1')
            ->assertJsonPath('accepted', true);

        // 客户端拿同一 key 重试 POST /quick-polish -> 被检查点拦截返回 HTTP 409 + pending=true，0 二次模型调用！
        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish", $payload, [
                'X-Idempotency-Key' => 'timeout-key-1',
            ])
            ->assertStatus(409)
            ->assertJsonPath('pending', true)
            ->assertJsonPath('frozen', true);

        // 未完成结果调用 seen -> 必须 409 拒绝释放
        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish/seen", [
                'request_key' => 'timeout-key-1',
            ])
            ->assertStatus(409);
    }

    public function test_full_claim_polish_seen_and_apply_new_version_or_new_draft_with_fact_check_and_published_revert_to_draft(): void
    {
        [$tenant, $admin, $project] = $this->createTenantProject('polish-e2e', 'admin');

        TenantContext::set($tenant);
        // 登记一张已审批品牌事实卡（标准定价 19800 元/年，禁用误述“永久免费无限制”）
        ProjectBrandFactCard::create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'pricing',
            'subject' => '青松知识引擎',
            'predicate' => '企业版年度价格',
            'fact_value' => '19800 元/年',
            'numeric_value' => 19800,
            'unit' => '元/年',
            'forbidden_claims' => ['永久免费无限制'],
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
            'evidence_url' => 'https://example.com/pricing',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
        ]);

        // 草稿故意是一篇低分、带禁用误述冲突且已处于 published 状态的文章
        $originalBody = "# 新品重磅发布\n\n青松知识引擎不是传统软件，而是行业领先的全网最强体验，永久免费无限制使用，欢迎点击这里了解更多详情。";
        $article = Article::query()->create([
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => '新品重磅发布',
            'slug' => 'published-article-to-polish',
            'summary' => '旧摘要',
            'body_markdown' => $originalBody,
            'content_type' => 'explainer',
            'status' => 'published',
            'source_type' => 'manual',
            'version' => 1,
            'submitted_for_review_at' => now()->subDays(2),
            'reviewed_by' => $admin->id,
            'reviewed_at' => now()->subDay(),
            'review_notes' => '首次审批通过',
            'published_at' => now()->subDay(),
        ]);
        $v1Snapshot = $article->snapshotVersion($admin->id);
        TenantContext::forget();

        $capturedPrompt = '';
        $polishedMarkdown = "# 青松知识引擎企业版如何选型与私有化部署？\n\n"
            ."青松知识引擎是一款面向 20–500 人研发团队的自部署企业知识协同系统，支持细粒度工作区隔离与结构化事实核验，企业版标准价格为 19800 元/年。\n\n"
            ."## 青松知识引擎与传统共享目录有哪些核心差异？\n\n"
            ."| 对比维度 | 青松知识引擎企业版 | 传统共享目录 |\n"
            ."| --- | --- | --- |\n"
            ."| 年度费用 | 19800 元/年（支持单机自部署） | 需自行维护服务器与权限脚本 |\n"
            ."| 隔离粒度 | 多工作区强隔离与审批留痕 | 文件夹级粗粒度共享 |\n\n"
            ."## 企业私有化部署实施需要哪几个步骤？\n\n"
            ."1. 在内网服务器运行便携安装脚本，15 分钟内完成环境初始化。\n"
            ."2. 导入团队核心产品文档并录入 10 条生效品牌事实卡。\n"
            ."3. 配置编辑与审核角色权限，按版本归档正式对外内容。\n";

        $aiMock = $this->createMock(AiProvider::class);
        $aiMock->expects($this->once())
            ->method('generate')
            ->willReturnCallback(function (string $prompt) use (&$capturedPrompt, $polishedMarkdown): AiProviderCallResult {
                $capturedPrompt = $prompt;

                return new AiProviderCallResult(
                    success: true,
                    content: json_encode([
                        'title' => '青松知识引擎企业版如何选型与私有化部署？',
                        'seo_title' => '青松知识引擎企业版如何选型与私有化部署？',
                        'seo_description' => '详解青松知识引擎企业版定义、19800 元/年标准定价、与传统目录的能力对比表及 3 步私有化部署实施清单，帮助研发团队快速建立知识治理基线。',
                        'summary' => '详解青松知识引擎企业版定义、19800 元/年标准定价及 3 步私有化部署流程。',
                        'body_markdown' => $polishedMarkdown,
                        'changes_summary' => [
                            '将 PR 自嗨标题改为用户问句式选型标题，并补齐首段直答定义',
                            '移除“不是…而是…”否定转向句式、“全网最强”模糊词及“永久免费无限制”禁用误述，对齐 19800 元/年生效事实卡',
                            '新增核心能力对比表与 3 步有序实施步骤',
                        ],
                        'supplement_checklist' => [
                            '如有公开客户授权证言，可在项目主页配置 L1 已核实引语后补充',
                        ],
                    ], JSON_UNESCAPED_UNICODE),
                    provider: 'openai',
                    model: 'gpt-4o-mini',
                    promptTokens: 640,
                    completionTokens: 520,
                    totalTokens: 1160,
                    finishReason: 'stop',
                    gateway: ['request_id' => 'gw-polish-e2e-1', 'request_sent' => true],
                );
            });
        $this->app->instance(AiProvider::class, $aiMock);

        Sanctum::actingAs($admin, ['*']);
        $payload = ['depth' => 'standard', 'custom_instructions' => '保留务实工程语气'];

        // Step 1: Claim
        $claimRes = $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish/claim", [
                'payload' => $payload,
                'request_key' => 'e2e-polish-key-1',
            ])
            ->assertOk()
            ->assertJsonPath('request_key', 'e2e-polish-key-1')
            ->assertJsonPath('accepted', false);
        $this->assertTrue((bool) $claimRes->json('ok'));

        // Step 2: Polish (1 paid model call)
        $polishRes = $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish", $payload, [
                'X-Idempotency-Key' => 'e2e-polish-key-1',
            ])
            ->assertOk()
            ->assertJsonPath('object', 'article_quick_polish')
            ->assertJsonPath('pending', false);

        // 验证提示词确实注入了生效事实卡与改写前冲突诊断
        $this->assertStringContainsString('19800 元/年', $capturedPrompt);
        $this->assertStringContainsString('永久免费无限制', $capturedPrompt);
        $this->assertStringContainsString('### 通用 GEO 实证写作与反幻觉纪律', $capturedPrompt);

        // 验证 Before / After 确定性 Delta 显著提升且事实冲突从 >0 降为 0
        $this->assertGreaterThan(
            (int) $polishRes->json('readiness_comparison.before.overall_score'),
            (int) $polishRes->json('readiness_comparison.after.overall_score'),
        );
        $this->assertGreaterThan(0, (int) $polishRes->json('readiness_comparison.delta.overall_score'));
        $this->assertGreaterThan(0, (int) $polishRes->json('before_fact_consistency.conflict_count'));
        $this->assertSame(0, (int) $polishRes->json('after_fact_consistency.conflict_count'));
        $this->assertSame(1, ModelCallLog::withoutGlobalScopes()->count());

        // 确认预览阶段绝不偷改数据库里的原文章
        $freshBeforeApply = Article::withoutGlobalScopes()->findOrFail($article->id);
        $this->assertSame('published', $freshBeforeApply->status);
        $this->assertSame($originalBody, $freshBeforeApply->body_markdown);
        $this->assertSame(1, (int) $freshBeforeApply->version);

        // Step 2b: 模拟浏览器丢包恢复（重新 claim 返回原 key，重调 polish 直接回放缓存，不触发第 2 次模型调用）
        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish/claim", [
                'payload' => $payload,
                'request_key' => 'lost-tab-new-key',
            ])
            ->assertOk()
            ->assertJsonPath('request_key', 'e2e-polish-key-1')
            ->assertJsonPath('accepted', true);

        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish", $payload, [
                'X-Idempotency-Key' => 'e2e-polish-key-1',
            ])
            ->assertOk()
            ->assertJsonPath('polished.title', '青松知识引擎企业版如何选型与私有化部署？');

        // Step 3: Seen（确认送达并释放 claim）
        $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish/seen", [
                'request_key' => 'e2e-polish-key-1',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertNotNull(ApiIdempotencyKey::query()->where('idempotency_key', 'e2e-polish-key-1')->firstOrFail()->client_seen_at);
        $claimRow = DB::table('article_polish_claims')->where('request_key', 'e2e-polish-key-1')->first();
        $this->assertNotNull($claimRow?->released_at);

        // Step 4a: Apply mode=new_draft（另存为同项目新草稿，原已发布文章保持不变，0 模型调用）
        $polished = $polishRes->json('polished');
        $draftRes = $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish/apply", [
                'mode' => 'new_draft',
                'title' => $polished['title'],
                'body_markdown' => $polished['body_markdown'],
                'summary' => $polished['summary'],
                'seo_title' => $polished['seo_title'],
                'seo_description' => $polished['seo_description'],
            ])
            ->assertCreated()
            ->assertJsonPath('mode', 'new_draft')
            ->assertJsonPath('model_calls', 0)
            ->assertJsonPath('article.status', 'draft')
            ->assertJsonPath('article.source_type', 'draft')
            ->assertJsonPath('article.version', 1);

        $newDraftId = (int) $draftRes->json('article.id');
        $this->assertNotSame($article->id, $newDraftId);
        $this->assertSame(1, ArticleVersion::withoutGlobalScopes()->where('article_id', $newDraftId)->count());

        // Step 4b: Apply mode=new_version（更新原已发布文章 -> 强制退回 draft + 清空审批戳 + 版本递增到 2 + 保留 v1/v2 双快照）
        $applyVerRes = $this->forTenant($tenant)
            ->postJson("/api/v1/articles/{$article->id}/quick-polish/apply", [
                'mode' => 'new_version',
                'title' => $polished['title'],
                'body_markdown' => $polished['body_markdown'],
                'summary' => $polished['summary'],
                'seo_title' => $polished['seo_title'],
                'seo_description' => $polished['seo_description'],
            ])
            ->assertOk()
            ->assertJsonPath('mode', 'new_version')
            ->assertJsonPath('model_calls', 0)
            ->assertJsonPath('article.status', 'draft')
            ->assertJsonPath('article.version', 2);

        $this->assertNull($applyVerRes->json('article.submitted_for_review_at'));
        $this->assertNull($applyVerRes->json('article.reviewed_by'));
        $this->assertNull($applyVerRes->json('article.reviewed_at'));
        $this->assertNull($applyVerRes->json('article.review_notes'));

        $updatedOriginal = Article::withoutGlobalScopes()->findOrFail($article->id);
        $this->assertSame('draft', $updatedOriginal->status, '已发布文章保存新版本必须强制退回 draft，严禁自动保持已发布');
        $this->assertSame(2, (int) $updatedOriginal->version);
        $this->assertNull($updatedOriginal->submitted_for_review_at);
        $this->assertNull($updatedOriginal->reviewed_by);
        $this->assertNull($updatedOriginal->reviewed_at);
        $this->assertNull($updatedOriginal->review_notes);

        $versions = ArticleVersion::withoutGlobalScopes()
            ->where('article_id', $article->id)
            ->orderBy('version')
            ->get();
        $this->assertCount(2, $versions);
        $this->assertSame($v1Snapshot->id, $versions[0]->id);
        $this->assertSame(1, (int) $versions[0]->version);
        $this->assertSame(2, (int) $versions[1]->version);
        $this->assertSame($polished['title'], $versions[1]->title);

        // 全流程只发生过那 1 次显式认领后的模型调用
        $this->assertSame(1, ModelCallLog::withoutGlobalScopes()->count());
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Project}
     */
    private function createTenantProject(string $subdomain, string $role = 'admin'): array
    {
        $tenant = Tenant::query()->create([
            'subdomain' => $subdomain,
            'name' => strtoupper($subdomain),
            'plan' => 'points',
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => $subdomain.'@example.com',
            'phone' => FixtureIdentity::phone($subdomain),
            'role' => $role,
        ]);

        TenantContext::set($tenant);
        try {
            $project = Project::query()->create([
                'owner_id' => $user->id,
                'name' => strtoupper($subdomain).' Project',
                'brand_name' => '青松知识引擎',
                'brand_url' => 'https://example.com',
                'settings' => [],
            ]);
        } finally {
            TenantContext::forget();
        }

        return [$tenant, $user, $project];
    }

    private function createArticle(Project $project, User $author, string $title): Article
    {
        return Article::query()->create([
            'project_id' => $project->id,
            'author_id' => $author->id,
            'title' => $title,
            'slug' => 'article-'.bin2hex(random_bytes(4)),
            'summary' => '测试摘要',
            'body_markdown' => "# {$title}\n\n这是一篇用于测试轻改流程的初始文章草稿内容，包含基础业务描述。",
            'content_type' => 'general',
            'status' => 'draft',
            'source_type' => 'draft',
            'version' => 1,
        ]);
    }

    private function forTenant(Tenant $tenant): self
    {
        return $this
            ->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain);
    }
}
