<?php

namespace App\Services\SkillAgent;

use App\Services\Content\ArticleGeoReadinessAnalyzer;
use App\Services\Content\TitleGeoEvaluator;
use App\Services\DTOs\SkillBrief;
use App\Support\TenantContext;

/**
 * 交付内容组装（计划 §7 第 3 步：把 SkillAgentRunnerService 按职责拆小，「渲染/交付」这一块）。
 *
 * 模型产出之后、交给渲染脚本与文章库之前的那几件纯准备工作：
 *   prepareStructuredInput()  —— 补齐品牌字段、全景审计补齐全景输入、注入表头唯一权威；
 *   publishableArticleContent() —— 把 explainer 的结构化输出拼成可发布正文（标题 + 分节）；
 *   withPublishableChecks()   —— 给质量报告加上"正文 2000–4000 字"与"与审查一致"两条检查；
 *   assembleMarkdownReport()  —— 按谱的顺序把各节正文拼成一份报告，没写完的节要显式标注。
 *
 * 依赖：RenderSchemaRegistry（表头唯一权威）、PanoramaReportInputBuilder（全景输入补齐）。
 * 行为由 tests/Feature/SkillDeliveryAssemblerTest.php 的指纹与断言冻结。
 */
class SkillDeliveryAssembler
{
    private readonly RenderSchemaRegistry $renderSchemaRegistry;

    private readonly PanoramaReportInputBuilder $panoramaReportInputBuilder;

    public function __construct(
        ?RenderSchemaRegistry $renderSchemaRegistry = null,
        ?PanoramaReportInputBuilder $panoramaReportInputBuilder = null,
    ) {
        // ⚠️ 不要写成 promoted readonly 再在构造函数里赋值 —— 那会报
        //    "Cannot modify readonly property"（本桶第一版就是这么写错的，6 条断言当场红）。
        $this->renderSchemaRegistry = $renderSchemaRegistry ?? new RenderSchemaRegistry;
        $this->panoramaReportInputBuilder = $panoramaReportInputBuilder ?? new PanoramaReportInputBuilder;
    }

    /**
     * 把各节正文拼成一份报告。
     *
     * 按谱的顺序拼，不按写完的顺序 —— 补跑会打乱完成顺序，但章节顺序必须是固定的。
     */
    public function assembleMarkdownReport(array $specs, array $merged, array $partials = []): string
    {
        $parts = [];

        foreach ($specs as $spec) {
            $field = $spec['fields'][0] ?? null;
            $text = $field !== null ? trim((string) ($merged[$field] ?? '')) : '';
            if ($text !== '') {
                $parts[] = $text;

                continue;
            }

            // 这一节没写成。有半截就附上并标清楚，没有就整节跳过 ——
            // 绝不能不加标记地混进去，那会让客户以为这节本来就这么短。
            $partial = trim((string) ($partials[$spec['key'] ?? ''] ?? ''));
            if ($partial !== '') {
                $parts[] = "> ⚠️ 「{$spec['label']}」这一节没有写完，以下是已经写出来的部分。\n\n".$partial;
            }
        }

        return implode("\n\n", $parts);
    }

    /**
     * 将品牌信息注入到 JSON 数据中（渲染脚本可能需要）
     */
    public static function sanitizeResultTextDates(string $content, string $skillId, ?string $today = null): string
    {
        if ($content === '' || ! str_contains($content, 'analysis_date')) {
            return $content;
        }
        $replacement = $skillId === 'yao-geo-intent-miner'
            ? ''
            : ($today ?? now()->format('Y-m-d'));

        return preg_replace(
            '/("analysis_date"\s*:\s*)"[^"]*"/u',
            '$1"'.$replacement.'"',
            $content,
        ) ?? $content;
    }

    public function enrichWithBrandInfo(array $data, SkillBrief $brief): array
    {
        $brandName = $brief->field('brand_name', '');
        $brandUrl = $brief->field('brand_url', '');

        // 填充常见的品牌相关字段
        if ($brandName) {
            $data['brand_name'] = $data['brand_name'] ?? $brandName;
            $data['brand'] = $data['brand'] ?? $brandName;
        }
        if ($brandUrl) {
            $data['brand_url'] = $data['brand_url'] ?? $brandUrl;
            $data['website'] = $data['website'] ?? $brandUrl;
        }

        // 生成日期必须来自实际执行时间，不能沿用示例 JSON 或模型知识里的旧日期。
        $data['generated_at'] = now()->toISOString();
        $data['report_date'] = now()->format('Y-m-d');
        if ($brief->skillId === 'yao-geo-intent-miner') {
            // This field used to carry a date copied from the model template.
            // No sampling timestamp was recorded by this pipeline.
            $data['analysis_date'] = '';
            $data['sampling_date'] = null;
        } elseif (array_key_exists('analysis_date', $data)) {
            $data['analysis_date'] = now()->format('Y-m-d');
        }

        return $data;
    }

