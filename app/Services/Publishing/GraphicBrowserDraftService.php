<?php

namespace App\Services\Publishing;

use App\Exceptions\ManualPublicationConflictException;
use App\Models\Article;
use App\Models\BrowserDraftDelivery;
use App\Models\ManualPublication;
use App\Models\ManualPublicationAccount;
use App\Models\ManualPublicationTransition;
use App\Models\User;
use DomainException;
use DOMDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Coordinates browser-extension draft saves for first-batch graphic channels (PUB-02)
 * and second-batch vertical channels (PUB-03).
 *
 * The browser extension owns DOM writes inside the user's logged-in editor tab and NEVER clicks publish.
 * Server records serialize attempts, bind reviewed versions and accounts, and prevent duplicate retries
 * after an unknown remote outcome.
 */
final class GraphicBrowserDraftService
{
    public const PLATFORMS = ['toutiao', 'wechat', 'sohu', 'netease', 'baijiahao'];

    public const VERTICAL_CHANNELS = ['csdn', 'juejin', 'tencent_cloud', 'xiaohongshu', 'zhihu_answer'];

    public const MIN_HELPER_VERSION = '0.6.0';

    public const VERTICAL_MIN_HELPER_VERSION = '0.7.0';

    private const PLATFORM_META = [
        'toutiao' => [
            'label' => '今日头条',
            'editor_url' => 'https://mp.toutiao.com/profile_v4/graphic/publish',
            'drafts_box_url' => 'https://mp.toutiao.com/profile_v4/graphic/articles',
            'title_limit' => 30,
            'mode' => 'rich_html',
            'requires_title' => true,
            'min_helper_version' => '0.6.0',
        ],
        'wechat' => [
            'label' => '微信公众号',
            'editor_url' => 'https://mp.weixin.qq.com/',
            'drafts_box_url' => 'https://mp.weixin.qq.com/',
            'title_limit' => 64,
            'mode' => 'rich_html',
            'requires_title' => true,
            'min_helper_version' => '0.6.0',
        ],
        'sohu' => [
            'label' => '搜狐号',
            'editor_url' => 'https://mp.sohu.com/mpfe/v4/contentManagement/news/addarticle',
            'drafts_box_url' => 'https://mp.sohu.com/mpfe/v4/contentManagement/news/list',
            'title_limit' => 64,
            'mode' => 'rich_html',
            'requires_title' => true,
            'min_helper_version' => '0.6.0',
        ],
        'netease' => [
            'label' => '网易号',
            'editor_url' => 'https://mp.163.com/#/article-publish',
            'drafts_box_url' => 'https://mp.163.com/',
            'title_limit' => 64,
            'mode' => 'rich_html',
            'requires_title' => true,
            'min_helper_version' => '0.6.0',
        ],
        'baijiahao' => [
            'label' => '百家号',
            'editor_url' => 'https://baijiahao.baidu.com/builder/rc/edit?type=news',
            'drafts_box_url' => 'https://baijiahao.baidu.com/builder/rc/content',
            'title_limit' => 64,
            'mode' => 'rich_html',
            'requires_title' => true,
            'min_helper_version' => '0.6.0',
        ],
        'csdn' => [
            'label' => 'CSDN',
            'editor_url' => 'https://editor.csdn.net/md/',
            'drafts_box_url' => 'https://mp.csdn.net/mp_blog/manage/article',
            'title_limit' => 100,
            'mode' => 'markdown',
            'requires_title' => true,
            'min_helper_version' => '0.7.0',
        ],
        'juejin' => [
            'label' => '稀土掘金',
            'editor_url' => 'https://juejin.cn/editor/drafts/new?v=2',
            'drafts_box_url' => 'https://juejin.cn/creator/content/drafts',
            'title_limit' => 100,
            'mode' => 'markdown',
            'requires_title' => true,
            'min_helper_version' => '0.7.0',
        ],
        'tencent_cloud' => [
            'label' => '腾讯云开发者社区',
            'editor_url' => 'https://cloud.tencent.com/developer/article/write',
            'drafts_box_url' => 'https://cloud.tencent.com/developer/creator/draft',
            'title_limit' => 100,
            'mode' => 'markdown',
            'requires_title' => true,
            'min_helper_version' => '0.7.0',
        ],
        'xiaohongshu' => [
            'label' => '小红书图文笔记',
            'editor_url' => 'https://creator.xiaohongshu.com/publish/publish?from=menu&target=image',
            'drafts_box_url' => 'https://creator.xiaohongshu.com/creator/notemanage',
            'title_limit' => 20,
            'body_limit' => 1000,
            'mode' => 'plain_text',
            'requires_title' => true,
            'min_helper_version' => '0.7.0',
        ],
        'zhihu_answer' => [
            'label' => '知乎回答',
            'editor_url' => null,
            'drafts_box_url' => 'https://www.zhihu.com/creator/manage/creation/all',
            'title_limit' => 0,
            'mode' => 'plain_text',
            'requires_title' => false,
            'min_helper_version' => '0.7.0',
        ],
    ];

