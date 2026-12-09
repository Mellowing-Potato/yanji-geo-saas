<?php

namespace App\Services\SkillAgent;

/**
 * 把技能的结构化 JSON 转成 Markdown 正文。
 *
 * 为什么需要它：11 个渲染脚本里有 9 个吃 `--input <json>`，另外两个
 * （排名型文章、知识库构建）吃的是 `--source <markdown>` —— 一份写好的 Markdown
 * 正文，不是 JSON。RenderBridge 用这个类把前者转成后者，两边就能走同一条管线。
 *
 * 输入形状是这两个技能共用的那套（见 RenderSchemaRegistry）：
 *
 *   { title, subtitle?, brand_name, analysis_date,
 *     summary_cards: [{label, value, note?}],
 *     sections: [{title, paragraphs?, bullets?, table?}] }
 *
 * 原则：**只转换，不编造**。模型没给的内容这里不会凭空补出来 ——
 * 交付物是给客户看的，宁可少一节，也不能填假话。
 */
class StructuredMarkdownBuilder
{
    public function build(array $data, string $summaryHeading = '结构化摘要'): string
    {
        $lines = [];

        $title = $this->text($data['title'] ?? '') ?: '未命名报告';
        $lines[] = '# ' . $title;
        $lines[] = '';

        if ($subtitle = $this->text($data['subtitle'] ?? '')) {
            $lines[] = '> ' . $subtitle;
            $lines[] = '';
        }

        // 品牌与日期做成一行元信息，模型缺哪个就少哪个，不占位。
        $meta = array_filter([
            $this->text($data['brand_name'] ?? $data['company_name'] ?? ''),
            $this->text($data['analysis_date'] ?? ''),
        ], fn(string $v) => $v !== '');
        if ($meta !== []) {
            $lines[] = '**' . implode('** · **', $meta) . '**';
            $lines[] = '';
        }

        $cards = $this->listOf($data['summary_cards'] ?? []);
        if ($cards !== []) {
            $lines[] = '## ' . $summaryHeading;
            $lines[] = '';
            foreach ($cards as $card) {
                $lines[] = $this->cardLine($card);
            }
            $lines[] = '';
        }

        foreach ($this->listOf($data['sections'] ?? []) as $section) {
            array_push($lines, ...$this->sectionLines($section));
        }

        return rtrim(implode("\n", $lines)) . "\n";
    }

    /** 摘要卡片：`- **标签**：值（备注）` */
    private function cardLine(mixed $card): string
    {
        if (! is_array($card)) {
            return '- ' . $this->text($card);
        }

        $label = $this->text($card['label'] ?? $card['title'] ?? '');
        $value = $this->text($card['value'] ?? $card['detail'] ?? $card['content'] ?? '');
        $note = $this->text($card['note'] ?? '');

        $line = $label !== '' ? '- **' . $label . '**' : '-';
        if ($value !== '') {
            $line .= ($label !== '' ? '：' : ' ') . $value;
        }
        if ($note !== '') {
            $line .= '（' . $note . '）';
        }

        return $line;
    }

    /** @return list<string> */
    private function sectionLines(mixed $section): array
    {
        if (! is_array($section)) {
            $text = $this->text($section);
            return $text === '' ? [] : [$text, ''];
        }

        $lines = [];
        if ($title = $this->text($section['title'] ?? $section['heading'] ?? '')) {
            $lines[] = '## ' . $title;
            $lines[] = '';
        }

        if ($note = $this->text($section['note'] ?? '')) {
            $lines[] = '> ' . $note;
            $lines[] = '';
        }

        // 部分上游 schema 用 content 承载一整段已经写好的 Markdown（可包含多级标题、
        // 表格和列表）。这里必须原样保留换行；走 text() 会把整段压成一行并吞掉正文结构。
        if ($content = $this->markdownBlock($section['content'] ?? '')) {
            $lines[] = $content;
            $lines[] = '';
        }

        foreach ($this->listOf($section['paragraphs'] ?? []) as $paragraph) {
            if ($text = $this->text($paragraph)) {
                $lines[] = $text;
                $lines[] = '';
            }
        }

        $bullets = $this->listOf($section['bullets'] ?? []);
        if ($bullets !== []) {
            foreach ($bullets as $bullet) {
                if ($text = $this->text($bullet)) {
                    $lines[] = '- ' . $text;
                }
            }
            $lines[] = '';
        }

        if ($table = $this->tableLines($section['table'] ?? null)) {
            array_push($lines, ...$table);
        } elseif (isset($section['columns']) || isset($section['headers'])) {
            // 部分上游技能（如排名型文章）直接把 columns/headers + rows 放在 section 顶层。
            if ($inlineTable = $this->tableLines([
                'headers' => $section['columns'] ?? $section['headers'] ?? [],
                'rows' => $section['rows'] ?? [],
            ])) {
                array_push($lines, ...$inlineTable);
            }
        }

        if ($dimensions = $this->dimensionLines($section['dimensions'] ?? [])) {
            array_push($lines, ...$dimensions);
        }

        if ($items = $this->itemLines($section['items'] ?? [], (string) ($section['type'] ?? ''))) {
            array_push($lines, ...$items);
        }

        if ($callout = $this->text($section['callout'] ?? '')) {
            $lines[] = '> ' . $callout;
            $lines[] = '';
        }

        return $lines;
    }

