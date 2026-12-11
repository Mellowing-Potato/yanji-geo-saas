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
     * @return array{
     *   items: list<array{question: string, is_branded: bool, brand_type: string, intent_tier: string, priority: string, source_cluster: ?string}>,
     *   warnings: list<string>,
     *   skipped_count: int,
     *   total_rows: int
     * }
     */
    public function parseFile(string $fullPath, string $originalFilename, int $maxQuestions = AiVisibilityQuestionSet::MAX_QUESTIONS): array
    {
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

        return $this->parseRows($rows, $maxQuestions);
    }

    /**
     * 解析纯 CSV 文本为固定问集待审草稿列表。
     *
     * @return array{
     *   items: list<array{question: string, is_branded: bool, brand_type: string, intent_tier: string, priority: string, source_cluster: ?string}>,
     *   warnings: list<string>,
     *   skipped_count: int,
     *   total_rows: int
     * }
     */
    public function parseCsvText(string $csvText, int $maxQuestions = AiVisibilityQuestionSet::MAX_QUESTIONS): array
    {
        return $this->parseRows($this->office->parseCsvRows($csvText), $maxQuestions);
    }

    /**
     * @param  list<list<string>>  $rows
     * @return array{
     *   items: list<array{question: string, is_branded: bool, brand_type: string, intent_tier: string, priority: string, source_cluster: ?string}>,
     *   warnings: list<string>,
     *   skipped_count: int,
     *   total_rows: int
     * }
     */
    public function parseRows(array $rows, int $maxQuestions = AiVisibilityQuestionSet::MAX_QUESTIONS): array
    {
        $limit = max(1, min(AiVisibilityQuestionSet::MAX_QUESTIONS, $maxQuestions));
        if ($rows === []) {
            throw ValidationException::withMessages([
                'file' => '文件中未解析到任何有效题目行，请下载模板核对列格式后重试。',
            ]);
        }

        $columnMap = $this->detectHeaderColumns($rows[0]);
        $startIndex = $columnMap['has_header'] ? 1 : 0;

        $items = [];
        $warnings = [];
        $seen = [];
        $skipped = 0;
        $totalDataRows = max(0, count($rows) - $startIndex);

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

            $isBranded = $this->parseBrandedFlag($rawBrand);
            $intentTier = $this->parseIntentTier($rawIntent);
            $priority = $this->parsePriority($rawPriority);
            $cluster = $rawCluster !== '' ? mb_substr($rawCluster, 0, 120, 'UTF-8') : null;

            $items[] = [
                'question' => $question,
                'is_branded' => $isBranded,
                'brand_type' => $isBranded ? 'branded' : 'unbranded',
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

        return [
            'items' => $items,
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
        $brandCol = null;
        $intentCol = null;
        $priorityCol = null;
        $clusterCol = null;

        foreach ($firstRow as $idx => $rawHeader) {
            $h = mb_strtolower(preg_replace('/[\s（）()\-_]+/u', '', trim($rawHeader)) ?? '', 'UTF-8');
            if ($h === '') {
                continue;
            }
            if ($questionCol === null && in_array($h, ['question', 'prompt', 'query', '问题', '监测问题', '题目', '问题文本', '提问'], true)) {
                $questionCol = $idx;
                continue;
            }
            if ($brandCol === null && in_array($h, ['brandtype', 'isbranded', 'branded', '是否含品牌词', '含品牌词', '品牌类型', '品牌词标记', '品牌词'], true)) {
                $brandCol = $idx;
                continue;
            }
            if ($intentCol === null && in_array($h, ['intenttier', 'intent', 'stage', '意图分层', '意图', '决策阶段', '阶段'], true)) {
                $intentCol = $idx;
                continue;
            }
            if ($priorityCol === null && in_array($h, ['priority', '优先级', '重要度', '等级'], true)) {
                $priorityCol = $idx;
                continue;
            }
            if ($clusterCol === null && in_array($h, ['sourcecluster', 'cluster', 'topic', 'category', '分组', '主题分组', '场景', '分类'], true)) {
                $clusterCol = $idx;
            }
        }

        if ($questionCol !== null) {
            return [
                'has_header' => true,
                'question' => $questionCol,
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

    private function parseBrandedFlag(string $raw): bool
    {
        $v = mb_strtolower(trim($raw), 'UTF-8');
        if ($v === '') {
            return false;
        }
        if (in_array($v, ['branded', 'true', '1', 'yes', 'y', '是', '含品牌', '含品牌词', '品牌词'], true)) {
            return true;
        }
        if (str_contains($v, '非品牌') || str_contains($v, 'unbranded') || str_contains($v, '不含')) {
            return false;
        }

        return str_contains($v, '含品牌');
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
