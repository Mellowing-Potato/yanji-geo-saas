<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectMonitoringSchedule;
use App\Services\Geo\Monitoring\ProjectPeriodicMonitoringService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GEO-09：项目级预算受控定时周期巡检与异动告警 API 控制器。
 *
 * 安全契约：
 * - 严格按 TenantContext::id() + project_id 双层隔离，跨租户返回 404；
 * - Webhook 地址加密存储，响应中绝不回显明文；
 * - 响应附带 no-store, private 与 nosniff 安全头。
 */
class ProjectMonitoringScheduleController extends Controller
{
    public function __construct(
        private readonly ProjectPeriodicMonitoringService $monitoringService,
    ) {}

    /**
     * GET /api/v1/projects/{projectId}/monitoring-schedule
     */
    public function show(int $projectId): JsonResponse
    {
        $project = $this->resolveProject($projectId);

        return $this->withPrivateHeaders(
            response()->json($this->monitoringService->showForProject($project)),
        );
    }

    /**
     * PUT /api/v1/projects/{projectId}/monitoring-schedule
     */
    public function upsert(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveProject($projectId);

        $validated = $request->validate([
            'enabled' => 'sometimes|boolean',
            'cadence' => 'sometimes|string|in:'.implode(',', ProjectMonitoringSchedule::CADENCES),
            'timezone' => 'sometimes|string|max:64',
            'run_visibility_sampling' => 'sometimes|boolean',
            'question_set_id' => 'nullable|integer|min:1',
            'connection_ids' => 'nullable|array|max:10',
            'sample_count' => 'sometimes|integer|min:1|max:3',
            'max_calls_per_run' => 'sometimes|integer|min:1|max:500',
            'circuit_breaker_unknown_threshold' => 'sometimes|integer|min:1|max:20',
            'run_publication_drift_checks' => 'sometimes|boolean',
            'mention_drop_threshold_pct' => 'sometimes|integer|min:5|max:80',
            'webhook_channel' => 'nullable|string|in:'.implode(',', ProjectMonitoringSchedule::WEBHOOK_CHANNELS),
            'webhook_url' => 'nullable|string|max:1000',
            'clear_webhook' => 'sometimes|boolean',
            'reset_circuit_breaker' => 'sometimes|boolean',
        ]);

        $schedule = $this->monitoringService->upsertForProject($project, $validated, $request->user()?->id);

        return $this->withPrivateHeaders(
            response()->json([
                'message' => '定时周期巡检策略已保存。',
                'schedule' => $this->monitoringService->serializeSchedule($schedule),
            ]),
        );
    }

    /**
     * POST /api/v1/projects/{projectId}/monitoring-schedule/run-now
     */
    public function runNow(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveProject($projectId);
        $result = $this->monitoringService->executeForProject($project, $request->user()?->id, 'manual');

        return $this->withPrivateHeaders(
            response()->json([
                'message' => '已完成一次受控周期巡检。',
                'data' => $result,
            ]),
        );
    }

    /**
     * POST /api/v1/projects/{projectId}/monitoring-alerts/{alertId}/ack
     */
    public function acknowledgeAlert(Request $request, int $projectId, int $alertId): JsonResponse
    {
        $project = $this->resolveProject($projectId);
        $alert = $this->monitoringService->acknowledgeAlert($project, $alertId, $request->user()?->id);

        return $this->withPrivateHeaders(
            response()->json([
                'message' => '已确认该异动告警。',
                'alert' => $this->monitoringService->serializeAlert($alert),
            ]),
        );
    }

    private function resolveProject(int $projectId): Project
    {
        $tenantId = TenantContext::id();
        $project = Project::query()
            ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
            ->whereKey($projectId)
            ->first();

        if (! $project) {
            abort(404);
        }

        return $project;
    }

    private function withPrivateHeaders(JsonResponse $response): JsonResponse
    {
        return $response
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
