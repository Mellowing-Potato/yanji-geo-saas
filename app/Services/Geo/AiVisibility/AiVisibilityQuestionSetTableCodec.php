<?php

namespace App\Services\Geo\AiVisibility;

use App\Exceptions\IngestionFailure;
use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Services\Knowledge\OfficeDocumentExtractor;
use Illuminate\Validation\ValidationException;

/**
 * 固定问集 CSV / XLSX 表格编解码器（零模型调用，零第三方依赖）：
 *  - 解析客户批量提供的 CSV（UTF-8 BOM / GB18030）与 XLSX（复用 OfficeDocumentExtractor），
 *    返回标准化待审草稿数组（由用户人工核对并勾选确认后才落库保存）；
 *  - 导出 UTF-8 BOM CSV 模板与不可变版本题目清单，并对公式前缀（= + - @ \t \r）转义防注入。
 */
final class AiVisibilityQuestionSetTableCodec
{
    public function __construct(
        private readonly OfficeDocumentExtractor $office = new OfficeDocumentExtractor,
    ) {}

    /**
     * 解析上传的 CSV / XLSX 文件为固定问集待审草稿列表。
     *
     * @param  list<string>  $brandTerms  可选项目品牌词/别名，当表格缺失品牌列或单元格为空时执行自动识别
     * @return array{
     *   items: list<array{question: string, is_branded: bool, brand_type: string, brand_auto_detected: bool, intent_tier: string, priority: string, source_cluster: ?string}>,
     *   brand_auto_detected: bool,
     *   warnings: list<string>,
     *   skipped_count: int,
     *   total_rows: int
     * }
     */
    public function parseFile(
        string $fullPath,
        string $originalFilename,
        int $maxQuestions = AiVisibilityQuestionSet::MAX_QUESTIONS,
        array $brandTerms = [],
    ): array {
        $ext = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        if (! in_array($ext, ['csv', 'xlsx'], true)) {
            throw ValidationException::withMessages([
                'file' => '仅支持上传 .csv 或 .xlsx 格式的问题清单文件。',
            ]);
        }

        try {
            if ($ext === 'xlsx') {
                $sheets = $this->office->extractXlsxRows($fullPath);
                $rows = [];
                foreach ($sheets as $sheet) {
                    if ($sheet['rows'] !== []) {
                        $rows = $sheet['rows'];
                        break;
                    }
                }
            } else {
                $raw = @file_get_contents($fullPath);
                $rows = is_string($raw) ? $this->office->parseCsvRows($raw) : [];
            }
        } catch (IngestionFailure $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        return $this->parseRows($rows, $maxQuestions, $brandTerms);
    }

    /**
     * 解析纯 CSV 文本为固定问集待审草稿列表。
     *
     * @param  list<string>  $brandTerms
     * @return array{
     *   items: list<array{question: string, is_branded: bool, brand_type: string, brand_auto_detected: bool, intent_tier: string, priority: string, source_cluster: ?string}>,
     *   brand_auto_detected: bool,
     *   warnings: list<string>,
     *   skipped_count: int,
     *   total_rows: int
     * }
     */
    public function parseCsvText(
        string $csvText,
        int $maxQuestions = AiVisibilityQuestionSet::MAX_QUESTIONS,
        array $brandTerms = [],
    ): array {
        return $this->parseRows($this->office->parseCsvRows($csvText), $maxQuestions, $brandTerms);
    }

    /**
     * @param  list<list<string>>  $rows
     * @param  list<string>  $brandTerms
     * @return array{
     *   items: list<array{question: string, is_branded: bool, brand_type: string, brand_auto_detected: bool, intent_tier: string, priority: string, source_cluster: ?string}>,
     *   brand_auto_detected: bool,
     *   warnings: list<string>,
     *   skipped_count: int,
     *   total_rows: int
     * }
     */
    public function parseRows(
        array $rows,
        int $maxQuestions = AiVisibilityQuestionSet::MAX_QUESTIONS,
        array $brandTerms = [],
    ): array {
        $limit = max(1, min(AiVisibilityQuestionSet::MAX_QUESTIONS, $maxQuestions));
        if ($rows === []) {
            throw ValidationException::withMessages([
                'file' => '文件中未解析到任何有效题目行，请下载模板核对列格式后重试。',
            ]);
        }

        $cleanBrandTerms = array_values(array_unique(array_filter(
            array_map(static fn ($t): string => trim((string) $t), $brandTerms),
            static fn (string $t): bool => $t !== '',
        )));

        $columnMap = $this->detectHeaderColumns($rows[0]);
        $startIndex = $columnMap['has_header'] ? 1 : 0;

        $items = [];
        $warnings = [];
        $seen = [];
        $skipped = 0;
        $totalDataRows = max(0, count($rows) - $startIndex);
        $autoDetectedBranded = 0;
        $autoDetectedUnbranded = 0;

        for ($i = $startIndex; $i < count($rows); $i++) {
            $row = $rows[$i];
            $rowNo = $i + 1;
            $question = trim((string) ($row[$columnMap['question']] ?? ''));
            if ($question === '') {
                $skipped++;
                continue;
            }

            if (mb_strlen($question, 'UTF-8') > 500) {
                $skipped++;
                $warnings[] = "第 {$rowNo} 行题目超过 500 字，已跳过。";
                continue;
            }

            $dedupKey = mb_strtolower($question, 'UTF-8');
            if (isset($seen[$dedupKey])) {
                $skipped++;
                $warnings[] = "第 {$rowNo} 行与前文重复，已自动去重。";
                continue;
            }

            if (count($items) >= $limit) {
                $remaining = count($rows) - $i;
                $warnings[] = "当前固定问集上限为 {$limit} 题，超出上限的其余 {$remaining} 行已截断。";
                break;
            }

            $seen[$dedupKey] = true;
            $rawBrand = $columnMap['brand'] !== null ? trim((string) ($row[$columnMap['brand']] ?? '')) : '';
            $rawIntent = $columnMap['intent'] !== null ? trim((string) ($row[$columnMap['intent']] ?? '')) : '';
            $rawPriority = $columnMap['priority'] !== null ? trim((string) ($row[$columnMap['priority']] ?? '')) : '';
            $rawCluster = $columnMap['cluster'] !== null ? trim((string) ($row[$columnMap['cluster']] ?? '')) : '';

            $brandAutoDetected = false;
            if (($columnMap['brand'] === null || $rawBrand === '') && $cleanBrandTerms !== []) {
                $isBranded = $this->containsBrandTerm($question, $cleanBrandTerms);
                $brandAutoDetected = true;
                if ($isBranded) {
                    $autoDetectedBranded++;
                } else {
                    $autoDetectedUnbranded++;
                }
            } else {
                $isBranded = $this->parseBrandedFlag($rawBrand);
            }

            $intentTier = $this->parseIntentTier($rawIntent);
            $priority = $this->parsePriority($rawPriority);
            $cluster = $rawCluster !== '' ? mb_substr($rawCluster, 0, 120, 'UTF-8') : null;

            $items[] = [
                'question' => $question,
                'is_branded' => $isBranded,
                'brand_type' => $isBranded ? 'branded' : 'unbranded',
                'brand_auto_detected' => $brandAutoDetected,
                'intent_tier' => $intentTier,
                'priority' => $priority,
                'source_cluster' => $cluster,
            ];
        }

        if ($items === []) {
            throw ValidationException::withMessages([
                'file' => '文件中未解析到可导入的有效题目，请确认至少包含一列非空监测问题。',
            ]);
        }

        $anyAutoDetected = ($autoDetectedBranded + $autoDetectedUnbranded) > 0;
        if ($anyAutoDetected) {
            $reasonPrefix = $columnMap['brand'] === null
                ? '表格缺少「是否含品牌词」列，'
                : '表格部分行的「是否含品牌词」为空，';
            array_unshift(
                $warnings,
                $reasonPrefix.'已按项目品牌词预判（含品牌词 '.$autoDetectedBranded.' 题、非品牌词 '.$autoDetectedUnbranded.' 题）；自动识别，保存前请人工复核。',
            );
        }

        return [
            'items' => $items,
            'brand_auto_detected' => $anyAutoDetected,
            'warnings' => array_slice($warnings, 0, 20),
            'skipped_count' => $skipped,
            'total_rows' => $totalDataRows,
        ];
    }

    /**
     * 生成 UTF-8 BOM CSV 导入模板（含中英文清晰示例行）。
     */
    public function templateCsv(): string
    {
        $rows = [
            ['序号', '问题', '是否含品牌词', '意图分层', '优先级', '主题分组'],
            ['1', '工商业储能系统选型最需要关注哪些核心参数？', '非品牌词', '研究认知', 'P0', '品类认知'],
            ['2', '主流工商业储能方案在交付周期和质保上有哪些区别？', '非品牌词', '方案对比', 'P1', '竞品对比'],
            ['3', '示例品牌标准版储能系统的参考价格和售后保障是什么？', '含品牌词', '购买决策', 'P0', '品牌转化'],
        ];

        return $this->encodeCsv($rows);
    }

    /**
     * 将不可变问集版本导出为防公式注入的 UTF-8 BOM CSV。
     */
    public function exportVersionCsv(AiVisibilityQuestionSetVersion $version): string
    {
        $rows = [
            ['序号', '问题', '是否含品牌词', '意图分层', '优先级', '主题分组'],
        ];

        $intentLabels = [
            AiVisibilityQuestionSetItem::INTENT_RESEARCH => '研究认知',
            AiVisibilityQuestionSetItem::INTENT_COMPARISON => '方案对比',
            AiVisibilityQuestionSetItem::INTENT_PURCHASE => '购买决策',
        ];

        $items = $version->items->sortBy('sort_order')->values();
        foreach ($items as $idx => $item) {
            $rows[] = [
                (string) ($idx + 1),
                (string) $item->question,
                $item->is_branded ? '含品牌词' : '非品牌词',
                $intentLabels[$item->intent_tier] ?? (string) $item->intent_tier,
                (string) $item->priority,
                (string) ($item->source_cluster ?? ''),
            ];
        }

        return $this->encodeCsv($rows);
    }

    /**
     * @param  list<string>  $firstRow
     * @return array{has_header: bool, question: int, brand: ?int, intent: ?int, priority: ?int, cluster: ?int}
     */
    private function detectHeaderColumns(array $firstRow): array
    {
        $questionCol = null;
        $keywordFallbackCol = null;
        $brandCol = null;
        $intentCol = null;
        $priorityCol = null;
        $clusterCol = null;

        $primaryQuestionAliases = [
            'question', 'prompt', 'prompts', 'query', 'testquestion', 'userprompt', 'userquery',
            '问题', '监测问题', '题目', '问题文本', '提问', '提示词', '提示语', '问句', '测试问题', '用户提问',
        ];
        $keywordFallbackAliases = ['核心词', '关键词', '搜索词', '查询词', 'keyword', 'keywords', 'corekeyword'];
        $brandAliases = [
            'brandtype', 'isbranded', 'branded', 'brand', 'wordtype', 'querytype', 'prompttype',
            '是否含品牌词', '是否品牌词', '含品牌词', '品牌类型', '品牌词标记', '品牌词', '品牌属性',
            '词性', '词性类型', '类型', '问题类型',
        ];
        $intentAliases = [
            'intenttier', 'intent', 'stage', 'sceneintent',
            '意图分层', '意图', '意图类型', '决策阶段', '漏斗阶段', '阶段', '场景意图', '用户意图',
        ];
        $priorityAliases = ['priority', '优先级', '重要度', '等级', '权重'];
        $clusterAliases = [
            'sourcecluster', 'cluster', 'topic', 'category', 'scene', 'scenario', 'group',
            '分组', '主题分组', '主题', '场景', '分类', '类目', '话题', '标签',
        ];

        foreach ($firstRow as $idx => $rawHeader) {
            $h = mb_strtolower(preg_replace('/[\s（）()\-_\/／]+/u', '', trim($rawHeader)) ?? '', 'UTF-8');
            if ($h === '') {
                continue;
            }
            if ($questionCol === null && in_array($h, $primaryQuestionAliases, true)) {
                $questionCol = $idx;
                continue;
            }
            if ($keywordFallbackCol === null && in_array($h, $keywordFallbackAliases, true)) {
                $keywordFallbackCol = $idx;
                continue;
            }
            if ($brandCol === null && in_array($h, $brandAliases, true)) {
                $brandCol = $idx;
                continue;
            }
            if ($intentCol === null && in_array($h, $intentAliases, true)) {
                $intentCol = $idx;
                continue;
            }
            if ($priorityCol === null && in_array($h, $priorityAliases, true)) {
                $priorityCol = $idx;
                continue;
            }
            if ($clusterCol === null && in_array($h, $clusterAliases, true)) {
                $clusterCol = $idx;
            }
        }

        $resolvedQuestionCol = $questionCol ?? $keywordFallbackCol;
        if ($resolvedQuestionCol !== null) {
            return [
                'has_header' => true,
                'question' => $resolvedQuestionCol,
                'brand' => $brandCol,
                'intent' => $intentCol,
                'priority' => $priorityCol,
                'cluster' => $clusterCol,
            ];
        }

        // 无表头回退：首列为数字序号且第二列非空时取第 2 列为问题，否则取第 1 列。
        $col0 = trim((string) ($firstRow[0] ?? ''));
        $offset = (ctype_digit($col0) && isset($firstRow[1]) && trim((string) $firstRow[1]) !== '') ? 1 : 0;

        return [
            'has_header' => false,
            'question' => $offset,
            'brand' => isset($firstRow[$offset + 1]) ? $offset + 1 : null,
            'intent' => isset($firstRow[$offset + 2]) ? $offset + 2 : null,
            'priority' => isset($firstRow[$offset + 3]) ? $offset + 3 : null,
            'cluster' => isset($firstRow[$offset + 4]) ? $offset + 4 : null,
        ];
    }

    /**
     * @param  list<string>  $brandTerms
     */
    private function containsBrandTerm(string $question, array $brandTerms): bool
    {
        foreach ($brandTerms as $term) {
            $quoted = preg_quote($term, '/');
            $prefix = preg_match('/^[A-Za-z0-9]/', $term) === 1 ? '(?<![A-Za-z0-9])' : '';
            $suffix = preg_match('/[A-Za-z0-9]$/', $term) === 1 ? '(?![A-Za-z0-9])' : '';
            if (preg_match('/'.$prefix.$quoted.$suffix.'/iu', $question) === 1) {
                return true;
            }
        }

        return false;
    }

    private function parseBrandedFlag(string $raw): bool
    {
        $v = mb_strtolower(trim($raw), 'UTF-8');
        if ($v === '') {
            return false;
        }
        if (
            str_contains($v, '非品牌')
            || str_contains($v, '无品牌')
            || str_contains($v, 'unbranded')
            || str_contains($v, 'non-brand')
            || str_contains($v, '不含')
            || in_array($v, ['泛词', '品类词', '行业词', '通用词', 'generic', 'false', '0', 'no', 'n', '否'], true)
        ) {
            return false;
        }
        if (in_array($v, ['branded', 'brand', 'true', '1', 'yes', 'y', '是', '含品牌', '含品牌词', '品牌词', '品牌'], true)) {
            return true;
        }

        return str_contains($v, '含品牌') || str_contains($v, '品牌词');
    }

    private function parseIntentTier(string $raw): string
    {
        $v = mb_strtolower(trim($raw), 'UTF-8');
        if ($v === '') {
            return AiVisibilityQuestionSetItem::INTENT_RESEARCH;
        }
        if (in_array($v, ['comparison', 'compare', '对比', '方案对比', '竞品对比', '评测'], true) || str_contains($v, '对比')) {
            return AiVisibilityQuestionSetItem::INTENT_COMPARISON;
        }
        if (in_array($v, ['purchase', 'buy', 'decision', '购买', '购买决策', '决策', '转化', '价格'], true) || str_contains($v, '购买') || str_contains($v, '决策')) {
            return AiVisibilityQuestionSetItem::INTENT_PURCHASE;
        }

        return AiVisibilityQuestionSetItem::INTENT_RESEARCH;
    }

    private function parsePriority(string $raw): string
    {
        $v = strtoupper(trim($raw));
        if (in_array($v, AiVisibilityQuestionSetItem::PRIORITIES, true)) {
            return $v;
        }
        if (in_array($v, ['高', 'HIGH', '核心', '0'], true)) {
            return 'P0';
        }
        if (in_array($v, ['低', 'LOW', '补充', '2'], true)) {
            return 'P2';
        }

        return 'P1';
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function encodeCsv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+b');
        if ($handle === false) {
            return '';
        }

        try {
            fwrite($handle, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                $safe = array_map([$this, 'neutralizeFormulaCell'], $row);
                fputcsv($handle, $safe, ',', '"', '');
            }
            rewind($handle);

            return (string) stream_get_contents($handle);
        } finally {
            fclose($handle);
        }
    }

    private function neutralizeFormulaCell(string $value): string
    {
        if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }
}
