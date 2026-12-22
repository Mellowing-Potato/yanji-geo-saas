<?php

namespace App\Services\AI;

use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;
use App\Support\ExecutionTimeLimit;
use Illuminate\Http\Client\Response;

/** One bounded outbound request per call. No retries, redirects or private protocol. */
final class ModelEndpointClient
{
    public function __construct(private readonly SafeOutboundHttpClient $outbound, private readonly SecureHttpFactory $http) {}

    private const OPTIONAL_DIRECT_PARAMS = [
        'temperature', 'top_p', 'presence_penalty', 'frequency_penalty',
        'max_tokens', 'max_completion_tokens', 'max_output_tokens', 'enable_thinking',
    ];

    public function post(array $configuration, string $path, array $payload, int $timeout = 120): array
    {
        $isImage = str_starts_with($path, '/images/generations');
        $isEmbedding = str_starts_with($path, '/embeddings');
        $maxBytes = $isImage
            ? min(25 * 1024 * 1024, (int) config('geo.outbound_max_bytes', 50 * 1024 * 1024))
            : (int) config('geo.outbound_ai_max_bytes', 16 * 1024 * 1024);

        return $this->request(
            function () use ($configuration, $path, $payload, $timeout, $maxBytes, $isImage, $isEmbedding): Response {
                $send = fn (array $body): Response => $this->outbound->withEnforcement()->post(
                    $this->http->withToken($configuration['api_key'])->acceptJson()->asJson()
                        ->connectTimeout(10)->timeout($timeout),
                    $configuration['base_url'].$path, $body, $maxBytes,
                );
                $response = $send($payload);
                if (! $isImage && ! $isEmbedding && $response->status() === 400) {
                    $rejected = $this->detectRejectedOptionalParams($response, $payload);
                    if ($rejected !== []) {
                        foreach ($rejected as $param) {
                            unset($payload[$param]);
                        }

                        return $send($payload);
                    }
                }

                return $response;
            },
            embedding: $isEmbedding,
            image: $isImage,
            timeout: $timeout,
        );
    }

