<?php

namespace App\Services\Knowledge;

use App\Exceptions\IngestionFailure;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * 零新增依赖的安全 OOXML / CSV 解析器：
 *  - PPTX：按演示文稿真实页序提取正文段落、表格行与演讲者备注，返回每页字符偏移（page_starts）；
 *  - XLSX：解析共享字符串（含富文本）、多工作表与稀疏列坐标，同时服务知识库入库与 100 问表格导入；
 *  - CSV：自动去 UTF-8 BOM 并兼容 GB18030/GBK 中文导出，严格 RFC 4180 行列解析。
 *
 * 安全红线：
 *  - 限制 ZIP 条目数与单文件/总解压字节上限，防御压缩炸弹；
 *  - 拒绝任何含 <!DOCTYPE / <!ENTITY 的 XML，绝不开启 LIBXML_NOENT / LIBXML_DTDLOAD，防御 XXE；
 *  - 拒绝 ZIP 内路径穿越（../、反斜杠、绝对路径），仅读取规范 OOXML 子路径。
 */
final class OfficeDocumentExtractor
{
    public const MIME_PPTX = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';

    public const MIME_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public const MAX_ZIP_ENTRIES = 2000;

    public const MAX_SINGLE_XML_BYTES = 10 * 1024 * 1024;

    public const MAX_TOTAL_XML_BYTES = 30 * 1024 * 1024;

    private const MAX_XLSX_COLUMNS = 256;

