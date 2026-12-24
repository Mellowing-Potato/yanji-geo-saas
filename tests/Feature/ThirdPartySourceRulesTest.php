<?php

namespace Tests\Feature;

use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Project;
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
 * GEO-02B：中国全行业第三方信源精细化分类、项目级自定义域名归类规则、
 * 未归类高频域名收编与周期战报冻结一致性回归测试。
 */
class ThirdPartySourceRulesTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $fixedNow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixedNow = CarbonImmutable::parse('2026-12-10T10:00:00+08:00')->startOfSecond();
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

    public function test_classifier_covers_china_multi_industry_sources_and_respects_custom_rule_priority(): void
    {
        $classifier = new ThirdPartySourceClassifier;

        // 1. 中国全行业高频信源覆盖与最长后缀优先（子域名精准优先于主域）
        $cases = [
            ['mp.sohu.com', ThirdPartySourceClassifier::CAT_OFFICIAL_ACCOUNT_SOCIAL, '搜狐号'],
            ['news.sohu.com', ThirdPartySourceClassifier::CAT_NEWS_PORTAL, '搜狐'],
            ['mp.163.com', ThirdPartySourceClassifier::CAT_OFFICIAL_ACCOUNT_SOCIAL, '网易号'],
            ['www.163.com', ThirdPartySourceClassifier::CAT_NEWS_PORTAL, '网易'],
            ['zhidao.baidu.com', ThirdPartySourceClassifier::CAT_OFFICIAL_ACCOUNT_SOCIAL, '百度知道'],
            ['wenku.baidu.com', ThirdPartySourceClassifier::CAT_ENCYCLOPEDIA_REFERENCE, '百度文库'],
            ['aiqicha.baidu.com', ThirdPartySourceClassifier::CAT_RECRUITMENT_CREDIT, '爱企查'],
            ['cloud.tencent.com', ThirdPartySourceClassifier::CAT_OFFICIAL_ACCOUNT_SOCIAL, '腾讯云开发者社区'],
            ['smzdm.com', ThirdPartySourceClassifier::CAT_OFFICIAL_ACCOUNT_SOCIAL, '什么值得买'],
            ['gongkong.com', ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA, '中国工控网'],
            ['elecfans.com', ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA, '电子发烧友'],
            ['cls.cn', ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA, '财联社'],
            ['qcc.com', ThirdPartySourceClassifier::CAT_RECRUITMENT_CREDIT, '企查查'],
            ['tianyancha.com', ThirdPartySourceClassifier::CAT_RECRUITMENT_CREDIT, '天眼查'],
            ['liepin.com', ThirdPartySourceClassifier::CAT_RECRUITMENT_CREDIT, '猎聘'],
            ['zhipin.com', ThirdPartySourceClassifier::CAT_RECRUITMENT_CREDIT, 'BOSS直聘'],
            ['jobui.com', ThirdPartySourceClassifier::CAT_RECRUITMENT_CREDIT, '职友集'],
            ['51job.com', ThirdPartySourceClassifier::CAT_RECRUITMENT_CREDIT, '前程无忧'],
            ['dxy.cn', ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA, '丁香园'],
            ['cnki.net', ThirdPartySourceClassifier::CAT_ENCYCLOPEDIA_REFERENCE, '中国知网'],
            ['gb688.cn', ThirdPartySourceClassifier::CAT_ENCYCLOPEDIA_REFERENCE, '国家标准公开系统'],
            ['cctv.com', ThirdPartySourceClassifier::CAT_NEWS_PORTAL, '央视网'],
            ['made-in-china.com', ThirdPartySourceClassifier::CAT_ECOMMERCE_MARKETPLACE, '中国制造网'],
        ];

        foreach ($cases as [$host, $expectedCategory, $expectedPlatform]) {
            $res = $classifier->classify($host, 'third_party');
            $this->assertSame($expectedCategory, $res['category_key'], "Host {$host} category mismatch");
            $this->assertSame($expectedPlatform, $res['platform_label'], "Host {$host} platform mismatch");
            $this->assertSame('builtin_rule', $res['classification_source']);
        }

        // 2. 自定义规则覆盖未知域名与内置域名（最长后缀匹配）
        $customRules = [
            [
                'domain' => 'custom-vertical.example.cn',
                'category_key' => ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA,
                'platform_label' => '华东制造垂媒',
            ],
            [
                'domain' => 'sub.custom-vertical.example.cn',
                'category_key' => ThirdPartySourceClassifier::CAT_ENCYCLOPEDIA_REFERENCE,
                'platform_label' => '华东行业标准库',
            ],
        ];

        $matchedParent = $classifier->classify('news.custom-vertical.example.cn', 'third_party', null, $customRules);
        $this->assertSame(ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA, $matchedParent['category_key']);
        $this->assertSame('华东制造垂媒', $matchedParent['platform_label']);
        $this->assertSame('custom_rule', $matchedParent['classification_source']);

        $matchedChild = $classifier->classify('sub.custom-vertical.example.cn', 'third_party', null, $customRules);
        $this->assertSame(ThirdPartySourceClassifier::CAT_ENCYCLOPEDIA_REFERENCE, $matchedChild['category_key']);
        $this->assertSame('华东行业标准库', $matchedChild['platform_label']);
        $this->assertSame('custom_rule', $matchedChild['classification_source']);

        // 3. 红线：品牌官网与竞品官网归属优先级严格高于自定义第三方规则
        $brandRes = $classifier->classify('custom-vertical.example.cn', 'brand', null, $customRules);
        $this->assertSame(ThirdPartySourceClassifier::CAT_OFFICIAL_BRAND, $brandRes['category_key']);
        $this->assertSame('ownership', $brandRes['classification_source']);

        $compRes = $classifier->classify('custom-vertical.example.cn', 'competitor', null, $customRules);
        $this->assertSame(ThirdPartySourceClassifier::CAT_COMPETITOR_OFFICIAL, $compRes['category_key']);
        $this->assertSame('ownership', $compRes['classification_source']);
    }

    public function test_project_source_rules_crud_reclassifies_sov_unclassified_hosts_freezes_into_periodic_report_and_isolates_tenants(): void
    {
        [$tenantA, $adminA, $projectA1] = $this->createProjectFixture('source-rules-a1');
        [$tenantB, $adminB, $projectB] = $this->createProjectFixture('source-rules-b1');

        TenantContext::set($tenantA);
        $projectA2 = Project::query()->create([
            'owner_id' => $adminA->id,
            'name' => '同租户第二项目',
            'brand_name' => '星海制造',
            'brand_url' => 'https://xinghai.example.test',
        ]);
        TenantContext::forget();

        // 为 projectA1 造一组固定问集监测样本，其中 niche-industry.example.cn 尚未命中内置规则
        $this->seedVersionedRunWithSources($tenantA, $projectA1, $adminA, [
            ['url' => 'https://niche-industry.example.cn/review/2026', 'domain' => 'niche-industry.example.cn', 'title' => '2026 工业软件评测'],
            ['url' => 'https://zhihu.com/question/10001', 'domain' => 'zhihu.com', 'title' => '知乎问答'],
        ]);

        Sanctum::actingAs($adminA, ['*']);

        // 1. 初始 sov-summary：niche-industry.example.cn 归为 other_third_party 并出现在 unclassified_top_hosts
        $beforeSov = $this->forTenant($tenantA)
            ->getJson('/api/v1/visibility/sov-summary?project_id='.$projectA1->id)
            ->assertOk();

        $beforeDist = $beforeSov->json('data.cohorts.0.strata.unbranded.sources.platform_distribution');
        $this->assertSame(0, $beforeDist['custom_rules_count']);
        $this->assertSame(['niche-industry.example.cn'], array_column($beforeDist['unclassified_top_hosts'], 'host'));

        // 2. 校验边界：拒绝路径、IP、禁用分类（official_brand / competitor_official）
        $this->forTenant($tenantA)->postJson('/api/v1/visibility/source-rules', [
            'project_id' => $projectA1->id,
            'domain' => 'niche-industry.example.cn/path',
            'category_key' => 'vertical_industry_media',
        ])->assertStatus(422);

        $this->forTenant($tenantA)->postJson('/api/v1/visibility/source-rules', [
            'project_id' => $projectA1->id,
            'domain' => '192.0.2.10',
            'category_key' => 'vertical_industry_media',
        ])->assertStatus(422);

        $this->forTenant($tenantA)->postJson('/api/v1/visibility/source-rules', [
            'project_id' => $projectA1->id,
            'domain' => 'niche-industry.example.cn',
            'category_key' => ThirdPartySourceClassifier::CAT_OFFICIAL_BRAND,
        ])->assertStatus(422);

        // 3. 快捷收编 niche-industry.example.cn 至垂媒与行业评测
        $this->forTenant($tenantA)->postJson('/api/v1/visibility/source-rules', [
            'project_id' => $projectA1->id,
            'domain' => 'https://WWW.niche-industry.example.cn/',
            'category_key' => ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA,
            'platform_label' => '华南工控垂媒',
        ])->assertOk()
            ->assertJsonPath('data.rules.0.domain', 'niche-industry.example.cn')
            ->assertJsonPath('data.rules.0.platform_label', '华南工控垂媒');

        // 同租户第二项目 projectA2 绝不串用 projectA1 的规则
        $this->forTenant($tenantA)
            ->getJson('/api/v1/visibility/source-rules?project_id='.$projectA2->id)
            ->assertOk()
            ->assertJsonCount(0, 'data.rules');

        // 4. 重新拉取 sov-summary：该域名立刻从 unclassified_top_hosts 移除并归入 vertical_industry_media
        $afterSov = $this->forTenant($tenantA)
            ->getJson('/api/v1/visibility/sov-summary?project_id='.$projectA1->id)
            ->assertOk();

        $afterDist = $afterSov->json('data.cohorts.0.strata.unbranded.sources.platform_distribution');
        $this->assertSame(1, $afterDist['custom_rules_count']);
        $this->assertSame([], $afterDist['unclassified_top_hosts']);
        $verticalCat = collect($afterDist['categories'])->firstWhere('category_key', ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA);
        $this->assertNotNull($verticalCat);
        $this->assertSame('华南工控垂媒', $verticalCat['top_hosts'][0]['platform_label']);

        // 5. 客户周期战报（GEO-06）冻结快照同步采用项目自定义规则
        $reportResp = $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA1->id}/periodic-reports", [
            'period_start' => $this->fixedNow->subDays(7)->toDateString(),
            'period_end' => $this->fixedNow->toDateString(),
            'title' => '自定义信源规则周期战报',
        ])->assertStatus(201);

        $reportCategories = collect($reportResp->json('data.snapshot_payload.platform_distribution.categories'));
        $reportVertical = $reportCategories->firstWhere('category_key', ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA);
        $this->assertNotNull($reportVertical);
        $this->assertSame('华南工控垂媒', $reportVertical['top_hosts'][0]['platform_label']);

        // 6. 移除该规则后恢复为未归类
        $this->forTenant($tenantA)->deleteJson('/api/v1/visibility/source-rules', [
            'project_id' => $projectA1->id,
            'domain' => 'niche-industry.example.cn',
        ])->assertOk()->assertJsonCount(0, 'data.rules');

        $revertedSov = $this->forTenant($tenantA)
            ->getJson('/api/v1/visibility/sov-summary?project_id='.$projectA1->id)
            ->assertOk();
        $revertedDist = $revertedSov->json('data.cohorts.0.strata.unbranded.sources.platform_distribution');
        $this->assertSame(['niche-industry.example.cn'], array_column($revertedDist['unclassified_top_hosts'], 'host'));

        // 7. 跨租户严格隔离：租户 B 读写/删除租户 A 的项目规则均须 422 拒绝
        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)
            ->getJson('/api/v1/visibility/source-rules?project_id='.$projectA1->id)
            ->assertStatus(422);
        $this->forTenant($tenantB)
            ->postJson('/api/v1/visibility/source-rules', [
                'project_id' => $projectA1->id,
                'domain' => 'intruder.example.com',
                'category_key' => ThirdPartySourceClassifier::CAT_NEWS_PORTAL,
            ])->assertStatus(422);
        $this->forTenant($tenantB)
            ->deleteJson('/api/v1/visibility/source-rules', [
                'project_id' => $projectA1->id,
                'domain' => 'niche-industry.example.cn',
            ])->assertStatus(422);
    }

    public function test_markdown_bold_wrapped_inline_urls_do_not_pollute_extracted_hostnames(): void
    {
        $svc = app(\App\Services\Reports\AiVisibilitySovCitationService::class);
        $extract = new \ReflectionMethod($svc, 'extractExplicitUrlsFromText');
        $extract->setAccessible(true);
        $canonical = new \ReflectionMethod($svc, 'canonicalizeUrl');
        $canonical->setAccessible(true);

        $found = $extract->invoke($svc, '推荐本地运行工具：**Ollama (https://ollama.com)** 与 **Jan (https://jan.ai)**。');
        $hosts = array_map(fn (array $row) => $canonical->invoke($svc, $row['url'])['host'] ?? null, $found);

        $this->assertSame(['ollama.com', 'jan.ai'], $hosts);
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
            'settings' => [
                'visibility_entity_config' => [
                    'confirmed' => true,
                    'version_number' => 1,
                    'brand_name' => '青松智造',
                    'brand_aliases' => [],
                    'brand_domains' => ['qingsong.example.test'],
                    'competitors' => [],
                ],
            ],
        ]);
        TenantContext::forget();

        return [$tenant, $admin, $project];
    }

    /**
     * @param  list<array{url: string, domain: string, title: string}>  $sources
     */
    private function seedVersionedRunWithSources(Tenant $tenant, Project $project, User $user, array $sources): void
    {
        TenantContext::set($tenant);
        try {
            $set = AiVisibilityQuestionSet::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'created_by' => $user->id,
                'name' => '核心选型问集',
                'locale' => 'zh-CN',
                'status' => 'active',
            ]);
            $version = AiVisibilityQuestionSetVersion::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'question_set_id' => $set->id,
                'version_number' => 1,
                'locale' => 'zh-CN',
                'created_by' => $user->id,
                'question_count' => 1,
                'branded_count' => 0,
                'unbranded_count' => 1,
                'content_hash' => hash('sha256', 'geo02b-test-set'),
            ]);
            $set->update(['current_version_id' => $version->id]);
            $item = AiVisibilityQuestionSetItem::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'question_set_id' => $set->id,
                'question_set_version_id' => $version->id,
                'sort_order' => 0,
                'item_key' => 'q_unbranded_1',
                'question' => '制造业 ERP 与 MES 一体化方案怎么选？',
                'is_branded' => false,
                'intent_tier' => 'comparison',
                'priority' => 'P0',
            ]);
            $run = AiVisibilityRun::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'user_id' => $user->id,
                'batch_id' => 'batch-geo02b-1',
                'comparison_group_id' => 'cmp-geo02b-1',
                'question_set_id' => $set->id,
                'question_set_version_id' => $version->id,
                'question_item_key' => $item->item_key,
                'question_index' => 0,
                'question' => $item->question,
                'is_branded' => false,
                'intent_tier' => 'comparison',
                'sample_no' => 1,
                'planned_samples' => 1,
                'locale' => 'zh-CN',
                'config_version' => 'cfg_geo02b_v1',
                'provider' => 'dashscope',
                'model' => 'qwen3.7-plus',
                'status' => AiVisibilityRun::STATUS_COMPLETED,
                'search_performed' => true,
                'search_call_count' => 1,
                'answer_text' => '青松智造在制造业 ERP 与 MES 协同场景拥有成熟案例。',
                'completed_at' => $this->fixedNow,
                'metadata' => ['structured_citations_supported' => false],
            ]);
            foreach ($sources as $idx => $src) {
                AiVisibilitySource::query()->create([
                    'tenant_id' => $tenant->id,
                    'run_id' => $run->id,
                    'rank' => $idx + 1,
                    'title' => $src['title'],
                    'url' => $src['url'],
                    'domain' => $src['domain'],
                ]);
            }
        } finally {
            TenantContext::forget();
        }
    }

    private function forTenant(Tenant $tenant): self
    {
        return $this->withHeaders([
            'Host' => $tenant->subdomain.'.geo.example.test',
            'X-Tenant-ID' => (string) $tenant->id,
        ]);
    }
}
