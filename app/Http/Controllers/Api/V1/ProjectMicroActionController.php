<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\Geo\SkillMicroActionPrefillService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;

/**
 * GEO-10：三大高频运营微动作只读预填候选接口。
 *
 * 安全与计费契约：
 * - 严格按当前租户 + projectId 隔离，跨租户返回 404；
 * - 仅读接口，零模型调用、零外部请求、零自动扣费；
 * - 响应附带 no-store, private 与 nosniff 安全头。
 */
class ProjectMicroActionController extends Controller
{
    public function __construct(
        private readonly SkillMicroActionPrefillService $prefillService,
    ) {}

    /**
     * GET /api/v1/projects/{projectId}/micro-actions/candidates
     */
    public function candidates(int $projectId): JsonResponse
    {
        $tenantId = TenantContext::id();
        $project = Project::query()
            ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
            ->whereKey($projectId)
            ->first();

        if (! $project) {
            abort(404);
        }

        return response()
            ->json($this->prefillService->candidatesForProject($project))
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
