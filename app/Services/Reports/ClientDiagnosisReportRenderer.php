<?php

namespace App\Services\Reports;

use App\Models\AiVisibilityRun;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\ProjectFactAuditRun;
use App\Models\ProjectSiteAudit;
use App\Models\SkillExecution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * 对外客户版「AI 搜索现状诊断报告」单文件自包含 HTML 渲染器。
 *
 * 设计原则：
 *  - 面向业务决策者与代理商谈单汇报，全程使用通俗中文；
 *  - 彻底隐藏内部工程字段（token 消耗、耗时秒数、模型档位/供应商 slug、规则/配置哈希、执行编号）；
 *  - 仅呈现真实已采集的 AI 回答与项目数据，缺失项诚实标注「尚未开展」，绝不虚构；
 *  - 复用 ClientPeriodicReportExporter 的严格 CSP 与 XSS 转义、安全 http(s) URL 校验。
 */
final class ClientDiagnosisReportRenderer
{
    public function toHtml(Project $project, SkillExecution $execution, array $report): string
    {
        $brandName = trim((string) ($project->brand_name ?: $project->name ?: '本品牌'));
        $projectName = trim((string) ($project->name ?: $brandName));
        $settings = is_array($project->settings) ? $project->settings : [];
        $targetMarket = trim((string) ($settings['target_market'] ?? ''));
        $dateLabel = $this->formatDateLabel($execution->completed_at ?? $execution->created_at);

        $summary = $this->plainClientText((string) ($report['summary'] ?? ''));
        $score = isset($report['overall_score']) && is_numeric($report['overall_score'])
            ? max(0, min(100, (int) round((float) $report['overall_score'])))
            : null;
        $findings = $this->plainClientList($report['key_findings'] ?? []);
        $recommendations = $this->plainClientList($report['recommendations'] ?? []);
        $nextActions = $this->plainClientList($report['next_actions'] ?? []);

        $allVisibilityRuns = $this->loadCompletedVisibilityRuns($project);
        $totalVisibilityCount = $allVisibilityRuns->count();
        $brandTerms = $this->brandTerms($project);
        $allUnbrandedRuns = $allVisibilityRuns->filter(fn (AiVisibilityRun $r): bool => ! $r->is_branded)->values();
        $allBrandedRuns = $allVisibilityRuns->filter(fn (AiVisibilityRun $r): bool => (bool) $r->is_branded)->values();

        // 展示卡片与全量 KPI 解耦：KPI 统计全部已完成实测回答，卡片均衡展示最多 16 条（优先覆盖不同问题）。
        $displayRuns = $this->selectBalancedDisplayRuns($allUnbrandedRuns, $allBrandedRuns, 16);
        $unbrandedRuns = $displayRuns->filter(fn (AiVisibilityRun $r): bool => ! $r->is_branded)->values();
        $brandedRuns = $displayRuns->filter(fn (AiVisibilityRun $r): bool => (bool) $r->is_branded)->values();

        $siteAudit = $this->loadLatestSiteAudit($project);
        $factSummary = $this->loadFactCardSummary($project);

        [$scoreBand, $scoreDesc, $scoreBadgeClass] = $this->scoreBandMeta($score);

        $unbrandedCard = $this->buildUnbrandedStatusCard($allUnbrandedRuns, $brandTerms);
        $brandedCard = $this->buildBrandedStatusCard($allBrandedRuns, $brandTerms, $factSummary);
        $foundationCard = $this->buildFoundationStatusCard($project, $siteAudit, $factSummary);

        $title = "{$brandName} · AI 搜索现状诊断报告";

        $html = [];
        $html[] = '<!DOCTYPE html>';
        $html[] = '<html lang="zh-CN">';
        $html[] = '<head>';
        $html[] = '<meta charset="utf-8">';
        $html[] = '<meta name="viewport" content="width=device-width, initial-scale=1">';
        $html[] = '<meta name="robots" content="noindex, nofollow">';
        $html[] = '<meta http-equiv="Content-Security-Policy" content="'.$this->esc(ClientPeriodicReportExporter::HTML_META_CSP).'">';
        $html[] = '<title>'.$this->esc($title).'</title>';
        $html[] = '<style>'.$this->inlineStyles().'</style>';
        $html[] = '</head>';
        $html[] = '<body>';
        $html[] = '<main class="page">';

        // 页头
        $html[] = '<header class="hero">';
        $html[] = '<div class="eyebrow">AI 搜索现状诊断 · 对外汇报版</div>';
        $html[] = '<h1>'.$this->esc($title).'</h1>';
        $html[] = '<div class="meta-grid">';
        $html[] = '<div><span class="meta-k">诊断企业 / 品牌</span><strong>'.$this->esc($projectName.($brandName !== $projectName ? ' / '.$brandName : '')).'</strong></div>';
        $html[] = '<div><span class="meta-k">诊断日期</span><strong>'.$this->esc($dateLabel).'</strong></div>';
        if ($targetMarket !== '') {
            $html[] = '<div><span class="meta-k">目标市场与业务方向</span><strong>'.$this->esc($targetMarket).'</strong></div>';
        }
        $html[] = '<div><span class="meta-k">官方网站</span><strong>'.$this->renderSafeLink($project->brand_url, '暂未登记独立官网').'</strong></div>';
        $html[] = '</div>';
        $html[] = '</header>';

        // 第一屏：一页体检结论
        $html[] = '<section class="card card--first">';
        $html[] = '<div class="section-head"><h2>一、一页体检结论</h2><span class="badge '.$scoreBadgeClass.'">'.$this->esc($scoreBand).'</span></div>';
        $html[] = '<div class="score-hero">';
        $html[] = '<div class="score-num">'.($score !== null ? $this->esc((string) $score) : '—').'<span class="score-unit">'.($score !== null ? ' / 100' : '').'</span></div>';
        $html[] = '<div class="score-copy">';
        $html[] = '<div class="score-label">AI 搜索可见度综合评估：'.$this->esc($scoreBand).'</div>';
        $html[] = '<p>'.$this->esc($scoreDesc).'</p>';
        $html[] = '</div>';
        $html[] = '</div>';

        $html[] = '<div class="kpi-grid">';
        $html[] = $this->statusCard($unbrandedCard['title'], $unbrandedCard['value'], $unbrandedCard['sub'], $unbrandedCard['badge'], $unbrandedCard['tone']);
        $html[] = $this->statusCard($brandedCard['title'], $brandedCard['value'], $brandedCard['sub'], $brandedCard['badge'], $brandedCard['tone']);
        $html[] = $this->statusCard($foundationCard['title'], $foundationCard['value'], $foundationCard['sub'], $foundationCard['badge'], $foundationCard['tone']);
        $html[] = '</div>';

        $html[] = '<div class="summary-box"><h3>诊断总评</h3><p>'.$this->esc($summary !== '' ? $summary : '暂无综合结论。').'</p></div>';
        $html[] = '</section>';

        // 第二屏：AI 真实回答现场还原
        $html[] = '<section class="card">';
        $html[] = '<h2>二、AI 真实回答现场还原</h2>';
        if ($allVisibilityRuns->isEmpty()) {
            $html[] = '<p class="empty-box">本项目尚未开展 AI 真实提问摸底。建议先用 5–10 个客户最常问的问题跑一轮摸底采样，补齐真实回答与引用来源证据。</p>';
        } else {
            $shownCount = $displayRuns->count();
            $hintText = $shownCount < $totalVisibilityCount
                ? "展示最近 {$shownCount} 条代表性实测回答（本项目累计完成 {$totalVisibilityCount} 条实测），帮助决策者直观看到“客户今天这样问 AI 时，AI 实际怎么说”。"
                : '以下内容直接来自本项目已完成的 AI 联网回答实测记录，帮助决策者直观看到“客户今天这样问 AI 时，AI 实际怎么说”。';
            $html[] = '<p class="hint">'.$this->esc($hintText).'</p>';
            if ($unbrandedRuns->isNotEmpty()) {
                $html[] = '<h3 class="sub-heading">2.1 潜在客户按需求找服务商时</h3>';
                $html[] = $this->renderVisibilityCards($unbrandedRuns, $brandTerms);
            }
            if ($brandedRuns->isNotEmpty()) {
                $html[] = '<h3 class="sub-heading">2.2 客户直接搜公司名时</h3>';
                $html[] = $this->renderVisibilityCards($brandedRuns, $brandTerms);
            }
        }
        $html[] = '</section>';

        // 第三屏：核心问题诊断、优化建议与落地行动
        $html[] = '<section class="card">';
        $html[] = '<h2>三、核心问题、优化建议与下一步行动</h2>';
        $html[] = '<div class="diagnosis-grid">';
        $html[] = $this->renderBulletPanel('为什么现在效果不理想（关键发现）', $findings, '暂无发现。');
        $html[] = $this->renderBulletPanel('我们建议优先做什么（优化建议）', $recommendations, '暂无建议。');
        $html[] = '</div>';
        $html[] = '<div class="action-panel">';
        $html[] = '<h3>接下来 30–90 天落地清单</h3>';
        if ($nextActions === []) {
            $html[] = '<p class="muted">暂无具体行动项。</p>';
        } else {
            $html[] = '<ol class="action-list">';
            foreach ($nextActions as $item) {
                $html[] = '<li>'.$this->esc($item).'</li>';
            }
            $html[] = '</ol>';
        }
        $html[] = '</div>';
        $html[] = '</section>';

        // 末页附录：说明与边界
        $html[] = '<section class="appendix">';
        $html[] = '<h2>附录 · 说明与口径边界</h2>';
        $html[] = '<ul>';
        $html[] = '<li>本报告仅依据企业提供的公开资料与已采集的 AI 联网回答生成；未核实的案例、数据、报价与官网不会写入报告。</li>';
        $html[] = '<li>不同时间、地区及 AI 模型版本下的回答会有波动；建议双方确认固定提问清单后，按月或按季度用同一组问题对比复测。</li>';
        $html[] = '<li>AI 搜索优化属于长期内容与信源建设工作，受第三方平台收录及模型策略影响，本报告不作“保证排名第一”等承诺。</li>';
        $html[] = '</ul>';
        $html[] = '</section>';

        $html[] = '<footer class="foot">'.$this->esc($brandName).' · AI 搜索现状诊断报告（对外汇报版） · '.$this->esc($dateLabel).'</footer>';
        $html[] = '</main>';
        $html[] = '</body>';
        $html[] = '</html>';

        return implode("\n", $html);
    }

