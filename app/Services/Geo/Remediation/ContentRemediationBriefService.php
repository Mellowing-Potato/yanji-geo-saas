<?php

namespace App\Services\Geo\Remediation;

use App\Models\AiVisibilityRun;
use App\Models\Article;
use App\Models\ArticleVersion;
use App\Models\Project;
use App\Models\ProjectRemediationBrief;
use App\Models\ProjectRemediationRetest;
use App\Models\SkillExecution;
use App\Services\Content\ArticleGeoReadinessAnalyzer;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * GEO-03：待审纠偏 / 翻新简报（Content Brief）与不可变复测对照服务。
 *
 * 边界：
 * - 无证据判断绝不允许创建简报；
 * - 简报只保存待审行动计划与文章版本关联，绝不自动公开发布或触发模型调用；
 * - 复测对照严格核对 (question_set_version_id, config_version)，换引擎/问集强制标 comparable=false 单独分段。
 */
final class ContentRemediationBriefService
{
    public const MAX_BRIEFS_PER_PROJECT = 200;

    public function __construct(
        private readonly MonitoringInsightDiffService $diffService,
        private readonly ArticleGeoReadinessAnalyzer $readinessAnalyzer = new ArticleGeoReadinessAnalyzer,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listForProject(Project $project): array
    {
        $this->assertTenantOwnership($project);

        $briefs = ProjectRemediationBrief::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->with([
                'targetArticle:id,title,status,version',
                'refinerExecution:id,skill_id,status,created_at',
                'confirmer:id,name,email',
                'retests' => static function ($q): void {
                    $q->orderByDesc('recorded_at')->orderByDesc('id');
                },
            ])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return [
            'data' => $briefs->map(fn (ProjectRemediationBrief $b) => $this->serializeBrief($b))->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(Project $project, array $input, ?int $actorId): ProjectRemediationBrief
    {
        $this->assertTenantOwnership($project);

        $existingCount = ProjectRemediationBrief::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->count();
        if ($existingCount >= self::MAX_BRIEFS_PER_PROJECT) {
            throw ValidationException::withMessages([
                'title' => sprintf('单个项目最多保留 %d 条纠偏简报，请先清理已关闭条目。', self::MAX_BRIEFS_PER_PROJECT),
            ]);
        }

        $sourceType = trim((string) ($input['source_type'] ?? ''));
        if (! in_array($sourceType, ProjectRemediationBrief::SOURCE_TYPES, true)) {
            throw ValidationException::withMessages(['source_type' => '不支持的简报来源类型。']);
        }

        $insightType = trim((string) ($input['insight_type'] ?? ''));
        if (! in_array($insightType, ProjectRemediationBrief::INSIGHT_TYPES, true)) {
            throw ValidationException::withMessages(['insight_type' => '不支持的洞察类型。']);
        }

        $targetQuestion = trim((string) ($input['target_question'] ?? ''));
        $title = trim((string) ($input['title'] ?? ''));
        $diagnosisSummary = trim((string) ($input['diagnosis_summary'] ?? ''));
        $optimizationGoals = trim((string) ($input['optimization_goals'] ?? ''));

        $questionSetId = isset($input['question_set_id']) && (int) $input['question_set_id'] > 0
            ? (int) $input['question_set_id']
            : null;
        $questionSetVersionId = isset($input['question_set_version_id']) && (int) $input['question_set_version_id'] > 0
            ? (int) $input['question_set_version_id']
            : null;
        $configVersion = isset($input['config_version']) && trim((string) $input['config_version']) !== ''
            ? trim((string) $input['config_version'])
            : null;
        $questionItemKey = isset($input['question_item_key']) && trim((string) $input['question_item_key']) !== ''
            ? trim((string) $input['question_item_key'])
            : null;
        $baselineBatchId = isset($input['baseline_batch_id']) && trim((string) $input['baseline_batch_id']) !== ''
            ? trim((string) $input['baseline_batch_id'])
            : null;
        $currentBatchId = isset($input['current_batch_id']) && trim((string) $input['current_batch_id']) !== ''
            ? trim((string) $input['current_batch_id'])
            : null;
        $engineKey = isset($input['engine_key']) && trim((string) $input['engine_key']) !== ''
            ? trim((string) $input['engine_key'])
            : null;
        $factConflictId = isset($input['fact_conflict_id']) && (int) $input['fact_conflict_id'] > 0
            ? (int) $input['fact_conflict_id']
            : null;

        // 强证据闸门：没证据的判断绝不进入“确定问题”。
        $evidenceSnapshot = $this->resolveAndValidateEvidence(
            project: $project,
            sourceType: $sourceType,
            baselineBatchId: $baselineBatchId,
            currentBatchId: $currentBatchId,
            questionItemKey: $questionItemKey,
            targetQuestion: $targetQuestion,
            factConflictId: $factConflictId,
            rawEvidence: is_array($input['evidence_snapshot'] ?? null) ? $input['evidence_snapshot'] : [],
        );

        // 若来自批次或冲突卡且前端未显式回传口径字段，自动从真实证据补齐。
        if ($questionSetId === null && ! empty($evidenceSnapshot['question_set_id'])) {
            $questionSetId = (int) $evidenceSnapshot['question_set_id'];
        }
        if ($questionSetVersionId === null && ! empty($evidenceSnapshot['question_set_version_id'])) {
            $questionSetVersionId = (int) $evidenceSnapshot['question_set_version_id'];
        }
        if ($configVersion === null && ! empty($evidenceSnapshot['config_version'])) {
            $configVersion = (string) $evidenceSnapshot['config_version'];
        }
        if ($engineKey === null && ! empty($evidenceSnapshot['engine_key'])) {
            $engineKey = (string) $evidenceSnapshot['engine_key'];
        }
        if ($targetQuestion === '' && ! empty($evidenceSnapshot['target_question'])) {
            $targetQuestion = (string) $evidenceSnapshot['target_question'];
        }

        if ($targetQuestion === '') {
            throw ValidationException::withMessages(['target_question' => '目标问题不能为空。']);
        }
        if ($title === '') {
            $title = '内容翻新简报：'.mb_substr($targetQuestion, 0, 60, 'UTF-8');
        }
        if ($diagnosisSummary === '') {
            $diagnosisSummary = (string) ($evidenceSnapshot['default_diagnosis'] ?? '基于已核实监测证据生成的待审内容翻新任务。');
        }

        $factsToAdd = $this->normalizeStringList($input['facts_to_add'] ?? null, 20, 300);
        if ($factsToAdd === []) {
            $factsToAdd = $this->suggestApprovedFacts($project);
        }
        $materials = $this->normalizeHttpUrlList($input['materials_to_reference'] ?? []);
        $targetSections = isset($input['target_sections']) && trim((string) $input['target_sections']) !== ''
            ? trim((string) $input['target_sections'])
            : null;

        if ($optimizationGoals === '') {
            $optimizationGoals = $this->buildDefaultOptimizationGoals($targetQuestion, $diagnosisSummary, $factsToAdd, $targetSections);
        }

        $targetArticleId = null;
        $versionBefore = null;
        if (isset($input['target_article_id']) && $input['target_article_id'] !== '' && $input['target_article_id'] !== null) {
            $article = $this->resolveProjectArticle($project, (int) $input['target_article_id']);
            $targetArticleId = (int) $article->id;
            $versionBefore = (int) ($article->version ?? 1);
        }

        $brief = ProjectRemediationBrief::query()->create([
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'created_by' => $actorId,
            'source_type' => $sourceType,
            'insight_type' => $insightType,
            'question_set_id' => $questionSetId,
            'question_set_version_id' => $questionSetVersionId,
            'config_version' => $configVersion,
            'question_item_key' => $questionItemKey,
            'target_question' => $targetQuestion,
            'baseline_batch_id' => $baselineBatchId,
            'current_batch_id' => $currentBatchId,
            'engine_key' => $engineKey,
            'fact_conflict_id' => $factConflictId,
            'evidence_snapshot' => $evidenceSnapshot,
            'title' => mb_substr($title, 0, 200, 'UTF-8'),
            'diagnosis_summary' => $diagnosisSummary,
            'facts_to_add' => $factsToAdd,
            'materials_to_reference' => $materials,
            'target_sections' => $targetSections,
            'optimization_goals' => $optimizationGoals,
            'target_article_id' => $targetArticleId,
            'target_article_version_before' => $versionBefore,
            'target_article_version_after' => null,
            'refiner_execution_id' => null,
            'published_url' => null,
            'content_published_at' => null,
            'status' => ProjectRemediationBrief::STATUS_DRAFT,
            'confirmed_by' => null,
            'confirmed_at' => null,
        ]);

        return $brief->fresh(['targetArticle:id,title,status,version', 'refinerExecution:id,skill_id,status,created_at', 'confirmer:id,name,email', 'retests']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(Project $project, ProjectRemediationBrief $brief, array $input): ProjectRemediationBrief
    {
        $this->assertBriefBelongsToProject($project, $brief);

        $updates = [];
        foreach (['title', 'diagnosis_summary', 'target_sections', 'optimization_goals'] as $field) {
            if (array_key_exists($field, $input)) {
                $val = trim((string) ($input[$field] ?? ''));
                if ($field === 'target_sections') {
                    $updates[$field] = $val !== '' ? $val : null;
                } elseif ($val !== '') {
                    $updates[$field] = $field === 'title' ? mb_substr($val, 0, 200, 'UTF-8') : $val;
                }
            }
        }

        if (array_key_exists('facts_to_add', $input)) {
            $updates['facts_to_add'] = $this->normalizeStringList($input['facts_to_add'], 20, 300);
        }
        if (array_key_exists('materials_to_reference', $input)) {
            $updates['materials_to_reference'] = $this->normalizeHttpUrlList($input['materials_to_reference']);
        }

        if (array_key_exists('target_article_id', $input)) {
            if ($input['target_article_id'] === null || $input['target_article_id'] === '') {
                $updates['target_article_id'] = null;
                $updates['target_article_version_before'] = null;
                $updates['target_article_version_after'] = null;
            } else {
                $article = $this->resolveProjectArticle($project, (int) $input['target_article_id']);
                $updates['target_article_id'] = (int) $article->id;
                if ($brief->target_article_id !== (int) $article->id || $brief->target_article_version_before === null) {
                    $updates['target_article_version_before'] = (int) ($article->version ?? 1);
                }
            }
        }

        if (array_key_exists('target_article_version_after', $input)) {
            $rawAfter = $input['target_article_version_after'];
            $updates['target_article_version_after'] = ($rawAfter !== null && $rawAfter !== '') ? max(1, (int) $rawAfter) : null;
        }

        if (array_key_exists('refiner_execution_id', $input)) {
            if ($input['refiner_execution_id'] === null || $input['refiner_execution_id'] === '') {
                $updates['refiner_execution_id'] = null;
            } else {
                $exec = $this->resolveProjectRefinerExecution($project, (int) $input['refiner_execution_id']);
                $updates['refiner_execution_id'] = (int) $exec->id;
            }
        }

        if (array_key_exists('published_url', $input)) {
            $updates['published_url'] = $this->normalizeHttpUrl(
                isset($input['published_url']) ? (string) $input['published_url'] : null,
                'published_url',
            );
        }

        if (array_key_exists('content_published_at', $input)) {
            $rawAt = trim((string) ($input['content_published_at'] ?? ''));
            $updates['content_published_at'] = $rawAt !== '' ? CarbonImmutable::parse($rawAt) : null;
        }

        if ($updates !== []) {
            $brief->update($updates);
        }

        return $brief->fresh(['targetArticle:id,title,status,version', 'refinerExecution:id,skill_id,status,created_at', 'confirmer:id,name,email', 'retests']);
    }

    public function transitionStatus(
        Project $project,
        ProjectRemediationBrief $brief,
        string $action,
        int $actorId,
    ): ProjectRemediationBrief {
        $this->assertBriefBelongsToProject($project, $brief);

        $now = CarbonImmutable::now();
        $updates = match ($action) {
            'confirm' => [
                'status' => ProjectRemediationBrief::STATUS_CONFIRMED,
                'confirmed_by' => $actorId,
                'confirmed_at' => $now,
            ],
            'mark_in_refinement' => [
                'status' => ProjectRemediationBrief::STATUS_IN_REFINEMENT,
                'confirmed_by' => $brief->confirmed_by ?: $actorId,
                'confirmed_at' => $brief->confirmed_at ?: $now,
            ],
            'mark_ready_for_retest' => [
                'status' => ProjectRemediationBrief::STATUS_READY_FOR_RETEST,
                'confirmed_by' => $brief->confirmed_by ?: $actorId,
                'confirmed_at' => $brief->confirmed_at ?: $now,
            ],
            'close' => [
                'status' => ProjectRemediationBrief::STATUS_CLOSED,
            ],
            'reopen_draft' => [
                'status' => ProjectRemediationBrief::STATUS_DRAFT,
            ],
            default => throw ValidationException::withMessages(['action' => '不支持的状态流转动作。']),
        };

        $brief->update($updates);

        return $brief->fresh(['targetArticle:id,title,status,version', 'refinerExecution:id,skill_id,status,created_at', 'confirmer:id,name,email', 'retests']);
    }

    public function delete(Project $project, ProjectRemediationBrief $brief): void
    {
        $this->assertBriefBelongsToProject($project, $brief);
        $brief->delete();
    }

    /**
     * 绑定新观测批次并冻结不可变复测对照快照。
     *
     * @param  array<string, mixed>  $input
     */
    public function recordRetest(
        Project $project,
        ProjectRemediationBrief $brief,
        array $input,
        ?int $actorId,
    ): ProjectRemediationRetest {
        $this->assertBriefBelongsToProject($project, $brief);

        $retestBatchId = trim((string) ($input['retest_batch_id'] ?? ''));
        if ($retestBatchId === '') {
            throw ValidationException::withMessages(['retest_batch_id' => '请选择用于复测的新观测批次 ID。']);
        }

        $originBatchId = $brief->current_batch_id ?: $brief->baseline_batch_id;
        if ($originBatchId !== null && $retestBatchId === $originBatchId) {
            throw ValidationException::withMessages(['retest_batch_id' => '复测批次不能与简报原基线批次相同，请先发起新一轮监测采样。']);
        }

        $afterSnapshot = $this->diffService->summarizeBatchQuestion(
            $project,
            $retestBatchId,
            $brief->question_item_key,
            $brief->target_question,
        );

        $beforeSnapshot = $originBatchId !== null
            ? $this->diffService->summarizeBatchQuestion($project, $originBatchId, $brief->question_item_key, $brief->target_question)
            : [
                'batch_id' => null,
                'question_set_version_id' => $brief->question_set_version_id,
                'config_version' => $brief->config_version,
                'engine_key' => $brief->engine_key,
                'qualified_count' => 0,
                'brand_mentioned' => null,
                'brand_answer_cited' => null,
                'answer_excerpt' => $brief->evidence_snapshot['answer_excerpt'] ?? null,
            ];

        $reasons = [];
        if ($brief->question_set_version_id === null || empty($afterSnapshot['question_set_version_id'])) {
            $reasons[] = '缺少固定问集版本标识，已单独分段展示，不直接计算同口径差值。';
        } elseif ((int) $brief->question_set_version_id !== (int) $afterSnapshot['question_set_version_id']) {
            $reasons[] = sprintf(
                '复测问集版本变化（#%d → #%d），已单独分段展示，不合并为同一趋势。',
                (int) $brief->question_set_version_id,
                (int) $afterSnapshot['question_set_version_id'],
            );
        }

        $origCfg = (string) ($brief->config_version ?? '');
        $afterCfg = (string) ($afterSnapshot['config_version'] ?? '');
        if ($origCfg === '' || $afterCfg === '') {
            $reasons[] = '缺少模型配置版本（config_version），已单独分段展示。';
        } elseif ($origCfg !== $afterCfg) {
            $reasons[] = sprintf('复测模型/配置版本变化（%s → %s），已单独分段展示。', $origCfg, $afterCfg);
        }

        $origEng = (string) ($brief->engine_key ?? '');
        $afterEng = (string) ($afterSnapshot['engine_key'] ?? '');
        if ($origEng !== '' && $afterEng !== '' && $origEng !== $afterEng) {
            $reasons[] = sprintf('复测引擎变化（%s → %s），已单独分段展示。', $origEng, $afterEng);
        }

        $comparable = $reasons === []
            && (int) ($beforeSnapshot['qualified_count'] ?? 0) > 0
            && (int) ($afterSnapshot['qualified_count'] ?? 0) > 0;

        if ($reasons === [] && ! $comparable) {
            $reasons[] = '基线或复测批次在该问题上缺少合格已完成回答，暂无法计算同口径变化。';
        }

        $deltaSummary = [
            'comparable' => $comparable,
            'mention_before' => $beforeSnapshot['brand_mentioned'] ?? null,
            'mention_after' => $afterSnapshot['brand_mentioned'] ?? null,
            'citation_before' => $beforeSnapshot['brand_answer_cited'] ?? null,
            'citation_after' => $afterSnapshot['brand_answer_cited'] ?? null,
            'mention_status_change' => $comparable
                ? $this->describeBooleanTransition((bool) $beforeSnapshot['brand_mentioned'], (bool) $afterSnapshot['brand_mentioned'])
                : 'incomparable_segmented',
            'citation_status_change' => $comparable
                ? $this->describeBooleanTransition((bool) $beforeSnapshot['brand_answer_cited'], (bool) $afterSnapshot['brand_answer_cited'])
                : 'incomparable_segmented',
            'causality_disclaimer' => MonitoringInsightDiffService::CAUSALITY_DISCLAIMER,
        ];

        $articleVersionAfter = isset($input['article_version_after']) && $input['article_version_after'] !== ''
            ? max(1, (int) $input['article_version_after'])
            : ($brief->target_article_version_after ?: $brief->targetArticle?->version);

        $contentPublishedAt = isset($input['content_published_at']) && trim((string) $input['content_published_at']) !== ''
            ? CarbonImmutable::parse(trim((string) $input['content_published_at']))
            : $brief->content_published_at;

        return DB::transaction(function () use (
            $project,
            $brief,
            $actorId,
            $originBatchId,
            $retestBatchId,
            $afterSnapshot,
            $comparable,
            $reasons,
            $articleVersionAfter,
            $contentPublishedAt,
            $beforeSnapshot,
            $deltaSummary,
        ): ProjectRemediationRetest {
            $retest = ProjectRemediationRetest::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'brief_id' => $brief->id,
                'created_by' => $actorId,
                'baseline_batch_id' => $originBatchId,
                'retest_batch_id' => $retestBatchId,
                'question_set_version_id' => $afterSnapshot['question_set_version_id'],
                'config_version' => $afterSnapshot['config_version'],
                'engine_key' => $afterSnapshot['engine_key'],
                'comparable' => $comparable,
                'comparability_note' => $comparable
                    ? '同问集版本与同模型配置版本复测；仅表示时间上同时变化，不证明改文单一因果。'
                    : implode(' ', $reasons),
                'article_version_after' => $articleVersionAfter ? (int) $articleVersionAfter : null,
                'content_published_at' => $contentPublishedAt,
                'before_snapshot' => $beforeSnapshot,
                'after_snapshot' => $afterSnapshot,
                'delta_summary' => $deltaSummary,
                'recorded_at' => CarbonImmutable::now(),
            ]);

            $briefUpdates = ['status' => ProjectRemediationBrief::STATUS_RETESTED];
            if ($articleVersionAfter) {
                $briefUpdates['target_article_version_after'] = (int) $articleVersionAfter;
            }
            if ($contentPublishedAt) {
                $briefUpdates['content_published_at'] = $contentPublishedAt;
            }
            $brief->update($briefUpdates);

            return $retest;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeBrief(ProjectRemediationBrief $brief): array
    {
        return [
            'id' => (int) $brief->id,
            'project_id' => (int) $brief->project_id,
            'source_type' => (string) $brief->source_type,
            'insight_type' => (string) $brief->insight_type,
            'insight_label' => self::insightTypeLabel((string) $brief->insight_type),
            'question_set_id' => $brief->question_set_id,
            'question_set_version_id' => $brief->question_set_version_id,
            'config_version' => $brief->config_version,
            'question_item_key' => $brief->question_item_key,
            'target_question' => (string) $brief->target_question,
            'baseline_batch_id' => $brief->baseline_batch_id,
            'current_batch_id' => $brief->current_batch_id,
            'engine_key' => $brief->engine_key,
            'fact_conflict_id' => $brief->fact_conflict_id,
            'evidence_snapshot' => $brief->evidence_snapshot ?? [],
            'title' => (string) $brief->title,
            'diagnosis_summary' => (string) $brief->diagnosis_summary,
            'facts_to_add' => array_values($brief->facts_to_add ?? []),
            'materials_to_reference' => array_values($brief->materials_to_reference ?? []),
            'target_sections' => $brief->target_sections,
            'optimization_goals' => (string) $brief->optimization_goals,
            'target_article_id' => $brief->target_article_id,
            'target_article' => $brief->targetArticle ? [
                'id' => (int) $brief->targetArticle->id,
                'title' => (string) $brief->targetArticle->title,
                'status' => (string) $brief->targetArticle->status,
                'version' => (int) ($brief->targetArticle->version ?? 1),
            ] : null,
            'target_article_version_before' => $brief->target_article_version_before,
            'target_article_version_after' => $brief->target_article_version_after,
            'readiness_delta' => $this->resolveBriefReadinessDelta($brief),
            'refiner_execution_id' => $brief->refiner_execution_id,
            'refiner_execution' => $brief->refinerExecution ? [
                'id' => (int) $brief->refinerExecution->id,
                'skill_id' => (string) $brief->refinerExecution->skill_id,
                'status' => (string) $brief->refinerExecution->status,
                'created_at' => $brief->refinerExecution->created_at?->toIso8601String(),
            ] : null,
            'published_url' => $brief->published_url,
            'content_published_at' => $brief->content_published_at?->toIso8601String(),
            'status' => (string) $brief->status,
            'status_label' => self::statusLabel((string) $brief->status),
            'confirmed_by' => $brief->confirmed_by,
            'confirmer_name' => $brief->confirmer ? (string) ($brief->confirmer->name ?: $brief->confirmer->email) : null,
            'confirmed_at' => $brief->confirmed_at?->toIso8601String(),
            'retests' => $brief->relationLoaded('retests')
                ? $brief->retests->map(fn (ProjectRemediationRetest $r) => $this->serializeRetest($r))->values()->all()
                : [],
            'created_at' => $brief->created_at?->toIso8601String(),
            'updated_at' => $brief->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeRetest(ProjectRemediationRetest $retest): array
    {
        return [
            'id' => (int) $retest->id,
            'brief_id' => (int) $retest->brief_id,
            'baseline_batch_id' => $retest->baseline_batch_id,
            'retest_batch_id' => (string) $retest->retest_batch_id,
            'question_set_version_id' => $retest->question_set_version_id,
            'config_version' => $retest->config_version,
            'engine_key' => $retest->engine_key,
            'comparable' => (bool) $retest->comparable,
            'comparability_note' => $retest->comparability_note,
            'article_version_after' => $retest->article_version_after,
            'content_published_at' => $retest->content_published_at?->toIso8601String(),
            'before_snapshot' => $retest->before_snapshot ?? [],
            'after_snapshot' => $retest->after_snapshot ?? [],
            'delta_summary' => $retest->delta_summary ?? [],
            'recorded_at' => $retest->recorded_at?->toIso8601String(),
        ];
    }

    public static function insightTypeLabel(string $type): string
    {
        return match ($type) {
            ProjectRemediationBrief::INSIGHT_MENTION_LOST => '品牌提及流失',
            ProjectRemediationBrief::INSIGHT_CITATION_LOST => '正文引用流失',
            ProjectRemediationBrief::INSIGHT_PERSISTENT_GAP => '品牌覆盖缺失',
            ProjectRemediationBrief::INSIGHT_HALLUCINATION => '品牌事实幻觉冲突',
            ProjectRemediationBrief::INSIGHT_PUBLICATION_DRIFT => '发布页可抓取/事实漂移',
            default => '人工带证据纠偏',
        };
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            ProjectRemediationBrief::STATUS_CONFIRMED => '已确认待改文',
            ProjectRemediationBrief::STATUS_IN_REFINEMENT => '翻新修订中',
            ProjectRemediationBrief::STATUS_READY_FOR_RETEST => '内容已改待复测',
            ProjectRemediationBrief::STATUS_RETESTED => '已完成复测对照',
            ProjectRemediationBrief::STATUS_CLOSED => '已归档关闭',
            default => '待人工确认（草稿）',
        };
    }

    /**
     * @param  array<string, mixed>  $rawEvidence
     * @return array<string, mixed>
     */
    private function resolveAndValidateEvidence(
        Project $project,
        string $sourceType,
        ?string $baselineBatchId,
        ?string $currentBatchId,
        ?string $questionItemKey,
        string $targetQuestion,
        ?int $factConflictId,
        array $rawEvidence,
    ): array {
        if ($sourceType === ProjectRemediationBrief::SOURCE_PUBLICATION_DRIFT) {
            $checkId = (int) ($rawEvidence['publication_check_id'] ?? 0);
            if ($checkId <= 0 || ! Schema::hasTable('project_publication_checks')) {
                throw ValidationException::withMessages(['evidence_snapshot' => '所选发布复核快照不存在。']);
            }
            $row = DB::table('project_publication_checks')
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->where('id', $checkId)
                ->first();
            if (! $row) {
                throw ValidationException::withMessages(['evidence_snapshot' => '所选发布复核快照不存在或不属于当前项目。']);
            }
            $diffSummary = is_string($row->diff_summary)
                ? (json_decode($row->diff_summary, true) ?: [])
                : (is_array($row->diff_summary) ? $row->diff_summary : []);
            $factFindings = is_string($row->fact_drift_findings)
                ? (json_decode($row->fact_drift_findings, true) ?: [])
                : (is_array($row->fact_drift_findings) ? $row->fact_drift_findings : []);
            $safeUrls = $this->normalizeHttpUrlList(array_filter([
                (string) ($row->final_url ?: $row->requested_url),
            ]));

            return [
                'evidence_kind' => 'publication_drift',
                'publication_check_id' => (int) $row->id,
                'source_type' => (string) $row->source_type,
                'source_id' => (int) $row->source_id,
                'check_status' => (string) $row->check_status,
                'http_status' => $row->http_status !== null ? (int) $row->http_status : null,
                'checked_at' => (string) $row->checked_at,
                'final_url' => $safeUrls[0] ?? null,
                'source_urls' => $safeUrls,
                'has_noindex' => (bool) $row->has_noindex,
                'canonical_status' => (string) $row->canonical_status,
                'canonical_url' => $row->canonical_url,
                'page_title' => $row->page_title,
                'diff_summary' => $diffSummary,
                'fact_drift_findings' => $factFindings,
                'answer_excerpt' => $row->content_excerpt ? mb_substr((string) $row->content_excerpt, 0, 500, 'UTF-8') : null,
                'target_question' => sprintf('已发布页复核：%s', $row->page_title ?: ($safeUrls[0] ?? ('#'.$row->id))),
                'default_diagnosis' => sprintf(
                    '发布后只读复核（#%d，%s）检出页面状态 %s，需人工确认并修订对应公开页面或文章版本。',
                    (int) $row->id,
                    (string) $row->checked_at,
                    (string) $row->check_status,
                ),
            ];
        }

        if ($sourceType === ProjectRemediationBrief::SOURCE_FACT_CONFLICT) {
            if ($factConflictId === null || ! Schema::hasTable('project_fact_conflicts')) {
                throw ValidationException::withMessages(['fact_conflict_id' => '所选 GEO-05 幻觉冲突卡不存在。']);
            }
            $row = DB::table('project_fact_conflicts')
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->where('id', $factConflictId)
                ->first();
            if (! $row) {
                throw ValidationException::withMessages(['fact_conflict_id' => '所选幻觉冲突卡不存在或不属于当前项目。']);
            }
            if (in_array((string) ($row->human_status ?? ''), ['false_positive', 'resolved'], true)) {
                throw ValidationException::withMessages(['fact_conflict_id' => '该冲突已人工裁决为规则误报或已解决，无需转为纠偏简报。']);
            }
            $run = $row->visibility_run_id
                ? AiVisibilityRun::query()
                    ->where('tenant_id', $project->tenant_id)
                    ->where('project_id', $project->id)
                    ->find($row->visibility_run_id)
                : null;
            $factSnap = is_string($row->expected_fact_snapshot)
                ? (json_decode($row->expected_fact_snapshot, true) ?: [])
                : (is_array($row->expected_fact_snapshot) ? $row->expected_fact_snapshot : []);

            return [
                'evidence_kind' => 'fact_conflict',
                'fact_conflict_id' => (int) $row->id,
                'fact_version_number' => (int) $row->fact_version_number,
                'rule_code' => (string) $row->rule_code,
                'observed_claim' => $row->observed_claim,
                'answer_excerpt' => $row->answer_excerpt,
                'expected_fact_snapshot' => $factSnap,
                'run_ids' => $run ? [(int) $run->id] : [],
                'question_set_id' => $run?->question_set_id,
                'question_set_version_id' => $run?->question_set_version_id,
                'config_version' => $run?->config_version,
                'engine_key' => $run?->engine_key,
                'target_question' => $run?->question ?: $targetQuestion,
                'default_diagnosis' => (string) ($row->remediation_suggestion ?: '基于已确认品牌事实卡冲突生成的待审纠偏简报。'),
            ];
        }

        if (in_array($sourceType, [ProjectRemediationBrief::SOURCE_PERIOD_DIFF, ProjectRemediationBrief::SOURCE_SINGLE_RUN_GAP], true)) {
            if ($currentBatchId === null) {
                throw ValidationException::withMessages(['current_batch_id' => '基于监测差异创建简报必须提供当前监测批次 ID。']);
            }
            $curSummary = $this->diffService->summarizeBatchQuestion($project, $currentBatchId, $questionItemKey, $targetQuestion);
            if ((int) ($curSummary['qualified_count'] ?? 0) === 0) {
                throw ValidationException::withMessages(['current_batch_id' => '所选批次在该问题上没有合格已完成回答，无法作为有效证据。']);
            }
            $baseSummary = null;
            if ($sourceType === ProjectRemediationBrief::SOURCE_PERIOD_DIFF) {
                if ($baselineBatchId === null) {
                    throw ValidationException::withMessages(['baseline_batch_id' => '两期对比来源必须提供基线批次 ID。']);
                }
                $baseSummary = $this->diffService->summarizeBatchQuestion($project, $baselineBatchId, $questionItemKey, $targetQuestion);
                if ((int) ($baseSummary['qualified_count'] ?? 0) === 0) {
                    throw ValidationException::withMessages(['baseline_batch_id' => '基线批次在该问题上没有合格已完成回答。']);
                }
                [$comparable, $reasons] = $this->diffService->checkBatchComparability($baseSummary, $curSummary);
                if (! $comparable) {
                    throw ValidationException::withMessages(['baseline_batch_id' => implode(' ', $reasons)]);
                }
            }

            return [
                'evidence_kind' => $sourceType,
                'question_set_id' => $curSummary['question_set_id'],
                'question_set_version_id' => $curSummary['question_set_version_id'],
                'config_version' => $curSummary['config_version'],
                'engine_key' => $curSummary['engine_key'],
                'baseline_evidence' => $baseSummary,
                'current_evidence' => $curSummary,
                'run_ids' => array_values(array_unique(array_merge(
                    $baseSummary['run_ids'] ?? [],
                    $curSummary['run_ids'] ?? [],
                ))),
                'answer_excerpt' => $curSummary['answer_excerpt'] ?? null,
                'source_urls' => $curSummary['source_urls'] ?? [],
            ];
        }

        // manual_with_evidence：必须绑定本项目真实 run_id 或显式原文摘录+来源链接，拒绝空口判断。
        $verifiedRunIds = [];
        foreach (($rawEvidence['run_ids'] ?? []) as $rid) {
            $id = (int) $rid;
            if ($id > 0) {
                $exists = AiVisibilityRun::query()
                    ->where('tenant_id', $project->tenant_id)
                    ->where('project_id', $project->id)
                    ->whereKey($id)
                    ->exists();
                if (! $exists) {
                    throw ValidationException::withMessages(['evidence_snapshot' => '引用的监测运行记录不属于当前项目。']);
                }
                $verifiedRunIds[] = $id;
            }
        }

        $excerpt = trim((string) ($rawEvidence['answer_excerpt'] ?? ''));
        $urls = $this->normalizeHttpUrlList($rawEvidence['source_urls'] ?? []);

        if ($verifiedRunIds === [] && ($excerpt === '' || $urls === [])) {
            throw ValidationException::withMessages([
                'evidence_snapshot' => '没有可核验证据的判断不能创建待审纠偏简报：请关联本项目监测运行或同时提供回答摘录与公开来源 URL。',
            ]);
        }

        return [
            'evidence_kind' => 'manual_with_evidence',
            'run_ids' => array_values(array_unique($verifiedRunIds)),
            'answer_excerpt' => $excerpt !== '' ? mb_substr($excerpt, 0, 1000, 'UTF-8') : null,
            'source_urls' => $urls,
        ];
    }

    /**
     * @return list<string>
     */
    private function suggestApprovedFacts(Project $project): array
    {
        if (! Schema::hasTable('project_brand_fact_cards')) {
            return [];
        }
        $today = CarbonImmutable::now()->format('Y-m-d');
        $rows = DB::table('project_brand_fact_cards')
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('review_status', 'approved')
            ->where('evidence_tier', '!=', 'none')
            ->where(static function ($q) use ($today): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>=', $today);
            })
            ->orderByDesc('updated_at')
            ->limit(6)
            ->get(['subject', 'predicate', 'fact_value', 'unit', 'version_number']);

        $out = [];
        foreach ($rows as $row) {
            $unit = $row->unit ? ' '.$row->unit : '';
            $out[] = sprintf('%s · %s：%s%s（事实卡 v%d）', $row->subject, $row->predicate, $row->fact_value, $unit, (int) $row->version_number);
        }

        return $out;
    }

    /**
     * @param  list<string>  $facts
     */
    private function buildDefaultOptimizationGoals(
        string $question,
        string $diagnosis,
        array $facts,
        ?string $targetSections,
    ): string {
        $lines = [
            '针对 AI 搜索问题：'.$question,
            '证据诊断：'.$diagnosis,
        ];
        if ($targetSections !== null) {
            $lines[] = '重点修改段落/页面：'.$targetSections;
        }
        if ($facts !== []) {
            $lines[] = '需准确核实并补充的已审批品牌事实：';
            foreach ($facts as $fact) {
                $lines[] = '- '.$fact;
            }
        }
        $lines[] = '边界要求：仅基于已核实资料改写，不夸大效果，改后由人工审校确认后再决定是否公开发布。';

        return implode("\n", $lines);
    }

    private function describeBooleanTransition(bool $before, bool $after): string
    {
        if (! $before && $after) {
            return 'gained';
        }
        if ($before && ! $after) {
            return 'lost';
        }
        if ($before && $after) {
            return 'retained';
        }

        return 'still_absent';
    }

    /**
     * 当翻新简报绑定目标文章且存在 version_before 版本快照时，零模型费计算前后 GEO 就绪度变化；
     * 若缺失历史版本快照则安全返回 null，不抛错、不改变既有简报字段。
     *
     * @return array<string, mixed>|null
     */
    private function resolveBriefReadinessDelta(ProjectRemediationBrief $brief): ?array
    {
        $articleId = (int) ($brief->target_article_id ?? 0);
        $versionBefore = (int) ($brief->target_article_version_before ?? 0);
        if ($articleId <= 0 || $versionBefore <= 0 || ! Schema::hasTable('article_versions')) {
            return null;
        }

        $beforeSnapshot = ArticleVersion::query()
            ->where('tenant_id', $brief->tenant_id)
            ->where('article_id', $articleId)
            ->where('version', $versionBefore)
            ->orderByDesc('id')
            ->first();

        if (! $beforeSnapshot) {
            return null;
        }

        $versionAfterTarget = $brief->target_article_version_after !== null
            ? (int) $brief->target_article_version_after
            : null;

        $afterInput = null;
        $resolvedVersionAfter = null;

        if ($versionAfterTarget !== null && $versionAfterTarget > 0) {
            $afterSnapshot = ArticleVersion::query()
                ->where('tenant_id', $brief->tenant_id)
                ->where('article_id', $articleId)
                ->where('version', $versionAfterTarget)
                ->orderByDesc('id')
                ->first();

            if ($afterSnapshot) {
                $resolvedVersionAfter = (int) $afterSnapshot->version;
                $afterInput = [
                    'content' => (string) ($afterSnapshot->body_markdown ?? ''),
                    'options' => [
                        'format' => 'markdown',
                        'title' => $afterSnapshot->title,
                        'seo_title' => $afterSnapshot->seo_title,
                        'seo_description' => $afterSnapshot->seo_description,
                        'canonical_url' => $afterSnapshot->canonical_url,
                    ],
                ];
            }
        }

        if ($afterInput === null) {
            $article = Article::query()
                ->where('tenant_id', $brief->tenant_id)
                ->where('project_id', $brief->project_id)
                ->whereKey($articleId)
                ->first();

            if (! $article) {
                return null;
            }

            $resolvedVersionAfter = (int) ($article->version ?? 1);
            $afterInput = [
                'content' => (string) ($article->body_markdown ?? ''),
                'options' => [
                    'format' => 'markdown',
                    'title' => $article->title,
                    'seo_title' => $article->seo_title,
                    'seo_description' => $article->seo_description,
                    'canonical_url' => $article->canonical_url,
                ],
            ];
        }

        $beforeInput = [
            'content' => (string) ($beforeSnapshot->body_markdown ?? ''),
            'options' => [
                'format' => 'markdown',
                'title' => $beforeSnapshot->title,
                'seo_title' => $beforeSnapshot->seo_title,
                'seo_description' => $beforeSnapshot->seo_description,
                'canonical_url' => $beforeSnapshot->canonical_url,
            ],
        ];

        $compared = $this->readinessAnalyzer->compare($beforeInput, $afterInput);

        return [
            'version_before' => (int) $beforeSnapshot->version,
            'version_after' => $resolvedVersionAfter,
            'score_before' => (int) $compared['before']['overall_score'],
            'score_after' => (int) $compared['after']['overall_score'],
            'grade_before' => (string) $compared['before']['grade'],
            'grade_after' => (string) $compared['after']['grade'],
            'overall_score_delta' => (int) $compared['delta']['overall_score'],
            'direct_ready_rate_pct_delta' => (float) $compared['delta']['direct_ready_rate_pct'],
            'evidence_blocks_delta' => (int) $compared['delta']['evidence_blocks']['completed_count_delta'],
            'newly_completed_blocks' => $compared['delta']['evidence_blocks']['newly_completed'],
            'issues_resolved' => $compared['delta']['issues_resolved'],
            'issues_resolved_count' => (int) $compared['delta']['issues_resolved_count'],
            'dimensions_delta' => $compared['delta']['dimensions'],
        ];
    }

    private function resolveProjectArticle(Project $project, int $articleId): Article
    {
        $article = Article::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereKey($articleId)
            ->first();

        if (! $article) {
            throw ValidationException::withMessages(['target_article_id' => '所选文章不存在或不属于当前项目。']);
        }

        return $article;
    }

    private function resolveProjectRefinerExecution(Project $project, int $executionId): SkillExecution
    {
        $execution = SkillExecution::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('skill_id', 'yao-geo-content-refiner')
            ->whereKey($executionId)
            ->first();

        if (! $execution) {
            throw ValidationException::withMessages(['refiner_execution_id' => '所选内容翻新执行记录不存在、不属于当前项目或非内容优化技能。']);
        }

        return $execution;
    }

    /**
     * @param  mixed  $raw
     * @return list<string>
     */
    private function normalizeStringList(mixed $raw, int $maxItems, int $maxLength): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[\r\n]+/u', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            $text = trim((string) $item);
            if ($text === '') {
                continue;
            }
            $out[] = mb_substr($text, 0, $maxLength, 'UTF-8');
            if (count($out) >= $maxItems) {
                break;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param  mixed  $raw
     * @return list<string>
     */
    private function normalizeHttpUrlList(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[\r\n]+/u', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            $url = $this->normalizeHttpUrl((string) $item, 'materials_to_reference');
            if ($url !== null && ! in_array($url, $out, true)) {
                $out[] = $url;
                if (count($out) >= 20) {
                    break;
                }
            }
        }

        return $out;
    }

    private function normalizeHttpUrl(?string $raw, string $field): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F\s]/', $trimmed) === 1) {
            throw ValidationException::withMessages([$field => '链接不能包含空格或控制字符。']);
        }
        $parts = parse_url($trimmed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw ValidationException::withMessages([$field => '链接必须是有效的公开 http(s) URL，且不能包含内嵌凭据。']);
        }

        return $trimmed;
    }

    private function assertTenantOwnership(Project $project): void
    {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }
    }

    private function assertBriefBelongsToProject(Project $project, ProjectRemediationBrief $brief): void
    {
        $this->assertTenantOwnership($project);
        if ((int) $brief->tenant_id !== (int) $project->tenant_id || (int) $brief->project_id !== (int) $project->id) {
            abort(404);
        }
    }
}
