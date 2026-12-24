<?php

namespace App\Services\Reports;

/**
 * PR-1A：确定性推荐位次解析与「未配置高频推荐候选实体」抽取器（0 模型调用）。
 *
 * 设计契约：
 *  1. 严格解析有序推荐条目（Markdown 编号列表、中文编号、多级编号标题），
 *     跨分组小节保持全局单调递增 1-based rank（如「一、产区A 1/2」「二、产区B 1」算第 3 而非重复第 1）；
 *  2. 命中实体时优先匹配条目标题（heading_text），再匹配条目正文（body_span），
 *     避免「相比竞品A，本品B更……」把 A 误算到 B 的位置；
 *  3. 纯段落体（无有序列表）不伪造列表排位，仅按实体首次出现字符位置排序并标为 first_mention_order；
 *  4. 有序列表中抽取未配置候选品牌时过滤停用词、建议短语、参考文献区块及已配置实体名称/别名，
 *     结果仅作「待人工确认的候选」，严禁自动计入 SOV 分母。
 */
final class AiVisibilityAnswerRankingExtractor
{
    public const MAX_CANDIDATES_PER_STRATUM = 15;

    private const MAX_ITEM_RANK_NUMBER = 50;

    private const EXCERPT_MAX_CHARS = 180;

    private const EXCLUDED_SECTION_PATTERN = '/^(?:参考来源|参考文献|引用来源|数据来源|信息来源|扩展阅读|references?|sources?)(?:\s|$|[：:（(])/iu';

    private const ADVICE_SECTION_PATTERN = '/(?:避坑|选购建议|选型建议|挑选指南|如何挑选|如何选择|注意事项|合作模式|收费模式|常见问题|选择标准|挑选标准|评估维度|选型要点|签约注意|怎么选|如何避坑)/iu';

    /**
     * @var list<string>
     */
    private const STOPWORD_CANDIDATES = [
        '选购建议', '选型建议', '购买建议', '避坑指南', '核心优势', '总结', '结语',
        '注意事项', '常见误区', '常见问题', '对比总结', '推荐理由', '适用场景', '适用人群',
        '核心特点', '主要特点', '产品特点', '核心功能', '主要功能', '价格参考', '参考价格',
        '性价比', '售后服务', '资质认证', '品牌实力', '用户口碑', '综合评价', '综合推荐',
        '推荐结论', '选型要点', '选购要点', '选购指南', '挑选指南', '挑选建议', '挑选方法',
        '评测标准', '评测维度', '评价维度', '行业趋势', '市场现状', '参考来源', '参考文献',
        '数据来源', '官方渠道', '其他品牌', '其他推荐', '补充说明', '温馨提示', '免责声明',
        '实地考察', '对照数据', '慎重选择', '谨慎选择', '签订合同', '合同条款', '报价透明',
        '需求梳理', '效果复盘', '全案代运营', '半托管', '服务流程', '交付标准', '验收标准',
        '核心能力', '真实案例', '合作模式', '收费标准', '沟通效率', '团队规模', '风险提示',
        '优势', '劣势', '缺点', '优点', '特点', '简介', '概述', '背景', '说明', '结论',
        '建议', '提示', '备注',
        'summary', 'conclusion', 'tips', 'recommendation', 'overview', 'faq',
    ];

    private const ADVICE_PREFIX_PATTERN = '/^(?:建议|优先|注意|如果|如何|为什么|什么|是否|可以|需要|应该|选择|对比|查看|了解|避免|重点|明确|确认|核实|评估|测试|实地|对照|慎重|谨慎|签订|警惕|区分|切勿|不要|谨防|核验|考察|验证|关注|查验|规避|拒绝|合理|综合|按需|根据|结合|看|查|问|比|第[一二三四五六七八九十]+步|步骤)/u';

    private const NON_ENTITY_PHRASE_PATTERN = '/["“”\'‘’][^"“”\'‘’]*(?:保证|承诺|交付|运营|涨粉|播放量|对比|爆款|保量|免费)/u';

    private const CLOSING_PARAGRAPH_PATTERN = '/^(?:总结|结语|综上|总体而言|补充说明|温馨提示|免责声明|备注|建议)(?:[：:，,。]|\s)/u';

    private const TRIM_EDGE_PUNCT_PATTERN = '/^[\s·•\-—：:、，,。；;！!？?()（）【】\[\]「」『』"\']+|[\s·•\-—：:、，,。；;！!？?()（）【】\[\]「」『』"\']+$/u';

