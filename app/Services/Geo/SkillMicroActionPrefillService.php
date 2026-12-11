<?php

namespace App\Services\Geo;

use App\Models\AiVisibilitySource;
use App\Models\Article;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\ProjectFactConflict;
use App\Models\ProjectSiteAudit;
use App\Services\Geo\AiVisibility\ThirdPartySourceClassifier;
use App\Services\Reports\AiVisibilityComparisonService;
use App\Services\Reports\AiVisibilitySovCitationService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/**
 * GEO-10：三大高频运营微动作（预填草稿与确定性勘误包）只读聚合服务。
 *
 * 红线契约：
 *  1. 零模型调用、零外部网络请求、零数据库写操作：仅基于当前租户当前项目已落库数据生成表单预填建议；
 *  2. 严格人工确认闸门：auto_execute 恒为 false、requires_manual_confirmation 恒为 true，
 *     前端只允许预填现有技能表单，绝不静默提交或自动扣费；
 *  3. 不伪造结果：缺少多引擎分歧数据、已核实事实冲突或信源/母稿数据时诚实返回 available=false 与空列表；
 *  4. 事实勘误包严格以 ProjectBrandFactCard::isActiveGroundTruth() 为真值门槛，草稿/过期/缺证据卡绝不混入。
 */
final class SkillMicroActionPrefillService
{
    public const ACTION_DIVERGENCE_GAP_FILL = 'divergence_gap_fill';

    public const ACTION_FACT_CONFLICT_CORRECTION = 'fact_conflict_correction_pack';

    public const ACTION_PLATFORM_SOURCE_ADAPTATION = 'platform_source_adaptation';

    public const ZERO_SILENT_SPEND_NOTICE = '预填仅准备表单内容与确定性勘误片段，不发起任何模型调用、不产生模型费用；需人工核对后手动点击「开始执行」。';

    private const MAX_ITEMS_PER_ACTION = 5;

    /**
     * 平台信源适配模板映射：将第三方信源类别对应到高频运营平台格式。
     *
     * @var array<string, array{platform_key: string, platform_label: string, format_label: string, adaptation_guide: string}>
     */
    private const PLATFORM_FORMAT_MAP = [
        ThirdPartySourceClassifier::CAT_OFFICIAL_ACCOUNT_SOCIAL => [
            'platform_key' => 'wechat_and_social_qa',
            'platform_label' => '知乎 / 微信公众号 / 小红书',
            'format_label' => '问答与社媒评测改写',
            'adaptation_guide' => '首段用 2–3 句直接回答核心疑问，中段使用清晰小标题 + 对比要点列表，文末附官方核验口径与适用边界，避免夸张宣传词。',
        ],
        ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA => [
            'platform_key' => 'vertical_industry_media',
            'platform_label' => '行业垂媒 / 专业专栏',
            'format_label' => '行业垂媒通稿改写',
            'adaptation_guide' => '采用第三人称客观视角，突出场景指标、方案架构、已核实案例数据与可核验来源，便于 AI 检索提取实体事实。',
        ],
        ThirdPartySourceClassifier::CAT_ENCYCLOPEDIA_REFERENCE => [
            'platform_key' => 'encyclopedia_faq',
            'platform_label' => '百科词条 / 标准 FAQ 文档',
            'format_label' => '词条定义与结构化 FAQ 改写',
            'adaptation_guide' => '使用标准「定义 + 核心参数表 + 适用场景 + 常见误区澄清」四段结构，每条数据严格对齐已审批品牌事实卡。',
        ],
        ThirdPartySourceClassifier::CAT_NEWS_PORTAL => [
            'platform_key' => 'news_press_release',
            'platform_label' => '综合资讯 / 门户新闻源',
            'format_label' => '权威资讯快讯改写',
            'adaptation_guide' => '采用倒金字塔新闻体：导语点明主体/时间/核心能力，正文引用官方口径与公开数据，避免主观营销口吻。',
        ],
        ThirdPartySourceClassifier::CAT_ECOMMERCE_MARKETPLACE => [
            'platform_key' => 'product_spec_comparison',
            'platform_label' => '选型评测 / 商品参数页',
            'format_label' => '参数选型与评测图文改写',
            'adaptation_guide' => '聚焦规格参数、价格区间、适用人群与同类选型对比表，所有价格与参数严格对照生效品牌事实卡。',
        ],
    ];

