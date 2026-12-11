<?php

namespace App\Services\Geo\Monitoring;

use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\Project;
use App\Models\ProjectFactConflict;
use App\Models\ProjectMonitoringAlert;
use App\Models\ProjectMonitoringSchedule;
use App\Models\ProjectPublicationCheck;
use App\Models\ProjectSiteAudit;
use App\Models\Tenant;
use App\Services\Geo\AiVisibility\AiVisibilityConnectionService;
use App\Services\Geo\AiVisibility\AiVisibilityEntityConfigService;
use App\Services\Geo\AiVisibility\AiVisibilityService;
use App\Services\Geo\PublicationCheck\PublicationCheckBlockedException;
use App\Services\Geo\PublicationCheck\PublicationDriftCheckService;
use App\Services\Reports\AiVisibilityComparisonService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * GEO-09：预算受控的定时周期巡检与异动告警编排服务。
 *
 * 硬约束：
 *  1. 严格工作区与项目隔离，默认关闭（enabled=false），绝不静默刷卡；
 *  2. 发起固定问集监测前，同时校验项目单次调用上限（max_calls_per_run）与租户当日硬上限（含待核对未知尝试），
 *     超限时 0 入队并记 budget_exceeded 告警；
 *  3. 连续/累计未解决未知尝试（STATUS_RECONCILIATION_REQUIRED）达到阈值时立即熔断暂停
 *     （status=circuit_broken），0 入队、绝不自动重发未知调用；
 *  4. 公开链接可抓取性与事实漂移复核全程零模型费，经 SafeOutboundHttpClient 执行；
 *  5. 仅在出现真实异动时产生告警，无异动静默完成，绝不制造告警噪音。
 */
final class ProjectPeriodicMonitoringService
{
    private const MAX_PUBLICATION_CHECKS_PER_TICK = 10;

    private const MAX_ALERTS_RETURNED = 20;

    public function __construct(
        private readonly AiVisibilityService $visibilityService,
        private readonly AiVisibilityConnectionService $connectionService,
        private readonly AiVisibilityEntityConfigService $entityConfigService,
        private readonly AiVisibilityComparisonService $comparisonService,
        private readonly PublicationDriftCheckService $publicationDriftService,
        private readonly ProjectMonitoringAlertNotifier $notifier,
    ) {}

    /**
     * 读取项目定时巡检配置、预算摘要与站内异动告警列表（Webhook 严格脱敏）。
     *
     * @return array<string, mixed>
     */
    public function showForProject(Project $project): array
    {
        $this->assertTenantOwnership($project);

        $schedule = ProjectMonitoringSchedule::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->first();

        $alerts = ProjectMonitoringAlert::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('detected_at')
            ->orderByDesc('id')
            ->limit(self::MAX_ALERTS_RETURNED)
            ->get();

        $unacknowledgedCount = ProjectMonitoringAlert::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereNull('acknowledged_at')
            ->count();

        $questionSets = Schema::hasTable('ai_visibility_question_sets')
            ? AiVisibilityQuestionSet::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->orderByDesc('id')
                ->get(['id', 'name', 'locale', 'current_version_id'])
                ->map(static fn (AiVisibilityQuestionSet $qs): array => [
                    'id' => (int) $qs->id,
                    'name' => (string) $qs->name,
                    'locale' => (string) ($qs->locale ?? 'zh-CN'),
                    'has_version' => $qs->current_version_id !== null,
                ])
                ->values()
                ->all()
            : [];

        $unresolvedUnknownCount = $this->countUnresolvedUnknownRuns($project);

        return [
            'project_id' => (int) $project->id,
            'schedule' => $schedule ? $this->serializeSchedule($schedule) : $this->defaultSchedulePayload($project),
            'budget_summary' => $this->connectionService->dailyBudgetSummary((int) $project->tenant_id),
            'unresolved_unknown_runs_count' => $unresolvedUnknownCount,
            'question_sets' => $questionSets,
            'unacknowledged_alerts_count' => $unacknowledgedCount,
            'alerts' => $alerts->map(fn (ProjectMonitoringAlert $a): array => $this->serializeAlert($a))->values()->all(),
        ];
    }