    public function __construct(
        private readonly ManualPublicationService $publications,
        private readonly PublicationCopyFormatter $formatter,
    ) {}

    public static function meta(string $channel): ?array
    {
        return self::PLATFORM_META[$channel] ?? null;
    }

    public static function resolveChannel(ManualPublication $publication): ?string
    {
        if ($publication->type === ManualPublication::TYPE_POST
            && isset(self::PLATFORM_META[(string) $publication->platform])
            && $publication->platform !== 'zhihu_answer') {
            return (string) $publication->platform;
        }
        if ($publication->type === ManualPublication::TYPE_COMMENT
            && $publication->platform === 'zhihu'
            && self::extractZhihuQuestionId((string) $publication->target_url) !== null) {
            return 'zhihu_answer';
        }

        return null;
    }

    public static function extractZhihuQuestionId(string $url): ?string
    {
        if (preg_match('~^https://(?:www\.)?zhihu\.com/question/(\d{1,20})(?:/|\?|#|$)~', trim($url), $m)) {
            return $m[1];
        }

        return null;
    }

    public function show(ManualPublication $publication, User $actor): array
    {
        $this->publications->assertCan($actor, $publication, 'view');
        $channel = self::resolveChannel($publication);
        $meta = $channel ? self::meta($channel) : null;
        $delivery = $channel
            ? BrowserDraftDelivery::query()
                ->where('publication_id', $publication->id)
                ->where('platform', $channel)
                ->first()
            : null;
        $fresh = $publication->fresh(['account.persona', 'article']);

        $editorUrl = $meta['editor_url'] ?? null;
        if ($channel === 'zhihu_answer') {
            $qid = self::extractZhihuQuestionId((string) $publication->target_url);
            $editorUrl = $qid ? 'https://www.zhihu.com/question/'.$qid : null;
        }

        return [
            'supported' => $meta !== null,
            'channel' => $channel,
            'platform' => (string) $publication->platform,
            'platform_label' => $meta['label'] ?? PublicationPlatform::label((string) $publication->platform, $publication->custom_platform),
            'mode' => $meta['mode'] ?? null,
            'requires_title' => (bool) ($meta['requires_title'] ?? true),
            'editor_url' => $editorUrl,
            'drafts_box_url' => $meta['drafts_box_url'] ?? null,
            'title_limit' => $meta['title_limit'] ?? null,
            'body_limit' => $meta['body_limit'] ?? null,
            'min_helper_version' => $meta['min_helper_version'] ?? self::MIN_HELPER_VERSION,
            'delivery' => $delivery?->publicData(),
            'stale' => $delivery && $fresh ? ! $this->matches($delivery, $fresh, $channel) : false,
        ];
    }