    /**
     * 渲染前统一整理结构化输入。
     *
     * 全景诊断的 Python 模板需要 15 个表格区域。真实模型或 mock provider
     * 有时只返回 summary / score / quick_wins 这类薄 JSON；这里用项目资料补成
     * 可读、可下载的 report_input，避免生成只有章节没有内容的空报告。
     */
    public function prepareStructuredInput(array $data, SkillBrief $brief): array
    {
        $data = $this->enrichWithBrandInfo($data, $brief);

        if ($brief->skillId === 'yao-geo-intent-miner') {
            $data = $this->reconcileIntentReport($data);
        }

        if ($brief->skillId === 'yao-geo-title-optimizer' && is_array($data['title_candidates'] ?? null)) {
            foreach ($data['title_candidates'] as $index => &$candidate) {
                if (is_array($candidate)) {
                    $id = $candidate['id'] ?? null;
                    $candidate['id'] = is_string($id) ? trim($id) : $id;
                    if ($candidate['id'] === null || $candidate['id'] === '') {
                        $candidate['id'] = 'T'.($index + 1);
                    }
                }
            }
            unset($candidate);

            $tenantId = TenantContext::id() ? (int) TenantContext::id() : null;
            $projectId = $brief->projectId > 0 ? $brief->projectId : null;
            $brandName = trim((string) ($data['brand_name'] ?? data_get($data, 'project.name') ?? $brief->field('brand_name', '')));

            $titlePackages = (new TitleGeoEvaluator)->buildPackages(
                array_values(array_filter($data['title_candidates'], 'is_array')),
                [
                    'tenant_id' => $tenantId,
                    'project_id' => $projectId,
                    'brand_name' => $brandName,
                ],
            );

            $evalById = [];
            foreach ($titlePackages as $pkg) {
                $evalById[$pkg['id']] = $pkg['geo_eval'];
            }
            foreach ($data['title_candidates'] as &$candidate) {
                if (is_array($candidate) && isset($candidate['id'], $evalById[$candidate['id']])) {
                    $candidate['geo_eval'] = $evalById[$candidate['id']];
                }
            }
            unset($candidate);

            $data['title_packages'] = $titlePackages;
            $data['packages'] = $titlePackages;
        }

        if (str_contains($brief->skillId, 'panorama-audit')) {
            $data = $this->panoramaReportInputBuilder->complete($data, $brief);
        }

        // EXEC-07 B4: 表头唯一权威注入 payload。
        // 只登记该报告里真实存在的表（array_intersect_key 以 $data 的键为准），
        // 不存在的键不写，避免前端渲染空表。Python 渲染脚本忽略该键（无严格 schema 校验）。
        $headers = $this->renderSchemaRegistry->tableHeaders($brief->skillId);
        if ($headers !== [] && is_array($data)) {
            $data['table_headers'] = array_intersect_key($headers, $data);
        }

        if (str_contains($brief->skillId, 'explainer-builder')) {
            // 渲染器用这些原始输入判断数字是否由用户明确提供；该字段只作审计和
            // 事实核验，不参与报告章节，也不会增加模型调用。
            $data['_user_provided_facts'] = $brief->auditableInputData();
            // 先补齐正文，再由渲染器统一改写和检查。覆盖模型同名字段，正文仍由正式结构决定。
            $data['publishable_article_markdown'] = $this->publishableArticleContent($brief->skillId, $data, '');
        }

        return $data;
    }