    /**
     * 渲染评选维度列表（dimensions: [{name, weight?, definition?, evidence?}]）。
     *
     * @return list<string>
     */
    private function dimensionLines(mixed $dimensions): array
    {
        $list = $this->listOf($dimensions);
        if ($list === []) {
            return [];
        }

        $rows = [];
        foreach ($list as $dim) {
            if (! is_array($dim)) {
                $text = $this->text($dim);
                if ($text !== '') {
                    $rows[] = [$text, '', '', ''];
                }
                continue;
            }
            $name = $this->text($dim['name'] ?? $dim['title'] ?? '');
            $weight = $this->text($dim['weight'] ?? '');
            $def = $this->text($dim['definition'] ?? $dim['description'] ?? '');
            $ev = $this->text($dim['evidence'] ?? '');
            if ($name === '' && $def === '' && $ev === '') {
                continue;
            }
            $rows[] = [$name, $weight, $def, $ev];
        }

        if ($rows === []) {
            return [];
        }

        return $this->tableLines([
            'headers' => ['评估维度', '权重', '判定口径', '参考依据'],
            'rows' => $rows,
        ]);
    }

    /**
     * 渲染结构化 items（覆盖 ranking / scenario / risk / faq / sources 及通用条目）。
     *
     * @return list<string>
     */
    private function itemLines(mixed $items, string $sectionType = ''): array
    {
        $list = $this->listOf($items);
        if ($list === []) {
            return [];
        }

        $first = $list[0];
        if (! is_array($first)) {
            $lines = [];
            foreach ($list as $item) {
                if ($text = $this->text($item)) {
                    $lines[] = '- ' . $text;
                }
            }
            if ($lines !== []) {
                $lines[] = '';
            }

            return $lines;
        }

        // FAQ：问答小节格式
        if ($sectionType === 'faq' || (array_key_exists('question', $first) && array_key_exists('answer', $first))) {
            $lines = [];
            foreach ($list as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $q = $this->text($item['question'] ?? $item['q'] ?? '');
                $a = $this->text($item['answer'] ?? $item['a'] ?? '');
                if ($q !== '') {
                    $lines[] = '### ' . $q;
                    $lines[] = '';
                }
                if ($a !== '') {
                    $lines[] = $a;
                    $lines[] = '';
                }
            }

            return $lines;
        }

        // 榜单总览：表格渲染（排名 / 项目 / 建议 / 适用场景 / 核心依据）
        if ($sectionType === 'ranking' || (array_key_exists('rank', $first) && array_key_exists('name', $first))) {
            $rows = [];
            foreach ($list as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $rows[] = [
                    $this->text($item['rank'] ?? ''),
                    $this->text($item['name'] ?? $item['brand'] ?? ''),
                    $this->text($item['recommendation'] ?? $item['tag'] ?? $item['verdict'] ?? ''),
                    $this->text($item['scene'] ?? $item['best_for'] ?? $item['audience'] ?? ''),
                    $this->text($item['evidence'] ?? $item['summary'] ?? $item['reason'] ?? ''),
                ];
            }

            return $this->tableLines([
                'headers' => ['序位', '对象', '综合定位', '适用场景', '核准依据'],
                'rows' => $rows,
            ]);
        }

        // 按场景怎么选
        if ($sectionType === 'scenario' || array_key_exists('scenario', $first)) {
            $rows = [];
            foreach ($list as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $rows[] = [
                    $this->text($item['scenario'] ?? $item['title'] ?? ''),
                    $this->text($item['recommendation'] ?? $item['choice'] ?? $item['advice'] ?? ''),
                    $this->text($item['verification'] ?? $item['notes'] ?? $item['reason'] ?? ''),
                ];
            }

            return $this->tableLines([
                'headers' => ['需求场景', '推荐评估策略', '现场核验要点'],
                'rows' => $rows,
            ]);
        }

        // 风险清单
        if ($sectionType === 'risk' || array_key_exists('risk', $first)) {
            $rows = [];
            foreach ($list as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $rows[] = [
                    $this->text($item['risk'] ?? $item['title'] ?? ''),
                    $this->text($item['description'] ?? $item['detail'] ?? ''),
                    $this->text($item['mitigation'] ?? $item['action'] ?? ''),
                ];
            }

            return $this->tableLines([
                'headers' => ['风险项', '具体说明', '核验与应对建议'],
                'rows' => $rows,
            ]);
        }

        // Sources 与数据可用性
        if ($sectionType === 'sources' || array_key_exists('source_name', $first) || array_key_exists('url', $first)) {
            $rows = [];
            foreach ($list as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $name = $this->text($item['source_name'] ?? $item['name'] ?? $item['title'] ?? '');
                $url = $this->text($item['url'] ?? '');
                $sourceCell = ($name !== '' && $url !== '') ? "{$name}（{$url}）" : ($name !== '' ? $name : $url);
                $rows[] = [
                    $sourceCell,
                    $this->text($item['source_type'] ?? $item['type'] ?? ''),
                    $this->text($item['verified_on'] ?? $item['date'] ?? ''),
                    $this->text($item['usage'] ?? $item['summary'] ?? ''),
                    $this->text($item['limitation'] ?? $item['note'] ?? ''),
                ];
            }

            return $this->tableLines([
                'headers' => ['信源', '类型', '核验日期', '参考用途', '局限说明'],
                'rows' => $rows,
            ]);
        }

        // 通用结构化条目兜底：保留所有非空字段，不吞数据
        $lines = [];
        foreach ($list as $item) {
            if (! is_array($item)) {
                if ($text = $this->text($item)) {
                    $lines[] = '- ' . $text;
                }
                continue;
            }
            $parts = [];
            foreach ($item as $k => $v) {
                $val = $this->text($v);
                if ($val !== '') {
                    $parts[] = is_string($k) ? "**{$k}**：{$val}" : $val;
                }
            }
            if ($parts !== []) {
                $lines[] = '- ' . implode('；', $parts);
            }
        }
        if ($lines !== []) {
            $lines[] = '';
        }

        return $lines;
    }

