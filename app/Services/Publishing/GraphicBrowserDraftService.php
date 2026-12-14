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
 * Coordinates browser-extension draft saves for the first batch of domestic graphic channels (PUB-02).
 *
 * The browser extension owns DOM writes inside the user's logged-in editor tab and NEVER clicks publish.
 * Server records serialize attempts, bind reviewed versions and accounts, and prevent duplicate retries
 * after an unknown remote outcome.
 */
final class GraphicBrowserDraftService
{
    public const PLATFORMS = ['toutiao', 'wechat', 'sohu', 'netease', 'baijiahao'];

    public const MIN_HELPER_VERSION = '0.6.0';

    private const PLATFORM_META = [
        'toutiao' => [
            'label' => '今日头条',
            'editor_url' => 'https://mp.toutiao.com/profile_v4/graphic/publish',
            'title_limit' => 30,
        ],
        'wechat' => [
            'label' => '微信公众号',
            'editor_url' => 'https://mp.weixin.qq.com/',
            'title_limit' => 64,
        ],
        'sohu' => [
            'label' => '搜狐号',
            'editor_url' => 'https://mp.sohu.com/mpfe/v4/contentManagement/news/addarticle',
            'title_limit' => 64,
        ],
        'netease' => [
            'label' => '网易号',
            'editor_url' => 'https://mp.163.com/#/article-publish',
            'title_limit' => 64,
        ],
        'baijiahao' => [
            'label' => '百家号',
            'editor_url' => 'https://baijiahao.baidu.com/builder/rc/edit?type=news',
            'title_limit' => 64,
        ],
    ];

    public function __construct(
        private readonly ManualPublicationService $publications,
        private readonly PublicationCopyFormatter $formatter,
    ) {}

    public static function meta(string $platform): ?array
    {
        return self::PLATFORM_META[$platform] ?? null;
    }

    public function show(ManualPublication $publication, User $actor): array
    {
        $this->publications->assertCan($actor, $publication, 'view');
        $meta = self::meta((string) $publication->platform);
        $delivery = $meta
            ? BrowserDraftDelivery::query()
                ->where('publication_id', $publication->id)
                ->where('platform', $publication->platform)
                ->first()
            : null;
        $fresh = $publication->fresh(['account.persona', 'article']);

        return [
            'supported' => $meta !== null && $publication->type === ManualPublication::TYPE_POST,
            'platform' => (string) $publication->platform,
            'platform_label' => $meta['label'] ?? PublicationPlatform::label((string) $publication->platform, $publication->custom_platform),
            'editor_url' => $meta['editor_url'] ?? null,
            'title_limit' => $meta['title_limit'] ?? null,
            'min_helper_version' => self::MIN_HELPER_VERSION,
            'delivery' => $delivery?->publicData(),
            'stale' => $delivery && $fresh ? ! $this->matches($delivery, $fresh) : false,
        ];
    }

