<?php

namespace App\Services\Geo;

use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * M2：写作链路生效品牌事实卡与内容实体档案只读组装器（零模型费用）。
 *
 * 单点复用给：
 * - SkillRunPreparer / SkillPromptBuilder（单次、分段、兜底三条提示词路径）
 * - ContentPipelineService（generate / refine）
 * - M3 ArticleGeoQuickPolishService（轻改快改）
 *
 * 安全铁律：
 * - 严格校验当前租户与项目归属，跨租户或跨项目事实卡绝不读取、绝不注入；
 * - 仅筛选 ProjectBrandFactCard::isActiveGroundTruth($now) 为 true 的生效真值卡
 *   （显式排除 draft / needs_revalidation / archived / 无有效证据 / 已过期 / 未生效卡片）；
 * - 返回纯 JSON 可序列化标量与数组，供 SkillRelayCoordinator 固化进接力 state，杜绝中途漂移。
 */
final class ProjectWritingGroundTruthBuilder
{
    public const MAX_FACT_CARDS = 30;

    private readonly ProjectContentEntityProfileService $entityProfileService;

    public function __construct(?ProjectContentEntityProfileService $entityProfileService = null)
    {
        $this->entityProfileService = $entityProfileService ?? new ProjectContentEntityProfileService;
    }

    /**
     * 按当前租户上下文与项目 ID 安全构建写作真值快照；无租户上下文或非本租户项目返回 null。
     *
     * @return array<string, mixed>|null
     */
    public function buildForProjectId(?int $projectId, ?CarbonInterface $at = null): ?array
    {
        if ($projectId === null || $projectId <= 0) {
            return null;
        }

        $tenantId = TenantContext::id();
        if ($tenantId === null || (int) $tenantId <= 0) {
            return null;
        }

        $project = Project::query()
            ->where('tenant_id', (int) $tenantId)
            ->whereKey($projectId)
            ->first();

        if (! $project) {
            return null;
        }

        return $this->buildForProject($project, $at);
    }

    /**
     * 为指定项目组装只读写作真值快照（0 模型调用）。
     *
     * @return array<string, mixed>
     */
    public function buildForProject(Project $project, ?CarbonInterface $at = null): array
    {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }

        $checkedAt = $at !== null
            ? CarbonImmutable::instance($at)
            : CarbonImmutable::now();

        $approvedCandidates = ProjectBrandFactCard::query()
            ->where('tenant_id', (int) $project->tenant_id)
            ->where('project_id', (int) $project->id)
            ->where('review_status', ProjectBrandFactCard::REVIEW_APPROVED)
            ->get();

        $activeModels = [];
        foreach ($approvedCandidates as $card) {
            if ($card->isActiveGroundTruth($checkedAt)) {
                $activeModels[] = $card;
            }
        }

        // 稳定排序：第三方独立证据优先于品牌自报，其次按 updated_at 降序、id 降序
        usort($activeModels, static function (ProjectBrandFactCard $a, ProjectBrandFactCard $b): int {
            $tierRankA = $a->evidence_tier === ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY ? 0 : 1;
            $tierRankB = $b->evidence_tier === ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY ? 0 : 1;
            if ($tierRankA !== $tierRankB) {
                return $tierRankA <=> $tierRankB;
            }

            $timeA = $a->updated_at?->getTimestamp() ?? 0;
            $timeB = $b->updated_at?->getTimestamp() ?? 0;
            if ($timeA !== $timeB) {
                return $timeB <=> $timeA;
            }

            return (int) $b->id <=> (int) $a->id;
        });

        $selectedModels = array_slice($activeModels, 0, self::MAX_FACT_CARDS);

        $activeCards = [];
        $forbiddenClaims = [];
        $seenForbidden = [];

        foreach ($selectedModels as $card) {
            $cardForbidden = $this->cleanStringItems($card->forbidden_claims ?? []);
            foreach ($cardForbidden as $claim) {
                $folded = mb_strtolower($claim, 'UTF-8');
                if (! isset($seenForbidden[$folded])) {
                    $seenForbidden[$folded] = true;
                    $forbiddenClaims[] = $claim;
                }
            }

            $activeCards[] = [
                'id' => (int) $card->id,
                'fact_type' => (string) $card->fact_type,
                'subject' => trim((string) $card->subject),
                'predicate' => trim((string) $card->predicate),
                'fact_value' => trim((string) $card->fact_value),
                'numeric_value' => $card->numeric_value !== null ? (float) $card->numeric_value : null,
                'unit' => $card->unit !== null && trim((string) $card->unit) !== '' ? trim((string) $card->unit) : null,
                'locale' => trim((string) ($card->locale ?? 'zh-CN')) ?: 'zh-CN',
                'aliases' => $this->cleanStringItems($card->aliases ?? []),
                'forbidden_claims' => $cardForbidden,
                'evidence_tier' => (string) $card->evidence_tier,
                'evidence_url' => $card->hasEvidenceUrl() ? trim((string) $card->evidence_url) : null,
                'effective_from' => $card->effective_from?->format('Y-m-d'),
                'expires_at' => $card->expires_at?->format('Y-m-d'),
            ];
        }

