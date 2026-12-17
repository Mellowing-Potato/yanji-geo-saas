<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApiIdempotencyKey;
use App\Models\Article;
use App\Models\Project;
use App\Services\Api\IdempotencyService;
use App\Services\Billing\AssistUsageRecorder;
use App\Services\Content\ArticleGeoQuickPolishService;
use App\Services\Content\ArticlePolishCheckpoint;
use App\Services\Enums\SkillCategory;
use App\Support\OperationalTextRedactor;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M3：文章 GEO 友好化轻改（快改）付费确认与本地应用控制器。
 *
 * 链路：
 * - POST /api/v1/articles/{article}/quick-polish/claim（认领/恢复单账号单文章同参数请求）
 * - POST /api/v1/articles/{article}/quick-polish（单次轻量付费模型调用，未知状态冻结不重发）
 * - POST /api/v1/articles/{article}/quick-polish/seen（客户端确认收到预览后释放 claim）
 * - POST /api/v1/articles/{article}/quick-polish/apply（0 模型调用，按用户确认保存新版本或另存草稿）
 */
class ArticleQuickPolishController extends Controller
{
    public function __construct(
        private readonly ArticleGeoQuickPolishService $quickPolish,
        private readonly ArticlePolishCheckpoint $checkpoint,
        private readonly AssistUsageRecorder $assistRecorder,
    ) {}

    public function claim(Request $request, Article $article): JsonResponse
    {
        $this->ensureCurrentTenantArticle($article);

        $validated = $request->validate([
            'payload' => ['required', 'array'],
            'payload.depth' => ['nullable', 'string', 'in:light,standard,deep'],
            'payload.custom_instructions' => ['nullable', 'string', 'max:1500'],
            'payload.target_market' => ['nullable', 'string', 'in:domestic,global,bilingual'],
            'request_key' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_.:-]{1,160}$/'],
        ]);

        $tenantId = IdempotencyService::currentTenantId();
        $userId = (int) $request->user()->id;
        $articleId = (int) $article->id;
        $routeKey = $this->polishRouteKey($articleId);
        $hash = IdempotencyService::requestHash($validated['payload']);
        $candidate = $validated['request_key'] ?? 'article-polish-'.bin2hex(random_bytes(24));