    /**
     * 创建或更新项目定时巡检配置。
     *
     * @param  array<string, mixed>  $input
     */
    public function upsertForProject(Project $project, array $input, ?int $actorId = null): ProjectMonitoringSchedule
    {
        $this->assertTenantOwnership($project);

        $existing = ProjectMonitoringSchedule::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->first();

        $enabled = array_key_exists('enabled', $input)
            ? (bool) $input['enabled']
            : ($existing ? (bool) $existing->enabled : false);

        $cadence = trim((string) ($input['cadence'] ?? ($existing?->cadence ?? ProjectMonitoringSchedule::CADENCE_WEEKLY)));
        if (! in_array($cadence, ProjectMonitoringSchedule::CADENCES, true)) {
            throw ValidationException::withMessages(['cadence' => '仅支持 weekly（每周）或 biweekly（双周）巡检周期。']);
        }

        $timezone = trim((string) ($input['timezone'] ?? ($existing?->timezone ?? ProjectMonitoringSchedule::DEFAULT_TIMEZONE)));
        if ($timezone === '' || ! in_array($timezone, timezone_identifiers_list(), true)) {
            throw ValidationException::withMessages(['timezone' => '无效的时区标识。']);
        }

        $runVisibilitySampling = array_key_exists('run_visibility_sampling', $input)
            ? (bool) $input['run_visibility_sampling']
            : ($existing ? (bool) $existing->run_visibility_sampling : false);

        $questionSetId = array_key_exists('question_set_id', $input)
            ? ($input['question_set_id'] !== null && $input['question_set_id'] !== '' ? (int) $input['question_set_id'] : null)
            : $existing?->question_set_id;

        if ($questionSetId !== null) {
            $exists = AiVisibilityQuestionSet::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereKey($questionSetId)
                ->exists();
            if (! $exists) {
                throw ValidationException::withMessages(['question_set_id' => '所选固定问集不存在或不属于当前项目。']);
            }
        }

        $connectionIds = array_key_exists('connection_ids', $input)
            ? (is_array($input['connection_ids']) ? array_values($input['connection_ids']) : null)
            : $existing?->connection_ids;

        $sampleCount = max(1, min(3, (int) ($input['sample_count'] ?? ($existing?->sample_count ?? 1))));
        $maxCallsPerRun = max(1, min(500, (int) ($input['max_calls_per_run'] ?? ($existing?->max_calls_per_run ?? 30))));
        $unknownThreshold = max(1, min(20, (int) ($input['circuit_breaker_unknown_threshold'] ?? ($existing?->circuit_breaker_unknown_threshold ?? 2))));
        $runPublicationChecks = array_key_exists('run_publication_drift_checks', $input)
            ? (bool) $input['run_publication_drift_checks']
            : ($existing ? (bool) $existing->run_publication_drift_checks : true);
        $mentionDropThreshold = max(5, min(80, (int) ($input['mention_drop_threshold_pct'] ?? ($existing?->mention_drop_threshold_pct ?? 15))));

        $webhookChannel = array_key_exists('webhook_channel', $input)
            ? (trim((string) ($input['webhook_channel'] ?? '')) ?: null)
            : $existing?->webhook_channel;
        if ($webhookChannel !== null && ! in_array($webhookChannel, ProjectMonitoringSchedule::WEBHOOK_CHANNELS, true)) {
            throw ValidationException::withMessages(['webhook_channel' => '不支持的 Webhook 渠道类型。']);
        }

        $webhookUrlEncrypted = $existing?->webhook_url_encrypted;
        if (! empty($input['clear_webhook'])) {
            $webhookUrlEncrypted = null;
            $webhookChannel = null;
        } elseif (array_key_exists('webhook_url', $input) && is_string($input['webhook_url']) && trim($input['webhook_url']) !== '') {
            $rawUrl = trim($input['webhook_url']);
            if (preg_match('#^https://#i', $rawUrl) !== 1) {
                throw ValidationException::withMessages(['webhook_url' => 'Webhook 地址必须使用 HTTPS 协议。']);
            }
            $webhookUrlEncrypted = $rawUrl;
            if ($webhookChannel === null) {
                $webhookChannel = 'generic';
            }
        }

        $resetBreaker = ! empty($input['reset_circuit_breaker']);
        $wasBroken = $existing?->status === ProjectMonitoringSchedule::STATUS_CIRCUIT_BROKEN;
        if ($wasBroken && ! $resetBreaker) {
            $status = ProjectMonitoringSchedule::STATUS_CIRCUIT_BROKEN;
            $brokenReason = $existing->circuit_broken_reason;
            $brokenAt = $existing->circuit_broken_at;
        } else {
            $status = $enabled ? ProjectMonitoringSchedule::STATUS_ACTIVE : ProjectMonitoringSchedule::STATUS_PAUSED;
            $brokenReason = null;
            $brokenAt = null;
        }

        $nextRunAt = $status === ProjectMonitoringSchedule::STATUS_ACTIVE
            ? ($existing?->next_run_at && $existing->cadence === $cadence
                ? $existing->next_run_at
                : ProjectMonitoringSchedule::computeNextRunAt($cadence, $timezone))
            : null;

        $attributes = [
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'updated_by' => $actorId,
            'enabled' => $enabled,
            'cadence' => $cadence,
            'timezone' => $timezone,
            'status' => $status,
            'circuit_broken_reason' => $brokenReason,
            'circuit_broken_at' => $brokenAt,
            'run_visibility_sampling' => $runVisibilitySampling,
            'question_set_id' => $questionSetId,
            'connection_ids' => $connectionIds,
            'sample_count' => $sampleCount,
            'max_calls_per_run' => $maxCallsPerRun,
            'circuit_breaker_unknown_threshold' => $unknownThreshold,
            'run_publication_drift_checks' => $runPublicationChecks,
            'mention_drop_threshold_pct' => $mentionDropThreshold,
            'webhook_channel' => $webhookChannel,
            'webhook_url_encrypted' => $webhookUrlEncrypted,
            'next_run_at' => $nextRunAt,
        ];

        if ($existing) {
            $existing->update($attributes);

            return $existing->fresh();
        }

        $attributes['created_by'] = $actorId;

        return ProjectMonitoringSchedule::query()->create($attributes);
    }

