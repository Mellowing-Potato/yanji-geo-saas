<?php

namespace App\Services\Geo\PublicationCheck;

use App\Models\Article;
use App\Models\ArticlePublication;
use App\Models\ManualPublication;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\ProjectPublicationCheck;
use App\Models\ProjectRemediationBrief;
use App\Services\Geo\FactCards\BrandFactPageConsistencyService;
use App\Services\Geo\Remediation\ContentRemediationBriefService;
use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;
use App\Services\Publishing\PublicationPlatform;
use App\Services\SkillAgent\PageFactExtractor;
use App\Support\InstanceConfiguration;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use League\Uri\Exceptions\SyntaxError;
use League\Uri\UriString;
use Throwable;

/**
 * GEO-08：发布后可抓取与事实漂移只读复核服务（零额外模型调用）。
 *
 * 红线契约：
 *  1. 严格排除草稿与未完成记录：仅允许核查本项目已确认公开的发布记录
 *     （ArticlePublication.status=published / ManualPublication.status=completed /
 *      已登记合法 published_url 的 GEO-03 简报），草稿 URL 绝不进入公开核查；
 *  2. 全部 HTTP 抓取与每跳重定向必须经 SafeOutboundHttpClient::withEnforcement() + SecureHttpFactory
 *     （≤2MB、≤3 跳、15s 超时），私网/回环/云元数据/重定向内网/超体积一律拦截且绝不落库伪造通过；
 *  3. 遇到 401/403/429 或登录墙/验证码页面绝不绕过，必须标为 unverifiable_blocked（不可验证），
 *     严禁误判成“内容已消失”；
 *  4. 抓取成功仅表示只读 HTTP 可读到页面正文，绝不宣称已被搜索引擎收录或被 AI 引用；
 *  5. 每次复核新增不可变快照（project_publication_checks 禁止原地修改），与同来源上一份有效快照及
 *     GEO-05 已审批品牌事实卡做确定性差异与事实漂移比对，一键转入 GEO-03 待审简报且绝不自动改写文章发布状态。
 */
final class PublicationDriftCheckService
{
    public const CRAWL_DISCLAIMER = '只读抓取成功仅说明当前请求可读取页面 HTML，不等于已被搜索引擎收录或被 AI 引用；遇到 403、登录墙或验证码时仅标为「不可验证」，绝不误判为内容消失。';

    private const MAX_HTML_BYTES = 2_097_152;

    private const MAX_REDIRECTS = 3;

    private const TIMEOUT_SECONDS = 15;

    private const CONNECT_TIMEOUT_SECONDS = 8;

    private const EXCERPT_MAX_CHARS = 320;

    /** @var list<string> */
    private const INTERNAL_REASON_CODES = [
        'secure_pending_request_required',
        'generic_http_middleware_forbidden',
        'fixed_context_unauthorized',
        'invalid_request_policy',
        'pinning_unavailable',
    ];

    /**
     * 常见反爬/人机验证/登录墙 HTML 信号（仅用于诚实标为 unverifiable_blocked，绝不尝试绕过）。
     *
     * @var list<string>
     */
    private const CHALLENGE_OR_LOGIN_MARKERS = [
        'cf-turnstile',
        'challenges.cloudflare.com',
        'just a moment...',
        'checking your browser',
        'g-recaptcha',
        'hcaptcha',
        'captcha-delivery',
        'verify you are human',
        'please verify you are a human',
        '人机验证',
        '安全验证',
        '请先登录',
        '登录后查看',
        'sign in to continue',
        'log in to continue',
    ];

    public function __construct(
        private readonly SafeOutboundHttpClient $safeHttp,
        private readonly SecureHttpFactory $http,
        private readonly PageFactExtractor $extractor,
        private readonly ContentRemediationBriefService $briefService,
        private readonly ProjectExternalPublicLinkService $externalLinks = new ProjectExternalPublicLinkService,
        private readonly BrandFactPageConsistencyService $factConsistency = new BrandFactPageConsistencyService,
    ) {}