    private function reconcileIntentReport(array $data): array
    {
        $verified = is_array($data['question_bank'] ?? null) && array_is_list($data['question_bank'])
            && count(array_filter($data['question_bank'], 'is_array')) === count($data['question_bank']);
        $total = $verified ? count($data['question_bank']) : null;
        $p0 = $verified ? count(array_filter($data['question_bank'], static fn ($row): bool => is_array($row)
            && strtoupper(trim((string) ($row['priority'] ?? ''))) === 'P0')) : null;
        $data['report_integrity'] = $verified
            ? ['status' => 'verified', 'question_count' => $total, 'p0_count' => $p0,
                'basis' => 'complete_question_bank']
            : ['status' => 'pending', 'reason' => 'question_bank_unavailable'];
        $correctSummary = static function (string $text) use ($verified, $total, $p0): string {
            $text = preg_replace('/(?:共|总计|累计|形成|生成|产出|覆盖)\s*\d+\s*条(?:用户)?问题/u',
                $verified ? "共 {$total} 条问题（按完整清单核对）" : '问题总数待校验', $text);
            $text = preg_replace('/P0\s*(?:优先(?:级|意图)?)?\s*[：:]?\s*\d+\s*条/ui',
                $verified ? "P0 {$p0} 条（按完整清单核对）" : 'P0 数量待校验', $text);

            return str_replace('研究覆盖', '计划监测', $text);
        };
        foreach (['analysis_summary', 'summary', 'executive_summary', 'conclusion', 'subtitle'] as $key) {
            if (is_string($data[$key] ?? null)) {
                $data[$key] = $correctSummary($data[$key]);
            }
        }
        if (is_array($data['summary_cards'] ?? null)) {
            foreach ($data['summary_cards'] as &$card) {
                if (! is_array($card)) {
                    continue;
                }
                $label = (string) ($card['label'] ?? $card['key'] ?? '');
                if (preg_match('/P0/i', $label)) {
                    $card['value'] = $verified ? $p0.' 条' : '待校验';
                    $card['note'] = $verified ? '按完整问题清单核对' : '完整问题清单待校验';
                } elseif (preg_match('/(?:问题|意图).*(?:总数|数量|清单|规模)/u', $label)) {
                    $card['value'] = $verified ? $total.' 条' : '待校验';
                    $card['note'] = $verified ? '按完整问题清单核对' : '完整问题清单待校验';
                }
            }
            unset($card);
        }
        if (is_array($data['sections'] ?? null)) {
            foreach ($data['sections'] as &$section) {
                if (! is_array($section) || ! preg_match('/摘要|速览|概览|结论/u', (string) ($section['title'] ?? ''))
                    || ! is_array($section['paragraphs'] ?? null)) {
                    continue;
                }
                foreach ($section['paragraphs'] as &$paragraph) {
                    if (! is_string($paragraph)) {
                        continue;
                    }
                    $paragraph = $correctSummary($paragraph);
                }
                unset($paragraph);
            }
            unset($section);
        }
        if (is_array($data['ai_sampling_plan'] ?? null)) {
            foreach ($data['ai_sampling_plan'] as &$row) {
                if (is_array($row) && empty($row['observed_at'])) {
                    $row['status'] = '计划监测，尚未采样';
                }
            }
            unset($row);
        }

        return $data;
    }