    /**
     * 对单个项目执行一次受控周期巡检（手动 run-now 或定时 tick 均走本统一入口）。
     *
     * @return array<string, mixed>
     */
    public function executeForProject(
        Project $project,
        ?int $actorId = null,
        string $trigger = 'manual',
    ): array {
        $this->assertTenantOwnership($project);
        $now = CarbonImmutable::now();

        $schedule = ProjectMonitoringSchedule::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->first();

        if (! $schedule) {
            $schedule = $this->upsertForProject($project, [
                'enabled' => false,
                'run_visibility_sampling' => false,
                'run_publication_drift_checks' => true,
            ], $actorId);
        }

        $summary = [
            'trigger' => $trigger,
            'executed_at' => $now->toIso8601String(),
            'visibility_sampling' => [
                'attempted' => false,
                'status' => 'skipped_disabled',
                'enqueued_runs' => 0,
                'batch_id' => null,
                'reason' => null,
            ],
            'publication_drift_checks' => [
                'attempted' => false,
                'checked_count' => 0,
                'issue_count' => 0,
                'blocked_count' => 0,
            ],
            'alerts_created' => 0,
            'alert_types' => [],
        ];

        $createdAlerts = [];

        // ── 1. 受控固定问集多引擎监测（含未知失败熔断器 + 项目/工作区双层预算锁）──
        if ($schedule->run_visibility_sampling) {
            $summary['visibility_sampling']['attempted'] = true;
            $unknownCount = $this->countUnresolvedUnknownRuns($project);
            $threshold = max(1, (int) $schedule->circuit_breaker_unknown_threshold);

            if ($schedule->status === ProjectMonitoringSchedule::STATUS_CIRCUIT_BROKEN) {
                $summary['visibility_sampling']['status'] = 'skipped_circuit_broken';
                $summary['visibility_sampling']['reason'] = $schedule->circuit_broken_reason ?: '定时巡检已处于熔断暂停状态，请先排查未知调用并手动复位。';
            } elseif ($unknownCount >= $threshold) {
                $reason = sprintf(
                    '检测到本项目已有 %d 条未解决的「结果待核对（未知）」监测尝试（熔断阈值 %d），为防止重复计费已自动熔断暂停定时采样，绝不自动重发。',
                    $unknownCount,
                    $threshold,
                );
                $schedule->update([
                    'status' => ProjectMonitoringSchedule::STATUS_CIRCUIT_BROKEN,
                    'circuit_broken_reason' => $reason,
                    'circuit_broken_at' => $now,
                    'next_run_at' => null,
                ]);
                $summary['visibility_sampling']['status'] = 'circuit_broken';
                $summary['visibility_sampling']['reason'] = $reason;

                $createdAlerts[] = $this->recordAlert(
                    project: $project,
                    schedule: $schedule,
                    alertType: ProjectMonitoringAlert::TYPE_CIRCUIT_BREAKER_TRIPPED,
                    severity: ProjectMonitoringAlert::SEVERITY_HIGH,
                    title: '定时巡检已触发未知结果熔断暂停',
                    summary: $reason,
                    payload: [
                        'unresolved_unknown_count' => $unknownCount,
                        'threshold' => $threshold,
                    ],
                    now: $now,
                );
            } else {
                $samplingOutcome = $this->dispatchBudgetGuardedSampling($project, $schedule, $actorId ?? (int) ($project->owner_id ?? 0), $now);
                $summary['visibility_sampling'] = array_merge($summary['visibility_sampling'], $samplingOutcome['result']);
                if ($samplingOutcome['alert'] !== null) {
                    $createdAlerts[] = $samplingOutcome['alert'];
                }
            }
        }

        // ── 2. 零模型费外链可抓取性与事实漂移复核（严格走 SafeOutboundHttpClient）──
        $checkedResults = [];
        if ($schedule->run_publication_drift_checks) {
            $summary['publication_drift_checks']['attempted'] = true;
            $targetsResp = $this->publicationDriftService->listTargets($project);
            $targets = array_slice(
                is_array($targetsResp['targets'] ?? null) ? $targetsResp['targets'] : [],
                0,
                self::MAX_PUBLICATION_CHECKS_PER_TICK,
            );
            foreach ($targets as $target) {
                $sourceType = (string) ($target['source_type'] ?? '');
                $sourceId = (int) ($target['source_id'] ?? 0);
                if ($sourceType === '' || $sourceId < 1) {
                    continue;
                }
                try {
                    $check = $this->publicationDriftService->runCheck($project, $sourceType, $sourceId, $actorId);
                    $checkedResults[] = $check;
                    $summary['publication_drift_checks']['checked_count']++;
                    if (in_array($check->check_status, [
                        ProjectPublicationCheck::STATUS_MISSING_OR_ERROR,
                        ProjectPublicationCheck::STATUS_DRIFT_DETECTED,
                    ], true)) {
                        $summary['publication_drift_checks']['issue_count']++;
                    } elseif ($check->check_status === ProjectPublicationCheck::STATUS_UNVERIFIABLE_BLOCKED) {
                        $summary['publication_drift_checks']['blocked_count']++;
                    }
                } catch (PublicationCheckBlockedException) {
                    $summary['publication_drift_checks']['blocked_count']++;
                } catch (Throwable) {
                    $summary['publication_drift_checks']['blocked_count']++;
                }
            }
        }

        // ── 3. 仅异动检测（无异动则 0 告警、绝不制造噪音）──
        foreach ($this->detectAnomalies($project, $schedule, $checkedResults, $now) as $anomaly) {
            $createdAlerts[] = $this->recordAlert(
                project: $project,
                schedule: $schedule,
                alertType: $anomaly['alert_type'],
                severity: $anomaly['severity'],
                title: $anomaly['title'],
                summary: $anomaly['summary'],
                payload: $anomaly['payload'],
                now: $now,
            );
        }

        $summary['alerts_created'] = count($createdAlerts);
        $summary['alert_types'] = array_values(array_unique(array_map(
            static fn (ProjectMonitoringAlert $a): string => (string) $a->alert_type,
            $createdAlerts,
        )));

        $schedule->refresh();
        $nextRunAt = $schedule->status === ProjectMonitoringSchedule::STATUS_ACTIVE
            ? ProjectMonitoringSchedule::computeNextRunAt($schedule->cadence, $schedule->timezone, $now)
            : null;

        $schedule->update([
            'last_run_at' => $now,
            'last_run_summary' => $summary,
            'next_run_at' => $nextRunAt,
        ]);

        return [
            'schedule' => $this->serializeSchedule($schedule->fresh()),
            'summary' => $summary,
            'alerts' => array_map(fn (ProjectMonitoringAlert $a): array => $this->serializeAlert($a), $createdAlerts),
        ];
    }