    /**
     * 列出本项目可复核的已登记公开链接，并明示已排除的草稿/未完成记录数。
     *
     * @return array<string, mixed>
     */
    public function listTargets(Project $project): array
    {
        $this->assertTenantOwnership($project);

        $articleIds = Article::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $articlesById = $articleIds !== []
            ? Article::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereIn('id', $articleIds)
                ->get(['id', 'title', 'status', 'version'])
                ->keyBy('id')
            : collect();

        $targets = [];
        $excludedDrafts = 0;

        // 1. 自动/渠道发布记录：仅 status=published 且有合法 http(s) remote_url
        if ($articleIds !== []) {
            $pubs = ArticlePublication::query()
                ->where('tenant_id', $project->tenant_id)
                ->whereIn('article_id', $articleIds)
                ->with('channel:id,name,type')
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->limit(100)
                ->get();

            foreach ($pubs as $pub) {
                $url = $this->validPublicHttpUrl($pub->remote_url);
                if ($pub->status !== ArticlePublication::STATUS_PUBLISHED || $url === null) {
                    $excludedDrafts++;
                    continue;
                }
                $art = $articlesById->get($pub->article_id);
                $targets[] = [
                    'source_type' => ProjectPublicationCheck::SOURCE_ARTICLE_PUBLICATION,
                    'source_id' => (int) $pub->id,
                    'source_label' => '渠道已发布'.($pub->channel?->name ? ' · '.$pub->channel->name : ''),
                    'url' => $url,
                    'article_id' => (int) $pub->article_id,
                    'article_title' => $art ? (string) $art->title : null,
                    'article_version' => $art ? (int) ($art->version ?? 1) : null,
                    'published_at' => $pub->published_at?->toIso8601String() ?? $pub->updated_at?->toIso8601String(),
                ];
            }

            // 2. 人工发布回执：仅 status=completed 且有合法 http(s) completion_url（严禁 draft_url）
            $manuals = ManualPublication::query()
                ->where('tenant_id', $project->tenant_id)
                ->whereIn('article_id', $articleIds)
                ->orderByDesc('status_changed_at')
                ->orderByDesc('id')
                ->limit(100)
                ->get();

            foreach ($manuals as $manual) {
                $url = $this->validPublicHttpUrl($manual->completion_url);
                if ($manual->status !== ManualPublication::STATUS_COMPLETED || $url === null) {
                    $excludedDrafts++;
                    continue;
                }
                $art = $articlesById->get($manual->article_id);
                $rawPlatform = trim((string) $manual->platform);
                $platform = $rawPlatform !== ''
                    ? PublicationPlatform::label($rawPlatform, $manual->custom_platform)
                    : trim((string) $manual->custom_platform);
                $targets[] = [
                    'source_type' => ProjectPublicationCheck::SOURCE_MANUAL_PUBLICATION,
                    'source_id' => (int) $manual->id,
                    'source_label' => '人工发布回执'.($platform !== '' ? ' · '.$platform : ''),
                    'url' => $url,
                    'article_id' => $manual->article_id ? (int) $manual->article_id : null,
                    'article_title' => $art ? (string) $art->title : null,
                    'article_version' => $art ? (int) ($art->version ?? 1) : null,
                    'published_at' => $manual->status_changed_at?->toIso8601String() ?? $manual->updated_at?->toIso8601String(),
                ];
            }
        }

        // 3. GEO-03 纠偏简报中已登记真实公开链接的条目（若关联文章仍为 draft 且未登记 content_published_at 则排除）
        if (Schema::hasTable('project_remediation_briefs')) {
            $briefs = ProjectRemediationBrief::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereNotNull('published_url')
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->limit(50)
                ->get();

            foreach ($briefs as $brief) {
                $url = $this->validPublicHttpUrl($brief->published_url);
                if ($url === null || $brief->status === ProjectRemediationBrief::STATUS_DRAFT) {
                    $excludedDrafts++;
                    continue;
                }
                $art = $brief->target_article_id ? $articlesById->get($brief->target_article_id) : null;
                $targets[] = [
                    'source_type' => ProjectPublicationCheck::SOURCE_REMEDIATION_BRIEF,
                    'source_id' => (int) $brief->id,
                    'source_label' => '翻新简报公开链接 #'.$brief->id,
                    'url' => $url,
                    'article_id' => $brief->target_article_id ? (int) $brief->target_article_id : null,
                    'article_title' => $art ? (string) $art->title : (string) $brief->title,
                    'article_version' => $brief->target_article_version_after
                        ? (int) $brief->target_article_version_after
                        : ($art ? (int) ($art->version ?? 1) : null),
                    'published_at' => $brief->content_published_at?->toIso8601String() ?? $brief->updated_at?->toIso8601String(),
                ];
            }
        }

        // 4. GEO-08B 快捷登记的外部公开链接（已验证公开 http(s) URL）
        foreach ($this->externalLinks->list($project) as $extLink) {
            $url = $this->validPublicHttpUrl($extLink['url']);
            if ($url === null) {
                continue;
            }
            $platform = trim((string) ($extLink['platform_label'] ?? ''));
            $targets[] = [
                'source_type' => ProjectPublicationCheck::SOURCE_EXTERNAL_LINK,
                'source_id' => (int) $extLink['id'],
                'source_label' => '快捷登记公开链接'.($platform !== '' ? ' · '.$platform : ''),
                'url' => $url,
                'article_id' => null,
                'article_title' => $extLink['title'],
                'article_version' => null,
                'published_at' => $extLink['published_at'] ?? $extLink['created_at'],
            ];
        }

        // 附带每个目标最近一次不可变复核摘要
        $latestByKey = $this->loadLatestCheckByTargetKey($project);
        foreach ($targets as &$target) {
            $key = $target['source_type'].':'.$target['source_id'];
            $latest = $latestByKey[$key] ?? null;
            $target['latest_check'] = $latest ? $this->serializeCheck($latest, null) : null;
        }
        unset($target);

        return [
            'project' => [
                'id' => (int) $project->id,
                'name' => (string) $project->name,
                'brand_name' => (string) ($project->brand_name ?? ''),
            ],
            'targets' => array_values($targets),
            'excluded_draft_count' => $excludedDrafts,
            'disclaimers' => [
                'crawl' => self::CRAWL_DISCLAIMER,
                'draft_boundary' => '草稿、排队中、失败记录与仅含 draft_url 的草稿箱链接均已排除，不会进入公开页复核。',
            ],
        ];
    }

    /**
     * 列出本项目历史不可变复核快照列表。
     *
     * @param  array{source_type?:?string,source_id?:?int,status?:?string,limit?:?int}  $filters
     * @return array<string, mixed>
     */
    public function listChecks(Project $project, array $filters = []): array
    {
        $this->assertTenantOwnership($project);

        $limit = min(50, max(1, (int) ($filters['limit'] ?? 25)));
        $query = ProjectPublicationCheck::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('checked_at')
            ->orderByDesc('id');

        if (! empty($filters['source_type']) && in_array($filters['source_type'], ProjectPublicationCheck::SOURCE_TYPES, true)) {
            $query->where('source_type', (string) $filters['source_type']);
        }
        if (! empty($filters['source_id']) && (int) $filters['source_id'] > 0) {
            $query->where('source_id', (int) $filters['source_id']);
        }
        if (! empty($filters['status']) && in_array($filters['status'], ProjectPublicationCheck::CHECK_STATUSES, true)) {
            $query->where('check_status', (string) $filters['status']);
        }

        $rows = $query->limit($limit)->get();
        $linkedBriefs = $this->mapCheckIdsToRemediationBriefIds($project);

        return [
            'data' => $rows->map(fn (ProjectPublicationCheck $check): array => $this->serializeCheck(
                $check,
                $linkedBriefs[(int) $check->id] ?? null,
            ))->values()->all(),
            'disclaimers' => [
                'crawl' => self::CRAWL_DISCLAIMER,
            ],
        ];
    }

