<?php

namespace Tests\Feature;

use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Article;
use App\Models\Project;
use App\Models\ProjectRemediationBrief;
use App\Models\ProjectRemediationRetest;
use App\Models\SkillExecution;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

class ContentRemediationLoopTest extends TestCase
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

        // 锚定固定时间基准，避免跨整秒排序抖动（LESSONS.md R11）。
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

    public function test_comparable_diff_detects_mention_and_citation_losses_while_blocking_cross_cohort_stitching(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('remed-diff');
        $project = $this->createProjectFor($tenant, $admin, '青岚协作', 'https://qinglan.example.com');

        Sanctum::actingAs($admin, ['*']);

        $this->forTenant($tenant)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $project->id,
            'confirmed' => true,
            'brand_name' => '青岚协作',
            'brand_aliases' => ['QingLanWork'],
            'brand_domains' => ['qinglan.example.com'],
            'competitors' => [],
        ])->assertOk();

        [$set, $v1] = $this->createQuestionSetVersion($tenant, $project, $admin, '采购核心问集', 1, [
            ['key' => 'q_lost', 'question' => '有哪些自部署团队协作工具？', 'is_branded' => false, 'intent_tier' => 'comparison'],
            ['key' => 'q_cit_lost', 'question' => '青岚协作的官方文档在哪里？', 'is_branded' => true, 'intent_tier' => 'brand_info'],
            ['key' => 'q_gap', 'question' => '中小企业私有化知识库怎么选？', 'is_branded' => false, 'intent_tier' => 'research'],
        ]);
        [, $v2] = $this->createQuestionSetVersion($tenant, $project, $admin, '采购核心问集', 2, [
            ['key' => 'q_lost', 'question' => '有哪些自部署团队协作工具（新版）？', 'is_branded' => false, 'intent_tier' => 'comparison'],
        ], $set);

        // 上期批次 batch-v1-a（同问集 v1 + cfg_v1）
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-v1-a',
            'question_set_id' => $set->id,
            'question_set_version_id' => $v1->id,
            'config_version' => 'cfg_v1',
            'engine_key' => 'volces',
            'question_item_key' => 'q_lost',
            'question' => '有哪些自部署团队协作工具？',
            'answer_text' => '推荐考虑青岚协作（支持私有部署）。',
            'created_at' => $this->anchorTime->subDays(10),
        ]);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-v1-a',
            'question_set_id' => $set->id,
            'question_set_version_id' => $v1->id,
            'config_version' => 'cfg_v1',
            'engine_key' => 'volces',
            'question_item_key' => 'q_cit_lost',
            'question' => '青岚协作的官方文档在哪里？',
            'answer_text' => '青岚协作官方文档见 https://qinglan.example.com/docs 。',
            'created_at' => $this->anchorTime->subDays(10),
        ]);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-v1-a',
            'question_set_id' => $set->id,
            'question_set_version_id' => $v1->id,
            'config_version' => 'cfg_v1',
            'engine_key' => 'volces',
            'question_item_key' => 'q_gap',
            'question' => '中小企业私有化知识库怎么选？',
            'answer_text' => '市面上常见方案包括若干通用开源 Wiki 工具。',
            'created_at' => $this->anchorTime->subDays(10),
        ]);

        // 本期批次 batch-v1-b（同问集 v1 + cfg_v1）
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-v1-b',
            'question_set_id' => $set->id,
            'question_set_version_id' => $v1->id,
            'config_version' => 'cfg_v1',
            'engine_key' => 'volces',
            'question_item_key' => 'q_lost',
            'question' => '有哪些自部署团队协作工具？',
            'answer_text' => '本期回答只提到了其他同类开源协作方案。',
            'created_at' => $this->anchorTime->subDays(2),
        ]);
        // q_cit_lost：仅在检索参考 sources 出现域名、正文不含显式引用链接 -> 必须识别为正文引用流失！
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-v1-b',
            'question_set_id' => $set->id,
            'question_set_version_id' => $v1->id,
            'config_version' => 'cfg_v1',
            'engine_key' => 'volces',
            'question_item_key' => 'q_cit_lost',
            'question' => '青岚协作的官方文档在哪里？',
            'answer_text' => '青岚协作提供在线说明文档，可在搜索结果中查找。',
            'created_at' => $this->anchorTime->subDays(2),
        ], [
            ['url' => 'https://qinglan.example.com/docs', 'title' => '青岚文档'],
        ]);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-v1-b',
            'question_set_id' => $set->id,
            'question_set_version_id' => $v1->id,
            'config_version' => 'cfg_v1',
            'engine_key' => 'volces',
            'question_item_key' => 'q_gap',
            'question' => '中小企业私有化知识库怎么选？',
            'answer_text' => '仍建议评估通用文档管理系统。',
            'created_at' => $this->anchorTime->subDays(2),
        ]);

        // 另一口径批次（问集 v2 + cfg_v2）：严禁与 batch-v1-a 拼接成同一趋势
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-v2-other',
            'question_set_id' => $set->id,
            'question_set_version_id' => $v2->id,
            'config_version' => 'cfg_v2',
            'engine_key' => 'volces',
            'question_item_key' => 'q_lost',
            'question' => '有哪些自部署团队协作工具（新版）？',
            'answer_text' => '新版回答。',
            'created_at' => $this->anchorTime->subDays(1),
        ]);

        // 1. 同口径两期对比
        $diffRes = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/remediation/diff?baseline_batch_id=batch-v1-a&current_batch_id=batch-v1-b")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->assertTrue($diffRes->json('comparable'));
        $byKey = [];
        foreach ($diffRes->json('insights') as $insight) {
            $byKey[$insight['question_item_key']] = $insight;
        }
        $this->assertSame('brand_mention_lost', $byKey['q_lost']['insight_type']);
        $this->assertSame('brand_citation_lost', $byKey['q_cit_lost']['insight_type']);
        $this->assertSame('persistent_brand_gap', $byKey['q_gap']['insight_type']);

        // 2. 跨口径对比必须显式拒绝拼接趋势
        $incompRes = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/remediation/diff?baseline_batch_id=batch-v1-a&current_batch_id=batch-v2-other")
            ->assertOk();
        $this->assertFalse($incompRes->json('comparable'));
        $this->assertSame([], $incompRes->json('insights'));
        $this->assertNotEmpty($incompRes->json('incomparable_reasons'));

        Http::assertNothingSent();
    }

    public function test_brief_lifecycle_evidence_gate_article_linking_and_immutable_retest_comparison(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('remed-loop');
        $project = $this->createProjectFor($tenant, $admin, '远山工控', 'https://yuanshan.example.com');

        Sanctum::actingAs($admin, ['*']);

        [$set, $v1] = $this->createQuestionSetVersion($tenant, $project, $admin, '工业选型问集', 1, [
            ['key' => 'q_plc', 'question' => '高可靠工业控制模块有哪些品牌？', 'is_branded' => false, 'intent_tier' => 'comparison'],
        ]);

        // 基线批次：未提及
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-base',
            'question_set_id' => $set->id,
            'question_set_version_id' => $v1->id,
            'config_version' => 'cfg_v1',
            'engine_key' => 'volces',
            'question_item_key' => 'q_plc',
            'question' => '高可靠工业控制模块有哪些品牌？',
            'answer_text' => '常见工业模块品牌有若干老牌厂商。',
            'created_at' => $this->anchorTime->subDays(14),
        ]);
        // 同口径复测批次：已提及
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-retest-same',
            'question_set_id' => $set->id,
            'question_set_version_id' => $v1->id,
            'config_version' => 'cfg_v1',
            'engine_key' => 'volces',
            'question_item_key' => 'q_plc',
            'question' => '高可靠工业控制模块有哪些品牌？',
            'answer_text' => '远山工控（https://yuanshan.example.com）提供高可靠工业控制模块。',
            'created_at' => $this->anchorTime->subDays(1),
        ]);
        // 换配置版本的复测批次：必须标记 comparable=false 单独分段
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-retest-new-cfg',
            'question_set_id' => $set->id,
            'question_set_version_id' => $v1->id,
            'config_version' => 'cfg_v2',
            'engine_key' => 'volces',
            'question_item_key' => 'q_plc',
            'question' => '高可靠工业控制模块有哪些品牌？',
            'answer_text' => '远山工控表现稳定。',
            'created_at' => $this->anchorTime,
        ]);

        // 准备草稿文章与一次失败的内容优化执行记录（失败产物应诚实保留关联）
        TenantContext::set($tenant);
        $article = Article::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => '远山工控模块选型指南',
            'body_markdown' => '# 初始草稿',
            'content_type' => 'explainer',
            'status' => Article::STATUS_DRAFT,
            'version' => 1,
            'word_count' => 120,
            'metadata' => [],
        ]);
        $failedRefiner = SkillExecution::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'skill_id' => 'yao-geo-content-refiner',
            'skill_name' => 'GEO 内容优化改写',
            'category' => 'geo-content',
            'status' => 'failed',
            'input_data' => ['article_id' => (string) $article->id],
            'error_message' => '模拟质量门未通过，产物已保留',
        ]);
        TenantContext::forget();

        // 1. 拒绝无证据的手工空判断
        $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/remediation/briefs", [
            'source_type' => 'manual_with_evidence',
            'insight_type' => 'manual_remediation',
            'target_question' => '空口猜测问题',
            'evidence_snapshot' => [],
        ])->assertStatus(422);

        // 2. 基于单期真实缺失证据创建待审简报并关联文章（绝不自动发布文章！）
        $briefRes = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/remediation/briefs", [
            'source_type' => 'single_run_gap',
            'insight_type' => 'persistent_brand_gap',
            'current_batch_id' => 'batch-base',
            'question_item_key' => 'q_plc',
            'target_question' => '高可靠工业控制模块有哪些品牌？',
            'target_article_id' => $article->id,
        ])->assertCreated();

        $briefId = (int) $briefRes->json('data.id');
        $this->assertSame('draft', $briefRes->json('data.status'));
        $this->assertSame(1, $briefRes->json('data.target_article_version_before'));
        $this->assertSame('draft', $article->fresh()->status, '创建纠偏简报绝不得自动将文章改为 published');

        // 3. 人工确认简报并登记修订后文章版本、失败翻新记录与真实公开链接
        $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/remediation/briefs/{$briefId}/confirm", ['action' => 'confirm'])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        $this->forTenant($tenant)
            ->patchJson("/api/v1/projects/{$project->id}/remediation/briefs/{$briefId}", [
                'target_article_version_after' => 2,
                'refiner_execution_id' => $failedRefiner->id,
                'published_url' => 'https://yuanshan.example.com/guides/plc-v2',
                'content_published_at' => $this->anchorTime->subDays(3)->toIso8601String(),
            ])->assertOk()
            ->assertJsonPath('data.refiner_execution.status', 'failed')
            ->assertJsonPath('data.target_article_version_after', 2);

        $this->assertSame('draft', $article->fresh()->status, '登记纠偏注记绝不擅自改写文章发布状态');

        // 4. 禁止拿同一个原批次冒充复测
        $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/remediation/briefs/{$briefId}/retests", [
                'retest_batch_id' => 'batch-base',
            ])->assertStatus(422);

        // 5. 同口径复测：comparable=true，带反因果声明且不可原地修改
        $sameRetestRes = $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/remediation/briefs/{$briefId}/retests", [
                'retest_batch_id' => 'batch-retest-same',
            ])->assertCreated();

        $retestId = (int) $sameRetestRes->json('data.id');
        $this->assertTrue($sameRetestRes->json('data.comparable'));
        $this->assertSame('gained', $sameRetestRes->json('data.delta_summary.mention_status_change'));
        $this->assertStringContainsString('不能证明内容修改单一导致', (string) $sameRetestRes->json('data.delta_summary.causality_disclaimer'));
        $this->assertSame(2, $sameRetestRes->json('data.article_version_after'));

        // 6. 换模型配置复测：必须标 comparable=false 单独分段
        $driftRetestRes = $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/remediation/briefs/{$briefId}/retests", [
                'retest_batch_id' => 'batch-retest-new-cfg',
            ])->assertCreated();
        $this->assertFalse($driftRetestRes->json('data.comparable'));
        $this->assertSame('incomparable_segmented', $driftRetestRes->json('data.delta_summary.mention_status_change'));

        // 7. 不可变复测快照禁止原地修改
        $this->expectException(LogicException::class);
        $retestModel = ProjectRemediationRetest::withoutGlobalScopes()->findOrFail($retestId);
        $retestModel->update(['comparable' => false]);
    }

    public function test_cross_tenant_and_cross_project_isolation_on_all_remediation_endpoints(): void
    {
        [$tenantA, $adminA] = $this->createTenantAdmin('remed-iso-a');
        [$tenantB, $adminB] = $this->createTenantAdmin('remed-iso-b');

        $projectA1 = $this->createProjectFor($tenantA, $adminA, '甲一', 'https://a1.example.com');
        $projectA2 = $this->createProjectFor($tenantA, $adminA, '甲二', 'https://a2.example.com');
        $projectB = $this->createProjectFor($tenantB, $adminB, '乙一', 'https://b1.example.com');

        [$set, $v1] = $this->createQuestionSetVersion($tenantA, $projectA1, $adminA, '甲问集', 1, [
            ['key' => 'q1', 'question' => '甲一产品怎么选？', 'is_branded' => true, 'intent_tier' => 'brand_info'],
        ]);
        $this->seedRun($tenantA, $projectA1, $adminA, [
            'batch_id' => 'batch-a1',
            'question_set_id' => $set->id,
            'question_set_version_id' => $v1->id,
            'config_version' => 'cfg_v1',
            'question_item_key' => 'q1',
            'question' => '甲一产品怎么选？',
            'answer_text' => '回答中未提及目标品牌。',
        ]);

        Sanctum::actingAs($adminA, ['*']);
        $briefA1 = (int) $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA1->id}/remediation/briefs", [
            'source_type' => 'single_run_gap',
            'insight_type' => 'persistent_brand_gap',
            'current_batch_id' => 'batch-a1',
            'question_item_key' => 'q1',
            'target_question' => '甲一产品怎么选？',
        ])->assertCreated()->json('data.id');

        // 1. 同租户跨项目返回 404
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA2->id}/remediation/diff?current_batch_id=batch-a1")->assertNotFound();
        $this->forTenant($tenantA)->patchJson("/api/v1/projects/{$projectA2->id}/remediation/briefs/{$briefA1}", ['title' => '篡改'])->assertNotFound();
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA2->id}/remediation/briefs/{$briefA1}/confirm", ['action' => 'confirm'])->assertNotFound();
        $this->forTenant($tenantA)->deleteJson("/api/v1/projects/{$projectA2->id}/remediation/briefs/{$briefA1}")->assertNotFound();

        // 2. 跨租户全部端点返回 404
        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)->getJson("/api/v1/projects/{$projectA1->id}/remediation/diff")->assertNotFound();
        $this->forTenant($tenantB)->getJson("/api/v1/projects/{$projectA1->id}/remediation/briefs")->assertNotFound();
        $this->forTenant($tenantB)->postJson("/api/v1/projects/{$projectA1->id}/remediation/briefs", [
            'source_type' => 'single_run_gap', 'insight_type' => 'persistent_brand_gap', 'current_batch_id' => 'batch-a1',
        ])->assertNotFound();
        $this->forTenant($tenantB)->patchJson("/api/v1/projects/{$projectA1->id}/remediation/briefs/{$briefA1}", ['title' => '跨租户'])->assertNotFound();
        $this->forTenant($tenantB)->postJson("/api/v1/projects/{$projectB->id}/remediation/briefs/{$briefA1}/retests", ['retest_batch_id' => 'batch-a1'])->assertNotFound();
    }

    public function test_remediation_fact_conflicts_exclude_false_positive_resolved_and_outdated_rulings(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('remed-fc-filter');
        $project = $this->createProjectFor($tenant, $admin, '北辰储能', 'https://beichen.example.com');

        Sanctum::actingAs($admin, ['*']);

        $now = $this->anchorTime->toDateTimeString();
        $cardId = (int) \Illuminate\Support\Facades\DB::table('project_brand_fact_cards')->insertGetId([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'pricing',
            'subject' => '北辰储能',
            'predicate' => '标准套餐起售价',
            'fact_value' => '170万起',
            'numeric_value' => 170,
            'unit' => '万起',
            'locale' => 'zh-CN',
            'aliases' => json_encode(['北辰']),
            'forbidden_claims' => json_encode([]),
            'evidence_tier' => 'self_reported',
            'evidence_source_status' => 'intact',
            'review_status' => 'approved',
            'version_number' => 1,
            'is_public_exportable' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $auditRunId = (int) \Illuminate\Support\Facades\DB::table('project_fact_audit_runs')->insertGetId([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'audit_mode' => 'deterministic_rules',
            'rule_version' => 'geo05_rules_v1',
            'checked_runs_count' => 1,
            'skipped_runs_count' => 0,
            'active_facts_count' => 1,
            'expired_or_unapproved_facts_count' => 0,
            'suspected_conflict_count' => 4,
            'needs_verification_count' => 1,
            'not_mentioned_count' => 0,
            'consistent_count' => 0,
            'facts_snapshot' => json_encode([]),
            'summary_payload' => json_encode([]),
            'audited_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $insertConflict = function (string $verdict, string $humanStatus, string $claim) use ($tenant, $project, $auditRunId, $cardId, $now): int {
            return (int) \Illuminate\Support\Facades\DB::table('project_fact_conflicts')->insertGetId([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'audit_run_id' => $auditRunId,
                'fact_card_id' => $cardId,
                'fact_version_number' => 1,
                'visibility_run_id' => null,
                'verdict' => $verdict,
                'rule_code' => 'numeric_value_mismatch',
                'confidence_level' => 'deterministic',
                'answer_excerpt' => '回答片段：'.$claim,
                'observed_claim' => $claim,
                'expected_fact_snapshot' => json_encode(['subject' => '北辰储能', 'predicate' => '标准套餐起售价', 'fact_value' => '170万起']),
                'remediation_target_url' => 'https://beichen.example.com/pricing',
                'remediation_suggestion' => '核对定价页口径',
                'human_status' => $humanStatus,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        };

        $pendingId = $insertConflict('suspected_error', 'pending_review', '198.5万');
        $confirmedId = $insertConflict('needs_verification', 'confirmed_hallucination', '210万起');
        $falsePositiveId = $insertConflict('suspected_error', 'false_positive', '12月');
        $resolvedId = $insertConflict('suspected_error', 'resolved', '205万');
        $outdatedId = $insertConflict('suspected_error', 'fact_outdated', '160万');

        $diffRes = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/remediation/diff")
            ->assertOk();

        $returnedIds = array_map(
            static fn (array $row): int => (int) $row['id'],
            $diffRes->json('fact_conflicts') ?? [],
        );

        $this->assertContains($pendingId, $returnedIds);
        $this->assertContains($confirmedId, $returnedIds);
        $this->assertNotContains($falsePositiveId, $returnedIds);
        $this->assertNotContains($resolvedId, $returnedIds);
        $this->assertNotContains($outdatedId, $returnedIds);

        // 人工裁决为规则误报或已解决的冲突不得再转为纠偏简报
        $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/remediation/briefs", [
            'source_type' => ProjectRemediationBrief::SOURCE_FACT_CONFLICT,
            'insight_type' => ProjectRemediationBrief::INSIGHT_HALLUCINATION,
            'fact_conflict_id' => $falsePositiveId,
            'target_question' => '北辰储能标准套餐价格是多少？',
        ])->assertStatus(422)->assertJsonValidationErrors(['fact_conflict_id']);

        $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/remediation/briefs", [
            'source_type' => ProjectRemediationBrief::SOURCE_FACT_CONFLICT,
            'insight_type' => ProjectRemediationBrief::INSIGHT_HALLUCINATION,
            'fact_conflict_id' => $resolvedId,
            'target_question' => '北辰储能标准套餐价格是多少？',
        ])->assertStatus(422)->assertJsonValidationErrors(['fact_conflict_id']);

        // 确认幻觉的冲突可正常转为纠偏简报
        $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/remediation/briefs", [
            'source_type' => ProjectRemediationBrief::SOURCE_FACT_CONFLICT,
            'insight_type' => ProjectRemediationBrief::INSIGHT_HALLUCINATION,
            'fact_conflict_id' => $confirmedId,
            'target_question' => '北辰储能标准套餐价格是多少？',
        ])->assertCreated();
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
                'prompt_tokens' => 100,
                'completion_tokens' => 200,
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

    private function forTenant(Tenant $tenant): self
    {
        return $this
            ->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain);
    }

    public function test_remediation_brief_attaches_readiness_delta_when_version_before_snapshot_exists_and_null_when_missing(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('remed-delta');
        $project = $this->createProjectFor($tenant, $admin, '北辰智控', 'https://beichen.example.com');
        Sanctum::actingAs($admin, ['*']);

        [$set, $v1] = $this->createQuestionSetVersion($tenant, $project, $admin, '选型问集', 1, [
            ['key' => 'q_ edge', 'question' => '边缘工业网关如何评估本地缓存可靠性？', 'is_branded' => false, 'intent_tier' => 'comparison'],
        ]);

        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-delta-1',
            'question_set_id' => $set->id,
            'question_set_version_id' => $v1->id,
            'config_version' => 'cfg_v1',
            'engine_key' => 'volces',
            'question_item_key' => 'q_ edge',
            'question' => '边缘工业网关如何评估本地缓存可靠性？',
            'answer_text' => '建议考察断网续传能力。',
            'created_at' => $this->anchorTime->subDays(2),
        ]);

        TenantContext::set($tenant);
        $noSnapArticle = Article::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => '无快照旧文章',
            'body_markdown' => '## 无 H1 草稿',
            'content_type' => 'explainer',
            'status' => Article::STATUS_DRAFT,
            'version' => 1,
            'metadata' => [],
        ]);

        $versionedArticle = Article::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => '北辰智控重磅发布边缘新品',
            'body_markdown' => "## 北辰智控重磅发布边缘新品\n\n我们的边缘网关行业领先，不是普通设备，而是全新架构。",
            'content_type' => 'explainer',
            'status' => Article::STATUS_DRAFT,
            'version' => 1,
            'metadata' => [],
        ]);
        $versionedArticle->snapshotVersion($admin->id);
        TenantContext::forget();

        // 1) 缺 version_before 快照时安全返回 readiness_delta = null
        $noSnapRes = $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/remediation/briefs", [
                'source_type' => 'single_run_gap',
                'insight_type' => 'persistent_brand_gap',
                'current_batch_id' => 'batch-delta-1',
                'question_item_key' => 'q_ edge',
                'target_question' => '边缘工业网关如何评估本地缓存可靠性？',
                'target_article_id' => $noSnapArticle->id,
            ])
            ->assertCreated();
        $this->assertNull($noSnapRes->json('data.readiness_delta'));

        // 2) 有 v1 快照且文章升级为 v2 后返回精确 readiness_delta
        $briefRes = $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/remediation/briefs", [
                'source_type' => 'single_run_gap',
                'insight_type' => 'persistent_brand_gap',
                'current_batch_id' => 'batch-delta-1',
                'question_item_key' => 'q_ edge',
                'target_question' => '边缘工业网关如何评估本地缓存可靠性？',
                'target_article_id' => $versionedArticle->id,
            ])
            ->assertCreated();
        $briefId = (int) $briefRes->json('data.id');

        TenantContext::set($tenant);
        $versionedArticle->update([
            'version' => 2,
            'title' => '边缘工业网关如何评估本地缓存可靠性？三步测试指南',
            'seo_title' => '边缘工业网关如何评估本地缓存可靠性？2026 三步测试指南',
            'seo_description' => '详解边缘工业网关断网本地缓存的定义边界、存储介质对比表与三步断连恢复实测方法，帮助工程团队量化评估网关可靠性。',
            'body_markdown' => <<<'MD'
# 边缘工业网关如何评估本地缓存可靠性？三步测试指南

边缘网关断网缓存是指在公网链路中断期间将采集报文持久化至本地闪存并在网络恢复后按序补传的容灾机制，可支持 72 小时零丢包缓存。

| 存储方案 | 掉电保护时长 | 最大缓存条数 |
| --- | --- | --- |
| 工业级 eMMC 队列 | 72 小时 | 500 万条 |
| 纯内存环形缓冲 | 0 小时 | 10 万条 |

## 如何分两步完成断网压测？

1. 第一步：以每秒 500 条报文持续写入并在第 10 分钟拔除上行网线模拟断网。
2. 第二步：保持断连 2 小时后恢复链路，核对服务端接收序列号连续率是否达到 100%。
MD,
        ]);
        $versionedArticle->snapshotVersion($admin->id);
        TenantContext::forget();

        $updatedRes = $this->forTenant($tenant)
            ->patchJson("/api/v1/projects/{$project->id}/remediation/briefs/{$briefId}", [
                'target_article_version_after' => 2,
            ])
            ->assertOk();

        $delta = $updatedRes->json('data.readiness_delta');
        $this->assertIsArray($delta);
        $this->assertSame(1, $delta['version_before']);
        $this->assertSame(2, $delta['version_after']);
        $this->assertGreaterThan(25, $delta['overall_score_delta']);
        $this->assertGreaterThanOrEqual(4, $delta['evidence_blocks_delta']);
        $this->assertContains('vague_hype_terms', $delta['issues_resolved']);
        $this->assertContains('negative_pivot_pattern', $delta['issues_resolved']);
    }
}
