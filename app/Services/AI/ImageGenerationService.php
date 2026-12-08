<?php

namespace App\Services\AI;

use App\Models\Article;
use App\Models\ImageLibrary;
use App\Models\ModelCallLog;
use App\Models\Project;
use App\Services\Content\EditorAssetService;
use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * AI 文生图服务：复用已配置的 image 槽位（支持本机 Magpie 与第三方 OpenAI 兼容生图 API）。
 *
 * 原则：
 * - 未配置生图模型时明确报错，不伪造图片；
 * - 结果未知（超时/5xx）时绝不自动重发，避免重复计费；
 * - 落盘到工作区隔离的私有磁盘并通过受鉴权端点提供访问。
 */
final class ImageGenerationService
{
    public const ALLOWED_SIZES = [
        '1024x1024',
        '1024x1536',
        '1536x1024',
        '1280x720',
        '720x1280',
        '1664x928',
        '1328x1328',
    ];

    private const MAX_IMAGE_BYTES = 20 * 1024 * 1024;

    private const MIME_EXTENSIONS = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private readonly ModelConnectionResolver $connections,
        private readonly ModelEndpointClient $client,
        private readonly MagpieGateway $magpie,
        private readonly SafeOutboundHttpClient $outbound,
        private readonly SecureHttpFactory $http,
        private readonly EditorAssetService $editorAssets,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function generate(int $tenantId, int $userId, array $input): array
    {
        $prompt = trim((string) ($input['prompt'] ?? ''));
        if (mb_strlen($prompt) < 2 || mb_strlen($prompt) > 2000) {
            throw ValidationException::withMessages(['prompt' => '请输入 2 到 2000 字的画面描述。']);
        }
        $size = (string) ($input['size'] ?? '1024x1024');
        if (! in_array($size, self::ALLOWED_SIZES, true)) {
            throw ValidationException::withMessages(['size' => '不支持的图片尺寸，请选择预设比例。']);
        }

        $article = null;
        if (! empty($input['article_id'])) {
            $article = Article::query()->where('tenant_id', $tenantId)->find((int) $input['article_id']);
            if (! $article) {
                abort(404);
            }
        }
        $projectId = null;
        if (! empty($input['project_id'])) {
            $project = Project::query()->where('tenant_id', $tenantId)->find((int) $input['project_id']);
            if (! $project) {
                abort(404);
            }
            $projectId = $project->id;
        } elseif ($article !== null) {
            $projectId = $article->project_id;
        }

        try {
            $connection = $this->connections->resolve('image', $tenantId);
        } catch (ModelConnectionUnavailable|MagpieException $e) {
            return [
                'success' => false,
                'status' => 'failed',
                'http_status' => 422,
                'code' => 'image_model_not_configured',
                'message' => $e->getMessage().' 请先在“模型配置”中启用文生图模型。',
            ];
        }

        $preferredOwner = $this->preferredOwnerForMagpie($connection, $tenantId);
        $payload = [
            'model' => $connection->model,
            'prompt' => $prompt,
            'n' => 1,
            'size' => $size,
            'response_format' => 'b64_json',
        ];

        $timeout = max(60, (int) config('geo.image_generation_timeout', 240));
        $result = $this->client->generateImage($connection, $payload, $timeout, $preferredOwner);
        $usedModel = (string) ($result['resolved_model'] ?? $connection->model);

        ModelCallLog::create([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'project_id' => $projectId,
            'provider' => $connection->provider,
            'model' => $usedModel,
            'status' => $result['status'],
            'prompt_tokens' => $result['usage']['prompt_tokens'] ?? null,
            'completion_tokens' => $result['usage']['completion_tokens'] ?? null,
            'total_tokens' => $result['usage']['total_tokens'] ?? null,
            'duration_seconds' => $result['duration_seconds'] ?? 0,
            'metadata' => [
                'feature' => 'image-generation',
                'slot' => 'image',
                'size' => $size,
                'usage_available' => ($result['usage'] ?? null) !== null,
                'provider_request_id' => $result['request_id'] ?? null,
                'request_sent' => ! ($result['before_send'] ?? false),
            ],
        ]);

        if (($result['status'] ?? '') === 'unknown') {
            return [
                'success' => false,
                'status' => 'unknown',
                'http_status' => 503,
                'code' => 'image_generation_unknown',
                'message' => '生图请求结果未知，已停止且未自动重试，请稍后确认后再决定是否重新生成。',
            ];
        }

        if (! ($result['success'] ?? false)) {
            return [
                'success' => false,
                'status' => 'failed',
                'http_status' => 422,
                'code' => 'image_generation_failed',
                'message' => $result['error'] ?? '生图失败，请检查生图模型配置和服务状态。',
            ];
        }

        $item = $result['body']['data'][0] ?? [];
        $extracted = $this->extractImageBytes($connection, is_array($item) ? $item : []);
        if (! $extracted['ok']) {
            return [
                'success' => false,
                'status' => 'failed',
                'http_status' => 422,
                'code' => $extracted['code'],
                'message' => $extracted['message'],
            ];
        }

        $ext = $extracted['ext'];
        $raw = $extracted['bytes'];
        $relativePath = 'generated-images/tenant-'.$tenantId.'/'.Str::uuid()->toString().'.'.$ext;
        if (! Storage::disk('local')->put($relativePath, $raw)) {
            return [
                'success' => false,
                'status' => 'failed',
                'http_status' => 500,
                'code' => 'image_storage_failed',
                'message' => '生成的图片写入本地存储失败，请检查磁盘空间后重试。',
            ];
        }

        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = mb_substr($prompt, 0, 60);
        }
        $alt = trim((string) ($input['alt'] ?? ''));
        if ($alt === '') {
            $alt = mb_substr($prompt, 0, 120);
        }

