<?php

namespace App\Services\Content;

/**
 * 原生文章 GEO 就绪度确定性体检与版本对比引擎（零外部依赖、零模型调用）。
 *
 * 同时支持 Markdown（文章库草稿、技能可发布正文）与 HTML（官网抓取页面）输入，
 * 覆盖四维加权评分、段落作答就绪率硬封顶、8 大证据块核查、RAG 六步漏斗映射与前后版本对比。
 */
final class ArticleGeoReadinessAnalyzer
{
    private const EVIDENCE_BLOCK_LABELS = [
        'M1_query_aligned_h1' => '问句对齐单 H1',
        'M2_direct_answer_lead' => '首屏直答导语',
        'M3_key_facts_numbers' => '高密度带单位数字',
        'M4_definition_scope' => '明确定义与适用边界',
        'M5_comparison_table' => '结构化对比表',
        'M6_ordered_steps' => '有序操作步骤',
        'M7_attributed_quote' => '具名来源或引语',
        'M8_entity_fact_card' => '实体事实卡或结构化数据',
    ];

    private const DIMENSION_WEIGHTS = [
        'topic_alignment' => 0.25,
        'understandability' => 0.25,
        'citability_extractability' => 0.35,
        'technical_compliance' => 0.15,
    ];

    /**
     * @param  array{
     *   format?: string,
     *   lang?: string,
     *   site_domain?: string|null,
     *   title?: string|null,
     *   seo_title?: string|null,
     *   seo_description?: string|null,
     *   canonical_url?: string|null,
     *   og?: array<string, mixed>,
     *   json_ld_blocks?: list<mixed>,
     *   has_entity_fact_card?: bool|null,
     *   current_year?: int|null
     * }  $options
     * @return array<string, mixed>
     */
    public function analyze(string $content, array $options = []): array
    {
        $format = $this->resolveFormat($content, (string) ($options['format'] ?? 'auto'));
        $parsed = $format === 'html'
            ? $this->parseHtml($content, $options)
            : $this->parseMarkdown($content, $options);

        $lang = $this->resolveLanguage(
            $parsed['plain_text'],
            (string) ($options['lang'] ?? 'auto'),
        );

        $volume = $this->computeVolume($parsed['plain_text'], $lang);
        $paragraphs = $this->classifyParagraphs($parsed['paragraphs'], $lang);
        $directReadyRate = $paragraphs['direct_ready_rate_pct'];
        $readinessCap = $this->readinessHardCap($directReadyRate);

        $quantifiedCount = $this->countQuantifiedNumbers($parsed['plain_text']);
        $numberDensityPer1k = $volume > 0 ? round(($quantifiedCount / $volume) * 1000, 2) : 0.0;
        $hasAdequateNumbers = $numberDensityPer1k >= 3.0 || ($volume > 0 && $volume < 500 && $quantifiedCount >= 2);

        $hasDefinition = $this->matchesDefinition($parsed['plain_text'], $lang);
        $leadText = implode("\n", array_slice(array_column($parsed['paragraphs'], 'text'), 0, 2));
        $hasDirectAnswerLead = $leadText !== '' && (
            $this->matchesDefinition($leadText, $lang)
            || ($this->countQuantifiedNumbers($leadText) >= 1 && mb_strlen($leadText, 'UTF-8') >= 25)
        );

        $h1Count = $parsed['h1_count'];
        $h1Text = $parsed['h1_text'];
        $effectiveTitle = trim((string) ($parsed['seo_title'] !== '' ? $parsed['seo_title'] : $h1Text));
        $isPrTitle = $effectiveTitle !== '' && $this->isPrSelfCongratulatoryTitle($effectiveTitle);

        $hasAttributedQuote = $parsed['has_attributed_quote'] || $this->detectAttributedQuote($parsed['plain_text']);
        $hasEntityFactCard = (bool) ($options['has_entity_fact_card'] ?? false)
            || $parsed['json_ld_count'] > 0
            || $parsed['has_fact_card_section'];

        $evidenceBlocks = $this->buildEvidenceBlocks([
            'M1_query_aligned_h1' => [
                'present' => $h1Count === 1 && $h1Text !== '' && ! $isPrTitle,
                'detail' => $h1Count === 0
                    ? '缺少 H1 主标题'
                    : ($h1Count > 1 ? "存在 {$h1Count} 个 H1，应收敛为单一主标题" : ($isPrTitle ? '标题偏公关宣发腔，缺少用户提问意图词' : '单 H1 且对齐用户检索意图')),
            ],
            'M2_direct_answer_lead' => [
                'present' => $hasDirectAnswerLead,
                'detail' => $hasDirectAnswerLead ? '首屏前两段已给出定义或量化直答' : '首屏前两段缺少明确定义或核心结论直答',
            ],
            'M3_key_facts_numbers' => [
                'present' => $hasAdequateNumbers,
                'detail' => sprintf('带单位数字 %d 处（密度 %.2f / 千字词）', $quantifiedCount, $numberDensityPer1k),
            ],
            'M4_definition_scope' => [
                'present' => $hasDefinition,
                'detail' => $hasDefinition ? '包含清晰定义与适用边界句式' : '缺少“是指 / 核心定位 / 更适合 / 是…平台”等明确定义句式',
            ],
            'M5_comparison_table' => [
                'present' => $parsed['table_count'] > 0,
                'detail' => $parsed['table_count'] > 0 ? "包含 {$parsed['table_count']} 张结构化对比表" : '缺少 Markdown 或 HTML 结构化对比表',
            ],
            'M6_ordered_steps' => [
                'present' => $parsed['ordered_step_groups'] > 0,
                'detail' => $parsed['ordered_step_groups'] > 0 ? '包含可抽取的有序操作步骤' : '缺少至少 2 步的有序操作步骤（1. 2. 或 <ol>）',
            ],
            'M7_attributed_quote' => [
                'present' => $hasAttributedQuote,
                'detail' => $hasAttributedQuote ? '包含具名来源、标准或发言人引语' : '缺少具名研究/标准/发言人出处引语',
            ],
            'M8_entity_fact_card' => [
                'present' => $hasEntityFactCard,
                'detail' => $hasEntityFactCard ? '已具备实体事实卡或 JSON-LD 结构化数据' : '缺少项目生效事实卡、核心事实速览块或 JSON-LD',
            ],
        ]);

        $issues = [];

        // ─── Dimension 1: topic_alignment (25%) ───
        $topicScore = 100;
        if ($h1Count === 0) {
            $topicScore -= 30;
            $issues[] = $this->issue('missing_h1', 'topic_alignment', 'high', '缺少 H1 主标题，AI 检索难以锚定页面核心主题。');
        } elseif ($h1Count > 1) {
            $topicScore -= 20;
            $issues[] = $this->issue('multiple_h1', 'topic_alignment', 'medium', "检测到 {$h1Count} 个 H1 标题，建议全篇只保留 1 个主 H1。");
        }

        if ($isPrTitle) {
            $topicScore -= 25;
            $issues[] = $this->issue('pr_style_title', 'topic_alignment', 'medium', '标题含“重磅发布/发布新品/announces”等宣发腔且缺少用户问句意图词。', [$effectiveTitle]);
        }

        if (! $hasDirectAnswerLead) {
            $topicScore -= 25;
            $issues[] = $this->issue('missing_lead_direct_answer', 'topic_alignment', 'high', '首屏 1–2 段未直接给出定义或量化结论，易在 RAG 重排阶段掉权。');
        }

        $faqVolume = $this->computeVolume($parsed['faq_text'], $lang);
        $faqRatioPct = $volume > 0 ? round(min(100.0, ($faqVolume / $volume) * 100), 1) : 0.0;
        if ($faqRatioPct > 25.0) {
            $topicScore -= 20;
            $issues[] = $this->issue(
                'faq_ratio_exceeded',
                'topic_alignment',
                'medium',
                sprintf('FAQ 问答篇幅占比达 %.1f%%（建议 <= 25%%），纯问答堆砌易降低正文主体权重。', $faqRatioPct),
            );
        }
        $topicScore = max(0, min(100, $topicScore));

        // ─── Dimension 2: understandability (25%) ───
        $understandScore = 100;
        $titleEquivLen = $this->zhEquivalentLength($effectiveTitle);
        if ($effectiveTitle === '') {
            $understandScore -= 20;
            $issues[] = $this->issue('missing_title', 'understandability', 'high', '缺少可评估的页面标题或 SEO Title。');
        } elseif ($titleEquivLen < 12.0 || $titleEquivLen > 38.0) {
            $understandScore -= 15;
            $issues[] = $this->issue(
                'title_length_suboptimal',
                'understandability',
                'medium',
                sprintf('标题等宽字数为 %.1f（中文建议 20–32 字，英文建议 40–64 字符）。', $titleEquivLen),
            );
        } elseif ($titleEquivLen < 20.0 || $titleEquivLen > 32.0) {
            $understandScore -= 8;
            $issues[] = $this->issue(
                'title_length_suboptimal',
                'understandability',
                'low',
                sprintf('标题等宽字数为 %.1f，微调至 20–32 等宽字更利于搜索摘要完整展示。', $titleEquivLen),
            );
        }

        $metaDesc = $parsed['meta_description'];
        $metaStatus = $this->evaluateMetaDescription($metaDesc, $lang);
        if ($metaStatus === 'missing') {
            $understandScore -= 20;
            $issues[] = $this->issue('missing_meta_description', 'understandability', 'medium', '缺少 Meta Description（或文章 SEO 描述），不利于检索候选摘要生成。');
        } elseif ($metaStatus !== 'optimal') {
            $understandScore -= 10;
            $issues[] = $this->issue(
                'meta_description_length_suboptimal',
                'understandability',
                'low',
                $lang === 'zh'
                    ? 'Meta Description 长度偏离建议区间（中文建议 70–120 字且避免残缺省略号）。'
                    : 'Meta Description length is outside the recommended 120–155 character window.',
            );
        }

        if ($parsed['heading_hierarchy_skipped']) {
            $understandScore -= 15;
            $issues[] = $this->issue('heading_hierarchy_skipped', 'understandability', 'medium', '标题层级存在跳级（如 H1 直接跳至 H3 或 H2 跳至 H4），建议保持连续层级。');
        }

        $segmentation = $this->evaluateSectionSegmentation($parsed['headings'], $parsed['section_volumes'], $volume, $lang);
        if (! $segmentation['passed']) {
            $understandScore -= 20;
            $issues[] = $this->issue('long_unsegmented_sections', 'understandability', 'medium', $segmentation['message']);
        }

        if (! $hasEntityFactCard) {
            $understandScore -= 15;
            $issues[] = $this->issue('missing_entity_fact_card', 'understandability', 'low', '尚未关联生效品牌事实卡、核心事实速览块或 JSON-LD 结构化数据。');
        }
        $understandScore = max(0, min(100, $understandScore));

        // ─── Dimension 3: citability_extractability (35%, hard-capped) ───
        $rawCitabilityScore = 100;
        if (! $hasAdequateNumbers) {
            $rawCitabilityScore -= 18;
            $issues[] = $this->issue(
                'low_quantified_number_density',
                'citability_extractability',
                'high',
                sprintf('带单位可核验数字密度为 %.2f / 千字词（建议 >= 3.0 / 千字词），建议补充成本、步骤数、能力项数或实测指标。', $numberDensityPer1k),
            );
        }

        if (! $hasDefinition) {
            $rawCitabilityScore -= 15;
            $issues[] = $this->issue('missing_clear_definition', 'citability_extractability', 'high', '正文缺少明确的概念定义或适用范围界定句式。');
        }

        if ($parsed['table_count'] === 0) {
            $rawCitabilityScore -= 12;
            $issues[] = $this->issue('missing_comparison_table', 'citability_extractability', 'medium', '缺少结构化对比表或参数矩阵表，不利于 AI 抽取多维对比结论。');
        }

        if ($parsed['ordered_step_groups'] === 0) {
            $rawCitabilityScore -= 10;
            $issues[] = $this->issue('missing_ordered_steps', 'citability_extractability', 'low', '缺少有序操作或选型步骤清单。');
        }

        if (! $hasAttributedQuote) {
            $rawCitabilityScore -= 10;
            $issues[] = $this->issue('missing_attributed_quote', 'citability_extractability', 'low', '缺少具名标准、公开报告或已核实发言人引语支撑。');
        }

        $undatedStatSnippets = $this->findUndatedStatistics($parsed['paragraphs']);
        if ($undatedStatSnippets !== []) {
            $rawCitabilityScore -= 10;
            $issues[] = $this->issue('undated_statistics', 'citability_extractability', 'medium', '存在百分比或行业规模统计未标注年份或时间口径。', $undatedStatSnippets);
        }

        $hypeMatches = $this->findVagueHypeTerms($parsed['plain_text']);
        if ($hypeMatches !== []) {
            $rawCitabilityScore -= min(24, count($hypeMatches) * 8);
            $issues[] = $this->issue('vague_hype_terms', 'citability_extractability', 'high', '检测到模糊绝对化或自夸词汇，AI 引擎通常会过滤无实证夸张表述。', $hypeMatches);
        }

        $negativePivots = $this->findNegativePivotPatterns($parsed['plain_text']);
        if ($negativePivots !== []) {
            $rawCitabilityScore -= 12;
            $issues[] = $this->issue('negative_pivot_pattern', 'citability_extractability', 'medium', '检测到“不是…而是…”等否定转向修辞，建议改为正面直陈事实以降低抽取歧义。', $negativePivots);
        }

        if ($directReadyRate < 40.0 && $paragraphs['total_count'] > 0) {
            $issues[] = $this->issue(
                'low_direct_ready_paragraph_rate',
                'citability_extractability',
                'high',
                sprintf('段落直接作答就绪率为 %.1f%%（受硬封顶上限 %d 分约束），建议将长段拆分为 25–200 字高信息密度段。', $directReadyRate, $readinessCap),
            );
        }

        $rawCitabilityScore = max(0, min(100, $rawCitabilityScore));
        $citabilityScore = min($rawCitabilityScore, $readinessCap);

        // ─── Dimension 4: technical_compliance (15%) ───
        $techEval = $this->evaluateTechnicalCompliance($parsed, $format, $options);
        $techScore = $techEval['score'];
        foreach ($techEval['issues'] as $techIssue) {
            $issues[] = $techIssue;
        }

        $rawWeightedScore = (int) round(
            $topicScore * self::DIMENSION_WEIGHTS['topic_alignment']
            + $understandScore * self::DIMENSION_WEIGHTS['understandability']
            + $citabilityScore * self::DIMENSION_WEIGHTS['citability_extractability']
            + $techScore * self::DIMENSION_WEIGHTS['technical_compliance']
        );
        $overallScore = max(0, min(100, min($rawWeightedScore, $readinessCap)));
        $grade = $this->scoreToGrade($overallScore);

        $ragFunnel = $this->buildRagFunnel(
            evidenceBlocks: $evidenceBlocks,
            isPrTitle: $isPrTitle,
            segmentationPassed: $segmentation['passed'],
            headingSkipped: $parsed['heading_hierarchy_skipped'],
            faqRatioPct: $faqRatioPct,
            effectiveTitle: $effectiveTitle,
            metaStatus: $metaStatus,
            techScore: $techScore,
            directReadyRate: $directReadyRate,
            hypeCount: count($hypeMatches),
            negativePivotCount: count($negativePivots),
        );

        return [
            'overall_score' => $overallScore,
            'raw_weighted_score' => $rawWeightedScore,
            'grade' => $grade,
            'readiness_cap' => $readinessCap,
            'cap_applied' => $rawWeightedScore > $readinessCap || $rawCitabilityScore > $readinessCap,
            'format' => $format,
            'lang' => $lang,
            'appendix_truncated' => $parsed['appendix_truncated'],
            'dimensions' => [
                'topic_alignment' => [
                    'score' => $topicScore,
                    'weight' => self::DIMENSION_WEIGHTS['topic_alignment'],
                    'label' => '主题与意图对齐',
                ],
                'understandability' => [
                    'score' => $understandScore,
                    'weight' => self::DIMENSION_WEIGHTS['understandability'],
                    'label' => '结构与可理解度',
                ],
                'citability_extractability' => [
                    'score' => $citabilityScore,
                    'raw_score' => $rawCitabilityScore,
                    'cap' => $readinessCap,
                    'weight' => self::DIMENSION_WEIGHTS['citability_extractability'],
                    'label' => '可引用与片段抽取度',
                ],
                'technical_compliance' => [
                    'score' => $techScore,
                    'weight' => self::DIMENSION_WEIGHTS['technical_compliance'],
                    'label' => '技术与链接规范',
                ],
            ],
            'metrics' => [
                'volume' => $volume,
                'h1_count' => $h1Count,
                'h2_count' => $parsed['h2_count'],
                'h3_count' => $parsed['h3_count'],
                'effective_section_headings' => $segmentation['effective_headings'],
                'segmentation_mode' => $segmentation['mode'],
                'avg_section_volume' => $segmentation['avg_section_volume'],
                'title_zh_equiv_len' => $titleEquivLen,
                'faq_ratio_pct' => $faqRatioPct,
                'quantified_number_count' => $quantifiedCount,
                'number_density_per_1k' => $numberDensityPer1k,
                'table_count' => $parsed['table_count'],
                'ordered_step_groups' => $parsed['ordered_step_groups'],
                'vague_hype_terms' => $hypeMatches,
                'negative_pivot_matches' => $negativePivots,
                'link_count' => count($parsed['links']),
                'image_count' => count($parsed['images']),
            ],
            'paragraphs' => $paragraphs,
            'evidence_blocks' => $evidenceBlocks,
            'rag_funnel' => $ragFunnel,
            'issues' => $issues,
        ];
    }

