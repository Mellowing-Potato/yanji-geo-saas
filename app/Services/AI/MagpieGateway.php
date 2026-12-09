<?php

namespace App\Services\AI;

use App\Models\ModelConnectionProfile;
use App\Services\Outbound\MagpieRequestScope;
use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;

final class MagpieGateway
{
    public const IMAGE_AUTO_MODEL = 'auto';

    private const PREFERRED_IMAGE_FALLBACKS = [
        'qwen-image-3.0-pro',
        'qwen-image-2.0-pro',
        'wan2.7-image-pro',
        'gpt-image-1',
        'glm-image',
    ];

    private const NON_CHAT_PREFIXES = [
        'qwen-image-',
        'qwen-tts',
        'qwen-asr',
        'qwen-audio',
        'qwen-mt-',
        'wan2.',
        'wan3.',
        'wan-',
        'wanx',
        'gpt-image-',
        'dall-e-',
        'glm-image',
        'cogview-',
        'imagen-',
        'flux-',
        'stable-diffusion',
        'sdxl',
        'sora-',
        'veo-',
        'kling-',
        'seedance-',
        'vidu-',
        'hailuo-',
        'jimeng-',
        'luma-',
        'runway-',
        'pika-',
        'cosyvoice',
        'paraformer',
        'whisper-',
        'tts-',
        'sambert-',
        'fun-asr',
        'text-embedding',
    ];

    public function __construct(
        private readonly MagpieTargets $targets,
        private readonly SafeOutboundHttpClient $outbound,
        private readonly SecureHttpFactory $http,
    ) {}

    public function targetRevision(ModelConnectionProfile $profile): string
    {
        return MagpieRequestScope::forProfile($this->targets, $profile, '/api/hello')->target->revision;
    }

    public function directory(ModelConnectionProfile $profile, bool $refresh = false): array
    {
        $catalog = $this->catalog($profile, $refresh);

        return ['version' => $catalog['version'], 'models' => $catalog['models']];
    }

    /**
     * 读取缓存目录供设置页即时回显（绝不发起网络请求）。
     *
     * @return array{version: string, models: list<array<string, mixed>>}|null
     */
    public function cachedDirectory(ModelConnectionProfile $profile): ?array
    {
        if ($profile->provider !== 'magpie' || ! $profile->enabled || ! $profile->exists) {
            return null;
        }
        try {
            $scope = MagpieRequestScope::forProfile($this->targets, $profile, '/api/hello');
        } catch (MagpieException) {
            return null;
        }
        $cached = Cache::get($this->uiCacheKey($profile, $scope->target));
        if (! is_array($cached) || ! is_string($cached['version'] ?? null) || ! is_array($cached['models'] ?? null)) {
            return null;
        }

        return ['version' => $cached['version'], 'models' => $cached['models']];
    }

    public function model(ModelConnectionProfile $profile): array
    {
        $model = $this->selected($profile, $this->catalog($profile, refresh: true));
        if ($profile->slot === 'text' || $profile->slot === 'vision') {
            unset($model['auto'], $model['recommended'], $model['recommendation_tag'], $model['tier']);
        }

        return $model;
    }

    private const OPTIONAL_CHAT_PARAMS = ['temperature', 'top_p', 'presence_penalty', 'frequency_penalty'];

    public function post(ModelConnectionProfile $profile, array $payload, int $timeout): Response
    {
        $catalog = $this->catalog($profile, refresh: false);
        $model = $this->selected($profile, $catalog);
        if (($payload['model'] ?? null) !== $model['id']) {
            throw new MagpieException('connection_changed');
        }
        $scope = MagpieRequestScope::forProfile($this->targets, $profile, '/v1/chat/completions', $catalog['pinned_ip']);
        $payload['stream'] = false;
        // Do not impose artificial output token caps on Magpie-routed models; let each model use its full native capacity.
        unset($payload['max_tokens'], $payload['max_completion_tokens']);
        if ($model['id'] === self::IMAGE_AUTO_MODEL || str_ends_with($model['id'], '/'.self::IMAGE_AUTO_MODEL)) {
            foreach (self::OPTIONAL_CHAT_PARAMS as $param) {
                unset($payload[$param]);
            }
        }
        $credential = $scope->bearer();
        $response = $this->request($scope, $credential, $timeout, $payload);

        if ($response->status() === 400) {
            $unsupported = $this->detectUnsupportedOptionalParams($response, $payload);
            if ($unsupported !== []) {
                foreach ($unsupported as $param) {
                    unset($payload[$param]);
                }

                return $this->request($scope, $credential, $timeout, $payload);
            }
        }

        return $response;
    }

