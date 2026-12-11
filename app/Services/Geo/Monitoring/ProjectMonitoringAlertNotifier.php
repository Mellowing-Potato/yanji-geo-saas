<?php

namespace App\Services\Geo\Monitoring;

use App\Models\Project;
use App\Models\ProjectMonitoringAlert;
use App\Models\ProjectMonitoringSchedule;
use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;
use App\Support\OperationalTextRedactor;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * GEO-09：异动告警可选 Webhook 投递器（飞书 / 钉钉 / 企业微信 / 通用 JSON）。
 *
 * 安全红线：
 * - 严格经 SafeOutboundHttpClient::withEnforcement()->post() + SecureHttpFactory 发送；
 * - 私网、回环、云元数据等目标一律拦截并记录为 blocked，绝不绕过；
 * - 日志与错误信息绝不出现完整 Webhook URL 或签名令牌；
 * - 推送失败绝不循环重试，避免刷屏或阻塞巡检。
 */
final class ProjectMonitoringAlertNotifier
{
    private const TIMEOUT_SECONDS = 10;

    private const MAX_RESPONSE_BYTES = 65536;

    public function __construct(
        private readonly SafeOutboundHttpClient $safeHttp,
        private readonly SecureHttpFactory $http,
    ) {}

    /**
     * @return array{status: string, error: ?string}
     */
    public function sendAlert(
        Project $project,
        ProjectMonitoringSchedule $schedule,
        ProjectMonitoringAlert $alert,
    ): array {
        $rawUrl = $schedule->webhook_url_encrypted;
        if (! is_string($rawUrl) || trim($rawUrl) === '') {
            return [
                'status' => ProjectMonitoringAlert::WEBHOOK_NOT_CONFIGURED,
                'error' => null,
            ];
        }

        $webhookUrl = trim($rawUrl);
        $channel = (string) ($schedule->webhook_channel ?: 'generic');
        $payload = $this->formatPayload($channel, $project, $alert);

        try {
            $request = $this->http
                ->timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->asJson()
                ->withHeaders([
                    'User-Agent' => 'Yanji-GEO-Monitor/1.0',
                ]);

            $response = $this->safeHttp->withEnforcement()->post(
                $request,
                $webhookUrl,
                $payload,
                self::MAX_RESPONSE_BYTES,
            );

            if ($response->successful()) {
                return [
                    'status' => ProjectMonitoringAlert::WEBHOOK_SENT,
                    'error' => null,
                ];
            }

            return [
                'status' => ProjectMonitoringAlert::WEBHOOK_FAILED,
                'error' => sprintf('Webhook 返回 HTTP %d。', $response->status()),
            ];
        } catch (OutboundRequestBlockedException $e) {
            return [
                'status' => ProjectMonitoringAlert::WEBHOOK_BLOCKED,
                'error' => 'Webhook 目标被安全出站策略拦截（禁止内网、回环或非 HTTPS/非法地址）。',
            ];
        } catch (OutboundRequestFailedException) {
            return [
                'status' => ProjectMonitoringAlert::WEBHOOK_FAILED,
                'error' => 'Webhook 投递超时或网络连接失败（已停止重试）。',
            ];
        } catch (Throwable $e) {
            $safeMessage = mb_substr(OperationalTextRedactor::redact($e->getMessage()), 0, 200, 'UTF-8');
            Log::warning('ProjectMonitoringAlertNotifier: webhook delivery failed', [
                'project_id' => $project->id,
                'alert_id' => $alert->id,
                'channel' => $channel,
                'error' => $safeMessage,
            ]);

            return [
                'status' => ProjectMonitoringAlert::WEBHOOK_FAILED,
                'error' => 'Webhook 投递异常：'.$safeMessage,
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPayload(string $channel, Project $project, ProjectMonitoringAlert $alert): array
    {
        $brand = trim((string) ($project->brand_name ?: $project->name));
        $headline = "[言及 GEO 异动告警] {$brand} · {$alert->title}";
        $textBody = implode("\n", [
            $headline,
            "严重级别：{$alert->severity}",
            "类型：{$alert->alert_type}",
            "摘要：{$alert->summary}",
            '发现时间：'.optional($alert->detected_at)->toIso8601String(),
        ]);

        return match ($channel) {
            'feishu' => [
                'msg_type' => 'text',
                'content' => ['text' => $textBody],
            ],
            'dingtalk' => [
                'msgtype' => 'text',
                'text' => ['content' => $textBody],
            ],
            'wecom' => [
                'msgtype' => 'text',
                'text' => ['content' => $textBody],
            ],
            default => [
                'event' => 'geo.monitoring.alert',
                'project_id' => (int) $project->id,
                'project_name' => (string) $project->name,
                'brand_name' => $brand,
                'alert_id' => (int) $alert->id,
                'alert_type' => (string) $alert->alert_type,
                'severity' => (string) $alert->severity,
                'title' => (string) $alert->title,
                'summary' => (string) $alert->summary,
                'detected_at' => optional($alert->detected_at)->toIso8601String(),
            ],
        };
    }
}