    /**
     * 将遗留提示词中的内部工程/MVP 用语转为客户易读中文。
     */
    private function plainClientText(string $text): string
    {
        $clean = trim($text);
        if ($clean === '') {
            return '';
        }

        $replacements = [
            'GEO SaaS MVP' => '本项目 GEO 优化',
            'MVP 监测机制' => '常态化监测机制',
            'GEO Analysis Report' => 'AI 搜索现状诊断报告',
            'GEO MVP Analysis' => '综合诊断',
        ];

        $clean = str_ireplace(array_keys($replacements), array_values($replacements), $clean);
        $clean = preg_replace('/\bUnbranded\b/i', '行业需求词', $clean) ?? $clean;
        $clean = preg_replace('/\bBranded\b/i', '品牌指名词', $clean) ?? $clean;
        $clean = preg_replace('/\bSOV\b/', '推荐露出占比', $clean) ?? $clean;
        $clean = preg_replace('/\bJSON-LD\b/i', '结构化名片信息', $clean) ?? $clean;
        $clean = preg_replace('/\bRAG\b/', 'AI 检索引用', $clean) ?? $clean;

        return trim($clean);
    }

    /**
     * @return list<string>
     */
    private function plainClientList(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }

        $result = [];
        foreach ($items as $item) {
            if (! is_string($item)) {
                continue;
            }
            $clean = $this->plainClientText($item);
            if ($clean !== '') {
                $result[] = $clean;
            }
        }

