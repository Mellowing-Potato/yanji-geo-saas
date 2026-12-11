<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * GEO-09：项目周期巡检异动告警记录（仅在存在真实异动、预算拦截或熔断暂停时写入）。
 */
class ProjectMonitoringAlert extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'project_monitoring_alerts';

    public const TYPE_MENTION_RATE_SWING = 'mention_rate_swing';

    public const TYPE_NEW_DIVERGENCE_QUESTIONS = 'new_divergence_questions';

    public const TYPE_NEW_FACT_CONFLICTS = 'new_fact_conflicts';

    public const TYPE_PUBLICATION_LINK_ISSUE = 'publication_link_issue';

    public const TYPE_BUDGET_EXCEEDED = 'budget_exceeded';

    public const TYPE_CIRCUIT_BREAKER_TRIPPED = 'circuit_breaker_tripped';

    public const TYPES = [
        self::TYPE_MENTION_RATE_SWING,
        self::TYPE_NEW_DIVERGENCE_QUESTIONS,
        self::TYPE_NEW_FACT_CONFLICTS,
        self::TYPE_PUBLICATION_LINK_ISSUE,
        self::TYPE_BUDGET_EXCEEDED,
        self::TYPE_CIRCUIT_BREAKER_TRIPPED,
    ];

    public const SEVERITY_HIGH = 'high';

    public const SEVERITY_MEDIUM = 'medium';

    public const SEVERITY_INFO = 'info';

    public const WEBHOOK_NOT_CONFIGURED = 'not_configured';

    public const WEBHOOK_SENT = 'sent';

    public const WEBHOOK_FAILED = 'failed';

    public const WEBHOOK_BLOCKED = 'blocked';

    protected $fillable = [
        'tenant_id',
        'project_id',
        'schedule_id',
        'alert_type',
        'severity',
        'title',
        'summary',
        'payload',
        'webhook_status',
        'webhook_error',
        'acknowledged_at',
        'acknowledged_by',
        'detected_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'project_id' => 'integer',
            'schedule_id' => 'integer',
            'payload' => 'array',
            'acknowledged_at' => 'datetime',
            'acknowledged_by' => 'integer',
            'detected_at' => 'datetime',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ProjectMonitoringSchedule::class, 'schedule_id');
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}