    public function start(ManualPublication $publication, int $revision, ?string $title, User $actor): array
    {
        return DB::transaction(function () use ($publication, $revision, $title, $actor) {
            $locked = ManualPublication::query()->lockForUpdate()->findOrFail($publication->id);
            $current = $this->assertReady($locked, $revision, $actor);
            $meta = self::PLATFORM_META[$current->platform];

            $sourceTitle = trim((string) data_get($current->source_snapshot, 'title'));
            $resolvedTitle = $this->validateTitle($current->platform, $title ?? $sourceTitle);
            $formatted = $this->formatter->build($current, $resolvedTitle);
            $html = (string) ($formatted['html'] ?? '');
            if ($html === '' || strlen($html) > 300000 || (int) $formatted['image_count'] > 20) {
                throw new DomainException($meta['label'].'草稿最多支持 20 张正文图片且排版内容不超过 300KB。');
            }

            $textHash = $this->htmlTextHash($html);
            $accountName = trim((string) $current->account->account_name);
            $payload = [
                'platform' => $current->platform,
                'title' => $resolvedTitle,
                'html' => $html,
                'plain_text' => (string) $formatted['plain_text'],
                'text_hash' => $textHash,
                'image_count' => (int) $formatted['image_count'],
                'account_name' => $accountName,
                'editor_url' => $meta['editor_url'],
                'identity' => $this->identity($current),
            ];

            $delivery = BrowserDraftDelivery::query()->where('publication_id', $current->id)->lockForUpdate()->first();
            if ($delivery && (! $this->matches($delivery, $current) || $delivery->publication_title !== $resolvedTitle)) {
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
                    'platform' => $current->platform,
                    'status' => 'prepared',
                    'publication_revision' => $revision,
                    'content_fingerprint' => (string) $current->content_fingerprint,
                    'article_version' => (int) data_get($current->source_snapshot, 'article_version'),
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
                    'platform' => $current->platform,
                    'accountName' => $accountName,
                    'title' => $resolvedTitle,
                    'html' => $html,
                    'plainText' => (string) $formatted['plain_text'],
                    'textHash' => $textHash,
                    'imageCount' => (int) $formatted['image_count'],
                    'editorUrl' => $meta['editor_url'],
                    'expiresAt' => $delivery->expires_at->getTimestamp() * 1000,
                ],
            ];
        });
    }

    public function progress(ManualPublication $publication, array $data, User $actor): array
    {
        return DB::transaction(function () use ($publication, $data, $actor) {
            $locked = ManualPublication::query()->lockForUpdate()->findOrFail($publication->id);
            $delivery = BrowserDraftDelivery::query()
                ->where('publication_id', $locked->id)
                ->where('platform', $locked->platform)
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
                // Only failures before any DOM write stay retryable ('failed'); later interruptions freeze as 'unknown'.
                $delivery->status = $delivery->status === 'prepared' ? 'failed' : 'unknown';
                $delivery->save();

                return $delivery->publicData();
            }

            $current = $this->assertReady($locked, $delivery->publication_revision, $actor);
            if (! $this->matches($delivery, $current)) {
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
                $helperVersion = (string) ($data['helper_version'] ?? '');
                if (($data['title'] ?? '') !== $payload['title']
                    || ($data['text_hash'] ?? '') !== $payload['text_hash']
                    || ($data['published'] ?? true) !== false
                    || ! preg_match('/^\d+\.\d+\.\d+$/D', $helperVersion)
                    || version_compare($helperVersion, self::MIN_HELPER_VERSION, '<')) {
                    throw new DomainException('草稿回读校验与发送内容不一致，请打开平台草稿箱人工核对。');
                }

                $draftLabel = trim((string) ($data['draft_label'] ?? ''));
                if ($draftLabel !== '' && preg_match('~https?://|(?:access_token|token|pass_ticket|cookie|password)\s*=~i', $draftLabel)) {
                    throw new DomainException('草稿回执不能包含带登录凭据的后台网址。');
                }
                if ($draftLabel !== '') {
                    $delivery->payload = $payload + ['draft_label' => mb_substr($draftLabel, 0, 120)];
                }

                $meta = self::PLATFORM_META[$current->platform];
                if (! $delivery->verified_at) {
                    ManualPublicationTransition::query()->create([
                        'tenant_id' => $current->tenant_id,
                        'manual_publication_id' => $current->id,
                        'changed_by_user_id' => $actor->id,
                        'from_status' => $current->status,
                        'to_status' => $current->status,
                        'result_note' => '浏览器助手已保存'.$meta['label'].'草稿；标题：'.$payload['title']
                            .($draftLabel !== '' ? '；草稿提示：'.$draftLabel : '')
                            .'；文章 v'.$delivery->article_version.'；仅草稿，尚未公开发布。',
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

    private function assertReady(ManualPublication $publication, int $revision, User $actor): ManualPublication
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
        if ($current->type !== ManualPublication::TYPE_POST
            || ! in_array($current->platform, self::PLATFORMS, true)
            || $current->status !== ManualPublication::STATUS_IN_PROGRESS
            || $current->risk_status === 'blocked'
            || ! $current->account?->is_active
            || ! $current->account?->persona?->is_active) {
            throw new DomainException('请先使用有效平台账号将文章发布单推进到进行中，再通过浏览器助手保存草稿。');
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
        $article = Article::query()->whereHas('project')->find($current->article_id);
        $version = data_get($current->source_snapshot, 'article_version');
        if ($version === null || ! $article || ! in_array($article->status, ['approved', 'published'], true)
            || (int) $version !== (int) $article->version) {
            throw new DomainException('原文章已修改、撤回审核或归档，请重新审核并准备发布单。');
        }

        return $current;
    }

    private function validateTitle(string $platform, string $title): string
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 500 || preg_match('/[\x00-\x1f\x7f]/u', $title)) {
            throw new DomainException('请填写有效的单行发布标题。');
        }
        $meta = self::PLATFORM_META[$platform];
        $utf16Len = intdiv(strlen(mb_convert_encoding($title, 'UTF-16LE', 'UTF-8')), 2);
        if ($utf16Len > $meta['title_limit']) {
            throw new DomainException($meta['label'].'标题最多 '.$meta['title_limit'].' 个字符，请在发布标题中缩短后重试；原文章不会被修改。');
        }

        return $title;
    }

    private function htmlTextHash(string $html): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $normalized = preg_replace('/[\s\x{00a0}\x{200b}-\x{200d}\x{feff}]+/u', '', $dom->textContent) ?? '';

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

    private function matches(BrowserDraftDelivery $delivery, ManualPublication $publication): bool
    {
        return in_array($publication->platform, self::PLATFORMS, true)
            && $publication->platform === $delivery->platform
            && $publication->account_id === $delivery->account_id
            && (int) $publication->revision === $delivery->publication_revision
            && (string) $publication->content_fingerprint === $delivery->content_fingerprint
            && (int) data_get($publication->source_snapshot, 'article_version') === $delivery->article_version
            && $publication->article?->version === $delivery->article_version
            && in_array($publication->article?->status, ['approved', 'published'], true)
            && (bool) $publication->account?->is_active
            && (bool) $publication->account?->persona?->is_active
            && $this->identity($publication) === ($delivery->payload['identity'] ?? '');
    }
}