    /**
     * 解析 HTTP 400 明确拒绝的可选采样参数（如 reasoning/auto 路由拒绝 temperature）。
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function detectUnsupportedOptionalParams(Response $response, array $payload): array
    {
        $message = $response->json('error.message');
        if (! is_string($message) || $message === '') {
            return [];
        }
        if (preg_match('/does not support parameter|unsupported parameter|not supported/i', $message) !== 1) {
            return [];
        }
        $matched = [];
        foreach (self::OPTIONAL_CHAT_PARAMS as $param) {
            if (array_key_exists($param, $payload) && preg_match('/\b'.preg_quote($param, '/').'\b/i', $message) === 1) {
                $matched[] = $param;
            }
        }

        return $matched;
    }

    /**
     * 调用 Magpie /v1/embeddings。
     */
    public function postEmbedding(ModelConnectionProfile $profile, array $payload, int $timeout): Response
    {
        $catalog = $this->catalog($profile, refresh: false);
        $model = $this->selected($profile, $catalog);
        if (($payload['model'] ?? null) !== $model['id']) {
            throw new MagpieException('connection_changed');
        }
        $scope = MagpieRequestScope::forProfile($this->targets, $profile, '/v1/embeddings', $catalog['pinned_ip']);

        return $this->request($scope, $scope->bearer(), $timeout, $payload);
    }

    /**
     * 调用 Magpie /v1/images/generations。
     * 当模型为 auto 且返回明确客户端拒绝（400/403/404/422）时，从 ?kind=image 目录自动选择 1 个可用生图模型重试一次；
     * 5xx / 网络异常 / 超时结果未知时绝不自动重试。
     *
     * @return array{response: Response, model: string}
     */
    public function postImage(
        ModelConnectionProfile $profile,
        array $payload,
        int $timeout,
        ?string $preferredOwner = null,
    ): array {
        $catalog = $this->catalog($profile, refresh: false);
        $model = $this->selected($profile, $catalog);
        $requestedModel = $model['id'];
        if (($payload['model'] ?? null) !== $requestedModel) {
            throw new MagpieException('connection_changed');
        }
        $scope = MagpieRequestScope::forProfile($this->targets, $profile, '/v1/images/generations', $catalog['pinned_ip']);
        $credential = $scope->bearer();

        if ($requestedModel === self::IMAGE_AUTO_MODEL) {
            $firstPayload = $payload;
            $firstResponse = $this->request($scope, $credential, $timeout, $firstPayload);
            if ($firstResponse->successful() || ! in_array($firstResponse->status(), [400, 403, 404, 422], true)) {
                return ['response' => $firstResponse, 'model' => $requestedModel];
            }
            $fallback = $this->pickFallbackImageModel($catalog['models'], $preferredOwner);
            if ($fallback === null) {
                return ['response' => $firstResponse, 'model' => $requestedModel];
            }
            $retryPayload = $payload;
            $retryPayload['model'] = $fallback;
            $retryResponse = $this->request($scope, $credential, $timeout, $retryPayload);

            return ['response' => $retryResponse, 'model' => $fallback];
        }

        $response = $this->request($scope, $credential, $timeout, $payload);
        if ($response->status() === 400 && array_key_exists('response_format', $payload)) {
            $errMsg = $response->json('error.message');
            if (is_string($errMsg) && preg_match('/response_format/i', $errMsg) === 1) {
                unset($payload['response_format']);
                $response = $this->request($scope, $credential, $timeout, $payload);
            }
        }

        return ['response' => $response, 'model' => $requestedModel];
    }

    /**
     * 通过已授权且固定 IP 的 Magpie 同源连接下载生成的图片资源（禁止跨源与重定向）。
     */
    public function fetchLocalAsset(ModelConnectionProfile $profile, string $assetPath, int $timeout = 30, int $maxBytes = 20 * 1024 * 1024): Response
    {
        $catalog = $this->catalog($profile, refresh: false);
        $scope = MagpieRequestScope::forAsset($this->targets, $profile, $assetPath, $catalog['pinned_ip']);
        $request = $this->http->connectTimeout(5)->timeout($timeout)
            ->withHeaders(['User-Agent' => 'Yanji'])
            ->withToken($scope->bearer());

        return $this->outbound->withEnforcement()->send(
            $request,
            'GET',
            $scope->url(),
            [],
            min($maxBytes, (int) config('geo.outbound_max_bytes', 50 * 1024 * 1024)),
            maxRedirects: 0,
            magpie: $scope,
        );
    }

