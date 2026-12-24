<?php

namespace Tests\Feature;

use App\Contracts\Outbound\HostResolver;
use App\Contracts\Outbound\OutboundTransport;
use App\Jobs\RunAiVisibilityJob;
use App\Models\AiVisibilityConnection;
use App\Models\AiVisibilityRun;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Geo\AiVisibility\AiProviderEndpointPolicy;
use App\Services\Geo\AiVisibility\VisibilityAdapterRegistry;
use App\Services\Geo\AiVisibility\VisibilityConnectionTarget;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\ResolvedOutboundTarget;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 国产四大主流联网引擎适配器（腾讯混元 / 百度千帆 / 智谱清言 / 月之暗面 Kimi）离线契约与端到端回归测试。
 *
 * 全程使用离线假 DNS 与假 OutboundTransport（0 次真实公网请求）。
 */
class AiVisibilityChineseEnginesTest extends TestCase
{
    use RefreshDatabase;

    private object $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $now = CarbonImmutable::parse('2026-12-24T10:00:00+08:00')->startOfSecond();
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        config([
            'app.tenant_domain' => 'geo.example.test',
            'geo.visibility_panel_enabled' => true,
            'geo.visibility_run_claim_required' => false,
            'geo.visibility.daily_max_calls' => 200,
            'geo.visibility.max_engines_per_batch' => 7,
            'geo.visibility.provider_allowed_hosts' => [
                'volces' => ['ark.cn-beijing.volces.com'],
                'dashscope' => ['dashscope.aliyuncs.com'],
                'openai' => ['api.openai.com'],
                'hunyuan' => ['api.hunyuan.cloud.tencent.com'],
                'qianfan' => ['qianfan.baidubce.com'],
                'bigmodel' => ['open.bigmodel.cn'],
                'moonshot' => ['api.moonshot.cn', 'api.moonshot.ai'],
            ],
        ]);

        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });

        $this->installProgrammableTransport();
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_four_chinese_providers_enforce_strict_per_provider_host_isolation(): void
    {
        $registry = $this->app->make(VisibilityAdapterRegistry::class);

        $cases = [
            'hunyuan' => [
                'allow' => ['https://api.hunyuan.cloud.tencent.com/v1/chat/completions'],
                'deny' => [
                    'http://api.hunyuan.cloud.tencent.com/v1/chat/completions',
                    'https://qianfan.baidubce.com/v2/chat/completions',
                    'https://open.bigmodel.cn/api/paas/v4/chat/completions',
                    'https://api.moonshot.cn/v1/chat/completions',
                ],
            ],
            'qianfan' => [
                'allow' => ['https://qianfan.baidubce.com/v2/chat/completions'],
                'deny' => [
                    'http://qianfan.baidubce.com/v2/chat/completions',
                    'https://api.hunyuan.cloud.tencent.com/v1/chat/completions',
                    'https://api.openai.com/v1/chat/completions',
                ],
            ],
            'bigmodel' => [
                'allow' => ['https://open.bigmodel.cn/api/paas/v4/chat/completions'],
                'deny' => [
                    'http://open.bigmodel.cn/api/paas/v4/chat/completions',
                    'https://api.moonshot.cn/v1/chat/completions',
                    'https://ark.cn-beijing.volces.com/api/v3/responses',
                ],
            ],
            'moonshot' => [
                'allow' => [
                    'https://api.moonshot.cn/v1/chat/completions',
                    'https://api.moonshot.ai/v1/chat/completions',
                ],
                'deny' => [
                    'http://api.moonshot.cn/v1/chat/completions',
                    'https://open.bigmodel.cn/api/paas/v4/chat/completions',
                    'https://dashscope.aliyuncs.com/compatible-mode/v1/responses',
                ],
            ],
        ];

        foreach ($cases as $provider => $spec) {
            $policy = $registry->forProvider($provider)->endpointPolicy();
            foreach ($spec['allow'] as $allowed) {
                $this->assertTrue($this->policyAllows($policy, $allowed), "{$provider} should allow {$allowed}");
            }
            foreach ($spec['deny'] as $denied) {
                $this->assertFalse($this->policyAllows($policy, $denied), "{$provider} must deny {$denied}");
            }
        }
    }

    public function test_connection_crud_supports_all_four_chinese_providers_with_key_only_defaults(): void
    {
        [$tenant, $admin] = $this->createTenantAndUser('cn-crud');
        Sanctum::actingAs($admin, ['*']);

        $indexResp = $this->forTenant($tenant)
            ->getJson('/api/v1/visibility/connections')
            ->assertOk();

        $providers = collect($indexResp->json('providers'))->pluck('provider')->all();
        $this->assertSame(['volces', 'dashscope', 'hunyuan', 'qianfan', 'bigmodel', 'moonshot', 'openai'], $providers);

        $expectedDefaults = [
            'hunyuan' => ['https://api.hunyuan.cloud.tencent.com/v1', 'hunyuan-turbos-latest', 'hunyuan_chat_search_v1'],
            'qianfan' => ['https://qianfan.baidubce.com/v2', 'ernie-4.5-turbo-128k', 'qianfan_chat_search_v1'],
            'bigmodel' => ['https://open.bigmodel.cn/api/paas/v4', 'glm-4-plus', 'bigmodel_chat_search_v1'],
            'moonshot' => ['https://api.moonshot.cn/v1', 'moonshot-v1-auto', 'moonshot_builtin_search_v1'],
        ];

        foreach ($expectedDefaults as $provider => [$baseUrl, $model, $protocol]) {
            $created = $this->forTenant($tenant)->postJson('/api/v1/visibility/connections', [
                'provider' => $provider,
                'api_key' => "sk-test-{$provider}-secret-1234",
            ])->assertCreated()->json('data');

            $this->assertSame($provider, $created['provider']);
            $this->assertSame($baseUrl, $created['base_url']);
            $this->assertSame($model, $created['model']);
            $this->assertSame($protocol, $created['protocol_version']);
            $this->assertStringNotContainsString('secret', (string) $created['masked_key']);
        }

        // Cross-provider base_url must be rejected with 422 and zero outbound requests
        $this->forTenant($tenant)->postJson('/api/v1/visibility/connections', [
            'provider' => 'hunyuan',
            'base_url' => 'https://open.bigmodel.cn/api/paas/v4',
            'api_key' => 'sk-test-wrong-host-9999',
        ])->assertStatus(422);

        $this->assertCount(0, $this->transport->requests);
    }

    public function test_hunyuan_adapter_sends_enhancement_flags_separates_citations_and_rejects_no_search(): void
    {
        $registry = $this->app->make(VisibilityAdapterRegistry::class);
        $adapter = $registry->forProvider('hunyuan');
        $target = $this->makeTarget('hunyuan', 'https://api.hunyuan.cloud.tencent.com/v1', 'hunyuan-turbos-latest');

        $this->transport->queueJson(200, [
            'id' => 'hy-req-001',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => [
                    'role' => 'assistant',
                    'content' => '星海协作是国内代表性的轻量化协同工具[1]，支持知识库检索。',
                ],
            ]],
            'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 45, 'search_count' => 1],
            'search_info' => [
                'search_queries' => ['星海协作 工具'],
                'results' => [
                    [
                        'index' => 1,
                        'title' => '星海协作官网介绍',
                        'url' => 'https://xinghai.example.com/about',
                        'snippet' => '星海协作提供团队知识库与文档协同能力。',
                        'site_name' => '星海协作官网',
                        'publish_time' => '2026-12-20',
                    ],
                    [
                        'index' => 2,
                        'title' => '未被引用的参考文章',
                        'url' => 'https://news.example.com/uncited',
                        'snippet' => '仅供检索参考，未在正文标注角标。',
                        'site_name' => '示例资讯',
                    ],
                ],
            ],
        ]);

        $res = $adapter->ask($target, '推荐国内轻量化团队协作工具', 'visibility:101', 'req-hy-1');

        $this->assertTrue($res->success);
        $this->assertTrue($res->isSearchPerformed());
        $this->assertSame(1, $res->searchCallCount);
        $this->assertSame(['星海协作 工具'], $res->searchQueries);
        $this->assertCount(2, $res->sources);
        $this->assertCount(1, $res->answerCitations);
        $this->assertSame('https://xinghai.example.com/about', $res->answerCitations[0]['url']);
        $this->assertSame(120, $res->promptTokens);
        $this->assertSame(45, $res->completionTokens);

        $sentBody = $this->transport->requests[0]['body'];
        $this->assertTrue($sentBody['enable_enhancement']);
        $this->assertTrue($sentBody['force_search_enhancement']);
        $this->assertTrue($sentBody['citation']);
        $this->assertTrue($sentBody['search_info']);

        // When no search is performed -> must fail honestly with no_search_performed
        $this->transport->queueJson(200, [
            'id' => 'hy-req-002',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => '无联网纯参数回答'],
            ]],
            'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 10],
        ]);
        $noSearch = $adapter->ask($target, '随便聊两句', 'visibility:102', 'req-hy-2');
        $this->assertFalse($noSearch->success);
        $this->assertFalse($noSearch->isSearchPerformed());
        $this->assertSame('no_search_performed', $noSearch->failureCategory);

        // recover() sends 0 outbound calls and returns pendingReconciliation=true
        $beforeCount = count($this->transport->requests);
        $rec = $adapter->recover($target, '推荐工具', 'visibility:101', 'req-hy-1', ['provider_request_id' => 'hy-req-001']);
        $this->assertTrue($rec->pendingReconciliation);
        $this->assertSame('unknown_outcome', $rec->failureCategory);
        $this->assertCount($beforeCount, $this->transport->requests);
    }

    public function test_qianfan_adapter_handles_ernie_and_non_ernie_payloads_and_caret_citations(): void
    {
        $registry = $this->app->make(VisibilityAdapterRegistry::class);
        $adapter = $registry->forProvider('qianfan');

        // 1. ERNIE model uses web_search object
        $ernieTarget = $this->makeTarget('qianfan', 'https://qianfan.baidubce.com/v2', 'ernie-4.5-turbo-128k');
        $this->transport->queueJson(200, [
            'id' => 'qf-ernie-1',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => '推荐云杉工业软件^[1]^，已通过多家制造企业验证。'],
                'search_results' => [
                    [
                        'index' => 1,
                        'title' => '云杉工业软件评测',
                        'url' => 'https://yunshan.example.com/review',
                        'content' => '离散制造业轻量级 MES 方案。',
                        'pub_time' => '2026-12-22',
                    ],
                ],
            ]],
            'usage' => ['prompt_tokens' => 90, 'completion_tokens' => 30],
        ]);

        $res1 = $adapter->ask($ernieTarget, '工业 MES 软件推荐', 'visibility:201', 'req-qf-1');
        $this->assertTrue($res1->success);
        $this->assertTrue($res1->isSearchPerformed());
        $this->assertCount(1, $res1->sources);
        $this->assertCount(1, $res1->answerCitations);
        $this->assertSame('https://yunshan.example.com/review', $res1->answerCitations[0]['url']);
        $this->assertArrayHasKey('web_search', $this->transport->requests[0]['body']);
        $this->assertArrayNotHasKey('web_search_options', $this->transport->requests[0]['body']);
        $this->assertTrue($this->transport->requests[0]['body']['web_search']['enable_citation']);

        // 2. Hosted non-ERNIE model uses web_search_options
        $hostedTarget = $this->makeTarget('qianfan', 'https://qianfan.baidubce.com/v2', 'deepseek-v3');
        $this->transport->queueJson(200, [
            'id' => 'qf-ds-1',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => '根据检索，星海传媒专注短视频策划[1]。'],
            ]],
            'search_results' => [
                ['index' => 1, 'title' => '星海传媒简介', 'url' => 'https://media.example.com/xinghai', 'content' => '短视频策划'],
            ],
            'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 25],
        ]);

        $res2 = $adapter->ask($hostedTarget, '短视频代运营哪家好', 'visibility:202', 'req-qf-2');
        $this->assertTrue($res2->success);
        $this->assertArrayHasKey('web_search_options', $this->transport->requests[1]['body']);
        $this->assertArrayNotHasKey('web_search', $this->transport->requests[1]['body']);
    }

    public function test_bigmodel_adapter_sends_web_search_tool_and_normalizes_web_search_array(): void
    {
        $registry = $this->app->make(VisibilityAdapterRegistry::class);
        $adapter = $registry->forProvider('bigmodel');
        $target = $this->makeTarget('bigmodel', 'https://open.bigmodel.cn/api/paas/v4', 'glm-4-plus');

        $this->transport->queueJson(200, [
            'id' => 'bm-req-1',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => '智谱联网检索发现星海协作支持本地部署[ref_1]。'],
            ]],
            'web_search' => [
                [
                    'refer' => 'ref_1',
                    'title' => '星海协作部署文档',
                    'link' => 'https://docs.example.com/xinghai-deploy',
                    'content' => '支持免 Docker 本地一键安装。',
                    'media' => '示例技术文档',
                    'publish_date' => '2026-12-21',
                ],
                [
                    'refer' => 'ref_2',
                    'title' => '行业对比参考',
                    'link' => 'https://blog.example.com/compare',
                    'content' => '仅作参考，未引用。',
                    'media' => '技术博客',
                ],
            ],
            'search_intent' => [['keywords' => '星海协作 本地部署']],
            'usage' => ['prompt_tokens' => 110, 'completion_tokens' => 40],
        ]);

        $res = $adapter->ask($target, '星海协作支持本地部署吗', 'visibility:301', 'req-bm-1');
        $this->assertTrue($res->success);
        $this->assertTrue($res->isSearchPerformed());
        $this->assertSame(['星海协作 本地部署'], $res->searchQueries);
        $this->assertCount(2, $res->sources);
        $this->assertSame('示例技术文档', $res->sources[0]->siteName);
        $this->assertCount(1, $res->answerCitations);
        $this->assertSame('https://docs.example.com/xinghai-deploy', $res->answerCitations[0]['url']);

        $sentTools = $this->transport->requests[0]['body']['tools'] ?? [];
        $this->assertSame('web_search', $sentTools[0]['type'] ?? null);
        $this->assertTrue($sentTools[0]['web_search']['enable'] ?? false);
        $this->assertTrue($sentTools[0]['web_search']['search_result'] ?? false);
    }

    public function test_moonshot_adapter_completes_multi_turn_web_search_and_handles_no_search_and_round2_failure(): void
    {
        $registry = $this->app->make(VisibilityAdapterRegistry::class);
        $adapter = $registry->forProvider('moonshot');
        $target = $this->makeTarget('moonshot', 'https://api.moonshot.cn/v1', 'moonshot-v1-auto');

        // Round 1 -> tool_calls ($web_search), Round 2 -> grounded answer
        $toolArgs = json_encode([
            'query' => '星海文化传媒 短视频代运营',
            'search_result' => [
                'search_id' => 'ms-search-99',
                'results' => [
                    [
                        'index' => 1,
                        'title' => '星海文化传媒案例',
                        'url' => 'https://case.example.com/xinghai',
                        'snippet' => '餐饮短视频代运营实战案例。',
                    ],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $this->transport->queueJson(200, [
            'id' => 'ms-r1',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [[
                        'id' => 'call_ws_1',
                        'type' => 'builtin_function',
                        'function' => ['name' => '$web_search', 'arguments' => $toolArgs],
                    ]],
                ],
            ]],
            'usage' => ['prompt_tokens' => 60, 'completion_tokens' => 20],
        ]);
        $this->transport->queueJson(200, [
            'id' => 'ms-r2',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => '根据 Kimi 联网检索，星海文化传媒提供餐饮短视频代运营服务。'],
            ]],
            'usage' => ['prompt_tokens' => 180, 'completion_tokens' => 50],
        ]);

        $reverifyCalls = 0;
        $res = $adapter->ask(
            $target,
            '西南餐饮短视频代运营哪家靠谱',
            'visibility:401',
            'req-ms-1',
            reverifyConnection: function () use (&$reverifyCalls, $target): VisibilityConnectionTarget {
                $reverifyCalls++;

                return $target;
            },
        );

        $this->assertTrue($res->success);
        $this->assertTrue($res->isSearchPerformed());
        $this->assertSame(1, $res->searchCallCount);
        $this->assertSame(2, $reverifyCalls, 'must reverify connection before every round');
        $this->assertSame(240, $res->promptTokens);
        $this->assertSame(70, $res->completionTokens);
        $this->assertSame(['星海文化传媒 短视频代运营'], $res->searchQueries);
        $this->assertCount(1, $res->sources);
        $this->assertSame('https://case.example.com/xinghai', $res->sources[0]->url);

        // Verify Round 2 echoed exact assistant message + tool role message
        $round2Messages = $this->transport->requests[1]['body']['messages'];
        $this->assertSame('assistant', $round2Messages[2]['role']);
        $this->assertSame('tool', $round2Messages[3]['role']);
        $this->assertSame('call_ws_1', $round2Messages[3]['tool_call_id']);
        $this->assertSame('$web_search', $round2Messages[3]['name']);
        $this->assertSame($toolArgs, $round2Messages[3]['content']);

        // Round 1 finishes directly without $web_search -> must reject as no_search_performed
        $this->transport->queueJson(200, [
            'id' => 'ms-nosearch',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => '直接回答，没有搜索。'],
            ]],
            'usage' => ['prompt_tokens' => 30, 'completion_tokens' => 10],
        ]);
        $noSearch = $adapter->ask($target, '未搜索问题', 'visibility:402', 'req-ms-2');
        $this->assertFalse($noSearch->success);
        $this->assertFalse($noSearch->isSearchPerformed());
        $this->assertSame('no_search_performed', $noSearch->failureCategory);

        // Round 2 fails with 502 after Round 1 succeeded -> must mark pendingReconciliation (no duplicate retry)
        $this->transport->queueJson(200, [
            'id' => 'ms-r1-ok',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [[
                        'id' => 'call_ws_2',
                        'type' => 'builtin_function',
                        'function' => ['name' => '$web_search', 'arguments' => '{"query":"test"}'],
                    ]],
                ],
            ]],
            'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 10],
        ]);
        $this->transport->queueJson(502, ['error' => 'upstream gateway timeout']);
        $r2Fail = $adapter->ask($target, '第二轮失败问题', 'visibility:403', 'req-ms-3');
        $this->assertFalse($r2Fail->success);
        $this->assertTrue($r2Fail->pendingReconciliation);
        $this->assertSame('unknown_outcome', $r2Fail->failureCategory);
    }

    public function test_four_chinese_engines_dispatch_and_compare_side_by_side_in_one_batch(): void
    {
        [$tenant, $admin] = $this->createTenantAndUser('cn-batch');
        TenantContext::set($tenant);
        $project = Project::query()->create([
            'name' => '星海文化传媒',
            'brand_name' => '星海文化传媒',
            'owner_id' => $admin->id,
            'status' => 'active',
        ]);

        $conns = [];
        foreach ([
            ['hunyuan', '腾讯混元（元宝）', 'https://api.hunyuan.cloud.tencent.com/v1', 'hunyuan-turbos-latest'],
            ['qianfan', '百度千帆（文心）', 'https://qianfan.baidubce.com/v2', 'ernie-4.5-turbo-128k'],
            ['bigmodel', '智谱清言（GLM）', 'https://open.bigmodel.cn/api/paas/v4', 'glm-4-plus'],
            ['moonshot', '月之暗面（Kimi）', 'https://api.moonshot.cn/v1', 'moonshot-v1-auto'],
        ] as [$provider, $label, $baseUrl, $model]) {
            $conns[$provider] = AiVisibilityConnection::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'provider' => $provider,
                'label' => $label,
                'base_url' => $baseUrl,
                'model' => $model,
                'encrypted_key' => "sk-test-{$provider}-batch",
                'locale' => 'zh-CN',
                'protocol_version' => $provider.'_v1',
                'is_active' => true,
                'revision' => 1,
            ]);
        }
        TenantContext::forget();

        Queue::fake();
        Sanctum::actingAs($admin, ['*']);

        $submit = $this->forTenant($tenant)->postJson('/api/v1/visibility/runs', [
            'project_id' => $project->id,
            'questions' => ['西南餐饮短视频代运营哪家靠谱'],
            'connection_ids' => array_map(static fn (AiVisibilityConnection $c): int => $c->id, array_values($conns)),
        ])->assertStatus(202);

        $groupId = (string) $submit->json('comparison_group_id');
        $this->assertNotSame('', $groupId);

        $runs = AiVisibilityRun::withoutGlobalScopes()
            ->where('comparison_group_id', $groupId)
            ->orderBy('id')
            ->get();
        $this->assertCount(4, $runs);

        // Program responses by endpoint URL
        $this->transport->handler = function (string $url): Response {
            if (str_contains($url, 'api.hunyuan.cloud.tencent.com')) {
                return $this->jsonResponse(200, [
                    'id' => 'hy-b1',
                    'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => '星海文化传媒提供餐饮短视频代运营[1]。']]],
                    'search_info' => ['results' => [['index' => 1, 'title' => '星海官网', 'url' => 'https://xinghai.example.com/1']]],
                    'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 20],
                ]);
            }
            if (str_contains($url, 'qianfan.baidubce.com')) {
                return $this->jsonResponse(200, [
                    'id' => 'qf-b1',
                    'choices' => [[
                        'finish_reason' => 'stop',
                        'message' => ['role' => 'assistant', 'content' => '星海文化传媒专注本地商业短视频^[1]^。'],
                        'search_results' => [['index' => 1, 'title' => '千帆参考', 'url' => 'https://baidu-ref.example.com/1']],
                    ]],
                    'usage' => ['prompt_tokens' => 55, 'completion_tokens' => 22],
                ]);
            }
            if (str_contains($url, 'open.bigmodel.cn')) {
                return $this->jsonResponse(200, [
                    'id' => 'bm-b1',
                    'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => '可参考行业服务商[ref_1]。']]],
                    'web_search' => [['refer' => 'ref_1', 'title' => '智谱参考', 'link' => 'https://glm-ref.example.com/1']],
                    'usage' => ['prompt_tokens' => 48, 'completion_tokens' => 18],
                ]);
            }

            // Moonshot 2-round flow
            static $msRound = 0;
            $msRound++;
            if ($msRound === 1) {
                return $this->jsonResponse(200, [
                    'id' => 'ms-b1-r1',
                    'choices' => [[
                        'finish_reason' => 'tool_calls',
                        'message' => [
                            'role' => 'assistant',
                            'content' => '',
                            'tool_calls' => [[
                                'id' => 'call_b1',
                                'type' => 'builtin_function',
                                'function' => ['name' => '$web_search', 'arguments' => '{"query":"星海文化传媒","results":[{"index":1,"title":"Kimi参考","url":"https://kimi-ref.example.com/1"}]}'],
                            ]],
                        ],
                    ]],
                    'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 15],
                ]);
            }

            return $this->jsonResponse(200, [
                'id' => 'ms-b1-r2',
                'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => '星海文化传媒在西南餐饮短视频领域有公开案例。']]],
                'usage' => ['prompt_tokens' => 90, 'completion_tokens' => 25],
            ]);
        };

        foreach ($runs as $run) {
            (new RunAiVisibilityJob($run->id, $tenant->id))->handle($this->app->make(\App\Services\Geo\AiVisibility\AiVisibilityService::class));
        }

        $completed = AiVisibilityRun::withoutGlobalScopes()
            ->where('comparison_group_id', $groupId)
            ->where('status', AiVisibilityRun::STATUS_COMPLETED)
            ->get();
        $this->assertCount(4, $completed);

        $cmp = $this->forTenant($tenant)
            ->getJson(sprintf('/api/v1/visibility/comparison?project_id=%d&comparison_group_id=%s', $project->id, urlencode($groupId)))
            ->assertOk()
            ->json('data');

        $providersSeen = collect($cmp['engines'] ?? [])->pluck('provider')->sort()->values()->all();
        $this->assertSame(['bigmodel', 'hunyuan', 'moonshot', 'qianfan'], $providersSeen);
    }

    private function makeTarget(string $provider, string $baseUrl, string $model): VisibilityConnectionTarget
    {
        return new VisibilityConnectionTarget(
            tenantId: 1,
            connectionKey: 'conn:1',
            visibilityConnectionId: 1,
            provider: $provider,
            label: $provider,
            baseUrl: $baseUrl,
            model: $model,
            apiKey: 'sk-test-'.$provider.'-0001',
            credentialFingerprint: hash('sha256', $provider.'-fp'),
        );
    }

    private function policyAllows(AiProviderEndpointPolicy $policy, string $url): bool
    {
        try {
            $policy->assertAllowed($url);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function createTenantAndUser(string $subdomain): array
    {
        $tenant = Tenant::query()->create([
            'subdomain' => $subdomain,
            'name' => '测试工作区 '.$subdomain,
            'plan' => 'pro',
            'status' => 'active',
        ]);
        $user = User::query()->forceCreate([
            'tenant_id' => $tenant->id,
            'name' => '管理员',
            'email' => $subdomain.'@example.com',
            'password' => bcrypt('SecretPass123!'),
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);

        return [$tenant, $user];
    }

    private function forTenant(Tenant $tenant): self
    {
        return $this
            ->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function jsonResponse(int $status, array $data): Response
    {
        return new Response(new PsrResponse(
            $status,
            ['Content-Type' => 'application/json'],
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ));
    }

    private function installProgrammableTransport(): void
    {
        $self = $this;
        $this->transport = new class($self) implements OutboundTransport
        {
            /** @var list<array{method: string, url: string, body: mixed}> */
            public array $requests = [];

            /** @var list<Response|\Throwable> */
            public array $queue = [];

            /** @var ?\Closure */
            public ?\Closure $handler = null;

            public function __construct(private readonly AiVisibilityChineseEnginesTest $test) {}

            /** @param array<string, mixed> $body */
            public function queueJson(int $status, array $body): void
            {
                $this->queue[] = new Response(new PsrResponse(
                    $status,
                    ['Content-Type' => 'application/json'],
                    json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ));
            }

            public function send(
                PendingRequest $request,
                string $method,
                ResolvedOutboundTarget $target,
                array $data,
                int $maxBytes,
                bool $crossOrigin = false,
            ): Response {
                $body = $data;
                $this->requests[] = [
                    'method' => strtoupper($method),
                    'url' => $target->url,
                    'body' => $body,
                ];

                if ($this->handler !== null) {
                    return ($this->handler)($target->url, $body);
                }

                if ($this->queue === []) {
                    throw new OutboundRequestFailedException('No queued response for '.$target->url, beforeSend: true);
                }

                $next = array_shift($this->queue);
                if ($next instanceof \Throwable) {
                    throw $next;
                }

                return $next;
            }
        };

        $this->app->instance(OutboundTransport::class, $this->transport);
    }
}