    /**
     * 供调度器 `geo:monitoring-tick` 调用：扫描跨租户到期活跃任务并隔离执行。
     *
     * @return array{due_count: int, executed_count: int, skipped_count: int}
     */
    public function tickDueSchedules(): array
    {
        $now = CarbonImmutable::now()->setTimezone((string) config('app.timezone', 'UTC'));
        $due = ProjectMonitoringSchedule::withoutGlobalScopes()
            ->where('enabled', true)
            ->where('status', ProjectMonitoringSchedule::STATUS_ACTIVE)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', $now)
            ->orderBy('next_run_at')
            ->limit(50)
            ->get();

        $executed = 0;
        $skipped = 0;

        foreach ($due as $schedule) {
            // 先推进 next_run_at 防重复触发（幂等屏障）
            $schedule->update([
                'next_run_at' => ProjectMonitoringSchedule::computeNextRunAt($schedule->cadence, $schedule->timezone, $now),
            ]);

            $tenant = Tenant::query()->find($schedule->tenant_id);
            if (! $tenant) {
                $skipped++;
                continue;
            }

            TenantContext::set($tenant);
            try {
                $project = Project::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereKey($schedule->project_id)
                    ->first();

                if (! $project) {
                    $skipped++;
                    continue;
                }

                $this->executeForProject($project, $schedule->updated_by ?? $schedule->created_by, 'schedule');
                $executed++;
            } finally {
                TenantContext::forget();
            }
        }

        return [
            'due_count' => $due->count(),
            'executed_count' => $executed,
            'skipped_count' => $skipped,
        ];
    }

    public function acknowledgeAlert(Project $project, int $alertId, ?int $actorId = null): ProjectMonitoringAlert
    {
        $this->assertTenantOwnership($project);

        $alert = ProjectMonitoringAlert::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereKey($alertId)
            ->first();

        if (! $alert) {
            abort(404);
        }

        if ($alert->acknowledged_at === null) {
            $alert->update([
                'acknowledged_at' => CarbonImmutable::now(),
                'acknowledged_by' => $actorId,
            ]);
        }

        return $alert->fresh();
    }