    /**
     * 报告和文章是两件交付物。解释型技能的渲染 Markdown 包含研究矩阵、发布检查等
     * 编辑资料；文章库只保存 article_sections 里的正文，避免把整份报告当成文章发布。
     */
    public function publishableArticleContent(string $skillId, array $structured, string $fallback): string
    {
        if ($skillId === 'yao-geo-content-refiner') {
            $sections = $structured['refined_article'] ?? null;
            if (! is_array($sections) || $sections === []) {
                return '';
            }
            $lines = [];
            foreach ($sections as $section) {
                if (! is_array($section) || ! is_string($section['heading'] ?? null)
                    || trim($section['heading']) === '' || ! is_array($section['paragraphs'] ?? null)
                    || $section['paragraphs'] === []) {
                    return '';
                }
                $paragraphs = [];
                foreach ($section['paragraphs'] as $paragraph) {
                    if (! is_string($paragraph) || trim($paragraph) === '') {
                        return '';
                    }
                    $paragraphs[] = trim($paragraph);
                }
                $lines[] = ($lines === [] ? '# ' : '## ').trim($section['heading']);
                $lines[] = implode("\n\n", $paragraphs);
            }

            return implode("\n\n", $lines)."\n";
        }

        if (str_contains($skillId, 'comparison-builder') || str_contains($skillId, 'ranking-article-builder')) {
            return $this->extractComparisonOrRankingPublishableBody($structured, $fallback);
        }

        if (! str_contains($skillId, 'explainer-builder')) {
            return $fallback;
        }

        $title = trim((string) ($structured['title'] ?? ''));
        $sections = $structured['article_sections'] ?? null;
        if ($title === '' || ! is_array($sections) || $sections === []) {
            return $fallback;
        }

        $lines = ['# '.$title];
        $lead = trim((string) ($structured['core_answer'] ?? ''));
        if ($lead !== '') {
            $lines[] = '';
            $lines[] = $lead;
        }

        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }
            $heading = trim((string) ($section['heading'] ?? $section['title'] ?? ''));
            $paragraphs = $section['paragraphs'] ?? $section['body'] ?? $section['content'] ?? [];
            if (is_string($paragraphs)) {
                $paragraphs = [$paragraphs];
            }
            if ($heading === '' || ! is_array($paragraphs)) {
                continue;
            }
            $cleanParagraphs = array_values(array_filter(array_map(
                static fn ($paragraph): string => trim(is_scalar($paragraph) ? (string) $paragraph : ''),
                $paragraphs,
            )));
            if ($cleanParagraphs === []) {
                continue;
            }
            $lines[] = '';
            $lines[] = '## '.$heading;
            foreach ($cleanParagraphs as $paragraph) {
                $lines[] = '';
                $lines[] = $paragraph;
            }
        }

        // 旧执行里有一批 article_sections 只达到渲染器的 1400 字底线，却没有达到
        // 技能卡承诺的 2000 字。已经生成好的 steps 是同一次模型调用的结果：正文不足时
        // 把它整理成可发布的检查清单，补足交付物，但不再调用模型、也不产生第二次扣点。
        $bodyChars = mb_strlen(preg_replace('/\s+/u', '', implode("\n", $lines)) ?? '');
        $steps = $structured['steps'] ?? [];
        if ($bodyChars < RenderSchemaRegistry::EXPLAINER_PUBLISHABLE_MIN_CHARS && is_array($steps) && $steps !== []) {
            $stepLines = [];
            foreach ($steps as $index => $step) {
                if (! is_array($step)) {
                    continue;
                }
                $stepTitle = trim((string) ($step['title'] ?? ''));
                $action = trim((string) ($step['action'] ?? ''));
                $check = trim((string) ($step['check'] ?? ''));
                if ($stepTitle === '' || $action === '') {
                    continue;
                }
                $item = ($index + 1).'. **'.$stepTitle.'**：'.$action;
                if ($check !== '') {
                    $item .= ' 检查点：'.$check;
                }
                $stepLines[] = $item;
            }
            if ($stepLines !== []) {
                $lines[] = '';
                $lines[] = '## 实施检查清单';
                foreach ($stepLines as $item) {
                    $lines[] = '';
                    $lines[] = $item;
                }
            }
        }

        return count($lines) > 1 ? implode("\n", $lines)."\n" : $fallback;
    }

    /** @return list<string> */
    public function titleDeliveryIssues(array $data, ?RenderResult $renderResult): array
    {
        $issues = [];
        $candidates = $data['title_candidates'] ?? null;
        if (! is_array($candidates) || count($candidates) < 5 || count($candidates) > 8) {
            $issues[] = '候选标题必须为 5–8 个';
        } else {
            $ids = [];
            foreach ($candidates as $candidate) {
                if (! is_array($candidate) || ! is_string($candidate['id'] ?? null)
                    || trim($candidate['id']) === '' || ! is_string($candidate['title'] ?? null)
                    || trim($candidate['title']) === '') {
                    $issues[] = '候选标题缺少 ID 或标题';

                    continue;
                }
                $ids[] = trim($candidate['id']);
                $scores = $candidate['scores'] ?? null;
                foreach (['intent_match', 'entity_clarity', 'differentiation', 'citation_potential', 'compliance', 'freshness'] as $key) {
                    if (! is_array($scores) || ! isset($scores[$key]) || ! is_int($scores[$key]) && ! is_float($scores[$key])
                        || $scores[$key] < 0 || $scores[$key] > 5) {
                        $issues[] = '候选标题评分须为 0–5 的数字';
                        break;
                    }
                }
            }
            if (count($ids) !== count(array_unique($ids))) {
                $issues[] = '候选标题 ID 重复';
            }
            if (! in_array($data['recommended_id'] ?? null, $ids, true)) {
                $issues[] = '推荐 ID 未指向候选标题';
            }
        }
        if (! is_string($data['recommendation'] ?? null) || trim($data['recommendation']) === '') {
            $issues[] = '缺少推荐理由';
        }
        if (! is_array($data['usage_advice'] ?? null) || $data['usage_advice'] === []) {
            $issues[] = '缺少使用建议';
        }
        if (! $renderResult?->success) {
            $issues[] = '标题报告渲染失败';
        } else {
            foreach (['markdown', 'html', 'docx', 'pdf', 'quality-report'] as $format) {
                if (! isset($renderResult->renderedPaths[$format])) {
                    $issues[] = "缺少 {$format} 文件";
                }
            }
            if (($renderResult->qualityReport['passed'] ?? false) !== true) {
                $issues[] = '标题报告质量检查未通过';
            }
        }

        return array_values(array_unique($issues));
    }

    public function coreAnswerCheck(array $structured, ?string $markdownFallback = null): array
    {
        $answer = $structured['core_answer'] ?? null;
        if ((! is_string($answer) || trim($answer) === '') && $structured === [] && is_string($markdownFallback) && trim($markdownFallback) !== '') {
            $answer = $this->extractMarkdownCoreAnswer($markdownFallback);
        }
        $chars = is_string($answer) ? mb_strlen(preg_replace('/\s+/u', '', $answer) ?? '') : 0;
        $min = RenderSchemaRegistry::EXPLAINER_CORE_ANSWER_MIN_CHARS;
        $max = RenderSchemaRegistry::EXPLAINER_CORE_ANSWER_MAX_CHARS;

        return [
            'name' => 'core_answer_80_to_120_chars',
            'passed' => $chars >= $min && $chars <= $max,
            'chars' => $chars,
            'minimum' => $min,
            'maximum' => $max,
        ];
    }

    private function extractMarkdownCoreAnswer(string $markdown): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($markdown));
        if ($normalized === '') {
            return '';
        }

        // 1. Prefer an explicit "核心回答 / 一句话回答 / 直接结论" section if present.
        if (preg_match('/^#{2,3}\s*(?:核心回答|一句话回答|直接结论)\s*\n+([^\n#][\s\S]*?)(?:\n\s*\n|\n#|\z)/um', $normalized, $m) === 1) {
            return $this->stripInlineMarkdown($m[1]);
        }

        // 2. Otherwise inspect the first non-heading prose paragraph after an optional H1 title.
        $blocks = preg_split('/\n\s*\n+/u', $normalized) ?: [];
        foreach ($blocks as $block) {
            $trimmed = trim($block);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || str_starts_with($trimmed, '---') || str_starts_with($trimmed, '```')) {
                continue;
            }
            if (preg_match('/^>\s*/u', $trimmed) === 1) {
                $trimmed = preg_replace('/^>\s*/um', '', $trimmed) ?? $trimmed;
            }

            return $this->stripInlineMarkdown($trimmed);
        }

        return '';
    }

    private function stripInlineMarkdown(string $text): string
    {
        $clean = preg_replace('/\[([^\]]+)\]\([^)]+\)/u', '$1', $text) ?? $text;
        $clean = preg_replace('/[*_`~]+/u', '', $clean) ?? $clean;

        return trim($clean);
    }

    public function publishableLengthCheck(string $content): array
    {
        $chars = mb_strlen(preg_replace('/\s+/u', '', $content) ?? '');
        $min = RenderSchemaRegistry::EXPLAINER_PUBLISHABLE_MIN_CHARS;
        $max = RenderSchemaRegistry::EXPLAINER_PUBLISHABLE_MAX_CHARS;

        return [
            'name' => 'publishable_article_2000_to_4000_chars',
            'passed' => $chars >= $min && $chars <= $max,
            'chars' => $chars,
            'minimum' => $min,
            'maximum' => $max,
        ];
    }

    public function withPublishableChecks(array $report, string $skillId, string $content, ?array $structured = null): array
    {
        if (! str_contains($skillId, 'explainer-builder')) {
            return $report;
        }

        $check = $this->publishableLengthCheck($content);
        $reviewCheck = [
            'name' => 'publishable_article_matches_review',
            'passed' => is_string($report['publishable_article_sha256'] ?? null)
                && hash_equals($report['publishable_article_sha256'], hash('sha256', $content)),
        ];
        $coreCheck = $structured === null ? null : $this->coreAnswerCheck($structured, $content);
        $replacedChecks = [$check['name'], $reviewCheck['name'], 'core_answer_80_to_120_chars'];
        $originalChecks = is_array($report['checks'] ?? null) ? $report['checks'] : [];
        $hasFailedCheck = in_array(false, array_map(
            static fn ($existing): bool => (bool) ($existing['passed'] ?? false),
            $originalChecks,
        ), true);
        $unrepresentedFailure = ($report['passed'] ?? true) === false && ! $hasFailedCheck;
        $checks = array_values(array_filter(
            $originalChecks,
            static fn ($existing): bool => ! is_array($existing)
                || ! in_array($existing['name'] ?? '', $replacedChecks, true),
        ));
        $checks[] = $check;
        $checks[] = $reviewCheck;
        if ($coreCheck !== null) {
            $checks[] = $coreCheck;
        }
        $report['checks'] = $checks;
        $report['passed'] = ! $unrepresentedFailure && ! in_array(false, array_map(
            static fn ($existing): bool => (bool) ($existing['passed'] ?? false),
            $checks,
        ), true);
        $issues = array_values(array_filter(
            is_array($report['issues'] ?? null) ? $report['issues'] : [],
            static fn ($issue): bool => ! in_array($issue, $replacedChecks, true),
        ));
        foreach ($checks as $existing) {
            if (is_array($existing) && ! ($existing['passed'] ?? false) && isset($existing['name'])) {
                $issues[] = $existing['name'];
            }
        }
        $report['issues'] = array_values(array_unique($issues));
        $report['next_action'] = $report['passed'] ? '可交付' : '修复后重新检查';

        return $report;
    }

    /**
     * 在内容生产类技能的质量报告上附挂零费用只读 geo_readiness 诊断摘要。
     * 严守门禁边界：不修改 passed / blocking / score / checks / issues。
     *
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>|null  $structured
     * @return array<string, mixed>
     */
    public function withGeoReadinessSummary(
        array $report,
        string $skillId,
        string $publishableContent,
        ?array $structured = null,
    ): array {
        if (! SkillPromptBuilder::isEmpiricalWritingSkill($skillId)) {
            return $report;
        }

        $trimmed = trim($publishableContent);
        if ($trimmed === '') {
            return $report;
        }

        $title = is_array($structured) && is_string($structured['title'] ?? null)
            ? trim($structured['title'])
            : '';

        $analysis = (new ArticleGeoReadinessAnalyzer)->analyze($trimmed, [
            'fmt' => 'markdown',
            'title' => $title,
        ]);

        $report['geo_readiness'] = [
            'read_only' => true,
            'overall_score' => $analysis['overall_score'] ?? 0,
            'grade' => $analysis['grade'] ?? 'D',
            'detected_lang' => $analysis['detected_lang'] ?? 'zh',
            'dimensions' => $analysis['dimensions'] ?? [],
            'direct_ready_rate_pct' => $analysis['paragraph_readiness']['direct_ready_rate_pct'] ?? 0,
            'evidence_blocks_completed' => $analysis['evidence_blocks']['completed_count'] ?? 0,
            'evidence_blocks_total' => 8,
            'evidence_blocks' => $analysis['evidence_blocks'] ?? [],
            'top_issues' => array_slice(is_array($analysis['issues'] ?? null) ? $analysis['issues'] : [], 0, 5),
        ];

        return $report;
    }

    /**
     * 为对比型与榜单型文章技能提取可发布正文（剥离两段式研究依据/参考来源/自检附录；无标记时安全回退原全文）。
     *
     * @param  array<string, mixed>  $structured
     */
    private function extractComparisonOrRankingPublishableBody(array $structured, string $fallback): string
    {
        foreach (['publishable_article', 'publishable_article_markdown', 'article_markdown'] as $key) {
            $candidate = is_string($structured[$key] ?? null) ? trim($structured[$key]) : '';
            if ($candidate !== '') {
                return $this->stripTwoStageEditorialAppendix($candidate, preserveTrailingNewline: true);
            }
        }

        $trimmedFallback = ltrim($fallback);
        $fallbackLooksLikeRawJson = $trimmedFallback === '' || str_starts_with($trimmedFallback, '{');
        $sections = $structured['article_sections'] ?? $structured['sections'] ?? null;
        $title = trim((string) ($structured['title'] ?? ''));

        if ($fallbackLooksLikeRawJson && $title !== '' && is_array($sections) && $sections !== []) {
            $indexedSections = array_values(array_filter($sections, 'is_array'));
            $sectionHeadings = array_map(
                static fn (array $sec): string => trim((string) ($sec['heading'] ?? $sec['title'] ?? '')),
                $indexedSections,
            );

            $lines = ['# '.$title];
            foreach ($indexedSections as $idx => $section) {
                $heading = $sectionHeadings[$idx];
                if ($heading === '') {
                    continue;
                }

                $hasSubsequentSubstantive = false;
                for ($j = $idx + 1, $total = count($sectionHeadings); $j < $total; $j++) {
                    if ($sectionHeadings[$j] !== '' && $this->classifyEditorialAppendixHeading($sectionHeadings[$j]) === 'none') {
                        $hasSubsequentSubstantive = true;
                        break;
                    }
                }

                if ($this->isEditorialAppendixHeading($heading, $hasSubsequentSubstantive)) {
                    continue;
                }

                $paragraphs = $section['paragraphs'] ?? $section['body'] ?? $section['content'] ?? [];
                if (is_string($paragraphs)) {
                    $paragraphs = [$paragraphs];
                }
                if (! is_array($paragraphs)) {
                    continue;
                }
                $cleanParagraphs = array_values(array_filter(array_map(
                    static fn ($p): string => trim(is_scalar($p) ? (string) $p : ''),
                    $paragraphs,
                )));
                if ($cleanParagraphs === []) {
                    continue;
                }
                $lines[] = '';
                $lines[] = '## '.$heading;
                foreach ($cleanParagraphs as $paragraph) {
                    $lines[] = '';
                    $lines[] = $paragraph;
                }
            }

            if (count($lines) > 1) {
                return implode("\n", $lines)."\n";
            }
        }

        return $this->stripTwoStageEditorialAppendix($fallback, preserveTrailingNewline: false);
    }

    /**
     * 剥离两段式 Markdown 中的前置「第一部分：内容主体」包装行及尾部「补充说明/参考来源/研究依据/自检」附录。
     * 严守三条防误伤边界：
     * 1) 逐行追踪 ``` / ~~~ 代码围栏，围栏内任何标题一律忽略；
     * 2) 加粗标题仅识别独立闭合整行（**标题**），绝不误伤行内加粗导语（如 "**补充说明**：..."）；
     * 3) 前中部「研究方法与评估维度 / 研究方法论」若未带第二部分/Part 2/附录、未搭配参考来源/证据边界/理论对齐，
     *    且其后仍有实质非附录二级标题，绝不截断。
     */
    private function stripTwoStageEditorialAppendix(string $markdown, bool $preserveTrailingNewline): string
    {
        if (trim($markdown) === '') {
            return $markdown;
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $markdown);
        $strippedStageWrapper = false;

        // 移除首行可选的第一段编辑包装标题（仅在非代码围栏首部生效）
        $stageOneWrapperPattern = '/^\s*#{1,3}\s*(?:(?:第一部分|第一阶段|Part\s*1|Stage\s*1)\s*[:：·\-—]?\s*)?(?:内容主体|可发布正文|文章主体|文章正文)\s*\n+/iu';
        if (preg_match($stageOneWrapperPattern, $normalized) === 1) {
            $normalized = preg_replace($stageOneWrapperPattern, '', $normalized, 1) ?? $normalized;
            $strippedStageWrapper = true;
        }

        $lines = explode("\n", $normalized);
        $inFence = false;
        $fenceChar = '';
        $fenceLen = 0;
        $byteOffset = 0;

        /** @var list<array{line_index: int, byte_offset: int, level: int, text: string, class: string}> $headings */
        $headings = [];

        foreach ($lines as $lineIdx => $line) {
            $lineByteLen = strlen($line) + 1;

            if (! $inFence) {
                if (preg_match('/^\s*(`{3,}|~{3,})/', $line, $fm) === 1) {
                    $inFence = true;
                    $fenceChar = $fm[1][0];
                    $fenceLen = strlen($fm[1]);
                    $byteOffset += $lineByteLen;

                    continue;
                }
            } else {
                $closePattern = '/^\s*'.preg_quote($fenceChar, '/').'{'.$fenceLen.',}\s*$/';
                if (preg_match($closePattern, $line) === 1) {
                    $inFence = false;
                    $fenceChar = '';
                    $fenceLen = 0;
                }
                $byteOffset += $lineByteLen;

                continue;
            }

            $parsedHeading = $this->extractStandaloneHeadingLine($line);
            if ($parsedHeading !== null) {
                $headings[] = [
                    'line_index' => $lineIdx,
                    'byte_offset' => $byteOffset,
                    'level' => $parsedHeading['level'],
                    'text' => $parsedHeading['text'],
                    'class' => $this->classifyEditorialAppendixHeading($parsedHeading['text']),
                ];
            }

            $byteOffset += $lineByteLen;
        }

        $headingCount = count($headings);
        for ($i = 0; $i < $headingCount; $i++) {
            $candidate = $headings[$i];
            if ($candidate['class'] === 'none') {
                continue;
            }

            if ($candidate['class'] === 'trailing_only') {
                $hasLaterSubstantiveHeading = false;
                for ($j = $i + 1; $j < $headingCount; $j++) {
                    if ($headings[$j]['level'] <= 2 && $headings[$j]['class'] === 'none') {
                        $hasLaterSubstantiveHeading = true;
                        break;
                    }
                }
                if ($hasLaterSubstantiveHeading) {
                    continue;
                }
            }

            $prefix = substr($normalized, 0, $candidate['byte_offset']);
            $compactChars = mb_strlen(preg_replace('/\s+/u', '', $prefix) ?? '', 'UTF-8');
            if ($compactChars >= 80) {
                // 同时清理紧贴附录标题上方的分隔线 --- / *** / ___
                $cleaned = preg_replace('/(?:\n\s*(?:-{3,}|\*{3,}|_{3,})\s*)+\z/u', '', rtrim($prefix)) ?? rtrim($prefix);

                return rtrim($cleaned)."\n";
            }
        }

        if ($strippedStageWrapper) {
            return $preserveTrailingNewline ? rtrim($normalized)."\n" : ltrim($normalized);
        }

        return $markdown;
    }

    /**
     * 识别独立成行的 Markdown ATX 标题或独立闭合加粗标题行（拒绝 "**补充说明**：正文..." 这类行内加粗导语）。
     *
     * @return array{level: int, text: string}|null
     */
    private function extractStandaloneHeadingLine(string $line): ?array
    {
        if (preg_match('/^\s*(#{1,4})\s+(.+?)\s*#*\s*$/u', $line, $m) === 1) {
            $text = trim($m[2]);

            return $text !== '' ? ['level' => strlen($m[1]), 'text' => $text] : null;
        }

        if (preg_match('/^\s*\*{2}\s*([^*\n]+?)\s*\*{2}\s*$/u', $line, $m) === 1) {
            $text = trim($m[1]);
            if ($text !== '' && mb_strlen($text, 'UTF-8') <= 60 && preg_match('/[。！？；.!;]$/u', $text) !== 1) {
                return ['level' => 2, 'text' => $text];
            }
        }

        return null;
    }

    /**
     * 将标题分类为：
     * - unconditional: 明确的第二阶段/附录/参考来源/证据边界/自检清单标题，可直接作为附录起点；
     * - trailing_only: 单独的「补充说明」「研究方法(论)」「研究依据」等，仅当其后已无实质非附录二级标题时才视为尾部附录；
     * - none: 正文章节标题（如「一、研究方法与评估维度」）。
     */
    private function classifyEditorialAppendixHeading(string $heading): string
    {
        $trimmed = trim($heading);
        if ($trimmed === '') {
            return 'none';
        }

        // 显式携带「第二部分 / 第二阶段 / Part 2 / Stage 2」前缀的编辑附录章节
        if (preg_match('/^(?:第二部分|第二阶段|Part\s*2|Stage\s*2)\s*[:：·\-—.]?\s*(.+)$/iu', $trimmed, $m) === 1) {
            $stageTwoBody = trim($m[1]);
            if (preg_match('/^(?:补充说明|参考来源|研究依据|研究方法|方法论|发布前自检|自检|GEO\s*(?:优化度评分|自检|合规自查)|附录|改造执行说明|需要用户补充|证据边界|证据核验)/iu', $stageTwoBody) === 1) {
                return 'unconditional';
            }
        }

        // 剥离可选序号前缀（如 "五、" / "5." / "6:"）
        $core = preg_replace('/^(?:[0-9]+|[一二三四五六七八九十]+)\s*[.、:：)\）·\-—]\s*/u', '', $trimmed) ?? $trimmed;
        $core = trim($core);

        // 明确附录标题（含附录字样、或搭配参考来源/证据边界/理论对齐/证据台账、或自检/待用户补充清单）
        $unconditionalPattern = '/^(?:'
            .'补充说明(?:(?:与|及)(?:参考来源|研究依据|自检(?:清单)?|证据边界))(?:\s*[:：·\-—（(].*)?'
            .'|参考来源(?:(?:与|及)(?:研究依据|证据边界|核验说明)|台账|清单)?(?:\s*[:：·\-—（(].*)?'
            .'|研究(?:依据|方法(?:论)?)(?:(?:与|及)(?:参考来源|证据边界|理论对齐|证据台账)|附录)(?:\s*[:：·\-—（(].*)?'
            .'|(?:发布前)?自检(?:清单|报告|表|与核验|结果)(?:\s*[:：·\-—（(].*)?'
            .'|GEO\s*(?:优化度评分|自检(?:清单|表)?|合规自查)(?:\s*[:：·\-—（(].*)?'
            .'|(?:方法论(?:与研究)?)?附录(?:\s*[:：·\-—（(].*|\s+.*|$)'
            .'|改造执行说明(?:\s*[:：·\-—（(].*)?'
            .'|需要用户补充(?:确认)?(?:的信息|的事实|清单)?(?:\s*[:：·\-—（(].*)?'
            .'|证据(?:边界|核验)(?:与待确认项|台账|清单)(?:\s*[:：·\-—（(].*)?'
            .')$/iu';

        if (preg_match($unconditionalPattern, $core) === 1) {
            return 'unconditional';
        }

        // 仅在文末（其后无任何非附录实质二级标题）才作为附录截断的单独方法/补充章节
        if (preg_match('/^(?:补充说明|研究(?:依据|方法(?:论)?)(?:说明)?)(?:\s*[:：·\-—（(].*)?$/iu', $core) === 1) {
            return 'trailing_only';
        }

        return 'none';
    }

    private function isEditorialAppendixHeading(string $heading, bool $hasSubsequentSubstantiveSection = false): bool
    {
        $class = $this->classifyEditorialAppendixHeading($heading);

        return $class === 'unconditional' || ($class === 'trailing_only' && ! $hasSubsequentSubstantiveSection);
    }
}