    private function catalog(ModelConnectionProfile $profile, bool $refresh): array
    {
        $scope = MagpieRequestScope::forProfile($this->targets, $profile, '/api/hello');
        $credential = $scope->bearer();
        $key = $this->catalogCacheKey($profile, $scope->target);
        $uiKey = $this->uiCacheKey($profile, $scope->target);
        $cached = $refresh ? null : Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        Cache::forget($key);

        $modelsPath = match ($profile->slot) {
            'image' => '/v1/models?kind=image',
            'embedding' => '/v1/models?kind=embedding',
            default => '/v1/models',
        };

        try {
            $ip = $this->outbound->resolveTarget($scope->url(), $scope)->selectedIp;
            $helloScope = MagpieRequestScope::forProfile($this->targets, $profile, '/api/hello', $ip);
            $hello = $this->request($helloScope, null, 10);
            if ($hello->status() === 401 || $hello->status() === 403) {
                throw new MagpieException('authentication_failed');
            }
            $version = $hello->json('version');
            if (! $hello->ok() || $hello->json('name') !== 'magpie'
                || ! is_string($version) || preg_match('/\A[A-Za-z0-9._+\-]{1,80}\z/', $version) !== 1) {
                throw new MagpieException('invalid_identity');
            }
            $modelsScope = MagpieRequestScope::forProfile($this->targets, $profile, $modelsPath, $ip);
            $response = $this->request($modelsScope, $credential, 15);
        } catch (OutboundRequestFailedException) {
            throw new MagpieException('unreachable');
        } catch (OutboundRequestBlockedException $e) {
            throw new MagpieException(match ($e->reasonCode) {
                'magpie_target_unauthorized' => 'target_unauthorized',
                'magpie_connection_changed', 'magpie_address_changed' => 'connection_changed',
                'magpie_connection_disabled' => 'connection_disabled',
                'magpie_address_not_authorized' => 'target_unauthorized',
                'dns_resolution_failed' => 'unreachable',
                default => 'invalid_catalog',
            });
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new MagpieException('authentication_failed');
        }

        $models = match ($profile->slot) {
            'image' => $this->parseImageCatalog($response),
            'embedding' => $this->parseEmbeddingCatalog($response),
            default => $this->parseChatCatalog($response),
        };

        // An edit or authorization change during discovery cannot repopulate this profile's current catalog.
        $scope->currentProfile();
        $catalog = ['version' => $version, 'models' => $models, 'pinned_ip' => $ip];
        Cache::put($key, $catalog, 30);
        Cache::put($uiKey, ['version' => $version, 'models' => $models], 600);

        return $catalog;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseChatCatalog(Response $response): array
    {
        $rows = $response->json('data');
        if (! $response->ok() || ! is_array($rows) || ! array_is_list($rows)) {
            throw new MagpieException('invalid_catalog');
        }
        $models = [];
        $owners = [];
        $seen = [];
        $visionOwners = [];

        foreach ($rows as $row) {
            if (! is_array($row) || ! ModelConnectionProfile::validModelId($row['id'] ?? null)) {
                throw new MagpieException('invalid_catalog');
            }
            if (! $this->isChatCatalogEntry($row)) {
                continue;
            }
            $id = $row['id'];
            if (isset($seen[$id])) {
                throw new MagpieException('invalid_catalog');
            }
            $seen[$id] = true;
            $imageInput = $this->detectImageInput($row);
            $owner = $this->extractOwner($row, $id);
            if ($imageInput === true && $owner !== null) {
                $visionOwners[$owner] = true;
            }
            $classification = $this->classifyChatModel($id);
            $models[] = [
                'id' => $id,
                'display_name' => ModelConnectionProfile::validModelId($row['display_name'] ?? null) ? $row['display_name'] : $id,
                'image_input' => $imageInput,
                // The gateway catalog does not advertise JSON response format support.
                'json_object' => null,
                'json_schema' => null,
                'auto' => $classification['auto'],
                'recommended' => $classification['recommended'],
                'recommendation_tag' => $classification['recommendation_tag'],
                'tier' => $classification['tier'],
                '_sort' => [
                    'tier_rank' => $classification['tier_rank'],
                    'sub_rank' => $classification['sub_rank'],
                    'version_score' => $classification['version_score'],
                    'index' => count($models),
                ],
            ];
            $owners[] = $owner;
        }

        if ($models === []) {
            throw new MagpieException('empty_catalog');
        }

        // For auto / <provider>/auto routing groups whose metadata omits input modalities,
        // infer image_input = true if at least one concrete sibling model under the same owner supports vision.
        foreach ($models as $idx => $entry) {
            if ($entry['image_input'] !== null) {
                continue;
            }
            $id = $entry['id'];
            $isAutoGroup = $id === 'auto' || str_ends_with($id, '/auto');
            if (! $isAutoGroup) {
                continue;
            }
            if ($id === 'auto' && $visionOwners !== []) {
                $models[$idx]['image_input'] = true;
            } elseif ($owners[$idx] !== null && isset($visionOwners[$owners[$idx]])) {
                $models[$idx]['image_input'] = true;
            }
        }

        usort($models, static function (array $a, array $b): int {
            $sa = $a['_sort'];
            $sb = $b['_sort'];

            return ($sa['tier_rank'] <=> $sb['tier_rank'])
                ?: ($sa['sub_rank'] <=> $sb['sub_rank'])
                ?: ($sb['version_score'] <=> $sa['version_score'])
                ?: ($sa['index'] <=> $sb['index']);
        });

        foreach ($models as &$entry) {
            unset($entry['_sort']);
        }
        unset($entry);

        return $models;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseImageCatalog(Response $response): array
    {
        $rows = $response->ok() ? $response->json('data') : null;
        if (! $response->ok() && in_array($response->status(), [400, 404, 422, 501], true)) {
            // Older Magpie versions without ?kind=image still accept /v1/images/generations with model=auto.
            return [$this->autoImageModelEntry()];
        }
        if (! $response->ok() || ! is_array($rows) || ! array_is_list($rows)) {
            throw new MagpieException('invalid_catalog');
        }
        $models = [];
        $seen = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! ModelConnectionProfile::validModelId($row['id'] ?? null)) {
                throw new MagpieException('invalid_catalog');
            }
            $id = $row['id'];
            if ($id === self::IMAGE_AUTO_MODEL || isset($seen[$id])) {
                continue;
            }
            $kind = $row['kind'] ?? null;
            if (is_string($kind) && $kind !== '' && $kind !== 'image') {
                continue;
            }
            $seen[$id] = true;
            $models[] = [
                'id' => $id,
                'display_name' => ModelConnectionProfile::validModelId($row['display_name'] ?? null) ? $row['display_name'] : $id,
                'image_generation' => true,
                'auto' => false,
                'owned_by' => $this->extractOwner($row, $id),
            ];
        }
        if ($models === []) {
            throw new MagpieException('empty_image_catalog');
        }

        array_unshift($models, $this->autoImageModelEntry());

        return $models;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseEmbeddingCatalog(Response $response): array
    {
        $rows = $response->json('data');
        if (! $response->ok() || ! is_array($rows) || ! array_is_list($rows)) {
            throw new MagpieException('invalid_catalog');
        }
        $models = [];
        $seen = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! ModelConnectionProfile::validModelId($row['id'] ?? null)) {
                throw new MagpieException('invalid_catalog');
            }
            $kind = $row['kind'] ?? null;
            if (is_string($kind) && $kind !== '' && $kind !== 'embedding') {
                continue;
            }
            $id = $row['id'];
            if (isset($seen[$id])) {
                throw new MagpieException('invalid_catalog');
            }
            $seen[$id] = true;
            $models[] = [
                'id' => $id,
                'display_name' => ModelConnectionProfile::validModelId($row['display_name'] ?? null) ? $row['display_name'] : $id,
                'embedding' => true,
            ];
        }
        if ($models === []) {
            throw new MagpieException('empty_embedding_catalog');
        }