    /**
     * @return array{result: array<string, mixed>, alert: ?ProjectMonitoringAlert}
     */
    private function dispatchBudgetGuardedSampling(
        Project $project,
        ProjectMonitoringSchedule $schedule,
        int $actorId,
        CarbonImmutable $now,
    ): array {
        if ($schedule->question_set_id === null) {
            return [
                'result' => [
                    'status' => 'skipped_no_question_set',
                    'enqueued_runs' => 0,
                    'reason' => '未绑定固定问集，已跳过定时多引擎采样。',
                ],
                'alert' => null,
            ];
        }

        $questionSet = AiVisibilityQuestionSet::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereKey($schedule->question_set_id)
            ->first();

        $version = $questionSet?->current_version_id
            ? AiVisibilityQuestionSetVersion::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereKey($questionSet->current_version_id)
                ->first()
            : null;

        if (! $version) {
            return [
                'result' => [
                    'status' => 'skipped_no_version',
                    'enqueued_runs' => 0,
                    'reason' => '所绑定的固定问集尚无有效版本，已跳过采样。',
                ],
                'alert' => null,
            ];
        }

        $questionCount = $version->items()->count();
        if ($questionCount === 0) {
            return [
                'result' => [
                    'status' => 'skipped_empty_question_set',
                    'enqueued_runs' => 0,
                    'reason' => '固定问集题目数为 0，已跳过采样。',
                ],
                'alert' => null,
            ];
        }

        $locale = trim((string) ($version->locale ?? '')) ?: 'zh-CN';
        $rawConnIds = is_array($schedule->connection_ids) && $schedule->connection_ids !== [] ? $schedule->connection_ids : null;

        try {
            $plans = $this->connectionService->resolveDispatchPlans((int) $project->tenant_id, $rawConnIds, $locale);
        } catch (Throwable $e) {
            return [
                'result' => [
                    'status' => 'skipped_connection_unavailable',
                    'enqueued_runs' => 0,
                    'reason' => $e->getMessage() ?: '暂无可用联网监测模型连接，已跳过采样。',
                ],
                'alert' => null,
            ];
        }

        $sampleCount = max(1, min(3, (int) $schedule->sample_count));
        $plannedCalls = $questionCount * count($plans) * $sampleCount;
        $maxPerRun = max(1, (int) $schedule->max_calls_per_run);

        // 第一道硬闸：项目级单次定时巡检调用硬上限（冻结预算，0 入队）
        if ($plannedCalls > $maxPerRun) {
            $reason = sprintf(
                '本次计划调用 %d 次（%d 题 × %d 引擎 × %d 轮），超出本项目单次巡检硬上限 %d 次，已拦截且 0 入队。',
                $plannedCalls,
                $questionCount,
                count($plans),
                $sampleCount,
                $maxPerRun,
            );
            $alert = $this->recordAlert(
                project: $project,
                schedule: $schedule,
                alertType: ProjectMonitoringAlert::TYPE_BUDGET_EXCEEDED,
                severity: ProjectMonitoringAlert::SEVERITY_MEDIUM,
                title: '定时巡检超出单次预算硬上限（已拦截）',
                summary: $reason,
                payload: [
                    'planned_calls' => $plannedCalls,
                    'max_calls_per_run' => $maxPerRun,
                ],
                now: $now,
            );

            return [
                'result' => [
                    'status' => 'blocked_project_budget',
                    'enqueued_runs' => 0,
                    'reason' => $reason,
                ],
                'alert' => $alert,
            ];
        }

        // 第二道硬闸：工作区当日硬上限（事务锁，由 AiVisibilityService::createCohortRuns 内部执行）
        try {
            $created = $this->visibilityService->createCohortRuns(
                userId: $actorId,
                projectId: (int) $project->id,
                version: $version,
                sampleCount: $sampleCount,
                connectionIds: $rawConnIds,
            );

            return [
                'result' => [
                    'status' => 'enqueued',
                    'enqueued_runs' => count($created['runs'] ?? []),
                    'batch_id' => $created['batch_id'] ?? null,
                    'reason' => null,
                ],
                'alert' => null,
            ];
        } catch (ValidationException $e) {
            $reason = $e->getMessage() ?: '工作区当日监测预算硬上限不足，已拦截且 0 入队。';
            $alert = $this->recordAlert(
                project: $project,
                schedule: $schedule,
                alertType: ProjectMonitoringAlert::TYPE_BUDGET_EXCEEDED,
                severity: ProjectMonitoringAlert::SEVERITY_MEDIUM,
                title: '定时巡检触发工作区日预算上限（已拦截）',
                summary: $reason,
                payload: [
                    'planned_calls' => $plannedCalls,
                    'daily_budget' => $this->connectionService->dailyBudgetSummary((int) $project->tenant_id),
                ],
                now: $now,
            );

            return [
                'result' => [
                    'status' => 'blocked_daily_budget',
                    'enqueued_runs' => 0,
                    'reason' => $reason,
                ],
                'alert' => $alert,
            ];
        }
    }

