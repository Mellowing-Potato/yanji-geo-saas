<?php

namespace App\Services\Content;

use App\Models\Article;
use App\Models\Project;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * M4：标题 GEO 确定性评估、结构化标题套件组装与站内防蚕食查重（纯 PHP、零模型调用、零外部依赖）。
 *
 * 覆盖：
 * 1. 中英等宽字数（中文/全角 = 1.0，ASCII = 0.5，推荐区间 20.0–32.0）；
 * 2. PR 自嗨宣发腔检测（含“重磅发布/发布新品/launches”且缺用户检索提问词）；
 * 3. 模糊绝对词与禁用否定转向句式（“不是…而是…”等）拦截；
 * 4. GEOLab 实证 6 维加权评分（intent_match 30% / citation_potential 18% / entity_clarity 16% / differentiation 16% / compliance 12% / freshness 8%）；
 * 5. 同租户同项目非回收站、未软删文章（title + seo_title）防蚕食相似度查重（>= 0.65 返回冲突文章 ID 与标题）。
 */
final class TitleGeoEvaluator
{
    public const CANNIBALIZATION_THRESHOLD = 0.65;

    public const OPTIMAL_MIN_EQUIV_LEN = 20.0;

    public const OPTIMAL_MAX_EQUIV_LEN = 32.0;

    public const ACCEPTABLE_MIN_EQUIV_LEN = 12.0;

    public const ACCEPTABLE_MAX_EQUIV_LEN = 38.0;

    /**
     * GEOLab 实证 6 维权重（总和 1.00，intent_match 占 30%）。
     *
     * @var array<string, float>
     */
    public const GEOLAB_WEIGHTS = [
        'intent_match' => 0.30,
        'citation_potential' => 0.18,
        'entity_clarity' => 0.16,
        'differentiation' => 0.16,
        'compliance' => 0.12,
        'freshness' => 0.08,
    ];

    /**
     * 批量生成结构化标题套件（同一项目仅预加载 1 次非回收站文章语料，避免 N+1 查询）。
     *
     * @param  list<string|array<string, mixed>>  $candidates
     * @param  array{
     *   tenant_id?: int|null,
     *   project_id?: int|null,
     *   exclude_article_id?: int|null,
     *   brand_name?: string|null,
     *   keywords?: list<string>,
     *   style?: string|null
     * }  $options
     * @return list<array<string, mixed>>
     */
    public function buildPackages(array $candidates, array $options = []): array
    {
        $tenantId = isset($options['tenant_id']) ? (int) $options['tenant_id'] : null;
        $projectId = isset($options['project_id']) ? (int) $options['project_id'] : null;
        $excludeArticleId = isset($options['exclude_article_id']) ? (int) $options['exclude_article_id'] : null;

        $corpus = $this->loadProjectArticleCorpus($tenantId, $projectId, $excludeArticleId);

        $packages = [];
        foreach (array_values($candidates) as $index => $candidate) {
            $packages[] = $this->buildPackage($candidate, [
                ...$options,
                'default_id' => 'T'.($index + 1),
            ], $corpus);
        }

        return $packages;
    }

