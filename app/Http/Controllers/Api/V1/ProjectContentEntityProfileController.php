<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\Geo\ProjectContentEntityProfileService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * M2：项目内容实体档案与 L1/L2 具名引语白名单配置接口（零模型费用，严格隔离监测口径版本哈希）。
 */
class ProjectContentEntityProfileController extends Controller
{
    public function __construct(
        private readonly ProjectContentEntityProfileService $profileService,
    ) {}

    /**
     * GET /api/v1/projects/{projectId}/content-entity-profile
     */
    public function show(int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        return $this->withPrivateHeaders(
            response()->json([
                'data' => $this->profileService->resolve($project),
                'limits' => [
                    'max_alternate_names' => ProjectContentEntityProfileService::MAX_ALTERNATE_NAMES,
                    'max_official_same_as' => ProjectContentEntityProfileService::MAX_SAME_AS_URLS,
                    'max_attributed_quotes' => ProjectContentEntityProfileService::MAX_ATTRIBUTED_QUOTES,
                    'target_markets' => ProjectContentEntityProfileService::TARGET_MARKETS,
                    'quote_tiers' => ProjectContentEntityProfileService::QUOTE_TIERS,
                ],
                'model_calls' => 0,
            ]),
        );
    }

    /**
     * PUT /api/v1/projects/{projectId}/content-entity-profile
     */
    public function update(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        $saved = $this->profileService->save(
            project: $project,
            input: $request->all(),
            actorId: $request->user()?->id ? (int) $request->user()->id : null,
        );

        return $this->withPrivateHeaders(
            response()->json([
                'message' => '项目内容实体档案与具名引语白名单已保存（未影响历史 AI 可见性监测口径版本）。',
                'data' => $saved,
                'model_calls' => 0,
            ]),
        );
    }

    private function resolveCurrentTenantProject(int $projectId): Project
    {
        $tenantId = TenantContext::id();
        if (! $tenantId) {
            abort(404);
        }

        return Project::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($projectId)
            ->firstOrFail();
    }

    private function withPrivateHeaders(JsonResponse $response): JsonResponse
    {
        return $response
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
