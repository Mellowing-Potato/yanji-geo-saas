<?php

namespace Tests\Feature;

use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Project;
use App\Models\ProjectPublicationCheck;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Geo\AiVisibility\ThirdPartySourceClassifier;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * GEO-08B 一期（发稿回链四态漏斗与批量公开链接快捷登记）+ GEO-04 项目级官网体检权重开关回归测试。
 */
class PublicationBacklinkFunnelAndSiteAuditWeightTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $fixedNow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixedNow = CarbonImmutable::parse('2026-12-11T10:00:00+08:00')->startOfSecond();
        Carbon::setTestNow($this->fixedNow);
        CarbonImmutable::setTestNow($this->fixedNow);

        config([
            'geo.visibility.enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_external_public_links_batch_import_feeds_four_state_backlink_funnel_and_isolates_tenants(): void
    {
        [$tenantA, $adminA, $projectA] = $this->createProjectFixture('geo08b-funnel-a');
        [$tenantB, $adminB, $projectB] = $this->createProjectFixture('geo08b-funnel-b');

        Sanctum::actingAs($adminA, ['*']);

        // 1. 先配置一条 GEO-02B 项目自定义信源规则，验证发稿回链联动生效
        $this->forTenant($tenantA)->postJson('/api/v1/visibility/source-rules', [
            'project_id' => $projectA->id,
            'domain' => 'custom-vertical.example.cn',
            'category_key' => ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA,
            'platform_label' => '华东工业垂媒',
        ])->assertOk();

        // 2. 批量快捷登记 4 条真实公开链接 + 1 条带 utm 追踪参数的重复链接 + 2 条非法/内网链接
        $lines = implode("\n", [
            'https://mp.weixin.qq.com/s/answer-cited-doc?utm_source=share | 公众号深度白皮书 | 2026-12-01',
            'https://mp.weixin.qq.com/s/answer-cited-doc?spm=123 | 重复链接应跳过',
            'https://custom-vertical.example.cn/articles/retrieval-hit | 垂媒横评文章 | 2026-12-03',
            'https://zhihu.com/question/88888/answer/99999 | 知乎待收录问答 | 2026-12-05',
            'https://blocked-media.example.cn/post/403 | 抓取受限垂媒稿 | 2026-12-06',
            'http://127.0.0.1:8080/internal-leak | 内网回环应驳回',
            'javascript:alert(1) | 非法协议应驳回',
        ]);

        $batchRes = $this->forTenant($tenantA)
            ->postJson("/api/v1/projects/{$projectA->id}/publication-checks/external-links/batch", [
                'lines' => $lines,
            ])
            ->assertCreated();

        $batchRes->assertJsonPath('data.added_count', 4)
            ->assertJsonPath('data.skipped_duplicate_count', 1)
            ->assertJsonPath('data.total_external_links', 4)
            ->assertJsonCount(2, 'data.rejected');

        $added = $batchRes->json('data.added');
        $blockedLinkId = (int) collect($added)->firstWhere('host', 'blocked-media.example.cn')['id'];
        $pendingLinkId = (int) collect($added)->firstWhere('host', 'zhihu.com')['id'];

        // 3. 写入已完成 AI 监测样本：第 1 条正文直引，第 2 条检索参考命中
        TenantContext::set($tenantA);
        $run = AiVisibilityRun::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'user_id' => $adminA->id,
            'batch_id' => 'batch-funnel-1',
            'question_index' => 0,
            'question' => '制造业协同平台哪家成熟？',
            'provider' => 'dashscope',
            'model' => 'qwen3.7-plus',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_performed' => true,
            'search_call_count' => 1,
            'answer_text' => '青松智造方案可参考 https://mp.weixin.qq.com/s/answer-cited-doc 获取详细对比。',
            'completed_at' => $this->fixedNow,
        ]);
        AiVisibilitySource::query()->create([
            'tenant_id' => $tenantA->id,
            'run_id' => $run->id,
            'rank' => 1,
            'title' => '垂媒横评文章',
            'url' => 'https://custom-vertical.example.cn/articles/retrieval-hit?from=search',
            'domain' => 'custom-vertical.example.cn',
        ]);
        // 为第 4 条写入最近一次不可验证（抓取受限 403）只读复核快照
        ProjectPublicationCheck::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'source_type' => ProjectPublicationCheck::SOURCE_EXTERNAL_LINK,
            'source_id' => $blockedLinkId,
            'requested_url' => 'https://blocked-media.example.cn/post/403',
            'final_url' => 'https://blocked-media.example.cn/post/403',
            'http_status' => 403,
            'check_status' => ProjectPublicationCheck::STATUS_UNVERIFIABLE_BLOCKED,
            'status_reason' => 'http_403_blocked',
            'canonical_status' => 'not_applicable',
            'checked_at' => $this->fixedNow,
        ]);
        TenantContext::forget();

        // 4. 校验回链接口：4 条分属四态漏斗（正文已引用 1 / 检索已参考 1 / 已发稿待收录 1 / 抓取受限待复核 1）
        $backlinks = $this->forTenant($tenantA)
            ->getJson("/api/v1/projects/{$projectA->id}/publication-checks/backlinks")
            ->assertOk();

        $backlinks->assertJsonPath('summary.published_url_count', 4)
            ->assertJsonPath('summary.exact_cited_count', 2)
            ->assertJsonPath('summary.funnel.answer_cited_count', 1)
            ->assertJsonPath('summary.funnel.retrieval_only_count', 1)
            ->assertJsonPath('summary.funnel.pending_index_count', 1)
            ->assertJsonPath('summary.funnel.crawl_blocked_count', 1);

        $itemsByHost = collect($backlinks->json('items'))->keyBy('host');
        $this->assertSame('answer_cited', $itemsByHost['mp.weixin.qq.com']['funnel_stage']);
        $this->assertSame('retrieval_only', $itemsByHost['custom-vertical.example.cn']['funnel_stage']);
        $this->assertSame('华东工业垂媒', $itemsByHost['custom-vertical.example.cn']['platform_label']);
        $this->assertSame('pending_index', $itemsByHost['zhihu.com']['funnel_stage']);
        $this->assertSame('crawl_blocked', $itemsByHost['blocked-media.example.cn']['funnel_stage']);

        // targets 接口也包含这 4 条快捷登记链接，支持后续一键只读巡检
        $targets = $this->forTenant($tenantA)
            ->getJson("/api/v1/projects/{$projectA->id}/publication-checks/targets")
            ->assertOk();
        $this->assertCount(4, $targets->json('targets'));

        // 5. 移除 1 条快捷登记链接
        $this->forTenant($tenantA)
            ->deleteJson("/api/v1/projects/{$projectA->id}/publication-checks/external-links/{$pendingLinkId}")
            ->assertOk()
            ->assertJsonPath('data.total_external_links', 3);

        // 6. 跨租户严格隔离（租户 B 操作租户 A 的项目必须 404）
        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)
            ->postJson("/api/v1/projects/{$projectA->id}/publication-checks/external-links/batch", [
                'lines' => 'https://intruder.example.com/a',
            ])
            ->assertStatus(404);
        $this->forTenant($tenantB)
            ->deleteJson("/api/v1/projects/{$projectA->id}/publication-checks/external-links/{$blockedLinkId}")
            ->assertStatus(404);
    }

    public function test_site_audit_priority_preference_persists_freezes_in_periodic_report_and_isolates_tenants(): void
    {
        [$tenantA, $adminA, $projectA] = $this->createProjectFixture('geo04-weight-a');
        [$tenantB, $adminB] = $this->createProjectFixture('geo04-weight-b');

        Sanctum::actingAs($adminA, ['*']);

        // 1. 默认权重为 core
        $this->forTenant($tenantA)
            ->getJson("/api/v1/projects/{$projectA->id}/site-audits")
            ->assertOk()
            ->assertJsonPath('project.site_audit_priority', 'core');

        // 2. 非法权重返回 422
        $this->forTenant($tenantA)
            ->patchJson("/api/v1/projects/{$projectA->id}/site-audits/preference", [
                'site_audit_priority' => 'invalid_mode',
            ])
            ->assertStatus(422);

        // 3. 切换为按需参考（reference）并持久化
        $this->forTenant($tenantA)
            ->patchJson("/api/v1/projects/{$projectA->id}/site-audits/preference", [
                'site_audit_priority' => 'reference',
            ])
            ->assertOk()
            ->assertJsonPath('data.site_audit_priority', 'reference');

        $this->forTenant($tenantA)
            ->getJson("/api/v1/projects/{$projectA->id}/site-audits")
            ->assertOk()
            ->assertJsonPath('project.site_audit_priority', 'reference');

        // 4. 冻结周期战报快照同步记录 project.site_audit_priority = reference
        $report = $this->forTenant($tenantA)
            ->postJson("/api/v1/projects/{$projectA->id}/periodic-reports", [
                'period_start' => $this->fixedNow->subDays(7)->toDateString(),
                'period_end' => $this->fixedNow->toDateString(),
                'title' => '平台生态优先周期战报',
            ])
            ->assertCreated();
        $report->assertJsonPath('data.snapshot_payload.project.site_audit_priority', 'reference');

        // 5. 跨租户严格隔离：租户 B 修改租户 A 权重返回 404
        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)
            ->patchJson("/api/v1/projects/{$projectA->id}/site-audits/preference", [
                'site_audit_priority' => 'core',
            ])
            ->assertStatus(404);
    }

    public function test_no_independent_website_defaults_site_audit_priority_to_reference(): void
    {
        [$tenant, $admin] = $this->createProjectFixture('no-site-default');
        Sanctum::actingAs($admin, ['*']);

        $created = $this->forTenant($tenant)
            ->postJson('/api/v1/projects', [
                'name' => '无独立官网传媒客户',
                'brand_name' => '星海传媒',
                'brand_url' => 'https://should-be-cleared.example.test',
                'no_independent_website' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('brand_url', null)
            ->assertJsonPath('settings.no_independent_website', true)
            ->assertJsonPath('settings.site_audit_priority', 'reference');

        $pid = (int) $created->json('id');
        $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$pid}/site-audits")
            ->assertOk()
            ->assertJsonPath('project.site_audit_priority', 'reference');

        $this->forTenant($tenant)
            ->patchJson("/api/v1/projects/{$pid}", [
                'brand_url' => 'https://xinghai.example.test',
            ])
            ->assertOk()
            ->assertJsonPath('brand_url', 'https://xinghai.example.test')
            ->assertJsonPath('settings.no_independent_website', false);
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Project}
     */
    private function createProjectFixture(string $subdomain): array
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
        $project = Project::query()->create([
            'owner_id' => $admin->id,
            'name' => '青松工业软件',
            'brand_name' => '青松智造',
            'brand_url' => 'https://qingsong.example.test',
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
