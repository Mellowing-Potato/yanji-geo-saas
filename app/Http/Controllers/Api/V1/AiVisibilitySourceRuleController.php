<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\Geo\AiVisibility\AiVisibilityConfigurationResolver;
use App\Services\Geo\AiVisibility\ProjectSourceRuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * GEO-02B：项目级自定义第三方信源域名归类规则管理接口。
 */
class AiVisibilitySourceRuleController extends Controller
{
    public function __construct(
        private readonly ProjectSourceRuleService $sourceRules,
        private readonly AiVisibilityConfigurationResolver $config,
    ) {}

    /**
     * GET /api/v1/visibility/source-rules — 读取项目级自定义信源归类规则与可选分类。
     */
    public function index(Request $request): JsonResponse
    {
        $this->assertEnabled();

        $validated = $request->validate([
            'project_id' => ['required', 'integer', 'min:1'],
        ]);

        $project = $this->resolveProject((int) $validated['project_id']);

        return response()->json([
            'data' => $this->sourceRules->list($project),
        ]);
    }

    /**
     * POST /api/v1/visibility/source-rules — 新增或更新单条自定义域名归类规则（快捷收编）。
     */
    public function upsert(Request $request): JsonResponse
    {
        $this->assertEnabled();

        $validated = $request->validate([
            'project_id' => ['required', 'integer', 'min:1'],
            'domain' => ['required', 'string', 'max:255'],
            'category_key' => ['required', 'string', 'max:64'],
            'platform_label' => ['nullable', 'string', 'max:40'],
        ]);

        $project = $this->resolveProject((int) $validated['project_id']);
        $saved = $this->sourceRules->upsertOne($project, (int) $request->user()->id, $validated);

        return response()->json([
            'message' => '已保存项目自定义信源归类规则。',
            'data' => $saved,
        ]);
    }

    /**
     * PUT|PATCH /api/v1/visibility/source-rules — 全量替换项目级自定义域名归类规则。
     */
    public function replace(Request $request): JsonResponse
    {
        $this->assertEnabled();

        $validated = $request->validate([
            'project_id' => ['required', 'integer', 'min:1'],
            'rules' => ['required', 'array', 'max:'.ProjectSourceRuleService::MAX_RULES],
        ]);

        $project = $this->resolveProject((int) $validated['project_id']);
        $saved = $this->sourceRules->saveAll($project, (int) $request->user()->id, $validated['rules']);

        return response()->json([
            'message' => '已更新本项目自定义信源归类规则。',
            'data' => $saved,
        ]);
    }

    /**
     * DELETE /api/v1/visibility/source-rules — 删除单条自定义域名归类规则。
     */
    public function destroy(Request $request): JsonResponse
    {
        $this->assertEnabled();

        $validated = $request->validate([
            'project_id' => ['required', 'integer', 'min:1'],
            'domain' => ['required', 'string', 'max:255'],
        ]);

        $project = $this->resolveProject((int) $validated['project_id']);
        $saved = $this->sourceRules->deleteByDomain($project, (string) $validated['domain']);

        return response()->json([
            'message' => '已移除该自定义信源规则。',
            'data' => $saved,
        ]);
    }

    private function resolveProject(int $projectId): Project
    {
        $project = Project::query()->whereKey($projectId)->first();
        if (! $project) {
            throw ValidationException::withMessages([
                'project_id' => 'The selected project_id is invalid.',
            ]);
        }

        return $project;
    }

    private function assertEnabled(): void
    {
        if (! $this->config->enabled()) {
            abort(404);
        }
    }
}