    /**
     * 为单条候选标题（字符串或结构化数组）构建完整标题套件。
     *
     * @param  string|array<string, mixed>  $candidate
     * @param  array<string, mixed>  $options
     * @param  list<array{id: int, title: string, seo_title: string, status: string}>|null  $preloadedCorpus
     * @return array<string, mixed>
     */
    public function buildPackage(string|array $candidate, array $options = [], ?array $preloadedCorpus = null): array
    {
        $item = is_array($candidate) ? $candidate : ['title' => $candidate];
        $title = trim((string) ($item['title'] ?? ''));
        $id = trim((string) ($item['id'] ?? $options['default_id'] ?? 'T1'));
        if ($id === '') {
            $id = 'T1';
        }

        $materialTitleId = isset($item['material_title_id']) && is_numeric($item['material_title_id'])
            ? (int) $item['material_title_id']
            : null;

        $brandName = trim((string) ($options['brand_name'] ?? ''));
        $keywords = array_values(array_filter(
            array_map(static fn ($k): string => trim((string) $k), is_array($options['keywords'] ?? null) ? $options['keywords'] : []),
            static fn (string $k): bool => $k !== '',
        ));

        $scores = is_array($item['scores'] ?? null) ? $item['scores'] : null;
        $eval = $this->evaluateTitle($title, [
            ...$options,
            'scores' => $scores,
        ], $preloadedCorpus);

        $contentType = $this->inferContentType($title, (string) ($item['type'] ?? ''));
        $recommendedSkillId = match ($contentType) {
            'comparison' => 'yao-geo-comparison-builder',
            'ranking' => 'yao-geo-ranking-article-builder',
            default => 'yao-geo-explainer-builder',
        };

        $h1 = trim((string) ($item['h1'] ?? '')) ?: $title;
        $seoTitle = trim((string) ($item['seo_title'] ?? ''));
        if ($seoTitle === '') {
            $seoTitle = $this->deriveSeoTitle($title, $brandName);
        }

        $metaDescription = trim((string) ($item['meta_description'] ?? ''));
        if ($metaDescription === '') {
            $metaDescription = $this->deriveMetaDescription(
                $title,
                $contentType,
                trim((string) ($item['intent'] ?? '')),
                trim((string) ($item['scenario'] ?? '')),
                $keywords,
            );
        }

        $ogTitle = trim((string) ($item['og_title'] ?? '')) ?: $seoTitle;
        $ogDescription = trim((string) ($item['og_description'] ?? '')) ?: $metaDescription;

        $requiredBlocks = $this->normalizeRequiredEvidenceBlocks(
            $item['required_evidence_blocks'] ?? null,
            $title,
            $contentType,
        );

        return [
            'id' => $id,
            'material_title_id' => $materialTitleId,
            'title' => $title,
            'seo_title' => $seoTitle,
            'h1' => $h1,
            'meta_description' => $metaDescription,
            'og_title' => $ogTitle,
            'og_description' => $ogDescription,
            'recommended_content_type' => $contentType,
            'recommended_skill_id' => $recommendedSkillId,
            'required_evidence_blocks' => $requiredBlocks,
            'geo_eval' => $eval,
        ];
    }

    /**
     * 对单条标题执行纯确定性 GEO 质量与站内防蚕食评估。
     *
     * @param  array<string, mixed>  $options
     * @param  list<array{id: int, title: string, seo_title: string, status: string}>|null  $preloadedCorpus
     * @return array<string, mixed>
     */
    public function evaluateTitle(string $title, array $options = [], ?array $preloadedCorpus = null): array
    {
        $trimmed = trim($title);
        $equivLen = $this->zhEquivalentLength($trimmed);
        $lengthStatus = $this->lengthStatus($equivLen);
        $isOptimalLen = $lengthStatus === 'optimal';

        $prHits = $this->findPrToneHits($trimmed);
        $hasQueryCue = $this->hasUserQueryIntentCue($trimmed);
        $isPrTone = $prHits !== [] && ! $hasQueryCue;

        $vagueAbsolutes = $this->findVagueHypeTerms($trimmed);
        $negativePivots = $this->findNegativePivotPatterns($trimmed);

        $scores = is_array($options['scores'] ?? null) ? $options['scores'] : null;
        $weighted = $scores !== null ? $this->computeGeolabWeightedScore($scores) : null;

        $corpus = $preloadedCorpus;
        if ($corpus === null && (isset($options['tenant_id']) || isset($options['project_id']))) {
            $corpus = $this->loadProjectArticleCorpus(
                isset($options['tenant_id']) ? (int) $options['tenant_id'] : null,
                isset($options['project_id']) ? (int) $options['project_id'] : null,
                isset($options['exclude_article_id']) ? (int) $options['exclude_article_id'] : null,
            );
        }

        $cannibalization = $this->detectCannibalization($trimmed, $corpus);

        $deterministicScore = 100;
        $issues = [];

        if ($trimmed === '') {
            $deterministicScore = 0;
            $issues[] = '标题为空，无法用于检索或引用对齐。';
        } else {
            if ($lengthStatus === 'too_short' || $lengthStatus === 'too_long') {
                $deterministicScore -= 20;
                $issues[] = sprintf('标题等宽字数为 %.1f（推荐 20–32 字，英文约 40–64 字符）。', $equivLen);
            } elseif ($lengthStatus === 'acceptable') {
                $deterministicScore -= 8;
            }

            if (! $hasQueryCue) {
                $deterministicScore -= 10;
            }

            if ($isPrTone) {
                $deterministicScore -= 25;
                $issues[] = '标题偏公关宣发腔（含“'.implode(' / ', $prHits).'”且缺少用户检索提问词）。';
            }

            if ($vagueAbsolutes !== []) {
                $deterministicScore -= 20;
                $issues[] = '命中模糊绝对或夸大承诺词：'.implode('、', $vagueAbsolutes).'。';
            }

            if ($negativePivots !== []) {
                $deterministicScore -= 15;
                $issues[] = '包含禁用否定转向句式（建议直接陈述定义或能力，不使用“不是…而是…”）。';
            }

            if ($cannibalization['has_conflict']) {
                $deterministicScore -= 20;
                $topConflict = $cannibalization['conflicts'][0];
                $issues[] = sprintf(
                    '与站内已有文章 #%d《%s》高度重合（相似度 %.0f%%），存在同项目关键词蚕食风险。',
                    $topConflict['article_id'],
                    $topConflict['title'],
                    $topConflict['similarity'] * 100,
                );
            }
        }

        return [
            'zh_equiv_len' => $equivLen,
            'length_status' => $lengthStatus,
            'is_optimal_length' => $isOptimalLen,
            'has_query_intent_cue' => $hasQueryCue,
            'is_pr_tone' => $isPrTone,
            'pr_tone_hits' => $prHits,
            'vague_absolutes' => $vagueAbsolutes,
            'negative_pivots' => $negativePivots,
            'editorial_scores_provided' => $weighted !== null,
            'geolab_weights' => self::GEOLAB_WEIGHTS,
            'weighted_score_5' => $weighted['score_5'] ?? null,
            'weighted_score_100' => $weighted['score_100'] ?? null,
            'deterministic_score' => max(0, min(100, $deterministicScore)),
            'cannibalization' => $cannibalization,
            'issues' => $issues,
        ];
    }