    /**
     * 当第三方直连模型以 HTTP 400 明确拒绝可选参数（如 reasoning 模型不支持 temperature，或 max_tokens 超出模型范围）时，
     * 返回应剥离的参数名以便无计费损耗地重试一次。
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function detectRejectedOptionalParams(Response $response, array $payload): array
    {
        $message = $response->json('error.message');
        if (! is_string($message) || $message === '') {
            return [];
        }
        $isParamReject = preg_match('/does not support parameter|unsupported parameter|not supported|exceed|out of range|must be|range|invalid/i', $message) === 1;
        if (! $isParamReject) {
            return [];
        }
        $matched = [];
        foreach (self::OPTIONAL_DIRECT_PARAMS as $param) {
            if (array_key_exists($param, $payload) && preg_match('/\b'.preg_quote($param, '/').'\b/i', $message) === 1) {
                $matched[] = $param;
            }
        }

        return $matched;
    }

    public function chat(ResolvedModelConnection $connection, array $payload, int $timeout = 120): array
    {
        if ($connection->profile === null) {
            return $this->post($connection->legacyConfiguration(), '/chat/completions', $payload, $timeout);
        }

        return $this->request(
            fn () => app(MagpieGateway::class)->post($connection->profile, $payload + ['stream' => false], $timeout),
            magpie: true,
            timeout: $timeout,
        );
    }

    public function embed(ResolvedModelConnection $connection, array $texts, int $timeout = 120): array
    {
        if ($connection->profile === null) {
            $data = $connection->legacyConfiguration();
            [$path, $payload] = $this->embeddingRequest($data, $texts);

            return $this->post($data, $path, $payload, $timeout);
        }

        $payload = [
            'model' => $connection->model,
            'input' => array_values($texts),
            'dimensions' => EmbeddingModelPolicy::DIMENSIONS,
            'encoding_format' => 'float',
        ];

        return $this->request(
            fn () => app(MagpieGateway::class)->postEmbedding($connection->profile, $payload, $timeout),
            embedding: true,
            magpie: true,
            timeout: $timeout,
        );
    }

    public function generateImage(
        ResolvedModelConnection $connection,
        array $payload,
        int $timeout = 120,
        ?string $preferredOwner = null,
    ): array {
        $resolvedModel = $connection->model;
        if ($connection->profile === null) {
            $config = $connection->legacyConfiguration();
            $maxBytes = min(25 * 1024 * 1024, (int) config('geo.outbound_max_bytes', 50 * 1024 * 1024));
            $result = $this->request(
                fn () => $this->outbound->withEnforcement()->post(
                    $this->http->withToken($config['api_key'])->acceptJson()->asJson()
                        ->connectTimeout(10)->timeout($timeout),
                    $config['base_url'].'/images/generations',
                    $payload,
                    $maxBytes,
                ),
                image: true,
                timeout: $timeout,
            );
            $result['resolved_model'] = $resolvedModel;

            return $result;
        }

        $result = $this->request(
            function () use ($connection, $payload, $timeout, $preferredOwner, &$resolvedModel): Response {
                $call = app(MagpieGateway::class)->postImage($connection->profile, $payload, $timeout, $preferredOwner);
                $resolvedModel = $call['model'];

                return $call['response'];
            },
            magpie: true,
            image: true,
            timeout: $timeout,
        );
        $result['resolved_model'] = $resolvedModel;

        return $result;
    }

    /** Inline URL images behind GEO's own outbound checks before passing them to a local gateway. */
    public function inlineImage(string $url): string
    {
        if (preg_match('~^data:image/(?:png|jpeg|webp|gif);base64,~', $url) === 1) {
            return $url;
        }

        try {
            $response = $this->outbound->withEnforcement()->get(
                $this->http->connectTimeout(5)->timeout(15), $url, 4 * 1024 * 1024,
            );
            $image = $response->body();
            $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($image);
            if ($response->ok() && in_array($type, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
                return 'data:'.$type.';base64,'.base64_encode($image);
            }
        } catch (OutboundRequestFailedException|OutboundRequestBlockedException) {
            // Do not give the model gateway an unchecked image URL to resolve.
        }

        throw new ModelConnectionUnavailable('图片无法安全读取，请改用 PNG、JPEG、WebP 或 GIF 文件。');
    }

    /** @param callable(): Response $send */
    private function request(callable $send, bool $embedding = false, bool $magpie = false, bool $image = false, int $timeout = 120): array
    {
        $start = microtime(true);
        $requiredPhpSeconds = min(max($timeout, 30) + 30, 420);
        try {
            $response = ExecutionTimeLimit::ensureAtLeast($requiredPhpSeconds, $send);
            $body = $response->json();
            $malformed = ! is_array($body)
                || ($magpie && ! $embedding && ! $image && ! isset($body['error'])
                    && ! is_string($body['choices'][0]['message']['content'] ?? null))
                || ($image && ! isset($body['error'])
                    && (! is_array($body['data'] ?? null) || ! is_array($body['data'][0] ?? null)
                        || (! is_string($body['data'][0]['b64_json'] ?? null) && ! is_string($body['data'][0]['url'] ?? null))));
            $success = $response->status() === 200 && ! $malformed && ! isset($body['error']);
            $unknown = $response->serverError() || $response->status() === 202 || ($response->status() === 200 && $malformed);
            $rejected = $this->describeRejectedResponse($response->status(), $body, $magpie);
            $result = ['success' => $success, 'status' => $success ? 'completed' : ($unknown ? 'unknown' : 'failed'),
                'body' => is_array($body) ? $body : [], 'http_status' => $response->status(),
                'error' => $success ? null : ($unknown ? '结果未知，可手动重新执行' : $rejected)];
        } catch (MagpieException $e) {
            $result = ['success' => false, 'status' => 'failed', 'body' => [], 'before_send' => true, 'error' => $e->getMessage()];
        } catch (OutboundRequestFailedException $e) {
            $result = ['success' => false, 'status' => $e->beforeSend ? 'failed' : 'unknown', 'body' => [],
                'before_send' => $e->beforeSend,
                'error' => $e->beforeSend ? '连接未建立，请检查模型地址或网络后再试。' : '结果未知，可手动重新执行'];
        } catch (OutboundRequestBlockedException $e) {
            $unknown = in_array($e->reasonCode, ['response_too_large', 'encoded_response_forbidden'], true)
                || ($magpie && $e->reasonCode === 'redirect_limit_exceeded');
            $message = $magpie ? match ($e->reasonCode) {
                'magpie_target_unauthorized', 'magpie_address_not_authorized' => (new MagpieException('target_unauthorized'))->getMessage(),
                'magpie_connection_changed', 'magpie_address_changed' => (new MagpieException('connection_changed'))->getMessage(),
                'magpie_connection_disabled' => (new MagpieException('connection_disabled'))->getMessage(),
                default => null,
            } : null;
            $result = ['success' => false, 'status' => $unknown ? 'unknown' : 'failed', 'body' => [],
                'before_send' => ! $unknown,
                'error' => $unknown
                    ? '响应无法安全读取，结果未知，可手动重新执行'
                    : ($message ?? ($e->proxyFakeIp ? $e->proxyFakeIpHint() : '模型地址未通过出站安全检查。'))];
        }
        $result['duration_seconds'] = microtime(true) - $start;
        $usage = $result['body']['usage'] ?? null;
        $result['usage'] = $this->usage($usage, $embedding);
        $id = $result['body']['id'] ?? null;
        $result['request_id'] = is_string($id) && preg_match('/^[A-Za-z0-9._:-]{1,160}$/D', $id) ? $id : null;

        return $result;
    }

    public function usage(mixed $usage, bool $embedding = false): ?array
    {
        if (! is_array($usage)) {
            return null;
        }
        $input = $usage['prompt_tokens'] ?? $usage['input_tokens'] ?? null;
        $output = $usage['completion_tokens'] ?? $usage['output_tokens'] ?? ($embedding ? 0 : null);
        $total = $usage['total_tokens'] ?? null;
        if ($embedding && ! is_int($input) && is_int($total) && ! isset($usage['completion_tokens']) && ! isset($usage['output_tokens'])) {
            $input = $total; // Embedding APIs report input usage as total_tokens.
        }
        if (! is_int($input) || ! is_int($output) || $input < 0 || $output < 0) {
            return null;
        }

        return ['prompt_tokens' => $input, 'completion_tokens' => $output, 'total_tokens' => is_int($total) && $total >= 0 ? $total : $input + $output];
    }

    public function embeddingRequest(array $configuration, array $texts): array
    {
        $payload = ['model' => $configuration['model'], 'dimensions' => EmbeddingModelPolicy::DIMENSIONS, 'encoding_format' => 'float'];
        if (config("ai-providers.{$configuration['provider']}.embedding_protocol") === 'ark_multimodal') {
            if (count($texts) !== 1) {
                throw new \InvalidArgumentException('Ark multimodal embeddings require one material per request.');
            }

            return ['/embeddings/multimodal', $payload + ['input' => [['type' => 'text', 'text' => $texts[0]]]]];
        }

        return ['/embeddings', $payload + ['input' => array_values($texts)]];
    }

    public function vectors(array $configuration, array $body, int $count): ?array
    {
        if (config("ai-providers.{$configuration['provider']}.embedding_protocol") === 'ark_multimodal') {
            return $count === 1 && EmbeddingModelPolicy::validVector($body['data']['embedding'] ?? null) ? [$body['data']['embedding']] : null;
        }
        $rows = $body['data'] ?? null;
        if (! is_array($rows) || count($rows) !== $count) {
            return null;
        }
        $vectors = [];
        foreach ($rows as $row) {
            $index = $row['index'] ?? null;
            if (! is_int($index) || $index < 0 || $index >= $count || isset($vectors[$index]) || ! EmbeddingModelPolicy::validVector($row['embedding'] ?? null)) {
                return null;
            }
            $vectors[$index] = $row['embedding'];
        }
        ksort($vectors);

        return array_values($vectors);
    }

    /**
     * 将上游 4xx 拒绝响应翻译为面向用户的脱敏排查提示：
     * 绝不回显原始响应文本（防回显凭据），仅提取安全字符集错误码并分类说明。
     */
    public function describeRejectedResponse(int $status, mixed $body, bool $magpie): string
    {
        if ($magpie && in_array($status, [401, 403], true)) {
            return 'Magpie 拒绝了模型鉴权，请检查 Gateway Key 或模型访问权限。';
        }

        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : [];
        $rawCode = is_string($error['code'] ?? null)
            ? trim($error['code'])
            : (is_string($error['type'] ?? null) ? trim($error['type']) : '');
        $safeCode = preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $rawCode) === 1 ? $rawCode : '';
        $codeLower = strtolower($safeCode);
        $msgLower = is_string($error['message'] ?? null) ? strtolower($error['message']) : '';
        $codeSuffix = $safeCode !== '' ? "，错误码：{$safeCode}" : '';

        if ($status === 401 || str_contains($codeLower, 'auth') || str_contains($codeLower, 'invalid_api_key') || str_contains($codeLower, 'invalidapikey')) {
            return "模型服务拒绝了请求（HTTP {$status}{$codeSuffix}）：API Key 无效、已过期、格式有误，或与当前 Base URL 体系不匹配（如百炼 Token Plan 专属密钥须使用专属地址，可点「读取可用模型」自动适配）。";
        }
        if (str_contains($codeLower, 'overdue') || str_contains($codeLower, 'arrearage') || str_contains($codeLower, 'quota') || str_contains($codeLower, 'balance')
            || str_contains($msgLower, 'insufficient') || str_contains($msgLower, 'overdue') || str_contains($msgLower, 'arrearage')) {
            return "模型服务拒绝了请求（HTTP {$status}{$codeSuffix}）：供应商账户余额不足、欠费或额度已用尽，请前往控制台检查账户状态。";
        }
        if (str_contains($msgLower, 'web_search') || str_contains($msgLower, 'search_tool') || str_contains($msgLower, 'plugin')) {
            return "模型服务拒绝了请求（HTTP {$status}{$codeSuffix}）：当前模型或账号不支持联网搜索（web_search）工具，请在厂商控制台开通联网插件或更换支持联网搜索的模型 ID。";
        }
        if ($status === 404
            || str_contains($codeLower, 'modelnotopen')
            || str_contains($codeLower, 'invalidendpointormodel')
            || str_contains($codeLower, 'model_not_found')
            || str_contains($msgLower, 'not open')
            || str_contains($msgLower, 'not activated')
            || str_contains($msgLower, 'does not exist')
            || str_contains($msgLower, 'model not found')) {
            return "模型服务拒绝了请求（HTTP {$status}{$codeSuffix}）：所填模型 ID 未在控制台开通或不存在，请在厂商控制台「开通管理」中开通该模型，或改为已开通的模型 ID。";
        }
        if ($status === 429 || str_contains($codeLower, 'rate_limit') || str_contains($codeLower, 'ratelimit') || str_contains($codeLower, 'throttl')) {
            return "模型服务拒绝了请求（HTTP {$status}{$codeSuffix}）：触发供应商频率或并发上限，请稍后再试。";
        }
        if ($status === 403 || str_contains($codeLower, 'accessdenied') || str_contains($codeLower, 'forbidden') || str_contains($codeLower, 'permission')) {
            return "模型服务拒绝了请求（HTTP {$status}{$codeSuffix}）：当前账号无权调用该模型或功能，请在控制台确认模型与对应插件已开通。";
        }
        if ($status === 400 || str_contains($codeLower, 'invalidparameter') || str_contains($codeLower, 'invalid_request')) {
            return "模型服务拒绝了请求（HTTP {$status}{$codeSuffix}）：所选模型不支持本次接口参数或能力（如联网搜索/1024 维向量），请核对模型 ID 与支持的能力。";
        }

        return "模型服务拒绝了请求（HTTP {$status}{$codeSuffix}），请检查模型配置和服务状态。";
    }
}
