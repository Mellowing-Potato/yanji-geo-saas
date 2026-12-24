<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\Project;
use App\Models\SkillExecution;
use App\Services\Geo\AiVisibility\AiVisibilityConfigurationResolver;
use App\Services\Geo\AiVisibility\AiVisibilityQuestionSetService;
use App\Services\Geo\AiVisibility\AiVisibilityQuestionSetTableCodec;
use App\Services\Reports\ExportFilename;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * GEO-07：项目固定问集与不可变版本管理接口。
 */
class AiVisibilityQuestionSetController extends Controller
{
    public function __construct(
        private readonly AiVisibilityQuestionSetService $service,
        private readonly AiVisibilityConfigurationResolver $config,
        private readonly AiVisibilityQuestionSetTableCodec $tableCodec,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->assertEnabled();

        $validated = $request->validate([
            'project_id' => ['required', 'integer', 'min:1'],
        ]);

        $project = Project::query()->whereKey($validated['project_id'])->first();
        if (! $project) {
            throw ValidationException::withMessages([
                'project_id' => 'The selected project_id is invalid.',
            ]);
        }

        $sets = AiVisibilityQuestionSet::query()
            ->with(['currentVersion.items', 'versions'])
            ->where('project_id', $project->id)
            ->where('status', AiVisibilityQuestionSet::STATUS_ACTIVE)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        $intentExecutions = SkillExecution::query()
            ->where('project_id', $project->id)
            ->where('skill_id', 'yao-geo-intent-miner')
            ->whereIn('status', ['completed', 'failed'])
            ->orderByDesc('id')
            ->limit(15)
            ->get(['id', 'skill_name', 'status', 'output_data', 'created_at'])
            ->map(function (SkillExecution $exec): ?array {
                $hint = $this->service->countIntentQuestionsHint($exec);
                if ($exec->status === 'failed' && ($hint === null || $hint <= 0)) {
                    return null;
                }

                return [
                    'id' => $exec->id,
                    'skill_name' => $exec->skill_name ?: 'AI 搜索意图挖掘',
                    'status' => (string) $exec->status,
                    'is_draft' => $exec->status !== 'completed',
                    'created_at' => optional($exec->created_at)->toIso8601String(),
                    'question_count_hint' => $hint,
                ];
            })
            ->filter()
            ->take(10)
            ->values()
            ->all();

        return response()->json([
            'data' => $sets->map(fn (AiVisibilityQuestionSet $set): array => $this->serializeSet($set, includeVersionItems: false))->values()->all(),
            'intent_executions' => $intentExecutions,
            'limits' => [
                'max_questions' => $this->config->maxCohortQuestions(),
                'default_sample_count' => AiVisibilityQuestionSet::DEFAULT_SAMPLE_COUNT,
                'max_sample_count' => $this->config->maxSampleCount(),
            ],
            'current_config_preview' => $this->config->currentConfigPreview(),
        ]);
    }

