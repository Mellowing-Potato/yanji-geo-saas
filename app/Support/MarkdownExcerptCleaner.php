<?php

namespace App\Support;

/**
 * 将模型回答摘录中的原始 Markdown 语法清洗为干净纯文本（供客户战报 HTML 与摘录卡片安全展示）。
 *
 * 注意：本类仅移除 Markdown 格式符号，不做 HTML 转义；调用方输出到 HTML 时仍须经过 htmlspecialchars()。
 */
final class MarkdownExcerptCleaner
{
    public static function clean(?string $raw): string
    {
        $text = (string) ($raw ?? '');
        if ($text === '') {
            return '';
        }

        // 1. 图片与链接语法：保留可读文字
        $text = preg_replace('/!\[([^\]]*)\]\([^)]+\)/u', '$1', $text) ?? $text;
        $text = preg_replace('/\[([^\]]+)\]\([^)]+\)/u', '$1', $text) ?? $text;

        // 2. Markdown 表格分隔行（|---|---| / |:---:|---:|）与管道符
        $text = preg_replace('/(?:\|\s*:?-{2,}:?\s*)+\|?/u', ' ', $text) ?? $text;
        $text = preg_replace('/\|\s*\|/u', '；', $text) ?? $text;
        $text = preg_replace('/^\s*\|+|\|+\s*$/mu', '', $text) ?? $text;
        $text = preg_replace('/\s*\|\s*/u', ' · ', $text) ?? $text;

        // 3. 水平分割线（--- / *** / ___）
        $text = preg_replace('/(?:^|\s)(?:-{3,}|\*{3,}|_{3,})(?=\s|$)/u', ' ', $text) ?? $text;

        // 4. 标题井号（# ~ ######）与引用前缀（> ）
        $text = preg_replace('/(?:^|\s)#{1,6}\s+/u', ' ', $text) ?? $text;
        $text = preg_replace('/(?:^|\n)\s*>\s?/u', ' ', $text) ?? $text;

        // 5. 行内代码、删除线、粗体/斜体（含截断导致的未闭合 ** / __）
        $text = preg_replace('/`([^`]+)`/u', '$1', $text) ?? $text;
        $text = preg_replace('/~~([^~]+)~~/u', '$1', $text) ?? $text;
        $text = str_replace(['**', '__'], '', $text);
        $text = preg_replace('/(^|\s)\*([^*\s][^*]*?)\*(?=\s|$|[，。！？、：；,.!?;:])/u', '$1$2', $text) ?? $text;

        // 6. 无序列表项符号与连续分隔符规整
        $text = preg_replace('/\s+-\s+(?=\S)/u', ' · ', $text) ?? $text;
        $text = preg_replace('/(?:[；·]\s*){2,}/u', '；', $text) ?? $text;
        $text = preg_replace('/^[；·\s]+|[·\s]+$/u', '', $text) ?? $text;
        $text = preg_replace('/\s{2,}/u', ' ', $text) ?? $text;

        return trim($text);
    }
}
