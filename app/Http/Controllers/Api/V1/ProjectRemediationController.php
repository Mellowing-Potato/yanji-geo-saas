<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectRemediationBrief;
use App\Services\Geo\Remediation\ContentRemediationBriefService;
use App\Services\Geo\Remediation\MonitoringInsightDiffService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GEO-03：趋势纠偏 / 内容翻新闭环控制器。
 *
 * 安全契约：
 * - 全部端点按 TenantContext::id() + project_id 双层收口，跨租户/跨项目返回 404；
 * - 全部响应附带 Cache-Control: no-store, private、X-Content-Type-Options: nosniff、X-Robots-Tag: noindex, nofollow；
 * - 全程 0 次自动模型调用、绝不自动公开发布文章。
 */
class ProjectRemediationController extends Controller
{
    public function __construct(
        private readonly MonitoringInsightDiffService $diffService,
        private readonly ContentRemediationBriefService $briefService,
    ) {}

    /**
     * GET /api/v1/projects/{projectId}/remediation/diff
     */
    public function diff(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $baseline = is_string($request->query('baseline_batch_id')) ? trim((string) $request->query('baseline_batch_id')) : null;
        $current = is_string($request->query('current_batch_id')) ? trim((string) $request->query('current_batch_id')) : null;

        return $this->withPrivateHeaders(
            response()->json($this->diffService->inspect($project, $baseline, $current)),
        );
    }

    /**
     * GET /api/v1/projects/{projectId}/remediation/briefs
     */
    public function indexBriefs(int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        return $this->withPrivateHeaders(
            response()->json($this->briefService->listForProject($project)),
        );
    }

    /**
     * POST /api/v1/projects/{projectId}/remediation/briefs
     */
    public function storeBrief(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        $validated = $request->validate([
            'source_type' => 'required|string|in:'.implode(',', ProjectRemediationBrief::SOURCE_TYPES),
            'insight_type' => 'required|string|in:'.implode(',', ProjectRemediationBrief::INSIGHT_TYPES),
            'question_set_id' => 'nullable|integer|min:1',
            'question_set_version_id' => 'nullable|integer|min:1',
            'config_version' => 'nullable|string|max:120',
            'question_item_key' => 'nullable|string|max:120',
            'target_question' => 'nullable|string|max:1000',
            'baseline_batch_id' => 'nullable|string|max:120',
            'current_batch_id' => 'nullable|string|max:120',
            'engine_key' => 'nullable|string|max:64',
            'fact_conflict_id' => 'nullable|integer|min:1',
            'evidence_snapshot' => 'nullable|array',
            'title' => 'nullable|string|max:200',
            'diagnosis_summary' => 'nullable|string|max:4000',
            'facts_to_add' => 'nullable',
            'materials_to_reference' => 'nullable',
            'target_sections' => 'nullable|string|max:2000',
            'optimization_goals' => 'nullable|string|max:4000',
            'target_article_id' => 'nullable|integer|min:1',
        ]);

        $brief = $this->briefService->create($project, $validated, $request->user()?->id);

        return $this->withPrivateHeaders(
            response()->json([
                'message' => '已生成待审纠偏/翻新简报（未触发模型调用，也不会自动公开发布）。',
                'data' => $this->briefService->serializeBrief($brief),
            ], 201),
        );
    }

    /**
     * PATCH /api/v1/projects/{projectId}/remediation/briefs/{briefId}
     */
    public function updateBrief(Request $request, int $projectId, int $briefId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $brief = $this->resolveProjectBrief($project, $briefId);

        $validated = $request->validate([
            'title' => 'sometimes|string|max:200',
            'diagnosis_summary' => 'sometimes|string|max:4000',
            'facts_to_add' => 'nullable',
            'materials_to_reference' => 'nullable',
            'target_sections' => 'nullable|string|max:2000',
            'optimization_goals' => 'sometimes|string|max:4000',
            'target_article_id' => 'nullable|integer|min:1',
            'target_article_version_after' => 'nullable|integer|min:1',
            'refiner_execution_id' => 'nullable|integer|min:1',
            'published_url' => 'nullable|string|max:2000',
            'content_published_at' => 'nullable|date',
        ]);

        $updated = $this->briefService->update($project, $brief, $validated);

        return $this->withPrivateHeaders(
            response()->json([
                'message' => '已更新纠偏简报与关联内容版本信息。',
                'data' => $this->briefService->serializeBrief($updated),
            ]),
        );
    }

    /**
     * POST /api/v1/projects/{projectId}/remediation/briefs/{briefId}/confirm
     */
    public function confirmBrief(Request $request, int $projectId, int $briefId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $brief = $this->resolveProjectBrief($project, $briefId);

        $validated = $request->validate([
            'action' => 'required|string|in:confirm,mark_in_refinement,mark_ready_for_retest,close,reopen_draft',
        ]);

        $actorId = (int) ($request->user()?->id ?? 0);
        $updated = $this->briefService->transitionStatus($project, $brief, $validated['action'], $actorId);

        return $this->withPrivateHeaders(
            response()->json([
                'message' => '已更新简报确认状态。',
                'data' => $this->briefService->serializeBrief($updated),
            ]),
        );
    }

    /**
     * DELETE /api/v1/projects/{projectId}/remediation/briefs/{briefId}
     */
    public function destroyBrief(int $projectId, int $briefId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $brief = $this->resolveProjectBrief($project, $briefId);

        $this->briefService->delete($project, $brief);

        return $this->withPrivateHeaders(
            response()->json(['message' => '已删除该纠偏简报。']),
        );
    }

    /**
     * POST /api/v1/projects/{projectId}/remediation/briefs/{briefId}/retests
     */
    public function storeRetest(Request $request, int $projectId, int $briefId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $brief = $this->resolveProjectBrief($project, $briefId);

        $validated = $request->validate([
            'retest_batch_id' => 'required|string|max:120',
            'article_version_after' => 'nullable|integer|min:1',
            'content_published_at' => 'nullable|date',
        ]);

        $retest = $this->briefService->recordRetest($project, $brief, $validated, $request->user()?->id);

        return $this->withPrivateHeaders(
            response()->json([
                'message' => $retest->comparable
                    ? '已冻结同口径复测对照快照（仅反映时间上同时变化，不证明单一因果）。'
                    : '已记录复测对照，但检测到问集或模型配置变化，已单独分段展示。',
                'data' => $this->briefService->serializeRetest($retest),
            ], 201),
        );
    }

    private function resolveCurrentTenantProject(int $projectId): Project
    {
        $tenantId = TenantContext::id();
        if ($tenantId === null) {
            abort(404);
        }

        return Project::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($projectId)
            ->firstOrFail();
    }

    private function resolveProjectBrief(Project $project, int $briefId): ProjectRemediationBrief
    {
        return ProjectRemediationBrief::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereKey($briefId)
            ->firstOrFail();
    }

    private function withPrivateHeaders(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
