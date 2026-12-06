<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * GEO-03：监测趋势纠偏 / 内容翻新待审简报模型。
 *
 * 边界：
 * - 必须携带可追溯原始监测或事实冲突证据（evidence_snapshot 非空）；
 * - 仅保存待审翻新简报与文章版本关联，绝不自动公开发布文章；
 * - 关联翻新技能执行记录（refiner_execution_id）时如实保留失败结果，不伪装可交付。
 */
class ProjectRemediationBrief extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'project_remediation_briefs';

    public const SOURCE_PERIOD_DIFF = 'period_diff';

    public const SOURCE_SINGLE_RUN_GAP = 'single_run_gap';

    public const SOURCE_FACT_CONFLICT = 'fact_conflict';

    public const SOURCE_PUBLICATION_DRIFT = 'publication_drift';

    public const SOURCE_MANUAL_WITH_EVIDENCE = 'manual_with_evidence';

    public const SOURCE_TYPES = [
        self::SOURCE_PERIOD_DIFF,
        self::SOURCE_SINGLE_RUN_GAP,
        self::SOURCE_FACT_CONFLICT,
        self::SOURCE_PUBLICATION_DRIFT,
        self::SOURCE_MANUAL_WITH_EVIDENCE,
    ];

    public const INSIGHT_MENTION_LOST = 'brand_mention_lost';

    public const INSIGHT_PERSISTENT_GAP = 'persistent_brand_gap';

    public const INSIGHT_CITATION_LOST = 'brand_citation_lost';

    public const INSIGHT_HALLUCINATION = 'hallucination_conflict';

    public const INSIGHT_PUBLICATION_DRIFT = 'publication_crawl_or_fact_drift';

    public const INSIGHT_MANUAL = 'manual_remediation';

    public const INSIGHT_TYPES = [
        self::INSIGHT_MENTION_LOST,
        self::INSIGHT_PERSISTENT_GAP,
        self::INSIGHT_CITATION_LOST,
        self::INSIGHT_HALLUCINATION,
        self::INSIGHT_PUBLICATION_DRIFT,
        self::INSIGHT_MANUAL,
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_IN_REFINEMENT = 'in_refinement';

    public const STATUS_READY_FOR_RETEST = 'ready_for_retest';

    public const STATUS_RETESTED = 'retested';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_CONFIRMED,
        self::STATUS_IN_REFINEMENT,
        self::STATUS_READY_FOR_RETEST,
        self::STATUS_RETESTED,
        self::STATUS_CLOSED,
    ];

    protected $fillable = [
        'tenant_id',
        'project_id',
        'created_by',
        'source_type',
        'insight_type',
        'question_set_id',
        'question_set_version_id',
        'config_version',
        'question_item_key',
        'target_question',
        'baseline_batch_id',
        'current_batch_id',
        'engine_key',
        'fact_conflict_id',
        'evidence_snapshot',
        'title',
        'diagnosis_summary',
        'facts_to_add',
        'materials_to_reference',
        'target_sections',
        'optimization_goals',
        'target_article_id',
        'target_article_version_before',
        'target_article_version_after',
        'refiner_execution_id',
        'published_url',
        'content_published_at',
        'status',
        'confirmed_by',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'project_id' => 'integer',
            'created_by' => 'integer',
            'question_set_id' => 'integer',
            'question_set_version_id' => 'integer',
            'fact_conflict_id' => 'integer',
            'evidence_snapshot' => 'array',
            'facts_to_add' => 'array',
            'materials_to_reference' => 'array',
            'target_article_id' => 'integer',
            'target_article_version_before' => 'integer',
            'target_article_version_after' => 'integer',
            'refiner_execution_id' => 'integer',
            'content_published_at' => 'datetime',
            'confirmed_by' => 'integer',
            'confirmed_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function targetArticle(): BelongsTo
    {
        return $this->belongsTo(Article::class, 'target_article_id');
    }

    public function refinerExecution(): BelongsTo
    {
        return $this->belongsTo(SkillExecution::class, 'refiner_execution_id');
    }

    public function retests(): HasMany
    {
        return $this->hasMany(ProjectRemediationRetest::class, 'brief_id');
    }
}