    public function show(Request $request, int $questionSetId): JsonResponse
    {
        $this->assertEnabled();

        $set = AiVisibilityQuestionSet::query()
            ->with(['currentVersion.items', 'versions.items'])
            ->findOrFail($questionSetId);

        if ($request->filled('project_id') && (int) $request->query('project_id') !== (int) $set->project_id) {
            abort(404);
        }

        return response()->json([
            'data' => $this->serializeSet($set, includeVersionItems: true),
            'current_config_preview' => $this->config->currentConfigPreview($set->locale),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertEnabled();

        $maxQuestions = $this->config->maxCohortQuestions();
        $validated = $request->validate([
            'project_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'locale' => ['nullable', 'string', 'max:20'],
            'change_summary' => ['nullable', 'string', 'max:255'],
            'confirmed' => ['required', 'accepted'],
            'items' => ['required', 'array', 'min:1', 'max:'.$maxQuestions],
            'items.*' => ['required', 'array'],
        ]);

        $project = Project::query()->whereKey($validated['project_id'])->first();
        if (! $project) {
            throw ValidationException::withMessages([
                'project_id' => 'The selected project_id is invalid.',
            ]);
        }

        if (trim($validated['name']) === '') {
            throw ValidationException::withMessages([
                'name' => '固定问集名称不能为空。',
            ]);
        }

        $created = $this->service->create(
            project: $project,
            userId: (int) $request->user()->id,
            data: $validated,
        );

        $fresh = AiVisibilityQuestionSet::query()
            ->with(['currentVersion.items', 'versions'])
            ->findOrFail($created['question_set']->id);

        return response()->json([
            'message' => '固定问集已保存为不可变版本 v1。',
            'version_created' => true,
            'data' => $this->serializeSet($fresh, includeVersionItems: false),
        ], 201);
    }

    public function update(Request $request, int $questionSetId): JsonResponse
    {
        $this->assertEnabled();

        $set = AiVisibilityQuestionSet::query()->findOrFail($questionSetId);

        $maxQuestions = $this->config->maxCohortQuestions();
        $validated = $request->validate([
            'project_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'locale' => ['nullable', 'string', 'max:20'],
            'change_summary' => ['nullable', 'string', 'max:255'],
            'confirmed' => ['required', 'accepted'],
            'items' => ['required', 'array', 'min:1', 'max:'.$maxQuestions],
            'items.*' => ['required', 'array'],
        ]);

        if (isset($validated['project_id']) && (int) $validated['project_id'] !== (int) $set->project_id) {
            throw ValidationException::withMessages([
                'project_id' => '固定问集不属于所选项目，禁止跨项目修改。',
            ]);
        }

        if (array_key_exists('name', $validated) && trim((string) $validated['name']) === '') {
            throw ValidationException::withMessages([
                'name' => '固定问集名称不能为空。',
            ]);
        }

        $updated = $this->service->update(
            questionSet: $set,
            userId: (int) $request->user()->id,
            data: $validated,
        );

        $fresh = AiVisibilityQuestionSet::query()
            ->with(['currentVersion.items', 'versions'])
            ->findOrFail($updated['question_set']->id);

        $versionNumber = $updated['version']->version_number;

        return response()->json([
            'message' => $updated['version_created']
                ? '已生成新的不可变问集版本 v'.$versionNumber.'，历史版本保持不变。'
                : '问项内容未变化，保留当前版本 v'.$versionNumber.'。',
            'version_created' => $updated['version_created'],
            'data' => $this->serializeSet($fresh, includeVersionItems: false),
        ]);
    }

    /**
     * GET /api/v1/visibility/question-sets/template — 下载固定问集 CSV 导入模板。
     */
    public function template(): Response
    {
        $this->assertEnabled();

        $filename = ExportFilename::prefixed('question-set-template', 'csv');

        return response($this->tableCodec->templateCsv(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /**
     * POST /api/v1/visibility/question-sets/import-preview — 零写库解析 CSV/XLSX 问集草稿，需人工核对后保存。
     */
    public function importPreview(Request $request): JsonResponse
    {
        $this->assertEnabled();

        $validated = $request->validate([
            'project_id' => ['nullable', 'integer', 'min:1'],
            'file' => ['nullable', 'file', 'max:5120', 'required_without:csv_text'],
            'csv_text' => ['nullable', 'string', 'max:500000', 'required_without:file'],
        ]);

        $brandTerms = [];
        if (! empty($validated['project_id'])) {
            $project = Project::query()->whereKey((int) $validated['project_id'])->first();
            if (! $project) {
                throw ValidationException::withMessages([
                    'project_id' => 'The selected project_id is invalid.',
                ]);
            }
            $brandTerms = $this->service->brandTerms($project);
        }

        $maxQuestions = $this->config->maxCohortQuestions();

        if ($request->hasFile('file')) {
            $uploaded = $request->file('file');
            $parsed = $this->tableCodec->parseFile(
                $uploaded->getRealPath(),
                (string) $uploaded->getClientOriginalName(),
                $maxQuestions,
                $brandTerms,
            );
        } else {
            $parsed = $this->tableCodec->parseCsvText((string) ($validated['csv_text'] ?? ''), $maxQuestions, $brandTerms);
        }

        return response()->json([
            'message' => '已解析 '.count($parsed['items']).' 条候选监测问题，请人工核对品牌词标记与意图分层后再保存问集。',
            'data' => [
                'items' => $parsed['items'],
                'brand_auto_detected' => (bool) ($parsed['brand_auto_detected'] ?? false),
                'health' => $this->service->evaluateHealth($parsed['items'], AiVisibilityQuestionSet::DEFAULT_SAMPLE_COUNT),
                'warnings' => $parsed['warnings'],
                'skipped_count' => $parsed['skipped_count'],
                'total_rows' => $parsed['total_rows'],
                'max_questions' => $maxQuestions,
            ],
        ]);
    }

    /**
     * GET /api/v1/projects/{projectId}/visibility/question-sets/from-intent-execution/{executionId}
     * 只读抽取指定意图挖掘报告题库草稿（0 模型调用、0 写库）。
     */
    public function fromIntentExecution(int $projectId, int $executionId): JsonResponse
    {
        $this->assertEnabled();

        $project = Project::query()->whereKey($projectId)->firstOrFail();

        $execution = SkillExecution::query()
            ->where('project_id', $project->id)
            ->where('skill_id', 'yao-geo-intent-miner')
            ->whereKey($executionId)
            ->firstOrFail();

        if (! in_array($execution->status, ['completed', 'failed'], true)) {
            throw ValidationException::withMessages([
                'execution_id' => '所选意图挖掘报告尚未完成，暂无法抽取题库草稿。',
            ]);
        }

        $draft = $this->service->extractDraftFromIntentExecution($project, $execution);
        if ($execution->status === 'failed' && ($draft['items'] ?? []) === []) {
            throw ValidationException::withMessages([
                'execution_id' => '所选意图挖掘报告未能生成可抽取的题库内容，暂无法预填。',
            ]);
        }

        return response()->json([
            'incurs_charge' => false,
            'requires_user_confirmation' => true,
            'data' => $draft,
        ]);
    }

    /**
     * GET /api/v1/visibility/question-sets/{questionSetId}/export — 导出指定不可变问集版本为 CSV。
     */
    public function export(Request $request, int $questionSetId): Response
    {
        $this->assertEnabled();

        $set = AiVisibilityQuestionSet::query()
            ->with(['currentVersion.items', 'versions.items'])
            ->findOrFail($questionSetId);

        if ($request->filled('project_id') && (int) $request->query('project_id') !== (int) $set->project_id) {
            abort(404);
        }

        $versionId = (int) $request->query('version_id', 0);
        $version = $versionId > 0
            ? $set->versions->firstWhere('id', $versionId)
            : $set->currentVersion;

        if (! $version) {
            abort(404);
        }

        $filename = ExportFilename::prefixed('question-set-'.$set->id.'-v'.$version->version_number, 'csv');

        return response($this->tableCodec->exportVersionCsv($version), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function assertEnabled(): void
    {
        if (! $this->config->enabled()) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSet(AiVisibilityQuestionSet $set, bool $includeVersionItems): array
    {
        $currentVersion = $set->currentVersion;

        return [
            'id' => $set->id,
            'project_id' => $set->project_id,
            'name' => $set->name,
            'description' => $set->description,
            'locale' => $set->locale,
            'status' => $set->status,
            'current_version_id' => $set->current_version_id,
            'latest_version_number' => $set->latest_version_number,
            'created_at' => optional($set->created_at)->toIso8601String(),
            'updated_at' => optional($set->updated_at)->toIso8601String(),
            'current_version' => $currentVersion ? $this->serializeVersion($currentVersion, includeItems: true) : null,
            'versions' => $set->versions
                ->map(fn (AiVisibilityQuestionSetVersion $v): array => $this->serializeVersion($v, includeItems: $includeVersionItems))
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeVersion(AiVisibilityQuestionSetVersion $version, bool $includeItems): array
    {
        $data = [
            'id' => $version->id,
            'question_set_id' => $version->question_set_id,
            'version_number' => $version->version_number,
            'locale' => $version->locale,
            'question_count' => $version->question_count,
            'branded_count' => $version->branded_count,
            'unbranded_count' => $version->unbranded_count,
            'content_hash' => $version->content_hash,
            'change_summary' => $version->change_summary,
            'health' => $this->service->evaluateVersionHealth($version, AiVisibilityQuestionSet::DEFAULT_SAMPLE_COUNT),
            'created_at' => optional($version->created_at)->toIso8601String(),
        ];

        if ($includeItems && $version->relationLoaded('items')) {
            $data['items'] = $version->items
                ->map(fn (AiVisibilityQuestionSetItem $item): array => [
                    'id' => $item->id,
                    'sort_order' => $item->sort_order,
                    'item_key' => $item->item_key,
                    'question' => $item->question,
                    'is_branded' => (bool) $item->is_branded,
                    'brand_type' => $item->brandType(),
                    'intent_tier' => $item->intent_tier,
                    'priority' => $item->priority,
                    'source_cluster' => $item->source_cluster,
                ])
                ->values()
                ->all();
        }

        return $data;
    }
}
