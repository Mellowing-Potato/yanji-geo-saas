<?php

namespace Tests\Feature;

use App\Contracts\Outbound\HostResolver;
use App\Contracts\Outbound\OutboundTransport;
use App\Models\AiVisibilityConnection;
use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\ProjectFactAuditRun;
use App\Models\ProjectFactConflict;
use App\Models\ProjectMonitoringAlert;
use App\Models\ProjectMonitoringSchedule;
use App\Models\Tenant;
use App\Models\User;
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
 * 阶段二第三步（GEO-09）：预算受控的定时周期巡检与异动告警回归测试。
 *
 * 覆盖：
 *  1. 策略保存、Webhook 加密存储与脱敏展示（绝不回显明文）、非 HTTPS 拒绝与跨租户 404 隔离；
 *  2. 项目单次调用硬上限冻结预算（超限 0 入队 + budget_exceeded 告警）；
 *  3. 未决未知尝试（STATUS_RECONCILIATION_REQUIRED）熔断暂停（0 入队、绝不重发、手动复位恢复）；
 *  4. 无异动静默（0 告警）vs 提及率波动/分歧题/事实冲突/外链异常四类异动告警 + 安全出站 Webhook 投递与 SSRF 拦截；
 *  5. `geo:monitoring-tick` 调度命令与站内告警确认（ack）。
 */