    public function __construct(
        private readonly AiVisibilityComparisonService $comparisonService,
        private readonly AiVisibilitySovCitationService $sovService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function candidatesForProject(Project $project): array
    {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }

        $now = CarbonImmutable::now();

        $divergence = $this->buildDivergenceGapFill($project);
        $factCorrection = $this->buildFactConflictCorrectionPack($project, $now);
        $platformAdaptation = $this->buildPlatformSourceAdaptation($project);

        return [
            'project_id' => (int) $project->id,
            'project_name' => (string) $project->name,
            'brand_name' => (string) ($project->brand_name ?: $project->name),
            'auto_execute' => false,
            'requires_manual_confirmation' => true,
            'estimated_model_calls_before_confirm' => 0,
            'zero_silent_spend_notice' => self::ZERO_SILENT_SPEND_NOTICE,
            'generated_at' => $now->toIso8601String(),
            'actions' => [
                $divergence,
                $factCorrection,
                $platformAdaptation,
            ],
        ];
    }

    /**
     * 微动作 1：分歧题补位草稿（来自多引擎并排对比中的 partial_engine_divergence）。
     *
     * @return array<string, mixed>
     */
    private function buildDivergenceGapFill(Project $project): array
    {
        $base = [
            'action_key' => self::ACTION_DIVERGENCE_GAP_FILL,
            'title' => '分歧题补位草稿',
            'cadence_label' => '周/日级',
            'summary' => '从多引擎并排对比的「部分引擎提及、部分引擎遗漏」题目一键带入缺失引擎与竞品引用信源，预填补位写作表单。',
            'auto_execute' => false,
            'requires_manual_confirmation' => true,
            'available' => false,
            'empty_reason' => '当前项目尚无多引擎并排对比中的「分歧题」（需至少 2 个引擎完成同题合格联网采样，且出现部分引擎提及、部分引擎未提及）。',
            'items' => [],
        ];

        if (! Schema::hasTable('ai_visibility_runs')) {
            return $base;
        }

        $comparison = $this->comparisonService->compare($project);
        $questions = is_array($comparison['questions'] ?? null) ? $comparison['questions'] : [];

        $divergentRows = array_values(array_filter(
            $questions,
            static fn (mixed $q): bool => is_array($q) && ($q['consensus_status'] ?? null) === 'partial_engine_divergence',
        ));

        if ($divergentRows === []) {
            return $base;
        }

        $divergentRows = array_slice($divergentRows, 0, self::MAX_ITEMS_PER_ACTION);

        // 批量收集缺失引擎对应 run_id 的真实检索/引用域名（严格限定当前 tenant_id）。
        $missingRunIds = [];
        foreach ($divergentRows as $row) {
            foreach (($row['cells'] ?? []) as $cell) {
                if (
                    is_array($cell)
                    && ($cell['qualified_completed'] ?? false) === true
                    && ($cell['brand_mentioned'] ?? null) === false
                    && is_numeric($cell['run_id'] ?? null)
                ) {
                    $missingRunIds[] = (int) $cell['run_id'];
                }
            }
        }
        $missingRunIds = array_values(array_unique($missingRunIds));

        $domainsByRunId = [];
        if ($missingRunIds !== [] && Schema::hasTable('ai_visibility_sources')) {
            $sources = AiVisibilitySource::query()
                ->where('tenant_id', $project->tenant_id)
                ->whereIn('run_id', $missingRunIds)
                ->orderBy('rank')
                ->orderBy('id')
                ->get(['run_id', 'domain', 'url']);

            foreach ($sources as $src) {
                $host = trim((string) ($src->domain ?? ''));
                if ($host === '' && is_string($src->url) && $src->url !== '') {
                    $parsed = parse_url($src->url, PHP_URL_HOST);
                    $host = is_string($parsed) ? strtolower(trim($parsed)) : '';
                }
                if ($host !== '') {
                    $domainsByRunId[(int) $src->run_id][] = strtolower($host);
                }
            }
        }

        $brandName = trim((string) ($project->brand_name ?: $project->name));
        $items = [];

        foreach ($divergentRows as $idx => $row) {
            $question = trim((string) ($row['question'] ?? ''));
            if ($question === '') {
                continue;
            }
            $mentionedEngines = array_values(array_filter(
                is_array($row['mentioned_engines'] ?? null) ? $row['mentioned_engines'] : [],
                static fn (mixed $v): bool => is_string($v) && trim($v) !== '',
            ));
            $missingEngines = array_values(array_filter(
                is_array($row['missing_engines'] ?? null) ? $row['missing_engines'] : [],
                static fn (mixed $v): bool => is_string($v) && trim($v) !== '',
            ));

            $citedDomains = [];
            $competitorsOnMissing = [];
            foreach (($row['cells'] ?? []) as $cell) {
                if (! is_array($cell)) {
                    continue;
                }
                if (($cell['qualified_completed'] ?? false) === true && ($cell['brand_mentioned'] ?? null) === false) {
                    $rId = is_numeric($cell['run_id'] ?? null) ? (int) $cell['run_id'] : 0;
                    if ($rId > 0 && isset($domainsByRunId[$rId])) {
                        foreach ($domainsByRunId[$rId] as $d) {
                            $citedDomains[] = $d;
                        }
                    }
                    foreach (($cell['competitors_mentioned'] ?? []) as $comp) {
                        if (is_string($comp) && trim($comp) !== '') {
                            $competitorsOnMissing[] = trim($comp);
                        }
                    }
                }
            }
            $citedDomains = array_slice(array_values(array_unique($citedDomains)), 0, 5);
            $competitorsOnMissing = array_slice(array_values(array_unique($competitorsOnMissing)), 0, 3);

            $useComparisonSkill = $competitorsOnMissing !== [] && ($row['intent_tier'] ?? '') === 'decision';
            $targetSkillId = $useComparisonSkill ? 'yao-geo-comparison-builder' : 'yao-geo-explainer-builder';
            $targetSkillName = $useComparisonSkill ? '对比型文章' : '解释型文章';

            $queryLines = [
                '【高频微动作：多引擎分歧题补位草稿】',
                '目标问题：'.$question,
                '已提及引擎：'.($mentionedEngines !== [] ? implode('、', $mentionedEngines) : '无'),
                '未提及引擎（重点补位）：'.($missingEngines !== [] ? implode('、', $missingEngines) : '无'),
            ];
            if ($competitorsOnMissing !== []) {
                $queryLines[] = '缺失引擎当前提及竞品：'.implode('、', $competitorsOnMissing);
            }
            if ($citedDomains !== []) {
                $queryLines[] = '缺失引擎检索/引用域名线索：'.implode('、', $citedDomains);
            }
            $queryLines[] = '写作要求：直接给出结构化结论、可核验参数与 FAQ，严格对照已审批品牌事实卡，不编造未核实数据。';

            $fields = $useComparisonSkill
                ? [
                    'product_a' => $brandName,
                    'product_b' => $competitorsOnMissing[0],
                    'comparison_criteria' => "围绕用户问题「{$question}」，从核心能力、适用场景、已核实参数与部署方式进行客观对比。",
                ]
                : [
                    'topic' => $question,
                    'target_keyword' => mb_substr($question, 0, 40, 'UTF-8'),
                ];

            $items[] = [
                'id' => 'div-'.($idx + 1).'-'.substr(md5($question), 0, 8),
                'title' => $question,
                'target_skill_id' => $targetSkillId,
                'target_skill_name' => $targetSkillName,
                'mentioned_engines' => $mentionedEngines,
                'missing_engines' => $missingEngines,
                'competitors_mentioned' => $competitorsOnMissing,
                'cited_domains' => $citedDomains,
                'prefill' => [
                    'skill_id' => $targetSkillId,
                    'fields' => $fields,
                    'query' => implode("\n", $queryLines),
                ],
                'auto_execute' => false,
                'requires_manual_confirmation' => true,
            ];
        }

        return array_merge($base, [
            'available' => $items !== [],
            'empty_reason' => $items !== [] ? null : $base['empty_reason'],
            'comparison_group_id' => $comparison['comparison_group_id'] ?? null,
            'items' => $items,
        ]);
    }

