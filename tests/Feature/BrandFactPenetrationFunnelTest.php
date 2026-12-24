<?php

namespace Tests\Feature;

use App\Models\AiVisibilityRun;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\ProjectFactAuditRun;
use App\Models\ProjectFactConflict;
use App\Models\ProjectPublicationCheck;
use App\Models\ProjectSiteAudit;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Geo\FactCards\BrandFactPageConsistencyService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

class BrandFactPenetrationFunnelTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $anchorTime;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['app.tenant_domain' => 'geo.example.test']);
        $this->anchorTime = CarbonImmutable::now('UTC')->startOfSecond();
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_penetration_funnel_aggregates_four_stages_deduplicates_sources_and_excludes_unverifiable(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('funnel-alpha');
        $project = $this->createProjectFor($tenant, $admin, '星澜科技', 'https://xinglan.example.com');
        $otherProject = $this->createProjectFor($tenant, $admin, '远山工控', 'https://yuanshan.example.com');

        // 生效事实卡 1：官网与外链均有覆盖 + AI 一致 -> penetrated_to_ai
        $cardPenetrated = $this->createActiveCard($tenant, $project, $admin, [
            'fact_type' => 'official_website',
            'subject' => '星澜科技',
            'predicate' => '官方网站',
            'fact_value' => 'https://xinglan.example.com',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY,
        ]);

        // 生效事实卡 2：官网已写出 + AI 沉默未提及 -> public_covered_ai_silent
        $cardSilent = $this->createActiveCard($tenant, $project, $admin, [
            'fact_type' => 'qualification',
            'subject' => '星澜科技',
            'predicate' => 'ISO 认证',
            'fact_value' => 'ISO 27001',
        ]);

        // 生效事实卡 3：公网均未写出 + AI 未提及 -> missing_on_public_surfaces
        $cardMissing = $this->createActiveCard($tenant, $project, $admin, [
            'fact_type' => 'metric_claim',
            'subject' => '星澜科技',
            'predicate' => '响应时长',
            'fact_value' => '50 ms',
            'numeric_value' => 50,
            'unit' => 'ms',
        ]);

        // 生效事实卡 4：官网命中但 AI 疑似错误 -> conflict_on_public_or_ai
        $cardConflict = $this->createActiveCard($tenant, $project, $admin, [
            'fact_type' => 'pricing',
            'subject' => '星澜科技',
            'predicate' => '企业版年费',
            'fact_value' => '19800 元/年',
            'numeric_value' => 19800,
            'unit' => '元/年',
        ]);

        // 排除卡：草稿、已过期、待复核、无证据、其他项目
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'custom',
            'subject' => '星澜科技',
            'predicate' => '草稿口径',
            'fact_value' => '未审批',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://xinglan.example.com/draft',
            'review_status' => ProjectBrandFactCard::REVIEW_DRAFT,
            'version_number' => 1,
        ]);
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'custom',
            'subject' => '星澜科技',
            'predicate' => '过期口径',
            'fact_value' => '去年活动价',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => 'https://xinglan.example.com/old',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'expires_at' => $this->anchorTime->subDays(2)->format('Y-m-d'),
            'version_number' => 1,
        ]);
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'custom',
            'subject' => '星澜科技',
            'predicate' => '待核验口径',
            'fact_value' => '来源文档已清空',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_source_status' => ProjectBrandFactCard::SOURCE_STATUS_WORKSPACE_PURGED,
            'review_status' => ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION,
            'version_number' => 1,
        ]);
        $this->createActiveCard($tenant, $otherProject, $admin, [
            'fact_type' => 'official_website',
            'subject' => '远山工控',
            'predicate' => '官方网站',
            'fact_value' => 'https://yuanshan.example.com',
        ]);

        // Stage 2：最新一条可读官网体检（含 PR-2A presence 与 blindspot）
        ProjectSiteAudit::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'requested_url' => 'https://xinglan.example.com/',
            'final_url' => 'https://xinglan.example.com/',
            'http_status' => 200,
            'verdict' => ProjectSiteAudit::VERDICT_ATTENTION,
            'crawl_facts' => [
                'media_and_density' => [
                    'blindspot_flags' => ['image_heavy_low_alt'],
                ],
            ],
            'robots_diagnosis' => [],
            'json_ld_diagnosis' => [
                'brand_fact_consistency' => [
                    'status' => BrandFactPageConsistencyService::STATUS_CONSISTENT,
                    'active_cards_checked_count' => 4,
                    'conflict_count' => 0,
                    'findings' => [],
                    'presence' => [
                        'matched_cards_count' => 3,
                        'missing_cards_count' => 1,
                        'coverage_rate' => 0.75,
                        'matched_cards' => [
                            ['fact_card_id' => $cardPenetrated->id, 'surface' => 'page_and_jsonld'],
                            ['fact_card_id' => $cardSilent->id, 'surface' => 'page_text'],
                            ['fact_card_id' => $cardConflict->id, 'surface' => 'page_text'],
                        ],
                        'missing_cards' => [
                            ['fact_card_id' => $cardMissing->id],
                        ],
                    ],
                ],
            ],
            'audited_at' => $this->anchorTime->subMinutes(20),
        ]);

        // Stage 2 干扰项：更新但 skipped_unavailable_html 的官网体检不应覆盖上一条可读快照
        ProjectSiteAudit::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'requested_url' => 'https://xinglan.example.com/timeout',
            'final_url' => null,
            'http_status' => null,
            'verdict' => ProjectSiteAudit::VERDICT_BLOCKED,
            'crawl_facts' => [],
            'robots_diagnosis' => [],
            'json_ld_diagnosis' => [
                'brand_fact_consistency' => [
                    'status' => BrandFactPageConsistencyService::STATUS_SKIPPED,
                ],
            ],
            'audited_at' => $this->anchorTime->subMinutes(5),
        ]);

        // Stage 3：同一外链来源两条快照，旧快照命中 cardSilent，新快照仅命中 cardPenetrated -> 去重只认新快照
        ProjectPublicationCheck::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'source_type' => ProjectPublicationCheck::SOURCE_EXTERNAL_LINK,
            'source_id' => 501,
            'requested_url' => 'https://media.example.com/article-1',
            'final_url' => 'https://media.example.com/article-1',
            'http_status' => 200,
            'check_status' => ProjectPublicationCheck::STATUS_OK,
            'canonical_status' => 'self',
            'page_title' => '旧版星澜报道',
            'diff_summary' => [
                'brand_fact_presence' => [
                    'matched_cards' => [
                        ['fact_card_id' => $cardSilent->id, 'surface' => 'page_text'],
                    ],
                ],
            ],
            'fact_drift_findings' => [],
            'checked_at' => $this->anchorTime->subHours(2),
        ]);
        ProjectPublicationCheck::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'source_type' => ProjectPublicationCheck::SOURCE_EXTERNAL_LINK,
            'source_id' => 501,
            'requested_url' => 'https://media.example.com/article-1',
            'final_url' => 'https://media.example.com/article-1',
            'http_status' => 200,
            'check_status' => ProjectPublicationCheck::STATUS_OK,
            'canonical_status' => 'self',
            'page_title' => '新版星澜报道',
            'diff_summary' => [
                'brand_fact_presence' => [
                    'matched_cards' => [
                        ['fact_card_id' => $cardPenetrated->id, 'surface' => 'page_text'],
                    ],
                ],
            ],
            'fact_drift_findings' => [],
            'checked_at' => $this->anchorTime->subMinutes(30),
        ]);
        // Stage 3：不可验证外链（403）必须单列，不计入未覆盖分母
        ProjectPublicationCheck::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'source_type' => ProjectPublicationCheck::SOURCE_EXTERNAL_LINK,
            'source_id' => 502,
            'requested_url' => 'https://gated.example.com/article-2',
            'final_url' => 'https://gated.example.com/article-2',
            'http_status' => 403,
            'check_status' => ProjectPublicationCheck::STATUS_UNVERIFIABLE_BLOCKED,
            'canonical_status' => 'not_applicable',
            'diff_summary' => ['unverifiable' => true],
            'fact_drift_findings' => [],
            'checked_at' => $this->anchorTime->subMinutes(15),
        ]);

        // Stage 3 干扰项：不安全 javascript: 链接不得出现在 matched_urls
        ProjectPublicationCheck::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'source_type' => ProjectPublicationCheck::SOURCE_EXTERNAL_LINK,
            'source_id' => 503,
            'requested_url' => 'javascript:alert(1)',
            'final_url' => 'javascript:alert(1)',
            'http_status' => 200,
            'check_status' => ProjectPublicationCheck::STATUS_OK,
            'canonical_status' => 'self',
            'page_title' => '危险链接',
            'diff_summary' => [
                'brand_fact_presence' => [
                    'matched_cards' => [
                        ['fact_card_id' => $cardPenetrated->id, 'surface' => 'page_text'],
                    ],
                ],
            ],
            'fact_drift_findings' => [],
            'checked_at' => $this->anchorTime->subMinutes(10),
        ]);

        // Stage 4：最新一次 GEO-05 确定性幻觉核查批次
        $run = $this->seedRun($tenant, $project, $admin, [
            'question' => '星澜科技官网和报价是多少？',
            'answer_text' => '星澜科技官网为 https://xinglan.example.com，企业版年费 9800 元/年。',
            'created_at' => $this->anchorTime->subHour(),
            'updated_at' => $this->anchorTime->subHour(),
        ]);

        $auditRun = ProjectFactAuditRun::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'audit_mode' => ProjectFactAuditRun::AUDIT_MODE_DETERMINISTIC,
            'rule_version' => ProjectFactAuditRun::RULE_VERSION,
            'checked_runs_count' => 1,
            'skipped_runs_count' => 0,
            'active_facts_count' => 4,
            'expired_or_unapproved_facts_count' => 3,
            'suspected_conflict_count' => 1,
            'needs_verification_count' => 0,
            'not_mentioned_count' => 2,
            'consistent_count' => 1,
            'facts_snapshot' => [],
            'summary_payload' => [],
            'audited_at' => $this->anchorTime->subMinutes(5),
        ]);

        ProjectFactConflict::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'audit_run_id' => $auditRun->id,
            'fact_card_id' => $cardPenetrated->id,
            'fact_version_number' => 1,
            'visibility_run_id' => $run->id,
            'verdict' => ProjectFactConflict::VERDICT_CONSISTENT,
            'rule_code' => 'official_domain_matched',
            'confidence_level' => 'deterministic',
            'expected_fact_snapshot' => ['subject' => '星澜科技', 'predicate' => '官方网站', 'fact_value' => 'https://xinglan.example.com'],
            'human_status' => ProjectFactConflict::HUMAN_PENDING,
        ]);
        ProjectFactConflict::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'audit_run_id' => $auditRun->id,
            'fact_card_id' => $cardSilent->id,
            'fact_version_number' => 1,
            'visibility_run_id' => $run->id,
            'verdict' => ProjectFactConflict::VERDICT_NOT_MENTIONED,
            'rule_code' => 'qualification_not_mentioned',
            'confidence_level' => 'deterministic',
            'expected_fact_snapshot' => ['subject' => '星澜科技', 'predicate' => 'ISO 认证', 'fact_value' => 'ISO 27001'],
            'human_status' => ProjectFactConflict::HUMAN_PENDING,
        ]);
        ProjectFactConflict::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'audit_run_id' => $auditRun->id,
            'fact_card_id' => $cardMissing->id,
            'fact_version_number' => 1,
            'visibility_run_id' => $run->id,
            'verdict' => ProjectFactConflict::VERDICT_NOT_MENTIONED,
            'rule_code' => 'numeric_topic_not_mentioned',
            'confidence_level' => 'deterministic',
            'expected_fact_snapshot' => ['subject' => '星澜科技', 'predicate' => '响应时长', 'fact_value' => '50 ms'],
            'human_status' => ProjectFactConflict::HUMAN_PENDING,
        ]);
        ProjectFactConflict::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'audit_run_id' => $auditRun->id,
            'fact_card_id' => $cardConflict->id,
            'fact_version_number' => 1,
            'visibility_run_id' => $run->id,
            'verdict' => ProjectFactConflict::VERDICT_SUSPECTED_ERROR,
            'rule_code' => 'numeric_value_mismatch',
            'confidence_level' => 'deterministic',
            'expected_fact_snapshot' => ['subject' => '星澜科技', 'predicate' => '企业版年费', 'fact_value' => '19800 元/年'],
            'human_status' => ProjectFactConflict::HUMAN_PENDING,
        ]);

        Sanctum::actingAs($admin, ['*']);
        $res = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/fact-cards/penetration-funnel")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $res->assertJsonPath('funnel.active_cards_count', 4);
        $res->assertJsonPath('funnel.excluded_cards_count', 3);
        $res->assertJsonPath('funnel.site_covered_count', 3);
        $res->assertJsonPath('funnel.site_coverage_rate', 0.75);
        $res->assertJsonPath('funnel.publication_covered_count', 1);
        $res->assertJsonPath('funnel.publication_coverage_rate', 0.25);
        $res->assertJsonPath('funnel.any_public_covered_count', 3);
        $res->assertJsonPath('funnel.any_public_coverage_rate', 0.75);
        $res->assertJsonPath('funnel.ai_consistent_cards_count', 1);
        $res->assertJsonPath('funnel.ai_consistent_rate', 0.25);
        $res->assertJsonPath('funnel.conflict_cards_count', 1);

        $res->assertJsonPath('sources.site_audit.status', 'evaluated');
        $res->assertJsonPath('sources.site_audit.has_blindspot', true);
        $res->assertJsonPath('sources.site_audit.blindspot_flags', ['image_heavy_low_alt']);
        $res->assertJsonPath('sources.publication_checks.status', 'evaluated');
        $res->assertJsonPath('sources.publication_checks.readable_with_presence_count', 2);
        $res->assertJsonPath('sources.publication_checks.unverifiable_blocked_count', 1);
        $res->assertJsonPath('sources.fact_audit.status', 'evaluated');
        $res->assertJsonPath('sources.fact_audit.checked_runs_count', 1);

        $rows = collect($res->json('cards'))->keyBy('id');
        $this->assertSame('penetrated_to_ai', $rows[$cardPenetrated->id]['bottleneck']);
        $this->assertSame('public_covered_ai_silent', $rows[$cardSilent->id]['bottleneck']);
        $this->assertSame(0, $rows[$cardSilent->id]['publications']['matched_count'], '旧快照匹配结果不应覆盖新快照');
        $this->assertSame('missing_on_public_surfaces', $rows[$cardMissing->id]['bottleneck']);
        $this->assertSame('conflict_on_public_or_ai', $rows[$cardConflict->id]['bottleneck']);

        $matchedUrls = array_column($rows[$cardPenetrated->id]['publications']['matched_urls'], 'url');
        $this->assertSame(['https://media.example.com/article-1'], $matchedUrls, '非 http(s) URL 不得进入 matched_urls');

        $this->assertNotEmpty($res->json('disclaimers.non_causal'));
        $this->assertNotEmpty($res->json('disclaimers.evidence_boundary'));
        $this->assertNotEmpty($res->json('disclaimers.unverifiable_boundary'));
    }

    public function test_legacy_snapshots_without_presence_report_null_rates_instead_of_fake_zero(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('funnel-legacy');
        $project = $this->createProjectFor($tenant, $admin, '云帆数据', 'https://yunfan.example.com');

        $this->createActiveCard($tenant, $project, $admin, [
            'fact_type' => 'official_website',
            'subject' => '云帆数据',
            'predicate' => '官方网站',
            'fact_value' => 'https://yunfan.example.com',
        ]);

        // PR-2A 之前的旧版官网体检（没有 presence 字段）
        ProjectSiteAudit::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'requested_url' => 'https://yunfan.example.com/',
            'final_url' => 'https://yunfan.example.com/',
            'http_status' => 200,
            'verdict' => ProjectSiteAudit::VERDICT_READY,
            'crawl_facts' => [],
            'robots_diagnosis' => [],
            'json_ld_diagnosis' => [
                'brand_fact_consistency' => [
                    'status' => BrandFactPageConsistencyService::STATUS_CONSISTENT,
                    'active_cards_checked_count' => 1,
                    'conflict_count' => 0,
                    'findings' => [],
                ],
            ],
            'audited_at' => $this->anchorTime->subMinutes(10),
        ]);

        // PR-2A 之前的旧版 GEO-08 外链复核（diff_summary 没有 brand_fact_presence）
        ProjectPublicationCheck::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'source_type' => ProjectPublicationCheck::SOURCE_EXTERNAL_LINK,
            'source_id' => 901,
            'requested_url' => 'https://news.example.com/yunfan',
            'final_url' => 'https://news.example.com/yunfan',
            'http_status' => 200,
            'check_status' => ProjectPublicationCheck::STATUS_OK,
            'canonical_status' => 'self',
            'diff_summary' => ['has_drift' => false, 'items' => []],
            'fact_drift_findings' => [],
            'checked_at' => $this->anchorTime->subMinutes(5),
        ]);

        Sanctum::actingAs($admin, ['*']);
        $res = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/fact-cards/penetration-funnel")
            ->assertOk();

        $res->assertJsonPath('sources.site_audit.status', 'legacy_snapshot');
        $res->assertJsonPath('sources.publication_checks.status', 'legacy_only');
        $res->assertJsonPath('sources.publication_checks.legacy_readable_count', 1);
        $this->assertNull($res->json('funnel.site_coverage_rate'));
        $this->assertNull($res->json('funnel.publication_coverage_rate'));
        $this->assertNull($res->json('funnel.any_public_coverage_rate'));
        $this->assertNull($res->json('funnel.ai_consistent_rate'));
        $res->assertJsonPath('cards.0.site.status', 'legacy_snapshot');
        $res->assertJsonPath('cards.0.publications.status', 'legacy_only');
        $res->assertJsonPath('cards.0.bottleneck', 'pending_evidence');
    }

    public function test_penetration_funnel_strictly_isolates_tenants_and_projects(): void
    {
        [$tenantA, $adminA] = $this->createTenantAdmin('funnel-iso-a');
        [$tenantB, $adminB] = $this->createTenantAdmin('funnel-iso-b');

        $projectA = $this->createProjectFor($tenantA, $adminA, '甲品牌', 'https://alpha.example.com');
        $projectB = $this->createProjectFor($tenantB, $adminB, '乙品牌', 'https://beta.example.com');

        $this->createActiveCard($tenantB, $projectB, $adminB, [
            'fact_type' => 'official_website',
            'subject' => '乙品牌',
            'predicate' => '官方网站',
            'fact_value' => 'https://beta.example.com',
        ]);

        // 租户 A 尝试访问租户 B 的项目必须返回 404
        Sanctum::actingAs($adminA, ['*']);
        $this->forTenant($tenantA)
            ->getJson("/api/v1/projects/{$projectB->id}/fact-cards/penetration-funnel")
            ->assertNotFound();

        // 租户 A 访问自己空项目绝不会看到租户 B 的任何事实卡
        $this->forTenant($tenantA)
            ->getJson("/api/v1/projects/{$projectA->id}/fact-cards/penetration-funnel")
            ->assertOk()
            ->assertJsonPath('funnel.active_cards_count', 0)
            ->assertJsonPath('cards', []);
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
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
     * @param  array<string, mixed>  $attributes
     */
    private function seedRun(Tenant $tenant, Project $project, User $user, array $attributes): AiVisibilityRun
    {
        TenantContext::set($tenant);
        try {
            $createdAt = $attributes['created_at'] ?? $this->anchorTime->subHours(1);

            return AiVisibilityRun::forceCreate(array_merge([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'user_id' => $user->id,
                'batch_id' => 'batch-funnel-test',
                'question_index' => 0,
                'question' => '默认核查问题？',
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
        } finally {
            TenantContext::forget();
        }
    }

    public function test_pending_evidence_hint_acknowledges_completed_ai_audit(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('funnel-ai-hint');
        $project = $this->createProjectFor($tenant, $admin, '星海传媒', 'https://xinghai.example.com');
        TenantContext::set($tenant);
        $this->createActiveCard($tenant, $project, $admin, [
            'predicate' => '所在地区',
            'fact_value' => '示范园区',
        ]);
        $auditRun = ProjectFactAuditRun::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'audit_mode' => ProjectFactAuditRun::AUDIT_MODE_DETERMINISTIC,
            'rule_version' => ProjectFactAuditRun::RULE_VERSION,
            'checked_runs_count' => 2,
            'skipped_runs_count' => 0,
            'active_facts_count' => 1,
            'expired_or_unapproved_facts_count' => 0,
            'suspected_conflict_count' => 0,
            'needs_verification_count' => 0,
            'not_mentioned_count' => 1,
            'consistent_count' => 0,
            'facts_snapshot' => [],
            'summary_payload' => [],
            'audited_at' => $this->anchorTime,
        ]);
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);
        $res = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/fact-cards/penetration-funnel")
            ->assertOk();

        $hint = (string) $res->json('cards.0.next_action_hint');
        $this->assertStringContainsString('最新 AI 抽检未提及该事实', $hint);
        $this->assertStringNotContainsString('请先完成一次官网技术体检、已公开链接复核或 AI 幻觉核查', $hint);
        $this->assertSame($auditRun->id, (int) $res->json('sources.fact_audit.audit_run_id'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createActiveCard(Tenant $tenant, Project $project, User $actor, array $overrides = []): ProjectBrandFactCard
    {
        return ProjectBrandFactCard::query()->create(array_merge([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $actor->id,
            'fact_type' => 'custom',
            'subject' => (string) $project->brand_name,
            'predicate' => '属性',
            'fact_value' => '示例值',
            'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
            'evidence_url' => rtrim((string) $project->brand_url, '/').'/evidence',
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'reviewed_by' => $actor->id,
            'reviewed_at' => $this->anchorTime,
            'version_number' => 1,
            'is_public_exportable' => false,
        ], $overrides));
    }

    private function forTenant(Tenant $tenant): self
    {
        return $this
            ->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain);
    }
}