        try {
            $image = DB::transaction(function () use ($tenantId, $title, $alt, $relativePath, $article): ImageLibrary {
                $record = ImageLibrary::query()->create([
                    'tenant_id' => $tenantId,
                    'url' => '/api/v1/materials/images/pending/file',
                    'title' => $title,
                    'alt' => $alt,
                    'source' => 'ai_generated',
                    'storage' => 'local:'.$relativePath,
                ]);
                $record->update(['url' => '/api/v1/materials/images/'.$record->id.'/file']);
                if ($article !== null) {
                    $this->editorAssets->attach($article, $record->id);
                }

                return $record->fresh();
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($relativePath);
            throw $e;
        }

        return [
            'success' => true,
            'status' => 'completed',
            'http_status' => 201,
            'image' => $image,
            'provider' => $connection->provider,
            'model' => $usedModel,
            'revised_prompt' => is_string($item['revised_prompt'] ?? null) ? $item['revised_prompt'] : null,
            'attached_article_id' => $article?->id,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{ok: true, bytes: string, mime: string, ext: string}|array{ok: false, code: string, message: string}
     */
    private function extractImageBytes(ResolvedModelConnection $connection, array $item): array
    {
        $raw = null;
        if (is_string($item['b64_json'] ?? null) && $item['b64_json'] !== '') {
            $raw = $this->decodeBase64Payload($item['b64_json']);
        } elseif (is_string($item['url'] ?? null) && $item['url'] !== '') {
            $url = trim($item['url']);
            if (str_starts_with($url, 'data:image/')) {
                $raw = $this->decodeBase64Payload($url);
            } else {
                $download = $this->downloadImageUrl($connection, $url);
                if (! $download['ok']) {
                    return $download;
                }
                $raw = $download['bytes'];
            }
        }
        if (! is_string($raw) || $raw === '' || strlen($raw) > self::MAX_IMAGE_BYTES) {
            return [
                'ok' => false,
                'code' => 'invalid_image_payload',
                'message' => '模型返回的图片无法安全读取或不是有效的 PNG / JPEG / WebP 格式。',
            ];
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($raw);
        if (! is_string($mime) || ! isset(self::MIME_EXTENSIONS[$mime])) {
            return [
                'ok' => false,
                'code' => 'invalid_image_payload',
                'message' => '模型返回的图片无法安全读取或不是有效的 PNG / JPEG / WebP 格式。',
            ];
        }

        return ['ok' => true, 'bytes' => $raw, 'mime' => $mime, 'ext' => self::MIME_EXTENSIONS[$mime]];
    }

    private function decodeBase64Payload(string $value): ?string
    {
        $trimmed = trim($value);
        if (preg_match('~\Adata:image/[a-zA-Z0-9.+-]+;base64,(.+)\z~s', $trimmed, $m) === 1) {
            $trimmed = $m[1];
        }
        $decoded = base64_decode($trimmed, true);

        return is_string($decoded) && $decoded !== '' ? $decoded : null;
    }

    /**
     * @return array{ok: true, bytes: string}|array{ok: false, code: string, message: string}
     */
    private function downloadImageUrl(ResolvedModelConnection $connection, string $url): array
    {
        try {
            if ($connection->profile !== null) {
                $targetParts = parse_url($connection->baseUrl);
                $urlParts = parse_url($url);
                if (is_array($targetParts) && is_array($urlParts)
                    && ($urlParts['scheme'] ?? null) === ($targetParts['scheme'] ?? null)
                    && strtolower((string) ($urlParts['host'] ?? '')) === strtolower((string) ($targetParts['host'] ?? ''))
                    && ($urlParts['port'] ?? null) === ($targetParts['port'] ?? null)) {
                    $path = ($urlParts['path'] ?? '').(isset($urlParts['query']) ? '?'.$urlParts['query'] : '');
                    $response = $this->magpie->fetchLocalAsset($connection->profile, $path, 30, self::MAX_IMAGE_BYTES);

                    return $response->ok()
                        ? ['ok' => true, 'bytes' => $response->body()]
                        : ['ok' => false, 'code' => 'image_download_failed', 'message' => '从本机 Magpie 读取生成的图片失败，请稍后重试。'];
                }
            }
            $response = $this->outbound->withEnforcement()->get(
                $this->http->connectTimeout(5)->timeout(30)->withHeaders(['User-Agent' => 'Yanji']),
                $url,
                self::MAX_IMAGE_BYTES,
                maxRedirects: 2,
            );

            return $response->ok()
                ? ['ok' => true, 'bytes' => $response->body()]
                : ['ok' => false, 'code' => 'image_download_failed', 'message' => '模型已返回图片链接，但下载失败，请稍后重试。'];
        } catch (OutboundRequestBlockedException $e) {
            Log::warning('Generated image URL blocked by outbound policy', [
                'reason' => $e->reasonCode,
                'provider' => $connection->provider,
            ]);

            return [
                'ok' => false,
                'code' => 'image_download_blocked',
                'message' => '模型已生成图片外链，但下载被出站安全策略拦截（若本机开启了虚拟网卡/代理 Fake-IP 模式，建议优先使用支持 base64 返回的生图模型或调整代理分流规则）。',
            ];
        } catch (OutboundRequestFailedException|MagpieException) {
            return [
                'ok' => false,
                'code' => 'image_download_failed',
                'message' => '模型已生成图片外链，但网络下载失败，请检查网络连接后重试。',
            ];
        }
    }

    private function preferredOwnerForMagpie(ResolvedModelConnection $connection, int $tenantId): ?string
    {
        if ($connection->profile === null || $connection->model !== MagpieGateway::IMAGE_AUTO_MODEL) {
            return null;
        }
        try {
            $text = $this->connections->resolve('text', $tenantId);
            if ($text->profile !== null && str_contains($text->model, '/')) {
                return substr($text->model, 0, strpos($text->model, '/'));
            }
        } catch (ModelConnectionUnavailable|MagpieException) {
            // No text Magpie model configured; fallback order uses default priority.
        }

        return null;
    }
}
