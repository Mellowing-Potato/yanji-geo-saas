<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * GEO-09：项目级预算受控定时周期巡检策略。
 *
 * 安全与费用红线：
 * - 默认 enabled=false，绝不静默开启付费监测；
 * - webhook_url_encrypted 使用 Laravel encrypted 加密存储，响应中仅返回脱敏值；
 * - 遇到未决未知尝试达到阈值时自动切换为 circuit_broken 熔断暂停，绝不自动重发。
 */
class ProjectMonitoringSchedule extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'project_monitoring_schedules';

    public const CADENCE_WEEKLY = 'weekly';

    public const CADENCE_BIWEEKLY = 'biweekly';

    public const CADENCES = [
        self::CADENCE_WEEKLY,
        self::CADENCE_BIWEEKLY,
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_CIRCUIT_BROKEN = 'circuit_broken';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_PAUSED,
        self::STATUS_CIRCUIT_BROKEN,
    ];

    public const WEBHOOK_CHANNELS = [
        'feishu',
        'dingtalk',
        'wecom',
        'generic',
    ];

    public const DEFAULT_TIMEZONE = 'Asia/Shanghai';

    protected $fillable = [
        'tenant_id',
        'project_id',
        'created_by',
        'updated_by',
        'enabled',
        'cadence',
        'timezone',
        'status',
        'circuit_broken_reason',
        'circuit_broken_at',
        'run_visibility_sampling',
        'question_set_id',
        'connection_ids',
        'sample_count',
        'max_calls_per_run',
        'circuit_breaker_unknown_threshold',
        'run_publication_drift_checks',
        'mention_drop_threshold_pct',
        'webhook_channel',
        'webhook_url_encrypted',
        'last_run_at',
        'last_run_summary',
        'next_run_at',
    ];

    protected $hidden = [
        'webhook_url_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'project_id' => 'integer',
            'created_by' => 'integer',
            'updated_by' => 'integer',
            'enabled' => 'boolean',
            'circuit_broken_at' => 'datetime',
            'run_visibility_sampling' => 'boolean',
            'question_set_id' => 'integer',
            'connection_ids' => 'array',
            'sample_count' => 'integer',
            'max_calls_per_run' => 'integer',
            'circuit_breaker_unknown_threshold' => 'integer',
            'run_publication_drift_checks' => 'boolean',
            'mention_drop_threshold_pct' => 'integer',
            'webhook_url_encrypted' => 'encrypted',
            'last_run_at' => 'datetime',
            'last_run_summary' => 'array',
            'next_run_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(ProjectMonitoringAlert::class, 'schedule_id');
    }

    public static function computeNextRunAt(string $cadence, ?string $timezone = null, ?CarbonImmutable $from = null): CarbonImmutable
    {
        $tz = ($timezone !== null && trim($timezone) !== '') ? trim($timezone) : self::DEFAULT_TIMEZONE;
        $appTz = (string) config('app.timezone', 'UTC');
        $base = ($from ?? CarbonImmutable::now())->setTimezone($tz);

        $next = match ($cadence) {
            self::CADENCE_BIWEEKLY => $base->addDays(14),
            default => $base->addDays(7),
        };

        return $next->setTimezone($appTz);
    }

    public function maskedWebhookUrl(): ?string
    {
        $raw = $this->webhook_url_encrypted;
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        $parsed = parse_url(trim($raw));
        if (! is_array($parsed) || empty($parsed['host'])) {
            return '***';
        }
        $scheme = strtolower((string) ($parsed['scheme'] ?? 'https'));
        $host = strtolower((string) $parsed['host']);
        $port = isset($parsed['port']) ? ':'.$parsed['port'] : '';

        return "{$scheme}://{$host}{$port}/***";
    }
}