    /**
     * 微动作 2：事实冲突勘误包（零模型费确定性 FAQ + 官网勘误段 + JSON-LD，以及可选预填改稿）。
     *
     * @return array<string, mixed>
     */
    private function buildFactConflictCorrectionPack(Project $project, CarbonImmutable $now): array
    {
        $base = [
            'action_key' => self::ACTION_FACT_CONFLICT_CORRECTION,
            'title' => '事实冲突勘误包',
            'cadence_label' => '周/日级',
            'summary' => '直接基于已审批品牌事实卡与已检出的 AI/官网事实冲突，生成零费用标准 FAQ、官网勘误段与 JSON-LD 修正片段，并支持一键预填改稿。',
            'auto_execute' => false,
            'requires_manual_confirmation' => true,
            'available' => false,
            'empty_reason' => '当前项目暂无已检出的品牌事实冲突（或尚无已审批且含有效证据的生效品牌事实卡）。',
            'items' => [],
        ];

        if (! Schema::hasTable('project_brand_fact_cards')) {
            return $base;
        }

        // 严格只读取当前租户当前项目的生效真值卡（已审批 + 有效证据 + 未过期 + 已生效）。
        $activeCards = ProjectBrandFactCard::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderBy('id')
            ->get()
            ->filter(static fn (ProjectBrandFactCard $card): bool => $card->isActiveGroundTruth($now))
            ->keyBy('id');

        if ($activeCards->isEmpty()) {
            return $base;
        }

        $items = [];
        $latestArticle = $this->findLatestMotherArticle($project);

        // 1) 来自 GEO-05 AI 幻觉冲突表（优先 confirmed_hallucination，其次 pending_review 的 suspected_error）。
        if (Schema::hasTable('project_fact_conflicts')) {
            $conflicts = ProjectFactConflict::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereIn('human_status', [
                    ProjectFactConflict::HUMAN_CONFIRMED,
                    ProjectFactConflict::HUMAN_PENDING,
                ])
                ->where('verdict', ProjectFactConflict::VERDICT_SUSPECTED_ERROR)
                ->orderByRaw("CASE WHEN human_status = ? THEN 0 ELSE 1 END", [ProjectFactConflict::HUMAN_CONFIRMED])
                ->orderByDesc('id')
                ->limit(self::MAX_ITEMS_PER_ACTION)
                ->get();

            foreach ($conflicts as $conflict) {
                /** @var ProjectBrandFactCard|null $card */
                $card = $activeCards->get((int) $conflict->fact_card_id);
                if (! $card) {
                    continue;
                }

                $items[] = $this->formatCorrectionPackItem(
                    id: 'conflict-'.$conflict->id,
                    sourceLabel: $conflict->human_status === ProjectFactConflict::HUMAN_CONFIRMED ? '已确认 AI 幻觉冲突' : '待复核疑似冲突',
                    card: $card,
                    observedClaim: trim((string) ($conflict->observed_claim ?: $conflict->answer_excerpt ?: '')),
                    remediationTargetUrl: is_string($conflict->remediation_target_url) ? trim($conflict->remediation_target_url) : null,
                    latestArticle: $latestArticle,
                );
            }
        }

        // 2) 若冲突数不足上限，补充最近一次 GEO-04 官网一致性核查中的冲突项。
        if (count($items) < self::MAX_ITEMS_PER_ACTION && Schema::hasTable('project_site_audits')) {
            $latestAudit = ProjectSiteAudit::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->orderByDesc('audited_at')
                ->orderByDesc('id')
                ->first();

            $consistencyFindings = is_array($latestAudit?->json_ld_diagnosis['brand_fact_consistency']['findings'] ?? null)
                ? $latestAudit->json_ld_diagnosis['brand_fact_consistency']['findings']
                : [];

            foreach ($consistencyFindings as $idx => $finding) {
                if (count($items) >= self::MAX_ITEMS_PER_ACTION) {
                    break;
                }
                if (! is_array($finding)) {
                    continue;
                }
                $cardId = (int) ($finding['fact_card_id'] ?? 0);
                /** @var ProjectBrandFactCard|null $card */
                $card = $activeCards->get($cardId);
                if (! $card) {
                    continue;
                }
                $items[] = $this->formatCorrectionPackItem(
                    id: 'site-audit-'.$latestAudit->id.'-'.($idx + 1),
                    sourceLabel: '官网内容×事实卡一致性冲突',
                    card: $card,
                    observedClaim: trim((string) ($finding['observed_snippet'] ?? $finding['detail'] ?? '')),
                    remediationTargetUrl: is_string($latestAudit->target_url) ? trim($latestAudit->target_url) : null,
                    latestArticle: $latestArticle,
                );
            }
        }

        return array_merge($base, [
            'available' => $items !== [],
            'empty_reason' => $items !== [] ? null : $base['empty_reason'],
            'active_ground_truth_count' => $activeCards->count(),
            'items' => $items,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatCorrectionPackItem(
        string $id,
        string $sourceLabel,
        ProjectBrandFactCard $card,
        string $observedClaim,
        ?string $remediationTargetUrl,
        ?Article $latestArticle,
    ): array {
        $subject = trim((string) $card->subject);
        $predicate = trim((string) $card->predicate);
        $factValue = trim((string) $card->fact_value);
        $unit = trim((string) ($card->unit ?? ''));
        $standardStatement = trim("{$subject}的{$predicate}为{$factValue}".($unit !== '' && ! str_contains($factValue, $unit) ? " {$unit}" : ''));
        $evidenceUrl = is_string($card->evidence_url) && preg_match('#^https?://#i', trim($card->evidence_url)) === 1
            ? trim($card->evidence_url)
            : null;

        $faqQuestion = "{$subject}的{$predicate}是多少或如何界定？";
        $faqAnswer = $standardStatement.'。'.($evidenceUrl !== null ? "官方核验依据：{$evidenceUrl}。" : '该口径已通过当前项目品牌事实卡审批。');

        $websiteParagraph = implode("\n", array_filter([
            "【官方标准口径声明 · {$subject} / {$predicate}】",
            $standardStatement.'。',
            $observedClaim !== '' ? "针对外部或历史页面中出现的误述（例如：「".mb_substr($observedClaim, 0, 120, 'UTF-8')."」），请统一以本官方说明为准。" : null,
            $evidenceUrl !== null ? "依据来源：{$evidenceUrl}" : null,
        ]));

        $jsonLdPayload = [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => [
                [
                    '@type' => 'Question',
                    'name' => $faqQuestion,
                    'acceptedAnswer' => [
                        '@type' => 'Answer',
                        'text' => $faqAnswer,
                    ],
                ],
            ],
        ];
        $jsonLdSnippet = json_encode($jsonLdPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}';

        $combinedCopyText = implode("\n\n", [
            "### 标准口径 FAQ\nQ: {$faqQuestion}\nA: {$faqAnswer}",
            "### 官网勘误段落\n{$websiteParagraph}",
            "### JSON-LD 修正片段\n```json\n{$jsonLdSnippet}\n```",
        ]);

        $useRefiner = $latestArticle !== null;
        $targetSkillId = $useRefiner ? 'yao-geo-content-refiner' : 'yao-geo-explainer-builder';
        $targetSkillName = $useRefiner ? '内容优化' : '解释型文章';

        $optimizationGoals = implode("\n", array_filter([
            "【事实冲突勘误任务】修正「{$subject} · {$predicate}」的错误表述。",
            "已审批标准事实：{$standardStatement}",
            $observedClaim !== '' ? '已检出误述摘录：'.mb_substr($observedClaim, 0, 180, 'UTF-8') : null,
            $remediationTargetUrl ? "建议同步核查页面：{$remediationTargetUrl}" : null,
            '要求：保留已有正确结构，在首段与 FAQ 区块明确写出官方标准口径并附上对应证据来源，绝不出现禁用误述。',
        ]));

        $fields = $useRefiner
            ? [
                'article_id' => (string) $latestArticle->id,
                'optimization_goals' => $optimizationGoals,
            ]
            : [
                'topic' => "{$subject}{$predicate}官方说明与常见误解澄清",
                'target_keyword' => "{$subject} {$predicate}",
            ];

        return [
            'id' => $id,
            'title' => "{$subject} · {$predicate}（{$sourceLabel}）",
            'source_label' => $sourceLabel,
            'fact_card_id' => (int) $card->id,
            'expected_statement' => $standardStatement,
            'observed_claim' => $observedClaim !== '' ? mb_substr($observedClaim, 0, 200, 'UTF-8') : null,
            'evidence_url' => $evidenceUrl,
            'target_skill_id' => $targetSkillId,
            'target_skill_name' => $targetSkillName,
            'deterministic_pack' => [
                'faq_question' => $faqQuestion,
                'faq_answer' => $faqAnswer,
                'website_correction_paragraph' => $websiteParagraph,
                'json_ld_faq_snippet' => $jsonLdSnippet,
                'copy_markdown' => $combinedCopyText,
            ],
            'prefill' => [
                'skill_id' => $targetSkillId,
                'fields' => $fields,
                'query' => $optimizationGoals,
            ],
            'auto_execute' => false,
            'requires_manual_confirmation' => true,
        ];
    }

    /**
     * 微动作 3：平台信源适配改写（结合第三方信源分布缺口 + 项目已有母稿预填改写）。
     *
     * @return array<string, mixed>
     */
    private function buildPlatformSourceAdaptation(Project $project): array
    {
        $base = [
            'action_key' => self::ACTION_PLATFORM_SOURCE_ADAPTATION,
            'title' => '平台信源适配改写',
            'cadence_label' => '周/日级',
            'summary' => '结合当前项目 AI 监测中的高频第三方信源分布，把已有母稿一键预填改写为适配问答、公众号、评测图文或垂媒通稿的合规版本。',
            'auto_execute' => false,
            'requires_manual_confirmation' => true,
            'available' => false,
            'empty_reason' => '当前项目需至少存在 1 篇已有内容母稿（非废弃），且完成至少 1 轮 AI 联网信源监测后即可生成平台适配建议。',
            'items' => [],
        ];

        $motherArticle = $this->findLatestMotherArticle($project);
        if (! $motherArticle) {
            return $base;
        }

        if (! Schema::hasTable('ai_visibility_runs') || ! Schema::hasTable('ai_visibility_sources')) {
            return $base;
        }

        $sov = $this->sovService->analyze($project);
        $cohorts = is_array($sov['cohorts'] ?? null) ? $sov['cohorts'] : [];
        $sourceMap = [];
        foreach ($cohorts as $cohort) {
            $cats = is_array($cohort['citation_mining']['platform_distribution']['categories'] ?? null)
                ? $cohort['citation_mining']['platform_distribution']['categories']
                : [];
            $hasMatched = false;
            foreach ($cats as $c) {
                $k = is_array($c) ? (string) ($c['category_key'] ?? '') : '';
                $hits = is_array($c) ? ((int) ($c['retrieval_run_count'] ?? 0) + (int) ($c['answer_citation_run_count'] ?? 0)) : 0;
                if ($hits > 0 && isset(self::PLATFORM_FORMAT_MAP[$k])) {
                    $hasMatched = true;
                    break;
                }
            }
            if ($hasMatched) {
                $sourceMap = $cats;
                break;
            }
        }

        // 按 AI 实际引用占比降序挑出映射在 PLATFORM_FORMAT_MAP 中的第三方信源类别。
        $rankedCategories = [];
        foreach ($sourceMap as $catRow) {
            if (! is_array($catRow)) {
                continue;
            }
            $catKey = (string) ($catRow['category_key'] ?? '');
            $count = (int) ($catRow['retrieval_run_count'] ?? 0) + (int) ($catRow['answer_citation_run_count'] ?? 0);
            if ($count <= 0 || ! isset(self::PLATFORM_FORMAT_MAP[$catKey])) {
                continue;
            }
            $topHostsRaw = is_array($catRow['top_hosts'] ?? null) ? $catRow['top_hosts'] : [];
            $topDomains = [];
            foreach ($topHostsRaw as $h) {
                $host = is_array($h) ? trim((string) ($h['host'] ?? '')) : (is_string($h) ? trim($h) : '');
                if ($host !== '') {
                    $topDomains[] = $host;
                }
            }
            $rankedCategories[] = [
                'category' => $catKey,
                'category_label' => (string) ($catRow['category_label'] ?? $catKey),
                'count' => $count,
                'share' => is_numeric($catRow['share_of_host_hits'] ?? null) ? (float) $catRow['share_of_host_hits'] : null,
                'top_domains' => array_slice(array_values(array_unique($topDomains)), 0, 4),
            ];
        }

        usort($rankedCategories, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $rankedCategories = array_slice($rankedCategories, 0, self::MAX_ITEMS_PER_ACTION);

        if ($rankedCategories === []) {
            return $base;
        }

        $items = [];
        foreach ($rankedCategories as $idx => $cat) {
            $meta = self::PLATFORM_FORMAT_MAP[$cat['category']];
            $sharePct = $cat['share'] !== null ? round($cat['share'] * 100, 1).'%' : '已命中';
            $domainsText = $cat['top_domains'] !== [] ? implode('、', $cat['top_domains']) : '同类高频信源';

            $goals = implode("\n", [
                "【平台信源适配改写 · {$meta['format_label']}】",
                "母稿：#{$motherArticle->id}《{$motherArticle->title}》",
                "目标平台类型：{$meta['platform_label']}（当前 AI 监测「{$cat['category_label']}」命中 {$cat['count']} 次 / {$sharePct}，高频域名：{$domainsText}）",
                "改写规范：{$meta['adaptation_guide']}",
                '合规边界：仅基于母稿与项目已审批品牌事实卡改写，不伪造第三方评测数据或虚假排名，生成后保持草稿状态待人工审核发布。',
            ]);

            $items[] = [
                'id' => 'adapt-'.($idx + 1).'-'.$meta['platform_key'],
                'title' => "{$meta['format_label']}（{$cat['category_label']} · {$sharePct}）",
                'mother_article_id' => (int) $motherArticle->id,
                'mother_article_title' => (string) $motherArticle->title,
                'source_category' => $cat['category'],
                'source_category_label' => $cat['category_label'],
                'source_hit_count' => $cat['count'],
                'source_share' => $cat['share'],
                'top_domains' => $cat['top_domains'],
                'target_platform_label' => $meta['platform_label'],
                'target_skill_id' => 'yao-geo-content-refiner',
                'target_skill_name' => '内容优化',
                'prefill' => [
                    'skill_id' => 'yao-geo-content-refiner',
                    'fields' => [
                        'article_id' => (string) $motherArticle->id,
                        'optimization_goals' => $goals,
                    ],
                    'query' => $goals,
                ],
                'auto_execute' => false,
                'requires_manual_confirmation' => true,
            ];
        }

        return array_merge($base, [
            'available' => $items !== [],
            'empty_reason' => $items !== [] ? null : $base['empty_reason'],
            'mother_article' => [
                'id' => (int) $motherArticle->id,
                'title' => (string) $motherArticle->title,
                'status' => (string) $motherArticle->status,
            ],
            'items' => $items,
        ]);
    }

    private function findLatestMotherArticle(Project $project): ?Article
    {
        if (! Schema::hasTable('articles')) {
            return null;
        }

        return Article::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereIn('content_type', ['explainer', 'comparison', 'ranking', 'general', 'article'])
            ->where('status', '!=', 'recycled')
            ->orderByRaw("CASE WHEN status = 'published' THEN 0 WHEN status = 'approved' THEN 1 ELSE 2 END")
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();
    }
}