    /**
     * 仅在出现真实异动时返回告警条目；无异动返回空数组。
     *
     * @param  list<ProjectPublicationCheck>  $freshChecks
     * @return list<array{alert_type: string, severity: string, title: string, summary: string, payload: array<string, mixed>}>
     */
    private function detectAnomalies(
        Project $project,
        ProjectMonitoringSchedule $schedule,
        array $freshChecks,
        CarbonImmutable $now,
    ): array {
        $anomalies = [];

        // 1) 单引擎同口径提及率显著波动（同 question_set_version_id + 同 config_version 最近两批合格样本对比）
        $thresholdPct = max(5, (int) $schedule->mention_drop_threshold_pct);
        $swing = $this->detectMentionRateSwing($project, $thresholdPct);
        if ($swing !== null) {
            $anomalies[] = $swing;
        }

        // 2) 多引擎并排对比中存在分歧题
        if (Schema::hasTable('ai_visibility_runs')) {
            $comparison = $this->comparisonService->compare($project);
            $divergenceCount = (int) ($comparison['consensus_summary']['partial_divergence_count'] ?? 0);
            if ($divergenceCount > 0) {
                $sampleQuestions = array_slice(
                    array_values(array_filter(array_map(
                        static fn (mixed $q): string => (is_array($q) && ($q['consensus_status'] ?? null) === 'partial_engine_divergence')
                            ? (string) ($q['question'] ?? '')
                            : '',
                        is_array($comparison['questions'] ?? null) ? $comparison['questions'] : [],
                    ))),
                    0,
                    3,
                );
                $anomalies[] = [
                    'alert_type' => ProjectMonitoringAlert::TYPE_NEW_DIVERGENCE_QUESTIONS,
                    'severity' => ProjectMonitoringAlert::SEVERITY_MEDIUM,
                    'title' => sprintf('多引擎对比发现 %d 道分歧题待补位', $divergenceCount),
                    'summary' => '部分引擎已提及品牌而另一些引擎遗漏，示例问题：'.implode('；', $sampleQuestions).'。可在「技能 → 高频运营微动作」一键预填补位草稿。',
                    'payload' => [
                        'partial_divergence_count' => $divergenceCount,
                        'sample_questions' => $sampleQuestions,
                        'comparison_group_id' => $comparison['comparison_group_id'] ?? null,
                    ],
                ];
            }
        }

        // 3) 新增品牌事实冲突（GEO-05 幻觉冲突或 GEO-04 官网事实不一致）
        $conflictCount = 0;
        if (Schema::hasTable('project_fact_conflicts')) {
            $conflictCount += ProjectFactConflict::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->where('verdict', ProjectFactConflict::VERDICT_SUSPECTED_ERROR)
                ->whereIn('human_status', [
                    ProjectFactConflict::HUMAN_CONFIRMED,
                    ProjectFactConflict::HUMAN_PENDING,
                ])
                ->count();
        }
        $siteAuditHighCount = 0;
        if (Schema::hasTable('project_site_audits')) {
            $latestAudit = ProjectSiteAudit::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->orderByDesc('audited_at')
                ->orderByDesc('id')
                ->first();
            $siteAuditHighCount = (int) ($latestAudit?->json_ld_diagnosis['brand_fact_consistency']['high_severity_count'] ?? 0);
        }

        if ($conflictCount > 0 || $siteAuditHighCount > 0) {
            $anomalies[] = [
                'alert_type' => ProjectMonitoringAlert::TYPE_NEW_FACT_CONFLICTS,
                'severity' => ProjectMonitoringAlert::SEVERITY_HIGH,
                'title' => sprintf('检测到 %d 项品牌事实冲突待勘误', $conflictCount + $siteAuditHighCount),
                'summary' => sprintf(
                    'AI 回答待处理/已确认冲突 %d 项，官网内容×品牌事实卡高严重度冲突 %d 项。可在「技能 → 事实冲突勘误包」获取零费用 FAQ 与 JSON-LD 修正片段。',
                    $conflictCount,
                    $siteAuditHighCount,
                ),
                'payload' => [
                    'ai_fact_conflict_count' => $conflictCount,
                    'site_audit_fact_conflict_count' => $siteAuditHighCount,
                ],
            ];
        }

        // 4) 外链失效、出现 noindex 或事实漂移（严格排除 unverifiable_blocked 不误判消失）
        $issueChecks = array_values(array_filter(
            $freshChecks,
            static fn (ProjectPublicationCheck $c): bool => in_array($c->check_status, [
                ProjectPublicationCheck::STATUS_MISSING_OR_ERROR,
                ProjectPublicationCheck::STATUS_DRIFT_DETECTED,
            ], true),
        ));
        if ($issueChecks !== []) {
            $urls = array_slice(array_map(
                static fn (ProjectPublicationCheck $c): string => (string) ($c->requested_url ?: $c->final_url ?: ''),
                $issueChecks,
            ), 0, 5);
            $anomalies[] = [
                'alert_type' => ProjectMonitoringAlert::TYPE_PUBLICATION_LINK_ISSUE,
                'severity' => ProjectMonitoringAlert::SEVERITY_HIGH,
                'title' => sprintf('外链巡检发现 %d 条公开链接失效/noindex 或事实漂移', count($issueChecks)),
                'summary' => '异常公开链接：'.implode('、', $urls).'。请及时核查页面可访问性、索引指令或转入 GEO-03 翻新简报。',
                'payload' => [
                    'issue_count' => count($issueChecks),
                    'urls' => $urls,
                    'checked_at' => $now->toIso8601String(),
                ],
            ];
        }

        return $anomalies;
    }