    public function start(ManualPublication $publication, int $revision, ?string $title, User $actor): array
    {
        return DB::transaction(function () use ($publication, $revision, $title, $actor) {
            $locked = ManualPublication::query()->lockForUpdate()->findOrFail($publication->id);
            [$current, $channel] = $this->assertReady($locked, $revision, $actor);
            $meta = self::PLATFORM_META[$channel];

            $editorUrl = $meta['editor_url'];
            $sourceTitle = trim((string) data_get($current->source_snapshot, 'title'));
            $resolvedTitle = '';
            $html = null;
            $markdown = null;
            $plainText = '';
            $renderedTextHash = null;
            $imageCount = 0;

            if ($channel === 'zhihu_answer') {
                $qid = self::extractZhihuQuestionId((string) $current->target_url);
                if ($qid === null) {
                    throw new DomainException('知乎回答草稿需要有效的知乎问题链接（https://www.zhihu.com/question/问题ID）。');
                }
                $editorUrl = 'https://www.zhihu.com/question/'.$qid;
                $resolvedTitle = '知乎回答 #'.$qid;
                $plainText = trim((string) $current->content);
                if ($plainText === '') {
                    throw new DomainException('回答正文为空，无法准备草稿。');
                }
                $textHash = $this->normalizedTextHash($plainText);
            } else {
                $resolvedTitle = $this->validateTitle($channel, $title ?? $sourceTitle);
                $formatted = $this->formatter->build($current, $resolvedTitle);
                $imageCount = (int) $formatted['image_count'];

                if ($meta['mode'] === 'rich_html') {
                    $html = (string) ($formatted['html'] ?? '');
                    if ($html === '' || strlen($html) > 300000 || $imageCount > 20) {
                        throw new DomainException($meta['label'].'草稿最多支持 20 张正文图片且排版内容不超过 300KB。');
                    }
                    $plainText = (string) $formatted['plain_text'];
                    $textHash = $this->htmlTextHash($html);
                } elseif ($meta['mode'] === 'markdown') {
                    $markdown = (string) ($formatted['markdown'] ?? $formatted['plain_text'] ?? '');
                    if (trim($markdown) === '' || strlen($markdown) > 300000 || $imageCount > 20) {
                        throw new DomainException($meta['label'].' Markdown 草稿最多支持 20 张正文图片且内容不超过 300KB。');
                    }
                    $plainText = $markdown;
                    $textHash = $this->normalizedTextHash($markdown);
                    $renderedTextHash = $this->htmlTextHash($this->formatter->toGenericRichHtml($markdown));
                } else {
                    $plainText = trim((string) ($formatted['plain_text'] ?? ''));
                    $bodyLimit = (int) ($meta['body_limit'] ?? 20000);
                    if ($plainText === '') {
                        throw new DomainException($meta['label'].'正文为空，无法准备草稿。');
                    }
                    if (mb_strlen($plainText) > $bodyLimit) {
                        throw new DomainException($meta['label'].'正文最多 '.$bodyLimit.' 字，请精简后重试；原文章不会被修改。');
                    }
                    if ($imageCount > 20) {
                        throw new DomainException($meta['label'].'正文图片不能超过 20 张。');
                    }
                    $textHash = $this->normalizedTextHash($plainText);
                }
            }

            $accountName = trim((string) $current->account->account_name);
            $articleVersion = $current->type === ManualPublication::TYPE_POST
                ? (int) data_get($current->source_snapshot, 'article_version')
                : 0;

            $payload = [
                'channel' => $channel,
                'platform' => $channel,
                'mode' => $meta['mode'],
                'requires_title' => (bool) $meta['requires_title'],
                'title' => $resolvedTitle,
                'html' => $html,
                'markdown' => $markdown,
                'plain_text' => $plainText,
                'text_hash' => $textHash,
                'rendered_text_hash' => $renderedTextHash,
                'image_count' => $imageCount,
                'account_name' => $accountName,
                'editor_url' => $editorUrl,
                'identity' => $this->identity($current),
            ];

            $delivery = BrowserDraftDelivery::query()->where('publication_id', $current->id)->lockForUpdate()->first();
            if ($delivery && (! $this->matches($delivery, $current, $channel) || $delivery->publication_title !== $resolvedTitle)) {
                throw new DomainException('已有发送记录对应另一版本、账号或标题，请保留原草稿并为新内容准备新的发布单。');
            }
            if ($delivery && ! in_array($delivery->status, ['prepared', 'failed'], true)) {
                throw new DomainException('上次草稿写入结果尚未确认或已保存，请先人工核对目标平台草稿箱，系统不会重复创建。');
            }

            $token = (string) Str::uuid();
            if (! $delivery) {
                $delivery = new BrowserDraftDelivery;
                $delivery->fill([
                    'publication_id' => $current->id,
                    'account_id' => $current->account_id,
                    'created_by' => $actor->id,
                    'platform' => $channel,
                    'status' => 'prepared',
                    'publication_revision' => $revision,
                    'content_fingerprint' => (string) $current->content_fingerprint,
                    'article_version' => $articleVersion,
                    'publication_title' => $resolvedTitle,
                    'account_identity' => mb_substr($accountName, 0, 64),
                    'payload' => $payload,
                ]);
            }

            $delivery->fill([
                'request_hash' => hash('sha256', $token),
                'created_by' => $actor->id,
                'status' => 'prepared',
                'expires_at' => now()->addMinutes(10),
                'last_error' => null,
            ]);
            $delivery->save();

            return [
                'delivery' => $delivery->publicData(),
                'request_token' => $token,
                'payload' => [
                    'deliveryId' => $delivery->id,
                    'token' => $token,
                    'platform' => $channel,
                    'mode' => $meta['mode'],
                    'requiresTitle' => (bool) $meta['requires_title'],
                    'accountName' => $accountName,
                    'title' => $resolvedTitle,
                    'html' => $html,
                    'markdown' => $markdown,
                    'plainText' => $plainText,
                    'textHash' => $textHash,
                    'renderedTextHash' => $renderedTextHash,
                    'imageCount' => $imageCount,
                    'editorUrl' => $editorUrl,
                    'expiresAt' => $delivery->expires_at->getTimestamp() * 1000,
                ],
            ];
        });
    }

