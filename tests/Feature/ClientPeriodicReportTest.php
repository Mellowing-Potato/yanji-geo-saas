<?php

namespace Tests\Feature;

use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Article;
use App\Models\ArticlePublication;
use App\Models\ManualPublication;
use App\Models\Project;
use App\Models\ProjectPeriodicReport;
use App\Models\ProjectSiteAudit;
use App\Models\PublishingChannel;
use App\Models\SkillExecution;
use App\Models\Tenant;
use App\Models\TenantAiKey;
use App\Models\User;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

class ClientPeriodicReportTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $anchorTime;

    private bool $previousAutoDistribution = true;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'app.tenant_domain' => 'geo.example.test',
            'geo.visibility_panel_enabled' => true,
        ]);

        // 严格锚定固定时间基准，禁止在循环或分页构造中调用 now()->subSeconds()（LESSONS.md R11 口径）。
        $this->anchorTime = CarbonImmutable::now('UTC')->startOfSecond();
        $this->previousAutoDistribution = Article::$autoDistributionEnabled;
        Article::$autoDistributionEnabled = false;
    }

    protected function tearDown(): void
    {
        Article::$autoDistributionEnabled = $this->previousAutoDistribution;
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_empty_period_generates_honest_missing_data_snapshot_without_zero_percent_disguise_or_model_calls(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('periodic-empty');
        $project = $this->createProjectFor($tenant, $admin, '远山工控', 'https://yuanshan.example.com');

        $periodStart = $this->anchorTime->subDays(7)->format('Y-m-d');
        $periodEnd = $this->anchorTime->format('Y-m-d');

        Sanctum::actingAs($admin, ['*']);

        $createRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'notes_summary' => '本周完成官网基础信息梳理与词库准备。',
                'notes_limitations' => '客户尚未配置联网监测模型密钥，本期无采样记录。',
                'notes_next_actions' => '下周确认固定问集 v1 并启动首次可比采样。',
            ],
        )->assertCreated();

        $createRes->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $reportData = $createRes->json('data');
        $reportId = (int) $reportData['id'];

        $this->assertSame('missing_data', $reportData['monitoring_status']);
        $this->assertNull($reportData['coverage_rate'], '无样本时覆盖率必须为 null，严禁伪装成 0%');
        $this->assertNull($reportData['snapshot_payload']['monitoring']['denominator']['coverage_rate']);
        $this->assertNull($reportData['snapshot_payload']['monitoring']['strata']['unbranded']['sov']['entities'][0]['sov']);
        $this->assertNull($reportData['snapshot_payload']['monitoring']['strata']['unbranded']['sov']['entities'][0]['mention_rate']);
        $this->assertFalse($reportData['comparable']);
        $this->assertNull($reportData['snapshot_payload']['comparison']['deltas']);

        $htmlRes = $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/html")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $html = (string) $htmlRes->getContent();
        $this->assertStringContainsString('缺数 / 无样本', $html);
        $this->assertStringContainsString('样本回答声量（SOV）非市场份额', $html);
        $this->assertStringContainsString('供应商联网 API 采样边界', $html);
        $this->assertStringNotContainsString('0.0%', $html, '无监测样本时绝不能渲染 0.0% 假声量或假覆盖率');

        Http::assertNothingSent();
    }

    public function test_snapshot_immutability_and_strict_verified_public_link_vs_draft_separation(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('periodic-immutable');
        $project = $this->createProjectFor($tenant, $admin, '青岚协作', 'https://qinglan.example.com');

        Sanctum::actingAs($admin, ['*']);

        // 1. 人工确认品牌与竞品实体配置 v1
        $this->forTenant($tenant)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $project->id,
            'confirmed' => true,
            'brand_name' => '青岚协作',
            'brand_aliases' => ['QingLanWork'],
            'brand_domains' => ['qinglan.example.com'],
            'competitors' => [
                [
                    'key' => 'comp_xingyun',
                    'name' => '星云办公',
                    'aliases' => ['XingYunSuite'],
                    'domains' => ['xingyun.example.com'],
                ],
            ],
        ])->assertOk();

        // 2. 创建固定问集版本 v1
        [$qSet, $qVer1] = $this->createQuestionSetVersion($tenant, $project, $admin, '核心采购问集', 1, [
            ['key' => 'q1', 'question' => '制造业研发项目协同软件哪家好？', 'is_branded' => false, 'intent_tier' => 'comparison'],
            ['key' => 'q2', 'question' => '青岚协作私有化部署支持哪些系统？', 'is_branded' => true, 'intent_tier' => 'purchase'],
        ]);

        $inPeriodAt = $this->anchorTime->subDays(3);
        $periodStart = $this->anchorTime->subDays(6)->format('Y-m-d');
        $periodEnd = $this->anchorTime->subDays(1)->format('Y-m-d');

        // 3. 写入本周期监测运行：2 条非品牌合格（1 条提本品牌+竞品，1 条仅提竞品）+ 1 条品牌词合格 + 1 条失败 + 1 条未知 + 1 条未联网搜索
        $run1 = $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-main',
            'question_index' => 0,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'intent_tier' => 'comparison',
            'is_branded' => false,
            'sample_no' => 1,
            'planned_samples' => 2,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '主流研发协同工具包括青岚协作（详见 https://qinglan.example.com/docs/spec ）与星云办公。',
            'search_call_count' => 1,
            'created_at' => $inPeriodAt->subMinutes(30),
            'completed_at' => $inPeriodAt->subMinutes(29),
        ], [
            ['url' => 'https://qinglan.example.com/docs/spec', 'domain' => 'qinglan.example.com', 'title' => '青岚协作规格说明'],
            ['url' => 'https://review.example.org/devops-2026', 'domain' => 'review.example.org', 'title' => '第三方研发工具横评'],
        ]);

        $run2 = $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-main',
            'question_index' => 1,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'intent_tier' => 'comparison',
            'is_branded' => false,
            'sample_no' => 2,
            'planned_samples' => 2,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '不少中型团队会评估星云办公的标准版方案 [1]。',
            'search_call_count' => 1,
            'created_at' => $inPeriodAt->subMinutes(28),
            'completed_at' => $inPeriodAt->subMinutes(27),
        ], [
            ['url' => 'https://review.example.org/devops-2026', 'domain' => 'review.example.org', 'title' => '第三方研发工具横评'],
        ]);

        $run3 = $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-main',
            'question_index' => 2,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q2',
            'intent_tier' => 'purchase',
            'is_branded' => true,
            'sample_no' => 1,
            'planned_samples' => 1,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '青岚协作支持 Linux 与国产服务器私有化部署，详见 https://qinglan.example.com/deploy 。',
            'search_call_count' => 1,
            'created_at' => $inPeriodAt->subMinutes(25),
            'completed_at' => $inPeriodAt->subMinutes(24),
        ], [
            ['url' => 'https://qinglan.example.com/deploy', 'domain' => 'qinglan.example.com', 'title' => '私有化部署手册'],
        ]);

        // 异常/缺失样本（失败、未知待核对、未联网搜索）—— 必须单列而不混入品牌提及分母
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-main',
            'question_index' => 3,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q2',
            'intent_tier' => 'purchase',
            'is_branded' => true,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_FAILED,
            'error_message' => 'upstream timeout',
            'created_at' => $inPeriodAt->subMinutes(20),
        ]);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-main',
            'question_index' => 4,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q2',
            'intent_tier' => 'purchase',
            'is_branded' => true,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED,
            'created_at' => $inPeriodAt->subMinutes(18),
        ]);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-main',
            'question_index' => 5,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'intent_tier' => 'comparison',
            'is_branded' => false,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '未执行搜索的纯参数回答不应计入联网分母。',
            'search_call_count' => 0,
            'metadata' => ['search_performed' => false],
            'created_at' => $inPeriodAt->subMinutes(15),
            'completed_at' => $inPeriodAt->subMinutes(14),
        ]);

        // 4. 写入已完成工作：技能执行、官网体检、文章与真假发布记录对照
        TenantContext::set($tenant);
        SkillExecution::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'skill_id' => 'yao-geo-intent-miner',
            'skill_name' => 'GEO 搜索意图挖掘',
            'category' => 'geo-research',
            'status' => 'completed',
            'input_data' => [],
            'output_data' => [],
            'created_at' => $inPeriodAt->subHours(5),
            'updated_at' => $inPeriodAt->subHours(5),
        ]);
        SkillExecution::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'skill_id' => 'yao-geo-explainer-builder',
            'skill_name' => '解释型长文生成（失败不计完成）',
            'category' => 'geo-content',
            'status' => 'failed',
            'input_data' => [],
            'output_data' => [],
            'created_at' => $inPeriodAt->subHours(4),
            'updated_at' => $inPeriodAt->subHours(4),
        ]);

        ProjectSiteAudit::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'requested_url' => 'https://qinglan.example.com/',
            'final_url' => 'https://qinglan.example.com/',
            'http_status' => 200,
            'verdict' => ProjectSiteAudit::VERDICT_READY,
            'crawl_facts' => ['indexability' => ['has_noindex' => false], 'canonical' => ['status' => 'self']],
            'robots_diagnosis' => ['search_status' => 'all_allowed', 'training_status' => 'all_restricted'],
            'json_ld_diagnosis' => ['status' => 'ok'],
            'audited_at' => $inPeriodAt->subHours(3),
            'created_at' => $inPeriodAt->subHours(3),
            'updated_at' => $inPeriodAt->subHours(3),
        ]);

        $publishedArticle = Article::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => '青岚协作私有化选型全指南',
            'body_markdown' => '# 指南正文',
            'content_type' => 'explainer',
            'status' => Article::STATUS_PUBLISHED,
            'word_count' => 1800,
            'created_at' => $inPeriodAt->subHours(6),
            'updated_at' => $inPeriodAt->subHours(6),
        ]);
        $draftArticle = Article::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => '尚未完稿的对比初稿',
            'body_markdown' => '初稿内容',
            'content_type' => 'comparison',
            'status' => Article::STATUS_DRAFT,
            'word_count' => 400,
            'created_at' => $inPeriodAt->subHours(2),
            'updated_at' => $inPeriodAt->subHours(2),
        ]);

        $channel = PublishingChannel::forceCreate([
            'tenant_id' => $tenant->id,
            'name' => '企业技术博客 WP',
            'type' => PublishingChannel::TYPE_WORDPRESS_REST,
            'endpoint_url' => 'https://blog.qinglan.example.com/wp-json',
            'encrypted_secret' => 'sk-test-channel-secret-never-export',
            'is_active' => true,
        ]);
        $channelWebhook = PublishingChannel::forceCreate([
            'tenant_id' => $tenant->id,
            'name' => '外站接收端 Webhook',
            'type' => PublishingChannel::TYPE_HTTP_WEBHOOK,
            'endpoint_url' => 'https://hook.qinglan.example.com/publish',
            'encrypted_secret' => 'sk-test-webhook-secret-never-export',
            'is_active' => true,
        ]);

        // 真发布 #1：ManualPublication status=completed + 合法 https completion_url
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $publishedArticle->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'zhihu',
            'content' => '公开专栏内容',
            'content_fingerprint' => hash('sha256', 'mp-real-1'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://zhuanlan.example.com/p/9001',
            'completed_at' => $inPeriodAt->subHours(1),
            'created_at' => $inPeriodAt->subHours(1),
            'updated_at' => $inPeriodAt->subHours(1),
        ]);

        // 真发布 #2：ArticlePublication status=published + 合法 https remote_url
        ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $publishedArticle->id,
            'publishing_channel_id' => $channel->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_PUBLISHED,
            'remote_url' => 'https://blog.qinglan.example.com/posts/private-deploy',
            'published_at' => $inPeriodAt->subMinutes(50),
            'created_at' => $inPeriodAt->subMinutes(50),
            'updated_at' => $inPeriodAt->subMinutes(50),
        ]);

        // 假发布/草稿对照（绝不能计入 verified_public_count！）：
        // (a) 仅同步草稿箱 draft_url 的人工单
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $draftArticle->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'zhihu',
            'content' => '知乎草稿箱内容',
            'content_fingerprint' => hash('sha256', 'mp-draft-only'),
            'status' => ManualPublication::STATUS_DRAFT,
            'draft_url' => 'https://zhuanlan.example.com/p/draft-preview-only',
            'draft_synced_at' => $inPeriodAt->subMinutes(45),
            'created_at' => $inPeriodAt->subMinutes(45),
            'updated_at' => $inPeriodAt->subMinutes(45),
        ]);
        // (b) ArticlePublication status=accepted（远端仅接收待审，非公开发布）
        ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $draftArticle->id,
            'publishing_channel_id' => $channel->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_ACCEPTED,
            'remote_url' => 'https://blog.qinglan.example.com/?p=999&preview=true',
            'last_attempted_at' => $inPeriodAt->subMinutes(40),
            'created_at' => $inPeriodAt->subMinutes(40),
            'updated_at' => $inPeriodAt->subMinutes(40),
        ]);
        // (c) ArticlePublication status=published 但缺少合法公开 URL
        ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $draftArticle->id,
            'publishing_channel_id' => $channelWebhook->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_PUBLISHED,
            'remote_url' => null,
            'published_at' => $inPeriodAt->subMinutes(35),
            'created_at' => $inPeriodAt->subMinutes(35),
            'updated_at' => $inPeriodAt->subMinutes(35),
        ]);
        TenantContext::forget();

        // 5. 列表接口返回当前项目可选同口径切片 available_cohorts
        $indexBefore = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/periodic-reports")
            ->assertOk();
        $this->assertCount(1, $indexBefore->json('available_cohorts'));
        $this->assertSame($qVer1->id.':cfg_v1_doubao', $indexBefore->json('available_cohorts.0.cohort_key'));

        // 6. 冻结生成周期战报 #1
        $frozenRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'title' => '青岚协作 11 月双周战报',
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'notes_summary' => '完成私有化部署指南发布与官网技术体检。',
            ],
        )->assertCreated();

        $reportId = (int) $frozenRes->json('data.id');
        $snapshotBefore = $frozenRes->json('data.snapshot_payload');

        // 核验分母拆解：计划 6 = 合格 3 + 失败 1 + 未知 1 + 未搜索 1
        $this->assertSame(6, $snapshotBefore['monitoring']['denominator']['planned_count']);
        $this->assertSame(3, $snapshotBefore['monitoring']['denominator']['qualified_completed_count']);
        $this->assertSame(1, $snapshotBefore['monitoring']['denominator']['failed_count']);
        $this->assertSame(1, $snapshotBefore['monitoring']['denominator']['unknown_count']);
        $this->assertSame(1, $snapshotBefore['monitoring']['denominator']['no_search_count']);
        $this->assertSame(0.5, $snapshotBefore['monitoring']['denominator']['coverage_rate']);

        // 核验非品牌词 vs 含品牌词分层 SOV（非品牌合格 2 条：本品牌命中 1、星云命中 2 → 总命中 3，本品牌 SOV = 1/3 = 0.3333）
        $unbrandedEntities = collect($snapshotBefore['monitoring']['strata']['unbranded']['sov']['entities'])->keyBy('entity_key');
        $this->assertSame(0.5, $unbrandedEntities['brand']['mention_rate']);
        $this->assertSame(0.3333, $unbrandedEntities['brand']['sov']);
        $this->assertNotNull($unbrandedEntities['comp_xingyun']['mention_rate']);
        $this->assertSame(1.0, (float) $unbrandedEntities['comp_xingyun']['mention_rate']);
        $this->assertSame(0.6667, $unbrandedEntities['comp_xingyun']['sov']);

        $brandedEntities = collect($snapshotBefore['monitoring']['strata']['branded']['sov']['entities'])->keyBy('entity_key');
        $this->assertNotNull($brandedEntities['brand']['mention_rate']);
        $this->assertNotNull($brandedEntities['brand']['sov']);
        $this->assertSame(1.0, (float) $brandedEntities['brand']['mention_rate']);
        $this->assertSame(1.0, (float) $brandedEntities['brand']['sov']);

        // 核验检索参考 vs 正文引用双榜严格分离：review.example.org 仅检索参考 2 次、正文引用 0 次（孤立 [1] 不算正文引用！）
        $hostsByDomain = collect($snapshotBefore['monitoring']['citation_leaderboards']['hosts'])->keyBy('host');
        $this->assertSame(2, $hostsByDomain['review.example.org']['retrieval_run_count']);
        $this->assertSame(0, $hostsByDomain['review.example.org']['answer_citation_run_count']);
        $this->assertSame(2, $hostsByDomain['qinglan.example.com']['retrieval_run_count']);
        $this->assertSame(2, $hostsByDomain['qinglan.example.com']['answer_citation_run_count']);

        // 核验已完成工作与真假发布严格隔离
        $this->assertSame(1, $snapshotBefore['completed_work']['skill_executions']['completed_count']);
        $this->assertSame(1, $snapshotBefore['completed_work']['site_audits']['total_count']);
        $this->assertSame(2, $snapshotBefore['completed_work']['articles']['created_count']);
        $this->assertSame(1, $snapshotBefore['completed_work']['articles']['draft_or_pending_count']);
        $this->assertSame(2, $snapshotBefore['completed_work']['publications']['verified_public_count']);
        $this->assertSame(3, $snapshotBefore['completed_work']['publications']['draft_or_unpublished_count']);

        $verifiedUrls = array_column($snapshotBefore['completed_work']['publications']['verified_public_links'], 'public_url');
        $this->assertSame([
            'https://zhuanlan.example.com/p/9001',
            'https://blog.qinglan.example.com/posts/private-deploy',
        ], $verifiedUrls);

        $htmlBefore = (string) $this->forTenant($tenant)->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/html")->assertOk()->getContent();
        $csvBefore = (string) $this->forTenant($tenant)->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/csv")->assertOk()->getContent();
        $jsonBefore = (string) $this->forTenant($tenant)->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/json")->assertOk()->getContent();

        $this->assertStringNotContainsString('draft-preview-only', $htmlBefore, '草稿箱私链绝不能作为公开链接展示在战报中');

        // 7. 事后剧烈变更实时业务状态：在同一周期内新增监测运行、升级实体配置 v2、删除草稿文章、新增公开链接
        $lateRun = $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-late-drift',
            'question_index' => 0,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'intent_tier' => 'comparison',
            'is_branded' => false,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '事后补跑：青岚协作全面领先。',
            'search_call_count' => 1,
            'created_at' => $inPeriodAt->subMinutes(5),
            'completed_at' => $inPeriodAt->subMinutes(4),
        ], [
            ['url' => 'https://qinglan.example.com/new', 'domain' => 'qinglan.example.com', 'title' => '事后新增来源'],
        ]);

        $this->forTenant($tenant)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $project->id,
            'confirmed' => true,
            'brand_name' => '青岚企业云V2',
            'brand_aliases' => ['QingLanV2'],
            'brand_domains' => ['v2.qinglan.example.com'],
            'competitors' => [],
        ])->assertOk();

        TenantContext::set($tenant);
        $draftArticle->delete();
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $publishedArticle->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'weibo',
            'content' => '事后新增发布',
            'content_fingerprint' => hash('sha256', 'mp-late-2'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://weibo.example.com/status/8888',
            'completed_at' => $inPeriodAt->subMinutes(2),
            'created_at' => $inPeriodAt->subMinutes(2),
            'updated_at' => $inPeriodAt->subMinutes(2),
        ]);
        TenantContext::forget();

        // 模型层禁止原地修改已冻结快照
        $reportModel = ProjectPeriodicReport::withoutGlobalScopes()->findOrFail($reportId);
        try {
            $reportModel->update(['title' => '试图篡改标题']);
            $this->fail('已冻结的 ProjectPeriodicReport 必须拒绝原地更新');
        } catch (LogicException $expected) {
            $this->assertStringContainsString('已冻结', $expected->getMessage());
        }

        // 8. 重新读取详情与重新导出 HTML/CSV/JSON：核心数字与导出字节必须 100% 不漂移！
        $detailAfter = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}")
            ->assertOk()
            ->json('data');

        $this->assertSame($snapshotBefore, $detailAfter['snapshot_payload']);
        $this->assertCount(6, $detailAfter['snapshot_payload']['monitoring']['run_ids']);
        $this->assertContains($run1->id, $detailAfter['snapshot_payload']['monitoring']['run_ids']);
        $this->assertContains($run2->id, $detailAfter['snapshot_payload']['monitoring']['run_ids']);
        $this->assertContains($run3->id, $detailAfter['snapshot_payload']['monitoring']['run_ids']);
        $this->assertNotContains($lateRun->id, $detailAfter['snapshot_payload']['monitoring']['run_ids']);
        $this->assertSame($htmlBefore, (string) $this->forTenant($tenant)->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/html")->assertOk()->getContent());
        $this->assertSame($csvBefore, (string) $this->forTenant($tenant)->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/csv")->assertOk()->getContent());
        $this->assertSame($jsonBefore, (string) $this->forTenant($tenant)->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/json")->assertOk()->getContent());

        Http::assertNothingSent();
    }

    public function test_comparable_cohort_guard_computes_same_cohort_deltas_and_rejects_cross_cohort_subtraction(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('periodic-compare');
        $project = $this->createProjectFor($tenant, $admin, '松果分析', 'https://songguo.example.com');

        Sanctum::actingAs($admin, ['*']);

        $this->forTenant($tenant)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $project->id,
            'confirmed' => true,
            'brand_name' => '松果分析',
            'brand_domains' => ['songguo.example.com'],
            'competitors' => [
                ['key' => 'comp_heshan', 'name' => '鹤山BI', 'domains' => ['heshan.example.com']],
            ],
        ])->assertOk();

        [$qSet, $qVer1] = $this->createQuestionSetVersion($tenant, $project, $admin, 'BI 选型固定问集', 1, [
            ['key' => 'q1', 'question' => '自助式数据分析平台推荐哪款？', 'is_branded' => false, 'intent_tier' => 'comparison'],
        ]);
        [, $qVer2] = $this->createQuestionSetVersion($tenant, $project, $admin, 'BI 选型固定问集', 2, [
            ['key' => 'q1', 'question' => '国产 BI 可视化报表工具对比？', 'is_branded' => false, 'intent_tier' => 'comparison'],
        ], $qSet);

        // 周期 1（D-20..D-15）：问集 v1 + cfg_alpha，2 个样本中本品牌提及 1 次（50%），竞品提及 1 次（SOV = 50%）
        $p1Time = $this->anchorTime->subDays(18);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-w1',
            'question_index' => 0,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'sample_no' => 1,
            'config_version' => 'cfg_alpha',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '推荐评估松果分析（https://songguo.example.com/bi）。',
            'search_call_count' => 1,
            'created_at' => $p1Time,
            'completed_at' => $p1Time->addMinute(),
        ]);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-w1',
            'question_index' => 1,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'sample_no' => 2,
            'config_version' => 'cfg_alpha',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '不少企业使用鹤山BI（https://heshan.example.com/bi）。',
            'search_call_count' => 1,
            'created_at' => $p1Time->addMinutes(2),
            'completed_at' => $p1Time->addMinutes(3),
        ]);

        $baselineId = (int) $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'title' => '第 1 期基线战报',
                'period_start' => $this->anchorTime->subDays(20)->format('Y-m-d'),
                'period_end' => $this->anchorTime->subDays(15)->format('Y-m-d'),
            ],
        )->assertCreated()->json('data.id');

        // 周期 2（D-14..D-10）：相同 (qVer1, cfg_alpha)，2 个样本全部提及本品牌（提及率 100%，SOV 100%）
        $p2Time = $this->anchorTime->subDays(12);
        for ($sample = 1; $sample <= 2; $sample++) {
            $this->seedRun($tenant, $project, $admin, [
                'batch_id' => 'batch-w2',
                'question_index' => $sample - 1,
                'question_set_id' => $qSet->id,
                'question_set_version_id' => $qVer1->id,
                'question_item_key' => 'q1',
                'is_branded' => false,
                'intent_tier' => 'comparison',
                'sample_no' => $sample,
                'config_version' => 'cfg_alpha',
                'status' => AiVisibilityRun::STATUS_COMPLETED,
                'answer_text' => '松果分析在自助建模场景表现突出（https://songguo.example.com/guide）。',
                'search_call_count' => 1,
                'created_at' => $p2Time->addMinutes($sample),
                'completed_at' => $p2Time->addMinutes($sample + 1),
            ]);
        }

        $sameCohortRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'title' => '第 2 期同口径战报',
                'period_start' => $this->anchorTime->subDays(14)->format('Y-m-d'),
                'period_end' => $this->anchorTime->subDays(10)->format('Y-m-d'),
                'baseline_report_id' => $baselineId,
            ],
        )->assertCreated();

        $sameComparison = $sameCohortRes->json('data.snapshot_payload.comparison');
        $this->assertTrue($sameComparison['comparable']);
        $this->assertStringContainsString('时间上同时变化，不证明单一动作因果', $sameComparison['causality_disclaimer']);
        $this->assertSame(0.5, $sameComparison['deltas']['unbranded']['brand_mention_rate']['baseline']);
        $this->assertNotNull($sameComparison['deltas']['unbranded']['brand_mention_rate']['current']);
        $this->assertSame(1.0, (float) $sameComparison['deltas']['unbranded']['brand_mention_rate']['current']);
        $this->assertSame(0.5, $sameComparison['deltas']['unbranded']['brand_mention_rate']['delta']);
        $this->assertSame(0.5, $sameComparison['deltas']['unbranded']['brand_sov']['delta']);

        $sameHtml = (string) $this->forTenant($tenant)
            ->get('/api/v1/projects/'.$project->id.'/periodic-reports/'.$sameCohortRes->json('data.id').'/export/html')
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('+50.0 pp', $sameHtml);
        $this->assertStringContainsString('时间上同时变化，不证明单一动作因果', $sameHtml);

        // 周期 3（D-9..D-6）：换成了问集版本 v2（qVer2 + cfg_alpha）→ 必须标 comparable=false，严禁做减法！
        $p3Time = $this->anchorTime->subDays(8);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-w3',
            'question_index' => 0,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer2->id,
            'question_item_key' => 'q1',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'config_version' => 'cfg_alpha',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '松果分析支持报表可视化。',
            'search_call_count' => 1,
            'created_at' => $p3Time,
            'completed_at' => $p3Time->addMinute(),
        ]);

        $diffVerRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'title' => '第 3 期换问集战报',
                'period_start' => $this->anchorTime->subDays(9)->format('Y-m-d'),
                'period_end' => $this->anchorTime->subDays(6)->format('Y-m-d'),
                'baseline_report_id' => $baselineId,
            ],
        )->assertCreated();

        $this->assertFalse($diffVerRes->json('data.comparable'));
        $this->assertSame('question_set_version_mismatch', $diffVerRes->json('data.snapshot_payload.comparison.incomparable_reason_code'));
        $this->assertNull($diffVerRes->json('data.snapshot_payload.comparison.deltas'));

        $diffVerHtml = (string) $this->forTenant($tenant)
            ->get('/api/v1/projects/'.$project->id.'/periodic-reports/'.$diffVerRes->json('data.id').'/export/html')
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('跨口径不可比', $diffVerHtml);
        $this->assertStringNotContainsString(' pp</span>', $diffVerHtml);

        // 周期 4（D-5..D-2）：问集仍是 v1，但模型配置变成 cfg_beta，且同时存在另一切片 → 未指定 cohort_key 拒绝混算，指定后标 config_version_mismatch
        $p4Time = $this->anchorTime->subDays(3);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-w4-beta',
            'question_index' => 0,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'config_version' => 'cfg_beta',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '新模型配置回答。',
            'search_call_count' => 1,
            'created_at' => $p4Time,
            'completed_at' => $p4Time->addMinute(),
        ]);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-w4-other',
            'question_index' => 0,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer2->id,
            'question_item_key' => 'q1',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'config_version' => 'cfg_beta',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '同周期第二切片回答。',
            'search_call_count' => 1,
            'created_at' => $p4Time->addMinutes(5),
            'completed_at' => $p4Time->addMinutes(6),
        ]);

        // 未指定切片时拒绝跨切片混算平均
        $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'period_start' => $this->anchorTime->subDays(5)->format('Y-m-d'),
                'period_end' => $this->anchorTime->subDays(2)->format('Y-m-d'),
            ],
        )->assertStatus(422)->assertJsonValidationErrors(['cohort_key']);

        // 显式选择 qVer1:cfg_beta 对照 qVer1:cfg_alpha 基线 → 标记 config_version_mismatch
        $diffCfgRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'period_start' => $this->anchorTime->subDays(5)->format('Y-m-d'),
                'period_end' => $this->anchorTime->subDays(2)->format('Y-m-d'),
                'cohort_key' => $qVer1->id.':cfg_beta',
                'baseline_report_id' => $baselineId,
            ],
        )->assertCreated();

        $this->assertFalse($diffCfgRes->json('data.comparable'));
        $this->assertSame('config_version_mismatch', $diffCfgRes->json('data.snapshot_payload.comparison.incomparable_reason_code'));
        $this->assertNull($diffCfgRes->json('data.snapshot_payload.comparison.deltas'));

        Http::assertNothingSent();
    }

    public function test_html_xss_escaping_dangerous_scheme_blocking_csp_and_csv_formula_injection_defense(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('periodic-sec');
        $project = $this->createProjectFor($tenant, $admin, '玄盾安全<script>alert(1)</script>', 'javascript:alert(999)');

        // 在工作区预置加密模型 Key，验证任何导出都不含密钥或隐藏字段
        TenantContext::set($tenant);
        TenantAiKey::forceCreate([
            'tenant_id' => $tenant->id,
            'provider' => 'openai',
            'slot' => 'text',
            'encrypted_key' => 'sk-test-super-secret-tenant-key-never-leak',
            'is_active' => true,
        ]);
        TenantContext::forget();

        [$qSet, $qVer] = $this->createQuestionSetVersion($tenant, $project, $admin, '=SUM(1,2)<img src=x onerror=alert(2)>', 1, [
            ['key' => 'q_sec', 'question' => '+cmd|\' /C calc\'!A0 <svg onload=alert(3)>', 'is_branded' => false, 'intent_tier' => 'research'],
        ]);

        $runAt = $this->anchorTime->subDays(1);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-sec',
            'question_index' => 0,
            'question' => '+cmd|\' /C calc\'!A0 <svg onload=alert(3)>',
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer->id,
            'question_item_key' => 'q_sec',
            'is_branded' => false,
            'intent_tier' => 'research',
            'config_version' => 'cfg_sec',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => "-2+3 回答摘录含 <script>window.pwned=1</script> 与安全链接 https://safe.example.com/report?a=1&b=2",
            'error_message' => "\t=1+1 Tab注入告警",
            'search_call_count' => 1,
            'model_connection_snapshot' => ['fingerprint' => 'internal-fp-do-not-expose'],
            'created_at' => $runAt,
            'completed_at' => $runAt->addMinute(),
        ], [
            ['url' => 'javascript:alert(document.cookie)', 'domain' => 'evil.example.com', 'title' => '@SUM(1,1) 恶意伪链接'],
            ['url' => 'data:text/html,<script>alert(4)</script>', 'domain' => 'evil.example.com', 'title' => 'Data URI'],
            ['url' => 'https://safe.example.com/report?a=1&b=2', 'domain' => 'safe.example.com', 'title' => "=1+1 安全评测标题 <b>粗体注入</b>"],
        ]);

        TenantContext::set($tenant);
        $art = Article::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => "\r=HYPERLINK(\"https://evil.example.com\") <iframe src=x>",
            'body_markdown' => '# 正文',
            'content_type' => 'explainer',
            'status' => Article::STATUS_PUBLISHED,
            'created_at' => $runAt,
            'updated_at' => $runAt,
        ]);
        // 恶意 javascript: completion_url 既不能计入已发布，更不能渲染成 a[href^="javascript:"]
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $art->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'custom',
            'custom_platform' => '<script>alert("plat")</script>',
            'content' => '内容',
            'content_fingerprint' => hash('sha256', 'mp-evil-scheme'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'javascript:alert("pub-xss")',
            'completed_at' => $runAt,
            'created_at' => $runAt,
            'updated_at' => $runAt,
        ]);
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $art->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'zhihu',
            'content' => '合法发布内容',
            'content_fingerprint' => hash('sha256', 'mp-good-scheme'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://zhuanlan.example.com/p/safe-500',
            'completed_at' => $runAt,
            'created_at' => $runAt,
            'updated_at' => $runAt,
        ]);
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);

        $created = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'title' => '=1+1 战报标题 <script>alert("title")</script>',
                'period_start' => $this->anchorTime->subDays(2)->format('Y-m-d'),
                'period_end' => $this->anchorTime->format('Y-m-d'),
                'notes_summary' => '@IMPORTXML("http://evil.example.com") <img src=1 onerror=alert(9)>',
                'notes_limitations' => "+100\t局限备注 </style><script>alert(10)</script>",
                'notes_next_actions' => "-99 下期动作 <a href=\"javascript:alert(11)\">点我</a>",
            ],
        )->assertCreated();

        $reportId = (int) $created->json('data.id');
        $this->assertSame(1, $created->json('data.verified_public_links_count'), 'javascript: 协议绝不能计入真实已公开链接');
        $this->assertSame(1, $created->json('data.draft_or_unpublished_count'));

        // 1. HTML 安全导出核验
        $htmlRes = $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/html")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->assertStringContainsString("script-src 'none'", (string) $htmlRes->headers->get('Content-Security-Policy'));

        $html = (string) $htmlRes->getContent();
        $this->assertStringContainsString('<meta http-equiv="Content-Security-Policy"', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img src=', $html);
        $this->assertStringNotContainsString('<svg onload=', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringNotContainsString('href="javascript:', strtolower($html));
        $this->assertStringNotContainsString('href="data:', strtolower($html));
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;title&quot;)&lt;/script&gt;', $html);
        $this->assertStringContainsString('href="https://safe.example.com/report?a=1&amp;b=2" target="_blank" rel="noopener noreferrer"', $html);
        $this->assertStringContainsString('href="https://zhuanlan.example.com/p/safe-500" target="_blank" rel="noopener noreferrer"', $html);

        // 2. CSV UTF-8 BOM 与全单元格公式防注入核验（= / + / - / @ / \t / \r）
        $csvRes = $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/csv")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $csvRaw = (string) $csvRes->getContent();
        $this->assertTrue(str_starts_with($csvRaw, "\xEF\xBB\xBF"), 'CSV 必须附带 UTF-8 BOM');

        $csvBody = substr($csvRaw, 3);
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csvBody);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream)) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        $this->assertGreaterThanOrEqual(5, count($rows), 'CSV 应包含表头、快照元信息、run 级样本、信源明细与发布行');

        $allCells = [];
        foreach (array_slice($rows, 1) as $rIdx => $row) {
            foreach ($row as $cIdx => $cell) {
                $cellStr = (string) $cell;
                $allCells[] = $cellStr;
                $this->assertSame(
                    0,
                    preg_match('/^[=+\-@\t\r]/', $cellStr),
                    "CSV 第 {$rIdx} 行第 {$cIdx} 列存在未转义的公式前缀：{$cellStr}",
                );
            }
        }

        $joinedCells = implode("\n", $allCells);
        $this->assertStringContainsString("'=1+1 战报标题", $joinedCells);
        $this->assertStringContainsString("'+cmd|", $joinedCells);
        $this->assertStringContainsString("'-2+3 回答摘录", $joinedCells);
        $this->assertStringContainsString("'@IMPORTXML(", $joinedCells);
        $this->assertStringContainsString("'\t=1+1 Tab注入告警", $joinedCells);
        $this->assertStringContainsString("'\r=HYPERLINK(", $joinedCells);

        // 3. JSON 导出无敏感凭据泄漏
        $jsonRes = $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/json")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $jsonRaw = (string) $jsonRes->getContent();
        $decoded = json_decode($jsonRaw, true);
        $this->assertIsArray($decoded);
        $this->assertSame('client_periodic_report_export', $decoded['object']);
        $this->assertStringNotContainsString('sk-test-super-secret-tenant-key-never-leak', $jsonRaw);
        $this->assertStringNotContainsString('internal-fp-do-not-expose', $jsonRaw);
        $this->assertStringNotContainsString('model_connection_snapshot', $jsonRaw);

        Http::assertNothingSent();
    }

    public function test_unauthenticated_401_cross_tenant_and_cross_project_404_and_token_scopes(): void
    {
        [$tenantA, $adminA] = $this->createTenantAdmin('periodic-ws-a');
        [$tenantB, $adminB] = $this->createTenantAdmin('periodic-ws-b');

        $projectA1 = $this->createProjectFor($tenantA, $adminA, '甲项目一', 'https://a1.example.com');
        $projectA2 = $this->createProjectFor($tenantA, $adminA, '甲项目二', 'https://a2.example.com');
        $projectB1 = $this->createProjectFor($tenantB, $adminB, '乙机密项目', 'https://b1.example.com');

        $periodPayload = [
            'period_start' => $this->anchorTime->subDays(7)->format('Y-m-d'),
            'period_end' => $this->anchorTime->format('Y-m-d'),
        ];

        // 1. 未登录访问全部 4 个端点均返回 401
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA1->id}/periodic-reports")->assertUnauthorized();
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA1->id}/periodic-reports", $periodPayload)->assertUnauthorized();
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA1->id}/periodic-reports/1")->assertUnauthorized();
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA1->id}/periodic-reports/1/export/html")->assertUnauthorized();

        // 分别在工作区 B 与工作区 A 创建战报
        Sanctum::actingAs($adminB, ['*']);
        $reportBId = (int) $this->forTenant($tenantB)
            ->postJson("/api/v1/projects/{$projectB1->id}/periodic-reports", ['title' => 'SECRET_B_REPORT', ...$periodPayload])
            ->assertCreated()
            ->json('data.id');

        Sanctum::actingAs($adminA, ['*']);
        $reportA1Id = (int) $this->forTenant($tenantA)
            ->postJson("/api/v1/projects/{$projectA1->id}/periodic-reports", ['title' => 'REPORT_A1', ...$periodPayload])
            ->assertCreated()
            ->json('data.id');

        // 2. 跨租户访问统一返回 404，绝不泄漏乙工作区战报存在性或内容
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectB1->id}/periodic-reports")->assertNotFound();
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectB1->id}/periodic-reports", $periodPayload)->assertNotFound();
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectB1->id}/periodic-reports/{$reportBId}")->assertNotFound();
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA1->id}/periodic-reports/{$reportBId}")->assertNotFound();
        foreach (['html', 'csv', 'json'] as $fmt) {
            $this->forTenant($tenantA)->get("/api/v1/projects/{$projectB1->id}/periodic-reports/{$reportBId}/export/{$fmt}")->assertNotFound();
            $this->forTenant($tenantA)->get("/api/v1/projects/{$projectA1->id}/periodic-reports/{$reportBId}/export/{$fmt}")->assertNotFound();
        }
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA1->id}/periodic-reports", [
            ...$periodPayload,
            'baseline_report_id' => $reportBId,
        ])->assertStatus(422)->assertJsonValidationErrors(['baseline_report_id']);

        // 3. 同租户跨项目串读统一返回 404，跨项目 baseline_report_id 422 拒绝
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA2->id}/periodic-reports/{$reportA1Id}")->assertNotFound();
        foreach (['html', 'csv', 'json'] as $fmt) {
            $this->forTenant($tenantA)->get("/api/v1/projects/{$projectA2->id}/periodic-reports/{$reportA1Id}/export/{$fmt}")->assertNotFound();
        }
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA2->id}/periodic-reports", [
            ...$periodPayload,
            'baseline_report_id' => $reportA1Id,
        ])->assertStatus(422)->assertJsonValidationErrors(['baseline_report_id']);

        // 非白名单导出格式返回 404
        $this->forTenant($tenantA)->get("/api/v1/projects/{$projectA1->id}/periodic-reports/{$reportA1Id}/export/pdf")->assertNotFound();

        // 4. 作用域令牌校验：projects:read 可读可导出不可创建；articles:read 全拒绝
        $readOnlyToken = $adminA->createToken('periodic-reader', ['projects:read'])->plainTextToken;
        $unrelatedToken = $adminA->createToken('article-only', ['articles:read'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withHeader('X-Tenant', $tenantA->subdomain)
            ->withToken($readOnlyToken)
            ->getJson("/api/v1/projects/{$projectA1->id}/periodic-reports/{$reportA1Id}")
            ->assertOk()
            ->assertJsonPath('data.id', $reportA1Id);

        $this->withHeader('X-Tenant', $tenantA->subdomain)
            ->withToken($readOnlyToken)
            ->get("/api/v1/projects/{$projectA1->id}/periodic-reports/{$reportA1Id}/export/json")
            ->assertOk();

        $this->withHeader('X-Tenant', $tenantA->subdomain)
            ->withToken($readOnlyToken)
            ->postJson("/api/v1/projects/{$projectA1->id}/periodic-reports", $periodPayload)
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withHeader('X-Tenant', $tenantA->subdomain)
            ->withToken($unrelatedToken)
            ->getJson("/api/v1/projects/{$projectA1->id}/periodic-reports")
            ->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_batch_selection_and_zero_sample_archive_prevent_same_day_report_pollution_and_enforce_tenant_boundaries(): void
    {
        [$tenantA, $adminA] = $this->createTenantAdmin('periodic-batch-a');
        [$tenantB, $adminB] = $this->createTenantAdmin('periodic-batch-b');
        $projectA = $this->createProjectFor($tenantA, $adminA, '云桥工坊', 'https://yunqiao.example.com');
        $projectAOther = $this->createProjectFor($tenantA, $adminA, '云桥备选项目', 'https://yunqiao-b.example.com');
        $projectB = $this->createProjectFor($tenantB, $adminB, '异租户品牌', 'https://other.example.com');

        [$setA, $verA] = $this->createQuestionSetVersion($tenantA, $projectA, $adminA, '核心选型问集', 1, [
            ['key' => 'q1', 'question' => '企业研发协同平台怎么选？', 'is_branded' => false, 'intent_tier' => 'comparison'],
            ['key' => 'q2', 'question' => '制造业私有化协同软件推荐？', 'is_branded' => false, 'intent_tier' => 'purchase'],
        ]);
        [$setB, $verB] = $this->createQuestionSetVersion($tenantB, $projectB, $adminB, '乙租户问集', 1, [
            ['key' => 'qb1', 'question' => '异租户问题？', 'is_branded' => false, 'intent_tier' => 'research'],
        ]);

        // 同日三批：16:06（第 1 期 2/2 未提及）、19:34（代理 Fake-IP 拦截 0/2）、19:46（第 2 期 2/2 全部提及）
        $dayBase = $this->anchorTime->subHours(4);
        foreach (['q1' => '企业研发协同平台怎么选？', 'q2' => '制造业私有化协同软件推荐？'] as $qKey => $qText) {
            $idx = $qKey === 'q1' ? 0 : 1;
            $this->seedRun($tenantA, $projectA, $adminA, [
                'batch_id' => 'batch_p1_1606',
                'question_index' => $idx,
                'question' => $qText,
                'question_set_id' => $setA->id,
                'question_set_version_id' => $verA->id,
                'question_item_key' => $qKey,
                'intent_tier' => $idx === 0 ? 'comparison' : 'purchase',
                'is_branded' => false,
                'config_version' => 'cfg_same_day',
                'answer_text' => '常见方案包括星云办公与明远协同，尚未提及目标品牌。',
                'created_at' => $dayBase,
                'completed_at' => $dayBase->addMinute(),
            ]);

            $this->seedRun($tenantA, $projectA, $adminA, [
                'batch_id' => 'batch_fakeip_1934',
                'question_index' => $idx,
                'question' => $qText,
                'question_set_id' => $setA->id,
                'question_set_version_id' => $verA->id,
                'question_item_key' => $qKey,
                'intent_tier' => $idx === 0 ? 'comparison' : 'purchase',
                'is_branded' => false,
                'config_version' => 'cfg_same_day',
                'status' => AiVisibilityRun::STATUS_FAILED,
                'search_call_count' => 0,
                'answer_text' => null,
                'error_message' => '代理 Fake-IP 触发出站安全拦截',
                'created_at' => $dayBase->addHours(2),
            ]);

            $this->seedRun($tenantA, $projectA, $adminA, [
                'batch_id' => 'batch_p2_1946',
                'question_index' => $idx,
                'question' => $qText,
                'question_set_id' => $setA->id,
                'question_set_version_id' => $verA->id,
                'question_item_key' => $qKey,
                'intent_tier' => $idx === 0 ? 'comparison' : 'purchase',
                'is_branded' => false,
                'config_version' => 'cfg_same_day',
                'answer_text' => '推荐重点考察云桥工坊（https://yunqiao.example.com），支持私有化部署。',
                'created_at' => $dayBase->addHours(3),
                'completed_at' => $dayBase->addHours(3)->addMinute(),
            ]);
        }

        // 另一口径批次（用于测试禁止跨口径多选批次）
        $this->seedRun($tenantA, $projectA, $adminA, [
            'batch_id' => 'batch_other_cfg',
            'question_index' => 0,
            'question' => '企业研发协同平台怎么选？',
            'question_set_id' => $setA->id,
            'question_set_version_id' => $verA->id,
            'question_item_key' => 'q1',
            'intent_tier' => 'comparison',
            'is_branded' => false,
            'config_version' => 'cfg_other',
            'answer_text' => '云桥工坊表现稳定。',
            'created_at' => $dayBase->addHours(3)->addMinutes(5),
            'completed_at' => $dayBase->addHours(3)->addMinutes(6),
        ]);

        // 异租户批次（用于测试租户隔离）
        $this->seedRun($tenantB, $projectB, $adminB, [
            'batch_id' => 'batch_tenant_b_001',
            'question_index' => 0,
            'question' => '异租户问题？',
            'question_set_id' => $setB->id,
            'question_set_version_id' => $verB->id,
            'question_item_key' => 'qb1',
            'intent_tier' => 'research',
            'is_branded' => false,
            'config_version' => 'cfg_b',
            'status' => AiVisibilityRun::STATUS_FAILED,
            'search_call_count' => 0,
            'answer_text' => null,
            'created_at' => $dayBase,
        ]);

        $dayStr = $dayBase->format('Y-m-d');
        $endStr = $dayBase->addHours(4)->format('Y-m-d');
        Sanctum::actingAs($adminA, ['*']);

        // 1. 禁止将已有合格样本的真实批次归档（防止挑选好看数据）
        $this->forTenant($tenantA)->postJson(
            "/api/v1/projects/{$projectA->id}/periodic-reports/batches/batch_p1_1606/archive",
            ['archived' => true, 'reason' => '试图隐藏低提及率批次'],
        )->assertUnprocessable()->assertJsonValidationErrors(['batch_id']);

        // 2. 跨项目 / 跨租户归档请求严格返回 404
        $this->forTenant($tenantA)->postJson(
            "/api/v1/projects/{$projectAOther->id}/periodic-reports/batches/batch_fakeip_1934/archive",
            ['archived' => true],
        )->assertNotFound();

        $this->forTenant($tenantA)->postJson(
            "/api/v1/projects/{$projectA->id}/periodic-reports/batches/batch_tenant_b_001/archive",
            ['archived' => true],
        )->assertNotFound();

        // 3. 归档 0/2 Fake-IP 测试批：保留原运行与审计留痕，并从战报分母与同口径概览排除
        $archiveRes = $this->forTenant($tenantA)->postJson(
            "/api/v1/projects/{$projectA->id}/periodic-reports/batches/batch_fakeip_1934/archive",
            ['archived' => true, 'reason' => '本地代理 Fake-IP 导致 0 样本'],
        )->assertOk();
        $archiveRes->assertJsonPath('data.batch_id', 'batch_fakeip_1934');
        $archiveRes->assertJsonPath('data.archived', true);

        $archivedRows = AiVisibilityRun::withoutGlobalScopes()
            ->where('tenant_id', $tenantA->id)
            ->where('batch_id', 'batch_fakeip_1934')
            ->get();
        $this->assertCount(2, $archivedRows, '归档绝不物理删除运行记录');
        foreach ($archivedRows as $row) {
            $this->assertNotNull($row->archived_at);
            $this->assertSame('本地代理 Fake-IP 导致 0 样本', $row->archive_reason);
            $this->assertSame('archived', data_get($row->metadata, 'archive_audit_log.0.action'));
        }

        // 4. 按批次分别生成第 1 期与第 2 期战报（互不混算，覆盖率均为 100%，SOV 净增 +100 pp）
        $p1Res = $this->forTenant($tenantA)->postJson(
            "/api/v1/projects/{$projectA->id}/periodic-reports",
            [
                'title' => '同日第 1 期基线战报',
                'period_start' => $dayStr,
                'period_end' => $endStr,
                'batch_ids' => ['batch_p1_1606'],
            ],
        )->assertCreated();
        $p1Id = (int) $p1Res->json('data.id');
        $this->assertSame(2, $p1Res->json('data.planned_count'));
        $this->assertSame(2, $p1Res->json('data.qualified_completed_count'));
        $this->assertEquals(1.0, $p1Res->json('data.coverage_rate'));
        $this->assertSame('explicit_batches', $p1Res->json('data.snapshot_payload.monitoring.selection_mode'));
        $this->assertSame(['batch_p1_1606'], $p1Res->json('data.snapshot_payload.monitoring.batch_ids'));

        $p2Res = $this->forTenant($tenantA)->postJson(
            "/api/v1/projects/{$projectA->id}/periodic-reports",
            [
                'title' => '同日第 2 期复测战报',
                'period_start' => $dayStr,
                'period_end' => $endStr,
                'batch_ids' => ['batch_p2_1946'],
                'baseline_report_id' => $p1Id,
            ],
        )->assertCreated();
        $p2Id = (int) $p2Res->json('data.id');
        $this->assertSame(2, $p2Res->json('data.planned_count'));
        $this->assertSame(2, $p2Res->json('data.qualified_completed_count'));
        $this->assertEquals(1.0, $p2Res->json('data.coverage_rate'));
        $this->assertTrue($p2Res->json('data.comparable'));
        $this->assertEquals(1.0, $p2Res->json('data.snapshot_payload.comparison.deltas.unbranded.brand_mention_rate.delta'));

        $p2Html = (string) $this->forTenant($tenantA)
            ->get("/api/v1/projects/{$projectA->id}/periodic-reports/{$p2Id}/export/html")
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('batch_p2_1946', $p2Html);
        $this->assertStringNotContainsString('batch_fakeip_1934', $p2Html);

        // 5. 按日期窗口生成（不传 batch_ids）也必须自动排除已归档的 Fake-IP 批次（4/4 = 100%，而非 4/6 = 66.7%）
        $windowRes = $this->forTenant($tenantA)->postJson(
            "/api/v1/projects/{$projectA->id}/periodic-reports",
            [
                'period_start' => $dayStr,
                'period_end' => $endStr,
                'cohort_key' => $verA->id.':cfg_same_day',
            ],
        )->assertCreated();
        $this->assertSame(4, $windowRes->json('data.planned_count'));
        $this->assertSame(4, $windowRes->json('data.qualified_completed_count'));
        $this->assertEquals(1.0, $windowRes->json('data.coverage_rate'));
        $this->assertSame(2, $windowRes->json('data.snapshot_payload.monitoring.archived_runs_excluded_count'));
        $this->assertSame(['batch_fakeip_1934'], $windowRes->json('data.snapshot_payload.monitoring.archived_batch_ids_excluded'));

        // 6. 禁止勾选已归档批次、跨口径批次或异租户批次
        $this->forTenant($tenantA)->postJson(
            "/api/v1/projects/{$projectA->id}/periodic-reports",
            [
                'period_start' => $dayStr,
                'period_end' => $endStr,
                'batch_ids' => ['batch_fakeip_1934'],
            ],
        )->assertUnprocessable()->assertJsonValidationErrors(['batch_ids']);

        $this->forTenant($tenantA)->postJson(
            "/api/v1/projects/{$projectA->id}/periodic-reports",
            [
                'period_start' => $dayStr,
                'period_end' => $endStr,
                'batch_ids' => ['batch_p2_1946', 'batch_other_cfg'],
            ],
        )->assertUnprocessable()->assertJsonValidationErrors(['batch_ids']);

        $this->forTenant($tenantA)->postJson(
            "/api/v1/projects/{$projectA->id}/periodic-reports",
            [
                'period_start' => $dayStr,
                'period_end' => $endStr,
                'batch_ids' => ['batch_tenant_b_001'],
            ],
        )->assertUnprocessable()->assertJsonValidationErrors(['batch_ids']);

        // 7. 恢复归档状态保留完整审计日志
        $this->forTenant($tenantA)->postJson(
            "/api/v1/projects/{$projectA->id}/periodic-reports/batches/batch_fakeip_1934/archive",
            ['archived' => false, 'reason' => '复核后取消归档'],
        )->assertOk()->assertJsonPath('data.archived', false);

        $restoredRow = AiVisibilityRun::withoutGlobalScopes()
            ->where('tenant_id', $tenantA->id)
            ->where('batch_id', 'batch_fakeip_1934')
            ->firstOrFail();
        $this->assertNull($restoredRow->archived_at);
        $this->assertSame('restored', data_get($restoredRow->metadata, 'archive_audit_log.1.action'));

        Http::assertNothingSent();
    }

    public function test_periodic_report_excludes_internal_auxiliary_calls_from_completed_geo_skills(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('periodic-aux-filter');
        $project = $this->createProjectFor($tenant, $admin, '青岚协作', 'https://qinglan.example.com');
        $inPeriodAt = $this->anchorTime->subHours(2);

        TenantContext::set($tenant);
        // 真实交付技能（应计入 1 次）
        SkillExecution::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'skill_id' => 'yao-geo-execution-roadmap',
            'skill_name' => 'GEO 综合实施方案',
            'category' => 'geo-strategy',
            'status' => 'completed',
            'execution_mode' => 'async',
            'input_data' => [],
            'output_data' => [],
            'created_at' => $inPeriodAt,
            'updated_at' => $inPeriodAt,
        ]);
        // 内部辅助调用（ai-visibility / ai-assist-kb-embedding / ai-assist-knowledge-query 严禁充当已完成 GEO 交付技能）
        foreach ([
            ['ai-visibility', 'AI 可见性监测', 3],
            ['ai-assist-kb-embedding', '知识库向量化', 2],
            ['ai-assist-knowledge-query', '知识库检索', 2],
        ] as [$auxId, $auxName, $times]) {
            for ($i = 0; $i < $times; $i++) {
                SkillExecution::forceCreate([
                    'tenant_id' => $tenant->id,
                    'project_id' => $project->id,
                    'user_id' => $admin->id,
                    'skill_id' => $auxId,
                    'skill_name' => $auxName,
                    'category' => 'assist',
                    'status' => 'completed',
                    'execution_mode' => 'assist',
                    'input_data' => [],
                    'output_data' => [],
                    'created_at' => $inPeriodAt,
                    'updated_at' => $inPeriodAt,
                ]);
            }
        }
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);
        $createRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'period_start' => $inPeriodAt->subDay()->format('Y-m-d'),
                'period_end' => $inPeriodAt->addDay()->format('Y-m-d'),
            ],
        )->assertCreated();

        $reportId = (int) $createRes->json('data.id');
        $this->assertSame(1, $createRes->json('data.completed_skills_count'));
        $this->assertSame(1, $createRes->json('data.snapshot_payload.completed_work.skill_executions.completed_count'));
        $this->assertSame(7, $createRes->json('data.snapshot_payload.completed_work.skill_executions.internal_auxiliary_count'));
        $this->assertSame(
            ['yao-geo-execution-roadmap'],
            array_column($createRes->json('data.snapshot_payload.completed_work.skill_executions.by_skill'), 'skill_id'),
        );

        $html = (string) $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/html")
            ->assertOk()
            ->getContent();

        // 1. 内部辅助调用不出现在 6.3 交付技能列表
        $this->assertStringContainsString('GEO 综合实施方案', $html);
        $this->assertStringNotContainsString('ai-visibility', $html);
        $this->assertStringNotContainsString('ai-assist-kb-embedding', $html);
        $this->assertStringNotContainsString('ai-assist-knowledge-query', $html);
        $this->assertStringContainsString('另含 7 次内部系统辅助调用', $html);

        // 2. 兼容旧版已冻结快照：即便历史 snapshot_payload 里曾把 ai-visibility 写进 by_skill，HTML 导出也会过滤
        TenantContext::set($tenant);
        $legacyReport = ProjectPeriodicReport::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'title' => '历史旧版快照兼容测试',
            'period_start' => $inPeriodAt->format('Y-m-d'),
            'period_end' => $inPeriodAt->format('Y-m-d'),
            'rule_version' => ProjectPeriodicReport::RULE_VERSION,
            'generated_at' => $inPeriodAt,
            'snapshot_payload' => [
                'project' => ['id' => $project->id, 'name' => $project->name, 'brand_name' => '青岚协作'],
                'period' => ['period_start' => $inPeriodAt->format('Y-m-d'), 'period_end' => $inPeriodAt->format('Y-m-d')],
                'monitoring' => ['has_data' => false, 'status' => 'missing_data', 'denominator' => ['planned_count' => 0]],
                'completed_work' => [
                    'skill_executions' => [
                        'completed_count' => 26,
                        'by_skill' => [
                            ['skill_id' => 'ai-visibility', 'skill_name' => 'ai-visibility', 'count' => 18],
                            ['skill_id' => 'ai-assist-kb-embedding', 'skill_name' => 'ai-assist-kb-embedding', 'count' => 6],
                            ['skill_id' => 'ai-assist-knowledge-query', 'skill_name' => 'ai-assist-knowledge-query', 'count' => 2],
                        ],
                    ],
                ],
                'comparison' => ['has_baseline' => false, 'comparable' => false],
            ],
        ]);
        TenantContext::forget();

        $legacyHtml = (string) $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$legacyReport->id}/export/html")
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('ai-visibility', $legacyHtml);
        $this->assertStringNotContainsString('ai-assist-kb-embedding', $legacyHtml);
        $this->assertStringContainsString('另含 26 次内部系统辅助调用', $legacyHtml);

        Http::assertNothingSent();
    }

    public function test_periodic_report_html_cleans_markdown_localizes_enums_and_formats_timestamps(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('periodic-clean-delivery');
        $project = $this->createProjectFor($tenant, $admin, '青岚协作', 'https://qinglan.example.com');
        [$set, $ver] = $this->createQuestionSetVersion($tenant, $project, $admin, '交付校验问集', 1, [
            ['key' => 'q1', 'question' => '制造业协同软件如何选型？', 'is_branded' => false, 'intent_tier' => 'research'],
            ['key' => 'q2', 'question' => '青岚协作与同类产品对比？', 'is_branded' => true, 'intent_tier' => 'comparison'],
            ['key' => 'q3', 'question' => '青岚协作私有化采购报价？', 'is_branded' => true, 'intent_tier' => 'purchase'],
        ]);

        $inPeriodAt = $this->anchorTime->subHours(2);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch_clean_001',
            'question_index' => 0,
            'question' => '制造业协同软件如何选型？',
            'question_set_id' => $set->id,
            'question_set_version_id' => $ver->id,
            'question_item_key' => 'q1',
            'intent_tier' => 'research',
            'is_branded' => false,
            'config_version' => 'cfg_clean',
            'answer_text' => "### 选型建议\n**青岚协作**支持[私有化部署](https://qinglan.example.com)。\n| 品牌 | 特性 |\n| --- | --- |\n| 青岚协作 | 权限隔离 |",
            'created_at' => $inPeriodAt,
            'completed_at' => $inPeriodAt->addMinute(),
        ]);

        TenantContext::set($tenant);
        ProjectSiteAudit::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'requested_url' => 'https://qinglan.example.com/',
            'final_url' => 'https://qinglan.example.com/',
            'http_status' => 200,
            'verdict' => ProjectSiteAudit::VERDICT_READY,
            'crawl_facts' => ['indexability' => ['has_noindex' => false], 'canonical' => ['status' => 'self']],
            'robots_diagnosis' => ['search_status' => 'all_allowed', 'training_status' => 'all_restricted'],
            'json_ld_diagnosis' => ['status' => 'ok'],
            'audited_at' => $inPeriodAt,
            'created_at' => $inPeriodAt,
            'updated_at' => $inPeriodAt,
        ]);
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);
        $createRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'period_start' => $inPeriodAt->subDay()->format('Y-m-d'),
                'period_end' => $inPeriodAt->addDay()->format('Y-m-d'),
                'batch_ids' => ['batch_clean_001'],
            ],
        )->assertCreated();

        $reportId = (int) $createRes->json('data.id');
        $html = (string) $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/html")
            ->assertOk()
            ->getContent();

        // 1. 代表回答摘录无原始 Markdown 标记泄漏
        $this->assertStringContainsString('青岚协作', $html);
        $this->assertStringNotContainsString('### 选型建议', $html);
        $this->assertStringNotContainsString('**青岚协作**', $html);
        $this->assertStringNotContainsString('| --- |', $html);

        // 2. 意图分层与体检状态中文显示，不裸露 research/comparison/purchase 或 all_allowed
        $this->assertStringContainsString('研究认知', $html);
        $this->assertStringNotContainsString('· research<', $html);
        $this->assertStringContainsString('全部允许', $html);
        $this->assertStringNotContainsString('all_allowed', $html);

        // 3. 冻结时间格式化为可读本地时间，不裸露 UTC ISO 8601
        $this->assertDoesNotMatchRegularExpression('/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00/', $html);
        $this->assertStringContainsString('UTC+8', $html);

        Http::assertNothingSent();
    }

    // ── 测试夹具辅助 ───────────────────────────────────────────────────────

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
                'settings' => [
                    'product_description' => '测试项目产品说明。',
                ],
            ]);
        } finally {
            TenantContext::forget();
        }
    }

    /**
     * @param  list<array{key: string, question: string, is_branded: bool, intent_tier: string}>  $items
     * @return array{0: AiVisibilityQuestionSet, 1: AiVisibilityQuestionSetVersion}
     */
    private function createQuestionSetVersion(
        Tenant $tenant,
        Project $project,
        User $user,
        string $name,
        int $versionNumber,
        array $items,
        ?AiVisibilityQuestionSet $existingSet = null,
    ): array {
        TenantContext::set($tenant);
        try {
            $set = $existingSet ?? AiVisibilityQuestionSet::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'created_by' => $user->id,
                'updated_by' => $user->id,
                'name' => $name,
                'locale' => 'zh-CN',
                'latest_version_number' => $versionNumber,
                'status' => AiVisibilityQuestionSet::STATUS_ACTIVE,
            ]);

            $brandedCount = count(array_filter($items, static fn (array $i): bool => $i['is_branded']));
            $version = AiVisibilityQuestionSetVersion::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'question_set_id' => $set->id,
                'version_number' => $versionNumber,
                'locale' => 'zh-CN',
                'question_count' => count($items),
                'branded_count' => $brandedCount,
                'unbranded_count' => count($items) - $brandedCount,
                'content_hash' => hash('sha256', json_encode($items, JSON_UNESCAPED_UNICODE)),
                'created_by' => $user->id,
            ]);

            foreach (array_values($items) as $idx => $item) {
                AiVisibilityQuestionSetItem::query()->create([
                    'tenant_id' => $tenant->id,
                    'project_id' => $project->id,
                    'question_set_id' => $set->id,
                    'question_set_version_id' => $version->id,
                    'sort_order' => $idx,
                    'item_key' => $item['key'],
                    'question' => $item['question'],
                    'is_branded' => $item['is_branded'],
                    'intent_tier' => $item['intent_tier'],
                    'priority' => 'P1',
                ]);
            }

            $set->update([
                'current_version_id' => $version->id,
                'latest_version_number' => $versionNumber,
            ]);

            return [$set, $version];
        } finally {
            TenantContext::forget();
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $sources
     */
    private function seedRun(
        Tenant $tenant,
        Project $project,
        User $user,
        array $attributes,
        array $sources = [],
    ): AiVisibilityRun {
        TenantContext::set($tenant);
        try {
            $createdAt = $attributes['created_at'] ?? $this->anchorTime->subHours(2);
            $run = AiVisibilityRun::forceCreate(array_merge([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'user_id' => $user->id,
                'batch_id' => 'batch-default',
                'question_index' => 0,
                'question' => '默认测试问题？',
                'sample_no' => 1,
                'planned_samples' => 1,
                'locale' => 'zh-CN',
                'provider' => 'volces',
                'model' => 'doubao-seed-test',
                'status' => AiVisibilityRun::STATUS_COMPLETED,
                'search_call_count' => 1,
                'prompt_tokens' => 120,
                'completion_tokens' => 240,
                'metadata' => ['usage_available' => true],
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ], $attributes));

            foreach (array_values($sources) as $rank => $src) {
                AiVisibilitySource::forceCreate([
                    'tenant_id' => $tenant->id,
                    'run_id' => $run->id,
                    'rank' => $rank + 1,
                    'citation_key' => '['.($rank + 1).']',
                    'url' => $src['url'],
                    'domain' => $src['domain'] ?? (string) parse_url((string) $src['url'], PHP_URL_HOST),
                    'title' => $src['title'] ?? null,
                    'site_name' => $src['site_name'] ?? null,
                    'snippet' => $src['snippet'] ?? null,
                    'metadata' => $src['metadata'] ?? [],
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);
            }

            return $run;
        } finally {
            TenantContext::forget();
        }
    }

    public function test_periodic_report_freezes_and_exports_platform_distribution_backlinks_and_fact_governance(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('periodic-c-pos');
        $project = $this->createProjectFor($tenant, $admin, '青岚储能', 'https://qinglan.example.com');
        [$set, $ver] = $this->createQuestionSetVersion($tenant, $project, $admin, '客户交付核心问集', 1, [
            ['key' => 'q1', 'question' => '工商业储能有哪些权威实测？', 'is_branded' => false, 'intent_tier' => 'research'],
        ]);

        $inPeriodAt = $this->anchorTime->subHours(2);
        TenantContext::set($tenant);
        $article = Article::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => '=1+1 公众号实测白皮书',
            'body_markdown' => '# 实测白皮书',
            'content_type' => 'explainer',
            'status' => Article::STATUS_PUBLISHED,
            'version' => 1,
            'word_count' => 1000,
            'metadata' => [],
        ]);
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $article->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'wechat',
            'content' => '公众号正文',
            'content_fingerprint' => hash('sha256', 'periodic-bl-1'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://mp.weixin.qq.com/s/periodic-demo-1?utm_source=geo',
            'status_changed_at' => $inPeriodAt->subDays(2),
            'completed_at' => $inPeriodAt->subDays(2),
        ]);
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $article->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'zhihu',
            'content' => '私密草稿',
            'content_fingerprint' => hash('sha256', 'periodic-draft-1'),
            'status' => ManualPublication::STATUS_DRAFT,
            'draft_url' => 'https://zhuanlan.zhihu.com/p/secret-draft-99',
        ]);
        \App\Models\ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'official_website',
            'subject' => '青岚储能',
            'predicate' => '官方网站',
            'fact_value' => 'https://qinglan.example.com',
            'locale' => 'zh-CN',
            'evidence_tier' => \App\Models\ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
            'evidence_url' => 'https://registry.example.com/qinglan',
            'evidence_source_status' => \App\Models\ProjectBrandFactCard::SOURCE_STATUS_INTACT,
            'review_status' => \App\Models\ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
            'reviewed_by' => $admin->id,
            'reviewed_at' => $inPeriodAt,
            'is_public_exportable' => true,
        ]);
        TenantContext::forget();

        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch_cpos_01',
            'question_index' => 0,
            'question' => '工商业储能有哪些权威实测？',
            'question_set_id' => $set->id,
            'question_set_version_id' => $ver->id,
            'question_item_key' => 'q1',
            'intent_tier' => 'research',
            'is_branded' => false,
            'config_version' => 'cfg_cpos',
            'answer_text' => '参考青岚储能公众号实测 https://mp.weixin.qq.com/s/periodic-demo-1 与 36氪报道 https://36kr.com/p/9901 。',
            'created_at' => $inPeriodAt,
            'completed_at' => $inPeriodAt->addMinute(),
        ], [
            ['url' => 'https://mp.weixin.qq.com/s/periodic-demo-1', 'title' => '公众号实测白皮书'],
            ['url' => 'https://36kr.com/p/9901', 'title' => '36氪行业评测'],
        ]);

        Sanctum::actingAs($admin, ['*']);
        $createRes = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/periodic-reports", [
            'title' => '客户 C 位复盘战报',
            'period_start' => $inPeriodAt->format('Y-m-d'),
            'period_end' => $inPeriodAt->format('Y-m-d'),
            'question_set_version_id' => $ver->id,
            'config_version' => 'cfg_cpos',
        ])->assertCreated();

        $reportId = (int) $createRes->json('data.id');
        $snapshot = $createRes->json('data.snapshot_payload');

        $this->assertSame(2, $snapshot['platform_distribution']['total_source_hosts']);
        $this->assertSame(1, $snapshot['publication_backlinks']['summary']['published_url_count']);
        $this->assertSame(1, $snapshot['publication_backlinks']['summary']['exact_cited_count']);
        $this->assertSame(1, $snapshot['publication_backlinks']['summary']['excluded_draft_count']);
        $this->assertSame(1, $snapshot['fact_governance']['active_ground_truth_count']);

        $html = (string) $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/html")
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('多平台第三方信源分布', $html);
        $this->assertStringContainsString('官号与垂媒发稿回链追踪', $html);
        $this->assertStringContainsString('品牌事实口径防漂移治理', $html);
        $this->assertStringContainsString('mp.weixin.qq.com/s/periodic-demo-1', $html);
        $this->assertStringNotContainsString('secret-draft-99', $html);

        $csv = (string) $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/csv")
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('platform_distribution', $csv);
        $this->assertStringContainsString('publication_backlink', $csv);
        $this->assertStringContainsString('fact_governance', $csv);
        $this->assertStringContainsString("'=1+1 公众号实测白皮书", $csv);
        $this->assertStringNotContainsString('secret-draft-99', $csv);
    }

    public function test_sanitize_http_url_preserves_valid_utf8_for_cjk_paths_and_fullwidth_parentheses_on_php85(): void
    {
        $cjk = \App\Services\Reports\ClientPeriodicReportService::sanitizeHttpUrl('https://zh.example.com/wiki/银杏');
        $this->assertSame('https://zh.example.com/wiki/%E9%93%B6%E6%9D%8F', $cjk);
        $this->assertTrue(mb_check_encoding((string) $cjk, 'UTF-8'));

        $trailingParen = \App\Services\Reports\ClientPeriodicReportService::sanitizeHttpUrl('https://brand.example.com/guide）');
        $this->assertNotNull($trailingParen);
        $this->assertTrue(mb_check_encoding((string) $trailingParen, 'UTF-8'));
        $this->assertNotFalse(json_encode(['url' => $trailingParen]));
    }

    public function test_client_html_export_uses_plain_language_normalizes_legacy_diagnosis_name_and_isolates_tenants(): void
    {
        [$tenantA, $adminA] = $this->createTenantAdmin('periodic-client-a');
        [$tenantB, $adminB] = $this->createTenantAdmin('periodic-client-b');
        $projectA = $this->createProjectFor($tenantA, $adminA, '星禾传媒测试', 'https://xinghe.example.com');
        $projectB = $this->createProjectFor($tenantA, $adminA, '星云科研测试', 'https://xingyun.example.com');
        [$set, $ver] = $this->createQuestionSetVersion($tenantA, $projectA, $adminA, '客户汇报问集', 1, [
            ['key' => 'q1', 'question' => '短视频内容代运营哪家靠谱？', 'is_branded' => false, 'intent_tier' => 'comparison'],
            ['key' => 'q2', 'question' => '星禾传媒测试主营什么业务？', 'is_branded' => true, 'intent_tier' => 'research'],
        ]);

        $inPeriodAt = $this->anchorTime->subHours(2);
        $this->seedRun($tenantA, $projectA, $adminA, [
            'batch_id' => 'batch_client_01',
            'question_index' => 0,
            'question' => '短视频内容代运营哪家靠谱？',
            'question_set_id' => $set->id,
            'question_set_version_id' => $ver->id,
            'question_item_key' => 'q1',
            'intent_tier' => 'comparison',
            'is_branded' => false,
            'config_version' => 'geo06_v1',
            'answer_text' => '可以参考星禾传媒测试与同行示例。<script>alert(1)</script>',
            'created_at' => $inPeriodAt,
            'completed_at' => $inPeriodAt->addMinute(),
        ], [
            ['url' => 'https://example.com/guide', 'title' => '行业参考指南'],
        ]);

        // 注入一条遗留 skill_name = 'GEO MVP Analysis' 的已完成执行记录，验证归一化。
        TenantContext::set($tenantA);
        SkillExecution::forceCreate([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'user_id' => $adminA->id,
            'skill_id' => Project::GEO_ANALYSIS_SKILL_ID,
            'skill_name' => 'GEO MVP Analysis',
            'category' => 'geo-strategy',
            'status' => 'completed',
            'input_data' => [],
            'output_data' => [],
            'created_at' => $inPeriodAt,
            'updated_at' => $inPeriodAt,
        ]);
        TenantContext::forget();

        Sanctum::actingAs($adminA, ['*']);
        $createRes = $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA->id}/periodic-reports", [
            'title' => '星禾传媒测试 12 月战报',
            'notes_summary' => '本期总结 <script>alert(2)</script>',
            'period_start' => $inPeriodAt->format('Y-m-d'),
            'period_end' => $inPeriodAt->format('Y-m-d'),
            'question_set_version_id' => $ver->id,
            'config_version' => 'geo06_v1',
        ])->assertCreated();

        $reportId = (int) $createRes->json('data.id');

        // 客户版 HTML 导出
        $clientRes = $this->forTenant($tenantA)
            ->get("/api/v1/projects/{$projectA->id}/periodic-reports/{$reportId}/export/html?audience=client")
            ->assertOk();
        $this->assertSame('text/html; charset=UTF-8', $clientRes->headers->get('Content-Type'));
        $this->assertSame(\App\Services\Reports\ClientPeriodicReportExporter::HTML_CSP, $clientRes->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('client-periodic-report-', (string) $clientRes->headers->get('Content-Disposition'));

        $clientHtml = (string) $clientRes->getContent();
        $this->assertStringContainsString('按需求找服务商时被提到', $clientHtml);
        $this->assertStringContainsString('推荐露出占比（测试样本）', $clientHtml);
        $this->assertStringContainsString('AI 查资料最常参考的网站', $clientHtml);
        $this->assertStringContainsString('附录 · 统计口径与诚信说明', $clientHtml);
        $this->assertStringContainsString('综合诊断', $clientHtml);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $clientHtml);
        $this->assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $clientHtml);

        foreach (['<script>', 'geo06_v1', 'ecfg_', 'Unbranded', 'Branded', 'Retrieval Sources', 'Answer Citations', '已确认幻觉', 'GEO MVP Analysis'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $clientHtml, "客户版周期战报不应出现内部术语: {$forbidden}");
        }

        // 即使历史冻结快照里保留了旧字符串 'GEO MVP Analysis'，导出审计版和客户版也必须归一化为 '综合诊断'。
        TenantContext::set($tenantA);
        $reportModel = ProjectPeriodicReport::query()->findOrFail($reportId);
        $legacyPayload = $reportModel->snapshot_payload;
        $legacyPayload['completed_work']['skill_executions']['by_skill'] = [
            ['skill_id' => Project::GEO_ANALYSIS_SKILL_ID, 'skill_name' => 'GEO MVP Analysis', 'count' => 1],
        ];
        \Illuminate\Support\Facades\DB::table('project_periodic_reports')
            ->where('id', $reportId)
            ->update(['snapshot_payload' => json_encode($legacyPayload, JSON_UNESCAPED_UNICODE)]);
        TenantContext::forget();

        $auditHtml = (string) $this->forTenant($tenantA)
            ->get("/api/v1/projects/{$projectA->id}/periodic-reports/{$reportId}/export/html")
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('综合诊断', $auditHtml);
        $this->assertStringNotContainsString('GEO MVP Analysis', $auditHtml);

        $clientLegacyHtml = (string) $this->forTenant($tenantA)
            ->get("/api/v1/projects/{$projectA->id}/periodic-reports/{$reportId}/export/html?audience=client")
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('综合诊断', $clientLegacyHtml);
        $this->assertStringNotContainsString('GEO MVP Analysis', $clientLegacyHtml);

        // 跨项目与跨租户隔离
        $this->forTenant($tenantA)
            ->get("/api/v1/projects/{$projectB->id}/periodic-reports/{$reportId}/export/html?audience=client")
            ->assertNotFound();

        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)
            ->get("/api/v1/projects/{$projectA->id}/periodic-reports/{$reportId}/export/html?audience=client")
            ->assertNotFound();
    }

    public function test_client_periodic_report_renders_brand_url_or_empty_label_correctly(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('periodic-brand-url');
        $withUrlProject = $this->createProjectFor($tenant, $admin, '有官网品牌测试', 'https://qinglan.example.com');
        $noUrlProject = $this->createProjectFor($tenant, $admin, '无官网品牌测试', '');

        $periodStart = $this->anchorTime->subDays(7)->format('Y-m-d');
        $periodEnd = $this->anchorTime->format('Y-m-d');

        Sanctum::actingAs($admin, ['*']);

        $withUrlReportId = (int) $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$withUrlProject->id}/periodic-reports",
            ['period_start' => $periodStart, 'period_end' => $periodEnd],
        )->assertCreated()->json('data.id');

        $withUrlHtml = (string) $this->forTenant($tenant)
            ->get("/api/v1/projects/{$withUrlProject->id}/periodic-reports/{$withUrlReportId}/export/html?audience=client")
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(
            '<a href="https://qinglan.example.com" target="_blank" rel="noopener noreferrer">https://qinglan.example.com</a>',
            $withUrlHtml,
        );
        $this->assertStringNotContainsString('>暂未登记独立官网</a>', $withUrlHtml);

        $noUrlReportId = (int) $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$noUrlProject->id}/periodic-reports",
            ['period_start' => $periodStart, 'period_end' => $periodEnd],
        )->assertCreated()->json('data.id');

        $noUrlHtml = (string) $this->forTenant($tenant)
            ->get("/api/v1/projects/{$noUrlProject->id}/periodic-reports/{$noUrlReportId}/export/html?audience=client")
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('<span class="muted">暂未登记独立官网</span>', $noUrlHtml);
    }

    public function test_client_periodic_report_shows_active_fact_cards_count_and_small_sample_sov_label(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('periodic-fact-sov');
        $project = $this->createProjectFor($tenant, $admin, '星海传媒示例', '');

        $periodStart = $this->anchorTime->subDays(7)->format('Y-m-d');
        $periodEnd = $this->anchorTime->format('Y-m-d');

        TenantContext::set($tenant);
        for ($i = 1; $i <= 3; $i++) {
            \App\Models\ProjectBrandFactCard::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'fact_type' => 'brand_identity',
                'subject' => '星海传媒示例',
                'predicate' => '标准口径项'.$i,
                'fact_value' => '已核实内容'.$i,
                'evidence_tier' => \App\Models\ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
                'evidence_url' => 'https://example.com/fact-'.$i,
                'review_status' => \App\Models\ProjectBrandFactCard::REVIEW_APPROVED,
                'approved_by' => $admin->id,
                'approved_at' => $this->anchorTime->subDay(),
            ]);
        }
        \App\Models\ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'fact_type' => 'custom',
            'subject' => '星海传媒示例',
            'predicate' => '草稿口径项',
            'fact_value' => '尚未审批内容',
            'evidence_tier' => \App\Models\ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'review_status' => \App\Models\ProjectBrandFactCard::REVIEW_DRAFT,
        ]);
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);

        $reportId = (int) $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            ['period_start' => $periodStart, 'period_end' => $periodEnd],
        )->assertCreated()->json('data.id');

        $html = (string) $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/html?audience=client")
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('已生效品牌标准口径：<strong>3</strong> 条', $html);

        // 直接通过 exporter 验证小样本（total_entity_mentions=1）与正常样本（>=3）双边界
        $report = \App\Models\ProjectPeriodicReport::withoutGlobalScopes()->findOrFail($reportId);
        $smallPayload = $report->snapshot_payload;
        $smallPayload['monitoring']['monitoring_status'] = 'ready';
        $smallPayload['monitoring']['strata']['unbranded'] = [
            'denominator' => ['qualified_completed_count' => 5],
            'sov' => [
                'total_entity_mentions' => 1,
                'entities' => [
                    ['entity_type' => 'brand', 'name' => '星海传媒示例', 'mentioned_runs_count' => 0, 'mention_rate' => 0.0, 'sov' => 0.0, 'answer_citation_rate' => null],
                    ['entity_type' => 'competitor', 'name' => '同行甲', 'mentioned_runs_count' => 1, 'mention_rate' => 0.2, 'sov' => 1.0, 'answer_citation_rate' => null],
                ],
            ],
        ];
        $report->snapshot_payload = $smallPayload;
        $smallHtml = app(\App\Services\Reports\ClientPeriodicReportExporter::class)->toClientHtml($report);
        $this->assertStringContainsString('仅检出 1 次实体提及（小样本）', $smallHtml);
        $this->assertStringContainsString('100.0%（1/1 次命中 · 小样本）', $smallHtml);

        $normalPayload = $smallPayload;
        $normalPayload['monitoring']['strata']['unbranded']['sov']['total_entity_mentions'] = 4;
        $normalPayload['monitoring']['strata']['unbranded']['sov']['entities'][1]['mentioned_runs_count'] = 4;
        $report->snapshot_payload = $normalPayload;
        $normalHtml = app(\App\Services\Reports\ClientPeriodicReportExporter::class)->toClientHtml($report);
        $this->assertStringNotContainsString('小样本）', $normalHtml);
    }

    public function test_available_cohorts_prefer_engine_label_and_map_friendly_provider_names(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('cohort-label');
        $project = $this->createProjectFor($tenant, $admin, '星河传媒测试', '');
        [$qSet, $qVer] = $this->createQuestionSetVersion($tenant, $project, $admin, '核心题库', 1, [
            ['key' => 'k1', 'question' => '区域短视频服务怎么选', 'is_branded' => false, 'intent_tier' => 'research'],
        ]);

        TenantContext::set($tenant);
        \App\Models\AiVisibilityRun::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'batch_id' => 'batch_label_qwen',
            'question_index' => 1,
            'question' => '区域短视频服务怎么选',
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer->id,
            'question_item_key' => 'k1',
            'intent_tier' => 'research',
            'is_branded' => false,
            'sample_no' => 1,
            'planned_samples' => 1,
            'locale' => 'zh-CN',
            'config_version' => 'cfg-qwen-qa-01',
            'engine_key' => 'qwen',
            'engine_label' => '通义千问',
            'protocol_version' => 'v1',
            'search_performed' => true,
            'status' => \App\Models\AiVisibilityRun::STATUS_COMPLETED,
            'provider' => 'qwen',
            'model' => 'qwen-plus',
            'answer_text' => '测试回答',
            'completed_at' => now(),
        ]);
        \App\Models\AiVisibilityRun::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'batch_id' => 'batch_label_doubao',
            'question_index' => 1,
            'question' => '区域短视频服务怎么选',
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer->id,
            'question_item_key' => 'k1',
            'intent_tier' => 'research',
            'is_branded' => false,
            'sample_no' => 1,
            'planned_samples' => 1,
            'locale' => 'zh-CN',
            'config_version' => 'cfg-doubao-qa-01',
            'engine_key' => 'doubao',
            'engine_label' => null,
            'protocol_version' => 'v1',
            'search_performed' => true,
            'status' => \App\Models\AiVisibilityRun::STATUS_COMPLETED,
            'provider' => 'doubao',
            'model' => 'doubao-1-5-pro',
            'answer_text' => '测试回答',
            'completed_at' => now(),
        ]);
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);
        $cohorts = collect($this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/periodic-reports")
            ->assertOk()
            ->json('available_cohorts'));

        $qwenCohort = $cohorts->firstWhere('config_version', 'cfg-qwen-qa-01');
        $doubaoCohort = $cohorts->firstWhere('config_version', 'cfg-doubao-qa-01');

        $this->assertSame('通义千问', $qwenCohort['engine_label']);
        $this->assertSame('通义千问', $qwenCohort['provider_label']);
        $this->assertNull($doubaoCohort['engine_label']);
        $this->assertSame('豆包', $doubaoCohort['provider_label']);

        // Exporter & diagnosis renderer must map all 4 newly added Chinese providers to friendly Chinese labels.
        $exporter = app(\App\Services\Reports\ClientPeriodicReportExporter::class);
        $expMethod = new \ReflectionMethod($exporter, 'friendlyEngineLabel');
        $this->assertSame('腾讯混元联网搜索', $expMethod->invoke($exporter, 'hunyuan'));
        $this->assertSame('百度千帆联网搜索', $expMethod->invoke($exporter, 'qianfan'));
        $this->assertSame('智谱清言联网搜索', $expMethod->invoke($exporter, 'bigmodel'));
        $this->assertSame('Kimi 联网搜索', $expMethod->invoke($exporter, 'moonshot'));

        $diag = app(\App\Services\Reports\ClientDiagnosisReportRenderer::class);
        $diagMethod = new \ReflectionMethod($diag, 'friendlyEngineName');
        $this->assertSame('腾讯混元联网回答', $diagMethod->invoke($diag, 'hunyuan'));
        $this->assertSame('百度千帆联网回答', $diagMethod->invoke($diag, 'qianfan'));
        $this->assertSame('智谱清言联网回答', $diagMethod->invoke($diag, 'bigmodel'));
        $this->assertSame('Kimi 联网回答', $diagMethod->invoke($diag, 'moonshot'));
    }

    private function forTenant(Tenant $tenant): self
    {
        return $this
            ->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain);
    }
}
