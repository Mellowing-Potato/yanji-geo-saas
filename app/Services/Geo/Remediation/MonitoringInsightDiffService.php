<?php

namespace App\Services\Geo\Remediation;

use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Article;
use App\Models\Project;
use App\Models\ProjectRemediationBrief;
use App\Models\SkillExecution;
use App\Services\Geo\AiVisibility\AiVisibilityEntityConfigService;
use App\Support\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GEO-03：同口径监测差异洞察服务（零额外模型调用）。
 *
 * 红线契约：
 *  1. 严格按 (question_set_version_id, config_version) 判断两期可比性；
 *     跨问集版本或跨模型配置绝不拼接成一条趋势，显式返回 comparable=false 并说明原因；
 *  2. 仅 status=completed 且正文非空的回答进入对比分析；失败、未知与空回答单列跳过；
 *  3. 正文引用（answer_citations）与检索参考（retrieval_sources）严格分离，
 *     不把裸 sources 列表算作正文引用；
 *  4. 每条候选洞察必须绑定真实 run IDs 与回答原文片段，绝不输出无证据“确定问题”。
 */
final class MonitoringInsightDiffService
{
    public const CAUSALITY_DISCLAIMER = '监测变化仅反映时间上同时变化，不能证明内容修改单一导致 AI 可见性提升；不同问集或模型配置版本已单独分段，不拼接为同一趋势。';

    private const EXCERPT_MAX_CHARS = 240;