    public function progress(ManualPublication $publication, array $data, User $actor): array
    {
        return DB::transaction(function () use ($publication, $data, $actor) {
            $locked = ManualPublication::query()->lockForUpdate()->findOrFail($publication->id);
            $channel = self::resolveChannel($locked);
            if ($channel === null) {
                throw new DomainException('当前发布单不支持浏览器草稿回执。');
            }
            $delivery = BrowserDraftDelivery::query()
                ->where('publication_id', $locked->id)
                ->where('platform', $channel)
                ->lockForUpdate()
                ->firstOrFail();

            $this->publications->assertCan($actor, $locked, 'transition');
            if (! hash_equals($delivery->request_hash, hash('sha256', (string) $data['token']))
                || $delivery->created_by !== $actor->id
                || $delivery->expires_at->isPast()
                || (int) $data['delivery_id'] !== $delivery->id) {
                throw new DomainException('发送凭据已失效，请回到发布单核对草稿箱后再操作。');
            }

            $stage = (string) $data['stage'];
            if ($stage === 'error') {
                $delivery->last_error = (string) ($data['code'] ?? 'helper_error');
                $delivery->status = $delivery->status === 'prepared' ? 'failed' : 'unknown';
                if ($delivery->status === 'unknown' && is_string($data['draft_url'] ?? null) && trim($data['draft_url']) !== '') {
                    try {
                        $safeUrl = $this->sanitizeDraftUrl($channel, $data['draft_url']);
                        if ($safeUrl !== null) {
                            $delivery->payload = ($delivery->payload ?? []) + ['draft_url' => $safeUrl];
                        }
                    } catch (DomainException) {
                        // Error path ignores malformed URLs without masking the original error code.
                    }
                }
                $delivery->save();

                return $delivery->publicData();
            }

            [$current, $resolvedChannel] = $this->assertReady($locked, $delivery->publication_revision, $actor);
            if (! $this->matches($delivery, $current, $resolvedChannel)) {
                throw new ManualPublicationConflictException;
            }

            $allowedFrom = [
                'filling' => ['prepared'],
                'saving' => ['filling'],
                'saved' => ['saving'],
            ];
            if (! in_array($delivery->status, $allowedFrom[$stage] ?? [], true)) {
                throw new DomainException('草稿写入步骤顺序异常，已停止重复写入，请先人工核对平台草稿箱。');
            }

            if ($stage === 'saved') {
                $payload = $delivery->payload;
                $meta = self::PLATFORM_META[$resolvedChannel];
                $minVersion = $meta['min_helper_version'];
                $helperVersion = (string) ($data['helper_version'] ?? '');
                $titleOk = ! $meta['requires_title'] || (($data['title'] ?? '') === $payload['title']);
                if (! $titleOk
                    || ($data['text_hash'] ?? '') !== $payload['text_hash']
                    || ($data['published'] ?? true) !== false
                    || ! preg_match('/^\d+\.\d+\.\d+$/D', $helperVersion)
                    || version_compare($helperVersion, $minVersion, '<')) {
                    throw new DomainException('草稿回读校验与发送内容不一致，请打开平台草稿箱人工核对。');
                }

                $draftLabel = trim((string) ($data['draft_label'] ?? ''));
                if ($draftLabel !== '' && preg_match('~https?://|(?:access_token|token|pass_ticket|cookie|password)\s*=~i', $draftLabel)) {
                    throw new DomainException('草稿回执不能包含带登录凭据的后台网址。');
                }
                $draftUrl = null;
                if (is_string($data['draft_url'] ?? null) && trim($data['draft_url']) !== '') {
                    $draftUrl = $this->sanitizeDraftUrl($resolvedChannel, $data['draft_url']);
                }
                $updatedPayload = $payload;
                if ($draftLabel !== '') {
                    $updatedPayload['draft_label'] = mb_substr($draftLabel, 0, 120);
                }
                if ($draftUrl !== null) {
                    $updatedPayload['draft_url'] = $draftUrl;
                }
                if ($updatedPayload !== $payload) {
                    $delivery->payload = $updatedPayload;
                }

                if (! $delivery->verified_at) {
                    ManualPublicationTransition::query()->create([
                        'tenant_id' => $current->tenant_id,
                        'manual_publication_id' => $current->id,
                        'changed_by_user_id' => $actor->id,
                        'from_status' => $current->status,
                        'to_status' => $current->status,
                        'result_note' => '浏览器助手已保存'.$meta['label'].'草稿；标题：'.$payload['title']
                            .($draftLabel !== '' ? '；草稿提示：'.$draftLabel : '')
                            .($delivery->article_version > 0 ? '；文章 v'.$delivery->article_version : '')
                            .'；仅草稿，尚未公开发布。',
                        'created_at' => now(),
                    ]);
                }
                $delivery->verified_at = now();
            }

            $delivery->status = $stage;
            $delivery->save();

            return $delivery->publicData();
        });
    }