    public function zhEquivalentLength(string $text): float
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

    public function lengthStatus(float $equivLen): string
    {
        if ($equivLen < self::ACCEPTABLE_MIN_EQUIV_LEN) {
            return 'too_short';
        }
        if ($equivLen > self::ACCEPTABLE_MAX_EQUIV_LEN) {
            return 'too_long';
        }
        if ($equivLen >= self::OPTIMAL_MIN_EQUIV_LEN && $equivLen <= self::OPTIMAL_MAX_EQUIV_LEN) {
            return 'optimal';
        }

        return 'acceptable';
    }

    public function isPrSelfCongratulatoryTitle(string $title): bool
    {
        return $this->findPrToneHits($title) !== [] && ! $this->hasUserQueryIntentCue($title);
    }

    /**
     * @return list<string>
     */
    public function findPrToneHits(string $title): array
    {
        if (trim($title) === '') {
            return [];
        }

        $pattern = '/(?:发布新品|重磅发布|正式发布|震撼发布|盛大发布|隆重推出|全新推出|盛大开启|喜报|斩获|荣获|圆满落幕|战略签约|\blaunches\b|\bannounces\b|\bunveils\b|\bproud\s+to\s+announce\b)/iu';
        if (preg_match_all($pattern, $title, $matches) > 0) {
            return array_values(array_unique(array_map('trim', $matches[0])));
        }

        return [];
    }

    public function hasUserQueryIntentCue(string $title): bool
    {
        if (trim($title) === '') {
            return false;
        }

        return preg_match(
            '/(?:如何|怎么|怎样|什么|哪些|为什么|为何|多少|是否|能不能|对比|选型|指南|评测|解析|区别|实测|教程|方案|盘点|哪家|步骤|排查|[?？]|\bhow\b|\bwhat\b|\bwhy\b|\bwhich\b|\bwhen\b|\bvs\.?\b|\bversus\b|\bguide\b|\bcomparison\b|\breview\b|\bchecklist\b)/iu',
            $title,
        ) === 1;
    }