    public function __construct(
        private readonly AiVisibilityEntityConfigService $entityConfigService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function inspect(
        Project $project,
        ?string $baselineBatchId = null,
        ?string $currentBatchId = null,
    ): array {
        $this->assertTenantOwnership($project);

        $entityConfig = $this->entityConfigService->resolve($project);
        $batches = $this->listAvailableBatches($project);
        $batchesById = [];
        foreach ($batches as $batch) {
            $batchesById[$batch['batch_id']] = $batch;
        }

        $cleanBaseline = $baselineBatchId !== null ? trim($baselineBatchId) : '';
        $cleanCurrent = $currentBatchId !== null ? trim($currentBatchId) : '';

        if ($cleanBaseline !== '' && ! isset($batchesById[$cleanBaseline])) {
            abort(404);
        }
        if ($cleanCurrent !== '' && ! isset($batchesById[$cleanCurrent])) {
            abort(404);
        }

        // 若未显式指定批次，自动选取最新一组同口径 (question_set_version_id, config_version) 批次对；
        // 若不存在成对同口径批次，则回退展示最新单批以便发现缺失问题。
        if ($cleanBaseline === '' && $cleanCurrent === '') {
            [$autoBaseline, $autoCurrent] = $this->pickDefaultComparablePair($batches);
            $cleanBaseline = $autoBaseline ?? '';
            $cleanCurrent = $autoCurrent ?? ($batches[0]['batch_id'] ?? '');
        }

        $baselineMeta = $cleanBaseline !== '' ? $batchesById[$cleanBaseline] : null;
        $currentMeta = $cleanCurrent !== '' ? $batchesById[$cleanCurrent] : null;

        $mode = 'empty';
        $comparable = false;
        $incomparableReasons = [];
        $insights = [];

        if ($baselineMeta !== null && $currentMeta !== null) {
            $mode = 'period_diff';
            [$comparable, $incomparableReasons] = $this->checkBatchComparability($baselineMeta, $currentMeta);
            if ($comparable) {
                $insights = $this->computeComparableDiffInsights($project, $baselineMeta, $currentMeta, $entityConfig);
            }
        } elseif ($currentMeta !== null) {
            $mode = 'single_batch';
            $insights = $this->computeSingleBatchGapInsights($project, $currentMeta, $entityConfig);
        }

        return [
            'project' => [
                'id' => (int) $project->id,
                'name' => (string) $project->name,
                'brand_name' => (string) ($entityConfig['brand']['name'] ?? $project->brand_name ?? ''),
                'brand_url' => (string) ($project->brand_url ?? ''),
            ],
            'mode' => $mode,
            'comparable' => $comparable,
            'incomparable_reasons' => $incomparableReasons,
            'baseline_batch' => $baselineMeta,
            'current_batch' => $currentMeta,
            'available_batches' => $batches,
            'insights' => $insights,
            'fact_conflicts' => $this->loadActionableFactConflicts($project),
            'articles' => $this->loadProjectArticles($project),
            'refiner_executions' => $this->loadProjectRefinerExecutions($project),
            'disclaimers' => [
                'causality' => self::CAUSALITY_DISCLAIMER,
                'no_auto_publish' => '本闭环仅生成待审翻新简报并辅助预填内容优化技能，绝不自动发起付费模型调用，也不自动公开发布文章。',
            ],
        ];
    }

    /**
     * 获取当前项目可用批次元数据列表（最新优先）。
     *
     * @return list<array<string, mixed>>
     */
    public function listAvailableBatches(Project $project): array
    {
        $this->assertTenantOwnership($project);

        $runs = AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereNull('archived_at')
            ->whereNotNull('batch_id')
            ->where('batch_id', '!=', '')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(600)
            ->get([
                'id', 'batch_id', 'question_set_id', 'question_set_version_id',
                'config_version', 'engine_key', 'engine_label', 'provider',
                'model', 'status', 'answer_text', 'created_at',
            ]);

        $grouped = $runs->groupBy('batch_id');
        $result = [];

        foreach ($grouped as $batchId => $items) {
            /** @var Collection<int, AiVisibilityRun> $items */
            $first = $items->first();
            if (! $first) {
                continue;
            }
            $qualified = 0;
            $skipped = 0;
            foreach ($items as $run) {
                if ($run->status === AiVisibilityRun::STATUS_COMPLETED && trim((string) ($run->answer_text ?? '')) !== '') {
                    $qualified++;
                } else {
                    $skipped++;
                }
            }

            $result[] = [
                'batch_id' => (string) $batchId,
                'question_set_id' => $first->question_set_id ? (int) $first->question_set_id : null,
                'question_set_version_id' => $first->question_set_version_id ? (int) $first->question_set_version_id : null,
                'config_version' => $first->config_version !== null && trim((string) $first->config_version) !== ''
                    ? trim((string) $first->config_version)
                    : null,
                'engine_key' => $first->engine_key ? (string) $first->engine_key : null,
                'engine_label' => $first->engine_label ? (string) $first->engine_label : (string) $first->provider,
                'provider' => (string) $first->provider,
                'model' => (string) $first->model,
                'qualified_completed_count' => $qualified,
                'skipped_count' => $skipped,
                'total_runs_count' => $items->count(),
                'latest_run_at' => $first->created_at?->toIso8601String(),
            ];
        }

        usort($result, static fn (array $a, array $b): int => strcmp((string) ($b['latest_run_at'] ?? ''), (string) ($a['latest_run_at'] ?? '')));

        return array_slice($result, 0, 50);
    }

    /**
     * 供复测对照复用：按指定批次和问题键汇总该问的提及、正文引用与样本状态。
     *
     * @return array<string, mixed>
     */
    public function summarizeBatchQuestion(
        Project $project,
        string $batchId,
        ?string $questionItemKey,
        string $targetQuestion,
    ): array {
        $this->assertTenantOwnership($project);
        $entityConfig = $this->entityConfigService->resolve($project);

        $runs = AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('batch_id', $batchId)
            ->orderBy('sample_no')
            ->orderBy('id')
            ->get();

        if ($runs->isEmpty()) {
            abort(404);
        }

        $first = $runs->first();
        $cleanKey = $questionItemKey !== null ? trim($questionItemKey) : '';
        $cleanQuestion = trim($targetQuestion);

        $matchedRuns = $runs->filter(static function (AiVisibilityRun $run) use ($cleanKey, $cleanQuestion): bool {
            if ($cleanKey !== '' && trim((string) ($run->question_item_key ?? '')) === $cleanKey) {
                return true;
            }

            return $cleanQuestion !== '' && trim((string) $run->question) === $cleanQuestion;
        })->values();

        $sourcesByRun = AiVisibilitySource::query()
            ->where('tenant_id', $project->tenant_id)
            ->whereIn('run_id', $matchedRuns->pluck('id')->all())
            ->orderBy('rank')
            ->get()
            ->groupBy('run_id');

        $eval = $this->aggregateQuestionRuns($matchedRuns, $sourcesByRun, $entityConfig);

        return array_merge($eval, [
            'batch_id' => $batchId,
            'question_set_id' => $first->question_set_id ? (int) $first->question_set_id : null,
            'question_set_version_id' => $first->question_set_version_id ? (int) $first->question_set_version_id : null,
            'config_version' => $first->config_version !== null && trim((string) $first->config_version) !== ''
                ? trim((string) $first->config_version)
                : null,
            'engine_key' => $first->engine_key ? (string) $first->engine_key : null,
            'provider' => (string) $first->provider,
            'model' => (string) $first->model,
            'observed_at' => $first->created_at?->toIso8601String(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $baseline
     * @param  array<string, mixed>  $current
     * @return array{0: bool, 1: list<string>}
     */
    public function checkBatchComparability(array $baseline, array $current): array
    {
        $reasons = [];
        if (($baseline['batch_id'] ?? '') === ($current['batch_id'] ?? '')) {
            $reasons[] = '基线批次与当前批次相同，请选择两个不同观测批次进行跨期对比。';
        }
        if (empty($baseline['question_set_version_id']) || empty($current['question_set_version_id'])) {
            $reasons[] = '存在未绑定固定问集版本的历史采样，不能拼入同口径趋势。';
        } elseif ((int) $baseline['question_set_version_id'] !== (int) $current['question_set_version_id']) {
            $reasons[] = sprintf(
                '固定问集版本不同（基线 #%d vs 当前 #%d），已分段不直接对比。',
                (int) $baseline['question_set_version_id'],
                (int) $current['question_set_version_id'],
            );
        }

        $baseCfg = (string) ($baseline['config_version'] ?? '');
        $curCfg = (string) ($current['config_version'] ?? '');
        if ($baseCfg === '' || $curCfg === '') {
            $reasons[] = '存在缺少模型配置版本号（config_version）的采样，不能拼入同口径趋势。';
        } elseif ($baseCfg !== $curCfg) {
            $reasons[] = sprintf('模型采样配置版本变化（%s → %s），已单独分段不拼同一趋势。', $baseCfg, $curCfg);
        }

        $baseEng = (string) ($baseline['engine_key'] ?? '');
        $curEng = (string) ($current['engine_key'] ?? '');
        if ($baseEng !== '' && $curEng !== '' && $baseEng !== $curEng) {
            $reasons[] = sprintf('监测引擎不同（%s vs %s），严禁跨引擎拼算趋势差值。', $baseEng, $curEng);
        }

        return [$reasons === [], $reasons];
    }

    /**
     * @param  list<array<string, mixed>>  $batches
     * @return array{0: ?string, 1: ?string}
     */
    private function pickDefaultComparablePair(array $batches): array
    {
        $byCohort = [];
        foreach ($batches as $batch) {
            if (empty($batch['question_set_version_id']) || empty($batch['config_version'])) {
                continue;
            }
            $key = $batch['question_set_version_id'].'|'.$batch['config_version'].'|'.($batch['engine_key'] ?? '');
            $byCohort[$key][] = $batch['batch_id'];
            if (count($byCohort[$key]) >= 2) {
                // batches 按最新优先排序，因此 [1] 是上期基线，[0] 是本期。
                return [$byCohort[$key][1], $byCohort[$key][0]];
            }
        }

        return [null, null];
    }

    /**
     * @param  array<string, mixed>  $baselineMeta
     * @param  array<string, mixed>  $currentMeta
     * @param  array<string, mixed>  $entityConfig
     * @return list<array<string, mixed>>
     */
    private function computeComparableDiffInsights(
        Project $project,
        array $baselineMeta,
        array $currentMeta,
        array $entityConfig,
    ): array {
        $batchIds = [$baselineMeta['batch_id'], $currentMeta['batch_id']];
        $runs = AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereIn('batch_id', $batchIds)
            ->orderBy('question_index')
            ->orderBy('id')
            ->get();

        $sourcesByRun = AiVisibilitySource::query()
            ->where('tenant_id', $project->tenant_id)
            ->whereIn('run_id', $runs->pluck('id')->all())
            ->orderBy('rank')
            ->get()
            ->groupBy('run_id');

        $baseByQ = $this->groupRunsByQuestion($runs->where('batch_id', $baselineMeta['batch_id']));
        $curByQ = $this->groupRunsByQuestion($runs->where('batch_id', $currentMeta['batch_id']));

        $allKeys = array_values(array_unique(array_merge(array_keys($baseByQ), array_keys($curByQ))));
        $insights = [];

        foreach ($allKeys as $qKey) {
            $baseRuns = $baseByQ[$qKey] ?? collect();
            $curRuns = $curByQ[$qKey] ?? collect();
            $baseEval = $this->aggregateQuestionRuns($baseRuns, $sourcesByRun, $entityConfig);
            $curEval = $this->aggregateQuestionRuns($curRuns, $sourcesByRun, $entityConfig);

            // 两期都无合格回答则跳过，绝不臆造判断。
            if ($baseEval['qualified_count'] === 0 || $curEval['qualified_count'] === 0) {
                continue;
            }

            $sampleRun = $curRuns->first() ?? $baseRuns->first();
            $questionText = (string) ($sampleRun?->question ?? $qKey);
            $itemKey = $sampleRun?->question_item_key ? (string) $sampleRun->question_item_key : null;

            $insightType = null;
            $label = null;
            $summary = null;

            if ($baseEval['brand_mentioned'] && ! $curEval['brand_mentioned']) {
                $insightType = ProjectRemediationBrief::INSIGHT_MENTION_LOST;
                $label = '品牌提及流失';
                $summary = sprintf('同口径对比发现：该问题在上期批次（%s）中提及了品牌，但在本期批次（%s）中未再提及。', $baselineMeta['batch_id'], $currentMeta['batch_id']);
            } elseif ($baseEval['brand_answer_cited'] && ! $curEval['brand_answer_cited']) {
                $insightType = ProjectRemediationBrief::INSIGHT_CITATION_LOST;
                $label = '正文引用流失';
                $summary = sprintf('同口径对比发现：上期批次（%s）回答正文中直接引用了品牌官方域名，本期批次（%s）已失去可对齐的正文引用。', $baselineMeta['batch_id'], $currentMeta['batch_id']);
            } elseif (! $baseEval['brand_mentioned'] && ! $curEval['brand_mentioned']) {
                $insightType = ProjectRemediationBrief::INSIGHT_PERSISTENT_GAP;
                $label = '持续品牌缺失';
                $summary = sprintf('连续两期同口径采样（%s → %s）该问题回答均未提及本品牌，存在稳定的内容与信源覆盖缺口。', $baselineMeta['batch_id'], $currentMeta['batch_id']);
            } else {
                continue;
            }

            $insights[] = [
                'source_type' => ProjectRemediationBrief::SOURCE_PERIOD_DIFF,
                'insight_type' => $insightType,
                'insight_label' => $label,
                'question_set_id' => $currentMeta['question_set_id'],
                'question_set_version_id' => $currentMeta['question_set_version_id'],
                'config_version' => $currentMeta['config_version'],
                'engine_key' => $currentMeta['engine_key'],
                'baseline_batch_id' => $baselineMeta['batch_id'],
                'current_batch_id' => $currentMeta['batch_id'],
                'question_item_key' => $itemKey,
                'target_question' => $questionText,
                'diagnosis_summary' => $summary,
                'baseline_evidence' => $baseEval,
                'current_evidence' => $curEval,
            ];
        }

        return $insights;
    }

    /**
     * @param  array<string, mixed>  $currentMeta
     * @param  array<string, mixed>  $entityConfig
     * @return list<array<string, mixed>>
     */
    private function computeSingleBatchGapInsights(
        Project $project,
        array $currentMeta,
        array $entityConfig,
    ): array {
        $runs = AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('batch_id', $currentMeta['batch_id'])
            ->orderBy('question_index')
            ->orderBy('id')
            ->get();

        $sourcesByRun = AiVisibilitySource::query()
            ->where('tenant_id', $project->tenant_id)
            ->whereIn('run_id', $runs->pluck('id')->all())
            ->orderBy('rank')
            ->get()
            ->groupBy('run_id');

        $curByQ = $this->groupRunsByQuestion($runs);
        $insights = [];

        foreach ($curByQ as $qKey => $qRuns) {
            $eval = $this->aggregateQuestionRuns($qRuns, $sourcesByRun, $entityConfig);
            if ($eval['qualified_count'] === 0 || $eval['brand_mentioned']) {
                continue;
            }
            $sampleRun = $qRuns->first();
            $insights[] = [
                'source_type' => ProjectRemediationBrief::SOURCE_SINGLE_RUN_GAP,
                'insight_type' => ProjectRemediationBrief::INSIGHT_PERSISTENT_GAP,
                'insight_label' => '单期品牌未提及',
                'question_set_id' => $currentMeta['question_set_id'],
                'question_set_version_id' => $currentMeta['question_set_version_id'],
                'config_version' => $currentMeta['config_version'],
                'engine_key' => $currentMeta['engine_key'],
                'baseline_batch_id' => null,
                'current_batch_id' => $currentMeta['batch_id'],
                'question_item_key' => $sampleRun?->question_item_key ? (string) $sampleRun->question_item_key : null,
                'target_question' => (string) ($sampleRun?->question ?? $qKey),
                'diagnosis_summary' => sprintf('当前批次（%s）合格回答中未提及本品牌，可作为待审内容补充线索。', $currentMeta['batch_id']),
                'baseline_evidence' => null,
                'current_evidence' => $eval,
            ];
        }

        return $insights;
    }

    /**
     * @param  Collection<int, AiVisibilityRun>  $runs
     * @return array<string, Collection<int, AiVisibilityRun>>
     */
    private function groupRunsByQuestion(Collection $runs): array
    {
        $grouped = [];
        foreach ($runs as $run) {
            $key = trim((string) ($run->question_item_key ?? ''));
            if ($key === '') {
                $key = trim((string) $run->question);
            }
            if (! isset($grouped[$key])) {
                $grouped[$key] = collect();
            }
            $grouped[$key]->push($run);
        }

        return $grouped;
    }

    /**
     * @param  Collection<int, AiVisibilityRun>  $runs
     * @param  Collection<int, Collection<int, AiVisibilitySource>>  $sourcesByRun
     * @param  array<string, mixed>  $entityConfig
     * @return array<string, mixed>
     */
    private function aggregateQuestionRuns(Collection $runs, Collection $sourcesByRun, array $entityConfig): array
    {
        $brandTerms = $this->collectBrandTerms($entityConfig);
        $brandHosts = $this->collectBrandHosts($entityConfig);

        $qualifiedCount = 0;
        $skippedCount = 0;
        $mentionedCount = 0;
        $citedCount = 0;
        $runIds = [];
        $excerpt = null;
        $sourceUrls = [];

        foreach ($runs as $run) {
            $answer = trim((string) ($run->answer_text ?? ''));
            if ($run->status !== AiVisibilityRun::STATUS_COMPLETED || $answer === '') {
                $skippedCount++;
                continue;
            }
            $qualifiedCount++;
            $runIds[] = (int) $run->id;
            if ($excerpt === null) {
                $excerpt = $this->excerpt($answer);
            }
            if ($this->textMentionsAny($answer, $brandTerms)) {
                $mentionedCount++;
            }
            if ($this->answerHasBrandCitation($run, $brandHosts)) {
                $citedCount++;
            }

            foreach (($sourcesByRun->get($run->id) ?? collect()) as $src) {
                $safe = $this->safeHttpUrl($src->url);
                if ($safe !== null && count($sourceUrls) < 6 && ! in_array($safe, $sourceUrls, true)) {
                    $sourceUrls[] = $safe;
                }
            }
        }

        return [
            'qualified_count' => $qualifiedCount,
            'skipped_count' => $skippedCount,
            'brand_mentioned' => $mentionedCount > 0,
            'brand_mentioned_count' => $mentionedCount,
            'brand_answer_cited' => $citedCount > 0,
            'brand_answer_cited_count' => $citedCount,
            'run_ids' => $runIds,
            'answer_excerpt' => $excerpt,
            'source_urls' => $sourceUrls,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadActionableFactConflicts(Project $project): array
    {
        if (! Schema::hasTable('project_fact_conflicts')) {
            return [];
        }

        $rows = DB::table('project_fact_conflicts')
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where(static function ($q): void {
                $q->where('human_status', 'confirmed_hallucination')
                    ->orWhere(static function ($pending): void {
                        $pending->where('verdict', 'suspected_error')
                            ->where(static function ($status): void {
                                $status->whereNull('human_status')
                                    ->orWhere('human_status', '')
                                    ->orWhere('human_status', 'pending_review');
                            });
                    });
            })
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $snap = is_string($row->expected_fact_snapshot)
                ? (json_decode($row->expected_fact_snapshot, true) ?: [])
                : (is_array($row->expected_fact_snapshot) ? $row->expected_fact_snapshot : []);
            $out[] = [
                'id' => (int) $row->id,
                'audit_run_id' => (int) $row->audit_run_id,
                'fact_card_id' => $row->fact_card_id ? (int) $row->fact_card_id : null,
                'fact_version_number' => (int) $row->fact_version_number,
                'visibility_run_id' => $row->visibility_run_id ? (int) $row->visibility_run_id : null,
                'verdict' => (string) $row->verdict,
                'rule_code' => (string) $row->rule_code,
                'human_status' => (string) $row->human_status,
                'observed_claim' => $row->observed_claim,
                'answer_excerpt' => $row->answer_excerpt,
                'expected_fact_snapshot' => $snap,
                'remediation_target_url' => $row->remediation_target_url,
                'remediation_suggestion' => $row->remediation_suggestion,
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadProjectArticles(Project $project): array
    {
        return Article::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(80)
            ->get(['id', 'title', 'status', 'version', 'updated_at'])
            ->map(static fn (Article $a): array => [
                'id' => (int) $a->id,
                'title' => (string) $a->title,
                'status' => (string) $a->status,
                'version' => (int) ($a->version ?? 1),
                'updated_at' => $a->updated_at?->toIso8601String(),
            ])->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadProjectRefinerExecutions(Project $project): array
    {
        return SkillExecution::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('skill_id', 'yao-geo-content-refiner')
            ->orderByDesc('id')
            ->limit(30)
            ->get(['id', 'status', 'created_at'])
            ->map(static fn (SkillExecution $ex): array => [
                'id' => (int) $ex->id,
                'status' => (string) $ex->status,
                'created_at' => $ex->created_at?->toIso8601String(),
            ])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $entityConfig
     * @return list<string>
     */
    private function collectBrandTerms(array $entityConfig): array
    {
        $raw = array_merge(
            [(string) ($entityConfig['brand']['name'] ?? $entityConfig['brand_name'] ?? '')],
            is_array($entityConfig['brand']['aliases'] ?? null) ? $entityConfig['brand']['aliases'] : [],
            is_array($entityConfig['brand_aliases'] ?? null) ? $entityConfig['brand_aliases'] : [],
        );
        $seen = [];
        $out = [];
        foreach ($raw as $item) {
            $t = trim((string) $item);
            if ($t === '') {
                continue;
            }
            $k = mb_strtolower($t, 'UTF-8');
            if (! isset($seen[$k])) {
                $seen[$k] = true;
                $out[] = $t;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $entityConfig
     * @return list<string>
     */
    private function collectBrandHosts(array $entityConfig): array
    {
        $raw = array_merge(
            is_array($entityConfig['brand']['domains'] ?? null) ? $entityConfig['brand']['domains'] : [],
            is_array($entityConfig['brand_domains'] ?? null) ? $entityConfig['brand_domains'] : [],
        );
        $hosts = [];
        foreach ($raw as $item) {
            $h = $this->normalizeHost((string) $item);
            if ($h !== null) {
                $hosts[$h] = true;
            }
        }

        return array_keys($hosts);
    }

    /**
     * 严格仅检验回答正文显式 URL 或上游结构化 answer_citations，绝不把裸 retrieval sources 算正文引用。
     *
     * @param  list<string>  $brandHosts
     */
    private function answerHasBrandCitation(AiVisibilityRun $run, array $brandHosts): bool
    {
        if ($brandHosts === []) {
            return false;
        }
        $hostSet = array_fill_keys($brandHosts, true);

        $meta = is_array($run->metadata) ? $run->metadata : [];
        foreach (($meta['answer_citations'] ?? []) as $cit) {
            $url = is_array($cit) ? (string) ($cit['url'] ?? '') : (is_string($cit) ? $cit : '');
            $host = $this->normalizeHost($url);
            if ($host !== null && isset($hostSet[$host])) {
                return true;
            }
        }

        $answer = (string) ($run->answer_text ?? '');
        if (preg_match_all('/https?:\/\/[^\s<>"\')\]）】]+/iu', $answer, $matches)) {
            foreach ($matches[0] as $url) {
                $host = $this->normalizeHost($url);
                if ($host !== null && isset($hostSet[$host])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $terms
     */
    private function textMentionsAny(string $text, array $terms): bool
    {
        foreach ($terms as $term) {
            if ($term === '') {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9]{1,4}$/', $term) === 1) {
                if (preg_match('/(?<![A-Za-z0-9])'.preg_quote($term, '/').'(?![A-Za-z0-9])/i', $text) === 1) {
                    return true;
                }
                continue;
            }
            if (mb_stripos($text, $term, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        return false;
    }

    private function normalizeHost(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (! str_contains($trimmed, '://')) {
            $trimmed = 'https://'.$trimmed;
        }
        $host = parse_url($trimmed, PHP_URL_HOST);
        if (! is_string($host) || trim($host) === '') {
            return null;
        }
        $normalized = strtolower(trim($host, '.'));
        if (str_starts_with($normalized, 'www.')) {
            $normalized = substr($normalized, 4);
        }

        return $normalized !== '' ? $normalized : null;
    }

    private function safeHttpUrl(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F\s]/', $trimmed) === 1) {
            return null;
        }
        $parts = parse_url($trimmed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        return in_array($scheme, ['http', 'https'], true) && ! empty($parts['host']) && ! isset($parts['user']) && ! isset($parts['pass'])
            ? $trimmed
            : null;
    }

    private function excerpt(string $text): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if (mb_strlen($clean, 'UTF-8') <= self::EXCERPT_MAX_CHARS) {
            return $clean;
        }

        return mb_substr($clean, 0, self::EXCERPT_MAX_CHARS - 1, 'UTF-8').'…';
    }

    private function assertTenantOwnership(Project $project): void
    {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }
    }
}