class ProjectPeriodicMonitoringAndAlertsTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $fixedNow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixedNow = CarbonImmutable::parse('2026-12-11T17:30:00+08:00')->startOfSecond();
        Carbon::setTestNow($this->fixedNow);
        CarbonImmutable::setTestNow($this->fixedNow);

        config([
            'geo.visibility.enabled' => true,
            'app.tenant_domain' => 'geo.example.test',
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_schedule_configuration_encrypts_and_masks_webhook_and_enforces_tenant_isolation(): void
    {
        [$tenantA, $adminA, $projectA] = $this->createProjectFixture('geo09-cfg-a');
        [$tenantB, $adminB] = $this->createProjectFixture('geo09-cfg-b');

        Sanctum::actingAs($adminA, ['*']);

        // 默认配置关闭、无告警
        $this->forTenant($tenantA)
            ->getJson("/api/v1/projects/{$projectA->id}/monitoring-schedule")
            ->assertOk()
            ->assertJsonPath('schedule.enabled', false)
            ->assertJsonPath('schedule.status', ProjectMonitoringSchedule::STATUS_PAUSED)
            ->assertJsonPath('schedule.has_webhook', false)
            ->assertJsonPath('unacknowledged_alerts_count', 0);

        // 非 HTTPS Webhook 必须被 422 拒绝
        $this->forTenant($tenantA)
            ->putJson("/api/v1/projects/{$projectA->id}/monitoring-schedule", [
                'enabled' => true,
                'cadence' => 'weekly',
                'webhook_channel' => 'feishu',
                'webhook_url' => 'http://hooks.example.com/secret-token-123',
            ])
            ->assertStatus(422);

        // 保存 HTTPS Webhook：仅返回脱敏地址，明文 token 绝不出现在响应中
        $secretToken = 'sk-test-webhook-secret-998877';
        $saveResp = $this->forTenant($tenantA)
            ->putJson("/api/v1/projects/{$projectA->id}/monitoring-schedule", [
                'enabled' => true,
                'cadence' => 'biweekly',
                'max_calls_per_run' => 25,
                'circuit_breaker_unknown_threshold' => 2,
                'webhook_channel' => 'feishu',
                'webhook_url' => "https://hooks.example.com/bot/{$secretToken}",
            ])
            ->assertOk()
            ->assertJsonPath('schedule.enabled', true)
            ->assertJsonPath('schedule.cadence', 'biweekly')
            ->assertJsonPath('schedule.status', ProjectMonitoringSchedule::STATUS_ACTIVE)
            ->assertJsonPath('schedule.has_webhook', true)
            ->assertJsonPath('schedule.webhook_url_masked', 'https://hooks.example.com/***');

        $this->assertStringNotContainsString($secretToken, (string) $saveResp->getContent());

        // GET 回读同样绝不吐出明文
        $getResp = $this->forTenant($tenantA)
            ->getJson("/api/v1/projects/{$projectA->id}/monitoring-schedule")
            ->assertOk();
        $this->assertStringNotContainsString($secretToken, (string) $getResp->getContent());

        // 租户 B 访问租户 A 的巡检配置必须 404
        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)
            ->getJson("/api/v1/projects/{$projectA->id}/monitoring-schedule")
            ->assertNotFound();
        $this->forTenant($tenantB)
            ->putJson("/api/v1/projects/{$projectA->id}/monitoring-schedule", ['enabled' => false])
            ->assertNotFound();
    }

    public function test_budget_hard_cap_and_unknown_outcome_circuit_breaker_prevent_runaway_spend(): void
    {
        Queue::fake();
        [$tenant, $admin, $project] = $this->createProjectFixture('geo09-guard', '青松工业', 'https://qingsong.example.com');

        TenantContext::set($tenant);
        $conn = AiVisibilityConnection::query()->create([
            'tenant_id' => $tenant->id,
            'label' => '百炼联网连接',
            'provider' => 'dashscope',
            'model' => 'qwen3.7-plus',
            'base_url' => 'https://dashscope.aliyuncs.com/api/v2/apps/protocols/compatible-mode/v1',
            'encrypted_key' => 'sk-test-dashscope-key-0001',
            'locale' => 'zh-CN',
            'protocol_version' => 'dashscope_responses_v1',
            'is_active' => true,
            'revision' => 1,
        ]);

        [$set, $version] = $this->createQuestionSetFixture($tenant, $admin, $project, [
            '工业软件私有化部署选哪家？',
            '国产 MES 系统对比评测？',
            '制造企业数字化选型指南？',
        ]);
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);

        // 1) 配置 max_calls_per_run = 2，但问集有 3 题 × 1 引擎 × 1 轮 = 3 次 -> 必须拦截且 0 入队
        $this->forTenant($tenant)
            ->putJson("/api/v1/projects/{$project->id}/monitoring-schedule", [
                'enabled' => true,
                'cadence' => 'weekly',
                'run_visibility_sampling' => true,
                'question_set_id' => $set->id,
                'connection_ids' => [(string) $conn->id],
                'sample_count' => 1,
                'max_calls_per_run' => 2,
                'run_publication_drift_checks' => false,
            ])
            ->assertOk();

        $budgetResp = $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/monitoring-schedule/run-now")
            ->assertOk()
            ->assertJsonPath('data.summary.visibility_sampling.status', 'blocked_project_budget')
            ->assertJsonPath('data.summary.visibility_sampling.enqueued_runs', 0);

        $this->assertSame(0, AiVisibilityRun::query()->count());
        $this->assertContains(
            ProjectMonitoringAlert::TYPE_BUDGET_EXCEEDED,
            $budgetResp->json('data.summary.alert_types'),
        );

        // 2) 放宽单次上限至 10，但先写入 2 条未决未知（reconciliation_required）运行 -> 立即触发熔断，0 入队
        $this->forTenant($tenant)
            ->putJson("/api/v1/projects/{$project->id}/monitoring-schedule", [
                'max_calls_per_run' => 10,
                'circuit_breaker_unknown_threshold' => 2,
            ])
            ->assertOk();

        TenantContext::set($tenant);
        for ($i = 0; $i < 2; $i++) {
            AiVisibilityRun::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'user_id' => $admin->id,
                'batch_id' => 'unknown-batch-'.$i,
                'comparison_group_id' => 'unknown-cmp-'.$i,
                'question_set_id' => $set->id,
                'question_set_version_id' => $version->id,
                'question_item_key' => 'q-'.$i,
                'question_index' => $i,
                'question' => '未知尝试问题 '.$i,
                'provider' => 'dashscope',
                'model' => 'qwen3.7-plus',
                'status' => AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED,
            ]);
        }
        TenantContext::forget();

        $breakerResp = $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/monitoring-schedule/run-now")
            ->assertOk()
            ->assertJsonPath('data.summary.visibility_sampling.status', 'circuit_broken')
            ->assertJsonPath('data.summary.visibility_sampling.enqueued_runs', 0)
            ->assertJsonPath('data.schedule.status', ProjectMonitoringSchedule::STATUS_CIRCUIT_BROKEN);

        // 严格验证：没有任何新增 run（仍是原先那 2 条）
        $this->assertSame(2, AiVisibilityRun::query()->count());
        $this->assertContains(
            ProjectMonitoringAlert::TYPE_CIRCUIT_BREAKER_TRIPPED,
            $breakerResp->json('data.summary.alert_types'),
        );

        // 3) 手动 reset_circuit_breaker=true 后恢复 active
        $this->forTenant($tenant)
            ->putJson("/api/v1/projects/{$project->id}/monitoring-schedule", [
                'enabled' => true,
                'reset_circuit_breaker' => true,
            ])
            ->assertOk()
            ->assertJsonPath('schedule.status', ProjectMonitoringSchedule::STATUS_ACTIVE)
            ->assertJsonPath('schedule.circuit_broken_reason', null);
    }

    public function test_anomaly_only_alerts_zero_cost_link_check_safe_webhook_delivery_and_scheduler_tick(): void
    {
        [$tenant, $admin, $project] = $this->createProjectFixture('geo09-anom', '明远智造', 'https://mingyuan.example.com');
        [$tenantOther, $adminOther] = $this->createProjectFixture('geo09-other');

        $webhookCalls = [];
        $this->bindFakeOutbound(
            dnsMap: [
                'hooks.example.com' => ['93.184.216.34'],
                'blog.example.com' => ['93.184.216.34'],
                'internal.example.test' => ['127.0.0.1'],
            ],
            routes: [
                'https://blog.example.com/posts/broken-link' => [
                    'status' => 404,
                    'headers' => ['Content-Type' => 'text/html; charset=utf-8'],
                    'body' => '<html><body>Not Found</body></html>',
                ],
                'https://hooks.example.com/feishu/test-bot' => [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => '{"code":0,"msg":"ok"}',
                ],
            ],
            capturedPostCalls: $webhookCalls,
        );

        Sanctum::actingAs($admin, ['*']);

        // 1) 无异动时执行巡检：0 告警（无噪音）
        $cleanResp = $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/monitoring-schedule/run-now")
            ->assertOk()
            ->assertJsonPath('data.summary.alerts_created', 0);
        $this->assertSame([], $cleanResp->json('data.alerts'));

        // 2) 制造四类真实异动：同口径提及率暴跌 + 多引擎分歧 + 事实冲突 + 外链 404
        $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/publication-checks/external-links/batch", [
                'lines' => "https://blog.example.com/posts/broken-link | 行业专栏稿 | 2026-12-01\n",
            ])
            ->assertCreated();

        TenantContext::set($tenant);
        [$set, $version] = $this->createQuestionSetFixture($tenant, $admin, $project, [
            '工业质检系统怎么选？',
            '视觉检测软件推荐？',
        ]);

        // 同口径前一批（2/2 = 100%）vs 最新批（0/2 = 0%，下降 100% ≥ 15%）
        foreach ([0, 1] as $idx) {
            AiVisibilityRun::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'user_id' => $admin->id,
                'batch_id' => 'batch-prev',
                'comparison_group_id' => 'cmp-prev',
                'question_set_id' => $set->id,
                'question_set_version_id' => $version->id,
                'question_item_key' => 'q-'.$idx,
                'question_index' => $idx,
                'question' => $idx === 0 ? '工业质检系统怎么选？' : '视觉检测软件推荐？',
                'is_branded' => false,
                'config_version' => 'cfg-doubao-v1',
                'engine_key' => 'volces_ark',
                'engine_label' => '豆包联网',
                'provider' => 'volces_ark',
                'model' => 'doubao-test',
                'status' => AiVisibilityRun::STATUS_COMPLETED,
                'search_performed' => true,
                'search_call_count' => 1,
                'answer_text' => '推荐使用明远智造工业质检方案。',
                'completed_at' => $this->fixedNow->subDays(7),
            ]);
            AiVisibilityRun::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'user_id' => $admin->id,
                'batch_id' => 'batch-curr',
                'comparison_group_id' => 'cmp-curr',
                'question_set_id' => $set->id,
                'question_set_version_id' => $version->id,
                'question_item_key' => 'q-'.$idx,
                'question_index' => $idx,
                'question' => $idx === 0 ? '工业质检系统怎么选？' : '视觉检测软件推荐？',
                'is_branded' => false,
                'config_version' => 'cfg-doubao-v1',
                'engine_key' => 'volces_ark',
                'engine_label' => '豆包联网',
                'provider' => 'volces_ark',
                'model' => 'doubao-test',
                'status' => AiVisibilityRun::STATUS_COMPLETED,
                'search_performed' => true,
                'search_call_count' => 1,
                'answer_text' => '市场上有多家通用视觉检测软件供应商。',
                'completed_at' => $this->fixedNow->subHours(2),
            ]);
        }

        // 在最新比较组 cmp-curr 增加另一引擎提及 -> 制造 partial_engine_divergence
        AiVisibilityRun::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'batch_id' => 'batch-curr-bailian',
            'comparison_group_id' => 'cmp-curr',
            'question_set_id' => $set->id,
            'question_set_version_id' => $version->id,
            'question_item_key' => 'q-0',
            'question_index' => 0,
            'question' => '工业质检系统怎么选？',
            'is_branded' => false,
            'config_version' => 'cfg-bailian-v1',
            'engine_key' => 'dashscope',
            'engine_label' => '阿里云百炼',
            'provider' => 'dashscope',
            'model' => 'qwen-test',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_performed' => true,
            'search_call_count' => 1,
            'answer_text' => '明远智造在工业质检领域表现突出。',
            'completed_at' => $this->fixedNow->subHour(),
        ]);

        // 制造 1 条已确认品牌事实冲突
        $card = ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'pricing',
            'subject' => '明远智造',
            'predicate' => '标准版年费',
            'fact_value' => '36000 元/年',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://mingyuan.example.com/pricing',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
        ]);
        $auditRun = ProjectFactAuditRun::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'facts_snapshot' => [['id' => $card->id]],
            'summary_payload' => ['suspected_conflict_count' => 1],
            'audited_at' => $this->fixedNow->subMinutes(20),
        ]);
        ProjectFactConflict::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'audit_run_id' => $auditRun->id,
            'fact_card_id' => $card->id,
            'verdict' => ProjectFactConflict::VERDICT_SUSPECTED_ERROR,
            'rule_code' => 'numeric_value_mismatch',
            'observed_claim' => '明远智造年费 1000 元',
            'expected_fact_snapshot' => ['fact_value' => '36000 元/年'],
            'human_status' => ProjectFactConflict::HUMAN_CONFIRMED,
        ]);
        TenantContext::forget();

        // 配置飞书公网 Webhook 并启用周期巡检（把 next_run_at 置为已到期供 geo:monitoring-tick 执行）
        $this->forTenant($tenant)
            ->putJson("/api/v1/projects/{$project->id}/monitoring-schedule", [
                'enabled' => true,
                'cadence' => 'weekly',
                'run_visibility_sampling' => false,
                'run_publication_drift_checks' => true,
                'mention_drop_threshold_pct' => 15,
                'webhook_channel' => 'feishu',
                'webhook_url' => 'https://hooks.example.com/feishu/test-bot',
            ])
            ->assertOk();

        $schedule = ProjectMonitoringSchedule::withoutGlobalScopes()
            ->where('project_id', $project->id)
            ->firstOrFail();
        $schedule->update([
            'next_run_at' => $this->fixedNow->subMinute()->setTimezone((string) config('app.timezone', 'UTC')),
        ]);

        // 运行调度命令 geo:monitoring-tick
        $this->artisan('geo:monitoring-tick')
            ->expectsOutputToContain('due=1 executed=1 skipped=0')
            ->assertSuccessful();

        $afterResp = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/monitoring-schedule")
            ->assertOk();

        $alertTypes = array_column($afterResp->json('alerts'), 'alert_type');
        $this->assertContains(ProjectMonitoringAlert::TYPE_MENTION_RATE_SWING, $alertTypes);
        $this->assertContains(ProjectMonitoringAlert::TYPE_NEW_DIVERGENCE_QUESTIONS, $alertTypes);
        $this->assertContains(ProjectMonitoringAlert::TYPE_NEW_FACT_CONFLICTS, $alertTypes);
        $this->assertContains(ProjectMonitoringAlert::TYPE_PUBLICATION_LINK_ISSUE, $alertTypes);
        $this->assertGreaterThanOrEqual(4, count($webhookCalls));
        $this->assertSame(ProjectMonitoringAlert::WEBHOOK_SENT, $afterResp->json('alerts.0.webhook_status'));

        // 确认一条告警；跨租户确认必须 404
        $firstAlertId = (int) $afterResp->json('alerts.0.id');
        $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/monitoring-alerts/{$firstAlertId}/ack")
            ->assertOk()
            ->assertJsonPath('alert.id', $firstAlertId);

        Sanctum::actingAs($adminOther, ['*']);
        $this->forTenant($tenantOther)
            ->postJson("/api/v1/projects/{$project->id}/monitoring-alerts/{$firstAlertId}/ack")
            ->assertNotFound();

        // 3) SSRF 防护验证：解析到 127.0.0.1 的 Webhook 必须被 SafeOutboundHttpClient 拦截并标为 blocked
        Sanctum::actingAs($admin, ['*']);
        $this->forTenant($tenant)
            ->putJson("/api/v1/projects/{$project->id}/monitoring-schedule", [
                'webhook_channel' => 'generic',
                'webhook_url' => 'https://internal.example.test/webhook',
            ])
            ->assertOk();

        $ssrfResp = $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/monitoring-schedule/run-now")
            ->assertOk();

        $this->assertNotEmpty($ssrfResp->json('data.alerts'));
        $this->assertSame(
            ProjectMonitoringAlert::WEBHOOK_BLOCKED,
            $ssrfResp->json('data.alerts.0.webhook_status'),
        );
    }

    /**
     * @param  array<string, list<string>>  $dnsMap
     * @param  array<string, array{status: int, headers: array<string, string>, body: string}>  $routes
     * @param  list<array{url: string, data: array<string, mixed>}>  $capturedPostCalls
     */
    private function bindFakeOutbound(array $dnsMap, array $routes, array &$capturedPostCalls): void
    {
        $this->app->instance(HostResolver::class, new class($dnsMap) implements HostResolver
        {
            /** @param  array<string, list<string>>  $dnsMap */
            public function __construct(private readonly array $dnsMap) {}

            public function resolve(string $host): array
            {
                return $this->dnsMap[strtolower($host)] ?? [];
            }
        });

        $this->app->instance(OutboundTransport::class, new class($routes, $capturedPostCalls) implements OutboundTransport
        {
            /**
             * @param  array<string, array{status: int, headers: array<string, string>, body: string}>  $routes
             * @param  list<array{url: string, data: array<string, mixed>}>  $capturedPostCalls
             */
            public function __construct(
                private readonly array $routes,
                private array &$capturedPostCalls,
            ) {}

            public function send(
                PendingRequest $request,
                string $method,
                ResolvedOutboundTarget $target,
                array $data,
                int $maxBytes,
                bool $crossOrigin = false,
            ): Response {
                if (strtoupper($method) === 'POST') {
                    $this->capturedPostCalls[] = ['url' => $target->url, 'data' => $data];
                }
                $route = $this->routes[$target->url] ?? ['status' => 404, 'headers' => ['Content-Type' => 'text/plain'], 'body' => 'not found'];

                return new Response(new PsrResponse($route['status'], $route['headers'], $route['body']));
            }
        });
    }

    /**
     * @param  list<string>  $questions
     * @return array{0: AiVisibilityQuestionSet, 1: AiVisibilityQuestionSetVersion}
     */
    private function createQuestionSetFixture(Tenant $tenant, User $admin, Project $project, array $questions): array
    {
        $set = AiVisibilityQuestionSet::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'name' => '定期巡检问集',
            'locale' => 'zh-CN',
            'status' => 'active',
        ]);
        $version = AiVisibilityQuestionSetVersion::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'question_set_id' => $set->id,
            'version_number' => 1,
            'locale' => 'zh-CN',
            'created_by' => $admin->id,
            'question_count' => count($questions),
            'branded_count' => 0,
            'unbranded_count' => count($questions),
            'content_hash' => hash('sha256', implode('|', $questions)),
        ]);
        $set->update(['current_version_id' => $version->id]);

        foreach ($questions as $idx => $qText) {
            AiVisibilityQuestionSetItem::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'question_set_id' => $set->id,
                'question_set_version_id' => $version->id,
                'sort_order' => $idx,
                'item_key' => 'q-'.$idx,
                'question' => $qText,
                'is_branded' => false,
                'intent_tier' => 'comparison',
                'priority' => 'P0',
            ]);
        }

        return [$set, $version];
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Project}
     */
    private function createProjectFixture(string $subdomain, string $brandName = '测试品牌', string $brandUrl = 'https://brand.example.com'): array
    {
        $tenant = Tenant::query()->create([
            'name' => '测试租户 '.$subdomain,
            'subdomain' => $subdomain,
            'status' => 'active',
        ]);
        TenantContext::set($tenant);
        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'admin',
        ]);
        $host = parse_url($brandUrl, PHP_URL_HOST) ?: 'brand.example.com';
        $project = Project::query()->create([
            'owner_id' => $admin->id,
            'name' => '项目 '.$subdomain,
            'brand_name' => $brandName,
            'brand_url' => $brandUrl,
            'settings' => [
                'visibility_entity_config' => [
                    'confirmed' => true,
                    'version_number' => 1,
                    'brand_name' => $brandName,
                    'brand_aliases' => [],
                    'brand_domains' => [$host],
                    'competitors' => [],
                ],
            ],
        ]);
        TenantContext::forget();

        return [$tenant, $admin, $project];
    }

    private function forTenant(Tenant $tenant): self
    {
        return $this->withHeaders([
            'Host' => $tenant->subdomain.'.geo.example.test',
            'X-Tenant-ID' => (string) $tenant->id,
        ]);
    }
}
