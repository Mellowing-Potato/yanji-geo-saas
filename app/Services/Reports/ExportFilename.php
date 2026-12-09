<?php

namespace App\Services\Reports;

/**
 * 统一规范所有对外导出/下载文件名，保证以 `yanji-geo-` 作为前缀，
 * 避免历史产物或上游技能渲染脚本残留的 `yao-geo` 前缀/中缀泄漏到用户下载文件。
 */
final class ExportFilename
{
    public const PREFIX = 'yanji-geo';

    /**
     * 将任意存储路径或原始文件名规范化为以 `yanji-geo-` 开头的安全下载文件名。
     */
    public static function normalize(string $filename, string $fallbackStem = 'report', ?string $defaultExtension = null): string
    {
        $basename = basename(str_replace('\\', '/', $filename));
        $sanitized = preg_replace('/[\x00-\x1f<>:"\/\\\\|?*]+/', '', $basename) ?? '';
        $sanitized = trim($sanitized, " \t\n\r\0\x0B.");

        [$stem, $extension] = self::splitStemAndExtension($sanitized, $defaultExtension);
        $normalizedStem = self::normalizeStem($stem, $fallbackStem);

        return $extension !== '' ? "{$normalizedStem}.{$extension}" : $normalizedStem;
    }

    /**
     * 为结构化导出名添加 `yanji-geo-` 前缀（自动去重并清理 `yao-geo`）。
     */
    public static function prefixed(string $stem, string $extension = ''): string
    {
        $normalizedStem = self::normalizeStem($stem, 'report');
        $cleanExtension = ltrim(strtolower(preg_replace('/[^A-Za-z0-9.]+/', '', $extension) ?? ''), '.');

        return $cleanExtension !== '' ? "{$normalizedStem}.{$cleanExtension}" : $normalizedStem;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function splitStemAndExtension(string $basename, ?string $defaultExtension): array
    {
        $cleanDefault = $defaultExtension !== null
            ? ltrim(strtolower(preg_replace('/[^A-Za-z0-9.]+/', '', $defaultExtension) ?? ''), '.')
            : '';

        if ($basename === '') {
            return ['', $cleanDefault];
        }

        if (preg_match('/^(.+)\.(jsonld\.html)$/i', $basename, $matches) === 1) {
            return [$matches[1], strtolower($matches[2])];
        }

        if (preg_match('/^(.+)\.([A-Za-z0-9]{1,10})$/', $basename, $matches) === 1) {
            return [$matches[1], strtolower($matches[2])];
        }

        return [$basename, $cleanDefault];
    }

    private static function normalizeStem(string $stem, string $fallbackStem): string
    {
        $cleanFallback = self::sanitizeStem($fallbackStem);
        if ($cleanFallback === '') {
            $cleanFallback = 'report';
        }

        $clean = self::sanitizeStem($stem);
        if ($clean === '') {
            return self::PREFIX.'-'.$cleanFallback;
        }

        // 先剥离已有的 yanji-geo 前缀，避免后续清理产生重复前缀。
        $clean = preg_replace('/^yanji[-_]geo(?:[-_]+|$)/i', '', $clean) ?? $clean;

        // 移除开头的 yao-geo 或中间/末尾嵌入的 -yao-geo-（例如 acme-yao-geo-brand-graph）。
        $clean = preg_replace('/(?:^|[-_]+)yao[-_]geo(?:[-_]+|$)/i', '-', $clean) ?? $clean;

        // 移除开头的裸 geo- 前缀，避免拼出 yanji-geo-geo-analysis 等叠词。
        $clean = preg_replace('/^geo[-_]+/i', '', trim($clean, '-_')) ?? $clean;

        $clean = preg_replace('/-{2,}/', '-', $clean) ?? $clean;
        $clean = trim($clean, " \t\n\r\0\x0B-_.");

        if ($clean === '') {
            return self::PREFIX.'-'.$cleanFallback;
        }

        return self::PREFIX.'-'.$clean;
    }

    private static function sanitizeStem(string $stem): string
    {
        $sanitized = preg_replace('/[\x00-\x1f<>:"\/\\\\|?*]+/', '', $stem) ?? '';
        $sanitized = preg_replace('/\s+/', '-', trim($sanitized)) ?? '';

        return trim($sanitized, '-_.');
    }
}
