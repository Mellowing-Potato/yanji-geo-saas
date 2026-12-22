<?php

namespace App\Services\AI;

use App\Models\ModelConnectionProfile;
use App\Models\TenantAiKey;
use App\Services\Geo\AiVisibility\AiProviderEndpointPolicy;
use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Zero-cost model catalog discovery and automatic official endpoint adaptation for direct providers.
 * Only calls GET {base_url}/models — never sends chat/image/embedding generation requests.
 */
final class DirectModelDiscoveryService
{
    private const OFFICIAL_DASHSCOPE_BASE_URLS = [
        'https://dashscope.aliyuncs.com/compatible-mode/v1',
        'https://dashscope-intl.aliyuncs.com/compatible-mode/v1',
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
        'doubao-seedream',
        'doubao-seedance',
        'doubao-embedding',
    ];

    public function __construct(
        private readonly SafeOutboundHttpClient $outbound,
        private readonly SecureHttpFactory $http,
        private readonly ModelEndpointClient $client,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function discover(array $input, int $tenantId): array
    {
        $data = Validator::make($input, [
            'slot' => ['required', Rule::in(ModelConfiguration::SLOTS)],
            'provider' => ['required', Rule::in(array_keys(config('ai-providers')))],
            'base_url' => ['nullable', 'string', 'max:2048'],
            'api_key' => ['nullable', 'string', 'min:1', 'max:500', 'regex:/^[^\s\x00-\x1f\x7f]+$/'],
            'reuse_slot' => ['nullable', Rule::in(['text'])],
        ])->validate();

        $originalProvider = $data['provider'];
        $originalBaseUrl = rtrim(trim((string) ($data['base_url'] ?? '')), '/');
        $slot = $data['slot'];

        $tokenPlanCandidates = $this->tokenPlanCandidates();
        $isDashScopeFamily = in_array($originalProvider, ['dashscope', 'dashscope_token_plan'], true);
        $isOfficialDashScopeUrl = $originalBaseUrl === ''
            || in_array($originalBaseUrl, self::OFFICIAL_DASHSCOPE_BASE_URLS, true)
            || in_array($originalBaseUrl, $tokenPlanCandidates, true);

        $providedKey = trim((string) ($data['api_key'] ?? ''));
        $isTokenPlanKeyInput = $providedKey !== '' && $this->isTokenPlanKey($providedKey);

        // Resolve API key strictly within this tenant and endpoint boundary.
        $apiKey = $providedKey;
        if ($apiKey === '') {
            $old = TenantAiKey::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('slot', $slot)
                ->first();
            $candidateBaseUrl = $originalBaseUrl !== ''
                ? $originalBaseUrl
                : rtrim((string) config("ai-providers.{$originalProvider}.base_url", ''), '/');

            if ($old && $old->provider === $originalProvider && ($old->metadata['base_url'] ?? '') === $candidateBaseUrl) {
                $apiKey = $old->getDecryptedKey();
            } elseif (($data['reuse_slot'] ?? null) === 'text' && $slot !== 'text') {
                $textKey = TenantAiKey::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('slot', 'text')
                    ->active()
                    ->first();
                if (! $textKey || $textKey->provider !== $originalProvider || ($textKey->metadata['base_url'] ?? '') !== $candidateBaseUrl) {
                    throw ValidationException::withMessages(['api_key' => '当前文本模型未配置相同供应商与地址，无法复用其 API Key，请手动填写。']);
                }
                $apiKey = $textKey->getDecryptedKey();
            } else {
                throw ValidationException::withMessages(['api_key' => '请先填写 API Key 再读取可用模型。']);
            }
        }

        $isTokenPlanKey = $this->isTokenPlanKey($apiKey);
        $effectiveProvider = $originalProvider;
        $candidates = [];
        $adaptedForTokenPlan = false;

        if ($isDashScopeFamily && $isOfficialDashScopeUrl && ($isTokenPlanKey || $originalProvider === 'dashscope_token_plan')) {
            $effectiveProvider = 'dashscope_token_plan';
            $adaptedForTokenPlan = $isTokenPlanKeyInput || $isTokenPlanKey;
            $candidates = $tokenPlanCandidates;
            if (in_array($originalBaseUrl, $candidates, true)) {
                $candidates = array_values(array_unique([$originalBaseUrl, ...$candidates]));
            }
        } else {
            $baseUrl = $originalBaseUrl !== ''
                ? $originalBaseUrl
                : rtrim((string) config("ai-providers.{$originalProvider}.base_url", ''), '/');
            if ($baseUrl === '') {
                throw ValidationException::withMessages(['base_url' => '请填写服务商的 Base URL。']);
            }
            $candidates = [$baseUrl];
        }

        $lastError = '未能读取可用模型列表，请检查配置。';
        $lastErrorCode = 'discovery_failed';
        $lastProxyFakeIp = false;
        $lastStatus = 422;

        foreach ($candidates as $baseUrl) {
            try {
                $this->assertSafeBaseUrl($baseUrl, $slot);
            } catch (OutboundRequestBlockedException $e) {
                if ($e->proxyFakeIp) {
                    $lastError = $e->proxyFakeIpHint();
                    $lastErrorCode = 'proxy_fake_ip';
                    $lastProxyFakeIp = true;
                } else {
                    $lastError = '模型地址未通过出站检查。请检查域名；本机或内网服务需要管理员配置精确的主机白名单。';
                    $lastErrorCode = 'outbound_blocked';
                    $lastProxyFakeIp = false;
                }
                $lastStatus = 422;

                continue;
            } catch (OutboundRequestFailedException) {
                $lastError = '无法连接模型服务，请检查网络或代理设置后重试。';
                $lastErrorCode = 'unreachable';
                $lastProxyFakeIp = false;
                $lastStatus = 422;

                continue;
            }

            try {
                $response = $this->outbound->withEnforcement()->get(
                    $this->http->withToken($apiKey)->acceptJson()->connectTimeout(6)->timeout(12),
                    $baseUrl.'/models',
                    maxBytes: 2 * 1024 * 1024,
                    maxRedirects: 0,
                );
            } catch (OutboundRequestBlockedException $e) {
                if ($e->proxyFakeIp) {
                    $lastError = $e->proxyFakeIpHint();
                    $lastErrorCode = 'proxy_fake_ip';
                    $lastProxyFakeIp = true;
                } else {
                    $lastError = '模型地址未通过出站检查。请检查域名；本机或内网服务需要管理员配置精确的主机白名单。';
                    $lastErrorCode = 'outbound_blocked';
                    $lastProxyFakeIp = false;
                }
                $lastStatus = 422;

                continue;
            } catch (OutboundRequestFailedException) {
                $lastError = '无法连接模型服务，请检查网络或代理设置后重试。';
                $lastErrorCode = 'unreachable';
                $lastProxyFakeIp = false;
                $lastStatus = 422;
                break;
            }

            if ($response->ok()) {
                $rows = $response->json('data');
                if (! is_array($rows) || ! array_is_list($rows)) {
                    $lastError = '服务返回的模型目录格式不符合 OpenAI 兼容规范。';
                    $lastErrorCode = 'unsupported_catalog';
                    $lastProxyFakeIp = false;
                    $lastStatus = 422;
                    break;
                }

                $classified = $this->classifyCatalog($rows, $slot);
                $autoAdapted = $effectiveProvider !== $originalProvider || $baseUrl !== $originalBaseUrl;
                $adaptedReason = null;
                if ($autoAdapted && $adaptedForTokenPlan) {
                    $adaptedReason = $baseUrl === $this->defaultTokenPlanUrl()
                        ? '已识别阿里云百炼 Token Plan 专属密钥，已自动切换为专属接入地址并拉取可用模型。'
                        : "已识别阿里云百炼 Token Plan / Coding Plan 专属密钥，已自动匹配官方端点 {$baseUrl} 并拉取可用模型。";
                }

                return [
                    'success' => true,
                    'provider' => $effectiveProvider,
                    'provider_name' => (string) config("ai-providers.{$effectiveProvider}.name", $effectiveProvider),
                    'base_url' => $baseUrl,
                    'auto_adapted' => $autoAdapted,
                    'adapted_reason' => $adaptedReason,
                    'models' => $classified['models'],
                    'recommended_model' => $classified['recommended_model'],
                    'recommended_slots' => $classified['recommended_slots'],
                    'counts' => $classified['counts'],
                ];
            }

            $status = $response->status();
            $lastError = $this->client->describeRejectedResponse($status, $response->json(), false);
            $lastProxyFakeIp = false;
            $lastStatus = $status >= 400 && $status < 500 ? 422 : 502;
            if (in_array($status, [404, 405, 501], true)) {
                $lastErrorCode = 'unsupported_catalog';
                $lastError = '该服务不支持自动读取模型列表，请手动填写模型 ID 后保存或测试连接。';
                break;
            }
            if (in_array($status, [401, 403], true)) {
                $lastErrorCode = 'auth_failed';
                // Only probe the next official Token Plan endpoint on explicit auth/subscription rejection.
                if ($effectiveProvider === 'dashscope_token_plan') {
                    continue;
                }
                break;
            }
            $lastErrorCode = 'upstream_rejected';

            break;
        }

        return [
            'success' => false,
            'http_status' => $lastStatus,
            'error_code' => $lastErrorCode,
            'proxy_fake_ip' => $lastProxyFakeIp,
            'provider' => $effectiveProvider,
            'base_url' => $candidates[0] ?? $originalBaseUrl,
            'message' => $lastError,
        ];
    }

    /**
     * @return list<string>
     */
    private function tokenPlanCandidates(): array
    {
        $configured = config('ai-providers.dashscope_token_plan.candidate_base_urls', []);
        $urls = array_values(array_filter(array_map(
            static fn ($url) => is_string($url) ? rtrim(trim($url), '/') : '',
            is_array($configured) ? $configured : [],
        )));
        if ($urls === []) {
            return [$this->defaultTokenPlanUrl()];
        }

        return $urls;
    }

    private function defaultTokenPlanUrl(): string
    {
        return rtrim((string) config('ai-providers.dashscope_token_plan.base_url', 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1'), '/');
    }

    private function isTokenPlanKey(string $apiKey): bool
    {
        $prefixes = config('ai-providers.dashscope_token_plan.key_prefixes', [implode('-', ['sk', 'sp', ''])]);
        foreach ((array) $prefixes as $prefix) {
            if (is_string($prefix) && $prefix !== '' && str_starts_with($apiKey, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function assertSafeBaseUrl(string $baseUrl, string $slot): void
    {
        $parts = parse_url($baseUrl);
        if (! is_array($parts) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw ValidationException::withMessages(['base_url' => '模型地址不能包含账号、密码、查询参数或片段。']);
        }
        $this->outbound->withEnforcement()->resolveTarget($baseUrl);
        if ($slot === 'visibility') {
            try {
                (new AiProviderEndpointPolicy(
                    config('geo.visibility.allowed_hosts', ['ark.cn-beijing.volces.com']),
                ))->assertAllowed($baseUrl);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['base_url' => '豆包监测地址必须使用 HTTPS，并在管理员配置的方舟主机白名单内。']);
            }
        }
    }

    /**
     * @param  list<mixed>  $rows
     * @return array{
     *   models: list<array<string, mixed>>,
     *   recommended_model: ?string,
     *   recommended_slots: array<string, ?string>,
     *   counts: array<string, int>
     * }
     */
    private function classifyCatalog(array $rows, string $slot): array
    {
        $seen = [];
        $textModels = [];
        $visionModels = [];
        $imageModels = [];
        $embeddingModels = [];

        foreach ($rows as $row) {
            if (! is_array($row) || ! ModelConnectionProfile::validModelId($row['id'] ?? null)) {
                continue;
            }
            $id = (string) $row['id'];
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;

            $displayName = ModelConnectionProfile::validModelId($row['display_name'] ?? null)
                ? (string) $row['display_name']
                : $id;
            $lower = strtolower($id);
            $bare = str_contains($lower, '/') ? substr($lower, strrpos($lower, '/') + 1) : $lower;

            if ($this->isImageModel($row, $bare)) {
                $imageModels[] = [
                    'id' => $id,
                    'display_name' => $displayName,
                    'recommended' => false,
                    'recommendation_tag' => null,
                    'tier' => 'standard',
                    '_sort' => [
                        'tier_rank' => $this->imageRank($bare),
                        'sub_rank' => 0,
                        'version_score' => $this->extractVersionScore($bare),
                        'index' => count($imageModels),
                    ],
                ];

                continue;
            }

            if ($this->isEmbeddingModel($row, $bare)) {
                $embeddingModels[] = [
                    'id' => $id,
                    'display_name' => $displayName,
                    'recommended' => false,
                    'recommendation_tag' => null,
                    'tier' => 'standard',
                    '_sort' => [
                        'tier_rank' => str_contains($bare, 'qwen3.7') ? 0 : (str_contains($bare, 'v4') ? 1 : 2),
                        'sub_rank' => 0,
                        'version_score' => $this->extractVersionScore($bare),
                        'index' => count($embeddingModels),
                    ],
                ];

                continue;
            }

            if (! $this->isChatEntry($row, $bare)) {
                continue;
            }

            $classification = $this->classifyChatModel($id);
            $supportsVision = $this->supportsVision($row, $bare);
            $entry = [
                'id' => $id,
                'display_name' => $displayName,
                'image_input' => $supportsVision,
                'auto' => $classification['auto'],
                'recommended' => $classification['recommended'],
                'recommendation_tag' => $classification['recommendation_tag'],
                'tier' => $classification['tier'],
                '_sort' => [
                    'tier_rank' => $classification['tier_rank'],
                    'sub_rank' => $classification['sub_rank'],
                    'version_score' => $classification['version_score'],
                    'index' => count($textModels),
                ],
            ];
            $textModels[] = $entry;
            if ($supportsVision === true) {
                $visionModels[] = $entry;
            }
        }

        $textModels = $this->sortAndStrip($textModels);
        $visionModels = $this->sortAndStrip($visionModels);
        $imageModels = $this->sortAndStrip($imageModels);
        $embeddingModels = $this->sortAndStrip($embeddingModels);

        if ($imageModels !== []) {
            $imageModels[0]['recommended'] = true;
            $imageModels[0]['recommendation_tag'] = '推荐 · 文章配图';
        }
        if ($embeddingModels !== []) {
            $embeddingModels[0]['recommended'] = true;
            $embeddingModels[0]['recommendation_tag'] = '推荐 · 向量检索';
        }

        $recommendedSlots = [
            'text' => $textModels[0]['id'] ?? null,
            'vision' => $visionModels[0]['id'] ?? null,
            'image' => $imageModels[0]['id'] ?? null,
            'embedding' => $embeddingModels[0]['id'] ?? null,
        ];

        $slotModels = match ($slot) {
            'vision' => $visionModels,
            'image' => $imageModels,
            'embedding' => $embeddingModels,
            default => $textModels,
        };

        return [
            'models' => $slotModels,
            'recommended_model' => $recommendedSlots[$slot] ?? ($slotModels[0]['id'] ?? null),
            'recommended_slots' => $recommendedSlots,
            'counts' => [
                'text' => count($textModels),
                'vision' => count($visionModels),
                'image' => count($imageModels),
                'embedding' => count($embeddingModels),
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $models
     * @return list<array<string, mixed>>
     */
    private function sortAndStrip(array $models): array
    {
        usort($models, static function (array $a, array $b): int {
            $sa = $a['_sort'];
            $sb = $b['_sort'];

            return ($sa['tier_rank'] <=> $sb['tier_rank'])
                ?: ($sa['sub_rank'] <=> $sb['sub_rank'])
                ?: ($sb['version_score'] <=> $sa['version_score'])
                ?: ($sa['index'] <=> $sb['index']);
        });

        return array_map(static function (array $entry): array {
            unset($entry['_sort']);

            return $entry;
        }, $models);
    }

    private function isImageModel(array $row, string $bare): bool
    {
        $kind = $row['kind'] ?? null;
        if ($kind === 'image') {
            return true;
        }

        return preg_match('/^(?:qwen-image-|wan\d*(?:\.\d+)?-image|wanx|gpt-image-|dall-e-|glm-image|cogview-|imagen-|flux-|stable-diffusion|sdxl|doubao-seedream)/i', $bare) === 1;
    }

    private function imageRank(string $bare): int
    {
        return match (true) {
            str_contains($bare, 'qwen-image-3.0-pro') => 0,
            str_contains($bare, 'wan2.7-image-pro') => 1,
            str_contains($bare, 'qwen-image-') && str_contains($bare, 'pro') => 2,
            str_contains($bare, 'image-pro') => 3,
            str_contains($bare, 'gpt-image-1') => 4,
            default => 5,
        };
    }

    private function isEmbeddingModel(array $row, string $bare): bool
    {
        $kind = $row['kind'] ?? null;
        if ($kind === 'embedding') {
            return true;
        }

        return str_starts_with($bare, 'text-embedding')
            || str_starts_with($bare, 'doubao-embedding')
            || preg_match('/(?:^|[-_.])(embedding|embeddings)(?:$|[-_.])/i', $bare) === 1;
    }

    private function isChatEntry(array $row, string $bare): bool
    {
        $kind = $row['kind'] ?? null;
        if (is_string($kind) && $kind !== '' && ! in_array($kind, ['chat', 'model'], true)) {
            return false;
        }

        $output = is_array($row['modalities'] ?? null) ? ($row['modalities']['output'] ?? null) : null;
        if (! is_array($output)) {
            $output = is_array($row['output_modalities'] ?? null) ? $row['output_modalities'] : null;
        }
        if (is_array($output) && array_is_list($output) && $output !== [] && ! in_array('text', $output, true)) {
            return false;
        }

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

    private function supportsVision(array $row, string $bare): ?bool
    {
        $input = is_array($row['modalities'] ?? null) ? ($row['modalities']['input'] ?? null) : null;
        if (! is_array($input)) {
            $input = is_array($row['input_modalities'] ?? null) ? $row['input_modalities'] : null;
        }
        if (is_array($input) && array_is_list($input) && $input !== []) {
            return in_array('image', $input, true) || in_array('vision', $input, true);
        }

        if (is_bool($row['capabilities']['vision'] ?? null)) {
            return $row['capabilities']['vision'];
        }
        if (is_bool($row['supports_vision'] ?? null)) {
            return $row['supports_vision'];
        }

        // Known multimodal families whose OpenAI-compatible /models entries omit modalities metadata.
        if (preg_match('/^(?:qwen4-|qwen3\.[5-9]-|qwen[0-9.]*-vl|qwen-vl|qwen-omni|glm-4v|glm-5|gpt-4o|gpt-4\.1|gpt-5|gemini-|claude-3|claude-4|doubao-seed|doubao-vision|moonshot-v1-.*vision)/i', $bare) === 1) {
            return true;
        }

        return null;
    }

    /**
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
        if (preg_match('/(\d+)(?:\.(\d+))?/', $bare, $m) !== 1) {
            return 0;
        }
        $major = (int) $m[1];
        $minor = isset($m[2]) ? (int) $m[2] : 0;

        return $major * 100 + min($minor, 99);
    }
}