        $entityProfile = $this->entityProfileService->resolve($project);
        $l1Quotes = [];
        $l2Quotes = [];

        foreach ($entityProfile['attributed_quotes'] ?? [] as $quote) {
            if (! is_array($quote)) {
                continue;
            }
            if (($quote['verification_tier'] ?? '') === ProjectContentEntityProfileService::QUOTE_TIER_L1) {
                $l1Quotes[] = $quote;
            } elseif (($quote['verification_tier'] ?? '') === ProjectContentEntityProfileService::QUOTE_TIER_L2) {
                $l2Quotes[] = $quote;
            }
        }

        $quoteSafetyTier = $l1Quotes !== []
            ? 'L1'
            : ($l2Quotes !== [] ? 'L2' : 'L3');

        $hasGroundTruth = $activeCards !== [] || ($entityProfile['configured'] ?? false) === true;

        return [
            'project_id' => (int) $project->id,
            'tenant_id' => (int) $project->tenant_id,
            'brand_name' => trim((string) ($project->brand_name ?? '')),
            'checked_at' => $checkedAt->toIso8601String(),
            'has_ground_truth' => $hasGroundTruth,
            'target_market' => (string) ($entityProfile['target_market'] ?? ProjectContentEntityProfileService::MARKET_DOMESTIC),
            'active_fact_cards' => $activeCards,
            'active_fact_card_count' => count($activeCards),
            'total_active_fact_cards' => count($activeModels),
            'forbidden_claims' => $forbiddenClaims,
            'entity_profile' => $entityProfile,
            'l1_verified_quotes' => $l1Quotes,
            'l2_pending_quotes' => $l2Quotes,
            'quote_safety_tier' => $quoteSafetyTier,
        ];
    }

    /**
     * 解析最终生效的目标市场枚举（domestic | global | bilingual）。
     *
     * @param  array<string, mixed>|null  $snapshot
     */
    public static function resolveTargetMarket(?array $snapshot, mixed $briefMarketField = null): string
    {
        if (is_string($briefMarketField)) {
            $candidate = strtolower(trim($briefMarketField));
            if (in_array($candidate, ProjectContentEntityProfileService::TARGET_MARKETS, true)) {
                return $candidate;
            }
        }

        $snapshotMarket = is_string($snapshot['target_market'] ?? null)
            ? strtolower(trim((string) $snapshot['target_market']))
            : '';
        if (in_array($snapshotMarket, ProjectContentEntityProfileService::TARGET_MARKETS, true)) {
            return $snapshotMarket;
        }

        return ProjectContentEntityProfileService::MARKET_DOMESTIC;
    }

    /**
     * 格式化项目生效品牌事实卡与内容实体真值提示词段落。
     * 空项目（既无生效事实卡也未配置内容实体档案）返回空数组，保护既有提示词无冗余噪声。
     *
     * @param  array<string, mixed>|null  $snapshot
     * @return list<string>
     */
    public static function formatGroundTruthSection(?array $snapshot): array
    {
        if (! is_array($snapshot) || ($snapshot['has_ground_truth'] ?? false) !== true) {
            return [];
        }

        $lines = [
            "\n## 项目已审批品牌事实卡（写作真值基线，严禁违背）",
            '以下事实与实体档案均来自当前项目已审批且在有效期内的真值库。凡涉及对应维度的名称、数值、单位、适用范围或官方链接，必须严格以此为准，严禁篡改、夸大或反向表述。',
        ];

        $cards = is_array($snapshot['active_fact_cards'] ?? null) ? $snapshot['active_fact_cards'] : [];
        if ($cards !== []) {
            foreach ($cards as $card) {
                if (! is_array($card)) {
                    continue;
                }
                $tierLabel = ($card['evidence_tier'] ?? '') === ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY
                    ? '第三方独立证据'
                    : '品牌已审证据';
                $factType = (string) ($card['fact_type'] ?? 'custom');
                $subject = (string) ($card['subject'] ?? '');
                $predicate = (string) ($card['predicate'] ?? '');
                $factValue = (string) ($card['fact_value'] ?? '');

                $line = sprintf('- [%s | %s] %s · %s：%s', $factType, $tierLabel, $subject, $predicate, $factValue);

                $aliases = is_array($card['aliases'] ?? null) && $card['aliases'] !== []
                    ? implode(' / ', array_map('strval', $card['aliases']))
                    : '';
                if ($aliases !== '') {
                    $line .= sprintf('（认可表述：%s）', $aliases);
                }
                if (! empty($card['expires_at'])) {
                    $line .= sprintf('（有效期至：%s）', (string) $card['expires_at']);
                }

                $lines[] = $line;
            }
        } else {
            $lines[] = '- 当前项目暂未录入已审批事实卡条目，请严格遵循下方已核实实体档案与引语白名单。';
        }

        $lines[] = "\n### 禁用误述红线";
        $forbiddenClaims = is_array($snapshot['forbidden_claims'] ?? null) ? $snapshot['forbidden_claims'] : [];
        if ($forbiddenClaims !== []) {
            foreach ($forbiddenClaims as $claim) {
                if (is_string($claim) && trim($claim) !== '') {
                    $lines[] = '- 严禁出现或暗示：'.trim($claim);
                }
            }
        } else {
            $lines[] = '- 严禁违背上述已审批事实基线的数值、适用范围与限定条件，不得将未经核实的推断写成既定事实。';
        }

        $lines[] = "\n### 已核实实体与 L1/L2 引语白名单";
        $profile = is_array($snapshot['entity_profile'] ?? null) ? $snapshot['entity_profile'] : [];

        if (! empty($profile['brand_name'])) {
            $lines[] = '- 品牌主名称：'.(string) $profile['brand_name'];
        }
        if (! empty($profile['legal_name'])) {
            $lines[] = '- 企业法定全称：'.(string) $profile['legal_name'];
        }
        if (is_array($profile['effective_alternate_names'] ?? null) && $profile['effective_alternate_names'] !== []) {
            $lines[] = '- 认可简称/英文名：'.implode('、', array_map('strval', $profile['effective_alternate_names']));
        }
        if (! empty($profile['canonical_base_url'])) {
            $lines[] = '- 官方规范基址（canonical）：'.(string) $profile['canonical_base_url'];
        }
        if (is_array($profile['official_same_as'] ?? null) && $profile['official_same_as'] !== []) {
            $lines[] = '- 官方权威主页（sameAs）：'.implode(' , ', array_map('strval', $profile['official_same_as']));
        }
        if (! empty($profile['pricing_summary'])) {
            $lines[] = '- 已核实公开价格/版本口径：'.(string) $profile['pricing_summary'];
        }
        if (is_array($profile['contact_point'] ?? null) && $profile['contact_point'] !== []) {
            $cpParts = [];
            foreach (['name' => '联系人/团队', 'role' => '职责', 'location' => '地区', 'email' => '邮箱', 'phone' => '电话', 'url' => '联系页'] as $cpKey => $cpLabel) {
                if (! empty($profile['contact_point'][$cpKey])) {
                    $cpParts[] = $cpLabel.' '.(string) $profile['contact_point'][$cpKey];
                }
            }
            if ($cpParts !== []) {
                $lines[] = '- 官方联系口径：'.implode('；', $cpParts);
            }
        }
        if (! empty($profile['target_market'])) {
            $lines[] = '- 目标市场模式：'.(string) $profile['target_market'];
        }

        $l1Quotes = is_array($snapshot['l1_verified_quotes'] ?? null) ? $snapshot['l1_verified_quotes'] : [];
        $l2Quotes = is_array($snapshot['l2_pending_quotes'] ?? null) ? $snapshot['l2_pending_quotes'] : [];

        foreach ($l1Quotes as $q) {
            if (! is_array($q)) {
                continue;
            }
            $lines[] = '- [L1_verified 已核实可直引] '.self::formatQuoteAttribution($q).'：「'.(string) ($q['quote'] ?? '').'」'
                .(! empty($q['source_url']) ? '（来源：'.(string) $q['source_url'].'）' : '');
        }

        foreach ($l2Quotes as $q) {
            if (! is_array($q)) {
                continue;
            }
            $lines[] = '- [L2_draft_pending_confirm 待确认引语（引用时必须保留“待确认”标注，不得升级为已核实事实）] '
                .self::formatQuoteAttribution($q).'：「'.(string) ($q['quote'] ?? '').'」';
        }

        if ($l1Quotes === [] && $l2Quotes === []) {
            $lines[] = '- 引语白名单状态：L3（当前未配置任何可用具名引语）——正文严禁编造“某专家/某客户/某企业 CTO 表示”等虚构或匿名发言人引语，如需补充证言仅可在文末待补充清单列记。';
        }

        return $lines;
    }

    /**
     * 格式化公共 GEO 实证写作与反幻觉纪律（覆盖 explainer / comparison / ranking / content-refiner 及轻改链路）。
     *
     * @param  array<string, mixed>|null  $snapshot
     * @return list<string>
     */
    public static function formatEmpiricalWritingDisciplineSection(string $targetMarket = 'domestic', ?array $snapshot = null): array
    {
        $resolvedMarket = self::resolveTargetMarket($snapshot, $targetMarket);

        $marketRule = match ($resolvedMarket) {
            ProjectContentEntityProfileService::MARKET_GLOBAL => '4. **目标市场口径适配（global 出海英文模式）**：正文与元数据按英文词数与海外生成式检索阈值组织（标题 `40–64 chars`、Meta Description `120–155 chars`、H2/H3 分段间隔 `150–250 words`、单段宜 `25–120 words`），采用自然专业的英文表达，适配 ChatGPT Search、Perplexity、Google AI Overviews、Claude 等海外主流平台的引用与结构化抽取习惯。',
            ProjectContentEntityProfileService::MARKET_BILINGUAL => '4. **目标市场口径适配（bilingual 中英双语模式）**：核心实体、术语与关键结论提供中英双语锚点对齐（中文标题 `20–32` 字 / H2 间隔 `200–300` 字；英文对照遵循 `40–64 chars` 标题 / `150–250 words` 间隔），兼顾国内主流 AI 搜索与 ChatGPT Search、Perplexity、Google AI Overviews、Claude 的跨语种实体抽取。',
            default => '4. **目标市场口径适配（domestic 国内中文模式）**：遵循中文阅读与抽取阈值（标题 `20–32` 个中文字、Meta 摘要 `70–120` 字、H2/H3 分段间隔 `200–300` 中文字、单段宜 `25–200` 字），适配豆包、DeepSeek、通义千问、Kimi、腾讯元宝等国内主流 AI 搜索引用习惯。',
        };

        return [
            "\n### 通用 GEO 实证写作与反幻觉纪律",
            '1. **零虚构数字二次提炼法**：缺少已核实的外部统计数据时，只允许从用户本次提交资料、知识库与生效品牌事实卡中二次提炼 4 类内生可核验数字（①成本/门槛条件、②功能或能力项数、③适用场景数、④实施步骤数），严禁编造行业百分比、提升幅度、市场份额或无来源年份统计。',
            '2. **具名引语三级安全阀（L1/L2/L3）**：正文仅可直接引用白名单内 `L1_verified` 已核实具名引语原文（不得篡改发言人、头衔与核心数字）；`L2_draft_pending_confirm` 引语必须保留「待确认」标注；当白名单为空（L3 状态）时，正文严禁编造“某专家/某客户/某 CTO 表示”等虚构或匿名发言人引语，仅可在补充建议中列为待采集项。',
            '3. **结构与可抽取度约束**：首屏前 1–2 段直接给出清晰定义或核心结论；采用问句式或意图明确的 H2/H3 切分并合理配置对比表格与有序步骤；全篇 **FAQ 字数占比 <= 25%**（防止纯问答堆砌掉权）；严禁使用模糊绝对化宣传词（如“行业领先/全网最强/唯一选择/100%保证/world-class/revolutionary/best-in-class”）及否定转向句式（如“不是…而是… / 并非…而是… / 不只是…而是…”）。',
            $marketRule,
        ];
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    private static function formatQuoteAttribution(array $quote): string
    {
        $parts = [];
        if (! empty($quote['speaker'])) {
            $parts[] = trim((string) $quote['speaker']);
        }
        if (! empty($quote['role'])) {
            $parts[] = trim((string) $quote['role']);
        }
        if (! empty($quote['organization'])) {
            $parts[] = trim((string) $quote['organization']);
        }

        return implode(' / ', $parts);
    }

    /**
     * @return list<string>
     */
    private function cleanStringItems(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (is_string($item) || is_numeric($item)) {
                $trimmed = trim((string) $item);
                if ($trimmed !== '') {
                    $out[] = $trimmed;
                }
            }
        }

        return $out;
    }
}