    /**
     * 对本项目一条已确认公开的发布记录执行一次只读复核并写入不可变快照。
     */
    public function runCheck(
        Project $project,
        string $sourceType,
        int $sourceId,
        ?int $actorId = null,
    ): ProjectPublicationCheck {
        $this->assertTenantOwnership($project);

        $resolved = $this->resolveEligibleTarget($project, $sourceType, $sourceId);
        $targetUrl = $resolved['url'];
        $article = $resolved['article'];
        $articleVersion = $resolved['article_version'];

        $enforcedOutbound = $this->safeHttp->withEnforcement();
        $redirectChain = [];
        $currentHopFrom = $targetUrl;
        $finalUrl = $targetUrl;
        $captureRedirect = static function (string $redirectUrl) use (&$redirectChain, &$currentHopFrom, &$finalUrl): void {
            $redirectChain[] = [
                'hop' => count($redirectChain) + 1,
                'from' => $currentHopFrom,
                'to' => $redirectUrl,
            ];
            $currentHopFrom = $redirectUrl;
            $finalUrl = $redirectUrl;
        };

        try {
            $response = $enforcedOutbound->get(
                $this->request(self::TIMEOUT_SECONDS, 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.5'),
                $targetUrl,
                self::MAX_HTML_BYTES,
                self::MAX_REDIRECTS,
                redirectValidator: $captureRedirect,
            );
        } catch (OutboundRequestBlockedException $exception) {
            throw $this->translateBlockedException($targetUrl, $exception);
        } catch (OutboundRequestFailedException) {
            throw new PublicationCheckBlockedException(
                'timeout',
                __('page_audit.fetch.timeout', ['seconds' => self::TIMEOUT_SECONDS]),
                'transport_failed',
            );
        } catch (Throwable $exception) {
            Log::error('PublicationDriftCheckService: unexpected fetch failure', [
                'project_id' => $project->id,
                'host' => parse_url($targetUrl, PHP_URL_HOST),
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            throw new PublicationCheckBlockedException('unknown', __('page_audit.fetch.unknown'));
        }

        $checkedAt = CarbonImmutable::now();
        $statusCode = $response->status();
        $contentType = strtolower(trim((string) $response->header('Content-Type')));
        $xRobotsTag = trim((string) $response->header('X-Robots-Tag'));
        $rawBody = (string) $response->body();
        $isHtml = $contentType === '' || $this->looksLikeHtml($contentType);

        // 查找同来源上一份可解析的成功/漂移快照用于差异对比（不可变串联）
        $previousCheck = ProjectPublicationCheck::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->whereIn('check_status', [
                ProjectPublicationCheck::STATUS_OK,
                ProjectPublicationCheck::STATUS_DRIFT_DETECTED,
            ])
            ->orderByDesc('checked_at')
            ->orderByDesc('id')
            ->first();

        // 1. 401/403/429：明确标为 unverifiable_blocked，绝不误判成页面消失！
        if (in_array($statusCode, [401, 403, 429], true)) {
            return ProjectPublicationCheck::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'created_by' => $actorId,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'article_id' => $article?->id,
                'article_version' => $articleVersion,
                'requested_url' => $targetUrl,
                'final_url' => $finalUrl,
                'redirect_chain' => $redirectChain,
                'http_status' => $statusCode,
                'check_status' => ProjectPublicationCheck::STATUS_UNVERIFIABLE_BLOCKED,
                'status_reason' => 'http_'.$statusCode.'_access_restricted',
                'has_noindex' => false,
                'noindex_signals' => [],
                'canonical_url' => null,
                'canonical_status' => 'not_applicable',
                'page_title' => null,
                'h1_text' => null,
                'content_fingerprint' => null,
                'content_excerpt' => null,
                'word_count' => 0,
                'previous_check_id' => $previousCheck?->id,
                'diff_summary' => [
                    'has_drift' => false,
                    'unverifiable' => true,
                    'items' => [],
                    'summary_text' => sprintf(
                        '目标站点返回 HTTP %d（受登录、频控或反爬策略限制），本次标为「不可验证」，绝不误判为页面内容已消失；本工具不尝试绕过登录或人机验证。',
                        $statusCode,
                    ),
                ],
                'fact_drift_findings' => [],
                'checked_at' => $checkedAt,
            ]);
        }

        // 2. 404/410/其他 4xx/5xx 或非 HTML/空响应
        if ($statusCode >= 400 || ! $isHtml || trim($rawBody) === '') {
            $reason = match (true) {
                $statusCode === 404 => 'http_404_not_found',
                $statusCode === 410 => 'http_410_gone',
                $statusCode >= 500 => 'http_'.$statusCode.'_server_error',
                $statusCode >= 400 => 'http_'.$statusCode.'_client_error',
                ! $isHtml => 'non_html_response',
                default => 'empty_response_body',
            };

            $summaryText = match (true) {
                $statusCode === 404 || $statusCode === 410 => sprintf('目标公开链接返回 HTTP %d，页面可能已下线、改址或被删除。', $statusCode),
                $statusCode >= 400 => sprintf('目标公开链接返回 HTTP %d 错误，未能读取正常网页正文。', $statusCode),
                ! $isHtml => sprintf('目标响应类型为 %s（非 HTML 网页），无法提取正文与规范标签。', $contentType),
                default => '目标公开链接返回空正文，无法核验页面内容。',
            };

            return ProjectPublicationCheck::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'created_by' => $actorId,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'article_id' => $article?->id,
                'article_version' => $articleVersion,
                'requested_url' => $targetUrl,
                'final_url' => $finalUrl,
                'redirect_chain' => $redirectChain,
                'http_status' => $statusCode,
                'check_status' => ProjectPublicationCheck::STATUS_MISSING_OR_ERROR,
                'status_reason' => $reason,
                'has_noindex' => false,
                'noindex_signals' => [],
                'canonical_url' => null,
                'canonical_status' => 'not_applicable',
                'page_title' => null,
                'h1_text' => null,
                'content_fingerprint' => null,
                'content_excerpt' => null,
                'word_count' => 0,
                'previous_check_id' => $previousCheck?->id,
                'diff_summary' => [
                    'has_drift' => true,
                    'items' => [[
                        'code' => $reason,
                        'severity' => 'high',
                        'message' => $summaryText,
                    ]],
                    'summary_text' => $summaryText,
                ],
                'fact_drift_findings' => [],
                'checked_at' => $checkedAt,
            ]);
        }