    /**
     * 提取 PPTX 全部幻灯片的文字、表格与演讲者备注。
     *
     * @return array{text: string, pages: int, page_starts: array<int, int>}
     */
    public function extractPptx(string $fullPath): array
    {
        $zip = $this->openArchive($fullPath, 'PPTX');
        $bytesRead = 0;

        try {
            if ($zip->locateName('ppt/presentation.xml') === false) {
                throw new IngestionFailure('该文件不是有效的 PPTX 演示文稿（缺少 presentation.xml）。');
            }

            $slidePaths = $this->resolvePptxSlidePaths($zip, $bytesRead);
            if ($slidePaths === []) {
                throw new IngestionFailure('没能从这份 PPTX 文件里找到可解析的幻灯片页面。');
            }

            $sections = [];
            $pageStarts = [];
            $cursor = 0;
            $hasImages = false;
            $totalSlides = count($slidePaths);

            foreach ($slidePaths as $index => $slidePath) {
                $slideNumber = $index + 1;
                $slideXml = $this->readXmlEntry($zip, $slidePath, $bytesRead);
                if ($slideXml === null) {
                    continue;
                }

                $dom = $this->loadSafeXml($slideXml, $slidePath);
                $xpath = $this->createXPath($dom, [
                    'a' => 'http://schemas.openxmlformats.org/drawingml/2006/main',
                    'p' => 'http://schemas.openxmlformats.org/presentationml/2006/main',
                ]);

                if (! $hasImages && $xpath->query('//p:pic')->length > 0) {
                    $hasImages = true;
                }

                $blocks = $this->extractPptxSlideBlocks($xpath);
                $notes = $this->extractPptxSlideNotes($zip, $slidePath, $bytesRead);

                if ($blocks === [] && $notes === []) {
                    continue;
                }

                $slideLines = ["## 第 {$slideNumber} 页"];
                if ($blocks !== []) {
                    $slideLines[] = implode("\n", $blocks);
                }
                if ($notes !== []) {
                    $slideLines[] = "【演讲备注】\n".implode("\n", $notes);
                }

                $chunk = implode("\n", $slideLines);
                $pageStarts[$slideNumber] = $cursor;
                $sections[] = $chunk;
                $cursor += mb_strlen($chunk, 'UTF-8') + 2; // "\n\n"
            }

            $text = trim(implode("\n\n", $sections));
            if ($text === '') {
                if ($hasImages) {
                    throw new IngestionFailure('这份 PPTX 未检测到可提取的文字或表格（可能全部为纯图片页面），建议导出为带文字层的 PDF 或补充文字备注后再上传。');
                }
                throw new IngestionFailure('没能从这份 PPTX 文件里提取到正文内容。');
            }

            return [
                'text' => $text,
                'pages' => $totalSlides,
                'page_starts' => $pageStarts,
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * 提取 XLSX 结构化工作表与二维单元格数组（按列号对齐，自动跳过全空行）。
     *
     * @return list<array{name: string, rows: list<list<string>>}>
     */
    public function extractXlsxRows(string $fullPath): array
    {
        $zip = $this->openArchive($fullPath, 'XLSX');
        $bytesRead = 0;

        try {
            if ($zip->locateName('xl/workbook.xml') === false) {
                throw new IngestionFailure('该文件不是有效的 XLSX 表格文件（缺少 workbook.xml）。');
            }

            $sharedStrings = $this->loadXlsxSharedStrings($zip, $bytesRead);
            $sheetEntries = $this->resolveXlsxSheetEntries($zip, $bytesRead);
            if ($sheetEntries === []) {
                throw new IngestionFailure('没能从这份 XLSX 文件里找到可解析的工作表。');
            }

            $sheets = [];
            foreach ($sheetEntries as $entry) {
                $sheetXml = $this->readXmlEntry($zip, $entry['path'], $bytesRead);
                if ($sheetXml === null) {
                    continue;
                }

                $rows = $this->parseWorksheetRows($sheetXml, $entry['path'], $sharedStrings);
                $sheets[] = [
                    'name' => $entry['name'],
                    'rows' => $rows,
                ];
            }

            return $sheets;
        } finally {
            $zip->close();
        }
    }

    /**
     * 将 XLSX 提取为可读的分工作表纯文本（供知识库切块入库）。
     *
     * @return array{text: string, pages: int, page_starts: array<int, int>}
     */
    public function extractXlsxText(string $fullPath): array
    {
        $sheets = $this->extractXlsxRows($fullPath);
        $sections = [];
        $pageStarts = [];
        $cursor = 0;

        foreach ($sheets as $index => $sheet) {
            if ($sheet['rows'] === []) {
                continue;
            }
            $sheetNo = $index + 1;
            $lines = ['## 工作表：'.$sheet['name']];
            foreach ($sheet['rows'] as $row) {
                $cleanCells = array_map(
                    static fn (string $cell): string => str_replace(["\r\n", "\r", "\n"], ' ', trim($cell)),
                    $row,
                );
                $lines[] = implode(' | ', $cleanCells);
            }
            $block = implode("\n", $lines);
            $pageStarts[$sheetNo] = $cursor;
            $sections[] = $block;
            $cursor += mb_strlen($block, 'UTF-8') + 2;
        }

        $text = trim(implode("\n\n", $sections));
        if ($text === '') {
            throw new IngestionFailure('没能从这份 XLSX 表格里提取到非空内容。');
        }

        return [
            'text' => $text,
            'pages' => count($sheets),
            'page_starts' => $pageStarts,
        ];
    }

    /**
     * 解析 CSV 原始字节为二维字符串矩阵（自动处理 UTF-8 BOM 及 GB18030/GBK 中文编码）。
     *
     * @return list<list<string>>
     */
    public function parseCsvRows(string $rawContent): array
    {
        if (str_starts_with($rawContent, "\xEF\xBB\xBF")) {
            $rawContent = substr($rawContent, 3);
        }

        if ($rawContent !== '' && ! mb_check_encoding($rawContent, 'UTF-8')) {
            $converted = @mb_convert_encoding($rawContent, 'UTF-8', 'GB18030,GBK,BIG5,UTF-16LE,UTF-16BE');
            if (is_string($converted) && $converted !== '') {
                $rawContent = $converted;
            } else {
                $rawContent = mb_scrub($rawContent, 'UTF-8');
            }
        }

        $handle = fopen('php://temp', 'r+b');
        if ($handle === false) {
            return [];
        }

        try {
            fwrite($handle, $rawContent);
            rewind($handle);

            $rows = [];
            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                $cells = array_map(static fn ($cell): string => trim((string) ($cell ?? '')), $row);
                while ($cells !== [] && end($cells) === '') {
                    array_pop($cells);
                }
                if ($cells !== []) {
                    $rows[] = $cells;
                }
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /**
     * 将 CSV 文件提取为可读的逐行文本（供知识库切块入库）。
     *
     * @return array{text: string, pages: null}
     */
    public function extractCsvText(string $fullPath): array
    {
        $raw = @file_get_contents($fullPath);
        if (! is_string($raw) || trim($raw) === '') {
            return ['text' => '', 'pages' => null];
        }

        $rows = $this->parseCsvRows($raw);
        $lines = array_map(
            static fn (array $row): string => implode(' | ', array_map(
                static fn (string $cell): string => str_replace(["\r\n", "\r", "\n"], ' ', $cell),
                $row,
            )),
            $rows,
        );

        return ['text' => trim(implode("\n", $lines)), 'pages' => null];
    }

    private function openArchive(string $fullPath, string $label): ZipArchive
    {
        if (! class_exists(ZipArchive::class)) {
            throw new IngestionFailure("当前运行环境缺少 Zip 扩展，无法解析 {$label} 文件。");
        }

        $zip = new ZipArchive;
        $status = $zip->open($fullPath);
        if ($status !== true) {
            throw new IngestionFailure("无法打开 {$label} 文件（可能已损坏、受密码保护或不是标准 Office 文档）。");
        }

        if ($zip->numFiles > self::MAX_ZIP_ENTRIES) {
            $zip->close();
            throw new IngestionFailure("{$label} 文件内部条目数超过安全上限，已拒绝解析。");
        }

        return $zip;
    }

    /**
     * 安全读取 ZIP 内的单个 XML 条目并累加总解压字节，防御压缩炸弹与路径穿越。
     */
    private function readXmlEntry(ZipArchive $zip, string $entryPath, int &$totalBytesRead): ?string
    {
        $normalized = $this->normalizeZipEntryPath($entryPath);
        if ($normalized === null) {
            return null;
        }

        $stat = $zip->statName($normalized);
        if ($stat === false) {
            return null;
        }

        $declaredSize = (int) ($stat['size'] ?? 0);
        if ($declaredSize > self::MAX_SINGLE_XML_BYTES) {
            throw new IngestionFailure('文档内部 XML 体积超过安全上限，已拒绝解析。');
        }
        if ($totalBytesRead + $declaredSize > self::MAX_TOTAL_XML_BYTES) {
            throw new IngestionFailure('文档解压内容总体积超过安全上限，请拆分后再上传。');
        }

        $stream = $zip->getStream($normalized);
        if ($stream === false) {
            return null;
        }

        $content = '';
        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    break;
                }
                $content .= $chunk;
                if (strlen($content) > self::MAX_SINGLE_XML_BYTES
                    || ($totalBytesRead + strlen($content)) > self::MAX_TOTAL_XML_BYTES) {
                    throw new IngestionFailure('文档解压内容超过安全体积上限，已终止解析。');
                }
            }
        } finally {
            fclose($stream);
        }

        $totalBytesRead += strlen($content);

        return $content;
    }

    private function normalizeZipEntryPath(string $path): ?string
    {
        $clean = str_replace('\\', '/', ltrim(trim($path), '/'));
        if ($clean === '' || str_contains($clean, "\0")) {
            return null;
        }
        $segments = explode('/', $clean);
        $resolved = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($resolved === []) {
                    return null;
                }
                array_pop($resolved);
                continue;
            }
            $resolved[] = $segment;
        }

        return $resolved === [] ? null : implode('/', $resolved);
    }