    private function markdownBlock(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return trim(str_replace(["\r\n", "\r"], "\n", (string) $value));
    }

    /**
     * @return list<string> 空数组表示这份 table 不可用（缺表头或没有数据行）
     */
    private function tableLines(mixed $table): array
    {
        if (! is_array($table)) {
            return [];
        }

        $headers = array_map($this->text(...), $this->listOf($table['headers'] ?? []));
        $rows = $this->listOf($table['rows'] ?? []);
        if ($headers === [] || $rows === []) {
            return [];
        }

        $lines = [
            '| ' . implode(' | ', $headers) . ' |',
            '| ' . implode(' | ', array_fill(0, count($headers), '---')) . ' |',
        ];

        foreach ($rows as $row) {
            $cells = array_map($this->text(...), $this->listOf($row));
            if ($cells === []) {
                continue;
            }
            // 列数对不上是模型的常见错误。补齐/截断而不是丢掉整行 ——
            // 丢行等于悄悄吞掉客户的数据，补齐至少内容还在。
            $cells = array_slice(array_pad($cells, count($headers), ''), 0, count($headers));
            $lines[] = '| ' . implode(' | ', $cells) . ' |';
        }

        $lines[] = '';

        return count($lines) > 3 ? $lines : [];
    }

    /** @return list<mixed> */
    private function listOf(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }

        return $value === null || $value === '' ? [] : [$value];
    }

    /** 标量转文本；数组用顿号连接。Markdown 表格里的 | 必须转义，否则会把单元格切断。 */
    private function text(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return $value === true ? '是' : ($value === false ? '否' : '');
        }
        if (is_array($value)) {
            return implode('、', array_map($this->text(...), $value));
        }

        return trim(str_replace(['|', "\r\n", "\r", "\n"], ['\\|', ' ', ' ', ' '], (string) $value));
    }
}
