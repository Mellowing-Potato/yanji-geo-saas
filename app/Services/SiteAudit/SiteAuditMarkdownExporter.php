<?php

namespace App\Services\SiteAudit;

use App\Models\ProjectSiteAudit;

/**
 * 将确定性站点技术体检快照导出为可交付的 Markdown 报告。
 */
final class SiteAuditMarkdownExporter
{
    public function toMarkdown(ProjectSiteAudit $audit): string
    {
        $crawl = is_array($audit->crawl_facts) ? $audit->crawl_facts : [];
        $robots = is_array($audit->robots_diagnosis) ? $audit->robots_diagnosis : [];
        $jsonLd = is_array($audit->json_ld_diagnosis) ? $audit->json_ld_diagnosis : [];
        $llms = is_array($audit->llms_txt_draft) ? $audit->llms_txt_draft : null;

        $verdictLabel = match ($audit->verdict) {
            ProjectSiteAudit::VERDICT_READY => '基础就绪（未检出硬性抓取/结构化冲突）',
            ProjectSiteAudit::VERDICT_BLOCKED => '存在抓取或索引阻断项',
            default => '存在待优化项',
        };

        $lines = [];
        $lines[] = '# 客户官网 GEO 技术体检报告（只读确定性诊断）';
        $lines[] = '';
        $lines[] = '- 体检快照 ID：#'.$audit->id;
        $lines[] = '- 请求地址：'.$audit->requested_url;
        $lines[] = '- 最终规范地址：'.($audit->final_url ?? '未到达');
        $isTimeout = (($crawl['fetch_status'] ?? null) === 'timeout');
        $lines[] = '- HTTP 状态码：'.($audit->http_status ?? ($isTimeout ? '未获取（连接超时）' : '未获取'));
        $lines[] = '- 诊断结论：'.$verdictLabel;
        $lines[] = '- 体检时间：'.($audit->audited_at?->toIso8601String() ?? ($crawl['fetched_at'] ?? ''));
        $lines[] = '- 计费说明：零模型调用（纯确定性协议与 DOM 规则核验，只读不改站）';
        $lines[] = '';
        $lines[] = '> 边界说明：'.($crawl['crawl_disclaimer'] ?? ClientSiteTechnicalAuditService::CRAWL_DISCLAIMER);
        $lines[] = '';

        // 1. 可抓取与索引事实
        $lines[] = '## 一、可抓取与索引事实';
        $lines[] = '';
        $redirects = is_array($crawl['redirect_chain'] ?? null) ? $crawl['redirect_chain'] : [];
        $lines[] = '- 重定向跳数：'.count($redirects);
        foreach ($redirects as $hop) {
            $lines[] = sprintf('  - 第 %d 跳：%s → %s', (int) ($hop['hop'] ?? 1), (string) ($hop['from'] ?? ''), (string) ($hop['to'] ?? ''));
        }
        $lines[] = '- Content-Type：'.($crawl['content_type'] ?? '未返回');
        $lines[] = '- 静态首屏可见字数：'.(int) ($crawl['first_paint_char_count'] ?? 0).'（状态：'.($crawl['readability_label'] ?? $crawl['readability_status'] ?? '未知').'）';
        if ($isTimeout) {
            $lines[] = '- noindex 状态：页面连接超时，未核验';
            $lines[] = '- nosnippet 状态：页面连接超时，未核验';
        } else {
            $lines[] = '- noindex 状态：'.(($crawl['indexability']['has_noindex'] ?? false) ? '检出 noindex（阻断收录）' : '未检出 noindex');
            $lines[] = '- nosnippet 状态：'.(($crawl['indexability']['has_nosnippet'] ?? false) ? '检出 nosnippet / max-snippet:0（限制摘要引用）' : '未检出 nosnippet');
        }
        $lines[] = '- Canonical 状态：'.($crawl['canonical']['label'] ?? $crawl['canonical']['status'] ?? '未知')
            .(! empty($crawl['canonical']['resolved_url']) ? '（'.$crawl['canonical']['resolved_url'].'）' : '');
        $sitemap = is_array($crawl['sitemap'] ?? null) ? $crawl['sitemap'] : [];
        $lines[] = '- Sitemap 核验：'.(($sitemap['exists'] ?? false)
            ? sprintf('已检出（%s，共 %d 条 `<loc>`，包含当前页：%s）', (string) ($sitemap['url'] ?? ''), (int) ($sitemap['url_count'] ?? 0), ($sitemap['contains_target_url'] ?? false) ? '是' : '否')
            : '未检出有效同源 Sitemap（'.($sitemap['url'] ?? '').'）');
        $lines[] = '';

        $mediaAndDensity = is_array($crawl['media_and_density'] ?? null) ? $crawl['media_and_density'] : null;
        if ($mediaAndDensity !== null) {
            $flagLabelsMap = [
                'heavy_html_low_text' => '重脚本低文本盲区（HTML ≥ 50KB 且正文信噪比 < 3%）',
                'image_heavy_low_alt' => '图片化低 alt 盲区（图片 ≥ 5 张、空 alt ≥ 70% 且首屏字数 < 800）',
            ];
            $rawFlags = is_array($mediaAndDensity['blindspot_flags'] ?? null) ? $mediaAndDensity['blindspot_flags'] : [];
            $mappedFlags = array_map(
                static fn ($flag): string => $flagLabelsMap[(string) $flag] ?? (string) $flag,
                $rawFlags,
            );
            $lines[] = '### 1.1 AI 可读盲区（图片化与脚本占比）';
            $lines[] = sprintf(
                '- 正文信噪比：%.2f%%（可见正文 %d bytes / HTML %d bytes）',
                ((float) ($mediaAndDensity['text_to_html_ratio'] ?? 0.0)) * 100,
                (int) ($mediaAndDensity['visible_text_bytes'] ?? 0),
                (int) ($crawl['html_bytes'] ?? 0),
            );
            $lines[] = sprintf(
                '- 图片依赖度：共 %d 张，空 alt %d 张（%.1f%%），疑似资质/参数/详情图 %d 张',
                (int) ($mediaAndDensity['img_total_count'] ?? 0),
                (int) ($mediaAndDensity['img_empty_alt_count'] ?? 0),
                ((float) ($mediaAndDensity['img_missing_alt_ratio'] ?? 0.0)) * 100,
                (int) ($mediaAndDensity['img_with_text_hint_count'] ?? 0),
            );
            $lines[] = sprintf(
                '- 脚本占比：非结构化 `<script>` %d 个，内联脚本 %d bytes（占 HTML %.2f%%）',
                (int) ($mediaAndDensity['script_tag_count'] ?? 0),
                (int) ($mediaAndDensity['inline_script_bytes'] ?? 0),
                ((float) ($mediaAndDensity['script_to_html_ratio'] ?? 0.0)) * 100,
            );
            $lines[] = '- 盲区标签：'.($mappedFlags !== [] ? implode('；', $mappedFlags) : '未触发重脚本或图片化盲区阈值');
            $lines[] = '> 边界提示：若证书、参数或介绍仅以扫描图、详情长图或后台知识库形式存在，AI 联网爬虫无法读取。';
            $lines[] = '';
        }

        $evidence = is_array($crawl['evidence_snippets'] ?? null) ? $crawl['evidence_snippets'] : [];
        if ($evidence !== []) {
            $lines[] = '### 原始证据片段';
            foreach ($evidence as $label => $snippet) {
                if ($snippet !== null && $snippet !== '') {
                    $lines[] = sprintf('- `%s`：`%s`', $label, str_replace('`', "'", (string) $snippet));
                }
            }
            $lines[] = '';
        }

        // 2. robots.txt 精确规则诊断
        $lines[] = '## 二、robots.txt 机器人路径规则诊断（RFC 9309 最长路径匹配）';
        $lines[] = '';
        $lines[] = '> '.($robots['separation_notice'] ?? RobotsRuleEvaluator::SEPARATION_NOTICE);
        $lines[] = '';
        $lines[] = '- 检测目标路径：`'.($robots['target_path'] ?? '/').'`';
        $lines[] = '- 策略建议：'.($robots['guidance'] ?? '');
        $lines[] = '';

        $lines[] = '### 2.1 搜索检索爬虫（决定搜索收录与联网回答引用）';
        $lines[] = '';
        $lines[] = '| 机器人 UA | 状态 | 命中规则组 | 原始规则行 | 用途说明 |';
        $lines[] = '| --- | --- | --- | --- | --- |';
        foreach ($robots['search_bots'] ?? [] as $bot) {
            $lines[] = sprintf(
                '| `%s` | %s | %s | %s | %s |',
                $bot['bot'] ?? '',
                ($bot['allowed'] ?? true) ? '允许' : '禁止',
                $bot['matched_agent'] ? '`User-agent: '.$bot['matched_agent'].'`' : '未单列',
                ! empty($bot['raw_rule_line']) ? sprintf('第 %d 行 `%s`', (int) ($bot['line_number'] ?? 0), str_replace('|', '\\|', (string) $bot['raw_rule_line'])) : '无拦截规则',
                $bot['purpose_label'] ?? '',
            );
        }
        $lines[] = '';

        $lines[] = '### 2.2 模型训练爬虫（控制训练语料采集，与搜索可见性目的独立）';
        $lines[] = '';
        $lines[] = '| 机器人 UA | 状态 | 命中规则组 | 原始规则行 | 用途说明 |';
        $lines[] = '| --- | --- | --- | --- | --- |';
        foreach ($robots['training_bots'] ?? [] as $bot) {
            $lines[] = sprintf(
                '| `%s` | %s | %s | %s | %s |',
                $bot['bot'] ?? '',
                ($bot['allowed'] ?? true) ? '允许采集' : '已限制训练采集',
                $bot['matched_agent'] ? '`User-agent: '.$bot['matched_agent'].'`' : '未单列',
                ! empty($bot['raw_rule_line']) ? sprintf('第 %d 行 `%s`', (int) ($bot['line_number'] ?? 0), str_replace('|', '\\|', (string) $bot['raw_rule_line'])) : '无拦截规则',
                $bot['purpose_label'] ?? '',
            );
        }
        $lines[] = '';

        // 3. JSON-LD
        $lines[] = '## 三、JSON-LD 结构化数据与页面可见事实一致性';
        $lines[] = '';
        $detectedTypes = is_array($jsonLd['detected_types'] ?? null) ? $jsonLd['detected_types'] : [];
        $lines[] = '- 检出 JSON-LD 块数：'.(int) ($jsonLd['block_count'] ?? 0).'（语法错误块数：'.(int) ($jsonLd['invalid_block_count'] ?? 0).'）';
        $lines[] = '- 检出 `@type`：'.($detectedTypes !== [] ? implode(', ', $detectedTypes) : '无');
        $lines[] = '';

        $lines[] = '### 3.1 语法错误';
        if (($jsonLd['syntax_errors'] ?? []) === []) {
            $lines[] = '- 未检出 JSON-LD 语法错误。';
        } else {
            foreach ($jsonLd['syntax_errors'] as $err) {
                $lines[] = sprintf('- 第 %d 块语法错误：%s（片段：`%s`）', (int) ($err['block_index'] ?? 1), (string) ($err['error'] ?? ''), str_replace('`', "'", (string) ($err['raw_snippet'] ?? '')));
            }
        }
        $lines[] = '';

        $lines[] = '### 3.2 与页面可见事实或项目品牌的冲突';
        if (($jsonLd['fact_conflicts'] ?? []) === []) {
            $lines[] = '- 未检出 JSON-LD 与页面可见标题/品牌/URL 的事实冲突。';
        } else {
            foreach ($jsonLd['fact_conflicts'] as $conflict) {
                $lines[] = sprintf(
                    '- **%s**：%s（JSON-LD 值：`%s`；页面/项目依据：`%s`）',
                    (string) ($conflict['field'] ?? ''),
                    (string) ($conflict['message'] ?? ''),
                    str_replace('`', "'", (string) ($conflict['json_ld_value'] ?? '')),
                    str_replace('`', "'", (string) ($conflict['expected_evidence'] ?? '')),
                );
            }
        }
        $lines[] = '';

        $lines[] = '### 3.3 缺失推荐字段';
        if (($jsonLd['missing_fields'] ?? []) === []) {
            $lines[] = '- 未检出关键推荐字段缺失。';
        } else {
            foreach ($jsonLd['missing_fields'] as $missing) {
                $lines[] = sprintf('- `%s`：%s', (string) ($missing['field'] ?? ''), (string) ($missing['message'] ?? ''));
            }
        }
        $lines[] = '';

        $brandFactConsistency = is_array($jsonLd['brand_fact_consistency'] ?? null) ? $jsonLd['brand_fact_consistency'] : null;
        if ($brandFactConsistency !== null) {
            $lines[] = '### 3.4 官网内容与品牌事实卡一致性核查（GEO-05 联动，零模型费）';
            $bfStatus = (string) ($brandFactConsistency['status'] ?? '');
            $bfFindings = is_array($brandFactConsistency['findings'] ?? null) ? $brandFactConsistency['findings'] : [];
            if ($bfStatus === 'no_active_fact_cards') {
                $lines[] = '- 当前项目尚未审批生效的品牌事实卡，已跳过事实口径比对。';
            } elseif ($bfStatus === 'skipped_unavailable_html') {
                $lines[] = '- 目标页面未返回可解析 HTML，已跳过事实口径比对。';
            } elseif ($bfFindings === []) {
                $lines[] = sprintf('- 已核对 %d 条生效品牌事实卡，未检出官网正文或 JSON-LD 与品牌真值冲突。', (int) ($brandFactConsistency['active_cards_checked_count'] ?? 0));
            } else {
                $lines[] = sprintf(
                    '- 已核对 %d 条生效品牌事实卡，检出 %d 项潜在口径不一致（高优先级 %d 项）：',
                    (int) ($brandFactConsistency['active_cards_checked_count'] ?? 0),
                    count($bfFindings),
                    (int) ($brandFactConsistency['high_severity_count'] ?? 0),
                );
                foreach ($bfFindings as $item) {
                    $lines[] = sprintf(
                        '  - [%s] %s（真值口径：%s）',
                        strtoupper((string) ($item['severity'] ?? 'medium')),
                        (string) ($item['message'] ?? ''),
                        (string) ($item['expected_fact'] ?? ''),
                    );
                }
            }
            $presence = is_array($brandFactConsistency['presence'] ?? null) ? $brandFactConsistency['presence'] : null;
            if ($presence !== null && $bfStatus !== 'no_active_fact_cards' && $bfStatus !== 'skipped_unavailable_html') {
                $matchedCards = is_array($presence['matched_cards'] ?? null) ? $presence['matched_cards'] : [];
                $missingCards = is_array($presence['missing_cards'] ?? null) ? $presence['missing_cards'] : [];
                $matchedCount = (int) ($presence['matched_cards_count'] ?? count($matchedCards));
                $missingCount = (int) ($presence['missing_cards_count'] ?? count($missingCards));
                $totalCards = $matchedCount + $missingCount;
                $ratePct = $presence['coverage_rate'] !== null ? sprintf('%.1f%%', ((float) $presence['coverage_rate']) * 100) : '—';
                $surfaceMap = [
                    'page_text' => '页面正文',
                    'jsonld' => 'JSON-LD',
                    'page_and_jsonld' => '正文与 JSON-LD',
                ];
                $lines[] = '';
                $lines[] = '#### 生效品牌事实卡官网纯文本命中清单';
                $lines[] = sprintf('- 正向覆盖率：%d / %d 张（%s）', $matchedCount, $totalCards, $ratePct);
                if ($matchedCards !== []) {
                    $lines[] = '- 已命中：';
                    foreach ($matchedCards as $card) {
                        $lines[] = sprintf(
                            '  - %s · %s：`%s`（命中位置：%s）',
                            (string) ($card['subject'] ?? ''),
                            (string) ($card['predicate'] ?? ''),
                            str_replace('`', "'", (string) ($card['expected_value'] ?? '')),
                            $surfaceMap[(string) ($card['surface'] ?? '')] ?? (string) ($card['surface'] ?? '未知'),
                        );
                    }
                }
                if ($missingCards !== []) {
                    $lines[] = '- 未命中：';
                    foreach ($missingCards as $card) {
                        $lines[] = sprintf(
                            '  - %s · %s：`%s`（%s）',
                            (string) ($card['subject'] ?? ''),
                            (string) ($card['predicate'] ?? ''),
                            str_replace('`', "'", (string) ($card['expected_value'] ?? '')),
                            (string) ($card['reason_hint'] ?? '未在官网纯文本或 JSON-LD 检出'),
                        );
                    }
                }
                $lines[] = '> 注：0 冲突仅表示未检出错误说法，不代表官网已公开写出这些事实；若仅存于后台知识库或图片长图，AI 爬虫无法读取。';
            }
            $lines[] = '';
        }

        if (! empty($jsonLd['recommended_script_html'])) {
            $lines[] = '### 3.5 建议部署的 JSON-LD 修复代码片段（需人工确认后交网站管理员部署）';
            $lines[] = '';
            $lines[] = '> '.($jsonLd['deployment_notice'] ?? JsonLdConsistencyAnalyzer::DEPLOYMENT_NOTICE);
            $lines[] = '';
            $lines[] = '```html';
            $lines[] = (string) $jsonLd['recommended_script_html'];
            $lines[] = '```';
            $lines[] = '';
        }

        $contentReadiness = is_array($jsonLd['content_readiness'] ?? null) ? $jsonLd['content_readiness'] : null;
        if ($contentReadiness !== null && ($contentReadiness['status'] ?? '') === 'evaluated') {
            $lines[] = '### 3.6 页面内容 GEO 可抽取度体检（零模型费确定性评估）';
            $lines[] = sprintf(
                '- 综合就绪度得分：%d / 100（等级 %s，段落直接作答就绪率 %.1f%%，封顶上限 %d 分）',
                (int) ($contentReadiness['overall_score'] ?? 0),
                (string) ($contentReadiness['grade'] ?? 'D'),
                (float) ($contentReadiness['paragraphs']['direct_ready_rate_pct'] ?? 0.0),
                (int) ($contentReadiness['readiness_cap'] ?? 100),
            );
            $dims = is_array($contentReadiness['dimensions'] ?? null) ? $contentReadiness['dimensions'] : [];
            $lines[] = sprintf(
                '- 四维得分：主题与意图对齐 %d · 结构与可理解度 %d · 可引用与片段抽取度 %d · 技术与链接规范 %d',
                (int) ($dims['topic_alignment']['score'] ?? 0),
                (int) ($dims['understandability']['score'] ?? 0),
                (int) ($dims['citability_extractability']['score'] ?? 0),
                (int) ($dims['technical_compliance']['score'] ?? 0),
            );
            $eb = is_array($contentReadiness['evidence_blocks'] ?? null) ? $contentReadiness['evidence_blocks'] : [];
            $lines[] = sprintf(
                '- 8 大证据块完成度：%d / %d',
                (int) ($eb['completed_count'] ?? 0),
                (int) ($eb['total_count'] ?? 8),
            );
            $topIssues = is_array($contentReadiness['top_issues'] ?? null) ? $contentReadiness['top_issues'] : [];
            if ($topIssues !== []) {
                $lines[] = '- 优先优化建议：';
                foreach (array_slice($topIssues, 0, 5) as $issue) {
                    $lines[] = sprintf(
                        '  - [%s] %s',
                        strtoupper((string) ($issue['severity'] ?? 'medium')),
                        (string) ($issue['message'] ?? ''),
                    );
                }
            }
            $lines[] = '';
        }

        // 4. llms.txt
        $lines[] = '## 四、可选实验交付：llms.txt 草案';
        $lines[] = '';
        $lines[] = '> '.LlmsTxtDraftBuilder::EXPERIMENTAL_NOTICE;
        $lines[] = '';
        if ($llms !== null && ! empty($llms['markdown'])) {
            $lines[] = '```markdown';
            $lines[] = rtrim((string) $llms['markdown']);
            $lines[] = '```';
        } else {
            $lines[] = '- 当前快照尚未生成 `llms.txt` 可选草案（可在工作台中勾选确认公开 URL 后按需导出）。';
        }
        $lines[] = '';

        return implode("\n", $lines);
    }
}