        // 3. 2xx HTML 中检测反爬人机验证 / 登录墙特征（同样诚实标 unverifiable_blocked，不误判消失）
        $challengeMarker = $this->detectChallengeOrLoginWall($rawBody);
        if ($challengeMarker !== null) {
            return ProjectPublicationCheck::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'created_by' => $actorId,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'article_id' => $article?->id,
                'article_version' => $articleVersion,
                'requested_url' => $targetUrl,
                'final_url' => $finalUrl,
                'redirect_chain' => $redirectChain,
                'http_status' => $statusCode,
                'check_status' => ProjectPublicationCheck::STATUS_UNVERIFIABLE_BLOCKED,
                'status_reason' => 'captcha_or_login_wall',
                'has_noindex' => false,
                'noindex_signals' => [],
                'canonical_url' => null,
                'canonical_status' => 'not_applicable',
                'page_title' => null,
                'h1_text' => null,
                'content_fingerprint' => null,
                'content_excerpt' => null,
                'word_count' => 0,
                'previous_check_id' => $previousCheck?->id,
                'diff_summary' => [
                    'has_drift' => false,
                    'unverifiable' => true,
                    'matched_marker' => $challengeMarker,
                    'items' => [],
                    'summary_text' => sprintf(
                        '目标页面返回人机验证或登录墙提示（命中特征：%s），本次标为「不可验证」，绝不误判为页面内容已消失；本工具不绕过登录或验证码。',
                        $challengeMarker,
                    ),
                ],
                'fact_drift_findings' => [],
                'checked_at' => $checkedAt,
            ]);
        }

        // 4. 提取 HTML 结构事实与可见正文
        $facts = $this->extractor->extractForTechnicalAudit($rawBody, $finalUrl, [
            'fetched_at' => $checkedAt->toIso8601String(),
        ]);

        $pageTitle = trim((string) ($facts['head']['title'] ?? ''));
        $h1Text = $this->extractFirstH1($facts['headings'] ?? []);
        $visibleText = trim((string) ($facts['visible_prose_text'] ?? ''));
        if ($visibleText === '') {
            $visibleText = trim((string) ($facts['prose']['first_paint_sample'] ?? ''));
        }
        $normalizedText = preg_replace('/\s+/u', ' ', $visibleText) ?? $visibleText;
        $wordCount = mb_strlen($normalizedText, 'UTF-8');
        $contentFingerprint = $wordCount > 0 ? hash('sha256', mb_strtolower($normalizedText, 'UTF-8')) : null;
        $excerpt = $wordCount > 0
            ? (mb_strlen($normalizedText, 'UTF-8') > self::EXCERPT_MAX_CHARS
                ? mb_substr($normalizedText, 0, self::EXCERPT_MAX_CHARS - 1, 'UTF-8').'…'
                : $normalizedText)
            : null;

        $noindexSignals = $this->evaluateNoindexSignals(
            $facts['head']['meta_robots'] ?? null,
            $facts['head']['meta_googlebot'] ?? null,
            $xRobotsTag !== '' ? $xRobotsTag : null,
        );
        $hasNoindex = $noindexSignals !== [];

        $canonicalInfo = $this->evaluateCanonical($facts['head']['canonical'] ?? null, $finalUrl);

        // 5. 与上一份有效快照 & 本地文章计算结构差异
        $diffItems = $this->computeCrawlAndContentDiff(
            hasNoindex: $hasNoindex,
            noindexSignals: $noindexSignals,
            canonicalInfo: $canonicalInfo,
            pageTitle: $pageTitle,
            h1Text: $h1Text,
            contentFingerprint: $contentFingerprint,
            wordCount: $wordCount,
            previousCheck: $previousCheck,
            article: $article,
        );

        // 6. 与 GEO-05 品牌事实卡执行确定性事实漂移核对（0 次模型调用）与正向纯文本落地记录
        $factDriftFindings = $this->evaluateBrandFactDrift($project, $normalizedText, $pageTitle, $checkedAt);
        $factPresenceEval = $this->factConsistency->evaluate(
            $project,
            $normalizedText,
            $pageTitle,
            is_array($facts['json_ld_blocks_detail'] ?? null) ? $facts['json_ld_blocks_detail'] : [],
            $checkedAt,
        );
        $brandFactPresence = $factPresenceEval['presence'] ?? BrandFactPageConsistencyService::emptyPresence();

        $hasDrift = $diffItems !== [] || $factDriftFindings !== [];
        $checkStatus = $hasDrift
            ? ProjectPublicationCheck::STATUS_DRIFT_DETECTED
            : ProjectPublicationCheck::STATUS_OK;

        $statusReason = match (true) {
            $hasNoindex => 'noindex_blocking',
            in_array($canonicalInfo['status'], ['cross_page', 'invalid'], true) => 'canonical_drift',
            $factDriftFindings !== [] => 'brand_fact_drift',
            $diffItems !== [] => 'content_or_meta_drift',
            default => 'healthy_readable',
        };

        $summaryParts = [];
        foreach ($diffItems as $item) {
            $summaryParts[] = $item['message'];
        }
        foreach ($factDriftFindings as $finding) {
            $summaryParts[] = $finding['message'];
        }
        $summaryText = $summaryParts !== []
            ? implode('；', array_slice($summaryParts, 0, 4))
            : '只读抓取成功：HTTP 状态正常、无 noindex 阻断、规范链接正常，且未发现与上次快照或已审批品牌事实卡的确定性漂移。';

        return ProjectPublicationCheck::query()->create([
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'created_by' => $actorId,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'article_id' => $article?->id,
            'article_version' => $articleVersion,
            'requested_url' => $targetUrl,
            'final_url' => $finalUrl,
            'redirect_chain' => $redirectChain,
            'http_status' => $statusCode,
            'check_status' => $checkStatus,
            'status_reason' => $statusReason,
            'has_noindex' => $hasNoindex,
            'noindex_signals' => $noindexSignals,
            'canonical_url' => $canonicalInfo['resolved_url'],
            'canonical_status' => $canonicalInfo['status'],
            'page_title' => $pageTitle !== '' ? mb_substr($pageTitle, 0, 500, 'UTF-8') : null,
            'h1_text' => $h1Text !== '' ? mb_substr($h1Text, 0, 500, 'UTF-8') : null,
            'content_fingerprint' => $contentFingerprint,
            'content_excerpt' => $excerpt,
            'word_count' => $wordCount,
            'previous_check_id' => $previousCheck?->id,
            'diff_summary' => [
                'has_drift' => $hasDrift,
                'items' => $diffItems,
                'summary_text' => $summaryText,
                'brand_fact_presence' => $brandFactPresence,
            ],
            'fact_drift_findings' => $factDriftFindings,
            'checked_at' => $checkedAt,
        ]);
    }

    /**
     * 将存在可抓取异常或事实漂移的复核快照一键转为 GEO-03 待审翻新简报（零模型费、不改文章发布状态）。
     */
    public function createRemediationBriefFromCheck(
        Project $project,
        ProjectPublicationCheck $check,
        ?int $actorId = null,
    ): ProjectRemediationBrief {
        $this->assertTenantOwnership($project);
        if ((int) $check->tenant_id !== (int) $project->tenant_id || (int) $check->project_id !== (int) $project->id) {
            abort(404);
        }

        if ($check->check_status === ProjectPublicationCheck::STATUS_UNVERIFIABLE_BLOCKED) {
            throw ValidationException::withMessages([
                'check_id' => '该次复核因目标站点登录/反爬限制处于「不可验证」状态，建议先人工确认链接访问权限，不据此生成内容故障简报。',
            ]);
        }

        $diffItems = is_array($check->diff_summary['items'] ?? null) ? $check->diff_summary['items'] : [];
        $factFindings = is_array($check->fact_drift_findings) ? $check->fact_drift_findings : [];
        if ($check->check_status === ProjectPublicationCheck::STATUS_OK && $diffItems === [] && $factFindings === []) {
            throw ValidationException::withMessages([
                'check_id' => '该次复核未发现可抓取异常或事实漂移，无需创建待修复简报。',
            ]);
        }

        $factsToAdd = [];
        $goalLines = [];
        foreach ($diffItems as $item) {
            if (! empty($item['message'])) {
                $goalLines[] = '• '.(string) $item['message'];
            }
        }
        foreach ($factFindings as $finding) {
            if (! empty($finding['message'])) {
                $goalLines[] = '• '.(string) $finding['message'];
            }
            if (! empty($finding['expected_fact'])) {
                $factsToAdd[] = (string) $finding['expected_fact'];
            }
        }

        $displayUrl = (string) ($check->final_url ?: $check->requested_url);
        $titlePrefix = $factFindings !== [] ? '公开页事实漂移修复' : '公开页可抓取异常修复';
        $pageLabel = $check->page_title ?: $displayUrl;

        return $this->briefService->create($project, [
            'source_type' => ProjectRemediationBrief::SOURCE_PUBLICATION_DRIFT,
            'insight_type' => ProjectRemediationBrief::INSIGHT_PUBLICATION_DRIFT,
            'target_question' => sprintf('已发布公开页巡检：%s', mb_substr($pageLabel, 0, 120, 'UTF-8')),
            'title' => sprintf('%s：%s', $titlePrefix, mb_substr($pageLabel, 0, 60, 'UTF-8')),
            'diagnosis_summary' => (string) ($check->diff_summary['summary_text'] ?? '发布后只读复核检出页面漂移或可抓取异常。'),
            'facts_to_add' => array_values(array_unique($factsToAdd)),
            'materials_to_reference' => [$displayUrl],
            'target_sections' => '检查页面 <head>（robots/canonical）、主标题与正文涉及品牌事实的段落，核实后更新公开页并登记新版本号。',
            'optimization_goals' => implode("\n", $goalLines),
            'target_article_id' => $check->article_id,
            'published_url' => $displayUrl,
            'evidence_snapshot' => [
                'publication_check_id' => (int) $check->id,
            ],
        ], $actorId);
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeCheck(ProjectPublicationCheck $check, ?int $remediationBriefId): array
    {
        return [
            'id' => (int) $check->id,
            'project_id' => (int) $check->project_id,
            'source_type' => (string) $check->source_type,
            'source_id' => (int) $check->source_id,
            'article_id' => $check->article_id,
            'article_version' => $check->article_version,
            'requested_url' => (string) $check->requested_url,
            'final_url' => $check->final_url,
            'redirect_chain' => array_values($check->redirect_chain ?? []),
            'http_status' => $check->http_status,
            'check_status' => (string) $check->check_status,
            'check_status_label' => self::statusLabel((string) $check->check_status),
            'status_reason' => $check->status_reason,
            'has_noindex' => (bool) $check->has_noindex,
            'noindex_signals' => array_values($check->noindex_signals ?? []),
            'canonical_url' => $check->canonical_url,
            'canonical_status' => (string) $check->canonical_status,
            'page_title' => $check->page_title,
            'h1_text' => $check->h1_text,
            'content_fingerprint' => $check->content_fingerprint,
            'content_excerpt' => $check->content_excerpt,
            'word_count' => (int) $check->word_count,
            'previous_check_id' => $check->previous_check_id,
            'diff_summary' => $check->diff_summary ?? ['has_drift' => false, 'items' => [], 'summary_text' => ''],
            'fact_drift_findings' => array_values($check->fact_drift_findings ?? []),
            'brand_fact_presence' => is_array($check->diff_summary['brand_fact_presence'] ?? null)
                ? $check->diff_summary['brand_fact_presence']
                : null,
            'remediation_brief_id' => $remediationBriefId,
            'checked_at' => $check->checked_at?->toIso8601String(),
            'disclaimer' => self::CRAWL_DISCLAIMER,
        ];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            ProjectPublicationCheck::STATUS_OK => '正常可读 · 无已知漂移',
            ProjectPublicationCheck::STATUS_DRIFT_DETECTED => '检出可抓取或事实漂移',
            ProjectPublicationCheck::STATUS_MISSING_OR_ERROR => 'HTTP 异常或页面不可读',
            ProjectPublicationCheck::STATUS_UNVERIFIABLE_BLOCKED => '不可验证（受登录/反爬限制）',
            default => $status,
        };
    }

    /**
     * 解析并强校验一条可复核目标（拒绝草稿、未完成记录、跨项目记录和非法协议）。
     *
     * @return array{url: string, article: ?Article, article_version: ?int}
     */
    private function resolveEligibleTarget(Project $project, string $sourceType, int $sourceId): array
    {
        if (! in_array($sourceType, ProjectPublicationCheck::SOURCE_TYPES, true) || $sourceId <= 0) {
            throw ValidationException::withMessages(['source_type' => '请选择本项目已登记的公开链接来源。']);
        }

        if ($sourceType === ProjectPublicationCheck::SOURCE_ARTICLE_PUBLICATION) {
            $pub = ArticlePublication::query()
                ->where('tenant_id', $project->tenant_id)
                ->with('article')
                ->find($sourceId);

            if (! $pub || ! $pub->article || (int) $pub->article->project_id !== (int) $project->id) {
                abort(404);
            }

            if ($pub->status !== ArticlePublication::STATUS_PUBLISHED) {
                throw new PublicationCheckBlockedException(
                    'draft_not_allowed',
                    '仅允许复核已公开发布（status=published）的渠道发布记录，草稿、排队中、失败或已撤稿记录不得进入公开核查。',
                );
            }

            $rawUrl = trim((string) ($pub->remote_url ?? ''));
            if ($rawUrl === '') {
                throw new PublicationCheckBlockedException(
                    'missing_public_url',
                    '该发布记录尚未登记真实公开 URL，无法执行公开页复核。',
                );
            }

            return [
                'url' => $rawUrl,
                'article' => $pub->article,
                'article_version' => (int) ($pub->article->version ?? 1),
            ];
        }

        if ($sourceType === ProjectPublicationCheck::SOURCE_MANUAL_PUBLICATION) {
            $manual = ManualPublication::query()
                ->where('tenant_id', $project->tenant_id)
                ->with('article')
                ->find($sourceId);

            if (! $manual || ! $manual->article || (int) $manual->article->project_id !== (int) $project->id) {
                abort(404);
            }

            if ($manual->status !== ManualPublication::STATUS_COMPLETED) {
                throw new PublicationCheckBlockedException(
                    'draft_not_allowed',
                    '草稿箱或未完成的人工发布记录不得进入公开页复核，请先确认真实公开链接并完成发布登记。',
                );
            }

            $rawUrl = trim((string) ($manual->completion_url ?? ''));
            if ($rawUrl === '') {
                throw new PublicationCheckBlockedException(
                    'missing_public_url',
                    '该人工发布记录缺少真实公开链接（completion_url），草稿箱链接不作为公开核查目标。',
                );
            }

            return [
                'url' => $rawUrl,
                'article' => $manual->article,
                'article_version' => (int) ($manual->article->version ?? 1),
            ];
        }

        if ($sourceType === ProjectPublicationCheck::SOURCE_EXTERNAL_LINK) {
            $ext = $this->externalLinks->find($project, $sourceId);
            if ($ext === null) {
                abort(404);
            }

            return [
                'url' => (string) $ext['url'],
                'article' => null,
                'article_version' => null,
            ];
        }

        // ProjectRemediationBrief
        $brief = ProjectRemediationBrief::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->with('targetArticle')
            ->find($sourceId);

        if (! $brief) {
            abort(404);
        }

        if ($brief->status === ProjectRemediationBrief::STATUS_DRAFT) {
            throw new PublicationCheckBlockedException(
                'draft_not_allowed',
                '待审草稿状态的翻新简报不得进入公开页复核，请先确认简报并登记真实公开 URL。',
            );
        }

        $rawUrl = trim((string) ($brief->published_url ?? ''));
        if ($rawUrl === '') {
            throw new PublicationCheckBlockedException(
                'missing_public_url',
                '该翻新简报尚未登记真实公开 URL。',
            );
        }

        return [
            'url' => $rawUrl,
            'article' => $brief->targetArticle,
            'article_version' => $brief->target_article_version_after
                ? (int) $brief->target_article_version_after
                : ($brief->targetArticle ? (int) ($brief->targetArticle->version ?? 1) : null),
        ];
    }

    /**
     * @param  list<array{level?:int,text?:string}>  $headings
     */
    private function extractFirstH1(array $headings): string
    {
        foreach ($headings as $heading) {
            if ((int) ($heading['level'] ?? 0) === 1 && trim((string) ($heading['text'] ?? '')) !== '') {
                return trim((string) $heading['text']);
            }
        }

        return '';
    }

    private function detectChallengeOrLoginWall(string $html): ?string
    {
        $lower = mb_strtolower($html, 'UTF-8');
        // 若正文极长（如 > 20KB 纯文章内容偶然提到“人机验证”一词），只在前 16KB 头部/短页检查反爬特征，降低误报。
        $isShortPage = mb_strlen($lower, 'UTF-8') < 16000;
        $strongMarkers = [
            'cf-turnstile',
            'challenges.cloudflare.com',
            'just a moment...',
            'checking your browser',
            'g-recaptcha',
            'hcaptcha',
            'captcha-delivery',
            'verify you are human',
            'please verify you are a human',
        ];
        foreach ($strongMarkers as $marker) {
            if (str_contains($lower, $marker)) {
                return $marker;
            }
        }
        if ($isShortPage) {
            foreach (self::CHALLENGE_OR_LOGIN_MARKERS as $marker) {
                if (str_contains($lower, $marker)) {
                    return $marker;
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function evaluateNoindexSignals(?string $metaRobots, ?string $metaGooglebot, ?string $xRobotsTag): array
    {
        $signals = [];
        $sources = [
            'meta[name="robots"]' => $metaRobots,
            'meta[name="googlebot"]' => $metaGooglebot,
            'HTTP X-Robots-Tag' => $xRobotsTag,
        ];
        foreach ($sources as $label => $raw) {
            if ($raw === null || trim($raw) === '') {
                continue;
            }
            if (preg_match('/\b(noindex|none)\b/i', $raw) === 1) {
                $signals[] = sprintf('%s: %s', $label, trim($raw));
            }
        }

        return $signals;
    }

    /**
     * @return array{status: string, resolved_url: ?string, same_host: ?bool}
     */
    private function evaluateCanonical(?string $rawCanonical, string $finalUrl): array
    {
        if ($rawCanonical === null || trim($rawCanonical) === '') {
            return ['status' => 'missing', 'resolved_url' => null, 'same_host' => null];
        }

        $trimmed = trim($rawCanonical);
        try {
            $resolved = UriString::resolve($trimmed, $finalUrl);
        } catch (SyntaxError) {
            return ['status' => 'invalid', 'resolved_url' => null, 'same_host' => null];
        }

        $scheme = strtolower((string) (parse_url($resolved, PHP_URL_SCHEME) ?: ''));
        $host = strtolower((string) (parse_url($resolved, PHP_URL_HOST) ?: ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return ['status' => 'invalid', 'resolved_url' => $resolved, 'same_host' => false];
        }

        $sameHost = $host === strtolower((string) (parse_url($finalUrl, PHP_URL_HOST) ?: ''));
        if ($this->normalizeComparableUrl($resolved) === $this->normalizeComparableUrl($finalUrl)) {
            return ['status' => 'self', 'resolved_url' => $resolved, 'same_host' => true];
        }

        return ['status' => 'cross_page', 'resolved_url' => $resolved, 'same_host' => $sameHost];
    }

    /**
     * @param  list<string>  $noindexSignals
     * @param  array{status: string, resolved_url: ?string, same_host: ?bool}  $canonicalInfo
     * @return list<array{code: string, severity: string, message: string}>
     */
    private function computeCrawlAndContentDiff(
        bool $hasNoindex,
        array $noindexSignals,
        array $canonicalInfo,
        string $pageTitle,
        string $h1Text,
        ?string $contentFingerprint,
        int $wordCount,
        ?ProjectPublicationCheck $previousCheck,
        ?Article $article,
    ): array {
        $items = [];

        if ($hasNoindex) {
            $items[] = [
                'code' => 'noindex_detected',
                'severity' => 'high',
                'message' => '页面存在 noindex 禁止索引指令（'.implode(' / ', $noindexSignals).'）',
            ];
        }

        if ($canonicalInfo['status'] === 'cross_page') {
            $items[] = [
                'code' => 'canonical_cross_page',
                'severity' => 'medium',
                'message' => sprintf('canonical 指向其他地址（%s），当前页可能让渡索引归属', (string) $canonicalInfo['resolved_url']),
            ];
        } elseif ($canonicalInfo['status'] === 'invalid') {
            $items[] = [
                'code' => 'canonical_invalid',
                'severity' => 'medium',
                'message' => 'canonical 标签格式或协议无效',
            ];
        }

        if ($wordCount < 60) {
            $items[] = [
                'code' => 'thin_or_missing_prose',
                'severity' => 'high',
                'message' => sprintf('静态可读正文极短（仅 %d 字），可能被截断、下线改版或依赖纯前端 JS 渲染', $wordCount),
            ];
        }

        // 与同来源上一份有效快照比对变化
        if ($previousCheck !== null) {
            $prevTitle = trim((string) ($previousCheck->page_title ?? ''));
            if ($prevTitle !== '' && $pageTitle !== '' && $prevTitle !== $pageTitle) {
                $items[] = [
                    'code' => 'title_changed',
                    'severity' => 'medium',
                    'message' => sprintf('页面标题发生变化：「%s」→「%s」', $prevTitle, $pageTitle),
                ];
            }

            if ($previousCheck->canonical_status === 'self' && $canonicalInfo['status'] !== 'self') {
                $items[] = [
                    'code' => 'canonical_regressed',
                    'severity' => 'high',
                    'message' => sprintf('canonical 从自指规范退化为 %s', $canonicalInfo['status']),
                ];
            }

            if (
                $previousCheck->content_fingerprint !== null
                && $contentFingerprint !== null
                && $previousCheck->content_fingerprint !== $contentFingerprint
            ) {
                $prevWords = (int) $previousCheck->word_count;
                if ($prevWords >= 120 && $wordCount < (int) floor($prevWords * 0.6)) {
                    $items[] = [
                        'code' => 'content_truncated',
                        'severity' => 'high',
                        'message' => sprintf('页面正文大幅缩减（%d 字 → %d 字），疑似关键段落被删除或截断', $prevWords, $wordCount),
                    ];
                } else {
                    $items[] = [
                        'code' => 'content_changed',
                        'severity' => 'low',
                        'message' => sprintf('页面正文指纹较上次复核（#%d）发生变化（%d 字 → %d 字）', (int) $previousCheck->id, $prevWords, $wordCount),
                    ];
                }
            }
        } elseif ($article !== null && trim((string) $article->title) !== '' && $pageTitle !== '') {
            // 首次复核若页面标题与本地文章标题完全不含交集且 H1 也不同，给出轻提示
            $localTitle = mb_strtolower(trim((string) $article->title), 'UTF-8');
            $remoteHead = mb_strtolower($pageTitle.' '.$h1Text, 'UTF-8');
            $prefix = mb_substr($localTitle, 0, min(6, mb_strlen($localTitle, 'UTF-8')), 'UTF-8');
            if ($prefix !== '' && ! str_contains($remoteHead, $prefix)) {
                $items[] = [
                    'code' => 'title_mismatch_local_article',
                    'severity' => 'low',
                    'message' => sprintf('公开页标题「%s」与关联本地文章「%s」差异较大，请核对链接是否指向正确文章', $pageTitle, (string) $article->title),
                ];
            }
        }

        return $items;
    }

    /**
     * 与 GEO-05 项目品牌事实卡做零模型费用的确定性漂移核对。
     *
     * @return list<array<string, mixed>>
     */
    private function evaluateBrandFactDrift(
        Project $project,
        string $visibleText,
        string $pageTitle,
        CarbonImmutable $now,
    ): array {
        if ($visibleText === '' || ! Schema::hasTable('project_brand_fact_cards')) {
            return [];
        }

        $cards = ProjectBrandFactCard::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereIn('review_status', [
                ProjectBrandFactCard::REVIEW_APPROVED,
                ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION,
            ])
            ->orderBy('id')
            ->get();

        if ($cards->isEmpty()) {
            return [];
        }

        $haystack = trim($pageTitle.' '.$visibleText);
        $lowerHaystack = mb_strtolower($haystack, 'UTF-8');
        $findings = [];

        foreach ($cards as $card) {
            // 1. 已过期或待重新核验的事实卡：若公开页仍提及该主语+谓语，提示人工核查页面信息是否陈旧
            if (! $card->isActiveGroundTruth($now)) {
                $subject = trim((string) $card->subject);
                $predicate = trim((string) $card->predicate);
                if (
                    $subject !== ''
                    && $predicate !== ''
                    && str_contains($lowerHaystack, mb_strtolower($subject, 'UTF-8'))
                    && str_contains($lowerHaystack, mb_strtolower($predicate, 'UTF-8'))
                ) {
                    $findings[] = [
                        'code' => 'expired_or_stale_fact_referenced',
                        'severity' => 'low',
                        'fact_card_id' => (int) $card->id,
                        'fact_version_number' => (int) $card->version_number,
                        'expected_fact' => sprintf('%s %s：%s', $card->subject, $card->predicate, $card->fact_value),
                        'observed_snippet' => null,
                        'message' => sprintf('页面提及已过期或待复核事实「%s · %s」，请确认公开内容是否需要同步更新', $card->subject, $card->predicate),
                    ];
                }
                continue;
            }

            // 2. 命中已审批事实卡的禁用误述（forbidden_claims）
            foreach (($card->forbidden_claims ?? []) as $claim) {
                $claimText = trim((string) $claim);
                if ($claimText === '') {
                    continue;
                }
                $pos = mb_stripos($haystack, $claimText, 0, 'UTF-8');
                if ($pos !== false) {
                    $snippet = $this->extractWindowAround($haystack, $pos, mb_strlen($claimText, 'UTF-8'));
                    $findings[] = [
                        'code' => 'forbidden_claim_present',
                        'severity' => 'high',
                        'fact_card_id' => (int) $card->id,
                        'fact_version_number' => (int) $card->version_number,
                        'expected_fact' => sprintf('%s %s：%s', $card->subject, $card->predicate, $card->fact_value),
                        'observed_snippet' => $snippet,
                        'message' => sprintf(
                            '公开页正文出现与品牌事实卡 #%d（%s · %s）冲突的禁用说法「%s」，正确口径应为「%s」',
                            (int) $card->id,
                            $card->subject,
                            $card->predicate,
                            $claimText,
                            $card->fact_value,
                        ),
                    ];
                    break;
                }
            }

            // 3. 数值+单位类事实卡（pricing / metric_claim）确定性漂移检查
            if (
                in_array($card->fact_type, ['pricing', 'metric_claim'], true)
                && $card->numeric_value !== null
                && trim((string) ($card->unit ?? '')) !== ''
            ) {
                $unit = trim((string) $card->unit);
                $expectedNum = (float) $card->numeric_value;
                $pattern = '/([0-9]+(?:\.[0-9]+)?)\s*'.preg_quote($unit, '/').'/iu';
                if (preg_match_all($pattern, $haystack, $matches, PREG_OFFSET_CAPTURE)) {
                    $hasExpected = false;
                    $mismatchVal = null;
                    $mismatchRaw = null;
                    foreach ($matches[1] as $idx => $numMatch) {
                        $val = (float) $numMatch[0];
                        if (abs($val - $expectedNum) < 0.0001) {
                            $hasExpected = true;
                            break;
                        }
                        if ($mismatchVal === null) {
                            $mismatchVal = $numMatch[0];
                            $mismatchRaw = $matches[0][$idx][0];
                        }
                    }

                    // 只有正文同时提及主语/谓语且完全未出现预期数值时才标数值漂移，避免误伤无关数字
                    $subjectMentioned = str_contains($lowerHaystack, mb_strtolower((string) $card->subject, 'UTF-8'));
                    if (! $hasExpected && $mismatchVal !== null && $subjectMentioned) {
                        $pos = mb_stripos($haystack, (string) $mismatchRaw, 0, 'UTF-8');
                        $findings[] = [
                            'code' => 'numeric_fact_drift',
                            'severity' => 'high',
                            'fact_card_id' => (int) $card->id,
                            'fact_version_number' => (int) $card->version_number,
                            'expected_fact' => sprintf('%s %s：%s', $card->subject, $card->predicate, $card->fact_value),
                            'observed_snippet' => $pos !== false ? $this->extractWindowAround($haystack, $pos, mb_strlen((string) $mismatchRaw, 'UTF-8')) : (string) $mismatchRaw,
                            'message' => sprintf(
                                '公开页出现数值「%s」，与已审批事实卡 #%d（%s · %s = %s）不一致，请核实是否过期',
                                (string) $mismatchRaw,
                                (int) $card->id,
                                $card->subject,
                                $card->predicate,
                                $card->fact_value,
                            ),
                        ];
                    }
                }
            }
        }

        return $findings;
    }

    private function extractWindowAround(string $text, int $charPos, int $matchLen): string
    {
        $start = max(0, $charPos - 40);
        $len = $matchLen + 80;
        $chunk = mb_substr($text, $start, $len, 'UTF-8');

        return ($start > 0 ? '…' : '').trim($chunk).($start + $len < mb_strlen($text, 'UTF-8') ? '…' : '');
    }

    /**
     * @return array<string, ProjectPublicationCheck>
     */
    private function loadLatestCheckByTargetKey(Project $project): array
    {
        $rows = ProjectPublicationCheck::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('checked_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $key = $row->source_type.':'.$row->source_id;
            if (! isset($map[$key])) {
                $map[$key] = $row;
            }
        }

        return $map;
    }

    /**
     * 通过 GEO-03 简报的 evidence_snapshot.publication_check_id 反向关联，避免对不可变快照表执行任何 UPDATE。
     *
     * @return array<int, int>
     */
    private function mapCheckIdsToRemediationBriefIds(Project $project): array
    {
        if (! Schema::hasTable('project_remediation_briefs')) {
            return [];
        }

        $briefs = ProjectRemediationBrief::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('source_type', ProjectRemediationBrief::SOURCE_PUBLICATION_DRIFT)
            ->orderByDesc('id')
            ->get(['id', 'evidence_snapshot']);

        $map = [];
        foreach ($briefs as $brief) {
            $snap = is_array($brief->evidence_snapshot) ? $brief->evidence_snapshot : [];
            $cid = (int) ($snap['publication_check_id'] ?? 0);
            if ($cid > 0 && ! isset($map[$cid])) {
                $map[$cid] = (int) $brief->id;
            }
        }

        return $map;
    }

    private function validPublicHttpUrl(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F\s]/', $trimmed) === 1) {
            return null;
        }
        $parts = parse_url($trimmed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        return in_array($scheme, ['http', 'https'], true)
            && ! empty($parts['host'])
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            ? $trimmed
            : null;
    }

    private function normalizeComparableUrl(string $url): string
    {
        $trimmed = trim($url);
        if (preg_match('~^([A-Za-z][A-Za-z0-9+.-]*)://([^/?#]+)(.*)$~', $trimmed, $m) !== 1) {
            return $trimmed;
        }
        $scheme = strtolower($m[1]);
        $authority = strtolower($m[2]);
        $authority = preg_replace('/:80$/', '', $authority) ?? $authority;
        $authority = preg_replace('/:443$/', '', $authority) ?? $authority;
        $rest = $m[3];
        $hashPos = strpos($rest, '#');
        if ($hashPos !== false) {
            $rest = substr($rest, 0, $hashPos);
        }
        if ($rest === '') {
            $rest = '/';
        }

        return $scheme.'://'.$authority.$rest;
    }

    private function looksLikeHtml(string $contentType): bool
    {
        return str_contains($contentType, 'text/html')
            || str_contains($contentType, 'application/xhtml');
    }

    private function request(int $timeout, string $accept): PendingRequest
    {
        return $this->http->timeout($timeout)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->withHeaders([
                'User-Agent' => InstanceConfiguration::userAgent(),
                'Accept' => $accept,
                'Accept-Language' => 'zh-CN,zh;q=0.9,en;q=0.8',
                'Cache-Control' => 'no-cache',
            ]);
    }

    private function translateBlockedException(
        string $requestedUrl,
        OutboundRequestBlockedException $exception,
    ): PublicationCheckBlockedException {
        $reason = $exception->reasonCode;

        if (in_array($reason, self::INTERNAL_REASON_CODES, true)) {
            Log::error('PublicationDriftCheckService: outbound chain misconfigured', [
                'reason_code' => $reason,
                'host' => parse_url($requestedUrl, PHP_URL_HOST),
            ]);

            return new PublicationCheckBlockedException(
                'outbound_misconfigured',
                __('page_audit.fetch.outbound_misconfigured'),
                $reason,
            );
        }

        if ($exception->proxyFakeIp) {
            return new PublicationCheckBlockedException(
                'private_address',
                $exception->proxyFakeIpWebHint(),
                $reason,
            );
        }

        return match ($reason) {
            'unsafe_address', 'ambiguous_ip', 'mapped_address', 'magpie_target_reserved', 'invalid_address' => new PublicationCheckBlockedException(
                'private_address',
                __('page_audit.fetch.private_address'),
                $reason,
            ),
            'invalid_scheme' => new PublicationCheckBlockedException(
                'invalid_scheme',
                '仅支持对公开的 http:// 或 https:// 网页执行发布复核，已拒绝非 http(s) 协议。',
                $reason,
            ),
            'redirect_limit_exceeded', 'invalid_redirect' => new PublicationCheckBlockedException(
                'redirect_loop',
                __('page_audit.fetch.redirect_loop', ['limit' => self::MAX_REDIRECTS]),
                $reason,
            ),
            'response_too_large' => new PublicationCheckBlockedException(
                'too_large',
                __('page_audit.fetch.too_large', ['limit' => '2MB']),
                $reason,
            ),
            'dns_resolution_failed' => new PublicationCheckBlockedException(
                'dns_failed',
                __('page_audit.fetch.dns_failed'),
                $reason,
            ),
            default => new PublicationCheckBlockedException(
                'invalid_url',
                __('page_audit.fetch.invalid_url'),
                $reason,
            ),
        };
    }

    private function assertTenantOwnership(Project $project): void
    {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }
    }
}