    /**
     * 对比两个版本或改写前后的确定性 GEO 就绪度变化（零模型调用）。
     *
     * @param  array<string, mixed>  $beforeInput
     * @param  array<string, mixed>  $afterInput
     * @return array{before: array<string, mixed>, after: array<string, mixed>, delta: array<string, mixed>}
     */
    public function compare(array $beforeInput, array $afterInput): array
    {
        $before = $this->resolveAnalysisInput($beforeInput);
        $after = $this->resolveAnalysisInput($afterInput);

        $dimDelta = [];
        foreach (array_keys(self::DIMENSION_WEIGHTS) as $dimKey) {
            $beforeDim = (int) ($before['dimensions'][$dimKey]['score'] ?? 0);
            $afterDim = (int) ($after['dimensions'][$dimKey]['score'] ?? 0);
            $dimDelta[$dimKey] = $afterDim - $beforeDim;
        }

        $newlyCompleted = [];
        $regressed = [];
        foreach (array_keys(self::EVIDENCE_BLOCK_LABELS) as $blockKey) {
            $wasPresent = (bool) ($before['evidence_blocks'][$blockKey]['present'] ?? false);
            $isPresent = (bool) ($after['evidence_blocks'][$blockKey]['present'] ?? false);
            if (! $wasPresent && $isPresent) {
                $newlyCompleted[] = $blockKey;
            } elseif ($wasPresent && ! $isPresent) {
                $regressed[] = $blockKey;
            }
        }

        $beforeIssueCodes = array_values(array_unique(array_column($before['issues'] ?? [], 'code')));
        $afterIssueCodes = array_values(array_unique(array_column($after['issues'] ?? [], 'code')));
        $issuesResolved = array_values(array_diff($beforeIssueCodes, $afterIssueCodes));
        $issuesAdded = array_values(array_diff($afterIssueCodes, $beforeIssueCodes));

        return [
            'before' => $before,
            'after' => $after,
            'delta' => [
                'overall_score' => (int) $after['overall_score'] - (int) $before['overall_score'],
                'grade_before' => (string) $before['grade'],
                'grade_after' => (string) $after['grade'],
                'dimensions' => $dimDelta,
                'direct_ready_rate_pct' => round(
                    (float) ($after['paragraphs']['direct_ready_rate_pct'] ?? 0.0)
                    - (float) ($before['paragraphs']['direct_ready_rate_pct'] ?? 0.0),
                    1
                ),
                'evidence_blocks' => [
                    'completed_count_delta' => (int) ($after['evidence_blocks']['completed_count'] ?? 0)
                        - (int) ($before['evidence_blocks']['completed_count'] ?? 0),
                    'newly_completed' => $newlyCompleted,
                    'regressed' => $regressed,
                ],
                'issues_resolved' => $issuesResolved,
                'issues_resolved_count' => count($issuesResolved),
                'issues_added' => $issuesAdded,
                'issue_count_delta' => count($after['issues'] ?? []) - count($before['issues'] ?? []),
            ],
        ];
    }