        return $result;
    }

    /**
     * @return Collection<int, AiVisibilityRun>
     */
    private function loadCompletedVisibilityRuns(Project $project): Collection
    {
        if (! Schema::hasTable('ai_visibility_runs')) {
            return collect();
        }

        $query = AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('status', AiVisibilityRun::STATUS_COMPLETED)
            ->whereNull('archived_at')
            ->whereNotNull('answer_text')
            ->where('answer_text', '!=', '')
            ->orderByDesc('completed_at')
            ->orderByDesc('id');

        if (Schema::hasTable('ai_visibility_sources')) {
            $query->with(['sources' => fn ($q) => $q->orderBy('rank')->limit(8)]);
        }

        return $query->get();
    }

    /**
     * 均衡选取代表性展示回答：优先覆盖所有不同非品牌问题，再补齐同题多引擎与品牌问题。
     *
     * @param  Collection<int, AiVisibilityRun>  $unbrandedRuns
     * @param  Collection<int, AiVisibilityRun>  $brandedRuns
     * @return Collection<int, AiVisibilityRun>
     */
    private function selectBalancedDisplayRuns(Collection $unbrandedRuns, Collection $brandedRuns, int $limit): Collection
    {
        $selected = [];
        $pickedIds = [];
        $seenUnbrandedQ = [];
        $seenBrandedQ = [];

        $pick = function (AiVisibilityRun $run) use (&$selected, &$pickedIds, $limit): bool {
            if (count($selected) >= $limit) {
                return false;
            }
            if (! isset($pickedIds[$run->id])) {
                $pickedIds[$run->id] = true;
                $selected[] = $run;
            }

            return true;
        };

        foreach ($unbrandedRuns as $run) {
            $qKey = mb_strtolower(trim((string) $run->question), 'UTF-8');
            if (! isset($seenUnbrandedQ[$qKey])) {
                $seenUnbrandedQ[$qKey] = true;
                if (! $pick($run)) {
                    return collect($selected);
                }
            }
        }
        foreach ($brandedRuns as $run) {
            $qKey = mb_strtolower(trim((string) $run->question), 'UTF-8');
            if (! isset($seenBrandedQ[$qKey])) {
                $seenBrandedQ[$qKey] = true;
                if (! $pick($run)) {
                    return collect($selected);
                }
            }
        }
        foreach ($unbrandedRuns as $run) {
            if (! $pick($run)) {
                return collect($selected);
            }
        }
        foreach ($brandedRuns as $run) {
            if (! $pick($run)) {
                return collect($selected);
            }
        }

        return collect($selected);
    }

    private function loadLatestSiteAudit(Project $project): ?ProjectSiteAudit
    {
        if (! Schema::hasTable('project_site_audits')) {
            return null;
        }

        return ProjectSiteAudit::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('audited_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return array{active_cards: int, suspected_errors: int, uncovered: int, checked_runs: int}
     */
    private function loadFactCardSummary(Project $project): array
    {
        $activeCards = 0;
        if (Schema::hasTable('project_brand_fact_cards')) {
            $activeCards = ProjectBrandFactCard::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->where('review_status', ProjectBrandFactCard::REVIEW_APPROVED)
                ->get()
                ->filter(fn (ProjectBrandFactCard $card): bool => $card->isActiveGroundTruth())
                ->count();
        }

        $suspected = 0;
        $uncovered = 0;
        $checked = 0;
        if (Schema::hasTable('project_fact_audit_runs')) {
            $latestAudit = ProjectFactAuditRun::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->orderByDesc('audited_at')
                ->orderByDesc('id')
                ->first();
            if ($latestAudit) {
                $suspected = (int) $latestAudit->suspected_conflict_count;
                $uncovered = (int) $latestAudit->not_mentioned_count;
                $checked = (int) $latestAudit->checked_runs_count;
            }
        }

        return [
            'active_cards' => $activeCards,
            'suspected_errors' => $suspected,
            'uncovered' => $uncovered,
            'checked_runs' => $checked,
        ];
    }

    /**
     * @return list<string>
     */
    private function brandTerms(Project $project): array
    {
        $terms = array_filter([
            trim((string) ($project->brand_name ?? '')),
            trim((string) ($project->name ?? '')),
        ], fn (string $v): bool => $v !== '');

        return array_values(array_unique($terms));
    }

    /**
     * @param  list<string>  $brandTerms
     */
    private function answerMentionsBrand(string $answerText, array $brandTerms): bool
    {
        foreach ($brandTerms as $term) {
            if ($term !== '' && mb_stripos($answerText, $term) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function scoreBandMeta(?int $score): array
    {
        if ($score === null) {
            return ['待评估', '尚未形成完整评分，请结合下方真实提问样本与发现项综合判断。', 'badge-muted'];
        }
        if ($score < 60) {
            return ['基础较弱', '潜在客户在 AI 中按需求找服务商时基本看不到我们，建议优先补齐权威资料与核心问答。', 'badge-warn'];
        }
        if ($score < 80) {
            return ['起步阶段', '已具备部分可被 AI 识别的基础信息，但信源覆盖和可核验案例仍需继续补强。', 'badge-muted'];
        }

        return ['基础良好', '品牌公开资料和可信度较扎实，可重点巩固推荐露出占比与持续复测。', 'badge-ok'];
    }

    /**
     * @param  Collection<int, AiVisibilityRun>  $unbrandedRuns
     * @param  list<string>  $brandTerms
     * @return array{title: string, value: string, sub: string, badge: string, tone: string}
     */
    private function buildUnbrandedStatusCard(Collection $unbrandedRuns, array $brandTerms): array
    {
        if ($unbrandedRuns->isEmpty()) {
            return [
                'title' => '按需求搜行业词',
                'value' => '未摸底',
                'sub' => '尚未采样“哪家靠谱”类自然提问',
                'badge' => '待采样',
                'tone' => 'badge-muted',
            ];
        }

        $total = $unbrandedRuns->count();
        $hits = $unbrandedRuns->filter(fn (AiVisibilityRun $r): bool => $this->answerMentionsBrand((string) $r->answer_text, $brandTerms))->count();

        return [
            'title' => '按需求搜行业词',
            'value' => "{$hits} / {$total} 题提及",
            'sub' => $hits === 0 ? '客户找服务商时，AI 暂未推荐我们' : 'AI 已在部分行业需求回答中提及我们',
            'badge' => $hits === 0 ? '需重点突破' : ($hits === $total ? '表现良好' : '有提升空间'),
            'tone' => $hits === 0 ? 'badge-warn' : ($hits === $total ? 'badge-ok' : 'badge-muted'),
        ];
    }

    /**
     * @param  Collection<int, AiVisibilityRun>  $brandedRuns
     * @param  list<string>  $brandTerms
     * @param  array{active_cards: int, suspected_errors: int, uncovered: int, checked_runs: int}  $factSummary
     * @return array{title: string, value: string, sub: string, badge: string, tone: string}
     */
    private function buildBrandedStatusCard(Collection $brandedRuns, array $brandTerms, array $factSummary): array
    {
        if ($brandedRuns->isEmpty()) {
            return [
                'title' => '直接搜公司名',
                'value' => '未摸底',
                'sub' => '尚未核查 AI 对品牌主营业务的描述',
                'badge' => '待采样',
                'tone' => 'badge-muted',
            ];
        }

        $errors = $factSummary['suspected_errors'];
        $sub = $errors > 0
            ? "发现 {$errors} 项可能说错的表述，需尽快纠偏"
            : ($factSummary['checked_runs'] > 0
                ? '暂未检出明显误述，仍需补齐主营业务细节'
                : '已完成实测采样，建议对照品牌标准口径核对');

        return [
            'title' => '直接搜公司名',
            'value' => $brandedRuns->count().' 题已实测',
            'sub' => $sub,
            'badge' => $errors > 0 ? '口径有偏差' : '待持续完善',
            'tone' => $errors > 0 ? 'badge-warn' : 'badge-ok',
        ];
    }

    /**
     * @param  array{active_cards: int, suspected_errors: int, uncovered: int, checked_runs: int}  $factSummary
     * @return array{title: string, value: string, sub: string, badge: string, tone: string}
     */
    private function buildFoundationStatusCard(Project $project, ?ProjectSiteAudit $siteAudit, array $factSummary): array
    {
        $hasWebsite = is_string($project->brand_url) && trim($project->brand_url) !== '';
        $cardsCount = $factSummary['active_cards'];

        if (! $hasWebsite) {
            return [
                'title' => '官网与公开资料',
                'value' => '暂缺独立官网',
                'sub' => "已建品牌标准口径 {$cardsCount} 条；建议重点布局权威平台资料",
                'badge' => '待补资料',
                'tone' => 'badge-warn',
            ];
        }

        $verdictLabel = match ($siteAudit?->verdict) {
            ProjectSiteAudit::VERDICT_READY => '基础就绪',
            ProjectSiteAudit::VERDICT_ATTENTION => '存在待优化项',
            ProjectSiteAudit::VERDICT_BLOCKED => '抓取受阻',
            default => '待体检',
        };

        return [
            'title' => '官网与公开资料',
            'value' => $verdictLabel,
            'sub' => "已建品牌标准口径 {$cardsCount} 条",
            'badge' => $verdictLabel,
            'tone' => $siteAudit?->verdict === ProjectSiteAudit::VERDICT_READY ? 'badge-ok' : 'badge-warn',
        ];
    }

    /**
     * @param  Collection<int, AiVisibilityRun>  $runs
     * @param  list<string>  $brandTerms
     */
    private function renderVisibilityCards(Collection $runs, array $brandTerms): string
    {
        $out = [];
        $out[] = '<div class="qa-list">';
        foreach ($runs as $run) {
            $engine = $this->friendlyEngineName((string) ($run->engine_label ?: $run->provider ?: 'AI 搜索'));
            $mentioned = $this->answerMentionsBrand((string) $run->answer_text, $brandTerms);
            $excerpt = $this->plainExcerpt((string) $run->answer_text, 280);

            $out[] = '<article class="qa-card">';
            $out[] = '<div class="qa-head">';
            $out[] = '<span class="badge badge-muted">'.$this->esc($engine).'</span>';
            $out[] = '<span class="badge '.($mentioned ? 'badge-ok' : 'badge-warn').'">'.($mentioned ? '已提到我们' : '未提到我们').'</span>';
            $out[] = '</div>';
            $out[] = '<div class="qa-q">提问：'.$this->esc((string) $run->question).'</div>';
            $out[] = '<blockquote class="qa-a">'.$this->esc($excerpt).'</blockquote>';

            $sources = $run->relationLoaded('sources') ? $run->sources : collect();
            if ($sources->isNotEmpty()) {
                $links = [];
                $seenSourceLabels = [];
                foreach ($sources as $src) {
                    $label = trim((string) ($src->site_name ?: $src->domain ?: $src->title ?: '参考页面'));
                    $dedupKey = mb_strtolower($label, 'UTF-8');
                    if (isset($seenSourceLabels[$dedupKey])) {
                        continue;
                    }
                    $seenSourceLabels[$dedupKey] = true;
                    $safeUrl = ClientPeriodicReportService::sanitizeHttpUrl($src->url ?? null);
                    if ($safeUrl !== null) {
                        $links[] = '<a href="'.$this->esc($safeUrl).'" target="_blank" rel="noopener noreferrer">'.$this->esc($label).'</a>';
                    } else {
                        $links[] = '<span>'.$this->esc($label).'</span>';
                    }
                    if (count($links) >= 4) {
                        break;
                    }
                }
                if ($links !== []) {
                    $out[] = '<div class="qa-sources">AI 查资料参考了：'.implode(' · ', $links).'</div>';
                }
            }
            $out[] = '</article>';
        }
        $out[] = '</div>';

        return implode("\n", $out);
    }

    /**
     * @param  list<string>  $items
     */
    private function renderBulletPanel(string $heading, array $items, string $emptyText): string
    {
        $out = [];
        $out[] = '<div class="panel-box">';
        $out[] = '<h3>'.$this->esc($heading).'</h3>';
        if ($items === []) {
            $out[] = '<p class="muted">'.$this->esc($emptyText).'</p>';
        } else {
            $out[] = '<ul>';
            foreach ($items as $item) {
                $out[] = '<li>'.$this->esc($item).'</li>';
            }
            $out[] = '</ul>';
        }
        $out[] = '</div>';

        return implode("\n", $out);
    }

    private function statusCard(string $title, string $value, string $sub, string $badge, string $tone): string
    {
        return '<div class="kpi">'
            .'<div class="kpi-top"><span class="kpi-label">'.$this->esc($title).'</span><span class="badge '.$tone.'">'.$this->esc($badge).'</span></div>'
            .'<strong class="kpi-val">'.$this->esc($value).'</strong>'
            .'<span class="kpi-sub">'.$this->esc($sub).'</span>'
            .'</div>';
    }

    private function friendlyEngineName(string $raw): string
    {
        $lower = strtolower($raw);
        if (str_contains($lower, 'volces') || str_contains($raw, '豆包') || str_contains($raw, '火山')) {
            return '豆包联网回答';
        }
        if (str_contains($lower, 'dashscope') || str_contains($raw, '百炼') || str_contains($raw, '通义')) {
            return '通义联网回答';
        }
        if (str_contains($lower, 'hunyuan') || str_contains($raw, '混元') || str_contains($raw, '元宝')) {
            return '腾讯混元联网回答';
        }
        if (str_contains($lower, 'qianfan') || str_contains($lower, 'ernie') || str_contains($raw, '千帆') || str_contains($raw, '文心')) {
            return '百度千帆联网回答';
        }
        if (str_contains($lower, 'bigmodel') || str_contains($lower, 'zhipu') || str_contains($lower, 'glm') || str_contains($raw, '智谱')) {
            return '智谱清言联网回答';
        }
        if (str_contains($lower, 'moonshot') || str_contains($lower, 'kimi') || str_contains($raw, '月之暗面')) {
            return 'Kimi 联网回答';
        }
        if (str_contains($lower, 'openai')) {
            return 'OpenAI 联网回答';
        }

        return $raw;
    }

    private function plainExcerpt(string $markdown, int $maxChars): string
    {
        $plain = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^\)]+)\)/u', '$1', $markdown) ?? $markdown;
        $plain = preg_replace('/[#*`>_~]+/u', ' ', $plain) ?? $plain;
        $plain = preg_replace('/\s+/u', ' ', $plain) ?? $plain;
        $plain = trim($plain);
        if (mb_strlen($plain) > $maxChars) {
            return mb_substr($plain, 0, $maxChars).'…';
        }

        return $plain;
    }

    private function formatDateLabel(mixed $value): string
    {
        if ($value === null) {
            return CarbonImmutable::now('Asia/Shanghai')->format('Y 年 n 月 j 日');
        }
        try {
            return CarbonImmutable::parse($value)->setTimezone('Asia/Shanghai')->format('Y 年 n 月 j 日');
        } catch (\Throwable) {
            return (string) $value;
        }
    }

    private function renderSafeLink(?string $rawUrl, string $emptyLabel): string
    {
        if ($rawUrl === null || trim($rawUrl) === '') {
            return '<span class="muted">'.$this->esc($emptyLabel).'</span>';
        }
        $safe = ClientPeriodicReportService::sanitizeHttpUrl($rawUrl);
        if ($safe === null) {
            return '<span class="muted">'.$this->esc($emptyLabel).'</span>';
        }

        return '<a href="'.$this->esc($safe).'" target="_blank" rel="noopener noreferrer">'.$this->esc($safe).'</a>';
    }

    private function esc(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function inlineStyles(): string
    {
        return <<<'CSS'
:root { color-scheme: light; }
* { box-sizing: border-box; }
body {
  margin: 0;
  background: #FFFFFF;
  color: #171A18;
  font: 14.5px/1.7 -apple-system, BlinkMacSystemFont, "PingFang SC", "Hiragino Sans GB", "Noto Sans SC", "Microsoft YaHei", sans-serif;
  letter-spacing: 0.02em;
  font-variant-numeric: lining-nums tabular-nums;
  hanging-punctuation: allow-end;
  -webkit-font-smoothing: antialiased;
}
.page { max-width: 940px; margin: 0 auto; padding: 48px 36px 64px; }
.hero { padding-bottom: 24px; border-bottom: 1.5px solid #171A18; margin-bottom: 28px; }
.eyebrow { font-size: 12px; font-weight: 500; color: #2D5F4C; letter-spacing: 0.04em; margin-bottom: 8px; }
h1 { margin: 0 0 18px; font-size: 26px; font-weight: 600; line-height: 1.3; color: #171A18; }
h2 { margin: 0 0 12px; font-size: 18px; font-weight: 600; line-height: 1.4; color: #171A18; }
h3 { margin: 0 0 10px; font-size: 15px; font-weight: 600; line-height: 1.45; color: #171A18; }
p { margin: 0 0 10px; }
em { font-style: normal; font-weight: 600; color: #214738; }
a { color: #2D5F4C; text-decoration: none; border-bottom: 1px solid #BDD4CA; word-break: break-all; }
a:hover { color: #214738; border-bottom-color: #214738; }
.meta-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px 24px; padding-top: 14px; border-top: 1px solid #EAECEB; }
.meta-k { display: block; font-size: 12px; color: #5E6560; margin-bottom: 2px; }
.card { padding-top: 28px; margin-top: 28px; border-top: 1px solid #DFE1DF; }
.card--first { padding-top: 0; margin-top: 0; border-top: 0; }
.section-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 14px; }
.section-head h2 { margin: 0; }
.score-hero { display: flex; flex-wrap: wrap; align-items: center; gap: 20px; background: #F8F8F7; border-radius: 6px; padding: 18px 22px; margin-bottom: 16px; }
.score-num { font-size: 36px; font-weight: 600; color: #171A18; line-height: 1.1; white-space: nowrap; }
.score-unit { font-size: 14px; font-weight: 500; color: #5E6560; }
.score-copy { flex: 1; min-width: 220px; }
.score-label { font-size: 15px; font-weight: 600; color: #214738; margin-bottom: 4px; }
.score-copy p { margin: 0; font-size: 13.5px; color: #484E4A; }
.kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; margin: 14px 0 18px; }
.kpi { background: #F8F8F7; border-radius: 6px; padding: 14px 16px; display: grid; gap: 6px; }
.kpi-top { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.kpi-label { font-size: 12px; color: #5E6560; }
.kpi-val { font-size: 19px; font-weight: 600; color: #171A18; line-height: 1.3; }
.kpi-sub { font-size: 12px; color: #484E4A; line-height: 1.45; }
.summary-box { background: #F8F8F7; border-radius: 6px; padding: 14px 18px; }
.summary-box h3 { font-size: 13.5px; color: #214738; margin: 0 0 6px; }
.summary-box p { margin: 0; font-size: 14px; color: #171A18; }
.badge { display: inline-block; font-size: 12px; font-weight: 500; line-height: 1.4; padding: 2px 8px; border-radius: 4px; white-space: nowrap; }
.badge-ok { background: #E7F0EC; color: #214738; }
.badge-warn { background: #FBF4E4; color: #8C5811; }
.badge-muted { background: #EFEFED; color: #484E4A; }
.sub-heading { margin: 18px 0 10px; font-size: 14.5px; color: #214738; }
.qa-list { display: grid; gap: 12px; }
.qa-card { background: #F8F8F7; border-radius: 6px; padding: 14px 18px; }
.qa-head { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 8px; }
.qa-q { font-size: 14.5px; font-weight: 600; color: #171A18; margin-bottom: 6px; }
.qa-a { position: relative; margin: 6px 0 8px; padding: 2px 0 2px 14px; color: #484E4A; font-size: 13.5px; line-height: 1.65; }
.qa-a::before { content: ""; position: absolute; left: 0; top: 0.35em; bottom: 0.35em; width: 3px; border-radius: 999px; background: #B8BDB9; }
.qa-sources { font-size: 12px; color: #5E6560; line-height: 1.6; }
.diagnosis-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(290px, 1fr)); gap: 16px; margin-bottom: 16px; }
.panel-box { background: #F8F8F7; border-radius: 6px; padding: 16px 18px; }
.panel-box ul { margin: 0; padding-left: 18px; display: grid; gap: 8px; font-size: 13.5px; color: #171A18; }
.action-panel { border: 1px solid #DFE1DF; border-radius: 6px; padding: 16px 20px; }
.action-list { margin: 0; padding-left: 20px; display: grid; gap: 8px; font-size: 13.5px; color: #171A18; }
.empty-box { background: #F8F8F7; border-radius: 6px; padding: 14px 16px; color: #484E4A; font-size: 13.5px; }
.hint, .muted { font-size: 12.5px; color: #5E6560; line-height: 1.6; }
.appendix { margin-top: 32px; padding: 16px 20px; background: #F8F8F7; border-radius: 6px; }
.appendix h2 { font-size: 13.5px; color: #5E6560; margin: 0 0 8px; }
.appendix ul { margin: 0; padding-left: 18px; display: grid; gap: 5px; font-size: 12.5px; color: #5E6560; }
.foot { text-align: center; font-size: 12px; color: #5E6560; margin-top: 36px; padding-top: 16px; border-top: 1px solid #EAECEB; }
@media (max-width: 640px) {
  .page { padding: 24px 18px 48px; }
  h1 { font-size: 22px; }
}
@media print {
  @page { size: A4; margin: 16mm 16mm 18mm 16mm; background: #FFFFFF; }
  body { background: #FFFFFF; font-size: 10pt; }
  .page { max-width: none; padding: 0; }
  h1, h2, h3, .section-head, .sub-heading { break-after: avoid; page-break-after: avoid; }
  .hero, .score-hero, .kpi-grid, .qa-card, .panel-box, .action-panel, .appendix { break-inside: avoid; page-break-inside: avoid; }
}
CSS;
    }
}