    /**
     * 同口径单引擎提及率显著波动检测：严格要求同一 (question_set_version_id, config_version) 下至少 2 个独立批次，
     * 且只将 status=completed、search_performed=true、正文非空的样本计入分母。
     *
     * @return array{alert_type: string, severity: string, title: string, summary: string, payload: array<string, mixed>}|null
     */
    private function detectMentionRateSwing(Project $project, int $thresholdPct): ?array
    {
        if (! Schema::hasTable('ai_visibility_runs')) {
            return null;
        }

        $entityConfig = $this->entityConfigService->resolve($project);
        $brandTerms = array_values(array_unique(array_filter([
            trim((string) ($entityConfig['brand_name'] ?? '')),
            ...(is_array($entityConfig['brand_aliases'] ?? null) ? $entityConfig['brand_aliases'] : []),
        ], static fn (mixed $t): bool => is_string($t) && trim($t) !== '')));

        if ($brandTerms === []) {
            return null;
        }

        $runs = AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereNull('archived_at')
            ->whereNotNull('question_set_version_id')
            ->whereNotNull('config_version')
            ->where('status', AiVisibilityRun::STATUS_COMPLETED)
            ->where('search_performed', true)
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->limit(400)
            ->get();

        if ($runs->isEmpty()) {
            return null;
        }

        $cohorts = [];
        foreach ($runs as $run) {
            $answer = trim((string) ($run->answer_text ?? ''));
            if ($answer === '' || trim((string) $run->batch_id) === '') {
                continue;
            }
            $cohortKey = $run->question_set_version_id.':'.$run->config_version;
            $batchId = (string) $run->batch_id;
            if (! isset($cohorts[$cohortKey])) {
                $cohorts[$cohortKey] = [
                    'engine_label' => (string) ($run->engine_label ?: $run->engine_key ?: $run->provider ?: '监测引擎'),
                    'question_set_version_id' => (int) $run->question_set_version_id,
                    'config_version' => (string) $run->config_version,
                    'batches' => [],
                ];
            }
            if (! isset($cohorts[$cohortKey]['batches'][$batchId])) {
                $cohorts[$cohortKey]['batches'][$batchId] = [
                    'batch_id' => $batchId,
                    'latest_at' => optional($run->completed_at ?? $run->created_at)->getTimestamp() ?? 0,
                    'qualified' => 0,
                    'mentioned' => 0,
                ];
            }
            $cohorts[$cohortKey]['batches'][$batchId]['qualified']++;
            foreach ($brandTerms as $term) {
                if (mb_stripos($answer, $term) !== false) {
                    $cohorts[$cohortKey]['batches'][$batchId]['mentioned']++;
                    break;
                }
            }
        }

        foreach ($cohorts as $cohort) {
            $batchList = array_values($cohort['batches']);
            if (count($batchList) < 2) {
                continue;
            }
            usort($batchList, static fn (array $a, array $b): int => $b['latest_at'] <=> $a['latest_at']);
            $latest = $batchList[0];
            $prev = $batchList[1];
            if ($latest['qualified'] === 0 || $prev['qualified'] === 0) {
                continue;
            }
            $latestRate = round($latest['mentioned'] / $latest['qualified'], 4);
            $prevRate = round($prev['mentioned'] / $prev['qualified'], 4);
            $deltaPct = round(($latestRate - $prevRate) * 100, 1);

            if (abs($deltaPct) >= $thresholdPct) {
                $engineLabel = $cohort['engine_label'];
                $direction = $deltaPct < 0 ? '下降' : '上升';

                return [
                    'alert_type' => ProjectMonitoringAlert::TYPE_MENTION_RATE_SWING,
                    'severity' => $deltaPct < 0 ? ProjectMonitoringAlert::SEVERITY_HIGH : ProjectMonitoringAlert::SEVERITY_INFO,
                    'title' => sprintf('%s 同口径提及率显著%s %.1f%%', $engineLabel, $direction, abs($deltaPct)),
                    'summary' => sprintf(
                        '同一固定问集版本与引擎配置下，%s 品牌提及率由 %.1f%%（%d/%d）变动为 %.1f%%（%d/%d，变动 %+.1f%%，阈值 %d%%）。',
                        $engineLabel,
                        $prevRate * 100,
                        $prev['mentioned'],
                        $prev['qualified'],
                        $latestRate * 100,
                        $latest['mentioned'],
                        $latest['qualified'],
                        $deltaPct,
                        $thresholdPct,
                    ),
                    'payload' => [
                        'engine_label' => $engineLabel,
                        'question_set_version_id' => $cohort['question_set_version_id'],
                        'config_version' => $cohort['config_version'],
                        'previous_batch_id' => $prev['batch_id'],
                        'latest_batch_id' => $latest['batch_id'],
                        'previous_rate' => $prevRate,
                        'latest_rate' => $latestRate,
                        'delta_pct' => $deltaPct,
                        'threshold_pct' => $thresholdPct,
                    ],
                ];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordAlert(
        Project $project,
        ProjectMonitoringSchedule $schedule,
        string $alertType,
        string $severity,
        string $title,
        string $summary,
        array $payload,
        CarbonImmutable $now,
    ): ProjectMonitoringAlert {
        $alert = ProjectMonitoringAlert::query()->create([
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'schedule_id' => $schedule->id,
            'alert_type' => $alertType,
            'severity' => $severity,
            'title' => mb_substr($title, 0, 200, 'UTF-8'),
            'summary' => $summary,
            'payload' => $payload,
            'webhook_status' => ProjectMonitoringAlert::WEBHOOK_NOT_CONFIGURED,
            'detected_at' => $now,
        ]);

        $delivery = $this->notifier->sendAlert($project, $schedule, $alert);
        if ($delivery['status'] !== ProjectMonitoringAlert::WEBHOOK_NOT_CONFIGURED) {
            $alert->update([
                'webhook_status' => $delivery['status'],
                'webhook_error' => $delivery['error'],
            ]);
            $alert = $alert->fresh();
        }

        return $alert;
    }

    private function countUnresolvedUnknownRuns(Project $project): int
    {
        if (! Schema::hasTable('ai_visibility_runs')) {
            return 0;
        }

        return AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('status', AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED)
            ->count();
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeSchedule(ProjectMonitoringSchedule $schedule): array
    {
        return [
            'id' => (int) $schedule->id,
            'project_id' => (int) $schedule->project_id,
            'enabled' => (bool) $schedule->enabled,
            'cadence' => (string) $schedule->cadence,
            'timezone' => (string) $schedule->timezone,
            'status' => (string) $schedule->status,
            'circuit_broken_reason' => $schedule->circuit_broken_reason,
            'circuit_broken_at' => optional($schedule->circuit_broken_at)->toIso8601String(),
            'run_visibility_sampling' => (bool) $schedule->run_visibility_sampling,
            'question_set_id' => $schedule->question_set_id !== null ? (int) $schedule->question_set_id : null,
            'connection_ids' => is_array($schedule->connection_ids) ? $schedule->connection_ids : [],
            'sample_count' => (int) $schedule->sample_count,
            'max_calls_per_run' => (int) $schedule->max_calls_per_run,
            'circuit_breaker_unknown_threshold' => (int) $schedule->circuit_breaker_unknown_threshold,
            'run_publication_drift_checks' => (bool) $schedule->run_publication_drift_checks,
            'mention_drop_threshold_pct' => (int) $schedule->mention_drop_threshold_pct,
            'webhook_channel' => $schedule->webhook_channel,
            'has_webhook' => is_string($schedule->webhook_url_encrypted) && trim($schedule->webhook_url_encrypted) !== '',
            'webhook_url_masked' => $schedule->maskedWebhookUrl(),
            'last_run_at' => optional($schedule->last_run_at)->toIso8601String(),
            'last_run_summary' => $schedule->last_run_summary,
            'next_run_at' => optional($schedule->next_run_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultSchedulePayload(Project $project): array
    {
        return [
            'id' => null,
            'project_id' => (int) $project->id,
            'enabled' => false,
            'cadence' => ProjectMonitoringSchedule::CADENCE_WEEKLY,
            'timezone' => ProjectMonitoringSchedule::DEFAULT_TIMEZONE,
            'status' => ProjectMonitoringSchedule::STATUS_PAUSED,
            'circuit_broken_reason' => null,
            'circuit_broken_at' => null,
            'run_visibility_sampling' => false,
            'question_set_id' => null,
            'connection_ids' => [],
            'sample_count' => 1,
            'max_calls_per_run' => 30,
            'circuit_breaker_unknown_threshold' => 2,
            'run_publication_drift_checks' => true,
            'mention_drop_threshold_pct' => 15,
            'webhook_channel' => null,
            'has_webhook' => false,
            'webhook_url_masked' => null,
            'last_run_at' => null,
            'last_run_summary' => null,
            'next_run_at' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeAlert(ProjectMonitoringAlert $alert): array
    {
        return [
            'id' => (int) $alert->id,
            'project_id' => (int) $alert->project_id,
            'schedule_id' => $alert->schedule_id !== null ? (int) $alert->schedule_id : null,
            'alert_type' => (string) $alert->alert_type,
            'severity' => (string) $alert->severity,
            'title' => (string) $alert->title,
            'summary' => (string) $alert->summary,
            'payload' => is_array($alert->payload) ? $alert->payload : [],
            'webhook_status' => (string) $alert->webhook_status,
            'webhook_error' => $alert->webhook_error,
            'acknowledged_at' => optional($alert->acknowledged_at)->toIso8601String(),
            'detected_at' => optional($alert->detected_at)->toIso8601String(),
        ];
    }

    private function assertTenantOwnership(Project $project): void
    {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }
    }
}
