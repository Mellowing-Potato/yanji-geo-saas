<?php

namespace App\Services\Geo\AiVisibility;

use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;

/**
 * GEO-01：国产官方 Chat Completions 联网搜索适配器共享基类（腾讯混元 / 百度千帆 / 智谱清言 / 月之暗面 Kimi）。
 *
 * 契约红线：
 *  - 严格执行分供应商 HTTPS 主机白名单与 SafeOutboundHttpClient SSRF 防护；
 *  - 发送前落盘 attempt checkpoint，发送前再次核验连接快照身份；
 *  - 发送前断连标 connection_failed；发送后超时/5xx/截断标 pendingReconciliation（绝不自动重发扣费）；
 *  - Chat Completions 无服务端 GET /responses/{id} 恢复接口，recover() 零外发请求并诚实返回未知态；
 *  - 严格分离检索参考（sources / retrieval_source）与正文内联引用（answerCitations）；
 *  - 未观测到实际联网检索时返回 searchPerformed=false + failureCategory=no_search_performed，绝不混入合格样本。
 */
abstract class AbstractChatSearchVisibilityAdapter implements VisibilityProviderAdapter
{
    public function __construct(
        protected readonly SafeOutboundHttpClient $outbound,
        protected readonly SecureHttpFactory $http,
        protected readonly AiVisibilityConfigurationResolver $config,
        protected readonly AiProviderEndpointPolicy $endpointPolicy,
        protected readonly ArkPublishTimeParser $publishTimeParser,
    ) {}

    public function endpointPolicy(): AiProviderEndpointPolicy
    {
        return $this->endpointPolicy;
    }

    /**
     * 构造发往 {base_url}/chat/completions 的官方联网请求体。
     *
     * @return array<string, mixed>
     */
    abstract protected function buildRequestPayload(string $model, string $question, ?int $maxOutputTokens): array;

    /**
     * 解析厂商联网检索元数据。
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *   sources: list<AiVisibilitySourceData>,
     *   answer_citations: list<array<string, mixed>>,
     *   search_queries: list<string>,
     *   search_call_count: int,
     *   search_performed: bool,
     *   structured_citations_supported: bool
     * }
     */
    abstract protected function extractSearchArtifacts(array $payload, string $answerText): array;

    abstract protected function providerDisplayName(): string;

    public function ask(
        VisibilityConnectionTarget $connection,
        string $question,
        string $taskId,
        string $clientRequestId,
        ?callable $checkpoint = null,
        ?callable $reverifyConnection = null,
        ?int $maxOutputTokens = null,
    ): AiVisibilityResult {
        $provider = $this->provider();
        $model = $connection->model;
        $protocolVersion = $connection->protocolVersion ?: $this->defaultProtocolVersion();

        if (! preg_match('/^[A-Za-z0-9_.:-]{1,140}$/D', $taskId)
            || ! preg_match('/^[A-Za-z0-9_.:-]{1,160}$/D', $clientRequestId)) {
            return AiVisibilityResult::failure($question, $provider, $model, '监测任务缺少持久编号，未发送请求。', 'invalid_task_identity', $protocolVersion);
        }

        if ($connection->provider !== $provider) {
            return AiVisibilityResult::failure($question, $provider, $model, '监测连接供应商与'.$this->providerDisplayName().'适配器不匹配。', 'provider_mismatch', $protocolVersion);
        }

        $endpoint = $connection->chatCompletionsEndpoint();
        try {
            $this->endpointPolicy->assertAllowed($endpoint);
            $this->outbound->withEnforcement()->resolveTarget($endpoint);
        } catch (\InvalidArgumentException|OutboundRequestBlockedException|OutboundRequestFailedException) {
            return AiVisibilityResult::failure($question, $provider, $model, $this->providerDisplayName().'监测地址未通过主机白名单或出站安全检查。', 'endpoint_blocked', $protocolVersion);
        }

        $receipt = $this->buildReceipt($connection, $endpoint, $taskId, $clientRequestId, $protocolVersion);
        if ($checkpoint) {
            $checkpoint($receipt);
        }

        $verified = $reverifyConnection ? $reverifyConnection() : $connection;
        $startedAt = microtime(true);

        $outcome = $this->postJson(
            $verified,
            $endpoint,
            $this->buildRequestPayload($model, $question, $maxOutputTokens),
            $question,
            $receipt,
            $protocolVersion,
        );
        if ($outcome instanceof AiVisibilityResult) {
            return $outcome;
        }

        return $this->normalizeChatPayload(
            question: $question,
            model: $model,
            payload: $outcome,
            durationSeconds: microtime(true) - $startedAt,
            receipt: $receipt,
            protocolVersion: $protocolVersion,
        );
    }