        $claim = DB::transaction(function () use ($tenantId, $userId, $articleId, $routeKey, $hash, $candidate): array {
            DB::table('article_polish_claims')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'article_id' => $articleId,
                'request_hash' => $hash,
                'request_key' => $candidate,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $row = DB::table('article_polish_claims')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $userId)
                ->where('article_id', $articleId)
                ->where('request_hash', $hash)
                ->lockForUpdate()
                ->first();

            $unseen = ApiIdempotencyKey::query()
                ->where('tenant_id', $tenantId)
                ->where('user_id', $userId)
                ->where('route_key', $routeKey)
                ->where('request_hash', $hash)
                ->whereNull('client_seen_at')
                ->where(function ($query): void {
                    $query->whereNull('response_status')->orWhereNotIn('response_status', [402, 422]);
                })
                ->orderBy('id')
                ->limit(2)
                ->get();

            if ($unseen->count() > 1) {
                return ['conflict' => true];
            }

            $old = ApiIdempotencyKey::query()
                ->where('tenant_id', $tenantId)
                ->where('user_id', $userId)
                ->where('route_key', $routeKey)
                ->where('idempotency_key', $row->request_key)
                ->first();

            $safeUnsent = in_array($old?->response_status, [402, 422], true);
            $key = $unseen->first()?->idempotency_key
                ?? ($row->released_at === null && ! $safeUnsent ? $row->request_key : $candidate);

            if ($row->request_key !== $key || $row->released_at !== null) {
                DB::table('article_polish_claims')
                    ->where('id', $row->id)
                    ->update([
                        'request_key' => $key,
                        'released_at' => null,
                        'updated_at' => now(),
                    ]);
            }

            return [
                'request_key' => $key,
                'accepted' => $unseen->isNotEmpty(),
            ];
        });

        if (isset($claim['conflict'])) {
            return response()->json([
                'message' => '本文存在多笔未确认的同参数轻改请求，请先核对历史记录，本次未发送。',
            ], 409);
        }

        return response()->json([
            'object' => 'article_quick_polish_claim',
            'ok' => true,
            'article_id' => $articleId,
        ] + $claim);
    }

    public function polish(Request $request, Article $article): JsonResponse
    {
        $this->ensureCurrentTenantArticle($article);

        $validated = $request->validate([
            'depth' => ['nullable', 'string', 'in:light,standard,deep'],
            'custom_instructions' => ['nullable', 'string', 'max:1500'],
            'target_market' => ['nullable', 'string', 'in:domestic,global,bilingual'],
        ]);

        $attemptKey = $request->header('X-Idempotency-Key');
        if (! is_string($attemptKey) || ! preg_match('/^[A-Za-z0-9_.:-]{1,160}$/', $attemptKey)) {
            throw ValidationException::withMessages([
                'idempotency_key' => '文章轻改需要有效的请求编号，重试请复用原编号。',
            ]);
        }

        $project = Project::query()
            ->where('tenant_id', TenantContext::id())
            ->whereKey($article->project_id)
            ->firstOrFail();

        $depth = (string) ($validated['depth'] ?? ArticleGeoQuickPolishService::DEPTH_STANDARD);
        $taskId = 'assist:'.hash('sha256', json_encode([
            TenantContext::id(),
            (int) $request->user()->id,
            (int) $project->id,
            (int) $article->id,
            'article-quick-polish',
            $attemptKey,
        ], JSON_THROW_ON_ERROR));

        $result = $this->checkpoint->run($request, fn (): array => $this->quickPolish->polish(
            $article,
            $project,
            $validated,
            ['task_id' => $taskId, 'step_id' => 'quick-polish'],
        ));

        $replayed = (bool) ($result['replayed'] ?? false);

        if (($result['pending'] ?? false) === true) {
            if (! $replayed && ($result['call_result'] ?? null) !== null) {
                $this->assistRecorder->record(
                    (int) $project->id,
                    (int) $request->user()->id,
                    $result['call_result'],
                    'ai-assist-article-polish',
                    '文章 GEO 轻改快改',
                    SkillCategory::GeoContentProduction,
                    ['article_id' => (int) $article->id, 'depth' => $depth],
                );
            }

            $httpStatus = $replayed || (int) data_get($result['call_result']?->gateway, 'http_status') === 409
                ? 409
                : 202;

            return response()->json([
                'object' => 'article_quick_polish',
                'article_id' => (int) $article->id,
                'pending' => true,
                'frozen' => true,
                'action' => 'idempotency_result_pending',
                'message' => '本次轻改发送状态未知，已冻结当前请求防止重复扣费；原文章未修改，也不会自动重发。',
            ], $httpStatus);
        }

        if (isset($result['error'])) {
            if (! $replayed && ($result['call_result'] ?? null) !== null) {
                $this->assistRecorder->record(
                    (int) $project->id,
                    (int) $request->user()->id,
                    $result['call_result'],
                    'ai-assist-article-polish',
                    '文章 GEO 轻改快改',
                    SkillCategory::GeoContentProduction,
                    ['article_id' => (int) $article->id, 'depth' => $depth, 'invalid_output' => true],
                );
            }

            return response()->json([
                'message' => (string) $result['error'],
                'error_code' => (string) ($result['error_code'] ?? 'polish_failed'),
                'pending' => false,
            ], 422);
        }

        if (($result['call_result'] ?? null) !== null) {
            $charged = $this->assistRecorder->record(
                (int) $project->id,
                (int) $request->user()->id,
                $result['call_result'],
                'ai-assist-article-polish',
                '文章 GEO 轻改快改',
                SkillCategory::GeoContentProduction,
                ['article_id' => (int) $article->id, 'depth' => $depth],
            );
            if ($charged === null) {
                return response()->json([
                    'object' => 'article_quick_polish',
                    'article_id' => (int) $article->id,
                    'pending' => true,
                    'action' => 'idempotency_result_pending',
                    'message' => '模型改写已生成，用量记账待恢复；原文章尚未写入。',
                ], 503);
            }
        }

        return response()->json([
            'object' => 'article_quick_polish',
            'pending' => false,
            'article_id' => (int) $article->id,
            'project_id' => (int) $project->id,
            'article_version' => (int) ($article->version ?? 1),
            'depth' => $result['depth'],
            'target_market' => $result['target_market'],
            'polished' => $result['polished'],
            'readiness_comparison' => $result['readiness_comparison'],
            'before_fact_consistency' => $result['before_fact_consistency'],
            'after_fact_consistency' => $result['after_fact_consistency'],
            'usage' => $result['usage'],
        ]);
    }

    public function seen(Request $request, Article $article): JsonResponse
    {
        $this->ensureCurrentTenantArticle($article);

        $validated = $request->validate([
            'request_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_.:-]{1,160}$/'],
        ]);

        $tenantId = IdempotencyService::currentTenantId();
        $userId = (int) $request->user()->id;
        $articleId = (int) $article->id;
        $routeKey = $this->polishRouteKey($articleId);

        $row = ApiIdempotencyKey::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('route_key', $routeKey)
            ->where('idempotency_key', $validated['request_key'])
            ->first();

        $body = json_decode((string) $row?->response_body, true);
        $polished = is_array($body) ? ($body['polished'] ?? null) : null;

        if (
            ! $row
            || $row->response_status !== 200
            || ($body['object'] ?? null) !== 'article_quick_polish'
            || ($body['pending'] ?? true) !== false
            || (int) ($body['article_id'] ?? 0) !== $articleId
            || ! is_array($polished)
            || ! is_string($polished['body_markdown'] ?? null)
            || trim($polished['body_markdown']) === ''
        ) {
            return response()->json([
                'message' => '原轻改结果尚未核实完成，不能确认送达。',
            ], 409);
        }

        DB::transaction(function () use ($tenantId, $userId, $articleId, $row): void {
            ApiIdempotencyKey::query()
                ->whereKey($row->id)
                ->whereNull('client_seen_at')
                ->update([
                    'client_seen_at' => now(),
                    'updated_at' => now(),
                ]);

            DB::table('article_polish_claims')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $userId)
                ->where('article_id', $articleId)
                ->where('request_hash', $row->request_hash)
                ->where('request_key', $row->idempotency_key)
                ->whereNull('released_at')
                ->update([
                    'released_at' => now(),
                    'updated_at' => now(),
                ]);
        });

        return response()->json([
            'object' => 'article_quick_polish_seen',
            'ok' => true,
        ]);
    }

    /**
     * POST /api/v1/articles/{article}/quick-polish/apply
     * 仅持久化用户确认的改写内容（0 次模型调用）。
     * - mode=new_version: 原子递增 version + ArticleVersion 快照 + 已发布/已审/待审强制退回 draft 并清空审批戳；
     * - mode=new_draft: 创建同项目 status=draft, source_type=draft 新文章并记录初始版本快照。
     */
    public function apply(Request $request, Article $article): JsonResponse
    {
        $this->ensureCurrentTenantArticle($article);

        $validated = $request->validate([
            'mode' => ['required', 'string', 'in:new_version,new_draft'],
            'title' => ['required', 'string', 'max:500'],
            'body_markdown' => ['required', 'string', 'min:20', 'max:300000'],
            'summary' => ['nullable', 'string', 'max:2000'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:500'],
        ]);

        $title = trim((string) $validated['title']);
        $bodyMarkdown = (string) $validated['body_markdown'];
        if ($title === '' || trim($bodyMarkdown) === '') {
            throw ValidationException::withMessages([
                'body_markdown' => '改写标题与正文不能为空。',
            ]);
        }

        $summary = array_key_exists('summary', $validated) && is_string($validated['summary'])
            ? (trim($validated['summary']) ?: null)
            : $article->summary;
        $seoTitle = array_key_exists('seo_title', $validated) && is_string($validated['seo_title'])
            ? (trim($validated['seo_title']) ?: null)
            : $article->seo_title;
        $seoDescription = array_key_exists('seo_description', $validated) && is_string($validated['seo_description'])
            ? (trim($validated['seo_description']) ?: null)
            : $article->seo_description;
        $wordCount = mb_strlen(strip_tags($bodyMarkdown), 'UTF-8');
        $actorId = (int) $request->user()->id;

        if ($validated['mode'] === 'new_draft') {
            [$draft, $snapshot] = DB::transaction(function () use ($article, $actorId, $title, $bodyMarkdown, $summary, $seoTitle, $seoDescription, $wordCount): array {
                $created = Article::create([
                    'project_id' => $article->project_id,
                    'author_id' => $actorId,
                    'byline_author_id' => $article->byline_author_id,
                    'category' => $article->category,
                    'category_id' => $article->category_id,
                    'content_type' => $article->content_type ?: 'general',
                    'status' => 'draft',
                    'source_type' => 'draft',
                    'title' => $title,
                    'summary' => $summary,
                    'body_markdown' => $bodyMarkdown,
                    'seo_title' => $seoTitle,
                    'seo_description' => $seoDescription,
                    'word_count' => $wordCount,
                    'version' => 1,
                    'metadata' => [
                        'quick_polish_from_article_id' => (int) $article->id,
                        'quick_polish_from_version' => (int) ($article->version ?? 1),
                    ],
                ]);

                $initialVersion = $created->snapshotVersion($actorId);

                return [$created, $initialVersion];
            });

            $draft->load(['project:id,name', 'author:id,name', 'reviewer:id,name', 'category:id,name', 'bylineAuthor:id,name', 'skillExecution:id,skill_id,skill_name,status']);

            return response()->json([
                'object' => 'article_quick_polish_applied',
                'mode' => 'new_draft',
                'model_calls' => 0,
                'source_article_id' => (int) $article->id,
                'version_snapshot_id' => (int) $snapshot->id,
                'article' => $this->articlePayload($draft),
            ], 201);
        }

        [$updatedArticle, $newVersionSnapshot] = DB::transaction(function () use ($article, $actorId, $title, $bodyMarkdown, $summary, $seoTitle, $seoDescription, $wordCount): array {
            $locked = Article::query()
                ->where('tenant_id', TenantContext::id())
                ->whereKey($article->id)
                ->lockForUpdate()
                ->firstOrFail();

            $currentVersionNum = (int) ($locked->version ?? 1);
            if (! $locked->versions()->where('version', $currentVersionNum)->exists()) {
                $locked->snapshotVersion($actorId);
            }

            Article::where('id', $locked->id)->increment('version');
            $locked->refresh();

            $updates = [
                'title' => $title,
                'body_markdown' => $bodyMarkdown,
                'summary' => $summary,
                'seo_title' => $seoTitle,
                'seo_description' => $seoDescription,
                'word_count' => $wordCount,
            ];

            // 与 ArticleController::update 严格同口径：已提交审核、已审批、已发布文章修改后强制退回 draft，绝不自动发布
            if (in_array($locked->status, ['pending', 'approved', 'published'], true)) {
                $updates['status'] = 'draft';
                $updates['submitted_for_review_at'] = null;
                $updates['reviewed_by'] = null;
                $updates['reviewed_at'] = null;
                $updates['review_notes'] = null;
            }

            $locked->update($updates);
            $locked->refresh();

            $snapshot = $locked->snapshotVersion($actorId);

            return [$locked, $snapshot];
        });

        $updatedArticle->load(['project:id,name', 'author:id,name', 'reviewer:id,name', 'category:id,name', 'bylineAuthor:id,name', 'skillExecution:id,skill_id,skill_name,status']);

        return response()->json([
            'object' => 'article_quick_polish_applied',
            'mode' => 'new_version',
            'model_calls' => 0,
            'version_snapshot_id' => (int) $newVersionSnapshot->id,
            'article' => $this->articlePayload($updatedArticle),
        ]);
    }

    private function polishRouteKey(int $articleId): string
    {
        return "api/v1/articles/{$articleId}/quick-polish";
    }

    private function ensureCurrentTenantArticle(Article $article): void
    {
        if ((int) $article->tenant_id !== (int) TenantContext::id()) {
            abort(404);
        }

        if (! $article->project()->exists()) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function articlePayload(Article $article): array
    {
        $metadata = OperationalTextRedactor::redactOperationalFields($article->metadata ?? []);

        return [
            'id' => $article->id,
            'project_id' => $article->project_id,
            'project' => $article->project,
            'author_id' => $article->author_id,
            'author' => $article->author,
            'title' => $article->title,
            'slug' => $article->slug,
            'summary' => $article->summary,
            'body_markdown' => OperationalTextRedactor::redact($article->body_markdown, truncate: false),
            'content_type' => $article->content_type,
            'category' => $article->category,
            'category_id' => $article->category_id,
            'category_detail' => $article->category_id ? [
                'id' => $article->category?->id,
                'name' => $article->category?->name,
                'slug' => $article->category?->slug,
            ] : null,
            'byline_author_id' => $article->byline_author_id,
            'byline_author' => $article->bylineAuthor ? [
                'id' => $article->bylineAuthor->id,
                'name' => $article->bylineAuthor->name,
                'avatar_url' => $article->bylineAuthor->avatar_url,
            ] : null,
            'status' => $article->status,
            'source_type' => $article->source_type,
            'source_label' => match ($article->source_type) {
                'geo_analysis' => '综合诊断',
                'skill_execution' => '技能产物',
                'draft' => '草稿',
                default => '手动内容',
            },
            'source_skill' => $article->source_skill,
            'skill_execution_id' => $article->skill_execution_id,
            'source_execution' => $article->skillExecution,
            'structured' => $metadata['structured'] ?? null,
            'quality_score' => $article->quality_score,
            'word_count' => $article->word_count,
            'version' => $article->version,
            'seo' => [
                'title' => $article->seo_title,
                'description' => $article->seo_description,
                'canonical_url' => $article->canonical_url,
                'og_title' => $article->og_title,
                'og_description' => $article->og_description,
                'og_image' => $article->og_image,
            ],
            'reviewed_by' => $article->reviewed_by,
            'reviewer' => $article->reviewer,
            'submitted_for_review_at' => $article->submitted_for_review_at?->toISOString(),
            'reviewed_at' => $article->reviewed_at?->toISOString(),
            'review_notes' => OperationalTextRedactor::redact($article->review_notes, truncate: false),
            'flagged_sensitive' => (bool) $article->flagged_sensitive,
            'distribution_blocked_reason' => $article->distribution_blocked_reason,
            'metadata' => $metadata,
            'download_url' => "/api/v1/articles/{$article->id}/download",
            'created_at' => $article->created_at?->toISOString(),
            'updated_at' => $article->updated_at?->toISOString(),
            'published_at' => $article->published_at?->toISOString(),
        ];
    }
}