    /**
     * @return list<string>
     */
    public function findVagueHypeTerms(string $text): array
    {
        if (trim($text) === '') {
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
    public function findNegativePivotPatterns(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        $pattern = '/(?:不是[^，。！？；\n]{1,36}?[，,\s]*而是[^，。！？；\n]{1,36}|并非[^，。！？；\n]{1,36}?[，,\s]*而是[^，。！？；\n]{1,36}|不只是[^，。！？；\n]{1,36}?[，,\s]*而是[^，。！？；\n]{1,36}|不仅[^，。！？；\n]{1,36}?[，,\s]*而是[^，。！？；\n]{1,36}|\bnot\s+(?:just|merely|only)\s+[^.,;!?\n]{2,45}?\s+but\s+(?:(?:rather|also)\s+)?[^.,;!?\n]{2,45})/iu';
        if (preg_match_all($pattern, $text, $matches) > 0) {
            return array_slice(array_values(array_unique(array_map('trim', $matches[0]))), 0, 5);
        }

        return [];
    }

    /**
     * 按 GEOLab 实证权重（intent_match 30%）计算 6 维加权编辑评分。
     *
     * @param  array<string, mixed>  $scores
     * @return array{score_5: float, score_100: int, weights: array<string, float>}|null
     */
    public function computeGeolabWeightedScore(array $scores): ?array
    {
        $weightedSum = 0.0;
        foreach (self::GEOLAB_WEIGHTS as $key => $weight) {
            if (! isset($scores[$key]) || (! is_int($scores[$key]) && ! is_float($scores[$key]))) {
                return null;
            }
            $val = (float) $scores[$key];
            if ($val < 0.0 || $val > 5.0) {
                return null;
            }
            $weightedSum += $val * $weight;
        }

        $score5 = round($weightedSum, 2);

        return [
            'score_5' => $score5,
            'score_100' => (int) round($weightedSum * 20),
            'weights' => self::GEOLAB_WEIGHTS,
        ];
    }

    /**
     * 计算两条标题的字符 n-gram / 词元混合 Jaccard 相似度（0.0–1.0）。
     */
    public function similarity(string $titleA, string $titleB): float
    {
        $normA = $this->normalizeForSimilarity($titleA);
        $normB = $this->normalizeForSimilarity($titleB);

        if ($normA['compact'] === '' || $normB['compact'] === '') {
            return 0.0;
        }
        if ($normA['compact'] === $normB['compact']) {
            return 1.0;
        }

        $gramSim = $this->jaccard($normA['grams'], $normB['grams']);
        $tokenSim = $this->jaccard($normA['tokens'], $normB['tokens']);

        return round(max($gramSim, ($gramSim * 0.5) + ($tokenSim * 0.5)), 4);
    }

    /**
     * 预加载同租户、同项目下非回收站且未软删除的文章标题语料（显式核验项目归属，严防跨租户穿透）。
     *
     * @return list<array{id: int, title: string, seo_title: string, status: string}>|null
     */
    public function loadProjectArticleCorpus(?int $tenantId, ?int $projectId, ?int $excludeArticleId = null): ?array
    {
        if ($tenantId === null || $tenantId <= 0 || $projectId === null || $projectId <= 0) {
            return null;
        }

        try {
            if (! Schema::hasTable('projects') || ! Schema::hasTable('articles')) {
                return null;
            }

            $ownsProject = Project::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereKey($projectId)
                ->exists();

            if (! $ownsProject) {
                return null;
            }

            $query = Article::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('project_id', $projectId)
                ->whereNull('deleted_at')
                ->where('status', '!=', Article::STATUS_RECYCLED)
                ->orderBy('id');

            if ($excludeArticleId !== null && $excludeArticleId > 0) {
                $query->where('id', '!=', $excludeArticleId);
            }

            $rows = $query->get(['id', 'title', 'seo_title', 'status']);

            return $rows->map(static fn (Article $article): array => [
                'id' => (int) $article->id,
                'title' => trim((string) $article->title),
                'seo_title' => trim((string) ($article->seo_title ?? '')),
                'status' => (string) $article->status,
            ])->values()->all();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  list<array{id: int, title: string, seo_title: string, status: string}>|null  $corpus
     * @return array{
     *   checked: bool,
     *   threshold: float,
     *   has_conflict: bool,
     *   max_similarity: float,
     *   conflicts: list<array{article_id: int, title: string, seo_title: ?string, matched_field: string, similarity: float, status: string}>
     * }
     */
    private function detectCannibalization(string $candidateTitle, ?array $corpus): array
    {
        if ($corpus === null) {
            return [
                'checked' => false,
                'threshold' => self::CANNIBALIZATION_THRESHOLD,
                'has_conflict' => false,
                'max_similarity' => 0.0,
                'conflicts' => [],
            ];
        }

        if ($candidateTitle === '' || $corpus === []) {
            return [
                'checked' => true,
                'threshold' => self::CANNIBALIZATION_THRESHOLD,
                'has_conflict' => false,
                'max_similarity' => 0.0,
                'conflicts' => [],
            ];
        }

        $conflicts = [];
        $maxSimilarity = 0.0;

        foreach ($corpus as $row) {
            $titleSim = $row['title'] !== '' ? $this->similarity($candidateTitle, $row['title']) : 0.0;
            $seoSim = $row['seo_title'] !== '' ? $this->similarity($candidateTitle, $row['seo_title']) : 0.0;

            $bestSim = max($titleSim, $seoSim);
            $matchedField = $seoSim > $titleSim ? 'seo_title' : 'title';

            if ($bestSim > $maxSimilarity) {
                $maxSimilarity = $bestSim;
            }

            if ($bestSim >= self::CANNIBALIZATION_THRESHOLD) {
                $conflicts[] = [
                    'article_id' => $row['id'],
                    'title' => $row['title'] !== '' ? $row['title'] : $row['seo_title'],
                    'seo_title' => $row['seo_title'] !== '' ? $row['seo_title'] : null,
                    'matched_field' => $matchedField,
                    'similarity' => round($bestSim, 2),
                    'status' => $row['status'],
                ];
            }
        }

        usort($conflicts, static fn (array $a, array $b): int => ($b['similarity'] <=> $a['similarity']) ?: ($a['article_id'] <=> $b['article_id']));

        return [
            'checked' => true,
            'threshold' => self::CANNIBALIZATION_THRESHOLD,
            'has_conflict' => $conflicts !== [],
            'max_similarity' => round($maxSimilarity, 2),
            'conflicts' => array_slice($conflicts, 0, 5),
        ];
    }

    /**
     * @return array{compact: string, grams: list<string>, tokens: list<string>}
     */
    private function normalizeForSimilarity(string $text): array
    {
        $lower = mb_strtolower(trim($text), 'UTF-8');
        if ($lower === '') {
            return ['compact' => '', 'grams' => [], 'tokens' => []];
        }

        $cleaned = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $lower) ?? '';
        $cleaned = trim(preg_replace('/\s+/u', ' ', $cleaned) ?? '');
        $compact = str_replace(' ', '', $cleaned);
        if ($compact === '') {
            return ['compact' => '', 'grams' => [], 'tokens' => []];
        }

        $hasCjk = preg_match('/[\x{4E00}-\x{9FFF}]/u', $compact) === 1;
        $grams = [];
        $tokens = [];

        if (preg_match_all('/[a-z0-9]+/u', $cleaned, $wordMatches) > 0) {
            foreach ($wordMatches[0] as $word) {
                $tokens[] = 'w:'.$word;
                $grams[] = 'w:'.$word;
                $wLen = strlen($word);
                if ($wLen >= 3) {
                    for ($i = 0; $i <= $wLen - 3; $i++) {
                        $grams[] = 'g3:'.substr($word, $i, 3);
                    }
                }
            }
        }

        if ($hasCjk) {
            $chars = preg_split('//u', $compact, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($chars as $ch) {
                if (preg_match('/[\x{4E00}-\x{9FFF}]/u', $ch) === 1) {
                    $tokens[] = 'c:'.$ch;
                }
            }
            $charCount = count($chars);
            if ($charCount === 1) {
                $grams[] = 'c2:'.$chars[0];
            } else {
                for ($i = 0; $i < $charCount - 1; $i++) {
                    $grams[] = 'c2:'.$chars[$i].$chars[$i + 1];
                }
            }
        }

        return [
            'compact' => $compact,
            'grams' => array_values(array_unique($grams)),
            'tokens' => array_values(array_unique($tokens)),
        ];
    }

    /**
     * @param  list<string>  $setA
     * @param  list<string>  $setB
     */
    private function jaccard(array $setA, array $setB): float
    {
        if ($setA === [] || $setB === []) {
            return 0.0;
        }

        $mapA = array_fill_keys($setA, true);
        $mapB = array_fill_keys($setB, true);

        $intersection = count(array_intersect_key($mapA, $mapB));
        $union = count($mapA + $mapB);

        return $union > 0 ? ($intersection / $union) : 0.0;
    }

    private function inferContentType(string $title, string $declaredType = ''): string
    {
        $haystack = $declaredType.' '.$title;
        if (preg_match('/(?:对比|比较|区别|差异|\bvs\.?\b|\bversus\b|\bcomparison\b|怎么选|选型对比)/iu', $haystack) === 1) {
            return 'comparison';
        }
        if (preg_match('/(?:榜单|盘点|排行|排名|推荐清单|\btop\s*\d+\b|哪家好|十大|主流方案盘点)/iu', $haystack) === 1) {
            return 'ranking';
        }

        return 'explainer';
    }

    private function deriveSeoTitle(string $title, string $brandName): string
    {
        if ($title === '' || $brandName === '') {
            return $title;
        }

        if (mb_stripos($title, $brandName, 0, 'UTF-8') !== false) {
            return $title;
        }

        $withBrand = $title.' | '.$brandName;
        if ($this->zhEquivalentLength($withBrand) <= self::OPTIMAL_MAX_EQUIV_LEN) {
            return $withBrand;
        }

        return $title;
    }

    /**
     * 生成零虚构的确定性摘要提纲（绝不编造百分比、价格或第三方评测结论）。
     *
     * @param  list<string>  $keywords
     */
    private function deriveMetaDescription(
        string $title,
        string $contentType,
        string $intent,
        string $scenario,
        array $keywords,
    ): string {
        if ($title === '') {
            return '';
        }

        $cleanTitle = preg_replace('/[？?。！!\s]+$/u', '', $title) ?? $title;
        $contextParts = array_values(array_filter([$scenario, $intent], static fn (string $v): bool => $v !== ''));
        $keywordHint = $keywords !== [] ? '（聚焦'.implode('、', array_slice($keywords, 0, 3)).'）' : '';

        if ($contentType === 'comparison') {
            return sprintf(
                '围绕「%s」%s梳理核心差异维度、适用场景边界与结构化选型核对要点，帮助团队在评估前统一对比基线。',
                $cleanTitle,
                $keywordHint,
            );
        }

        if ($contentType === 'ranking') {
            return sprintf(
                '围绕「%s」%s按公开可核验维度盘点代表性方案、适用条件与选型检查项，辅助建立客观评估清单。',
                $cleanTitle,
                $keywordHint,
            );
        }

        $contextPrefix = $contextParts !== [] ? '针对'.implode('与', $contextParts).'场景，' : '';

        return sprintf(
            '%s围绕「%s」%s给出清晰定义、适用边界、核心事实拆解与可执行操作步骤。',
            $contextPrefix,
            $cleanTitle,
            $keywordHint,
        );
    }

    /**
     * @return list<string>
     */
    private function normalizeRequiredEvidenceBlocks(mixed $provided, string $title, string $contentType): array
    {
        $validCodes = [
            'M1_query_aligned_h1',
            'M2_direct_answer_lead',
            'M3_key_facts_numbers',
            'M4_definition_scope',
            'M5_comparison_table',
            'M6_ordered_steps',
            'M7_attributed_quote',
            'M8_entity_fact_card',
        ];

        if (is_array($provided) && $provided !== []) {
            $filtered = array_values(array_intersect($validCodes, array_map('strval', $provided)));
            if ($filtered !== []) {
                return $filtered;
            }
        }

        $blocks = [
            'M1_query_aligned_h1',
            'M2_direct_answer_lead',
            'M3_key_facts_numbers',
            'M4_definition_scope',
        ];

        if (in_array($contentType, ['comparison', 'ranking'], true)
            || preg_match('/(?:对比|区别|选型|盘点|方案|\bvs\.?\b)/iu', $title) === 1) {
            $blocks[] = 'M5_comparison_table';
        }

        if (preg_match('/(?:如何|怎么|步骤|指南|排查|设置|部署|搭建|流程|清单|\bhow\b|\bsteps?\b|\bguide\b)/iu', $title) === 1
            || $contentType === 'explainer') {
            $blocks[] = 'M6_ordered_steps';
        }

        $blocks[] = 'M8_entity_fact_card';

        return array_values(array_unique($blocks));
    }
}
