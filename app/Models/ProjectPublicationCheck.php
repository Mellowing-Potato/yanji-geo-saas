<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * GEO-08：发布后公开链接只读复核的不可变历史快照。
 *
 * 红线契约：
 *  - 快照一经写入严格禁止原地修改（updating 钩子抛出 LogicException），保证历史差异可追溯；
 *  - 401/403/429 或登录墙/验证码页面必须标为 unverifiable_blocked，绝不误判成页面消失；
 *  - 抓取成功仅表示只读 HTTP 可获取正文，不代表已被搜索引擎收录或被 AI 引用。
 */
class ProjectPublicationCheck extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'project_publication_checks';

    public const SOURCE_ARTICLE_PUBLICATION = 'article_publication';

    public const SOURCE_MANUAL_PUBLICATION = 'manual_publication';

    public const SOURCE_REMEDIATION_BRIEF = 'remediation_brief';

    public const SOURCE_EXTERNAL_LINK = 'external_link';

    public const SOURCE_TYPES = [
        self::SOURCE_ARTICLE_PUBLICATION,
        self::SOURCE_MANUAL_PUBLICATION,
        self::SOURCE_REMEDIATION_BRIEF,
        self::SOURCE_EXTERNAL_LINK,
    ];

    public const STATUS_OK = 'ok';

    public const STATUS_DRIFT_DETECTED = 'drift_detected';

    public const STATUS_MISSING_OR_ERROR = 'missing_or_error';

    public const STATUS_UNVERIFIABLE_BLOCKED = 'unverifiable_blocked';

    public const CHECK_STATUSES = [
        self::STATUS_OK,
        self::STATUS_DRIFT_DETECTED,
        self::STATUS_MISSING_OR_ERROR,
        self::STATUS_UNVERIFIABLE_BLOCKED,
    ];

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('发布后复核历史快照不可原地修改，请重新发起只读复核生成新快照。');
        });
    }

    protected $fillable = [
        'tenant_id',
        'project_id',
        'created_by',
        'source_type',
        'source_id',
        'article_id',
        'article_version',
        'requested_url',
        'final_url',
        'redirect_chain',
        'http_status',
        'check_status',
        'status_reason',
        'has_noindex',
        'noindex_signals',
        'canonical_url',
        'canonical_status',
        'page_title',
        'h1_text',
        'content_fingerprint',
        'content_excerpt',
        'word_count',
        'previous_check_id',
        'diff_summary',
        'fact_drift_findings',
        'checked_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'project_id' => 'integer',
            'created_by' => 'integer',
            'source_id' => 'integer',
            'article_id' => 'integer',
            'article_version' => 'integer',
            'redirect_chain' => 'array',
            'http_status' => 'integer',
            'has_noindex' => 'boolean',
            'noindex_signals' => 'array',
            'word_count' => 'integer',
            'previous_check_id' => 'integer',
            'diff_summary' => 'array',
            'fact_drift_findings' => 'array',
            'checked_at' => 'datetime',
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

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class, 'article_id');
    }

    public function previousCheck(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_check_id');
    }
}