    private function loadSafeXml(string $xml, string $entryName): DOMDocument
    {
        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            throw new IngestionFailure('检测到文档包含不安全的 XML 实体声明，已拒绝解析。');
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previous);
        }

        if (! $loaded || $dom->documentElement === null) {
            throw new IngestionFailure("文档内容解析失败（{$entryName} 格式损坏）。");
        }

        return $dom;
    }

    /**
     * @param  array<string, string>  $namespaces
     */
    private function createXPath(DOMDocument $dom, array $namespaces): DOMXPath
    {
        $xpath = new DOMXPath($dom);
        foreach ($namespaces as $prefix => $uri) {
            $xpath->registerNamespace($prefix, $uri);
        }

        return $xpath;
    }

    /**
     * 按 ppt/presentation.xml 声明顺序解析幻灯片路径；若关系缺失则回退按编号自然排序。
     *
     * @return list<string>
     */
    private function resolvePptxSlidePaths(ZipArchive $zip, int &$bytesRead): array
    {
        $ordered = [];
        $presentationXml = $this->readXmlEntry($zip, 'ppt/presentation.xml', $bytesRead);
        $relsXml = $this->readXmlEntry($zip, 'ppt/_rels/presentation.xml.rels', $bytesRead);

        if ($presentationXml !== null) {
            $presDom = $this->loadSafeXml($presentationXml, 'ppt/presentation.xml');
            if ($relsXml !== null) {
                $relsMap = $this->parseRelationshipsMap($relsXml, 'ppt/_rels/presentation.xml.rels', 'ppt');
                $xpath = $this->createXPath($presDom, [
                    'p' => 'http://schemas.openxmlformats.org/presentationml/2006/main',
                    'r' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                ]);

                foreach ($xpath->query('//p:sldIdLst/p:sldId') ?: [] as $node) {
                    if (! $node instanceof DOMElement) {
                        continue;
                    }
                    $relId = $node->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                    if ($relId === '') {
                        $relId = $node->getAttribute('r:id');
                    }
                    $target = $relsMap[$relId]['target'] ?? null;
                    if ($target !== null && str_starts_with($target, 'ppt/slides/') && str_ends_with($target, '.xml')) {
                        $ordered[] = $target;
                    }
                }
            }
        }

        if ($ordered !== []) {
            return array_values(array_unique($ordered));
        }

        $fallback = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $name, $m) === 1) {
                $fallback[(int) $m[1]] = $name;
            }
        }
        ksort($fallback, SORT_NUMERIC);

        return array_values($fallback);
    }

    /**
     * 提取单页幻灯片中的非表格段落与表格行。
     *
     * @return list<string>
     */
    private function extractPptxSlideBlocks(DOMXPath $xpath): array
    {
        $blocks = [];

        // 1. 提取普通文本框 / 形状中的段落（排除表格单元格内的段落，避免重复）
        foreach ($xpath->query('//a:p[not(ancestor::a:tbl)]') ?: [] as $para) {
            $line = $this->collectDrawingTextRuns($xpath, $para);
            if ($line !== '') {
                $blocks[] = $line;
            }
        }

        // 2. 提取幻灯片中的表格行（按行用 " | " 拼接单元格）
        foreach ($xpath->query('//a:tbl/a:tr') ?: [] as $rowNode) {
            $cells = [];
            foreach ($xpath->query('./a:tc', $rowNode) ?: [] as $cellNode) {
                $cellParts = [];
                foreach ($xpath->query('.//a:p', $cellNode) ?: [] as $cellPara) {
                    $part = $this->collectDrawingTextRuns($xpath, $cellPara);
                    if ($part !== '') {
                        $cellParts[] = $part;
                    }
                }
                $cells[] = implode(' ', $cellParts);
            }
            while ($cells !== [] && end($cells) === '') {
                array_pop($cells);
            }
            if ($cells !== [] && implode('', $cells) !== '') {
                $blocks[] = implode(' | ', $cells);
            }
        }

        return $blocks;
    }

    /**
     * 提取单页幻灯片关联的演讲者备注（忽略页码占位符）。
     *
     * @return list<string>
     */
    private function extractPptxSlideNotes(ZipArchive $zip, string $slidePath, int &$bytesRead): array
    {
        $baseName = basename($slidePath);
        $relsPath = 'ppt/slides/_rels/'.$baseName.'.rels';
        $relsXml = $this->readXmlEntry($zip, $relsPath, $bytesRead);
        if ($relsXml === null) {
            return [];
        }

        $rels = $this->parseRelationshipsMap($relsXml, $relsPath, 'ppt/slides');
        $notesPath = null;
        foreach ($rels as $rel) {
            if (str_ends_with($rel['type'], '/notesSlide') && str_starts_with($rel['target'], 'ppt/notesSlides/')) {
                $notesPath = $rel['target'];
                break;
            }
        }
        if ($notesPath === null) {
            return [];
        }

        $notesXml = $this->readXmlEntry($zip, $notesPath, $bytesRead);
        if ($notesXml === null) {
            return [];
        }

        $dom = $this->loadSafeXml($notesXml, $notesPath);
        $xpath = $this->createXPath($dom, [
            'a' => 'http://schemas.openxmlformats.org/drawingml/2006/main',
            'p' => 'http://schemas.openxmlformats.org/presentationml/2006/main',
        ]);

        $lines = [];
        foreach ($xpath->query('//p:sp[not(.//p:ph[@type="sldNum"])]//a:p') ?: [] as $para) {
            $line = $this->collectDrawingTextRuns($xpath, $para);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    private function collectDrawingTextRuns(DOMXPath $xpath, \DOMNode $paragraphNode): string
    {
        $parts = [];
        foreach ($xpath->query('.//a:t | .//a:br', $paragraphNode) ?: [] as $node) {
            if ($node->localName === 'br') {
                $parts[] = "\n";
            } else {
                $parts[] = (string) $node->textContent;
            }
        }

        return trim(preg_replace('/[ \t]+/', ' ', implode('', $parts)) ?? '');
    }

    /**
     * @return list<string>
     */
    private function loadXlsxSharedStrings(ZipArchive $zip, int &$bytesRead): array
    {
        $xml = $this->readXmlEntry($zip, 'xl/sharedStrings.xml', $bytesRead);
        if ($xml === null) {
            return [];
        }

        $dom = $this->loadSafeXml($xml, 'xl/sharedStrings.xml');
        $xpath = $this->createXPath($dom, [
            's' => 'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
        ]);

        $strings = [];
        foreach ($xpath->query('//s:si') ?: [] as $si) {
            $buf = '';
            foreach ($xpath->query('.//s:t', $si) ?: [] as $tNode) {
                $buf .= (string) $tNode->textContent;
            }
            $strings[] = $buf;
        }

        return $strings;
    }

    /**
     * @return list<array{name: string, path: string}>
     */
    private function resolveXlsxSheetEntries(ZipArchive $zip, int &$bytesRead): array
    {
        $entries = [];
        $workbookXml = $this->readXmlEntry($zip, 'xl/workbook.xml', $bytesRead);
        $relsXml = $this->readXmlEntry($zip, 'xl/_rels/workbook.xml.rels', $bytesRead);

        if ($workbookXml !== null) {
            $dom = $this->loadSafeXml($workbookXml, 'xl/workbook.xml');
            if ($relsXml !== null) {
                $rels = $this->parseRelationshipsMap($relsXml, 'xl/_rels/workbook.xml.rels', 'xl');
                $xpath = $this->createXPath($dom, [
                    's' => 'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
                    'r' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                ]);

                foreach ($xpath->query('//s:sheets/s:sheet') ?: [] as $sheetNode) {
                    if (! $sheetNode instanceof DOMElement) {
                        continue;
                    }
                    $relId = $sheetNode->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                    if ($relId === '') {
                        $relId = $sheetNode->getAttribute('r:id');
                    }
                    $target = $rels[$relId]['target'] ?? null;
                    if ($target !== null && str_starts_with($target, 'xl/worksheets/') && str_ends_with($target, '.xml')) {
                        $name = trim($sheetNode->getAttribute('name')) ?: ('Sheet'.(count($entries) + 1));
                        $entries[] = ['name' => $name, 'path' => $target];
                    }
                }
            }
        }

        if ($entries !== []) {
            return $entries;
        }

        $fallback = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('#^xl/worksheets/sheet(\d+)\.xml$#', $name, $m) === 1) {
                $fallback[(int) $m[1]] = ['name' => 'Sheet'.$m[1], 'path' => $name];
            }
        }
        ksort($fallback, SORT_NUMERIC);

        return array_values($fallback);
    }

    /**
     * @param  list<string>  $sharedStrings
     * @return list<list<string>>
     */
    private function parseWorksheetRows(string $sheetXml, string $entryName, array $sharedStrings): array
    {
        $dom = $this->loadSafeXml($sheetXml, $entryName);
        $xpath = $this->createXPath($dom, [
            's' => 'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
        ]);

        $rows = [];
        foreach ($xpath->query('//s:sheetData/s:row') ?: [] as $rowNode) {
            $indexedCells = [];
            $maxCol = -1;
            $fallbackCol = 0;

            foreach ($xpath->query('./s:c', $rowNode) ?: [] as $cellNode) {
                if (! $cellNode instanceof DOMElement) {
                    continue;
                }
                $ref = $cellNode->getAttribute('r');
                $colIndex = $this->columnIndexFromRef($ref);
                if ($colIndex === null) {
                    $colIndex = $fallbackCol;
                }
                $fallbackCol = $colIndex + 1;
                if ($colIndex < 0 || $colIndex >= self::MAX_XLSX_COLUMNS) {
                    continue;
                }

                $value = $this->extractXlsxCellValue($xpath, $cellNode, $sharedStrings);
                if ($value !== '') {
                    $indexedCells[$colIndex] = $value;
                    if ($colIndex > $maxCol) {
                        $maxCol = $colIndex;
                    }
                }
            }

            if ($maxCol < 0) {
                continue;
            }

            $denseRow = [];
            for ($c = 0; $c <= $maxCol; $c++) {
                $denseRow[] = $indexedCells[$c] ?? '';
            }
            $rows[] = $denseRow;
        }

        return $rows;
    }

    /**
     * @param  list<string>  $sharedStrings
     */
    private function extractXlsxCellValue(DOMXPath $xpath, DOMElement $cell, array $sharedStrings): string
    {
        $type = $cell->getAttribute('t');

        if ($type === 'inlineStr') {
            $buf = '';
            foreach ($xpath->query('.//s:t', $cell) ?: [] as $tNode) {
                $buf .= (string) $tNode->textContent;
            }

            return trim($buf);
        }

        $vNode = $xpath->query('./s:v', $cell)?->item(0);
        if ($vNode === null) {
            return '';
        }
        $raw = (string) $vNode->textContent;

        if ($type === 's') {
            $idx = (int) $raw;

            return trim((string) ($sharedStrings[$idx] ?? ''));
        }

        if ($type === 'b') {
            return $raw === '1' ? 'TRUE' : 'FALSE';
        }

        return trim($raw);
    }

    private function columnIndexFromRef(string $ref): ?int
    {
        if (preg_match('/^([A-Z]+)\d+$/i', trim($ref), $m) !== 1) {
            return null;
        }
        $letters = strtoupper($m[1]);
        $index = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }

        return $index - 1;
    }

    /**
     * @return array<string, array{type: string, target: string}>
     */
    private function parseRelationshipsMap(string $relsXml, string $relsPath, string $baseDir): array
    {
        $dom = $this->loadSafeXml($relsXml, $relsPath);
        $xpath = $this->createXPath($dom, [
            'rel' => 'http://schemas.openxmlformats.org/package/2006/relationships',
        ]);

        $map = [];
        foreach ($xpath->query('//rel:Relationship') ?: [] as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            if (strtolower($node->getAttribute('TargetMode')) === 'external') {
                continue;
            }
            $id = $node->getAttribute('Id');
            $targetRaw = $node->getAttribute('Target');
            if ($id === '' || $targetRaw === '') {
                continue;
            }
            $combined = str_starts_with($targetRaw, '/')
                ? ltrim($targetRaw, '/')
                : $baseDir.'/'.$targetRaw;
            $normalized = $this->normalizeZipEntryPath($combined);
            if ($normalized === null) {
                continue;
            }
            $map[$id] = [
                'type' => $node->getAttribute('Type'),
                'target' => $normalized,
            ];
        }

        return $map;
    }
}