    /**
     * PHP 8.5 UTF-8 安全的 URL 清洗与解析：
     * 先剥除全角标点与尾部 Markdown 强调符，再将非 ASCII 字节按 RFC 3986 百分号编码后送入 parse_url()。
     *
     * @return array{url: string, scheme: string, host: string, path: string, query: string}|null
     */
    public static function sanitizeAndParseUrl(?string $raw): ?array
    {
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || ! mb_check_encoding($trimmed, 'UTF-8')) {
            return null;
        }

        // 截断紧邻的全角中文标点与尾部半角标点/Markdown 格式符
        if (preg_match('/^([^\s<>"\'`\x{3000}，。、；：！？（）【】《》「」『』“”‘’]+)/u', $trimmed, $m) === 1) {
            $trimmed = $m[1];
        }
        $trimmed = preg_replace('/[。，、；：！？》】）」』”’.,;:!?\]}>)*_~`]+$/u', '', $trimmed) ?? $trimmed;

        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F\s]/', $trimmed) === 1 || ! mb_check_encoding($trimmed, 'UTF-8')) {
            return null;
        }

        if (str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, '//')) {
            $asciiRelative = preg_replace_callback(
                '/[\x80-\xFF]/',
                static fn (array $b): string => sprintf('%%%02X', ord($b[0])),
                $trimmed,
            ) ?? $trimmed;
            $relParts = parse_url('https://relative.example.invalid'.$asciiRelative);
            if (! is_array($relParts)) {
                return null;
            }

            return [
                'url' => $trimmed,
                'scheme' => 'relative',
                'host' => '',
                'path' => rawurldecode((string) ($relParts['path'] ?? '/')),
                'query' => (string) ($relParts['query'] ?? ''),
            ];
        }

        $asciiSafe = preg_replace_callback(
            '/[\x80-\xFF]/',
            static fn (array $b): string => sprintf('%%%02X', ord($b[0])),
            $trimmed,
        ) ?? $trimmed;

        $parts = parse_url($asciiSafe);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower(rawurldecode((string) $parts['host']));
        $path = rawurldecode((string) ($parts['path'] ?? ''));
        if (! mb_check_encoding($host, 'UTF-8') || ! mb_check_encoding($path, 'UTF-8')) {
            return null;
        }

        return [
            'url' => $trimmed,
            'scheme' => $scheme,
            'host' => $host,
            'path' => $path,
            'query' => (string) ($parts['query'] ?? ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function resolveAnalysisInput(array $input): array
    {
        if (isset($input['overall_score'], $input['dimensions'], $input['evidence_blocks'], $input['paragraphs'])) {
            return $input;
        }

        $content = (string) ($input['content'] ?? $input['body_markdown'] ?? $input['html'] ?? '');
        $options = is_array($input['options'] ?? null) ? $input['options'] : $input;

        return $this->analyze($content, $options);
    }

    private function resolveFormat(string $content, string $requested): string
    {
        $normalized = strtolower(trim($requested));
        if (in_array($normalized, ['markdown', 'html'], true)) {
            return $normalized;
        }

        if (preg_match('/<(?:!doctype\s+html|html|head|body)\b/i', $content) === 1) {
            return 'html';
        }

        $hasHtmlBlocks = preg_match('/<(?:h[1-6]|article|main|section|p|table|ol|ul)\b[^>]*>/i', $content) === 1;
        $hasMarkdownHeadings = preg_match('/^\s*#{1,6}\s+\S/m', $content) === 1;

        return ($hasHtmlBlocks && ! $hasMarkdownHeadings) ? 'html' : 'markdown';
    }

    /**
     * 防护边界 #1：短中文不误判英文。
     * 仅当中文字符数为 0 判 en，拉丁词数为 0 判 zh，混排时 cjk >= max(6, latinWords * 0.6) 判 zh。
     */
    private function resolveLanguage(string $plainText, string $requested): string
    {
        $normalized = strtolower(trim($requested));
        if (in_array($normalized, ['zh', 'en'], true)) {
            return $normalized;
        }
        if (str_starts_with($normalized, 'zh')) {
            return 'zh';
        }
        if (str_starts_with($normalized, 'en')) {
            return 'en';
        }

        $cleaned = preg_replace('/https?:\/\/\S+/iu', ' ', $plainText) ?? $plainText;
        $cjk = preg_match_all('/[\x{4E00}-\x{9FFF}]/u', $cleaned);
        $latinWords = preg_match_all('/[A-Za-z]{2,}/', $cleaned);

        if ($cjk === 0 && $latinWords === 0) {
            return 'zh';
        }
        if ($cjk === 0) {
            return 'en';
        }
        if ($latinWords === 0) {
            return 'zh';
        }

        return $cjk >= max(6, $latinWords * 0.6) ? 'zh' : 'en';
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function parseMarkdown(string $rawMarkdown, array $options): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $rawMarkdown);

        // 防护边界 #3：提取内嵌 SEO Title / Meta Description（兼容可选列表前缀 - **Meta Description**: ...）
        $embeddedSeoTitle = $this->extractEmbeddedMeta($normalized, 'title');
        $embeddedMetaDesc = $this->extractEmbeddedMeta($normalized, 'description');

        // 防护边界 #2：两段式附录截断（位于 > 300 字符后的补充说明/附录/改造执行说明等不计入正文主体）
        [$mainBody, $appendixTruncated] = $this->splitMarkdownAppendix($normalized);

        // 移除代码块以便准确统计正文结构与链接
        $withoutCodeFences = preg_replace('/^```[\s\S]*?^```\s*$/m', "\n", $mainBody) ?? $mainBody;

        $lines = explode("\n", $withoutCodeFences);
        $headings = [];
        $h1List = [];
        $h2Count = 0;
        $h3Count = 0;
        $hasFactCardSection = false;
        $faqLines = [];
        $inFaqSection = false;
        $faqHeadingLevel = 0;

        $paragraphs = [];
        $currentParagraphLines = [];
        $currentHeading = '';
        $currentSectionLines = [];
        $sectionTexts = [];
        $tableCount = 0;
        $inTable = false;
        $orderedStepGroups = 0;
        $currentOrderedRun = 0;
        $hasBlockquoteAttribution = false;

        $flushParagraph = function () use (&$currentParagraphLines, &$paragraphs, &$currentHeading): void {
            if ($currentParagraphLines === []) {
                return;
            }
            $joined = trim(implode(' ', $currentParagraphLines));
            $currentParagraphLines = [];
            $cleaned = $this->cleanMarkdownInline($joined);
            if ($cleaned !== '') {
                $paragraphs[] = [
                    'text' => $cleaned,
                    'heading' => $currentHeading,
                ];
            }
        };

        foreach ($lines as $idx => $line) {
            $trimmed = trim($line);

            // 跳过顶部内嵌 Meta 行，避免干扰首段直答识别
            if ($this->isEmbeddedMetaLine($trimmed)) {
                continue;
            }

            if (preg_match('/^(#{1,6})\s+(.+?)\s*#*$/u', $trimmed, $hm) === 1) {
                $flushParagraph();
                if ($currentOrderedRun >= 2) {
                    $orderedStepGroups++;
                }
                $currentOrderedRun = 0;
                $inTable = false;

                $level = strlen($hm[1]);
                $headingText = $this->cleanMarkdownInline($hm[2]);
                $headings[] = ['level' => $level, 'text' => $headingText];

                if ($level === 1) {
                    $h1List[] = $headingText;
                } elseif ($level === 2) {
                    $h2Count++;
                } elseif ($level === 3) {
                    $h3Count++;
                }

                if (($level === 2 || $level === 3) && $currentSectionLines !== []) {
                    $sectionTexts[] = [
                        'split_level' => $level,
                        'text' => trim(implode("\n", $currentSectionLines)),
                    ];
                    $currentSectionLines = [];
                }

                if (preg_match('/(?:核心事实|品牌事实|快速事实|关键事实|事实速览|核心参数|产品档案|关键信息速览|Key\s+Facts|Fact\s+Sheet|At\s+a\s+Glance)/iu', $headingText) === 1) {
                    $hasFactCardSection = true;
                }

                if ($this->isFaqHeading($headingText)) {
                    $inFaqSection = true;
                    $faqHeadingLevel = $level;
                } elseif ($inFaqSection && $level <= $faqHeadingLevel) {
                    $inFaqSection = false;
                }

                $currentHeading = $headingText;

                continue;
            }

            if ($inFaqSection && $trimmed !== '') {
                $faqLines[] = $this->cleanMarkdownInline($trimmed);
            } elseif (preg_match('/^(?:Q\d*[:：]|问[:：])/iu', $trimmed) === 1) {
                $faqLines[] = $this->cleanMarkdownInline($trimmed);
            }

            if ($trimmed === '' || preg_match('/^(?:-{3,}|\*{3,}|_{3,})$/', $trimmed) === 1) {
                $flushParagraph();
                if ($currentOrderedRun >= 2) {
                    $orderedStepGroups++;
                }
                $currentOrderedRun = 0;
                $inTable = false;

                continue;
            }

            // Markdown 表格检测（表头 + 分隔线）
            if (str_contains($trimmed, '|')) {
                if (preg_match('/^\|?\s*:?-{2,}:?\s*(?:\|\s*:?-{2,}:?\s*)+\|?$/', $trimmed) === 1) {
                    if (! $inTable) {
                        $tableCount++;
                        $inTable = true;
                    }
                    $flushParagraph();

                    continue;
                }

                if ($inTable) {
                    $cellText = $this->cleanMarkdownInline(trim(str_replace('|', ' · ', $trimmed), ' ·'));
                    if ($cellText !== '') {
                        $currentSectionLines[] = $cellText;
                    }

                    continue;
                }

                // 若下一行是表格分隔线，本行为表头，不计入散文段落
                $nextTrimmed = isset($lines[$idx + 1]) ? trim($lines[$idx + 1]) : '';
                if (preg_match('/^\|?\s*:?-{2,}:?\s*(?:\|\s*:?-{2,}:?\s*)+\|?$/', $nextTrimmed) === 1) {
                    $flushParagraph();

                    continue;
                }
            } else {
                $inTable = false;
            }

            // 有序步骤检测
            if (preg_match('/^(?:(\d+)[.、)\）]|第[一二三四五六七八九十\d]+步[:：、\s])\s*(.+)$/u', $trimmed, $om) === 1) {
                $flushParagraph();
                $currentOrderedRun++;
                $stepText = $this->cleanMarkdownInline($trimmed);
                $currentSectionLines[] = $stepText;
                $paragraphs[] = [
                    'text' => $stepText,
                    'heading' => $currentHeading,
                    'is_step' => true,
                ];

                continue;
            }

            if ($currentOrderedRun >= 2) {
                $orderedStepGroups++;
            }
            $currentOrderedRun = 0;

            // 引用块检测
            if (str_starts_with($trimmed, '>')) {
                $flushParagraph();
                $quoteBody = $this->cleanMarkdownInline(ltrim($trimmed, "> \t"));
                if ($quoteBody !== '') {
                    $currentSectionLines[] = $quoteBody;
                    $paragraphs[] = [
                        'text' => $quoteBody,
                        'heading' => $currentHeading,
                    ];
                    if ($this->detectAttributedQuote($quoteBody) || preg_match('/(?:——|—|--)\s*\S{2,}/u', $quoteBody) === 1) {
                        $hasBlockquoteAttribution = true;
                    }
                }

                continue;
            }

            // 无序列表项独立成段或并入正文
            if (preg_match('/^[-*+]\s+(.+)$/u', $trimmed, $ulm) === 1) {
                $flushParagraph();
                $itemText = $this->cleanMarkdownInline($ulm[1]);
                if ($itemText !== '') {
                    $currentSectionLines[] = $itemText;
                    $paragraphs[] = [
                        'text' => $itemText,
                        'heading' => $currentHeading,
                    ];
                }

                continue;
            }

            // 纯图片行不混入散文段落
            if (preg_match('/^!\[[^\]]*\]\([^)]+\)$/', $trimmed) === 1) {
                $flushParagraph();

                continue;
            }

            $currentParagraphLines[] = $trimmed;
            $currentSectionLines[] = $this->cleanMarkdownInline($trimmed);
        }

        $flushParagraph();
        if ($currentOrderedRun >= 2) {
            $orderedStepGroups++;
        }
        if ($currentSectionLines !== []) {
            $sectionTexts[] = [
                'split_level' => 2,
                'text' => trim(implode("\n", $currentSectionLines)),
            ];
        }

        // 若正文内无 # H1 但外部传入了 options['title']（如 Article 模型独立存储 title），补齐单 H1
        $optionTitle = trim((string) ($options['title'] ?? ''));
        if ($h1List === [] && $optionTitle !== '') {
            $h1List[] = $optionTitle;
            array_unshift($headings, ['level' => 1, 'text' => $optionTitle]);
        }

        $links = $this->extractMarkdownLinks($withoutCodeFences);
        $images = $this->extractMarkdownImages($withoutCodeFences);
        $plainText = trim(implode("\n", array_filter([
            $h1List[0] ?? '',
            implode("\n", array_map(static fn (array $h): string => $h['text'], $headings)),
            implode("\n", array_column($paragraphs, 'text')),
        ])));

        $seoTitle = trim((string) ($options['seo_title'] ?? ''));
        if ($seoTitle === '') {
            $seoTitle = $embeddedSeoTitle !== '' ? $embeddedSeoTitle : ($h1List[0] ?? $optionTitle);
        }

        $metaDescription = trim((string) ($options['seo_description'] ?? ''));
        if ($metaDescription === '') {
            $metaDescription = $embeddedMetaDesc;
        }

        $jsonLdBlocks = is_array($options['json_ld_blocks'] ?? null) ? $options['json_ld_blocks'] : [];

        return [
            'plain_text' => $plainText,
            'faq_text' => implode("\n", $faqLines),
            'h1_count' => count($h1List),
            'h1_text' => $h1List[0] ?? '',
            'h2_count' => $h2Count,
            'h3_count' => $h3Count,
            'headings' => $headings,
            'heading_hierarchy_skipped' => $this->hasHeadingHierarchySkip($headings),
            'section_volumes' => $this->buildSectionVolumes($withoutCodeFences, $h2Count, $h3Count),
            'paragraphs' => $paragraphs,
            'table_count' => $tableCount,
            'ordered_step_groups' => $orderedStepGroups,
            'has_attributed_quote' => $hasBlockquoteAttribution,
            'has_fact_card_section' => $hasFactCardSection,
            'seo_title' => $seoTitle,
            'meta_description' => $metaDescription,
            'links' => $links,
            'images' => $images,
            'json_ld_count' => count($jsonLdBlocks),
            'appendix_truncated' => $appendixTruncated,
            'html_meta' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function parseHtml(string $rawHtml, array $options): array
    {
        $hasHtmlLang = preg_match('/<html\b[^>]*\blang\s*=\s*["\']?[a-zA-Z\-]{2,}/i', $rawHtml) === 1;
        $hasViewport = preg_match('/<meta\b[^>]*\bname\s*=\s*["\']viewport["\']/i', $rawHtml) === 1;

        $htmlTitle = '';
        if (preg_match('/<title\b[^>]*>([\s\S]*?)<\/title>/i', $rawHtml, $tm) === 1) {
            $htmlTitle = $this->cleanHtmlText($tm[1]);
        }

        $metaDesc = $this->extractHtmlMetaContent($rawHtml, 'name', 'description');
        $ogTitle = $this->extractHtmlMetaContent($rawHtml, 'property', 'og:title');
        $ogDesc = $this->extractHtmlMetaContent($rawHtml, 'property', 'og:description');

        $canonical = trim((string) ($options['canonical_url'] ?? ''));
        if ($canonical === '' && preg_match('/<link\b[^>]*\brel\s*=\s*["\']canonical["\'][^>]*>/i', $rawHtml, $cm) === 1) {
            if (preg_match('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $cm[0], $hm) === 1) {
                $canonical = trim($hm[1]);
            }
        }

        $jsonLdMatches = [];
        preg_match_all('/<script\b[^>]*\btype\s*=\s*["\']application\/ld\+json["\'][^>]*>([\s\S]*?)<\/script>/i', $rawHtml, $jsonLdMatches);
        $embeddedJsonLdCount = 0;
        $hasFaqJsonLd = false;
        foreach (($jsonLdMatches[1] ?? []) as $rawJsonLd) {
            $decoded = json_decode(trim($rawJsonLd), true);
            if (is_array($decoded)) {
                $embeddedJsonLdCount++;
                if (stripos($rawJsonLd, 'FAQPage') !== false) {
                    $hasFaqJsonLd = true;
                }
            }
        }
        $optionJsonLd = is_array($options['json_ld_blocks'] ?? null) ? count($options['json_ld_blocks']) : 0;
        $jsonLdCount = max($embeddedJsonLdCount, $optionJsonLd);

        $hasFigureCaption = preg_match('/<figure\b[\s\S]*?<figcaption\b/i', $rawHtml) === 1;
        $hasTimeElement = preg_match('/<time\b[^>]*>/i', $rawHtml) === 1;

        // 剥离脚本、样式、导航与页脚噪声（保留正文与 header 中的 H1）
        $bodyHtml = preg_replace('/<(?:script|style|noscript|svg|nav|footer|aside|form)\b[^>]*>[\s\S]*?<\/(?:script|style|noscript|svg|nav|footer|aside|form)>/i', ' ', $rawHtml) ?? $rawHtml;

        $headings = [];
        $h1List = [];
        $h2Count = 0;
        $h3Count = 0;
        $hasFactCardSection = false;
        if (preg_match_all('/<h([1-6])\b[^>]*>([\s\S]*?)<\/h\1>/i', $bodyHtml, $hms, PREG_SET_ORDER) > 0) {
            foreach ($hms as $hm) {
                $level = (int) $hm[1];
                $text = $this->cleanHtmlText($hm[2]);
                if ($text === '') {
                    continue;
                }
                $headings[] = ['level' => $level, 'text' => $text];
                if ($level === 1) {
                    $h1List[] = $text;
                } elseif ($level === 2) {
                    $h2Count++;
                } elseif ($level === 3) {
                    $h3Count++;
                }
                if (preg_match('/(?:核心事实|品牌事实|快速事实|关键事实|核心参数|产品档案|Key\s+Facts|Fact\s+Sheet|At\s+a\s+Glance)/iu', $text) === 1) {
                    $hasFactCardSection = true;
                }
            }
        }

        $optionTitle = trim((string) ($options['title'] ?? ''));
        if ($h1List === [] && $optionTitle !== '') {
            $h1List[] = $optionTitle;
            array_unshift($headings, ['level' => 1, 'text' => $optionTitle]);
        }

        $tableCount = 0;
        if (preg_match_all('/<table\b[^>]*>([\s\S]*?)<\/table>/i', $bodyHtml, $tms) > 0) {
            foreach ($tms[1] as $tableInner) {
                if (preg_match_all('/<tr\b/i', $tableInner) >= 2) {
                    $tableCount++;
                }
            }
        }

        $orderedStepGroups = 0;
        if (preg_match_all('/<ol\b[^>]*>([\s\S]*?)<\/ol>/i', $bodyHtml, $olms) > 0) {
            foreach ($olms[1] as $olInner) {
                if (preg_match_all('/<li\b/i', $olInner) >= 2) {
                    $orderedStepGroups++;
                }
            }
        }

        $paragraphs = [];
        $faqTexts = [];
        $inFaq = false;
        $faqLevel = 0;
        $currentHeading = '';
        $tokenRegex = '/<(h[1-6]|p|li|blockquote)\b[^>]*>([\s\S]*?)<\/\1>/i';
        $hasBlockquoteAttribution = false;
        if (preg_match_all($tokenRegex, $bodyHtml, $tokens, PREG_SET_ORDER) > 0) {
            foreach ($tokens as $tok) {
                $tag = strtolower($tok[1]);
                $text = $this->cleanHtmlText($tok[2]);
                if ($text === '') {
                    continue;
                }
                if (str_starts_with($tag, 'h')) {
                    $lvl = (int) substr($tag, 1);
                    $currentHeading = $text;
                    if ($this->isFaqHeading($text)) {
                        $inFaq = true;
                        $faqLevel = $lvl;
                    } elseif ($inFaq && $lvl <= $faqLevel) {
                        $inFaq = false;
                    }

                    continue;
                }

                if ($inFaq) {
                    $faqTexts[] = $text;
                }

                if ($tag === 'blockquote' && ($this->detectAttributedQuote($text) || preg_match('/(?:——|—|--)\s*\S{2,}/u', $text) === 1)) {
                    $hasBlockquoteAttribution = true;
                }

                $cjk = preg_match_all('/[\x{4E00}-\x{9FFF}]/u', $text);
                $words = preg_match_all('/[A-Za-z]{2,}/', $text);
                if ($cjk < 6 && $words < 4) {
                    continue;
                }

                $paragraphs[] = [
                    'text' => $text,
                    'heading' => $currentHeading,
                ];
            }
        }

        $links = $this->extractHtmlLinks($bodyHtml);
        $images = $this->extractHtmlImages($bodyHtml);
        $visibleBodyText = $this->cleanHtmlText($bodyHtml);
        $hasVisibleDate = $hasTimeElement || preg_match('/\b202\d\s*[-.\/年]\s*(?:0?[1-9]|1[0-2])\b/u', $visibleBodyText) === 1;

        $currentYear = (int) ($options['current_year'] ?? (int) date('Y'));
        $fullCleanText = $this->cleanHtmlText($rawHtml);
        $hasOutdatedCopyright = false;
        if (preg_match_all('/(?:©|&copy;|Copyright)\s*(?:20\d{2}\s*[-–—]\s*)?(20\d{2})/iu', $rawHtml, $cyMatches) > 0) {
            $maxCopyrightYear = max(array_map('intval', $cyMatches[1]));
            if ($maxCopyrightYear > 0 && $maxCopyrightYear < $currentYear - 1) {
                $hasOutdatedCopyright = true;
            }
        }

        $ogOption = is_array($options['og'] ?? null) ? $options['og'] : [];
        $resolvedOgTitle = trim((string) ($ogOption['title'] ?? $ogTitle));
        $resolvedOgDesc = trim((string) ($ogOption['description'] ?? $ogDesc));

        $seoTitle = trim((string) ($options['seo_title'] ?? ''));
        if ($seoTitle === '') {
            $seoTitle = $htmlTitle !== '' ? $htmlTitle : ($h1List[0] ?? '');
        }

        $resolvedMetaDesc = trim((string) ($options['seo_description'] ?? ''));
        if ($resolvedMetaDesc === '') {
            $resolvedMetaDesc = $metaDesc;
        }

        return [
            'plain_text' => $visibleBodyText !== '' ? $visibleBodyText : $fullCleanText,
            'faq_text' => implode("\n", $faqTexts),
            'h1_count' => count($h1List),
            'h1_text' => $h1List[0] ?? '',
            'h2_count' => $h2Count,
            'h3_count' => $h3Count,
            'headings' => $headings,
            'heading_hierarchy_skipped' => $this->hasHeadingHierarchySkip($headings),
            'section_volumes' => $this->buildHtmlSectionVolumes($bodyHtml, $h2Count, $h3Count),
            'paragraphs' => $paragraphs,
            'table_count' => $tableCount,
            'ordered_step_groups' => $orderedStepGroups,
            'has_attributed_quote' => $hasBlockquoteAttribution,
            'has_fact_card_section' => $hasFactCardSection || $hasFaqJsonLd,
            'seo_title' => $seoTitle,
            'meta_description' => $resolvedMetaDesc,
            'links' => $links,
            'images' => $images,
            'json_ld_count' => $jsonLdCount,
            'appendix_truncated' => false,
            'html_meta' => [
                'has_lang' => $hasHtmlLang,
                'has_viewport' => $hasViewport,
                'has_canonical' => $canonical !== '',
                'has_og' => $resolvedOgTitle !== '' && $resolvedOgDesc !== '',
                'has_figure_caption' => $hasFigureCaption,
                'has_visible_date' => $hasVisibleDate,
                'has_outdated_copyright' => $hasOutdatedCopyright,
            ],
        ];
    }

    /**
     * 防护边界 #2：若 Markdown 在 > 300 字符后出现补充说明/参考来源/附录/改造执行说明/GEO 优化度评分/需要用户补充，截断附录。
     *
     * @return array{0: string, 1: bool}
     */
    private function splitMarkdownAppendix(string $markdown): array
    {
        $pattern = '/^\s*(?:#{1,4}\s*|\*{2}\s*)(?:(?:[0-9]+|[一二三四五六七八九十]+)\s*[.、:：)\）\-]\s*)?(?:补充说明(?:与参考来源|与研究依据)?|附录|改造执行说明|GEO\s*优化度评分|需要用户补充)\b[^\n]*$/imu';

        if (preg_match_all($pattern, $markdown, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [$matchedLine, $byteOffset]) {
                $prefix = substr($markdown, 0, (int) $byteOffset);
                if (mb_strlen($prefix, 'UTF-8') > 300) {
                    return [rtrim($prefix), true];
                }
            }
        }

        return [$markdown, false];
    }

    /**
     * 防护边界 #3：兼容可选无序列表前缀与粗体包裹的内嵌元信息提取。
     */
    private function extractEmbeddedMeta(string $markdown, string $field): string
    {
        $labelPattern = $field === 'title'
            ? '(?:SEO\s*Title|SEO\s*标题|Meta\s*Title|页面标题)'
            : '(?:Meta\s*Description|SEO\s*Description|页面描述|元描述|摘要描述)';

        $pattern = '/^\s*(?:[-*+]\s+|>\s+)?(?:\*{1,2}|_{1,2}|`)?'.$labelPattern.'(?:\*{1,2}|_{1,2}|`)?\s*[:：]\s*(.+)$/imu';
        if (preg_match($pattern, $markdown, $m) === 1) {
            $value = trim($m[1]);
            $value = trim($value, " \t\"'“”‘’`");

            return $this->cleanMarkdownInline($value);
        }

        return '';
    }

    private function isEmbeddedMetaLine(string $trimmedLine): bool
    {
        if ($trimmedLine === '') {
            return false;
        }

        return preg_match(
            '/^(?:[-*+]\s+|>\s+)?(?:\*{1,2}|_{1,2}|`)?(?:SEO\s*Title|SEO\s*标题|Meta\s*Title|Meta\s*Description|SEO\s*Description|页面描述|元描述|Canonical\s*URL|Slug|URL\s*Slug)(?:\*{1,2}|_{1,2}|`)?\s*[:：]\s*.+$/iu',
            $trimmedLine
        ) === 1;
    }

    /**
     * 防护边界 #4：扩展中文定义句式（排除“不是/并非/未是”等否定前缀）。
     */
    private function matchesDefinition(string $text, string $lang): bool
    {
        $zhPattern = '/(?:(?<!不)(?:是指|定义为|是一种|是一款|是一套|属于|核心在于|主要用于|核心定位|更适合|适用于)|专为[^\n，。！？]{1,20}设计|(?<![不非岂哪未没])是[^，。！？\n]{1,24}(?:平台|系统|工具|方案|产品|软件|服务|框架|设备|指南|模式))/u';
        $enPattern = '/\b(?:is\s+(?!not\b)(?:a|an|the)\s+[a-z0-9\- ,]{2,45}?(?:platform|system|tool|framework|method|process|service|solution|software|standard|protocol|approach|model|workbench)|refers\s+to|is\s+defined\s+as|is\s+designed\s+(?:to|for)|best\s+suited\s+for)\b/iu';

        if ($lang === 'en') {
            return preg_match($enPattern, $text) === 1 || preg_match($zhPattern, $text) === 1;
        }

        return preg_match($zhPattern, $text) === 1 || preg_match($enPattern, $text) === 1;
    }

    /**
     * 防护边界 #4：当 H2 少于 3 个但存在 H3 时，分段间隔统计合并 H2 + H3。
     *
     * @return list<string>
     */
    private function buildSectionVolumes(string $markdownWithoutCode, int $h2Count, int $h3Count): array
    {
        $splitRegex = ($h2Count < 3 && $h3Count > 0)
            ? '/^\s*#{2,3}\s+[^\n]+$/m'
            : '/^\s*#{2}\s+[^\n]+$/m';

        $segments = preg_split($splitRegex, $markdownWithoutCode) ?: [$markdownWithoutCode];
        $cleaned = [];
        foreach ($segments as $seg) {
            $text = $this->cleanMarkdownInline(trim($seg));
            if ($text !== '') {
                $cleaned[] = $text;
            }
        }

        return $cleaned;
    }

    /**
     * @return list<string>
     */
    private function buildHtmlSectionVolumes(string $bodyHtml, int $h2Count, int $h3Count): array
    {
        $splitRegex = ($h2Count < 3 && $h3Count > 0)
            ? '/<h[23]\b[^>]*>[\s\S]*?<\/h[23]>/i'
            : '/<h2\b[^>]*>[\s\S]*?<\/h2>/i';

        $segments = preg_split($splitRegex, $bodyHtml) ?: [$bodyHtml];
        $cleaned = [];
        foreach ($segments as $seg) {
            $text = $this->cleanHtmlText($seg);
            if ($text !== '') {
                $cleaned[] = $text;
            }
        }

        return $cleaned;
    }

    /**
     * @param  list<array{level: int, text: string}>  $headings
     * @param  list<string>  $sectionTexts
     * @return array{passed: bool, effective_headings: int, mode: string, avg_section_volume: float, message: string}
     */
    private function evaluateSectionSegmentation(array $headings, array $sectionTexts, int $totalVolume, string $lang): array
    {
        $h2Count = count(array_filter($headings, static fn (array $h): bool => $h['level'] === 2));
        $h3Count = count(array_filter($headings, static fn (array $h): bool => $h['level'] === 3));
        $useMergedH2H3 = $h2Count < 3 && $h3Count > 0;
        $effectiveHeadings = $useMergedH2H3 ? ($h2Count + $h3Count) : $h2Count;
        $mode = $useMergedH2H3 ? 'h2_h3_merged' : 'h2_only';

        $segmentVolumes = array_values(array_filter(
            array_map(fn (string $s): int => $this->computeVolume($s, $lang), $sectionTexts),
            static fn (int $v): bool => $v > 0
        ));
        $avgVolume = $segmentVolumes !== []
            ? round(array_sum($segmentVolumes) / count($segmentVolumes), 1)
            : (float) $totalVolume;

        $minBodyForCheck = $lang === 'zh' ? 380 : 300;
        $maxAllowedAvg = $lang === 'zh' ? 350.0 : 280.0;

        if ($totalVolume < $minBodyForCheck) {
            return [
                'passed' => true,
                'effective_headings' => $effectiveHeadings,
                'mode' => $mode,
                'avg_section_volume' => $avgVolume,
                'message' => '',
            ];
        }

        if ($effectiveHeadings === 0 || $avgVolume > $maxAllowedAvg) {
            return [
                'passed' => false,
                'effective_headings' => $effectiveHeadings,
                'mode' => $mode,
                'avg_section_volume' => $avgVolume,
                'message' => $lang === 'zh'
                    ? sprintf('H2/H3 分段平均篇幅为 %.0f 字（建议每 200–300 字设小标题，不超过 350 字）。', $avgVolume)
                    : sprintf('Average H2/H3 section length is %.0f words (recommended 150–250 words, max 280).', $avgVolume),
            ];
        }

        return [
            'passed' => true,
            'effective_headings' => $effectiveHeadings,
            'mode' => $mode,
            'avg_section_volume' => $avgVolume,
            'message' => '',
        ];
    }

    /**
     * @param  list<array{text: string, heading: string, is_step?: bool}>  $paragraphs
     * @return array{
     *   total_count: int,
     *   direct_ready_count: int,
     *   rewritable_count: int,
     *   low_density_count: int,
     *   direct_ready_rate_pct: float,
     *   items: list<array{index: int, status: string, length: int, signals: list<string>, hype_count: int, preview: string}>
     * }
     */
    private function classifyParagraphs(array $paragraphs, string $lang): array
    {
        $directReady = 0;
        $rewritable = 0;
        $lowDensity = 0;
        $items = [];
        $seenQuestionHeading = [];

        foreach ($paragraphs as $index => $para) {
            $text = trim($para['text']);
            $heading = trim($para['heading']);
            $length = $this->computeVolume($text, $lang);
            $hypeTerms = $this->findVagueHypeTerms($text);
            $hypeCount = count($hypeTerms);

            $signals = [];
            if ($this->matchesDefinition($text, $lang)) {
                $signals[] = 'definition';
            }
            if ($this->countQuantifiedNumbers($text) > 0) {
                $signals[] = 'quantified_number';
            }
            if ($this->matchesComparisonSignal($text)) {
                $signals[] = 'comparison';
            }
            if (! empty($para['is_step']) || $this->matchesStepOrConclusionSignal($text)) {
                $signals[] = 'step_or_conclusion';
            }
            if ($heading !== '' && ! isset($seenQuestionHeading[$heading]) && $this->isQuestionHeading($heading)) {
                $seenQuestionHeading[$heading] = true;
                $signals[] = 'answers_question_heading';
            }

            $hasNegativePivot = $this->findNegativePivotPatterns($text) !== [];
            $inOptimalWindow = $lang === 'zh'
                ? ($length >= 25 && $length <= 200)
                : ($length >= 25 && $length <= 120);
            $minRewritableLen = $lang === 'zh' ? 20 : 18;
            $overLong = $lang === 'zh' ? ($length > 200) : ($length > 120);

            if ($inOptimalWindow && $signals !== [] && $hypeCount <= 1 && ! $hasNegativePivot) {
                $status = 'direct_ready';
                $directReady++;
            } elseif ($length >= $minRewritableLen && ($signals !== [] || $overLong || $hasNegativePivot)) {
                $status = 'rewritable';
                $rewritable++;
            } else {
                $status = 'low_density';
                $lowDensity++;
            }

            $items[] = [
                'index' => $index,
                'status' => $status,
                'length' => $length,
                'signals' => $signals,
                'hype_count' => $hypeCount,
                'preview' => mb_strlen($text, 'UTF-8') > 64 ? mb_substr($text, 0, 64, 'UTF-8').'…' : $text,
            ];
        }

        $total = count($items);
        $rate = $total > 0 ? round(($directReady / $total) * 100, 1) : 0.0;

        return [
            'total_count' => $total,
            'direct_ready_count' => $directReady,
            'rewritable_count' => $rewritable,
            'low_density_count' => $lowDensity,
            'direct_ready_rate_pct' => $rate,
            'items' => $items,
        ];
    }

    /**
     * 段落作答就绪率硬封顶：<20% -> 55，<40% -> 72，<60% -> 85，>=60% -> 100。
     */
    private function readinessHardCap(float $directReadyRatePct): int
    {
        if ($directReadyRatePct < 20.0) {
            return 55;
        }
        if ($directReadyRatePct < 40.0) {
            return 72;
        }
        if ($directReadyRatePct < 60.0) {
            return 85;
        }

        return 100;
    }

    private function scoreToGrade(int $score): string
    {
        if ($score >= 85) {
            return 'A';
        }
        if ($score >= 75) {
            return 'B';
        }
        if ($score >= 60) {
            return 'C';
        }

        return 'D';
    }

    private function computeVolume(string $text, string $lang): int
    {
        if ($text === '') {
            return 0;
        }

        $cjk = preg_match_all('/[\x{4E00}-\x{9FFF}]/u', $text);
        $latinWords = preg_match_all('/[A-Za-z0-9]+(?:[-_.][A-Za-z0-9]+)*/', $text);

        if ($lang === 'en') {
            return $latinWords + (int) round($cjk * 0.6);
        }

        return $cjk + $latinWords;
    }

    private function zhEquivalentLength(string $text): float
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return 0.0;
        }

        $cjkOrFullWidth = preg_match_all('/[\x{2E80}-\x{9FFF}\x{F900}-\x{FAFF}\x{FF00}-\x{FFEF}]/u', $trimmed);
        $remaining = preg_replace('/[\x{2E80}-\x{9FFF}\x{F900}-\x{FAFF}\x{FF00}-\x{FFEF}\s]/u', '', $trimmed) ?? '';
        $asciiCount = mb_strlen($remaining, 'UTF-8');

        return round($cjkOrFullWidth + ($asciiCount * 0.5), 1);
    }

    private function countQuantifiedNumbers(string $text): int
    {
        if ($text === '') {
            return 0;
        }

        $withoutUrls = preg_replace('/https?:\/\/\S+/iu', ' ', $text) ?? $text;
        // 排除纯年份（如 2026年）后统计带明确计量/业务单位的数字
        $withoutBareYears = preg_replace('/\b(?:19|20)\d{2}\s*年(?!(?:度|\s*增长|\s*均))/u', ' ', $withoutUrls) ?? $withoutUrls;

        $pattern = '/(?:[$¥€£]\s*\d+(?:\.\d+)?|\b\d+(?:\.\d+)?\s*(?:%|％|倍|元|万元|亿元|美元|秒|毫秒|分钟|小时|天|周|个月|月|个|项|条|篇|步|类|种|家|次|人|位|万|亿|字|词|分|ms|s|min|hrs?|hours?|days?|weeks?|months?|years?|x|k|KB|MB|GB|TB|tokens?|chars?|words?|USD|CNY|RMB)\b|\d+(?:\.\d+)?\s*(?:%|％|倍|元|万元|亿元|美元|秒|毫秒|分钟|小时|天|周|个月|个|项|条|篇|步|类|种|家|次|人|位|字|词|分))/iu';

        return (int) preg_match_all($pattern, $withoutBareYears);
    }

    private function isPrSelfCongratulatoryTitle(string $title): bool
    {
        $hasPrPhrase = preg_match('/(?:发布新品|重磅发布|正式发布|震撼发布|盛大发布|隆重推出|喜报|斩获|荣获|圆满落幕|\blaunches\b|\bannounces\b|\bunveils\b|\bproud\s+to\s+announce\b)/iu', $title) === 1;
        if (! $hasPrPhrase) {
            return false;
        }

        $hasUserQueryIntent = preg_match('/(?:如何|怎么|什么|哪些|为什么|为何|多少|是否|对比|选型|指南|评测|解析|区别|实测|教程|方案|[?？]|\bhow\b|\bwhat\b|\bwhy\b|\bwhich\b|\bvs\.?\b|\bversus\b|\bguide\b|\bcomparison\b|\breview\b)/iu', $title) === 1;

        return ! $hasUserQueryIntent;
    }

    private function isFaqHeading(string $heading): bool
    {
        return preg_match('/(?:\bFAQ\b|常见问题|高频问题|常见疑问|问答汇总|\bQ\s*&\s*A\b|Frequently\s+Asked\s+Questions)/iu', $heading) === 1;
    }

    private function isQuestionHeading(string $heading): bool
    {
        return preg_match('/(?:[?？]|如何|怎么|怎样|什么|哪些|为什么|为何|多少|是否|能不能|区别|对比|怎么选|\bhow\b|\bwhat\b|\bwhy\b|\bwhich\b|\bwhen\b|\bwhere\b|\bcan\b|\bshould\b|\bvs\.?\b)/iu', $heading) === 1;
    }

    private function matchesComparisonSignal(string $text): bool
    {
        return preg_match('/(?:相比|对比|相较于|不同于|区别在于|差异在于|优于|劣于|选型建议|适用场景|\bvs\.?\b|\bversus\b|\bcompared\s+(?:to|with)\b|\bwhereas\b|\bunlike\b)/iu', $text) === 1;
    }

    private function matchesStepOrConclusionSignal(string $text): bool
    {
        return preg_match('/^(?:第[一二三四五六七八九十\d]+步|步骤\s*\d+|\d+[.、)\）]\s*|首先|其次|最后|核心结论|总结而言|简言之|实测表明|建议优先|关键结论|Step\s+\d+|First,|Second,|Finally,|In\s+summary|Key\s+takeaway)/iu', trim($text)) === 1;
    }

    private function detectAttributedQuote(string $text): bool
    {
        if ($text === '') {
            return false;
        }

        // 1) 引号内容 + 具名来源/角色/发言动词
        $hasQuotedSpeech = preg_match(
            '/(?:(?:根据|据)[^，。！？\n]{2,32}(?:报告|白皮书|标准|研究|统计|文档|负责人|专家|教授|工程师|团队)|[^，。！？\n]{2,24}(?:负责人|总监|首席|架构师|工程师|研究员|教授|团队|报告|白皮书|标准)(?:指出|表示|提到|披露|强调|认为))[^。！？\n]{0,40}[“"「『][^”"」』]{8,}[”"」』]/u',
            $text
        ) === 1;

        if ($hasQuotedSpeech) {
            return true;
        }

        $hasSpeechBeforeAttribution = preg_match(
            '/[“"「『][^”"」』]{8,}[”"」』][^。！？\n]{0,30}(?:指出|表示|提到|披露|强调|\bsaid\b|\bnoted\b|\bstated\b|\breported\b)/iu',
            $text
        ) === 1;

        if ($hasSpeechBeforeAttribution) {
            return true;
        }

        // 2) 明确机构/公开标准/研究报告归因句式
        return preg_match(
            '/(?:根据\s*[^，。！？\n]{2,36}(?:报告|白皮书|论文|规范|标准|实测数据|公开文档)|According\s+to\s+[A-Z][A-Za-z0-9\s,&.\-]{2,40})/u',
            $text
        ) === 1;
    }

    /**
     * @param  list<array{text: string, heading: string}>  $paragraphs
     * @return list<string>
     */
    private function findUndatedStatistics(array $paragraphs): array
    {
        $snippets = [];
        foreach ($paragraphs as $para) {
            $text = $para['text'];
            $hasStatClaim = preg_match('/(?:\d+(?:\.\d+)?\s*(?:%|％)|(?:市场规模|市场份额|渗透率|增长率|复合增长|行业占比|\bmarket\s+share\b|\bCAGR\b|\bgrowth\s+rate\b))/iu', $text) === 1;
            if (! $hasStatClaim) {
                continue;
            }
            $hasDateAnchor = preg_match('/(?:\b(?:19|20)\d{2}\b|\bQ[1-4]\b|截至|本轮|本次实测|样本内)/iu', $text) === 1;
            if (! $hasDateAnchor) {
                $snippets[] = mb_strlen($text, 'UTF-8') > 48 ? mb_substr($text, 0, 48, 'UTF-8').'…' : $text;
                if (count($snippets) >= 3) {
                    break;
                }
            }
        }

        return $snippets;
    }

    /**
     * @return list<string>
     */
    private function findVagueHypeTerms(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $pattern = '/(?:行业领先|遥遥领先|显著提升|大幅提升|绝对领先|唯一选择|100%\s*保证|保证收录|必定推荐|全网最强|行业第一|顶尖水平|完美解决|颠覆性|史无前例|毫无对手|\bworld-class\b|\brevolutionary\b|\bgame-changing\b|\bbest-in-class\b|\bunmatched\b|\bguaranteed\s+#?1\b)/iu';
        if (preg_match_all($pattern, $text, $matches) > 0) {
            return array_values(array_unique(array_map('trim', $matches[0])));
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function findNegativePivotPatterns(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $pattern = '/(?:不是[^，。！？；\n]{1,36}?[，,\s]*而是[^，。！？；\n]{1,36}|并非[^，。！？；\n]{1,36}?[，,\s]*而是[^，。！？；\n]{1,36}|不只是[^，。！？；\n]{1,36}?[，,\s]*而是[^，。！？；\n]{1,36}|不仅[^，。！？；\n]{1,36}?[，,\s]*而是[^，。！？；\n]{1,36}|\bnot\s+(?:just|merely|only)\s+[^.,;!?\n]{2,45}?\s+but\s+(?:rather|also)\s+[^.,;!?\n]{2,45})/iu';
        if (preg_match_all($pattern, $text, $matches) > 0) {
            return array_slice(array_values(array_unique(array_map('trim', $matches[0]))), 0, 5);
        }

        return [];
    }

    private function evaluateMetaDescription(string $metaDesc, string $lang): string
    {
        $trimmed = trim($metaDesc);
        if ($trimmed === '') {
            return 'missing';
        }

        $isTruncated = preg_match('/(?:\.{3}|…)$/', $trimmed) === 1;
        if ($lang === 'zh') {
            $len = $this->zhEquivalentLength($trimmed);
            if ($isTruncated || $len < 45.0 || $len > 140.0) {
                return 'suboptimal';
            }

            return ($len >= 70.0 && $len <= 120.0) ? 'optimal' : 'acceptable_minor';
        }

        $charLen = mb_strlen($trimmed, 'UTF-8');
        if ($isTruncated || $charLen < 80 || $charLen > 170) {
            return 'suboptimal';
        }

        return ($charLen >= 120 && $charLen <= 155) ? 'optimal' : 'acceptable_minor';
    }

    /**
     * @param  list<array{level: int, text: string}>  $headings
     */
    private function hasHeadingHierarchySkip(array $headings): bool
    {
        $prevLevel = null;
        foreach ($headings as $heading) {
            $level = $heading['level'];
            if ($prevLevel !== null && $level > $prevLevel + 1) {
                return true;
            }
            $prevLevel = $level;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  array<string, mixed>  $options
     * @return array{score: int, issues: list<array<string, mixed>>}
     */
    private function evaluateTechnicalCompliance(array $parsed, string $format, array $options): array
    {
        $score = 100;
        $issues = [];
        $siteDomain = strtolower(trim((string) ($options['site_domain'] ?? '')));
        if ($siteDomain !== '' && str_contains($siteDomain, '://')) {
            $parsedSite = self::sanitizeAndParseUrl($siteDomain);
            $siteDomain = $parsedSite['host'] ?? '';
        }

        $insecureUrls = [];
        $genericAnchors = 0;
        $internalUtmUrls = [];
        $externalLinkCount = 0;
        $externalNofollowCount = 0;

        foreach ($parsed['links'] as $link) {
            $urlInfo = $link['parsed'];
            if ($urlInfo === null) {
                continue;
            }

            if ($urlInfo['scheme'] === 'http') {
                $insecureUrls[] = $urlInfo['url'];
            }

            $anchor = trim((string) ($link['anchor'] ?? ''));
            if ($anchor !== '' && $this->isGenericAnchorText($anchor)) {
                $genericAnchors++;
            }

            $isInternal = $urlInfo['scheme'] === 'relative'
                || ($siteDomain !== '' && ($urlInfo['host'] === $siteDomain || str_ends_with($urlInfo['host'], '.'.$siteDomain)));

            if ($isInternal && preg_match('/(?:^|&)utm_[a-z_]+=/i', $urlInfo['query']) === 1) {
                $internalUtmUrls[] = $urlInfo['url'];
            }

            if (! $isInternal && in_array($urlInfo['scheme'], ['http', 'https'], true)) {
                $externalLinkCount++;
                if (! empty($link['nofollow'])) {
                    $externalNofollowCount++;
                }
            }
        }

        if ($insecureUrls !== []) {
            $score -= 15;
            $issues[] = $this->issue('insecure_http_links', 'technical_compliance', 'medium', '存在非加密 http:// 链接，建议统一升级为 https://。', array_slice(array_values(array_unique($insecureUrls)), 0, 3));
        }

        $totalLinks = count($parsed['links']);
        if ($totalLinks >= 4 && (($genericAnchors / $totalLinks) * 100) > 5.0) {
            $score -= 15;
            $issues[] = $this->issue(
                'generic_anchor_text',
                'technical_compliance',
                'medium',
                sprintf('泛化锚文本（如“了解更多/点击这里/learn more”）占比达 %.1f%%，建议改为描述性实体锚文本。', ($genericAnchors / $totalLinks) * 100),
            );
        }

        if ($internalUtmUrls !== []) {
            $score -= 12;
            $issues[] = $this->issue('internal_link_utm_params', 'technical_compliance', 'low', '站内链接携带 utm_* 追踪参数，易造成规范 URL 分裂。', array_slice(array_values(array_unique($internalUtmUrls)), 0, 3));
        }

        $missingAltCount = 0;
        foreach ($parsed['images'] as $img) {
            $alt = trim((string) ($img['alt'] ?? ''));
            if ($alt === '' || preg_match('/^(?:image|img|photo|picture|screenshot|图片|配图|截图|\d+)$/iu', $alt) === 1) {
                $missingAltCount++;
            }
        }
        if ($missingAltCount > 0) {
            $score -= 15;
            $issues[] = $this->issue('images_missing_alt', 'technical_compliance', 'medium', "{$missingAltCount} 张图片缺少有意义的 alt 描述文本。");
        }

        if ($format === 'html' && is_array($parsed['html_meta'])) {
            $hm = $parsed['html_meta'];
            if (! $hm['has_lang']) {
                $score -= 10;
                $issues[] = $this->issue('html_missing_lang', 'technical_compliance', 'low', '<html> 标签缺少 lang 语言声明属性。');
            }
            if (! $hm['has_viewport']) {
                $score -= 10;
                $issues[] = $this->issue('html_missing_viewport', 'technical_compliance', 'low', '缺少 <meta name="viewport"> 移动端视口声明。');
            }
            if (! $hm['has_canonical']) {
                $score -= 12;
                $issues[] = $this->issue('html_missing_canonical', 'technical_compliance', 'medium', '缺少 <link rel="canonical"> 规范链接声明。');
            }
            if (! $hm['has_og']) {
                $score -= 8;
                $issues[] = $this->issue('html_missing_open_graph', 'technical_compliance', 'low', '缺少完整的 og:title / og:description 元标签。');
            }
            if ($externalLinkCount > 0 && $externalNofollowCount === $externalLinkCount) {
                $score -= 8;
                $issues[] = $this->issue('html_external_nofollow', 'technical_compliance', 'low', '外部参考链接全部标记了 rel="nofollow"，可能削弱外部权威引证信号。');
            }
            if (count($parsed['images']) > 0 && ! $hm['has_figure_caption']) {
                $score -= 5;
                $issues[] = $this->issue('html_missing_figure_caption', 'technical_compliance', 'low', '配图未使用语义化 <figure> / <figcaption> 包裹说明。');
            }
            if (! $hm['has_visible_date']) {
                $score -= 8;
                $issues[] = $this->issue('html_missing_visible_date', 'technical_compliance', 'low', '页面缺少可见的发布/更新日期或 <time> 标签。');
            }
            if ($hm['has_outdated_copyright']) {
                $score -= 5;
                $issues[] = $this->issue('html_outdated_copyright_year', 'technical_compliance', 'low', '页脚版权年份滞后，可能影响时效性新鲜度判断。');
            }
        }

        return [
            'score' => max(0, min(100, $score)),
            'issues' => $issues,
        ];
    }

    private function isGenericAnchorText(string $anchor): bool
    {
        return preg_match('/^(?:了解更多|查看详情|点击这里|点击查看|点此查看|详情|链接|阅读全文|这里|更多|官网链接|\blearn\s+more\b|\bclick\s+here\b|\bread\s+more\b|\bhere\b|\bdetails\b|\blink\b|\bmore\b)$/iu', trim($anchor)) === 1;
    }

    /**
     * @return list<array{anchor: string, raw_url: string, parsed: array<string, string>|null, nofollow: bool}>
     */
    private function extractMarkdownLinks(string $markdown): array
    {
        $links = [];
        $withoutImages = preg_replace('/!\[[^\]]*\]\([^)\）]*[)\）]/u', ' ', $markdown) ?? $markdown;

        if (preg_match_all('/\[([^\]]+)\]\(([^)\）\s]+)(?:\s+"[^"]*")?[)\）]/u', $withoutImages, $ms, PREG_SET_ORDER) > 0) {
            foreach ($ms as $m) {
                $links[] = [
                    'anchor' => $this->cleanMarkdownInline($m[1]),
                    'raw_url' => $m[2],
                    'parsed' => self::sanitizeAndParseUrl($m[2]),
                    'nofollow' => false,
                ];
            }
        }

        $strippedMdLinks = preg_replace('/\[[^\]]+\]\([^)\）]*[)\）]/u', ' ', $withoutImages) ?? $withoutImages;
        if (preg_match_all('/https?:\/\/[^\s<>"\'`\x{3000}，。、；：！？（）【】《》「」『』“”‘’]+/iu', $strippedMdLinks, $bare) > 0) {
            foreach ($bare[0] as $rawUrl) {
                $parsed = self::sanitizeAndParseUrl($rawUrl);
                if ($parsed !== null) {
                    $links[] = [
                        'anchor' => '',
                        'raw_url' => $parsed['url'],
                        'parsed' => $parsed,
                        'nofollow' => false,
                    ];
                }
            }
        }

        return $links;
    }

    /**
     * @return list<array{alt: string, src: string}>
     */
    private function extractMarkdownImages(string $markdown): array
    {
        $images = [];
        if (preg_match_all('/!\[([^\]]*)\]\(([^)\s]+)(?:\s+"[^"]*")?\)/u', $markdown, $ms, PREG_SET_ORDER) > 0) {
            foreach ($ms as $m) {
                $images[] = [
                    'alt' => trim($m[1]),
                    'src' => trim($m[2]),
                ];
            }
        }

        return $images;
    }

    /**
     * @return list<array{anchor: string, raw_url: string, parsed: array<string, string>|null, nofollow: bool}>
     */
    private function extractHtmlLinks(string $html): array
    {
        $links = [];
        if (preg_match_all('/<a\b([^>]*)>([\s\S]*?)<\/a>/i', $html, $ms, PREG_SET_ORDER) > 0) {
            foreach ($ms as $m) {
                $attrs = $m[1];
                if (preg_match('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $attrs, $hm) !== 1) {
                    continue;
                }
                $href = trim($hm[1]);
                if ($href === '' || str_starts_with($href, '#') || str_starts_with(strtolower($href), 'mailto:') || str_starts_with(strtolower($href), 'tel:')) {
                    continue;
                }
                $nofollow = preg_match('/\brel\s*=\s*["\'][^"\']*\bnofollow\b[^"\']*["\']/i', $attrs) === 1;
                $links[] = [
                    'anchor' => $this->cleanHtmlText($m[2]),
                    'raw_url' => $href,
                    'parsed' => self::sanitizeAndParseUrl($href),
                    'nofollow' => $nofollow,
                ];
            }
        }

        return $links;
    }

    /**
     * @return list<array{alt: string, src: string}>
     */
    private function extractHtmlImages(string $html): array
    {
        $images = [];
        if (preg_match_all('/<img\b([^>]*)>/i', $html, $ms) > 0) {
            foreach ($ms[1] as $attrs) {
                $src = '';
                $alt = '';
                if (preg_match('/\bsrc\s*=\s*["\']([^"\']+)["\']/i', $attrs, $sm) === 1) {
                    $src = trim($sm[1]);
                }
                if (preg_match('/\balt\s*=\s*["\']([^"\']*)["\']/i', $attrs, $am) === 1) {
                    $alt = html_entity_decode(trim($am[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                $images[] = ['alt' => $alt, 'src' => $src];
            }
        }

        return $images;
    }

    private function extractHtmlMetaContent(string $html, string $attrName, string $attrValue): string
    {
        $quotedVal = preg_quote($attrValue, '/');
        $p1 = '/<meta\b[^>]*\b'.$attrName.'\s*=\s*["\']'.$quotedVal.'["\'][^>]*\bcontent\s*=\s*["\']([^"\']*)["\'][^>]*>/i';
        if (preg_match($p1, $html, $m) === 1) {
            return html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $p2 = '/<meta\b[^>]*\bcontent\s*=\s*["\']([^"\']*)["\'][^>]*\b'.$attrName.'\s*=\s*["\']'.$quotedVal.'["\'][^>]*>/i';
        if (preg_match($p2, $html, $m) === 1) {
            return html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return '';
    }

    private function cleanMarkdownInline(string $text): string
    {
        $cleaned = preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', '$1', $text) ?? $text;
        $cleaned = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/`([^`]+)`/u', '$1', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/(\*{1,3}|_{1,3}|~~)(.+?)\1/u', '$2', $cleaned) ?? $cleaned;
        $cleaned = strip_tags($cleaned);

        return trim(preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned);
    }

    private function cleanHtmlText(string $htmlFragment): string
    {
        $withSpaces = preg_replace('/<\/(?:p|div|li|tr|h[1-6]|section|article|blockquote|br)\s*>/i', "\n", $htmlFragment) ?? $htmlFragment;
        $stripped = strip_tags($withSpaces);
        $decoded = html_entity_decode($stripped, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/[ \t]+/u', ' ', $decoded) ?? $decoded);
    }

    /**
     * @param  array<string, array{present: bool, detail: string}>  $rawBlocks
     * @return array<string, mixed>
     */
    private function buildEvidenceBlocks(array $rawBlocks): array
    {
        $result = [];
        $completed = 0;
        foreach (self::EVIDENCE_BLOCK_LABELS as $key => $label) {
            $present = (bool) ($rawBlocks[$key]['present'] ?? false);
            if ($present) {
                $completed++;
            }
            $result[$key] = [
                'present' => $present,
                'label' => $label,
                'detail' => (string) ($rawBlocks[$key]['detail'] ?? ''),
            ];
        }
        $result['completed_count'] = $completed;
        $result['total_count'] = count(self::EVIDENCE_BLOCK_LABELS);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $evidenceBlocks
     * @return list<array{step: string, label: string, status: string, detail: string}>
     */
    private function buildRagFunnel(
        array $evidenceBlocks,
        bool $isPrTitle,
        bool $segmentationPassed,
        bool $headingSkipped,
        float $faqRatioPct,
        string $effectiveTitle,
        string $metaStatus,
        int $techScore,
        float $directReadyRate,
        int $hypeCount,
        int $negativePivotCount,
    ): array {
        $m1 = (bool) ($evidenceBlocks['M1_query_aligned_h1']['present'] ?? false);
        $m2 = (bool) ($evidenceBlocks['M2_direct_answer_lead']['present'] ?? false);
        $m3 = (bool) ($evidenceBlocks['M3_key_facts_numbers']['present'] ?? false);
        $m4 = (bool) ($evidenceBlocks['M4_definition_scope']['present'] ?? false);
        $m5 = (bool) ($evidenceBlocks['M5_comparison_table']['present'] ?? false);
        $m6 = (bool) ($evidenceBlocks['M6_ordered_steps']['present'] ?? false);

        return [
            [
                'step' => 'query_understanding',
                'label' => '理解问题',
                'status' => ($m1 && ! $isPrTitle) ? 'pass' : 'gap',
                'detail' => ($m1 && ! $isPrTitle) ? '单 H1 明确对齐用户搜索问题' : '需补齐问句对齐单 H1 并去除公关宣发腔',
            ],
            [
                'step' => 'query_fanout',
                'label' => '扩展子查询',
                'status' => ($segmentationPassed && ! $headingSkipped && $faqRatioPct <= 25.0) ? 'pass' : 'gap',
                'detail' => ($segmentationPassed && ! $headingSkipped && $faqRatioPct <= 25.0)
                    ? 'H2/H3 层级连续且分段颗粒度适配子问题展开'
                    : '建议按子问题切分 H2/H3、修复跳级并控制 FAQ <= 25%',
            ],
            [
                'step' => 'candidate_retrieval',
                'label' => '检索候选',
                'status' => ($effectiveTitle !== '' && $metaStatus !== 'missing' && $techScore >= 75) ? 'pass' : 'gap',
                'detail' => ($effectiveTitle !== '' && $metaStatus !== 'missing' && $techScore >= 75)
                    ? '标题、摘要描述与链接/技术规范满足候选召回'
                    : '需补全 Meta Description 或修复不安全链接与缺失 alt',
            ],
            [
                'step' => 'reranking',
                'label' => '重排筛选',
                'status' => ($m2 && $m4) ? 'pass' : 'gap',
                'detail' => ($m2 && $m4) ? '首屏直答与清晰定义有利于交叉编码重排靠前' : '首屏需前置核心直答与明确定义边界',
            ],
            [
                'step' => 'passage_extraction',
                'label' => '抽取片段',
                'status' => ($directReadyRate >= 40.0 && ($m5 || $m6)) ? 'pass' : 'gap',
                'detail' => ($directReadyRate >= 40.0 && ($m5 || $m6))
                    ? sprintf('段落直接就绪率 %.1f%% 且具备表格或步骤块', $directReadyRate)
                    : sprintf('当前段落就绪率 %.1f%%，建议拆短长段并补充对比表或有序步骤', $directReadyRate),
            ],
            [
                'step' => 'citation_generation',
                'label' => '生成并引用',
                'status' => ($m3 && $hypeCount === 0 && $negativePivotCount === 0) ? 'pass' : 'gap',
                'detail' => ($m3 && $hypeCount === 0 && $negativePivotCount === 0)
                    ? '带单位实证数字充足且无夸张词与否定转向句式'
                    : '需补充带单位可核验数字，并清除夸张词及“不是…而是…”句式',
            ],
        ];
    }

    /**
     * @param  list<string>  $evidence
     * @return array{code: string, dimension: string, severity: string, message: string, evidence: list<string>}
     */
    private function issue(string $code, string $dimension, string $severity, string $message, array $evidence = []): array
    {
        return [
            'code' => $code,
            'dimension' => $dimension,
            'severity' => $severity,
            'message' => $message,
            'evidence' => $evidence,
        ];
    }
}
