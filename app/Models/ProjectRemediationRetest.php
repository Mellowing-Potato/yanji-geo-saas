<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * GEO-03：同问集复测不可变对照快照模型。
 *
 * 一旦冻结落库，严禁原地修改，确保历史复测前后数据与口徑分段记录永不漂移。
 */
class ProjectRemediationRetest extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'project_remediation_retests';

    protected $fillable = [
        'tenant_id',
        'project_id',
        'brief_id',
        'created_by',
        'baseline_batch_id',
        'retest_batch_id',
        'question_set_version_id',
        'config_version',
        'engine_key',
        'comparable',
        'comparability_note',
        'article_version_after',
        'content_published_at',
        'before_snapshot',
        'after_snapshot',
        'delta_summary',
        'recorded_at',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('复测对照快照已冻结，不可原地修改；请绑定新批次生成新的复测记录。');
        });
    }

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'project_id' => 'integer',
            'brief_id' => 'integer',
            'created_by' => 'integer',
            'question_set_version_id' => 'integer',
            'comparable' => 'boolean',
            'article_version_after' => 'integer',
            'content_published_at' => 'datetime',
            'before_snapshot' => 'array',
            'after_snapshot' => 'array',
            'delta_summary' => 'array',
            'recorded_at' => 'datetime',
        ];
    }

    public function brief(): BelongsTo
    {
        return $this->belongsTo(ProjectRemediationBrief::class, 'brief_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