        return $models;
    }

    private function autoImageModelEntry(): array
    {
        return [
            'id' => self::IMAGE_AUTO_MODEL,
            'display_name' => 'auto（自动路由生图模型）',
            'image_generation' => true,
            'auto' => true,
            'owned_by' => null,
        ];
    }

    private function isChatCatalogEntry(array $row): bool
    {
        if (! in_array($row['kind'] ?? 'chat', ['chat', 'model'], true)) {
            return false;
        }
        $output = is_array($row['modalities'] ?? null) ? ($row['modalities']['output'] ?? null) : null;
        if (! is_array($output)) {
            $output = is_array($row['output_modalities'] ?? null) ? $row['output_modalities'] : null;
        }
        if (is_array($output) && array_is_list($output) && $output !== [] && ! in_array('text', $output, true)) {
            return false;
        }
        $endpoints = $row['supported_endpoint_types'] ?? null;
        if (is_array($endpoints) && array_is_list($endpoints) && $endpoints !== []) {
            $hasChatEndpoint = false;
            foreach ($endpoints as $ep) {
                if (is_string($ep) && preg_match('/chat|message|response|openai|anthropic|gemini/i', $ep) === 1
                    && ! str_contains(strtolower($ep), 'image') && ! str_contains(strtolower($ep), 'embed')) {
                    $hasChatEndpoint = true;
                    break;
                }
            }
            if (! $hasChatEndpoint) {
                return false;
            }
        }
        $id = strtolower((string) ($row['id'] ?? ''));
        $bare = str_contains($id, '/') ? substr($id, strrpos($id, '/') + 1) : $id;
        foreach (self::NON_CHAT_PREFIXES as $prefix) {
            if (str_starts_with($bare, $prefix)) {
                return false;
            }
        }
        if (preg_match('/(?:^|[-_.])(video|t2v|i2v|v2v|t2i|i2i|tts|asr|rerank|reranker|embedding|embeddings)(?:$|[-_.])/i', $bare) === 1) {
            return false;
        }

        return true;
    }

    /**
     * 对对话模型做确定性推荐分级，不改变原始模型 ID：
     * - auto / <provider>/auto：置顶推荐自动路由
     * - 稳定旗舰模型（max/pro/plus/opus/sonnet，排除快照与实验版）：推荐用于长文与诊断
     * - 常规对话模型：保留原有顺序
     * - 日期快照、preview/experimental 及 decision 专用模型：沉底次选
     *
     * @return array{auto: bool, recommended: bool, recommendation_tag: ?string, tier: string, tier_rank: int, sub_rank: int, version_score: int}
     */
    private function classifyChatModel(string $id): array
    {
        $lower = strtolower($id);
        $bare = str_contains($lower, '/') ? substr($lower, strrpos($lower, '/') + 1) : $lower;

        if ($lower === 'auto' || str_ends_with($lower, '/auto')) {
            return [
                'auto' => true,
                'recommended' => true,
                'recommendation_tag' => '推荐 · 自动路由',
                'tier' => 'recommended',
                'tier_rank' => 0,
                'sub_rank' => 0,
                'version_score' => 999999,
            ];
        }

        $isSnapshot = preg_match('/-(?:(?:20\d{2})?(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01]))$/', $bare) === 1;
        $isSecondary = $isSnapshot
            || preg_match('/(?:^|[-_.])(preview|experimental|exp|beta|alpha|decision)(?:$|[-_.])/', $bare) === 1;

        if ($isSecondary) {
            return [
                'auto' => false,
                'recommended' => false,
                'recommendation_tag' => null,
                'tier' => 'secondary',
                'tier_rank' => 3,
                'sub_rank' => 0,
                'version_score' => 0,
            ];
        }

        $isLightweight = preg_match('/(?:^|[-_.])(flash|mini|lite|nano|haiku|air|turbo)(?:$|[-_.])/', $bare) === 1;
        if (! $isLightweight && preg_match('/(?:^|[-_.])(max|opus|pro|sonnet|plus)(?:$|[-_.])/', $bare, $match) === 1) {
            $subRank = match ($match[1]) {
                'max', 'opus' => 0,
                'pro', 'sonnet' => 1,
                default => 2,
            };

            return [
                'auto' => false,
                'recommended' => true,
                'recommendation_tag' => '推荐 · 长文与诊断',
                'tier' => 'recommended',
                'tier_rank' => 1,
                'sub_rank' => $subRank,
                'version_score' => $this->extractVersionScore($bare),
            ];
        }

        return [
            'auto' => false,
            'recommended' => false,
            'recommendation_tag' => null,
            'tier' => 'standard',
            'tier_rank' => 2,
            'sub_rank' => 0,
            'version_score' => 0,
        ];
    }

    private function extractVersionScore(string $bare): int
    {
        if (preg_match('/(?:v|qwen|gpt|claude|gemini|glm|llama|deepseek)[-_.]?(\d+)(?:\.(\d+))?/', $bare, $m) === 1) {
            return ((int) $m[1]) * 100 + ((int) ($m[2] ?? 0));
        }

        return 0;
    }

    private function detectImageInput(array $row): ?bool
    {
        $input = is_array($row['modalities'] ?? null) ? ($row['modalities']['input'] ?? null) : null;
        if (is_array($input) && array_is_list($input)) {
            return in_array('image', $input, true);
        }
        $inputModalities = $row['input_modalities'] ?? null;
        if (is_array($inputModalities) && array_is_list($inputModalities)) {
            return in_array('image', $inputModalities, true);
        }
        $visionCap = is_array($row['capabilities'] ?? null) ? ($row['capabilities']['vision'] ?? null) : null;
        if (is_bool($visionCap)) {
            return $visionCap;
        }

        return null;
    }

    private function extractOwner(array $row, string $id): ?string
    {
        if (is_string($row['owned_by'] ?? null) && trim($row['owned_by']) !== '') {
            return trim($row['owned_by']);
        }
        $slash = strpos($id, '/');
        if ($slash !== false && $slash > 0) {
            return substr($id, 0, $slash);
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $models
     */
    private function pickFallbackImageModel(array $models, ?string $preferredOwner): ?string
    {
        $concrete = array_values(array_filter(
            $models,
            static fn (array $m): bool => is_string($m['id'] ?? null) && $m['id'] !== self::IMAGE_AUTO_MODEL,
        ));
        if ($concrete === []) {
            return null;
        }
        $groups = [$concrete];
        if ($preferredOwner !== null && $preferredOwner !== '') {
            $ownerMatches = array_values(array_filter(
                $concrete,
                static fn (array $m): bool => ($m['owned_by'] ?? null) === $preferredOwner
                    || str_starts_with((string) $m['id'], $preferredOwner.'/'),
            ));
            if ($ownerMatches !== []) {
                array_unshift($groups, $ownerMatches);
            }
        }
        foreach ($groups as $pool) {
            foreach (self::PREFERRED_IMAGE_FALLBACKS as $preferred) {
                foreach ($pool as $entry) {
                    $id = (string) $entry['id'];
                    $bare = str_contains($id, '/') ? substr($id, strrpos($id, '/') + 1) : $id;
                    if (strcasecmp($bare, $preferred) === 0 || strcasecmp($id, $preferred) === 0) {
                        return $id;
                    }
                }
            }
            if ($pool !== []) {
                return (string) $pool[0]['id'];
            }
        }

        return null;
    }

    private function catalogCacheKey(ModelConnectionProfile $profile, MagpieTarget $target): string
    {
        return 'magpie.catalog.'.hash('sha256', serialize([
            $profile->tenant_id, $profile->id, $profile->slot, $profile->revision, $target->revision, $target->baseUrl,
        ]));
    }

    private function uiCacheKey(ModelConnectionProfile $profile, MagpieTarget $target): string
    {
        return 'magpie.catalog.ui.'.hash('sha256', serialize([
            $profile->tenant_id, $profile->id, $profile->slot, $profile->revision, $target->revision, $target->baseUrl,
        ]));
    }

    private function selected(ModelConnectionProfile $profile, array $catalog): array
    {
        if (! ModelConnectionProfile::validModelId($profile->model)) {
            throw new MagpieException('model_required');
        }
        foreach ($catalog['models'] as $model) {
            if ($model['id'] !== $profile->model) {
                continue;
            }
            if ($profile->slot === 'vision' && ($model['image_input'] ?? null) !== true) {
                throw new MagpieException(($model['image_input'] ?? null) === false ? 'image_unsupported' : 'image_unconfirmed');
            }

            return $model;
        }

        throw new MagpieException($profile->slot === 'image' ? 'image_model_unavailable' : 'model_unavailable');
    }

    private function request(
        MagpieRequestScope $scope,
        #[\SensitiveParameter] ?string $credential,
        int $timeout,
        array $payload = [],
    ): Response {
        $maxBytes = min((int) config('geo.outbound_ai_max_bytes', 8 * 1024 * 1024),
            (int) config('geo.outbound_max_bytes', 50 * 1024 * 1024));
        if ($scope->url() === $scope->target->origin.'/api/hello') {
            $maxBytes = min($maxBytes, 16384);
        } elseif ($scope->url() === $scope->target->origin.'/v1/images/generations') {
            $maxBytes = min(25 * 1024 * 1024, (int) config('geo.outbound_max_bytes', 50 * 1024 * 1024));
        }
        $request = $this->http->acceptJson()->asJson()->connectTimeout(5)->timeout($timeout)
            ->withHeaders(['User-Agent' => 'Yanji']);
        if ($credential !== null) {
            $request->withToken($credential);
        }

        return $this->outbound->withEnforcement()->send(
            $request, $scope->method(), $scope->url(), $payload, $maxBytes, magpie: $scope,
        );
    }
}