    /** @return array{0: ManualPublication, 1: string} */
    private function assertReady(ManualPublication $publication, int $revision, User $actor): array
    {
        $this->publications->assertCan($actor, $publication, 'transition');
        $current = $publication->fresh(['account.persona', 'article']);
        if (! $current) {
            throw new DomainException('发布单已删除，请刷新列表。');
        }
        $this->publications->assertCan($actor, $current, 'transition');
        if ((int) $current->revision !== $revision) {
            throw new ManualPublicationConflictException;
        }
        $channel = self::resolveChannel($current);
        if ($channel === null
            || $current->status !== ManualPublication::STATUS_IN_PROGRESS
            || $current->risk_status === 'blocked') {
            throw new DomainException('请先将未命中拦截词的发布单推进到「进行中」，再通过浏览器助手保存草稿。');
        }
        if (! $current->account_id
            || ! $current->account?->is_active
            || ! $current->account?->persona?->is_active) {
            throw new DomainException('该发布单尚未绑定有效的平台账号（或所属人设已停用）。请先在下方「人设与账号」创建对应平台账号，再点击本发布单右上角「编辑」绑定账号后使用草稿助手。');
        }
        if (! ManualPublicationAccount::query()
            ->whereKey($current->account_id)
            ->where('is_active', true)
            ->where('persona_id', $current->persona_id)
            ->where('platform', $current->platform)
            ->whereHas('persona', fn ($q) => $q->where('is_active', true))
            ->exists()) {
            throw new DomainException('发布账号或所属人设已停用或变更，请重新核对账号。');
        }
        if ($current->type === ManualPublication::TYPE_POST) {
            $article = Article::query()->whereHas('project')->find($current->article_id);
            $version = data_get($current->source_snapshot, 'article_version');
            if ($version === null || ! $article || ! in_array($article->status, ['approved', 'published'], true)
                || (int) $version !== (int) $article->version) {
                throw new DomainException('原文章已修改、撤回审核或归档，请重新审核并准备发布单。');
            }
        }

        return [$current, $channel];
    }

