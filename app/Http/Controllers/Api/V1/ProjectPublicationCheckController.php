<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectPublicationCheck;
use App\Services\Geo\PublicationCheck\ProjectExternalPublicLinkService;
use App\Services\Geo\PublicationCheck\PublicationCheckBlockedException;
use App\Services\Geo\PublicationCheck\PublicationCitationTrackerService;
use App\Services\Geo\PublicationCheck\PublicationDriftCheckService;
use App\Services\Geo\Remediation\ContentRemediationBriefService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GEO-08：发布后可抓取与事实漂移复核 API 控制器。
 *
 * 边界：
 *  - 全部接口严格按 TenantContext::id() + project_id 双重隔离，跨租户/跨项目一律返回 404；
 *  - 草稿 URL 与私网/重定向内网/超体积地址返回 422 且不落库伪造通过；
 *  - 401/403/429 与登录/验证码页诚实落库为 unverifiable_blocked，绝不误判为内容消失；
 *  - 全部响应附带私有防缓存与禁止索引响应头。
 */
class ProjectPublicationCheckController extends Controller
{
    public function __construct(
        private readonly PublicationDriftCheckService $checkService,
        private readonly ContentRemediationBriefService $briefService,
        private readonly PublicationCitationTrackerService $backlinkTracker,
        private readonly ProjectExternalPublicLinkService $externalLinks = new ProjectExternalPublicLinkService,
    ) {}

    public function backlinks(int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        return $this->withPrivateHeaders(response()->json(
            $this->backlinkTracker->summarizeBacklinks($project),
        ));
    }

    public function batchImportExternalLinks(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        $validated = $request->validate([
            'lines' => 'nullable|string|max:60000',
            'entries' => 'nullable|array|max:'.ProjectExternalPublicLinkService::MAX_BATCH_SIZE,
            'entries.*.url' => 'required_with:entries|string|max:2000',
            'entries.*.title' => 'nullable|string|max:160',
            'entries.*.published_at' => 'nullable|string|max:40',
            'default_published_at' => 'nullable|string|max:40',
        ]);

        $input = isset($validated['entries']) && is_array($validated['entries'])
            ? $validated['entries']
            : (string) ($validated['lines'] ?? '');

        $result = $this->externalLinks->batchImport(
            project: $project,
            userId: (int) ($request->user()?->id ?? 0),
            input: $input,
            defaultPublishedAt: is_string($validated['default_published_at'] ?? null) ? $validated['default_published_at'] : null,
        );

        $msg = sprintf(
            '已登记 %d 条公开链接（重复跳过 %d 条，格式驳回 %d 条）。',
            $result['added_count'],
            $result['skipped_duplicate_count'],
            count($result['rejected']),
        );

        return $this->withPrivateHeaders(response()->json([
            'message' => $msg,
            'data' => $result,
        ], $result['added_count'] > 0 ? 201 : 200));
    }

    public function deleteExternalLink(int $projectId, int $linkId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $result = $this->externalLinks->delete($project, $linkId);

        return $this->withPrivateHeaders(response()->json([
            'message' => '已移除该快捷登记的公开链接。',
            'data' => $result,
        ]));
    }

    public function targets(int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        return $this->withPrivateHeaders(response()->json(
            $this->checkService->listTargets($project),
        ));
    }

    public function index(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        return $this->withPrivateHeaders(response()->json(
            $this->checkService->listChecks($project, [
                'source_type' => $request->query('source_type') !== null ? (string) $request->query('source_type') : null,
                'source_id' => $request->query('source_id') !== null ? (int) $request->query('source_id') : null,
                'status' => $request->query('status') !== null ? (string) $request->query('status') : null,
                'limit' => $request->query('limit') !== null ? (int) $request->query('limit') : 25,
            ]),
        ));
    }

    public function store(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        $validated = $request->validate([
            'source_type' => 'required|string|in:'.implode(',', ProjectPublicationCheck::SOURCE_TYPES),
            'source_id' => 'required|integer|min:1',
        ]);

        try {
            $check = $this->checkService->runCheck(
                project: $project,
                sourceType: (string) $validated['source_type'],
                sourceId: (int) $validated['source_id'],
                actorId: $request->user()?->id,
            );
        } catch (PublicationCheckBlockedException $exception) {
            return $this->withPrivateHeaders(response()->json([
                'message' => $exception->getMessage(),
                'error_code' => $exception->errorCode,
                'errors' => ['source_id' => [$exception->getMessage()]],
            ], 422));
        }

        return $this->withPrivateHeaders(response()->json([
            'message' => '已完成发布后只读复核并保存不可变快照（0 次模型调用）。',
            'data' => $this->checkService->serializeCheck($check, null),
        ], 201));
    }

    public function createRemediationBrief(Request $request, int $projectId, int $checkId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $check = $this->resolveProjectCheck($project, $checkId);

        $brief = $this->checkService->createRemediationBriefFromCheck(
            project: $project,
            check: $check,
            actorId: $request->user()?->id,
        );
        $brief->load(['targetArticle:id,title,status,version', 'refinerExecution:id,skill_id,status,created_at', 'confirmer:id,name,email', 'retests']);

        return $this->withPrivateHeaders(response()->json([
            'message' => '已从发布复核快照生成 GEO-03 待审翻新简报（不会自动公开发布文章）。',
            'data' => $this->briefService->serializeBrief($brief),
        ], 201));
    }

    private function resolveCurrentTenantProject(int $projectId): Project
    {
        $tenantId = TenantContext::id();
        if (! $tenantId) {
            abort(404);
        }

        $project = Project::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($projectId)
            ->first();

        if (! $project) {
            abort(404);
        }

        return $project;
    }

    private function resolveProjectCheck(Project $project, int $checkId): ProjectPublicationCheck
    {
        $check = ProjectPublicationCheck::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereKey($checkId)
            ->first();

        if (! $check) {
            abort(404);
        }

        return $check;
    }

    private function withPrivateHeaders(JsonResponse $response): JsonResponse
    {
        return $response
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