    public function recover(
        VisibilityConnectionTarget $connection,
        string $question,
        string $taskId,
        string $clientRequestId,
        array $receipt = [],
    ): AiVisibilityResult {
        $model = (string) ($receipt['model'] ?? $connection->model);
        $protocolVersion = (string) ($receipt['protocol_version'] ?? ($connection->protocolVersion ?: $this->defaultProtocolVersion()));

        // Chat Completions 联网接口不支持 GET /responses/{id} 服务端回放；绝不重复 POST 扣费。
        return $this->pending(
            $question,
            $model,
            $receipt,
            $protocolVersion,
            $this->providerDisplayName().'使用 Chat Completions 联网接口，结果未知时无法远端取回；请核对用量后手动重新执行。',
        );
    }

    public function probe(VisibilityConnectionTarget $connection): AiVisibilityResult
    {
        $probeId = 'visibility-probe:'.bin2hex(random_bytes(8));

        return $this->ask(
            connection: $connection,
            question: '请联网查询 GEO（生成式引擎优化）的定义，用一句话回答。',
            taskId: $probeId,
            clientRequestId: $probeId.':1',
            maxOutputTokens: 1024,
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $receipt
     * @return array<string, mixed>|AiVisibilityResult
     */
    protected function postJson(
        VisibilityConnectionTarget $verified,
        string $endpoint,
        array $body,
        string $question,
        array &$receipt,
        string $protocolVersion,
    ): array|AiVisibilityResult {
        $provider = $this->provider();
        $model = $verified->model;

        try {
            $response = $this->outbound->withEnforcement()->post(
                $this->http->withToken($verified->apiKey())->acceptJson()->asJson()
                    ->connectTimeout(10)->timeout($this->config->httpTimeoutSeconds()),
                $endpoint,
                $body,
                $this->config->maxBytes(),
            );
            $status = $response->status();
            if ($status !== 200) {
                return $status >= 500 || $status === 202
                    ? $this->pending($question, $model, $receipt, $protocolVersion)
                    : AiVisibilityResult::failure(
                        $question,
                        $provider,
                        $model,
                        $this->providerDisplayName().'拒绝了请求（HTTP '.$status.'），请检查 API Key、模型名称及联网搜索权限。',
                        'provider_rejected',
                        $protocolVersion,
                    );
            }
        } catch (OutboundRequestFailedException $e) {
            if ($e->beforeSend) {
                return AiVisibilityResult::failure($question, $provider, $model, '连接未建立，请检查'.$this->providerDisplayName().'接入地址或网络。', 'connection_failed', $protocolVersion);
            }

            return $this->pending($question, $model, $receipt, $protocolVersion);
        } catch (OutboundRequestBlockedException) {
            return $this->pending($question, $model, $receipt, $protocolVersion);
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            return $this->pending($question, $model, $receipt, $protocolVersion);
        }

        if (is_string($payload['id'] ?? null) && $payload['id'] !== '') {
            $receipt['provider_request_id'] = $payload['id'];
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $receipt
     */
    protected function normalizeChatPayload(
        string $question,
        string $model,
        array $payload,
        float $durationSeconds,
        array $receipt,
        string $protocolVersion,
        ?array $overrideUsage = null,
        ?array $extraSearchArtifacts = null,
    ): AiVisibilityResult {
        $provider = $this->provider();
        $providerRequestId = is_string($payload['id'] ?? null) && $payload['id'] !== ''
            ? $payload['id']
            : (is_string($receipt['provider_request_id'] ?? null) ? $receipt['provider_request_id'] : null);

        $choices = $payload['choices'] ?? null;
        if (! is_array($choices) || $choices === [] || ! is_array($choices[0] ?? null)) {
            $receipt['status'] = 'failed';
            $receipt['usage_available'] = false;

            return new AiVisibilityResult(
                success: false,
                question: $question,
                provider: $provider,
                model: $model,
                durationSeconds: $durationSeconds,
                errorMessage: $this->providerDisplayName().'返回缺少 choices 结构',
                gateway: $receipt,
                searchPerformed: false,
                providerRequestId: $providerRequestId,
                protocolVersion: $protocolVersion,
                failureCategory: 'malformed_output',
            );
        }

        $firstChoice = $choices[0];
        $message = is_array($firstChoice['message'] ?? null) ? $firstChoice['message'] : [];
        $answerText = $this->extractMessageText($message);
        $finishReason = is_string($firstChoice['finish_reason'] ?? null) ? $firstChoice['finish_reason'] : null;

        [$promptTokens, $completionTokens, $cachedTokens, $usageAvailable] = $overrideUsage ?? $this->extractUsage($payload);

        $artifacts = $this->extractSearchArtifacts($payload, $answerText);
        if ($extraSearchArtifacts !== null) {
            $artifacts = $this->mergeSearchArtifacts($extraSearchArtifacts, $artifacts);
        }

        $sources = $artifacts['sources'];
        $answerCitations = $artifacts['answer_citations'];
        $searchQueries = $artifacts['search_queries'];
        $searchCallCount = $artifacts['search_call_count'];
        $searchPerformed = $artifacts['search_performed'];
        $structuredCitationsSupported = $artifacts['structured_citations_supported'];

        $usageDetail = [
            'input_tokens' => $promptTokens,
            'output_tokens' => $completionTokens,
            'cached_tokens' => $cachedTokens,
            'total_tokens' => $promptTokens + $completionTokens,
            'search_call_count' => $searchCallCount,
            'usage_available' => $usageAvailable,
        ];

        $receipt['provider_request_id'] = $providerRequestId;
        $receipt['usage_available'] = $usageAvailable;
        $receipt['search_performed'] = $searchPerformed;
        $receipt['search_call_count'] = $searchCallCount;

        if (! $searchPerformed) {
            $receipt['status'] = 'failed';

            return new AiVisibilityResult(
                success: false,
                question: $question,
                provider: $provider,
                model: $model,
                answerText: $answerText !== '' ? $answerText : null,
                sources: $sources,
                searchQueries: $searchQueries,
                promptTokens: $promptTokens,
                completionTokens: $completionTokens,
                cachedTokens: $cachedTokens,
                searchCallCount: 0,
                durationSeconds: $durationSeconds,
                errorMessage: $this->providerDisplayName().'本次回答未触发联网检索，不计入有效联网监测样本。',
                finishReason: $finishReason,
                gateway: $receipt,
                searchPerformed: false,
                answerCitations: $answerCitations,
                usage: $usageDetail,
                providerRequestId: $providerRequestId,
                protocolVersion: $protocolVersion,
                failureCategory: 'no_search_performed',
                structuredCitationsSupported: $structuredCitationsSupported,
            );
        }

        if ($answerText === '') {
            $receipt['status'] = 'failed';

            return new AiVisibilityResult(
                success: false,
                question: $question,
                provider: $provider,
                model: $model,
                sources: $sources,
                searchQueries: $searchQueries,
                promptTokens: $promptTokens,
                completionTokens: $completionTokens,
                cachedTokens: $cachedTokens,
                searchCallCount: $searchCallCount,
                durationSeconds: $durationSeconds,
                errorMessage: $this->providerDisplayName().'联网检索已执行，但未返回正文回答。',
                finishReason: $finishReason,
                gateway: $receipt,
                searchPerformed: true,
                answerCitations: $answerCitations,
                usage: $usageDetail,
                providerRequestId: $providerRequestId,
                protocolVersion: $protocolVersion,
                failureCategory: 'empty_answer',
                structuredCitationsSupported: $structuredCitationsSupported,
            );
        }

        $receipt['status'] = 'completed';

        return new AiVisibilityResult(
            success: true,
            question: $question,
            provider: $provider,
            model: $model,
            answerText: $answerText,
            sources: $sources,
            searchQueries: $searchQueries,
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            cachedTokens: $cachedTokens,
            searchCallCount: $searchCallCount,
            durationSeconds: $durationSeconds,
            finishReason: $finishReason,
            gateway: $receipt,
            searchPerformed: true,
            answerCitations: $answerCitations,
            usage: $usageDetail,
            providerRequestId: $providerRequestId,
            protocolVersion: $protocolVersion,
            structuredCitationsSupported: $structuredCitationsSupported,
        );
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function extractMessageText(array $message): string
    {
        $content = $message['content'] ?? null;
        if (is_string($content)) {
            return trim($content);
        }
        if (is_array($content)) {
            $parts = [];
            foreach ($content as $part) {
                if (is_string($part) && trim($part) !== '') {
                    $parts[] = trim($part);
                } elseif (is_array($part) && is_string($part['text'] ?? null) && trim($part['text']) !== '') {
                    $parts[] = trim($part['text']);
                }
            }

            return trim(implode("\n", $parts));
        }

        return '';
    }

    /**
     * @param  list<array<string, mixed>>  $rawItems
     * @return list<AiVisibilitySourceData>
     */
    protected function normalizeSourceRows(array $rawItems, string $sourceType = 'retrieval_source'): array
    {
        $sources = [];
        $seen = [];

        foreach ($rawItems as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }
            $url = trim((string) ($item['url'] ?? $item['link'] ?? $item['href'] ?? ''));
            if ($url === '' || ! preg_match('#^https?://#i', $url)) {
                continue;
            }

            $key = $this->sourceUrlKey($url);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $rank = count($sources) + 1;
            $rawIndex = $item['index'] ?? $item['id'] ?? $item['refer'] ?? null;
            $citationKey = is_string($rawIndex) && trim($rawIndex) !== ''
                ? (str_starts_with(trim($rawIndex), '[') ? trim($rawIndex) : '['.trim($rawIndex).']')
                : (is_int($rawIndex) && $rawIndex > 0 ? '['.$rawIndex.']' : '['.$rank.']');

            $title = $this->cleanNullable($item['title'] ?? $item['name'] ?? null, 500);
            $summary = $this->cleanNullable($item['summary'] ?? $item['content'] ?? $item['snippet'] ?? $item['abstract'] ?? null, 2000);
            $snippet = $summary !== null ? mb_substr($summary, 0, 200) : null;
            $siteName = $this->cleanNullable($item['site_name'] ?? $item['media'] ?? $item['source'] ?? $item['website'] ?? null, 200);
            $rawPublishTime = $this->cleanNullable($item['publish_time'] ?? $item['pub_time'] ?? $item['publish_date'] ?? $item['date'] ?? null, 100);
            $publishedAt = $rawPublishTime !== null ? $this->publishTimeParser->parse($rawPublishTime) : null;

            $metadata = [];
            if ($rawPublishTime !== null) {
                $metadata['publish_time'] = $rawPublishTime;
            }
            if (is_int($rawIndex) || (is_string($rawIndex) && trim($rawIndex) !== '')) {
                $metadata['raw_index'] = $rawIndex;
            }
            if (is_string($item['icon'] ?? null) && trim($item['icon']) !== '') {
                $metadata['icon'] = trim($item['icon']);
            }

            $sources[] = new AiVisibilitySourceData(
                sourceType: $sourceType,
                citationKey: $citationKey,
                title: $title,
                url: $url,
                domain: $this->domainOf($url),
                siteName: $siteName,
                snippet: $snippet,
                summary: $summary,
                contentExcerpt: $summary,
                publishedAt: $publishedAt,
                rank: $rank,
                metadata: $metadata,
            );
        }

        return $sources;
    }

    /**
     * 仅把正文中真实出现角标（[1]、^[1]^、[ref_1] 等）且命中检索结果的条目提取为正文引文，
     * 绝不把未在正文引用的检索参考冒充正文引用。
     *
     * @param  list<AiVisibilitySourceData>  $sources
     * @return list<array<string, mixed>>
     */
    protected function extractInlineMarkerCitations(string $answerText, array $sources): array
    {
        if ($answerText === '' || $sources === []) {
            return [];
        }

        $byToken = [];
        foreach ($sources as $idx => $source) {
            $pos = (string) ($idx + 1);
            $byToken[$pos] = $source;
            $rawIdx = $source->metadata['raw_index'] ?? null;
            if (is_int($rawIdx) || (is_string($rawIdx) && trim($rawIdx) !== '')) {
                $token = trim((string) $rawIdx);
                $byToken[$token] = $source;
                if (preg_match('/^ref_(\d+)$/i', $token, $m) === 1) {
                    $byToken[$m[1]] = $source;
                    $byToken['ref_'.$m[1]] = $source;
                }
            }
        }

        if (! preg_match_all('/\^?\[((?:ref_)?\d+)\]\^?/i', $answerText, $matches)) {
            return [];
        }

        $citations = [];
        $seenUrls = [];
        foreach ($matches[1] as $rawToken) {
            $token = strtolower(trim($rawToken));
            $source = $byToken[$token] ?? null;
            if (! $source instanceof AiVisibilitySourceData) {
                continue;
            }
            $urlKey = $this->sourceUrlKey($source->url);
            if (isset($seenUrls[$urlKey])) {
                continue;
            }
            $seenUrls[$urlKey] = true;
            $citations[] = [
                'type' => 'url_citation',
                'url' => $source->url,
                'title' => $source->title,
                'domain' => $source->domain,
                'site_name' => $source->siteName,
                'citation_key' => '['.$rawToken.']',
            ];
        }

        return $citations;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: int, 1: int, 2: int, 3: bool}
     */
    protected function extractUsage(array $payload): array
    {
        $usage = is_array($payload['usage'] ?? null) ? $payload['usage'] : [];
        $rawInput = $usage['prompt_tokens'] ?? $usage['input_tokens'] ?? null;
        $rawOutput = $usage['completion_tokens'] ?? $usage['output_tokens'] ?? null;
        $usageAvailable = is_int($rawInput) && $rawInput >= 0 && is_int($rawOutput) && $rawOutput >= 0;

        $promptTokens = $this->int($usage, ['prompt_tokens', 'input_tokens']);
        $completionTokens = $this->int($usage, ['completion_tokens', 'output_tokens']);
        $cachedTokens = max(
            $this->int($usage, ['cached_tokens']),
            $this->int($usage, ['prompt_tokens_details.cached_tokens']),
            $this->int($usage, ['input_tokens_details.cached_tokens']),
        );

        return [$promptTokens, $completionTokens, $cachedTokens, $usageAvailable];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    protected function mergeSearchArtifacts(array $a, array $b): array
    {
        $sources = [];
        $seenUrls = [];
        foreach (array_merge($a['sources'] ?? [], $b['sources'] ?? []) as $src) {
            if (! $src instanceof AiVisibilitySourceData) {
                continue;
            }
            $key = $this->sourceUrlKey($src->url);
            if (isset($seenUrls[$key])) {
                continue;
            }
            $seenUrls[$key] = true;
            $sources[] = $src;
        }

        $citations = [];
        $seenCite = [];
        foreach (array_merge($a['answer_citations'] ?? [], $b['answer_citations'] ?? []) as $cite) {
            if (! is_array($cite) || ! is_string($cite['url'] ?? null)) {
                continue;
            }
            $key = $this->sourceUrlKey($cite['url']);
            if (isset($seenCite[$key])) {
                continue;
            }
            $seenCite[$key] = true;
            $citations[] = $cite;
        }

        $queries = array_values(array_unique(array_filter(array_merge($a['search_queries'] ?? [], $b['search_queries'] ?? []))));
        $calls = (int) ($a['search_call_count'] ?? 0) + (int) ($b['search_call_count'] ?? 0);
        $performed = (bool) ($a['search_performed'] ?? false) || (bool) ($b['search_performed'] ?? false) || $calls > 0 || $sources !== [];

        return [
            'sources' => $sources,
            'answer_citations' => $citations,
            'search_queries' => $queries,
            'search_call_count' => $calls > 0 ? $calls : ($performed ? 1 : 0),
            'search_performed' => $performed,
            'structured_citations_supported' => (bool) ($a['structured_citations_supported'] ?? false) || (bool) ($b['structured_citations_supported'] ?? false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildReceipt(
        VisibilityConnectionTarget $connection,
        string $endpoint,
        string $taskId,
        string $clientRequestId,
        string $protocolVersion,
    ): array {
        return [
            'request_id' => 'visibility:'.hash('sha256', $clientRequestId),
            'endpoint' => $endpoint,
            'credential_fingerprint' => $connection->credentialFingerprint,
            'provider' => $this->provider(),
            'model' => $connection->model,
            'protocol_version' => $protocolVersion,
            'attribution' => [
                'task_id' => $taskId,
                'client_request_id' => $clientRequestId,
                'feature_id' => 'ai-visibility',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $receipt
     */
    protected function pending(
        string $question,
        string $model,
        array $receipt,
        string $protocolVersion,
        string $errorMessage = '结果未知，可手动重新执行',
    ): AiVisibilityResult {
        return new AiVisibilityResult(
            success: false,
            question: $question,
            provider: $this->provider(),
            model: $model,
            errorMessage: $errorMessage,
            gateway: $receipt + ['status' => 'unknown', 'usage_available' => false],
            pendingReconciliation: true,
            providerRequestId: is_string($receipt['provider_request_id'] ?? null) ? $receipt['provider_request_id'] : null,
            protocolVersion: $protocolVersion,
            failureCategory: 'unknown_outcome',
        );
    }

    protected function sourceUrlKey(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host'])) {
            return $url;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = (string) ($parts['path'] ?? '');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return $scheme.'://'.$host.$port.$path.$query;
    }

    protected function domainOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        return mb_substr(strtolower($host), 0, 255);
    }

    protected function cleanNullable(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? mb_substr($trimmed, 0, $maxLength) : null;
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  list<string>  $keys
     */
    protected function int(array $source, array $keys): int
    {
        foreach ($keys as $key) {
            $value = $source;
            foreach (explode('.', $key) as $segment) {
                if (! is_array($value) || ! array_key_exists($segment, $value)) {
                    $value = null;

                    break;
                }
                $value = $value[$segment];
            }
            if (is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
                return (int) $value;
            }
        }

        return 0;
    }
}