    /**
     * 解析回答中的有序推荐条目，跨分组小节分配全局连续 1-based rank。
     *
     * @return list<array{rank: int, marker_number: int, heading_text: string, body_span: string}>
     */
    public function extractOrderedItems(string $answerText): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $answerText);
        if (trim($normalized) === '') {
            return [];
        }

        $lines = explode("\n", $normalized);
        $items = [];
        $currentIndex = null;
        $currentKind = null;
        $sawBlankLine = false;
        $inExcludedSection = false;
        $inAdviceSection = false;
        $globalRank = 0;

        foreach ($lines as $rawLine) {
            $trimmed = trim($rawLine);

            if ($trimmed === '') {
                $sawBlankLine = true;
                if ($currentIndex !== null) {
                    $items[$currentIndex]['body_lines'][] = '';
                }
                continue;
            }

            // Markdown 分隔线：结束当前条目正文范围
            if (preg_match('/^(?:[-*_]\s*){3,}$/u', $trimmed) === 1) {
                $currentIndex = null;
                $currentKind = null;
                $sawBlankLine = false;
                continue;
            }

            // Markdown 标题：先判断是否为编号条目（### 1. ...），否则视为分组/章节标题
            if (preg_match('/^#{1,6}\s+(.+)$/u', $trimmed, $headingMatch) === 1) {
                $headingContent = trim($headingMatch[1]);
                $parsedNumbered = $this->parseNumberedMarker($headingContent);
                if ($parsedNumbered !== null) {
                    if ($inExcludedSection) {
                        $currentIndex = null;
                        $currentKind = null;
                        $sawBlankLine = false;
                        continue;
                    }
                    $globalRank++;
                    $items[] = [
                        'rank' => $globalRank,
                        'marker_number' => $parsedNumbered['number'],
                        'heading_text' => $parsedNumbered['rest'],
                        'in_advice_section' => $inAdviceSection,
                        'body_lines' => [],
                    ];
                    $currentIndex = count($items) - 1;
                    $currentKind = 'heading';
                    $sawBlankLine = false;
                    continue;
                }

                $currentIndex = null;
                $currentKind = null;
                $sawBlankLine = false;
                $cleanSectionTitle = $this->stripMarkdownFormatting($headingContent);
                $inExcludedSection = preg_match(self::EXCLUDED_SECTION_PATTERN, $cleanSectionTitle) === 1;
                $inAdviceSection = ! $inExcludedSection && preg_match(self::ADVICE_SECTION_PATTERN, $cleanSectionTitle) === 1;
                continue;
            }

            // 裸中文分组标题（如「一、华东产区」），仅刷新章节状态，不重置全局 rank
            if (preg_match('/^[一二三四五六七八九十]+[、.．]\s*(.+)$/u', $trimmed, $cnSectionMatch) === 1) {
                $currentIndex = null;
                $currentKind = null;
                $sawBlankLine = false;
                $cleanSectionTitle = $this->stripMarkdownFormatting($cnSectionMatch[1]);
                $inExcludedSection = preg_match(self::EXCLUDED_SECTION_PATTERN, $cleanSectionTitle) === 1;
                $inAdviceSection = ! $inExcludedSection && preg_match(self::ADVICE_SECTION_PATTERN, $cleanSectionTitle) === 1;
                continue;
            }

            // 顶级有序列表项（不支持缩进子列表充当顶级推荐位次）
            $leadingSpaces = strspn($rawLine, " \t");
            if ($leadingSpaces <= 1) {
                $parsedItem = $this->parseNumberedMarker($trimmed);
                if ($parsedItem !== null) {
                    if ($inExcludedSection) {
                        $currentIndex = null;
                        $currentKind = null;
                        $sawBlankLine = false;
                        continue;
                    }
                    $globalRank++;
                    $items[] = [
                        'rank' => $globalRank,
                        'marker_number' => $parsedItem['number'],
                        'heading_text' => $parsedItem['rest'],
                        'in_advice_section' => $inAdviceSection,
                        'body_lines' => [],
                    ];
                    $currentIndex = count($items) - 1;
                    $currentKind = 'list';
                    $sawBlankLine = false;
                    continue;
                }
            }

            // 空行后的非缩进段落：结束列表项范围，或在总结/结语段前结束标题项范围
            if ($currentIndex !== null && $leadingSpaces <= 1) {
                $plainLine = $this->stripMarkdownFormatting($trimmed);
                if ($currentKind === 'list' && $sawBlankLine) {
                    $currentIndex = null;
                    $currentKind = null;
                    $sawBlankLine = false;
                    continue;
                }
                if (preg_match(self::CLOSING_PARAGRAPH_PATTERN, $plainLine) === 1) {
                    $currentIndex = null;
                    $currentKind = null;
                    $sawBlankLine = false;
                    continue;
                }
            }

            $sawBlankLine = false;
            if ($currentIndex !== null && ! $inExcludedSection) {
                $items[$currentIndex]['body_lines'][] = $trimmed;
            }
        }

        return array_map(static function (array $item): array {
            $bodyText = trim(implode("\n", array_filter(
                $item['body_lines'],
                static fn (string $line): bool => $line !== '',
            )));

            return [
                'rank' => $item['rank'],
                'marker_number' => $item['marker_number'],
                'heading_text' => $item['heading_text'],
                'in_advice_section' => (bool) ($item['in_advice_section'] ?? false),
                'body_span' => $bodyText,
            ];
        }, $items);
    }

    /**
     * 对单条合格联网回答执行确定性排位与未配置候选品牌抽取。
     *
     * @param  list<array<string, mixed>>  $entities
     * @param  array<string, array<string, mixed>>  $entityHits
     * @return array{
     *   entity_rankings: array<string, array{rank_position: ?int, is_top1: bool, is_top3: bool, ranking_basis: string}>,
     *   unconfigured_candidates: list<array{normalized_key: string, name: string, rank_position: int, is_top3: bool, excerpt: string}>
     * }
     */
    public function analyze(string $answerText, array $entities, array $entityHits): array
    {
        $orderedItems = $this->extractOrderedItems($answerText);
        $entityRankings = $this->resolveEntityRankings($answerText, $entities, $entityHits, $orderedItems);
        $unconfiguredCandidates = $orderedItems !== []
            ? $this->extractUnconfiguredCandidates($orderedItems, $entities)
            : [];

        return [
            'entity_rankings' => $entityRankings,
            'unconfigured_candidates' => $unconfiguredCandidates,
        ];
    }

    /**
     * 透明确定性位次加权分：Top-1=1.0、Top-2..3=0.65、Top-4..5=0.35、Top-6+/未入榜提及=0.20、未提及=0.0。
     */
    public function weightForRank(?int $rankPosition, bool $mentioned): float
    {
        if (! $mentioned) {
            return 0.0;
        }
        if ($rankPosition === 1) {
            return 1.0;
        }
        if ($rankPosition !== null && $rankPosition <= 3) {
            return 0.65;
        }
        if ($rankPosition !== null && $rankPosition <= 5) {
            return 0.35;
        }

        return 0.20;
    }

    /**
     * @param  list<array<string, mixed>>  $entities
     * @param  array<string, array<string, mixed>>  $entityHits
     * @param  list<array{rank: int, marker_number: int, heading_text: string, body_span: string}>  $orderedItems
     * @return array<string, array{rank_position: ?int, is_top1: bool, is_top3: bool, ranking_basis: string}>
     */
    private function resolveEntityRankings(
        string $answerText,
        array $entities,
        array $entityHits,
        array $orderedItems,
    ): array {
        $rankings = [];
        $mentionedEntities = [];

        foreach ($entities as $index => $entity) {
            $key = (string) $entity['key'];
            $mentioned = (bool) ($entityHits[$key]['mentioned'] ?? false);
            if (! $mentioned) {
                $rankings[$key] = [
                    'rank_position' => null,
                    'is_top1' => false,
                    'is_top3' => false,
                    'ranking_basis' => 'not_mentioned',
                ];
                continue;
            }
            $mentionedEntities[$key] = [
                'order' => $index,
                'terms' => $this->extractEntityTermStrings($entity),
            ];
        }

        if ($mentionedEntities === []) {
            return $rankings;
        }

        if ($orderedItems !== []) {
            $matchedInList = [];
            foreach ($mentionedEntities as $key => $meta) {
                $rank = $this->findEarliestItemRank($orderedItems, $meta['terms']);
                if ($rank !== null) {
                    $matchedInList[$key] = $rank;
                }
            }

            if ($matchedInList !== []) {
                foreach ($mentionedEntities as $key => $_meta) {
                    if (isset($matchedInList[$key])) {
                        $rank = $matchedInList[$key];
                        $rankings[$key] = [
                            'rank_position' => $rank,
                            'is_top1' => $rank === 1,
                            'is_top3' => $rank <= 3,
                            'ranking_basis' => 'ordered_list',
                        ];
                    } else {
                        $rankings[$key] = [
                            'rank_position' => null,
                            'is_top1' => false,
                            'is_top3' => false,
                            'ranking_basis' => 'unranked_mention',
                        ];
                    }
                }

                return $rankings;
            }
        }

        // 纯段落体（或有序列表未命中任何已配置实体）：按首次出现字符位置排序
        $offsets = [];
        foreach ($mentionedEntities as $key => $meta) {
            $offset = $this->firstEntityTermOffset($answerText, $meta['terms']);
            if ($offset !== null) {
                $offsets[] = [
                    'key' => $key,
                    'offset' => $offset,
                    'order' => $meta['order'],
                ];
            }
        }

        usort($offsets, static function (array $a, array $b): int {
            if ($a['offset'] !== $b['offset']) {
                return $a['offset'] <=> $b['offset'];
            }

            return $a['order'] <=> $b['order'];
        });

        $rankCursor = 1;
        $rankedKeys = [];
        foreach ($offsets as $entry) {
            $key = $entry['key'];
            $rankedKeys[$key] = true;
            $rankings[$key] = [
                'rank_position' => $rankCursor,
                'is_top1' => $rankCursor === 1,
                'is_top3' => $rankCursor <= 3,
                'ranking_basis' => 'first_mention_order',
            ];
            $rankCursor++;
        }

        foreach ($mentionedEntities as $key => $_meta) {
            if (! isset($rankedKeys[$key])) {
                $rankings[$key] = [
                    'rank_position' => null,
                    'is_top1' => false,
                    'is_top3' => false,
                    'ranking_basis' => 'unranked_mention',
                ];
            }
        }

        return $rankings;
    }

    /**
     * @param  list<array{rank: int, marker_number: int, heading_text: string, body_span: string}>  $orderedItems
     * @param  list<string>  $terms
     */
    private function findEarliestItemRank(array $orderedItems, array $terms): ?int
    {
        if ($terms === []) {
            return null;
        }

        // 1. 优先匹配条目标题主名（例如 **云杉ERP**：…… 中的「云杉ERP」），防止「相比XX」造成误排
        foreach ($orderedItems as $item) {
            $titlePart = $this->extractHeadingLeadTitle($item['heading_text']);
            if ($titlePart !== '' && $this->textContainsAnyTerm($titlePart, $terms)) {
                return $item['rank'];
            }
        }

        // 2. 再匹配条目标题行其余描述文本
        foreach ($orderedItems as $item) {
            $heading = $this->stripMarkdownFormatting($item['heading_text']);
            if ($this->textContainsAnyTerm($heading, $terms)) {
                return $item['rank'];
            }
        }

        // 3. 标题未命中时再回退检查条目正文
        foreach ($orderedItems as $item) {
            $body = $this->stripMarkdownFormatting($item['body_span']);
            if ($body !== '' && $this->textContainsAnyTerm($body, $terms)) {
                return $item['rank'];
            }
        }

        return null;
    }

    /**
     * @param  list<array{rank: int, marker_number: int, heading_text: string, body_span: string}>  $orderedItems
     * @param  list<array<string, mixed>>  $entities
     * @return list<array{normalized_key: string, name: string, rank_position: int, is_top3: bool, excerpt: string}>
     */
    private function extractUnconfiguredCandidates(array $orderedItems, array $entities): array
    {
        $configuredNormalized = $this->buildConfiguredNormalizedSet($entities);
        $configuredTerms = $this->buildConfiguredTermList($entities);
        $stopwordSet = array_flip(array_map([$this, 'normalizeLookupKey'], self::STOPWORD_CANDIDATES));

        $seen = [];
        $candidates = [];

        foreach ($orderedItems as $item) {
            if (! empty($item['in_advice_section'])) {
                continue;
            }
            $rawName = $this->extractCandidateNameFromHeading($item['heading_text']);
            if ($rawName === null) {
                continue;
            }

            $key = $this->normalizeLookupKey($rawName);
            if ($key === '' || isset($stopwordSet[$key]) || isset($configuredNormalized[$key])) {
                continue;
            }
            if ($this->textContainsAnyTerm($rawName, $configuredTerms)) {
                continue;
            }
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $excerptSource = trim($this->stripMarkdownFormatting($item['heading_text']).($item['body_span'] !== '' ? ' '.$this->stripMarkdownFormatting($item['body_span']) : ''));
            $excerpt = mb_strlen($excerptSource, 'UTF-8') > self::EXCERPT_MAX_CHARS
                ? mb_substr($excerptSource, 0, self::EXCERPT_MAX_CHARS, 'UTF-8').'…'
                : $excerptSource;

            $candidates[] = [
                'normalized_key' => $key,
                'name' => $rawName,
                'rank_position' => $item['rank'],
                'is_top3' => $item['rank'] <= 3,
                'excerpt' => $excerpt,
            ];
        }

        return $candidates;
    }

    private function extractCandidateNameFromHeading(string $headingText): ?string
    {
        $trimmed = trim($headingText);
        if ($trimmed === '') {
            return null;
        }

        $candidate = null;

        // 1. 优先提取行首加粗主体（如 **星河智造**：……）
        if (preg_match('/^\*\*([^*\n]{1,40})\*\*/u', $trimmed, $boldMatch) === 1) {
            $candidate = $boldMatch[1];
        } elseif (preg_match('/^__([^_\n]{1,40})__/u', $trimmed, $underMatch) === 1) {
            $candidate = $underMatch[1];
        } elseif (preg_match('/^[【\[「『]([^】\]」』]{1,32})[】\]」』]/u', $trimmed, $bracketMatch) === 1) {
            // 2. 其次提取行首书名号/方括号主体
            $candidate = $bracketMatch[1];
        } else {
            // 3. 回退提取分隔符前的短标题词
            $plain = $this->stripMarkdownFormatting($trimmed);
            $parts = preg_split('/(?:[：:——]|—|\s+-\s+|[（(，,。；;])/u', $plain, 2);
            $candidate = is_array($parts) && isset($parts[0]) ? $parts[0] : $plain;
        }

        $clean = $this->stripMarkdownFormatting((string) $candidate);
        $clean = preg_replace(self::TRIM_EDGE_PUNCT_PATTERN, '', $clean) ?? $clean;
        $clean = trim($clean);

        if ($clean === '') {
            return null;
        }

        $len = mb_strlen($clean, 'UTF-8');
        if ($len < 2 || $len > 24) {
            return null;
        }

        // 拒绝纯数字、URL 或含斜杠/域名路径的片段
        if (preg_match('/^\d+(?:\.\d+)?$/u', $clean) === 1) {
            return null;
        }
        if (preg_match('/https?:\/\/|www\.|\.[a-z]{2,}\//iu', $clean) === 1) {
            return null;
        }

        // 拒绝明显的操作建议、避坑引号长短语或问句短语
        if (preg_match(self::ADVICE_PREFIX_PATTERN, $clean) === 1) {
            return null;
        }
        if (preg_match(self::NON_ENTITY_PHRASE_PATTERN, $clean) === 1) {
            return null;
        }
        if (str_contains($clean, '？') || str_contains($clean, '?')) {
            return null;
        }

        return $clean;
    }

    /**
     * @return array{number: int, rest: string}|null
     */
    private function parseNumberedMarker(string $text): ?array
    {
        $number = null;
        $rest = null;

        if (preg_match('/^(\d{1,2})[、．]\s*(.+)$/u', $text, $m) === 1) {
            $number = (int) $m[1];
            $rest = $m[2];
        } elseif (preg_match('/^(\d{1,2})[.)]\s+(.+)$/u', $text, $m) === 1) {
            $number = (int) $m[1];
            $rest = $m[2];
        } elseif (preg_match('/^(\d{1,2})）\s*(.+)$/u', $text, $m) === 1) {
            $number = (int) $m[1];
            $rest = $m[2];
        } elseif (preg_match('/^（(\d{1,2})）\s*(.+)$/u', $text, $m) === 1) {
            $number = (int) $m[1];
            $rest = $m[2];
        } elseif (preg_match('/^\((\d{1,2})\)\s*(.+)$/u', $text, $m) === 1) {
            $number = (int) $m[1];
            $rest = $m[2];
        }

        if ($number === null || $number < 1 || $number > self::MAX_ITEM_RANK_NUMBER) {
            return null;
        }

        $rest = trim((string) $rest);
        if ($rest === '') {
            return null;
        }

        return [
            'number' => $number,
            'rest' => $rest,
        ];
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return list<string>
     */
    private function extractEntityTermStrings(array $entity): array
    {
        $terms = [];
        foreach ($entity['terms'] ?? [] as $entry) {
            $term = is_array($entry) ? (string) ($entry['term'] ?? '') : (string) $entry;
            $term = trim($term);
            if ($term !== '') {
                $terms[] = $term;
            }
        }

        return $terms;
    }

    /**
     * @param  list<array<string, mixed>>  $entities
     * @return array<string, true>
     */
    private function buildConfiguredNormalizedSet(array $entities): array
    {
        $set = [];
        foreach ($entities as $entity) {
            $name = trim((string) ($entity['name'] ?? ''));
            if ($name !== '' && ! str_contains($name, '（未设置）')) {
                $set[$this->normalizeLookupKey($name)] = true;
            }
            foreach ($entity['aliases'] ?? [] as $alias) {
                $clean = trim((string) $alias);
                if ($clean !== '') {
                    $set[$this->normalizeLookupKey($clean)] = true;
                }
            }
            foreach ($this->extractEntityTermStrings($entity) as $term) {
                $set[$this->normalizeLookupKey($term)] = true;
            }
        }

        unset($set['']);

        return $set;
    }

    /**
     * @param  list<array<string, mixed>>  $entities
     * @return list<string>
     */
    private function buildConfiguredTermList(array $entities): array
    {
        $terms = [];
        foreach ($entities as $entity) {
            foreach ($this->extractEntityTermStrings($entity) as $term) {
                $terms[] = $term;
            }
        }

        return array_values(array_unique($terms));
    }

    /**
     * @param  list<string>  $terms
     */
    private function textContainsAnyTerm(string $text, array $terms): bool
    {
        foreach ($terms as $term) {
            if ($this->textContainsEntityTerm($text, $term)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $terms
     */
    private function firstEntityTermOffset(string $text, array $terms): ?int
    {
        $minOffset = null;
        foreach ($terms as $term) {
            $quoted = preg_quote($term, '/');
            $prefix = preg_match('/^[A-Za-z0-9]/', $term) === 1 ? '(?<![A-Za-z0-9])' : '';
            $suffix = preg_match('/[A-Za-z0-9]$/', $term) === 1 ? '(?![A-Za-z0-9])' : '';
            if (preg_match('/'.$prefix.$quoted.$suffix.'/iu', $text, $match, PREG_OFFSET_CAPTURE) === 1) {
                $offset = (int) $match[0][1];
                if ($minOffset === null || $offset < $minOffset) {
                    $minOffset = $offset;
                }
            }
        }

        return $minOffset;
    }

    private function textContainsEntityTerm(string $text, string $term): bool
    {
        $quoted = preg_quote($term, '/');
        $prefix = preg_match('/^[A-Za-z0-9]/', $term) === 1 ? '(?<![A-Za-z0-9])' : '';
        $suffix = preg_match('/[A-Za-z0-9]$/', $term) === 1 ? '(?![A-Za-z0-9])' : '';

        return preg_match('/'.$prefix.$quoted.$suffix.'/iu', $text) === 1;
    }

    private function extractHeadingLeadTitle(string $headingText): string
    {
        $trimmed = trim($headingText);
        if ($trimmed === '') {
            return '';
        }

        if (preg_match('/^\*\*([^*\n]{1,60})\*\*/u', $trimmed, $boldMatch) === 1) {
            return trim($this->stripMarkdownFormatting($boldMatch[1]));
        }
        if (preg_match('/^__([^_\n]{1,60})__/u', $trimmed, $underMatch) === 1) {
            return trim($this->stripMarkdownFormatting($underMatch[1]));
        }

        $plain = $this->stripMarkdownFormatting($trimmed);
        $parts = preg_split('/(?:[：:——]|—|\s+-\s+|[（(])/u', $plain, 2);

        return trim(is_array($parts) && isset($parts[0]) ? $parts[0] : $plain);
    }

    private function stripMarkdownFormatting(string $text): string
    {
        $clean = preg_replace('/\[([^\]]+)\]\([^)]+\)/u', '$1', $text) ?? $text;
        $clean = preg_replace('/[*_`~]/u', '', $clean) ?? $clean;

        return trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean);
    }

    private function normalizeLookupKey(string $value): string
    {
        $lower = mb_strtolower(trim($value), 'UTF-8');

        return preg_replace('/\s+/u', '', $lower) ?? $lower;
    }
}
