<?php

namespace App\Services\Reports;

use App\Models\ProjectPeriodicReport;
use App\Support\MarkdownExcerptCleaner;
use Carbon\CarbonImmutable;

/**
 * GEO-06：基于冻结 snapshot_payload 的单文件 HTML、防公式注入 CSV 与干净 JSON 导出器。
 *
 * 硬边界：
 *  - 全程只读 ProjectPeriodicReport 及其冻结的 snapshot_payload，绝不二次查询业务表；
 *  - HTML 全量转义，外链仅放行合法 http/https 且强制 target="_blank" rel="noopener noreferrer"，内嵌严格 CSP；
 *  - CSV 带 UTF-8 BOM，对 = / + / - / @ / \t / \r（含前导空白变体）做单引号前缀防公式注入；
 *  - 缺数直接输出「缺数 / 无样本」，绝不伪造 0% 市占率或虚构趋势图。
 */
final class ClientPeriodicReportExporter
{
    public const HTML_CSP = "default-src 'none'; style-src 'unsafe-inline'; img-src 'none'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    // frame-ancestors is enforced via HTTP Content-Security-Policy header only;
    // browsers ignore it inside <meta http-equiv="Content-Security-Policy"> and log a console error.
    public const HTML_META_CSP = "default-src 'none'; style-src 'unsafe-inline'; img-src 'none'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'";

    /**
     * 生成与冻结快照同源的干净 JSON 数组（不含任何凭据或内部敏感字段）。
     *
     * @return array<string, mixed>
     */
    public function toJsonPayload(ProjectPeriodicReport $report): array
    {
        $payload = is_array($report->snapshot_payload) ? $report->snapshot_payload : [];

        return [
            'object' => 'client_periodic_report_export',
            'id' => $report->id,
            'project_id' => $report->project_id,
            'title' => $report->title,
            'period_start' => $report->period_start?->format('Y-m-d') ?? ($payload['period']['period_start'] ?? null),
            'period_end' => $report->period_end?->format('Y-m-d') ?? ($payload['period']['period_end'] ?? null),
            'question_set_id' => $report->question_set_id,
            'question_set_version_id' => $report->question_set_version_id,
            'config_version' => $report->config_version,
            'baseline_report_id' => $report->baseline_report_id,
            'rule_version' => $report->rule_version,
            'generated_at' => $report->generated_at?->toIso8601String() ?? ($payload['generated_at'] ?? null),
            'notes' => [
                'summary' => $report->notes_summary ?? ($payload['notes']['summary'] ?? null),
                'limitations' => $report->notes_limitations ?? ($payload['notes']['limitations'] ?? null),
                'next_actions' => $report->notes_next_actions ?? ($payload['notes']['next_actions'] ?? null),
            ],
            'snapshot' => $payload,
        ];
    }