    private function validateTitle(string $channel, string $title): string
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 500 || preg_match('/[\x00-\x1f\x7f]/u', $title)) {
            throw new DomainException('请填写有效的单行发布标题。');
        }
        $meta = self::PLATFORM_META[$channel];
        $utf16Len = intdiv(strlen(mb_convert_encoding($title, 'UTF-16LE', 'UTF-8')), 2);
        if ($utf16Len > $meta['title_limit']) {
            throw new DomainException($meta['label'].'标题最多 '.$meta['title_limit'].' 个字符，请在发布标题中缩短后重试；原文章不会被修改。');
        }

        return $title;
    }

    private function sanitizeDraftUrl(string $channel, string $rawUrl): ?string
    {
        $rawUrl = trim($rawUrl);
        if ($rawUrl === '') {
            return null;
        }
        $parts = parse_url($rawUrl);
        $meta = self::PLATFORM_META[$channel] ?? null;
        $expectedHost = $meta && is_string($meta['editor_url'] ?? null)
            ? strtolower((string) parse_url($meta['editor_url'], PHP_URL_HOST))
            : ($channel === 'zhihu_answer' ? 'www.zhihu.com' : '');
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || $host === ''
            || $host !== $expectedHost
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])) {
            throw new DomainException('草稿编辑页地址必须属于当前平台且不含凭据。');
        }
        $path = (string) ($parts['path'] ?? '/');
        if ($path === '' || preg_match('/[\x00-\x1f\x7f\s]/', $path)) {
            throw new DomainException('草稿编辑页路径无效。');
        }
        // Strip query string and fragment so session tokens/pass_ticket never enter storage.
        return 'https://'.$host.$path;
    }

    private function htmlTextHash(string $html): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $this->normalizedTextHash($dom->textContent);
    }

    private function normalizedTextHash(string $text): string
    {
        $normalized = preg_replace('/[\s\x{00a0}\x{200b}-\x{200d}\x{feff}]+/u', '', $text) ?? '';

        return hash('sha256', $normalized);
    }

    private function identity(ManualPublication $publication): string
    {
        return hash('sha256', json_encode([
            $publication->account_id,
            $publication->account?->account_name,
            $publication->account?->profile_url,
            $publication->account?->persona_id,
        ], JSON_THROW_ON_ERROR));
    }

    private function matches(BrowserDraftDelivery $delivery, ManualPublication $publication, ?string $channel): bool
    {
        if ($channel === null || $channel !== $delivery->platform) {
            return false;
        }
        $baseOk = $publication->account_id === $delivery->account_id
            && (int) $publication->revision === $delivery->publication_revision
            && (string) $publication->content_fingerprint === $delivery->content_fingerprint
            && (bool) $publication->account?->is_active
            && (bool) $publication->account?->persona?->is_active
            && $this->identity($publication) === ($delivery->payload['identity'] ?? '');

        if (! $baseOk) {
            return false;
        }
        if ($publication->type === ManualPublication::TYPE_POST) {
            return (int) data_get($publication->source_snapshot, 'article_version') === $delivery->article_version
                && $publication->article?->version === $delivery->article_version
                && in_array($publication->article?->status, ['approved', 'published'], true);
        }

        return $delivery->article_version === 0;
    }
}
