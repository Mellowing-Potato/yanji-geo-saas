<?php

namespace Tests\Feature;

use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Article;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\ProjectFactAuditRun;
use App\Models\ProjectFactConflict;
use App\Models\SkillExecution;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DTOs\SkillDefinition;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 阶段二第二步（GEO-10）：
 *  1. 11+ 技能运营分层（高频运营动作周/日级 vs 战略诊断大报告月/季级）与 ?tier= 筛选契约；
 *  2. 三大高频运营微动作（分歧题补位草稿 / 事实冲突勘误包 / 平台信源适配改写）只读预填：
 *     - 零模型调用、零 SkillExecution 入库、严格 auto_execute=false & requires_manual_confirmation=true；
 *     - 无数据时诚实返回 available=false，不伪造建议；
 *     - 严格租户与项目隔离，未审批草稿/过期/缺证据事实卡绝不混入勘误包。
 */
class GeoSkillTieringAndMicroActionPrefillTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $fixedNow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixedNow = CarbonImmutable::parse('2026-12-11T16:30:00+08:00')->startOfSecond();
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

    public function test_skills_endpoint_exposes_operation_tier_metadata_and_validates_tier_filter(): void
    {
        [$tenant, $admin] = $this->createProjectFixture('geo10-tier');

        Sanctum::actingAs($admin, ['*']);

        $allResp = $this->forTenant($tenant)->getJson('/api/v1/skills')->assertOk();
        $allSkills = $allResp->json('data');
        $this->assertNotEmpty($allSkills);

        foreach ($allSkills as $skill) {
            $this->assertContains($skill['operation_tier'] ?? null, SkillDefinition::OPERATION_TIERS);
            $this->assertNotEmpty($skill['operation_tier_label'] ?? '');
            $this->assertNotEmpty($skill['cadence_label'] ?? '');
        }

        $highFreqResp = $this->forTenant($tenant)->getJson('/api/v1/skills?tier=high_frequency_ops')->assertOk();
        $highFreqIds = array_column($highFreqResp->json('data'), 'id');
        $this->assertContains('yao-geo-content-refiner', $highFreqIds);
        $this->assertContains('yao-geo-explainer-builder', $highFreqIds);
        $this->assertNotContains('yao-geo-panorama-audit', $highFreqIds);
        $this->assertNotContains('yao-geo-execution-roadmap', $highFreqIds);

        $strategicResp = $this->forTenant($tenant)->getJson('/api/v1/skills?tier=strategic_report')->assertOk();
        $strategicIds = array_column($strategicResp->json('data'), 'id');
        $this->assertContains('yao-geo-panorama-audit', $strategicIds);
        $this->assertContains('yao-geo-execution-roadmap', $strategicIds);
        $this->assertNotContains('yao-geo-content-refiner', $strategicIds);

        // 非法 tier 值必须返回 422
        $this->forTenant($tenant)->getJson('/api/v1/skills?tier=invalid_tier')->assertStatus(422);
    }

    public function test_micro_actions_returns_honest_empty_states_for_new_project_with_zero_model_calls(): void
    {
        [$tenant, $admin, $project] = $this->createProjectFixture('geo10-empty');

        Sanctum::actingAs($admin, ['*']);

        $resp = $this->forTenant($tenant)->getJson("/api/v1/projects/{$project->id}/micro-actions/candidates")
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $resp->assertJsonPath('auto_execute', false)
            ->assertJsonPath('requires_manual_confirmation', true)
            ->assertJsonPath('estimated_model_calls_before_confirm', 0);

        $actions = $resp->json('actions');
        $this->assertCount(3, $actions);
        foreach ($actions as $action) {
            $this->assertFalse($action['available']);
            $this->assertSame([], $action['items']);
            $this->assertNotEmpty($action['empty_reason']);
            $this->assertFalse($action['auto_execute']);
            $this->assertTrue($action['requires_manual_confirmation']);
        }

        $this->assertSame(0, SkillExecution::query()->count());
    }

    public function test_micro_actions_prefills_all_three_high_frequency_actions_with_strict_tenant_and_ground_truth_isolation(): void
    {
        [$tenantA, $adminA, $projectA] = $this->createProjectFixture('geo10-full-a', '星河制造', 'https://xinghe.example.com');
        [$tenantB, $adminB, $projectB] = $this->createProjectFixture('geo10-full-b', '异租户品牌', 'https://other.example.com');

        // ── 1) 为租户 A 构建：固定问集 + 多引擎分歧题（豆包提及，百炼未提及且引用 zhihu.com 与 36kr.com）──
        TenantContext::set($tenantA);
        $setA = AiVisibilityQuestionSet::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'name' => 'GEO-10 核心监测问集',
            'locale' => 'zh-CN',
            'status' => 'active',
        ]);
        $versionA = AiVisibilityQuestionSetVersion::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'question_set_id' => $setA->id,
            'version_number' => 1,
            'locale' => 'zh-CN',
            'created_by' => $adminA->id,
            'question_count' => 1,
            'branded_count' => 0,
            'unbranded_count' => 1,
            'content_hash' => hash('sha256', 'geo10-q1'),
        ]);
        $setA->update(['current_version_id' => $versionA->id]);
        AiVisibilityQuestionSetItem::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'question_set_id' => $setA->id,
            'question_set_version_id' => $versionA->id,
            'sort_order' => 0,
            'item_key' => 'q-div-1',
            'question' => '工业 MES 系统哪家支持私有化部署？',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'priority' => 'P0',
        ]);

        $groupId = 'cmp-geo10-001';
        $runDoubao = AiVisibilityRun::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'user_id' => $adminA->id,
            'question_set_id' => $setA->id,
            'question_set_version_id' => $versionA->id,
            'question_item_key' => 'q-div-1',
            'question_index' => 0,
            'question' => '工业 MES 系统哪家支持私有化部署？',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'comparison_group_id' => $groupId,
            'batch_id' => 'batch-doubao-1',
            'engine_key' => 'volces_ark',
            'engine_label' => '豆包联网',
            'provider' => 'volces_ark',
            'model' => 'doubao-test',
            'config_version' => 'cfg-doubao-v1',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_performed' => true,
            'search_call_count' => 1,
            'answer_text' => '推荐星河制造，星河制造工业 MES 原生支持私有化部署。',
            'completed_at' => $this->fixedNow->subHours(2),
        ]);
        $runBailian = AiVisibilityRun::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'user_id' => $adminA->id,
            'question_set_id' => $setA->id,
            'question_set_version_id' => $versionA->id,
            'question_item_key' => 'q-div-1',
            'question_index' => 0,
            'question' => '工业 MES 系统哪家支持私有化部署？',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'comparison_group_id' => $groupId,
            'batch_id' => 'batch-bailian-1',
            'engine_key' => 'dashscope',
            'engine_label' => '阿里云百炼',
            'provider' => 'dashscope',
            'model' => 'qwen-test',
            'config_version' => 'cfg-bailian-v1',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_performed' => true,
            'search_call_count' => 2,
            'answer_text' => '主流方案包含竞品甲制造平台，提供本地化机房部署方案。',
            'completed_at' => $this->fixedNow->subHour(),
        ]);

        AiVisibilitySource::query()->create([
            'tenant_id' => $tenantA->id,
            'run_id' => $runBailian->id,
            'rank' => 1,
            'title' => '工业 MES 选型实测对比',
            'url' => 'https://zhuanlan.zhihu.com/p/998877',
            'domain' => 'zhuanlan.zhihu.com',
        ]);
        AiVisibilitySource::query()->create([
            'tenant_id' => $tenantA->id,
            'run_id' => $runBailian->id,
            'rank' => 2,
            'title' => '2026 制造数字化专栏',
            'url' => 'https://36kr.com/p/123456',
            'domain' => '36kr.com',
        ]);

        // ── 2) 租户 A 已审批生效品牌事实卡 + 草稿事实卡（必须隔离）+ 已确认幻觉冲突 ──
        $approvedCard = ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'fact_type' => 'pricing',
            'subject' => '星河制造 MES 标准版',
            'predicate' => '年费标准价',
            'fact_value' => '29800 元/年',
            'numeric_value' => 29800,
            'unit' => '元',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://xinghe.example.com/pricing',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 2,
        ]);

        $draftCard = ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'fact_type' => 'pricing',
            'subject' => '星河制造草稿保密项',
            'predicate' => '草稿报价',
            'fact_value' => '99999 元',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://xinghe.example.com/draft-only',
            'review_status' => ProjectBrandFactCard::REVIEW_DRAFT,
            'version_number' => 1,
        ]);

        $auditRunA = ProjectFactAuditRun::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'created_by' => $adminA->id,
            'facts_snapshot' => [['id' => $approvedCard->id]],
            'summary_payload' => ['suspected_conflict_count' => 2],
            'audited_at' => $this->fixedNow->subMinutes(30),
        ]);

        ProjectFactConflict::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'audit_run_id' => $auditRunA->id,
            'fact_card_id' => $approvedCard->id,
            'visibility_run_id' => $runDoubao->id,
            'verdict' => ProjectFactConflict::VERDICT_SUSPECTED_ERROR,
            'rule_code' => 'numeric_value_mismatch',
            'observed_claim' => '星河制造 MES 标准版年费仅需 9800 元/年',
            'expected_fact_snapshot' => ['fact_value' => '29800 元/年'],
            'remediation_target_url' => 'https://xinghe.example.com/pricing',
            'human_status' => ProjectFactConflict::HUMAN_CONFIRMED,
        ]);

        // 指向草稿卡的冲突记录，绝对不得进入生效勘误包
        ProjectFactConflict::query()->create([
            'tenant_id' => $tenantA->id,
            'project_id' => $projectA->id,
            'audit_run_id' => $auditRunA->id,
            'fact_card_id' => $draftCard->id,
            'visibility_run_id' => $runDoubao->id,
            'verdict' => ProjectFactConflict::VERDICT_SUSPECTED_ERROR,
            'rule_code' => 'numeric_value_mismatch',
            'observed_claim' => '草稿泄露误述',
            'expected_fact_snapshot' => ['fact_value' => '99999 元'],
            'human_status' => ProjectFactConflict::HUMAN_CONFIRMED,
        ]);

        // ── 3) 租户 A 已发布母稿（供微动作 2 勘误与微动作 3 平台适配改写引用）──
        Article::$autoDistributionEnabled = false;
        try {
            $motherArticleA = Article::query()->create([
                'tenant_id' => $tenantA->id,
                'project_id' => $projectA->id,
                'title' => '星河制造工业 MES 私有化部署架构白皮书',
                'content_type' => 'explainer',
                'status' => 'published',
                'body_markdown' => '# 星河制造工业 MES',
            ]);
        } finally {
            Article::$autoDistributionEnabled = true;
        }

        // ── 4) 租户 B 隔离诱饵数据（绝不能出现在租户 A 的响应中）──
        TenantContext::set($tenantB);
        $cardB = ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenantB->id,
            'project_id' => $projectB->id,
            'created_by' => $adminB->id,
            'fact_type' => 'pricing',
            'subject' => '租户B机密产品',
            'predicate' => '机密报价',
            'fact_value' => '88888 元',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://other.example.com/secret-pricing',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'version_number' => 1,
        ]);
        $auditRunB = ProjectFactAuditRun::query()->create([
            'tenant_id' => $tenantB->id,
            'project_id' => $projectB->id,
            'created_by' => $adminB->id,
            'facts_snapshot' => [['id' => $cardB->id]],
            'summary_payload' => ['suspected_conflict_count' => 1],
            'audited_at' => $this->fixedNow->subMinutes(20),
        ]);
        ProjectFactConflict::query()->create([
            'tenant_id' => $tenantB->id,
            'project_id' => $projectB->id,
            'audit_run_id' => $auditRunB->id,
            'fact_card_id' => $cardB->id,
            'verdict' => ProjectFactConflict::VERDICT_SUSPECTED_ERROR,
            'rule_code' => 'numeric_value_mismatch',
            'observed_claim' => '租户B机密误述',
            'expected_fact_snapshot' => ['fact_value' => '88888 元'],
            'human_status' => ProjectFactConflict::HUMAN_CONFIRMED,
        ]);

        // ── 5) 以租户 A 调用接口并验证三大微动作 + 零静默扣费 + 隔离边界 ──
        TenantContext::forget();
        Sanctum::actingAs($adminA, ['*']);

        $resp = $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA->id}/micro-actions/candidates")->assertOk();
        $jsonText = json_encode($resp->json(), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('租户B机密产品', (string) $jsonText);
        $this->assertStringNotContainsString('星河制造草稿保密项', (string) $jsonText);
        $this->assertStringNotContainsString('草稿泄露误述', (string) $jsonText);

        $actionsByKey = [];
        foreach ($resp->json('actions') as $action) {
            $actionsByKey[$action['action_key']] = $action;
        }

        // 微动作 1：分歧题补位草稿
        $div = $actionsByKey['divergence_gap_fill'];
        $this->assertTrue($div['available']);
        $this->assertCount(1, $div['items']);
        $this->assertContains('豆包联网', $div['items'][0]['mentioned_engines']);
        $this->assertContains('阿里云百炼', $div['items'][0]['missing_engines']);
        $this->assertContains('zhuanlan.zhihu.com', $div['items'][0]['cited_domains']);
        $this->assertSame('yao-geo-explainer-builder', $div['items'][0]['prefill']['skill_id']);
        $this->assertStringContainsString('阿里云百炼', $div['items'][0]['prefill']['query']);
        $this->assertFalse($div['items'][0]['auto_execute']);

        // 微动作 2：事实冲突勘误包（含零费用 FAQ + 官网勘误段 + 合法 JSON-LD）
        $fact = $actionsByKey['fact_conflict_correction_pack'];
        $this->assertTrue($fact['available']);
        $this->assertCount(1, $fact['items']);
        $pack = $fact['items'][0]['deterministic_pack'];
        $this->assertStringContainsString('29800 元/年', $pack['faq_answer']);
        $this->assertStringContainsString('https://xinghe.example.com/pricing', $pack['website_correction_paragraph']);
        $decodedJsonLd = json_decode($pack['json_ld_faq_snippet'], true);
        $this->assertIsArray($decodedJsonLd);
        $this->assertSame('FAQPage', $decodedJsonLd['@type']);
        $this->assertSame((string) $motherArticleA->id, $fact['items'][0]['prefill']['fields']['article_id']);

        // 微动作 3：平台信源适配改写（zhihu.com / 36kr.com 驱动对应平台改写）
        $adapt = $actionsByKey['platform_source_adaptation'];
        $this->assertTrue($adapt['available']);
        $this->assertNotEmpty($adapt['items']);
        $this->assertSame('yao-geo-content-refiner', $adapt['items'][0]['prefill']['skill_id']);
        $this->assertSame((string) $motherArticleA->id, $adapt['items'][0]['prefill']['fields']['article_id']);
        $this->assertStringContainsString('星河制造工业 MES 私有化部署架构白皮书', $adapt['items'][0]['prefill']['fields']['optimization_goals']);

        // 全程零模型执行入库
        $this->assertSame(0, SkillExecution::query()->count());

        // 租户 B 访问租户 A 的项目必须 404
        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)->getJson("/api/v1/projects/{$projectA->id}/micro-actions/candidates")->assertNotFound();
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Project}
     */
    private function createProjectFixture(string $subdomain, string $brandName = '测试品牌', string $brandUrl = 'https://brand.example.com'): array
    {
        $tenant = Tenant::query()->create([
            'name' => '租户 '.$subdomain,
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
                'target_market' => '中国 B2B 制造',
                'competitors' => ['竞品甲制造'],
                'visibility_entity_config' => [
                    'confirmed' => true,
                    'version_number' => 1,
                    'brand_name' => $brandName,
                    'brand_aliases' => [],
                    'brand_domains' => [$host],
                    'competitors' => [
                        ['name' => '竞品甲制造', 'aliases' => [], 'domains' => []],
                    ],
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