    public function toJson(ProjectPeriodicReport $report): string
    {
        return (string) json_encode(
            $this->toJsonPayload($report),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * 生成带 UTF-8 BOM 与公式防注入保护的冻结快照 CSV 明细（覆盖快照元信息、run 级样本、信源级明细与发布核验）。
     */
    public function toCsv(ProjectPeriodicReport $report): string
    {
        $payload = is_array($report->snapshot_payload) ? $report->snapshot_payload : [];
        $monitoring = is_array($payload['monitoring'] ?? null) ? $payload['monitoring'] : [];
        $cohort = is_array($monitoring['cohort'] ?? null) ? $monitoring['cohort'] : [];
        $entityCfg = is_array($monitoring['entity_config'] ?? null) ? $monitoring['entity_config'] : [];
        $work = is_array($payload['completed_work'] ?? null) ? $payload['completed_work'] : [];

        $periodStart = $report->period_start?->format('Y-m-d') ?? ($payload['period']['period_start'] ?? '');
        $periodEnd = $report->period_end?->format('Y-m-d') ?? ($payload['period']['period_end'] ?? '');
        $versionId = $report->question_set_version_id ?? ($cohort['question_set_version_id'] ?? '');
        $configVersion = $report->config_version ?? ($cohort['config_version'] ?? '');
        $entityVersion = $entityCfg['entity_config_version'] ?? '';

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");

        fputcsv($handle, [
            'report_id',
            'report_title',
            'period_start',
            'period_end',
            'question_set_version_id',
            'config_version',
            'entity_config_version',
            'record_type',
            'run_id',
            'batch_id',
            'sample_no',
            'brand_type',
            'intent_tier',
            'question_or_item_title',
            'status',
            'bucket_or_role',
            'qualified',
            'brand_mentioned',
            'competitors_mentioned',
            'citation_status',
            'search_call_count',
            'ownership_or_channel',
            'host',
            'url',
            'detail_excerpt_or_note',
            'error_or_reason',
            'recorded_at',
        ]);

        // 1. 快照摘要行（即使本期零监测数据也清晰标明「监测缺数 / 无样本」与人工备注）
        fputcsv($handle, array_map([self::class, 'csvSafeCell'], [
            $report->id,
            $report->title,
            $periodStart,
            $periodEnd,
            $versionId ?? '',
            $configVersion ?? '',
            $entityVersion,
            'snapshot_meta',
            '',
            '',
            '',
            '',
            '',
            $payload['project']['name'] ?? '',
            $monitoring['status'] ?? 'missing_data',
            $monitoring['status_label'] ?? '监测缺数 / 无样本',
            '',
            '',
            '',
            '',
            '',
            $payload['project']['brand_name'] ?? '',
            '',
            ClientPeriodicReportService::sanitizeHttpUrl($payload['project']['brand_url'] ?? null) ?? '',
            $report->notes_summary ?? ($payload['notes']['summary'] ?? ''),
            $report->notes_limitations ?? ($payload['notes']['limitations'] ?? ''),
            $report->generated_at?->toIso8601String() ?? ($payload['generated_at'] ?? ''),
        ]));

        // 2. Run 级样本明细
        foreach ($monitoring['samples'] ?? [] as $sample) {
            $compStr = implode('; ', array_map('strval', $sample['competitors_mentioned'] ?? []));
            fputcsv($handle, array_map([self::class, 'csvSafeCell'], [
                $report->id,
                $report->title,
                $periodStart,
                $periodEnd,
                $versionId ?? '',
                $sample['config_version'] ?? ($configVersion ?? ''),
                $entityVersion,
                'run_sample',
                $sample['run_id'] ?? '',
                $sample['batch_id'] ?? '',
                $sample['sample_no'] ?? '',
                $sample['brand_type'] ?? '',
                $sample['intent_tier'] ?? '',
                $sample['question'] ?? '',
                $sample['status'] ?? '',
                $sample['bucket'] ?? '',
                ($sample['qualified'] ?? false) ? '1' : '0',
                ($sample['brand_mentioned'] ?? null) === null ? '' : (($sample['brand_mentioned'] === true) ? '1' : '0'),
                $compStr,
                $sample['citation_status'] ?? '',
                $sample['search_call_count'] ?? 0,
                trim(($sample['provider'] ?? '').' '.($sample['model'] ?? '')),
                '',
                '',
                $sample['answer_excerpt'] ?? '',
                $sample['error_message'] ?? '',
                $sample['completed_at'] ?? ($sample['created_at'] ?? ''),
            ]));
        }

        // 3. 信源级明细（严格区分 retrieval_only / retrieval_and_citation / answer_citation_only）
        foreach ($monitoring['source_rows'] ?? [] as $src) {
            $safeUrl = ClientPeriodicReportService::sanitizeHttpUrl($src['url'] ?? null) ?? '';
            fputcsv($handle, array_map([self::class, 'csvSafeCell'], [
                $report->id,
                $report->title,
                $periodStart,
                $periodEnd,
                $versionId ?? '',
                $configVersion ?? '',
                $entityVersion,
                'source_detail',
                $src['run_id'] ?? '',
                $src['batch_id'] ?? '',
                $src['sample_no'] ?? '',
                $src['brand_type'] ?? '',
                $src['intent_tier'] ?? '',
                $src['question'] ?? '',
                ($src['in_answer_citation'] ?? false) ? 'inline_cited' : 'retrieval_reference',
                $src['source_role'] ?? '',
                '1',
                '',
                '',
                '',
                '',
                ($src['ownership'] ?? '').($src['owner_name'] ? ' ('.$src['owner_name'].')' : ''),
                $src['host'] ?? '',
                $safeUrl,
                $src['title'] ?? ($src['answer_excerpt'] ?? ''),
                '',
                $src['recorded_at'] ?? '',
            ]));
        }

        // 4. 真实已公开链接明细
        foreach ($work['publications']['verified_public_links'] ?? [] as $pub) {
            $safePubUrl = ClientPeriodicReportService::sanitizeHttpUrl($pub['public_url'] ?? null) ?? '';
            fputcsv($handle, array_map([self::class, 'csvSafeCell'], [
                $report->id,
                $report->title,
                $periodStart,
                $periodEnd,
                $versionId ?? '',
                $configVersion ?? '',
                $entityVersion,
                'verified_publication',
                '',
                '',
                '',
                '',
                '',
                $pub['article_title'] ?? '',
                'published_public',
                $pub['source_model'] ?? '',
                '',
                '',
                '',
                '',
                '',
                $pub['channel_or_platform'] ?? '',
                $safePubUrl !== '' ? (string) parse_url($safePubUrl, PHP_URL_HOST) : '',
                $safePubUrl,
                '已验证合法 http(s) 公开链接',
                '',
                $pub['published_at'] ?? '',
            ]));
        }

        // 5. 草稿/未公开单列明细（绝不混入 verified_publication）
        foreach ($work['publications']['draft_or_unpublished_items'] ?? [] as $draft) {
            fputcsv($handle, array_map([self::class, 'csvSafeCell'], [
                $report->id,
                $report->title,
                $periodStart,
                $periodEnd,
                $versionId ?? '',
                $configVersion ?? '',
                $entityVersion,
                'draft_or_unpublished',
                '',
                '',
                '',
                '',
                '',
                $draft['article_title'] ?? '',
                $draft['status'] ?? 'draft',
                $draft['source_model'] ?? '',
                '',
                '',
                '',
                '',
                '',
                $draft['channel_or_platform'] ?? '',
                '',
                '',
                '',
                $draft['reason_label'] ?? '草稿/未公开',
                $draft['recorded_at'] ?? '',
            ]));
        }

        // 6. 多平台第三方信源分布明细（只读冻结快照）
        $platformDist = is_array($payload['platform_distribution'] ?? null) ? $payload['platform_distribution'] : [];
        foreach ($platformDist['categories'] ?? [] as $cat) {
            $topHostsStr = implode('、', array_map(
                static fn (array $h): string => (string) ($h['host'] ?? ''),
                (array) ($cat['top_hosts'] ?? []),
            ));
            fputcsv($handle, array_map([self::class, 'csvSafeCell'], [
                $report->id,
                $report->title,
                $periodStart,
                $periodEnd,
                $versionId ?? '',
                $configVersion ?? '',
                $entityVersion,
                'platform_distribution',
                '',
                '',
                '',
                '',
                '',
                $cat['category_label'] ?? ($cat['category_key'] ?? ''),
                ! empty($cat['is_third_party']) ? 'third_party' : 'owned_or_competitor',
                (string) ($cat['host_count'] ?? 0).' hosts',
                '',
                '',
                '',
                $this->formatRateText($cat['share_of_host_hits'] ?? null, '—'),
                (string) ($cat['retrieval_hit_sum'] ?? 0),
                $cat['category_key'] ?? '',
                $topHostsStr,
                '',
                '检索命中 '.((int) ($cat['retrieval_hit_sum'] ?? 0)).' · 正文引用 '.((int) ($cat['answer_citation_hit_sum'] ?? 0)),
                '',
                $payload['generated_at'] ?? '',
            ]), ',', '"', '');
        }

        // 7. 官号与垂媒发稿回链追踪明细（仅冻结的公开 http(s) URL）
        $backlinks = is_array($payload['publication_backlinks'] ?? null) ? $payload['publication_backlinks'] : [];
        foreach ($backlinks['items'] ?? [] as $bl) {
            $safeBlUrl = ClientPeriodicReportService::sanitizeHttpUrl($bl['url'] ?? null) ?? '';
            $enginesText = implode('、', (array) ($bl['cited_engines'] ?? []));
            $noteParts = [
                '正文引用 '.((int) ($bl['answer_citation_run_count'] ?? 0)).' 次',
                '检索命中 '.((int) ($bl['retrieval_run_count'] ?? 0)).' 次',
            ];
            if ($enginesText !== '') {
                $noteParts[] = '命中引擎：'.$enginesText;
            }
            if (isset($bl['days_to_first_citation']) && $bl['days_to_first_citation'] !== null) {
                $noteParts[] = '发稿后 '.$bl['days_to_first_citation'].' 天首次命中';
            }
            fputcsv($handle, array_map([self::class, 'csvSafeCell'], [
                $report->id,
                $report->title,
                $periodStart,
                $periodEnd,
                $versionId ?? '',
                $configVersion ?? '',
                $entityVersion,
                'publication_backlink',
                '',
                '',
                '',
                '',
                '',
                $bl['article_title'] ?? '',
                $bl['attribution_status'] ?? '',
                $bl['platform_category_label'] ?? '',
                '',
                '',
                '',
                $bl['attribution_status_label'] ?? '',
                (string) ($bl['total_matched_run_count'] ?? 0),
                $bl['platform_label'] ?? '',
                $bl['host'] ?? '',
                $safeBlUrl,
                implode('；', $noteParts),
                '',
                $bl['published_at'] ?? '',
            ]), ',', '"', '');
        }

        // 8. 品牌事实口径防漂移治理摘要行（严格无私有知识库文档 ID）
        $factGov = is_array($payload['fact_governance'] ?? null) ? $payload['fact_governance'] : null;
        if ($factGov !== null) {
            $audit = is_array($factGov['latest_audit'] ?? null) ? $factGov['latest_audit'] : null;
            $factNote = sprintf(
                '生效事实卡 %d · 草稿 %d · 待核验 %d · 最近核查疑似冲突 %d · 已确认幻觉 %d · 已解决 %d',
                (int) ($factGov['active_ground_truth_count'] ?? 0),
                (int) ($factGov['draft_count'] ?? 0),
                (int) ($factGov['needs_revalidation_count'] ?? 0),
                (int) ($audit['suspected_conflict_count'] ?? 0),
                (int) ($audit['confirmed_hallucination_count'] ?? 0),
                (int) ($audit['resolved_count'] ?? 0),
            );
            fputcsv($handle, array_map([self::class, 'csvSafeCell'], [
                $report->id,
                $report->title,
                $periodStart,
                $periodEnd,
                $versionId ?? '',
                $configVersion ?? '',
                $entityVersion,
                'fact_governance',
                '',
                '',
                '',
                '',
                '',
                '品牌事实卡与幻觉防漂移治理',
                $audit ? 'audited' : 'not_audited',
                'geo05',
                '',
                '',
                '',
                '',
                (string) ($audit['checked_runs_count'] ?? 0),
                '',
                '',
                '',
                $factNote,
                '',
                $audit['audited_at'] ?? ($payload['generated_at'] ?? ''),
            ]), ',', '"', '');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * 生成单文件自包含 HTML 周期战报。
     */
    public function toHtml(ProjectPeriodicReport $report): string
    {
        $payload = is_array($report->snapshot_payload) ? $report->snapshot_payload : [];
        $project = is_array($payload['project'] ?? null) ? $payload['project'] : [];
        $period = is_array($payload['period'] ?? null) ? $payload['period'] : [];
        $disclaimers = is_array($payload['disclaimers'] ?? null) ? $payload['disclaimers'] : [];
        $monitoring = is_array($payload['monitoring'] ?? null) ? $payload['monitoring'] : [];
        $cohort = is_array($monitoring['cohort'] ?? null) ? $monitoring['cohort'] : [];
        $entityCfg = is_array($monitoring['entity_config'] ?? null) ? $monitoring['entity_config'] : [];
        $denom = is_array($monitoring['denominator'] ?? null) ? $monitoring['denominator'] : [];
        $work = is_array($payload['completed_work'] ?? null) ? $payload['completed_work'] : [];
        $comparison = is_array($payload['comparison'] ?? null) ? $payload['comparison'] : [];
        $notes = [
            'summary' => $report->notes_summary ?? ($payload['notes']['summary'] ?? null),
            'limitations' => $report->notes_limitations ?? ($payload['notes']['limitations'] ?? null),
            'next_actions' => $report->notes_next_actions ?? ($payload['notes']['next_actions'] ?? null),
        ];

        $periodStart = $report->period_start?->format('Y-m-d') ?? ($period['period_start'] ?? '—');
        $periodEnd = $report->period_end?->format('Y-m-d') ?? ($period['period_end'] ?? '—');
        $generatedAtRaw = $report->generated_at?->toIso8601String() ?? ($payload['generated_at'] ?? null);
        $generatedAt = $this->formatDisplayTimestamp($generatedAtRaw);
        $cohortLabel = ! empty($cohort['question_set_version_id'])
            ? sprintf(
                '%s · 版本 #%s（v%s） · 配置 %s · %s / %s',
                $cohort['question_set_name'] ?? '固定问集',
                $cohort['question_set_version_id'],
                $cohort['version_number'] ?? '?',
                $cohort['config_version'] ?? '—',
                $cohort['provider'] ?? '—',
                $cohort['model'] ?? '—',
            )
            : '未绑定固定问集同口径版本（监测缺数 / 无样本）';

        $brandUrlHtml = $this->renderSafeLink($project['brand_url'] ?? null);

        $html = [];
        $html[] = '<!DOCTYPE html>';
        $html[] = '<html lang="zh-CN">';
        $html[] = '<head>';
        $html[] = '<meta charset="utf-8">';
        $html[] = '<meta name="viewport" content="width=device-width, initial-scale=1">';
        $html[] = '<meta name="robots" content="noindex, nofollow">';
        $html[] = '<meta http-equiv="Content-Security-Policy" content="'.$this->esc(self::HTML_META_CSP).'">';
        $html[] = '<title>'.$this->esc($report->title).' · 客户周期战报 #'.$this->esc($report->id).'</title>';
        $html[] = '<style>'.$this->inlineStyles().'</style>';
        $html[] = '</head>';
        $html[] = '<body>';
        $html[] = '<main class="page">';

        // 页头
        $html[] = '<header class="hero">';
        $html[] = '<div class="eyebrow">GEO 客户周期交付战报 · 不可变冻结快照 #'.$this->esc($report->id).' · 规则 '.$this->esc($report->rule_version).'</div>';
        $html[] = '<h1>'.$this->esc($report->title).'</h1>';
        $html[] = '<div class="meta-grid">';
        $html[] = '<div><span class="meta-k">项目 / 品牌</span><strong>'.$this->esc($project['name'] ?? '—').' / '.$this->esc($project['brand_name'] ?? '—').'</strong></div>';
        $html[] = '<div><span class="meta-k">统计周期</span><strong>'.$this->esc($periodStart).' 至 '.$this->esc($periodEnd).'</strong></div>';
        $html[] = '<div><span class="meta-k">快照冻结时间</span><strong>'.$this->esc($generatedAt).'</strong></div>';
        $html[] = '<div><span class="meta-k">官网公开地址</span><strong>'.$brandUrlHtml.'</strong></div>';
        $html[] = '<div><span class="meta-k">固定问集与采样配置</span><strong>'.$this->esc($cohortLabel).'</strong></div>';
        $html[] = '<div><span class="meta-k">实体配置版本</span><strong><code>'.$this->esc($entityCfg['entity_config_version'] ?? '—').'</code>（'.(! empty($entityCfg['confirmed']) ? '已人工确认' : '继承项目基础字段').'）</strong></div>';
        $html[] = '</div>';
        $html[] = '</header>';

        // 强制口径与边界声明
        $html[] = '<section class="notice-box" aria-label="统计口径与防误导声明">';
        $html[] = '<h2>测量口径与样本边界声明（必读）</h2>';
        $html[] = '<ul>';
        $html[] = '<li><strong>样本回答声量（SOV）非市场份额：</strong>'.$this->esc($disclaimers['sov_scope'] ?? '样本回答声量仅代表本项目已采集联网回答中的提及命中占比，绝不代表真实行业市场占有率。').'</li>';
        $html[] = '<li><strong>供应商联网 API 采样边界：</strong>'.$this->esc($disclaimers['api_sampling_boundary'] ?? '监测样本来自供应商联网 API 采样，受时间与检索波动影响，不等同消费端产品全量排名。').'</li>';
        $html[] = '<li><strong>零额外模型推理与缺数诚实展示：</strong>'.$this->esc($disclaimers['no_fabricated_effect'] ?? '无样本直接标注「缺数 / 无样本」，不做 0% 伪装，不画虚构趋势曲线，不编造因果归因。').'</li>';
        $html[] = '<li><strong>发布核验口径：</strong>'.$this->esc($disclaimers['publication_boundary'] ?? '仅具备合法 http(s) 公开地址的已完成发布记录计入「真实已公开链接」；草稿与待审单列。').'</li>';
        $html[] = '</ul>';
        $html[] = '</section>';

        // 一、样本覆盖率与缺失拆解
        $html[] = '<section class="card">';
        $html[] = '<div class="section-head"><h2>一、监测样本覆盖率与缺失拆解</h2><span class="badge '.(($monitoring['has_data'] ?? false) ? 'badge-ok' : 'badge-warn').'">'.$this->esc($monitoring['status_label'] ?? '监测缺数 / 无样本').'</span></div>';
        $plannedCount = (int) ($denom['planned_count'] ?? 0);
        if ($plannedCount === 0) {
            $html[] = '<p class="empty-box">本期所选同口径下暂无已入库固定问集监测样本（<strong>缺数 / 无样本</strong>）。系统不做 0% 伪装，亦不绘制虚构曲线。</p>';
            if ((int) ($monitoring['unversioned_runs_in_period_count'] ?? 0) > 0) {
                $html[] = '<p class="hint">注：本周期内另有 '.$this->esc($monitoring['unversioned_runs_in_period_count']).' 条非固定问集自由提问记录，因缺少版本化测量口径，按规定不混入同口径声量统计。</p>';
            }
        } else {
            $html[] = '<div class="kpi-grid">';
            $html[] = $this->kpiCard('计划样本数', (string) $plannedCount, '包含全部采样轮次（冻结 run 数：'.count($monitoring['run_ids'] ?? []).'）');
            $html[] = $this->kpiCard('合格联网回答数', (string) ((int) ($denom['qualified_completed_count'] ?? 0)), '进入品牌提及率与 SOV 分析分母');
            $html[] = $this->kpiCard('样本覆盖率', $this->formatRateText($denom['coverage_rate'] ?? null), '合格联网回答 / 计划样本');
            $html[] = $this->kpiCard('样本缺失率', $this->formatRateText($denom['missing_rate'] ?? null), '失败 '.$this->esc($denom['failed_count'] ?? 0).' · 未知/待核对 '.$this->esc($denom['unknown_count'] ?? 0).' · 未搜索 '.$this->esc($denom['no_search_count'] ?? 0).' · 空回答 '.$this->esc($denom['empty_answer_count'] ?? 0));
            $html[] = '</div>';
            $html[] = '<p class="hint">分母保护规则：失败、待核对/未知（reconciliation_required）、未执行联网搜索或空回答均单列计入缺失拆解，绝不混入合格分母充当「品牌未出现」。</p>';
            if (($monitoring['selection_mode'] ?? '') === 'explicit_batches' && ! empty($monitoring['batch_ids'])) {
                $batchCodes = array_map(
                    fn ($b): string => '<code>'.$this->esc((string) $b).'</code>',
                    (array) $monitoring['batch_ids'],
                );
                $html[] = '<p class="hint">本期按人工勾选的指定监测批次冻结（共 '.count($batchCodes).' 批）：'.implode('、', $batchCodes).'，未混入同日其他批次。</p>';
            }
            if ((int) ($monitoring['archived_runs_excluded_count'] ?? 0) > 0) {
                $archivedBatchCount = count((array) ($monitoring['archived_batch_ids_excluded'] ?? []));
                $html[] = '<p class="hint">已排除 '.$this->esc($archivedBatchCount).' 个已归档的 0 样本故障测试批（共 '.$this->esc($monitoring['archived_runs_excluded_count']).' 条记录，保留审计留痕但不计入客户战报分母）。</p>';
            }
        }
        $html[] = '</section>';

        // 二、非品牌词 / 含品牌词分层 SOV
        $html[] = '<section class="card">';
        $html[] = '<h2>二、分层样本回答声量（SOV）与品牌引用核验</h2>';
        $html[] = '<p class="hint">非品牌提示词（Unbranded，反映自然品类检索可见性）与含品牌提示词（Branded，反映品牌指名检索表现）严格分表统计，绝不混算平均。</p>';
        $html[] = $this->renderStratumSection('2.1 非品牌提示词（Unbranded）', $monitoring['strata']['unbranded'] ?? []);
        $html[] = $this->renderStratumSection('2.2 含品牌提示词（Branded）', $monitoring['strata']['branded'] ?? []);
        $html[] = '</section>';

        // 三、同口径变化对比
        $html[] = '<section class="card">';
        $html[] = '<h2>三、同口径跨期变化对比</h2>';
        $html[] = $this->renderComparisonSection($comparison);
        $html[] = '</section>';

        // 四、检索参考 vs 正文引用双榜（含多平台第三方信源分布图）
        $html[] = '<section class="card">';
        $html[] = '<h2>四、多平台信源分布与高频信源双榜（检索参考 vs 已对齐正文引用）</h2>';
        $html[] = '<p class="hint">「检索参考」为上游联网搜索返回的候选网页；「正文引用」仅统计回答正文显式附带可对齐 URL 或上游结构化锚点的链接，孤立 [1] 数字角标绝不臆造映射。</p>';
        $platformDist = is_array($payload['platform_distribution'] ?? null) ? $payload['platform_distribution'] : null;
        if ($platformDist !== null && ! empty($platformDist['categories'])) {
            $html[] = $this->renderPlatformDistributionSection($platformDist);
        }
        $html[] = $this->renderDualCitationBoards($monitoring['citation_leaderboards'] ?? []);
        $html[] = '</section>';

        // 五、代表回答摘录
        $html[] = '<section class="card">';
        $html[] = '<h2>五、代表回答摘录与原始来源证据</h2>';
        $html[] = $this->renderRepresentativeExcerpts($monitoring['representative_excerpts'] ?? []);
        $html[] = '</section>';

        // 六、本期已完成工作（严格区分真发布 vs 草稿）
        $html[] = '<section class="card">';
        $html[] = '<h2>六、本期已完成工作（严格区分真实已公开链接与草稿）</h2>';
        $html[] = $this->renderCompletedWorkSection($work);
        $html[] = '</section>';

        // 附加治理节：发稿回链追踪与品牌事实口径防漂移（兼容历史旧快照）
        $pubBacklinks = is_array($payload['publication_backlinks'] ?? null) ? $payload['publication_backlinks'] : null;
        $factGov = is_array($payload['fact_governance'] ?? null) ? $payload['fact_governance'] : null;
        if ($pubBacklinks !== null || $factGov !== null) {
            $html[] = '<section class="card">';
            $html[] = '<h2>发稿回链追踪与品牌事实防漂移治理</h2>';
            if ($pubBacklinks !== null) {
                $html[] = $this->renderPublicationBacklinksSection($pubBacklinks);
            }
            if ($factGov !== null) {
                $html[] = $this->renderFactGovernanceSection($factGov);
            }
            $html[] = '</section>';
        }

        // 七、人工行动总结、局限补充与下期计划
        $html[] = '<section class="card">';
        $html[] = '<h2>七、本期行动总结、局限说明与下期计划</h2>';
        $html[] = '<div class="notes-grid">';
        $html[] = '<div class="note-block"><h3>本期行动总结</h3><div>'.$this->formatMultilineNote($notes['summary']).'</div></div>';
        $html[] = '<div class="note-block"><h3>局限与外部干扰补充</h3><div>'.$this->formatMultilineNote($notes['limitations'], '未额外补充；请结合上方测量口径声明审阅样本量与模型采样波动。').'</div></div>';
        $html[] = '<div class="note-block"><h3>下期行动计划</h3><div>'.$this->formatMultilineNote($notes['next_actions']).'</div></div>';
        $html[] = '</div>';
        $html[] = '</section>';

        $html[] = '<footer class="foot">言及 GEO 工作台导出 · 快照 #'.$this->esc($report->id).' · 数据已于 '.$this->esc($generatedAt).' 冻结（重开或重导永不随新监测漂移）</footer>';
        $html[] = '</main>';
        $html[] = '</body>';
        $html[] = '</html>';

        return implode("\n", $html);
    }

    /**
     * 生成面向客户老板/决策者的通俗中文「对外汇报版」单文件 HTML 阶段战报。
     * 全程只读冻结的 snapshot_payload，0 次额外模型调用；保留完整诚实边界（移至末页附录），
     * 隐藏内部版本号、配置哈希与英文工程术语。
     */
    public function toClientHtml(ProjectPeriodicReport $report): string
    {
        $payload = is_array($report->snapshot_payload) ? $report->snapshot_payload : [];
        $project = is_array($payload['project'] ?? null) ? $payload['project'] : [];
        $period = is_array($payload['period'] ?? null) ? $payload['period'] : [];
        $monitoring = is_array($payload['monitoring'] ?? null) ? $payload['monitoring'] : [];
        $cohort = is_array($monitoring['cohort'] ?? null) ? $monitoring['cohort'] : [];
        $denom = is_array($monitoring['denominator'] ?? null) ? $monitoring['denominator'] : [];
        $strata = is_array($monitoring['strata'] ?? null) ? $monitoring['strata'] : [];
        $work = is_array($payload['completed_work'] ?? null) ? $payload['completed_work'] : [];
        $comparison = is_array($payload['comparison'] ?? null) ? $payload['comparison'] : [];
        $pubBacklinks = is_array($payload['publication_backlinks'] ?? null) ? $payload['publication_backlinks'] : null;
        $factGov = is_array($payload['fact_governance'] ?? null) ? $payload['fact_governance'] : null;
        $notes = [
            'summary' => $report->notes_summary ?? ($payload['notes']['summary'] ?? null),
            'limitations' => $report->notes_limitations ?? ($payload['notes']['limitations'] ?? null),
            'next_actions' => $report->notes_next_actions ?? ($payload['notes']['next_actions'] ?? null),
        ];

        $brandName = trim((string) ($project['brand_name'] ?? $project['name'] ?? '本品牌'));
        $projectName = trim((string) ($project['name'] ?? $brandName));
        $periodStart = $report->period_start?->format('Y-m-d') ?? ($period['period_start'] ?? '—');
        $periodEnd = $report->period_end?->format('Y-m-d') ?? ($period['period_end'] ?? '—');
        $hasData = (bool) ($monitoring['has_data'] ?? false);
        $plannedCount = (int) ($denom['planned_count'] ?? 0);

        $unbrandedBrand = $this->findBrandEntityRow($strata['unbranded'] ?? []);
        $brandedBrand = $this->findBrandEntityRow($strata['branded'] ?? []);

        $pubs = is_array($work['publications'] ?? null) ? $work['publications'] : [];
        $articles = is_array($work['articles'] ?? null) ? $work['articles'] : [];
        $verifiedPublicCount = (int) ($pubs['verified_public_count'] ?? 0);
        $draftOrUnpublishedCount = (int) ($pubs['draft_or_unpublished_count'] ?? 0);
        $draftArticlesCount = (int) ($articles['draft_or_pending_count'] ?? 0);

        $title = "{$brandName} · AI 搜索优化阶段汇报（{$periodStart} 至 {$periodEnd}）";

        $html = [];
        $html[] = '<!DOCTYPE html>';
        $html[] = '<html lang="zh-CN">';
        $html[] = '<head>';
        $html[] = '<meta charset="utf-8">';
        $html[] = '<meta name="viewport" content="width=device-width, initial-scale=1">';
        $html[] = '<meta name="robots" content="noindex, nofollow">';
        $html[] = '<meta http-equiv="Content-Security-Policy" content="'.$this->esc(self::HTML_META_CSP).'">';
        $html[] = '<title>'.$this->esc($title).'</title>';
        $html[] = '<style>'.$this->inlineStyles().'</style>';
        $html[] = '</head>';
        $html[] = '<body>';
        $html[] = '<main class="page">';

        // 页头
        $html[] = '<header class="hero">';
        $html[] = '<div class="eyebrow">AI 搜索优化阶段汇报 · 对外客户版</div>';
        $html[] = '<h1>'.$this->esc($title).'</h1>';
        $html[] = '<div class="meta-grid">';
        $html[] = '<div><span class="meta-k">汇报对象</span><strong>'.$this->esc($projectName.($brandName !== $projectName ? ' / '.$brandName : '')).'</strong></div>';
        $html[] = '<div><span class="meta-k">统计周期</span><strong>'.$this->esc($periodStart).' 至 '.$this->esc($periodEnd).'</strong></div>';
        $html[] = '<div><span class="meta-k">官方网站</span><strong>'.$this->renderSafeLink($project['brand_url'] ?? null, null, '暂未登记独立官网').'</strong></div>';
        $engineDisplay = ! empty($cohort['question_set_version_id'])
            ? sprintf('%s（%s）', $this->friendlyEngineLabel((string) ($cohort['provider'] ?? '')), (string) ($cohort['question_set_name'] ?? '固定对比题库'))
            : '尚未建立固定对比题库（本轮为阶段摸底）';
        $html[] = '<div><span class="meta-k">对比题库与平台</span><strong>'.$this->esc($engineDisplay).'</strong></div>';
        $html[] = '</div>';
        $html[] = '</header>';

        // 一、一页看懂本期成效
        $html[] = '<section class="card">';
        $html[] = '<div class="section-head"><h2>一、一页看懂本期成效</h2><span class="badge '.($hasData ? 'badge-ok' : 'badge-warn').'">'.$this->esc($hasData ? '已完成同题库实测' : '待建立固定对比题库').'</span></div>';
        $html[] = '<div class="kpi-grid">';

        $unbrandedRate = $this->formatRateText($unbrandedBrand['mention_rate'] ?? null, '暂无样本');
        $unbrandedSub = $unbrandedBrand !== null && isset($unbrandedBrand['mentioned_run_count'])
            ? '合格问答中提到 '.$this->esc($unbrandedBrand['mentioned_run_count']).' 次（未含品牌名）'
            : '客户找服务商时 AI 提到我们的比例';
        $html[] = $this->kpiCard('按需求找服务商时被提到', $unbrandedRate, $unbrandedSub);

        $brandedRate = $this->formatRateText($brandedBrand['mention_rate'] ?? null, '暂无样本');
        $brandedSub = $brandedBrand !== null && isset($brandedBrand['mentioned_run_count'])
            ? '直接搜公司名时提到 '.$this->esc($brandedBrand['mentioned_run_count']).' 次'
            : '客户直接搜公司名时的露出比例';
        $html[] = $this->kpiCard('直接搜公司名时露出', $brandedRate, $brandedSub);

        $html[] = $this->kpiCard(
            '已正式公开的文章',
            $verifiedPublicCount.' 篇',
            '草稿/未公开单列：'.($draftOrUnpublishedCount + $draftArticlesCount).' 篇（不计入已发布）',
        );

        $hitCount = $pubBacklinks !== null ? (int) ($pubBacklinks['summary']['hit_count'] ?? 0) : null;
        $hitVal = $pubBacklinks === null ? '待上线跟踪' : ($verifiedPublicCount === 0 ? '暂无已发文章' : $hitCount.' 篇命中');
        $hitSub = $pubBacklinks === null ? '发稿并登记公开链接后自动统计' : '已发公开文章被 AI 实际引用的数量';
        $html[] = $this->kpiCard('已发文章被 AI 引用', $hitVal, $hitSub);
        $html[] = '</div>';

        if ($plannedCount === 0) {
            $html[] = '<p class="empty-box">本周期尚未建立同题库可对比的实测记录（<strong>暂无样本</strong>）。我们先保留现有真实状态，待确认固定提问清单后，后续每期即可直观看到前后变化。</p>';
            if ((int) ($monitoring['unversioned_runs_in_period_count'] ?? 0) > 0) {
                $html[] = '<p class="hint">提示：本周期内另有 '.$this->esc($monitoring['unversioned_runs_in_period_count']).' 次自由摸底提问，因尚未锁定固定题库，暂不混入正式对比占比。</p>';
            }
        } elseif (! empty($comparison['has_baseline']) && ! empty($comparison['comparable'])) {
            $unbrandedDelta = $comparison['deltas']['unbranded']['brand_mention_rate'] ?? null;
            $deltaNote = $this->formatClientDeltaText($unbrandedDelta);
            $html[] = '<p class="notice-inline"><strong>较上期变化：</strong>客户按需求找服务商时，AI 提到我们的比例 '.$this->esc($deltaNote).'（对比上期同题库同平台结果）。</p>';
        }
        $html[] = '</section>';

        // 二、AI 回答露出与同行对比
        $html[] = '<section class="card">';
        $html[] = '<h2>二、AI 回答露出与同行对比</h2>';
        $html[] = '<p class="hint">以下将“客户按需求找服务商”与“客户直接搜公司名”分开展示，避免结果混淆。</p>';
        $html[] = $this->renderClientStratumTable('2.1 潜在客户按需求找服务商时', $strata['unbranded'] ?? []);
        $html[] = $this->renderClientStratumTable('2.2 客户直接搜公司名时', $strata['branded'] ?? []);
        $html[] = $this->renderClientCitationBoards($monitoring['citation_leaderboards'] ?? []);
        $html[] = '</section>';

        // 三、AI 真实回答节选
        $html[] = '<section class="card">';
        $html[] = '<h2>三、AI 真实回答节选</h2>';
        $html[] = $this->renderClientExcerpts($monitoring['representative_excerpts'] ?? []);
        $html[] = '</section>';

        // 四、本期落地成果、品牌口径与下期计划
        $html[] = '<section class="card">';
        $html[] = '<h2>四、本期落地成果与下期计划</h2>';
        $html[] = $this->renderClientCompletedWork($work, $factGov);
        $html[] = '<div class="notes-grid">';
        $html[] = '<div class="note-block"><h3>本期工作总结</h3><div>'.$this->formatMultilineNote($notes['summary']).'</div></div>';
        $html[] = '<div class="note-block"><h3>下期重点安排</h3><div>'.$this->formatMultilineNote($notes['next_actions']).'</div></div>';
        $html[] = '</div>';
        $html[] = '</section>';

        // 末页附录：口径说明与诚实边界
        $html[] = '<section class="card">';
        $html[] = '<section class="notice-box" aria-label="统计口径与诚信说明">';
        $html[] = '<h2>附录 · 统计口径与诚信说明</h2>';
        $html[] = '<ul>';
        $html[] = '<li>本报告中的“推荐露出占比”仅基于本期实际采集的 AI 问答样本计算，不代表整体市场份额。</li>';
        $html[] = '<li>不同时间、地区及 AI 模型版本下的回答会存在波动；正式验收建议以双方确认的固定题库、同平台批量复测为准，不以单次手机截图为准。</li>';
        $html[] = '<li>“已正式公开的文章”仅统计已上线且具备可访问公开链接的内容；本地草稿与待审稿件均已单列展示。</li>';
        if (trim((string) ($notes['limitations'] ?? '')) !== '') {
            $html[] = '<li>本期补充说明：'.$this->esc(trim((string) $notes['limitations'])).'</li>';
        }
        $html[] = '</ul>';
        $html[] = '</section>';
        $html[] = '</section>';

        $html[] = '<footer class="foot">'.$this->esc($brandName).' · AI 搜索优化阶段汇报（对外客户版）</footer>';
        $html[] = '</main>';
        $html[] = '</body>';
        $html[] = '</html>';

        return implode("\n", $html);
    }

    /**
     * @param  array<string, mixed>  $stratum
     * @return array<string, mixed>|null
     */
    private function findBrandEntityRow(array $stratum): ?array
    {
        $entities = is_array($stratum['sov']['entities'] ?? null) ? $stratum['sov']['entities'] : [];
        foreach ($entities as $entity) {
            if (($entity['entity_type'] ?? '') === 'brand') {
                return $entity;
            }
        }

        return null;
    }

    private function friendlyEngineLabel(string $provider): string
    {
        $lower = strtolower(trim($provider));
        if (str_contains($lower, 'volces') || str_contains($lower, 'ark') || str_contains($provider, '豆包')) {
            return '豆包联网搜索';
        }
        if (str_contains($lower, 'dashscope') || str_contains($provider, '通义') || str_contains($provider, '百炼')) {
            return '通义联网搜索';
        }
        if (str_contains($lower, 'hunyuan') || str_contains($provider, '混元') || str_contains($provider, '元宝')) {
            return '腾讯混元联网搜索';
        }
        if (str_contains($lower, 'qianfan') || str_contains($lower, 'ernie') || str_contains($provider, '千帆') || str_contains($provider, '文心')) {
            return '百度千帆联网搜索';
        }
        if (str_contains($lower, 'bigmodel') || str_contains($lower, 'zhipu') || str_contains($lower, 'glm') || str_contains($provider, '智谱')) {
            return '智谱清言联网搜索';
        }
        if (str_contains($lower, 'moonshot') || str_contains($lower, 'kimi') || str_contains($provider, '月之暗面')) {
            return 'Kimi 联网搜索';
        }
        if (str_contains($lower, 'openai')) {
            return 'OpenAI 联网搜索';
        }

        return $provider !== '' ? $provider : 'AI 联网搜索';
    }

    private function formatClientDeltaText(mixed $delta): string
    {
        if (! is_numeric($delta)) {
            return '暂无可比差异';
        }
        $pct = round(((float) $delta) * 100, 1);
        if ($pct > 0) {
            return '提升 +'.$pct.' 个百分点';
        }
        if ($pct < 0) {
            return '下降 '.$pct.' 个百分点';
        }

        return '与上期持平';
    }

    /**
     * @param  array<string, mixed>  $stratum
     */
    private function renderClientStratumTable(string $heading, array $stratum): string
    {
        $denom = is_array($stratum['denominator'] ?? null) ? $stratum['denominator'] : [];
        $entities = is_array($stratum['sov']['entities'] ?? null) ? $stratum['sov']['entities'] : [];
        $qualified = (int) ($denom['qualified_completed_count'] ?? 0);

        $totalMentions = isset($stratum['sov']['total_entity_mentions']) && is_numeric($stratum['sov']['total_entity_mentions'])
            ? (int) $stratum['sov']['total_entity_mentions']
            : array_sum(array_map(
                static fn (array $e): int => (int) ($e['mentioned_runs_count'] ?? $e['mention_count'] ?? 0),
                $entities,
            ));
        $isSmallSample = $totalMentions > 0 && $totalMentions < 3;

        $out = ['<div class="subcard">'];
        $out[] = '<div class="section-head"><h3>'.$this->esc($heading).'</h3><span class="muted">有效问答样本 '.$this->esc($qualified).' 条</span></div>';
        if ($entities === []) {
            $out[] = '<p class="empty-box">暂无样本。</p></div>';

            return implode("\n", $out);
        }

        if ($isSmallSample) {
            $out[] = '<p class="hint">本组测试样本仅检出 '.$this->esc($totalMentions).' 次实体提及（小样本），推荐露出占比波动较大，请结合“被提到占比”综合判断。</p>';
        }

        $out[] = '<div class="table-wrap"><table><thead><tr>';
        $out[] = '<th>品牌 / 同行</th><th>角色</th><th>被提到占比</th><th>推荐露出占比（测试样本）</th><th>回答附带官方链接比例</th>';
        $out[] = '</tr></thead><tbody>';
        foreach ($entities as $entity) {
            $isBrand = ($entity['entity_type'] ?? '') === 'brand';
            $role = $isBrand ? '<span class="badge badge-ok">我们</span>' : '<span class="badge badge-muted">同行</span>';
            $sovText = $this->formatRateText($entity['sov'] ?? null, '暂无样本');
            $hits = (int) ($entity['mentioned_runs_count'] ?? $entity['mention_count'] ?? 0);
            if ($isSmallSample && $hits > 0 && is_numeric($entity['sov'] ?? null) && (float) $entity['sov'] > 0) {
                $sovText .= '（'.$hits.'/'.$totalMentions.' 次命中 · 小样本）';
            }
            $out[] = '<tr>'
                .'<td><strong>'.$this->esc($entity['name'] ?? '—').'</strong></td>'
                .'<td>'.$role.'</td>'
                .'<td>'.$this->esc($this->formatRateText($entity['mention_rate'] ?? null, '暂无样本')).'</td>'
                .'<td>'.$this->esc($sovText).'</td>'
                .'<td>'.$this->esc($this->formatRateText($entity['answer_citation_rate'] ?? null, '未登记域名')).'</td>'
                .'</tr>';
        }
        $out[] = '</tbody></table></div></div>';

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $boards
     */
    private function renderClientCitationBoards(array $boards): string
    {
        $retrieval = is_array($boards['retrieval_hosts'] ?? null) ? $boards['retrieval_hosts'] : [];
        $citations = is_array($boards['answer_citation_hosts'] ?? null) ? $boards['answer_citation_hosts'] : [];

        $out = ['<div class="dual-grid">'];
        $out[] = '<div class="subcard"><h3>AI 查资料最常参考的网站</h3>';
        if ($retrieval === []) {
            $out[] = '<p class="empty-box">暂无参考网站记录。</p>';
        } else {
            $out[] = '<ul>';
            foreach (array_slice($retrieval, 0, 8) as $row) {
                $host = (string) ($row['host'] ?? '—');
                $owner = trim((string) ($row['owner_name'] ?? ''));
                $count = (int) ($row['retrieval_run_count'] ?? 0);
                $out[] = '<li><strong>'.$this->esc($host).'</strong>'.($owner !== '' ? '（'.$this->esc($owner).'）' : '').' · 出现 '.$this->esc($count).' 次</li>';
            }
            $out[] = '</ul>';
        }
        $out[] = '</div>';

        $out[] = '<div class="subcard"><h3>AI 回答直接附链接的网站</h3>';
        if ($citations === []) {
            $out[] = '<p class="empty-box">暂无直接附带链接的记录。</p>';
        } else {
            $out[] = '<ul>';
            foreach (array_slice($citations, 0, 8) as $row) {
                $host = (string) ($row['host'] ?? '—');
                $owner = trim((string) ($row['owner_name'] ?? ''));
                $count = (int) ($row['answer_citation_run_count'] ?? 0);
                $out[] = '<li><strong>'.$this->esc($host).'</strong>'.($owner !== '' ? '（'.$this->esc($owner).'）' : '').' · 引用 '.$this->esc($count).' 次</li>';
            }
            $out[] = '</ul>';
        }
        $out[] = '</div></div>';

        return implode("\n", $out);
    }

    /**
     * @param  list<array<string, mixed>>  $excerpts
     */
    private function renderClientExcerpts(array $excerpts): string
    {
        if ($excerpts === []) {
            return '<p class="empty-box">本周期暂无可展示的 AI 真实回答节选。</p>';
        }

        $out = ['<div class="excerpt-list">'];
        foreach ($excerpts as $ex) {
            $brandTag = ($ex['brand_type'] ?? '') === 'branded'
                ? '直接搜公司名'
                : (($ex['brand_type'] ?? '') === 'unbranded' ? '按需求找服务商' : '摸底提问');
            $hitTag = ($ex['brand_mentioned'] ?? null) === true
                ? '<span class="badge badge-ok">已提到我们</span>'
                : (($ex['brand_mentioned'] ?? null) === false ? '<span class="badge badge-warn">未提到我们</span>' : '<span class="badge badge-muted">待核对</span>');
            $cleanExcerpt = MarkdownExcerptCleaner::clean((string) ($ex['answer_excerpt'] ?? ''));

            $out[] = '<article class="excerpt-item">';
            $out[] = '<div class="excerpt-head"><span class="badge badge-muted">'.$this->esc($brandTag).'</span>'.$hitTag.'</div>';
            $out[] = '<h4>提问：'.$this->esc($ex['question'] ?? '').'</h4>';
            $out[] = '<blockquote>'.$this->esc($cleanExcerpt).'</blockquote>';

            $links = [];
            foreach ($ex['verified_citation_urls'] ?? [] as $c) {
                $links[] = $this->renderSafeLink($c['url'] ?? null, $c['title'] ?: ($c['host'] ?? null));
            }
            if ($links !== []) {
                $out[] = '<div class="subtext"><strong>回答引用网页：</strong>'.implode(' · ', $links).'</div>';
            }
            $out[] = '</article>';
        }
        $out[] = '</div>';

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $work
     * @param  array<string, mixed>|null  $factGov
     */
    private function renderClientCompletedWork(array $work, ?array $factGov): string
    {
        $pubs = is_array($work['publications'] ?? null) ? $work['publications'] : [];
        $skills = is_array($work['skill_executions'] ?? null) ? $work['skill_executions'] : [];
        $deliveryBySkill = is_array($skills['by_skill'] ?? null) ? $skills['by_skill'] : [];
        $verifiedItems = is_array($pubs['verified_public_items'] ?? null) ? $pubs['verified_public_items'] : [];

        $out = ['<div class="dual-grid">'];
        $out[] = '<div class="subcard"><h3>已完成的优化动作</h3>';
        if ($deliveryBySkill === []) {
            $out[] = '<p class="empty-box">本周期暂无已完成的内容或诊断工作。</p>';
        } else {
            $out[] = '<ul>';
            foreach ($deliveryBySkill as $row) {
                $displayName = ClientPeriodicReportService::normalizeSkillDisplayName(
                    (string) ($row['skill_id'] ?? ''),
                    (string) ($row['skill_name'] ?? $row['skill_id'] ?? ''),
                );
                $out[] = '<li><strong>'.$this->esc($displayName).'</strong>：完成 '.$this->esc($row['count'] ?? 0).' 次</li>';
            }
            $out[] = '</ul>';
        }
        $out[] = '</div>';

        $out[] = '<div class="subcard"><h3>品牌标准口径核对</h3>';
        if ($factGov === null) {
            $out[] = '<p class="hint">尚未录入品牌标准口径卡片。</p>';
        } else {
            $activeCards = (int) ($factGov['active_ground_truth_count'] ?? $factGov['active_cards_count'] ?? 0);
            $suspected = (int) ($factGov['latest_audit']['suspected_conflict_count'] ?? 0);
            $out[] = '<ul>'
                .'<li>已生效品牌标准口径：<strong>'.$this->esc($activeCards).'</strong> 条</li>'
                .'<li>最近一次AI描述核对疑似偏差：<strong>'.$this->esc($suspected).'</strong> 项</li>'
                .'</ul>';
        }
        $out[] = '</div></div>';

        $out[] = '<div class="subcard"><h3>已正式公开的文章链接</h3>';
        if ($verifiedItems === []) {
            $out[] = '<p class="empty-box">本周期内暂无已公开发布并登记链接的文章（本地草稿与待审内容不计入）。</p>';
        } else {
            $out[] = '<ul>';
            foreach ($verifiedItems as $pub) {
                $out[] = '<li>'.$this->renderSafeLink($pub['public_url'] ?? null, $pub['title'] ?? null).'</li>';
            }
            $out[] = '</ul>';
        }
        $out[] = '</div>';

        return implode("\n", $out);
    }

    /**
     * CSV 公式注入防护：对 =、+、-、@、\t、\r、\n 开头（含前导空格后紧跟 =/+/-/@）的字符串统一加单引号前缀。
     */
    public static function csvSafeCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && (preg_match('/^[=+\-@\t\r\n]/u', $str) === 1 || preg_match('/^\s+[=+\-@]/u', $str) === 1)) {
            return "'".$str;
        }

        return $str;
    }

    // ── HTML 片段渲染辅助 ───────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $stratum
     */
    private function renderStratumSection(string $heading, array $stratum): string
    {
        $denom = is_array($stratum['denominator'] ?? null) ? $stratum['denominator'] : [];
        $sov = is_array($stratum['sov'] ?? null) ? $stratum['sov'] : [];
        $citations = is_array($stratum['citations'] ?? null) ? $stratum['citations'] : [];
        $entities = is_array($sov['entities'] ?? null) ? $sov['entities'] : [];

        $planned = (int) ($denom['planned_count'] ?? 0);
        $qualified = (int) ($denom['qualified_completed_count'] ?? 0);
        $verifiable = (int) ($citations['verifiable_runs_count'] ?? 0);
        $unverifiable = (int) ($citations['unverifiable_runs_count'] ?? 0);

        $out = [];
        $out[] = '<div class="subcard">';
        $out[] = '<div class="section-head"><h3>'.$this->esc($heading).'</h3>';
        $out[] = '<span class="muted">计划 '.$this->esc($planned).' · 合格回答 '.$this->esc($qualified).' · 正文引用可核验 '.$this->esc($verifiable).' / 待判定 '.$this->esc($unverifiable).'</span></div>';

        if ($entities === []) {
            $out[] = '<p class="empty-box">缺数 / 无样本（未配置实体或无记录）。</p></div>';

            return implode("\n", $out);
        }

        $out[] = '<div class="table-wrap"><table><thead><tr>';
        $out[] = '<th>实体</th><th>角色</th><th>合格提及回答数</th><th>回答提及率</th><th>样本回答声量（SOV）</th><th>检索参考域名命中率</th><th>正文引用域名命中率</th>';
        $out[] = '</tr></thead><tbody>';

        foreach ($entities as $ent) {
            $roleLabel = ($ent['entity_type'] ?? '') === 'brand' ? '本品牌' : '对比竞品';
            $configured = (bool) ($ent['configured'] ?? false);
            $hasDomains = ($ent['domains'] ?? []) !== [];
            $mentionedText = ! $configured
                ? '<span class="muted">未配置词条</span>'
                : ($qualified > 0 ? $this->esc($ent['mentioned_runs_count'] ?? 0).' / '.$this->esc($qualified) : '<span class="muted">无样本</span>');

            $out[] = '<tr>';
            $out[] = '<td><strong>'.$this->esc($ent['name'] ?? '—').'</strong>'
                .(! empty($ent['aliases']) ? '<div class="subtext">别名：'.$this->esc(implode('、', $ent['aliases'])).'</div>' : '')
                .(! empty($ent['domains']) ? '<div class="subtext">确认域名：<code>'.$this->esc(implode(', ', $ent['domains'])).'</code></div>' : '')
                .'</td>';
            $out[] = '<td><span class="badge '.(($ent['entity_type'] ?? '') === 'brand' ? 'badge-ok' : 'badge-muted').'">'.$this->esc($roleLabel).'</span></td>';
            $out[] = '<td>'.$mentionedText.'</td>';
            $out[] = '<td>'.$this->formatRateHtml($ent['mention_rate'] ?? null, ! $configured ? '未配置' : '无样本').'</td>';
            $out[] = '<td>'.$this->formatRateHtml($ent['sov'] ?? null, ! $configured ? '未配置' : '无样本').'</td>';
            $out[] = '<td>'.($hasDomains ? $this->formatRateHtml($ent['retrieval_domain_rate'] ?? null, '无样本') : '<span class="muted">未确认域名</span>').'</td>';
            $out[] = '<td>'.($hasDomains ? $this->formatRateHtml($ent['answer_citation_rate'] ?? null, '无样本') : '<span class="muted">未确认域名</span>').'</td>';
            $out[] = '</tr>';
        }

        $out[] = '</tbody></table></div></div>';

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $comparison
     */
    private function renderComparisonSection(array $comparison): string
    {
        if (empty($comparison['has_baseline'])) {
            return '<p class="empty-box">未选择上期对比战报快照；本期战报仅展示当期冻结观测数据，不做跨期相减。</p>';
        }

        $baseTitle = (string) ($comparison['baseline_title'] ?? ('快照 #'.($comparison['baseline_report_id'] ?? '')));
        $basePeriod = is_array($comparison['baseline_period'] ?? null)
            ? (($comparison['baseline_period']['period_start'] ?? '').' 至 '.($comparison['baseline_period']['period_end'] ?? ''))
            : '—';

        if (empty($comparison['comparable'])) {
            return '<div class="warn-box">'
                .'<strong>跨口径不可比（comparable: false）— 已阻断强行做减法</strong>'
                .'<p>所选对照战报：'.$this->esc($baseTitle).'（'.$this->esc($basePeriod).'）</p>'
                .'<p>不可比原因：'.$this->esc($comparison['reason'] ?? '问集版本或模型配置版本不同，不可直接相减。').'</p>'
                .'</div>';
        }

        $deltas = is_array($comparison['deltas'] ?? null) ? $comparison['deltas'] : [];
        $out = [];
        $out[] = '<div class="notice-inline"><strong>因果审慎提示：</strong>'
            .$this->esc($comparison['causality_disclaimer'] ?? '时间上同时变化，不证明单一动作因果。')
            .'（对照上期：'.$this->esc($baseTitle).' · '.$this->esc($basePeriod).'）';
        if (($comparison['entity_config_same'] ?? true) === false) {
            $out[] = '<br><strong>实体配置变动提示：</strong>本期实体别名/域名版本与上期不同，声量与引用变化可能部分来自实体识别词表调整。';
        }
        $out[] = '</div>';

        $rows = [
            ['样本覆盖率（总体）', $deltas['denominator']['coverage_rate'] ?? null],
            ['非品牌词 · 本品牌回答提及率', $deltas['unbranded']['brand_mention_rate'] ?? null],
            ['非品牌词 · 本品牌样本回答声量（SOV）', $deltas['unbranded']['brand_sov'] ?? null],
            ['非品牌词 · 本品牌检索参考域名率', $deltas['unbranded']['brand_retrieval_rate'] ?? null],
            ['非品牌词 · 本品牌正文引用域名率', $deltas['unbranded']['brand_answer_citation_rate'] ?? null],
            ['含品牌词 · 本品牌回答提及率', $deltas['branded']['brand_mention_rate'] ?? null],
            ['含品牌词 · 本品牌样本回答声量（SOV）', $deltas['branded']['brand_sov'] ?? null],
            ['含品牌词 · 本品牌正文引用域名率', $deltas['branded']['brand_answer_citation_rate'] ?? null],
        ];

        $out[] = '<div class="table-wrap"><table><thead><tr><th>同口径核心指标</th><th>上期快照值</th><th>本期快照值</th><th>同口径变化（百分点 pp）</th></tr></thead><tbody>';
        foreach ($rows as [$label, $diff]) {
            $b = is_array($diff) ? ($diff['baseline'] ?? null) : null;
            $c = is_array($diff) ? ($diff['current'] ?? null) : null;
            $d = is_array($diff) ? ($diff['delta'] ?? null) : null;

            $out[] = '<tr>';
            $out[] = '<td>'.$this->esc($label).'</td>';
            $out[] = '<td>'.$this->formatRateHtml($b, '无样本').'</td>';
            $out[] = '<td>'.$this->formatRateHtml($c, '无样本').'</td>';
            $out[] = '<td>'.$this->formatDeltaHtml($d).'</td>';
            $out[] = '</tr>';
        }
        $out[] = '</tbody></table></div>';

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $dist
     */
    private function renderPlatformDistributionSection(array $dist): string
    {
        $categories = is_array($dist['categories'] ?? null) ? $dist['categories'] : [];
        if ($categories === []) {
            return '';
        }

        $totalHosts = (int) ($dist['total_source_hosts'] ?? 0);
        $tpHosts = (int) ($dist['total_third_party_hosts'] ?? 0);
        $tpShare = $this->formatRateText($dist['third_party_host_share'] ?? null, '—');

        $out = ['<h3>4.0 多平台第三方信源分布（共 '.$totalHosts.' 个域名 · 第三方占 '.$tpShare.' ['.$tpHosts.'/'.$totalHosts.']）</h3>'];
        $out[] = '<table><thead><tr><th>平台类别</th><th>归属</th><th>域名数</th><th>检索参考命中</th><th>正文引用命中</th><th>信源命中占比</th><th>代表站点</th></tr></thead><tbody>';
        foreach ($categories as $cat) {
            $topHosts = array_map(static function (array $h): string {
                $lbl = (string) ($h['platform_label'] ?? '');
                $host = (string) ($h['host'] ?? '');
                if ($lbl !== '' && ! in_array($lbl, ['独立第三方站点', '品牌官网', '竞品官网'], true)) {
                    return $lbl.'（'.$host.'）';
                }

                return $host;
            }, (array) ($cat['top_hosts'] ?? []));

            $out[] = '<tr>'
                .'<td><strong>'.$this->esc($cat['category_label'] ?? '—').'</strong></td>'
                .'<td>'.(! empty($cat['is_third_party']) ? '<span class="badge">第三方平台</span>' : '<span class="badge badge-ok">品牌/竞品自有</span>').'</td>'
                .'<td>'.$this->esc((int) ($cat['host_count'] ?? 0)).'</td>'
                .'<td>'.$this->esc((int) ($cat['retrieval_hit_sum'] ?? 0)).'</td>'
                .'<td>'.$this->esc((int) ($cat['answer_citation_hit_sum'] ?? 0)).'</td>'
                .'<td>'.$this->formatRateHtml($cat['share_of_host_hits'] ?? null, '—').'</td>'
                .'<td>'.$this->esc(implode('、', $topHosts) ?: '—').'</td>'
                .'</tr>';
        }
        $out[] = '</tbody></table>';

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $backlinks
     */
    private function renderPublicationBacklinksSection(array $backlinks): string
    {
        $summary = is_array($backlinks['summary'] ?? null) ? $backlinks['summary'] : [];
        $items = is_array($backlinks['items'] ?? null) ? $backlinks['items'] : [];
        $byCat = is_array($backlinks['by_platform_category'] ?? null) ? $backlinks['by_platform_category'] : [];

        $out = ['<h3>官号与垂媒发稿回链追踪（精确 URL 匹配 · 仅计已公开发布链接）</h3>'];
        $out[] = '<div class="kpi-grid">';
        $out[] = $this->kpiCard('已发公开链接', (string) ((int) ($summary['published_url_count'] ?? 0)).' 篇', '已排除草稿/未完成 '.((int) ($summary['excluded_draft_count'] ?? 0)).' 条');
        $out[] = $this->kpiCard('精确命中 AI 引用', (string) ((int) ($summary['exact_cited_count'] ?? 0)).' 篇', '命中率 '.$this->formatRateText($summary['exact_citation_rate'] ?? null, '—').'（正文直引 '.((int) ($summary['exact_answer_cited_count'] ?? 0)).' 篇）');
        $out[] = $this->kpiCard('仅同域名出现', (string) ((int) ($summary['domain_only_seen_count'] ?? 0)).' 篇', '本篇链接暂未命中，绝不冒充已引用');
        $out[] = $this->kpiCard('已扫描监测回答', (string) ((int) ($summary['visibility_runs_scanned'] ?? 0)).' 条', '本项目已完成监测样本');
        $out[] = '</div>';

        if ($byCat !== []) {
            $pills = array_map(
                fn (array $c): string => '<span class="badge">'.$this->esc($c['category_label'] ?? '').'：已发 '.$this->esc((int) ($c['published_count'] ?? 0)).' · 命中 '.$this->esc((int) ($c['exact_cited_count'] ?? 0)).'</span>',
                $byCat,
            );
            $out[] = '<p class="hint">按平台类别分布：'.implode(' ', $pills).'</p>';
        }

        if ($items === []) {
            $out[] = '<p class="empty-box">当前项目尚无可追踪的已公开发布链接。</p>';

            return implode("\n", $out);
        }

        $out[] = '<table><thead><tr><th>文章标题与公开链接</th><th>平台类别</th><th>回链状态</th><th>正文引用 / 检索命中</th><th>命中引擎与首次命中耗时</th></tr></thead><tbody>';
        foreach (array_slice($items, 0, 20) as $item) {
            $engines = implode('、', (array) ($item['cited_engines'] ?? []));
            $speed = isset($item['days_to_first_citation']) && $item['days_to_first_citation'] !== null
                ? '发稿后 '.$item['days_to_first_citation'].' 天'
                : '—';
            $badgeClass = in_array($item['attribution_status'] ?? '', ['exact_answer_cited', 'exact_retrieval_cited'], true)
                ? 'badge-ok'
                : (($item['attribution_status'] ?? '') === 'domain_only_seen' ? 'badge-warn' : '');
            $out[] = '<tr>'
                .'<td><strong>'.$this->esc($item['article_title'] ?: '未命名文章').'</strong><div class="hint">'.$this->renderSafeLink($item['url'] ?? null).'</div></td>'
                .'<td>'.$this->esc(($item['platform_category_label'] ?? '').(($item['platform_label'] ?? '') !== '' ? ' · '.$item['platform_label'] : '')).'</td>'
                .'<td><span class="badge '.$badgeClass.'">'.$this->esc($item['attribution_status_label'] ?? '—').'</span></td>'
                .'<td>'.$this->esc((int) ($item['answer_citation_run_count'] ?? 0)).' / '.$this->esc((int) ($item['retrieval_run_count'] ?? 0)).'</td>'
                .'<td>'.$this->esc($engines !== '' ? $engines.' · '.$speed : '—').'</td>'
                .'</tr>';
        }
        $out[] = '</tbody></table>';

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $factGov
     */
    private function renderFactGovernanceSection(array $factGov): string
    {
        $audit = is_array($factGov['latest_audit'] ?? null) ? $factGov['latest_audit'] : null;

        $out = ['<h3>品牌事实口径防漂移治理（仅计公开治理汇总，不含私有文档标识）</h3>'];
        $out[] = '<div class="kpi-grid">';
        $out[] = $this->kpiCard('生效品牌事实卡', (string) ((int) ($factGov['active_ground_truth_count'] ?? 0)).' 条', '第三方证据 '.((int) ($factGov['third_party_evidence_count'] ?? 0)).' · 品牌自报 '.((int) ($factGov['self_reported_evidence_count'] ?? 0)));
        $out[] = $this->kpiCard('待审 / 待重验事实卡', (string) ((int) ($factGov['draft_count'] ?? 0) + (int) ($factGov['needs_revalidation_count'] ?? 0)).' 条', '草稿 '.((int) ($factGov['draft_count'] ?? 0)).' · 待重新核验 '.((int) ($factGov['needs_revalidation_count'] ?? 0)).' · 已过期 '.((int) ($factGov['expired_count'] ?? 0)));
        if ($audit !== null) {
            $out[] = $this->kpiCard('最近核查疑似冲突', (string) ((int) ($audit['suspected_conflict_count'] ?? 0)).' 项', '核查回答 '.((int) ($audit['checked_runs_count'] ?? 0)).' 条 · 一致 '.((int) ($audit['consistent_count'] ?? 0)).' 项');
            $out[] = $this->kpiCard('人工复核闭环', '已解决 '.((int) ($audit['resolved_count'] ?? 0)).' 项', '已确认幻觉 '.((int) ($audit['confirmed_hallucination_count'] ?? 0)).' · 待人工确认 '.((int) ($audit['pending_review_count'] ?? 0)));
        } else {
            $out[] = $this->kpiCard('最近幻觉核查', '尚未执行', '审批事实卡并完成监测后可零模型费一键核查');
        }
        $out[] = '</div>';

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $boards
     */
    private function renderDualCitationBoards(array $boards): string
    {
        $retrievalHosts = array_slice($boards['retrieval_hosts'] ?? [], 0, 12);
        $citationHosts = array_slice($boards['answer_citation_hosts'] ?? [], 0, 12);
        $topUrls = array_slice($boards['urls'] ?? [], 0, 15);

        $out = [];
        $out[] = '<div class="dual-grid">';

        // 左榜：检索参考
        $out[] = '<div class="subcard"><h3>检索参考高频域名榜（Retrieval Sources）</h3>';
        if ($retrievalHosts === []) {
            $out[] = '<p class="empty-box">缺数 / 无检索参考记录。</p>';
        } else {
            $out[] = '<div class="table-wrap"><table><thead><tr><th>域名 (Host)</th><th>归属</th><th>检索命中回答数</th><th>检索命中率</th></tr></thead><tbody>';
            foreach ($retrievalHosts as $h) {
                $out[] = '<tr><td><code>'.$this->esc($h['host'] ?? '').'</code></td>'
                    .'<td>'.$this->esc($h['owner_name'] ?? '第三方来源').'</td>'
                    .'<td>'.$this->esc($h['retrieval_run_count'] ?? 0).'</td>'
                    .'<td>'.$this->formatRateHtml($h['retrieval_rate'] ?? null, '无样本').'</td></tr>';
            }
            $out[] = '</tbody></table></div>';
        }
        $out[] = '</div>';

        // 右榜：正文引用
        $out[] = '<div class="subcard"><h3>正文引用高频域名榜（Answer Citations）</h3>';
        if ($citationHosts === []) {
            $emptyCitationText = $retrievalHosts !== []
                ? '本批次上游引擎仅返回检索参考列表、未输出正文内联引注锚点，因此不冒充正文引用；请优先以左侧「检索参考高频域名榜」为主观察依据。'
                : '暂无可验证的显式正文引用域名（上游仅返回检索列表或孤立角标时不冒充正文引用）。';
            $out[] = '<p class="empty-box">'.$this->esc($emptyCitationText).'</p>';
        } else {
            $out[] = '<div class="table-wrap"><table><thead><tr><th>域名 (Host)</th><th>归属</th><th>正文引用回答数</th><th>可核验正文引用率</th></tr></thead><tbody>';
            foreach ($citationHosts as $h) {
                $out[] = '<tr><td><code>'.$this->esc($h['host'] ?? '').'</code></td>'
                    .'<td>'.$this->esc($h['owner_name'] ?? '第三方来源').'</td>'
                    .'<td>'.$this->esc($h['answer_citation_run_count'] ?? 0).'</td>'
                    .'<td>'.$this->formatRateHtml($h['answer_citation_rate'] ?? null, '无样本').'</td></tr>';
            }
            $out[] = '</tbody></table></div>';
        }
        $out[] = '</div>';
        $out[] = '</div>';

        if ($topUrls !== []) {
            $out[] = '<div class="subcard"><h3>高频信源具体公开链接（可点击核查原文）</h3>';
            $out[] = '<div class="table-wrap"><table><thead><tr><th>来源页面链接</th><th>归属</th><th>检索参考回答数</th><th>正文引用回答数</th></tr></thead><tbody>';
            foreach ($topUrls as $u) {
                $title = ! empty($u['title']) ? (string) $u['title'] : null;
                $out[] = '<tr><td>'.$this->renderSafeLink($u['url'] ?? null, $title)
                    .($title !== null ? '<div class="subtext"><code>'.$this->esc(ClientPeriodicReportService::sanitizeHttpUrl($u['url'] ?? null) ?? '').'</code></div>' : '')
                    .'</td>'
                    .'<td>'.$this->esc($u['owner_name'] ?? '第三方来源').'</td>'
                    .'<td>'.$this->esc($u['retrieval_run_count'] ?? 0).'</td>'
                    .'<td>'.$this->esc($u['answer_citation_run_count'] ?? 0).'</td></tr>';
            }
            $out[] = '</tbody></table></div></div>';
        }

        return implode("\n", $out);
    }

    /**
     * @param  list<array<string, mixed>>  $excerpts
     */
    private function renderRepresentativeExcerpts(array $excerpts): string
    {
        if ($excerpts === []) {
            return '<p class="empty-box">本期暂无可展示的合格联网回答摘录（缺数 / 无样本）。</p>';
        }

        $out = ['<div class="excerpt-list">'];
        foreach ($excerpts as $ex) {
            $brandTag = ($ex['brand_type'] ?? '') === 'branded'
                ? '含品牌词'
                : (($ex['brand_type'] ?? '') === 'unbranded' ? '非品牌词' : '未分层');
            $hitTag = ($ex['brand_mentioned'] ?? null) === true
                ? '<span class="badge badge-ok">提及本品牌</span>'
                : (($ex['brand_mentioned'] ?? null) === false ? '<span class="badge badge-warn">未提及本品牌</span>' : '<span class="badge badge-muted">品牌未评估</span>');
            $comps = ! empty($ex['competitors_mentioned'])
                ? '提及竞品：'.implode('、', array_map('strval', $ex['competitors_mentioned']))
                : '提及竞品：无';

            $intentLabel = $this->formatIntentTierLabel($ex['intent_tier'] ?? null);
            $cleanExcerpt = MarkdownExcerptCleaner::clean((string) ($ex['answer_excerpt'] ?? ''));

            $out[] = '<article class="excerpt-item">';
            $out[] = '<div class="excerpt-head"><span class="badge badge-muted">Run #'.$this->esc($ex['run_id'] ?? '').' · '.$this->esc($brandTag).' · '.$this->esc($intentLabel).'</span>'.$hitTag.'<span class="muted">'.$this->esc($comps).'</span></div>';
            $out[] = '<h4>问题：'.$this->esc($ex['question'] ?? '').'</h4>';
            $out[] = '<blockquote>'.$this->esc($cleanExcerpt).'</blockquote>';

            $citLinks = [];
            foreach ($ex['verified_citation_urls'] ?? [] as $c) {
                $citLinks[] = $this->renderSafeLink($c['url'] ?? null, $c['title'] ?: ($c['host'] ?? null));
            }
            $retLinks = [];
            foreach ($ex['retrieval_source_urls'] ?? [] as $r) {
                $retLinks[] = $this->renderSafeLink($r['url'] ?? null, $r['title'] ?: ($r['host'] ?? null));
            }

            if ($citLinks !== []) {
                $out[] = '<div class="subtext"><strong>已对齐正文引用：</strong>'.implode(' · ', $citLinks).'</div>';
            }
            if ($retLinks !== []) {
                $out[] = '<div class="subtext"><strong>联网检索参考：</strong>'.implode(' · ', $retLinks).'</div>';
            }
            $out[] = '</article>';
        }
        $out[] = '</div>';

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $work
     */
    private function renderCompletedWorkSection(array $work): string
    {
        $skills = is_array($work['skill_executions'] ?? null) ? $work['skill_executions'] : [];
        $audits = is_array($work['site_audits'] ?? null) ? $work['site_audits'] : [];
        $articles = is_array($work['articles'] ?? null) ? $work['articles'] : [];
        $pubs = is_array($work['publications'] ?? null) ? $work['publications'] : [];

        $verifiedLinks = $pubs['verified_public_links'] ?? [];
        $draftPubs = $pubs['draft_or_unpublished_items'] ?? [];

        // 兼容历史已冻结快照：导出展示层同样过滤掉内部系统辅助调用，防止注水。
        $rawBySkill = is_array($skills['by_skill'] ?? null) ? $skills['by_skill'] : [];
        $deliveryBySkill = [];
        $legacyAuxCount = 0;
        foreach ($rawBySkill as $row) {
            if (! is_array($row)) {
                continue;
            }
            $rowSkillId = (string) ($row['skill_id'] ?? '');
            $rowCount = (int) ($row['count'] ?? 0);
            if (ClientPeriodicReportService::isInternalAuxiliarySkill($rowSkillId)) {
                $legacyAuxCount += $rowCount;

                continue;
            }
            $deliveryBySkill[] = $row;
        }
        $deliveryCompletedCount = max(0, (int) ($skills['completed_count'] ?? 0) - $legacyAuxCount);
        $internalAuxiliaryCount = (int) ($skills['internal_auxiliary_count'] ?? 0) + $legacyAuxCount;

        $out = [];
        $out[] = '<div class="kpi-grid">';
        $out[] = $this->kpiCard(
            '已完成 GEO 交付技能',
            (string) $deliveryCompletedCount,
            '仅计真实内容 / 诊断交付技能（不含内部辅助调用）',
        );
        $out[] = $this->kpiCard('官网技术体检快照', (string) ((int) ($audits['total_count'] ?? 0)), sprintf(
            '就绪 %d · 待优化 %d · 阻断 %d',
            (int) ($audits['verdict_counts']['ready'] ?? 0),
            (int) ($audits['verdict_counts']['attention'] ?? 0),
            (int) ($audits['verdict_counts']['blocked'] ?? 0),
        ));
        $out[] = $this->kpiCard(
            '文章新增 / 修订',
            ((int) ($articles['created_count'] ?? 0)).' / '.((int) ($articles['updated_count'] ?? 0)),
            '本地草稿或待审单列：'.((int) ($articles['draft_or_pending_count'] ?? 0)).' 篇',
        );
        $out[] = $this->kpiCard(
            '真实已公开链接',
            (string) ((int) ($pubs['verified_public_count'] ?? 0)),
            '草稿/未公开单列：'.((int) ($pubs['draft_or_unpublished_count'] ?? 0)).' 条（绝不混入已发布）',
        );
        $out[] = '</div>';

        // 真实已公开链接表
        $out[] = '<div class="subcard"><h3>6.1 真实已公开发布链接（已核验 http/https 公开地址）</h3>';
        if ($verifiedLinks === []) {
            $out[] = '<p class="empty-box">本周期内暂无登记真实公开链接的已发布记录。</p>';
        } else {
            $out[] = '<div class="table-wrap"><table><thead><tr><th>文章标题</th><th>发布渠道 / 平台</th><th>公开访问链接</th><th>完成时间</th></tr></thead><tbody>';
            foreach ($verifiedLinks as $link) {
                $out[] = '<tr><td>'.$this->esc($link['article_title'] ?? '').'</td>'
                    .'<td>'.$this->esc($link['channel_or_platform'] ?? '').'</td>'
                    .'<td>'.$this->renderSafeLink($link['public_url'] ?? null).'</td>'
                    .'<td>'.$this->esc($this->formatDisplayTimestamp($link['published_at'] ?? null)).'</td></tr>';
            }
            $out[] = '</tbody></table></div>';
        }
        $out[] = '</div>';

        // 草稿 / 未公开单列表
        $out[] = '<div class="subcard"><h3>6.2 草稿 / 未公开记录（单列展示，不计入「已发布」）</h3>';
        if ($draftPubs === [] && (int) ($articles['draft_or_pending_count'] ?? 0) === 0) {
            $out[] = '<p class="hint">本周期内无待发布草稿或仅接收未公开的分发记录。</p>';
        } else {
            if ((int) ($articles['draft_or_pending_count'] ?? 0) > 0) {
                $sb = $articles['status_breakdown'] ?? [];
                $out[] = '<p class="hint">内容库本地未公开状态：草稿 '.$this->esc($sb['draft'] ?? 0).' 篇 · 编辑中 '.$this->esc($sb['editing'] ?? 0).' 篇 · 待审核 '.$this->esc($sb['pending'] ?? 0).' 篇 · 已审待发 '.$this->esc($sb['approved'] ?? 0).' 篇。</p>';
            }
            if ($draftPubs !== []) {
                $out[] = '<div class="table-wrap"><table><thead><tr><th>文章标题</th><th>渠道 / 平台</th><th>当前状态</th><th>未计入已发布原因</th></tr></thead><tbody>';
                foreach ($draftPubs as $d) {
                    $out[] = '<tr><td>'.$this->esc($d['article_title'] ?? '').'</td>'
                        .'<td>'.$this->esc($d['channel_or_platform'] ?? '').'</td>'
                        .'<td><span class="badge badge-muted">'.$this->esc($this->formatPublicationStatusLabel($d['status'] ?? 'draft')).'</span></td>'
                        .'<td>'.$this->esc($d['reason_label'] ?? '草稿/未公开').'</td></tr>';
                }
                $out[] = '</tbody></table></div>';
            }
        }
        $out[] = '</div>';

        // 技能执行与官网体检摘要
        if ($deliveryBySkill !== [] || $internalAuxiliaryCount > 0 || ! empty($audits['items'])) {
            $out[] = '<div class="dual-grid">';
            $out[] = '<div class="subcard"><h3>6.3 已完成 GEO 交付技能分布</h3>';
            if ($deliveryBySkill === []) {
                $out[] = '<p class="hint">本期无已完成的内容 / 诊断交付技能记录。</p>';
            } else {
                $out[] = '<ul>';
                foreach ($deliveryBySkill as $row) {
                    $skillDisplay = ClientPeriodicReportService::normalizeSkillDisplayName((string) ($row['skill_id'] ?? ''), (string) ($row['skill_name'] ?? $row['skill_id'] ?? ''));
                    $out[] = '<li><strong>'.$this->esc($skillDisplay).'</strong>：完成 '.$this->esc($row['count'] ?? 0).' 次</li>';
                }
                $out[] = '</ul>';
            }
            if ($internalAuxiliaryCount > 0) {
                $out[] = '<p class="hint">注：另含 '.$this->esc($internalAuxiliaryCount).' 次内部系统辅助调用（联网监测、向量化、知识库检索等），已从交付技能统计中排除。</p>';
            }
            $out[] = '</div>';

            $out[] = '<div class="subcard"><h3>6.4 官网 GEO 技术体检快照</h3>';
            if (empty($audits['items'])) {
                $out[] = '<p class="hint">本期无官网技术体检记录。</p>';
            } else {
                $out[] = '<ul>';
                foreach (array_slice($audits['items'], 0, 10) as $a) {
                    $urlNode = $this->renderSafeLink($a['final_url'] ?: ($a['requested_url'] ?? null));
                    $httpText = isset($a['http_status']) && $a['http_status'] !== ''
                        ? 'HTTP '.$this->esc($a['http_status'])
                        : '连接超时未响应';
                    $out[] = '<li>快照 #'.$this->esc($a['id'] ?? '').' · '.$urlNode.' · 结论 <strong>'.$this->esc($this->formatSiteAuditVerdictLabel($a['verdict'] ?? null)).'</strong>（'.$httpText.' · 搜索爬虫 '.$this->esc($this->formatBotStatusLabel($a['search_bots_status'] ?? null)).'）</li>';
                }
                $out[] = '</ul>';
            }
            $out[] = '</div></div>';
        }

        return implode("\n", $out);
    }

    private function kpiCard(string $label, string $value, string $sub): string
    {
        return '<div class="kpi"><span class="kpi-label">'.$this->esc($label).'</span>'
            .'<strong class="kpi-val">'.$this->esc($value).'</strong>'
            .'<span class="kpi-sub">'.$this->esc($sub).'</span></div>';
    }

    private function renderSafeLink(?string $rawUrl, ?string $label = null, string $emptyText = '未配置'): string
    {
        if ($rawUrl === null || trim($rawUrl) === '') {
            return '<span class="muted">'.$this->esc($emptyText).'</span>';
        }

        $safe = ClientPeriodicReportService::sanitizeHttpUrl($rawUrl);
        if ($safe === null) {
            return '<span class="muted">[非 http(s) 链接已拦截]</span>';
        }

        $text = ($label !== null && trim($label) !== '') ? trim($label) : $safe;

        return '<a href="'.$this->esc($safe).'" target="_blank" rel="noopener noreferrer">'.$this->esc($text).'</a>';
    }

    private function formatRateText(mixed $rate, string $emptyText = '缺数 / 无样本'): string
    {
        if ($rate === null || $rate === '') {
            return $emptyText;
        }

        return number_format(((float) $rate) * 100, 1).'%';
    }

    private function formatRateHtml(mixed $rate, string $emptyText = '缺数 / 无样本'): string
    {
        if ($rate === null || $rate === '') {
            return '<span class="muted">'.$this->esc($emptyText).'</span>';
        }

        return '<strong>'.$this->esc(number_format(((float) $rate) * 100, 1).'%').'</strong>';
    }

    private function formatDeltaHtml(mixed $delta): string
    {
        if ($delta === null || $delta === '') {
            return '<span class="muted">无样本</span>';
        }

        $val = round(((float) $delta) * 100, 1);
        $prefix = $val > 0 ? '+' : '';
        $cls = $val > 0 ? 'delta-up' : ($val < 0 ? 'delta-down' : 'muted');

        return '<span class="'.$cls.'">'.$this->esc($prefix.number_format($val, 1).' pp').'</span>';
    }

    private function formatDisplayTimestamp(mixed $raw): string
    {
        $text = trim((string) ($raw ?? ''));
        if ($text === '') {
            return '—';
        }

        try {
            return CarbonImmutable::parse($text)
                ->setTimezone('Asia/Shanghai')
                ->format('Y-m-d H:i:s').' (UTC+8)';
        } catch (\Throwable) {
            return $text;
        }
    }

    private function formatIntentTierLabel(mixed $tier): string
    {
        return match (strtolower(trim((string) ($tier ?? '')))) {
            'research' => '研究认知',
            'comparison' => '方案对比',
            'purchase' => '购买决策',
            '' => '未分层',
            default => (string) $tier,
        };
    }

    private function formatPublicationStatusLabel(mixed $status): string
    {
        return match (strtolower(trim((string) ($status ?? '')))) {
            'draft' => '草稿',
            'ready' => '待发布',
            'in_progress' => '发布中',
            'accepted' => '远端已接收/待审',
            'queued' => '排队中',
            'publishing' => '推送中',
            'completed' => '已完成',
            'published' => '已发布',
            'failed' => '失败',
            'cancelled' => '已取消',
            'skipped' => '已跳过',
            '' => '草稿',
            default => (string) $status,
        };
    }

    private function formatSiteAuditVerdictLabel(mixed $verdict): string
    {
        return match (strtolower(trim((string) ($verdict ?? '')))) {
            'ready' => '就绪',
            'attention' => '待优化',
            'blocked' => '阻断',
            '' => '—',
            default => (string) $verdict,
        };
    }

    private function formatBotStatusLabel(mixed $status): string
    {
        return match (strtolower(trim((string) ($status ?? '')))) {
            'all_allowed' => '全部允许',
            'allowed' => '允许抓取',
            'all_blocked' => '全部阻断',
            'blocked' => '已阻断',
            'partially_blocked' => '部分阻断',
            'all_restricted' => '全部受限',
            'partially_restricted' => '部分受限',
            'partial' => '部分允许',
            'not_found' => '未配置',
            'unreachable' => '超时未核验',
            'unknown', '' => '未知',
            default => (string) $status,
        };
    }

    private function formatMultilineNote(?string $note, string $fallback = '未填写'): string
    {
        $trimmed = trim((string) ($note ?? ''));
        if ($trimmed === '') {
            return '<span class="muted">'.$this->esc($fallback).'</span>';
        }

        return nl2br($this->esc($trimmed), false);
    }

    private function esc(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private function inlineStyles(): string
    {
        return <<<'CSS'
:root {
  color-scheme: light;
}
* { box-sizing: border-box; }
body {
  margin: 0;
  background: #FFFFFF;
  color: #171A18;
  font: 14.5px/1.68 -apple-system, BlinkMacSystemFont, "PingFang SC", "Hiragino Sans GB", "Noto Sans SC", "Microsoft YaHei", sans-serif;
  letter-spacing: 0.02em;
  font-variant-numeric: lining-nums tabular-nums;
  hanging-punctuation: allow-end;
  -webkit-font-smoothing: antialiased;
}
.page { max-width: 960px; margin: 0 auto; padding: 48px 36px 72px; }
.hero {
  padding: 0 0 24px;
  border-bottom: 1.5px solid #171A18;
  margin-bottom: 24px;
}
.card {
  padding: 32px 0 0;
  margin-top: 32px;
  border-top: 1px solid #DFE1DF;
}
.notice-box + .card { margin-top: 28px; padding-top: 0; border-top: 0; }
.eyebrow { font-size: 12px; font-weight: 500; color: #2D5F4C; letter-spacing: 0.03em; margin-bottom: 8px; }
h1 { margin: 0 0 18px; font-size: 26px; font-weight: 600; line-height: 1.3; letter-spacing: 0.01em; color: #171A18; }
h2 { margin: 0 0 10px; font-size: 18px; font-weight: 600; line-height: 1.4; letter-spacing: 0.01em; color: #171A18; }
h3 { margin: 0 0 8px; font-size: 15px; font-weight: 600; line-height: 1.45; color: #171A18; }
h4 { margin: 12px 0 6px; font-size: 14px; font-weight: 600; line-height: 1.45; color: #171A18; }
p { margin: 0 0 10px; }
strong { font-weight: 600; color: #171A18; }
em { font-style: normal; font-weight: 600; color: #214738; }
a { color: #2D5F4C; text-decoration: none; border-bottom: 1px solid #BDD4CA; word-break: break-all; }
a:hover { color: #214738; border-bottom-color: #214738; }
code {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 12.5px;
  letter-spacing: 0;
  background: #EFEFED;
  padding: 1px 5px;
  border-radius: 4px;
}
.meta-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
  gap: 12px 24px;
  padding-top: 14px;
  border-top: 1px solid #EAECEB;
}
.meta-k { display: block; font-size: 12px; color: #5E6560; margin-bottom: 2px; }
.notice-box {
  background: #F8F8F7;
  border-radius: 6px;
  padding: 16px 20px;
  margin-bottom: 8px;
}
.notice-box h2 { font-size: 14px; color: #214738; margin: 0 0 8px; }
.notice-box ul { margin: 0; padding-left: 18px; display: grid; gap: 5px; font-size: 13px; line-height: 1.6; color: #484E4A; }
.notice-inline {
  background: #F8F8F7;
  border-radius: 6px;
  padding: 10px 14px;
  margin: 12px 0;
  font-size: 13px;
  color: #484E4A;
}
.warn-box {
  background: #FBF4E4;
  border-radius: 6px;
  padding: 12px 16px;
  margin: 12px 0;
  color: #8C5811;
  font-size: 13px;
}
.empty-box {
  background: #F8F8F7;
  border-radius: 6px;
  padding: 12px 14px;
  margin: 10px 0;
  color: #484E4A;
  font-size: 13px;
}
.section-head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 8px; margin-bottom: 12px; }
.section-head h2, .section-head h3 { margin: 0; }
.kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; margin: 14px 0 16px; }
.kpi { background: #F8F8F7; border-radius: 6px; padding: 14px 16px; display: grid; gap: 4px; }
.kpi-label { font-size: 12px; color: #5E6560; }
.kpi-val { font-size: 22px; font-weight: 600; line-height: 1.25; letter-spacing: 0; color: #171A18; font-variant-numeric: tabular-nums; }
.kpi-sub { font-size: 12px; color: #484E4A; line-height: 1.45; }
.subcard { margin-top: 24px; padding: 0; }
.dual-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 28px; margin-top: 14px; }
.dual-grid > .subcard { margin-top: 0; }
.table-wrap { overflow-x: auto; margin: 10px 0 14px; }
table { width: 100%; border-collapse: collapse; font-size: 13px; letter-spacing: 0; font-variant-numeric: tabular-nums; }
thead { display: table-header-group; }
th, td { text-align: left; padding: 9px 10px; border-bottom: 1px solid #EAECEB; vertical-align: top; }
th { font-size: 12px; color: #5E6560; background: transparent; border-bottom: 1px solid #B8BDB9; font-weight: 600; }
th:first-child, td:first-child { padding-left: 0; }
th:last-child, td:last-child { padding-right: 0; }
.badge { display: inline-block; font-size: 12px; font-weight: 500; line-height: 1.4; padding: 2px 8px; border-radius: 4px; }
.badge-ok { background: #E7F0EC; color: #214738; }
.badge-warn { background: #FBF4E4; color: #8C5811; }
.badge-muted { background: #EFEFED; color: #484E4A; }
.muted, .hint, .subtext { color: #5E6560; font-size: 12px; line-height: 1.6; }
.delta-up { color: #214738; font-weight: 600; }
.delta-down { color: #B42318; font-weight: 600; }
.excerpt-list { display: grid; gap: 0; }
.excerpt-item { padding: 16px 0; border-bottom: 1px solid #EAECEB; }
.excerpt-item:last-child { border-bottom: 0; padding-bottom: 0; }
.excerpt-head { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 6px; }
blockquote {
  position: relative;
  margin: 10px 0;
  padding: 2px 0 2px 14px;
  background: transparent;
  color: #484E4A;
  font-size: 13.5px;
  line-height: 1.68;
}
blockquote::before {
  content: "";
  position: absolute;
  left: 0;
  top: 0.35em;
  bottom: 0.35em;
  width: 3px;
  border-radius: 999px;
  background: #B8BDB9;
}
.notes-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px; margin-top: 12px; }
.note-block { border-radius: 6px; padding: 14px 16px; background: #F8F8F7; font-size: 13.5px; line-height: 1.65; }
.foot { text-align: center; font-size: 12px; color: #5E6560; margin-top: 40px; padding-top: 16px; border-top: 1px solid #EAECEB; }
@media (max-width: 640px) {
  .page { padding: 24px 18px 48px; }
  h1 { font-size: 22px; }
  .dual-grid { grid-template-columns: 1fr; gap: 20px; }
}
@media print {
  @page { size: A4; margin: 18mm 18mm 20mm 18mm; background: #FFFFFF; }
  body { background: #FFFFFF; font-size: 10pt; line-height: 1.52; }
  .page { max-width: none; padding: 0; }
  .card { margin-top: 20px; padding-top: 20px; }
  h1, h2, h3, .section-head { break-after: avoid; page-break-after: avoid; }
  .hero, .notice-box, .kpi-grid, .excerpt-item, .note-block, tr { break-inside: avoid; page-break-inside: avoid; }
}
CSS;
    }
}
