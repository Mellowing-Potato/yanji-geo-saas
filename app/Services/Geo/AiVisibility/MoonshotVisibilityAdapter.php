<?php

namespace App\Services\Geo\AiVisibility;

use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\OutboundRequestFailedException;

/**
 * Adapter 7 · 月之暗面（Kimi / moonshot）官方内置 $web_search 工具多轮闭环适配器。
 *
 * 协议契约：
 *  - POST {base_url}/chat/completions，声明 tools=[{"type":"builtin_function","function":{"name":"$web_search"}}]；
 *  - 当模型返回 finish_reason="tool_calls" 并调用 $web_search 时，按 Moonshot 官方协议原样回传 assistant tool_calls
 *    与 role="tool"（content 为参数原文）完成服务端联网执行（最多 3 轮，每轮发送前复核连接快照身份）；
 *  - 若第 2+ 轮网络失败或超时，立即落 pendingReconciliation（绝不重发）；
 *  - 若首轮直接结束且未触发 $web_search 且无检索来源，诚实返回 searchPerformed=false（no_search_performed）。
 */
final class MoonshotVisibilityAdapter extends AbstractChatSearchVisibilityAdapter
{
    private const MAX_TOOL_ROUNDS = 3;

    public function provider(): string
    {
        return 'moonshot';
    }

    public function defaultProtocolVersion(): string
    {
        return 'moonshot_builtin_search_v1';
    }

    protected function providerDisplayName(): string
    {
        return '月之暗面（Kimi）';
    }

    protected function buildRequestPayload(string $model, string $question, ?int $maxOutputTokens): array
    {
        return $this->buildRoundPayload($model, [
            ['role' => 'system', 'content' => '请务必先调用联网搜索工具查询最新公开资料，再基于搜索结果客观回答问题。'],
            ['role' => 'user', 'content' => $question],
        ], $maxOutputTokens);
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @return array<string, mixed>
     */
    private function buildRoundPayload(string $model, array $messages, ?int $maxOutputTokens): array
    {
        return [
            'model' => $model,
            'messages' => $messages,
            'tools' => [
                [
                    'type' => 'builtin_function',
                    'function' => ['name' => '$web_search'],
                ],
            ],
            'stream' => false,
            'max_tokens' => $maxOutputTokens ?? 4096,
        ];
    }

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
            return AiVisibilityResult::failure($question, $provider, $model, '监测连接供应商与月之暗面（Kimi）适配器不匹配。', 'provider_mismatch', $protocolVersion);
        }

        $endpoint = $connection->chatCompletionsEndpoint();
        try {
            $this->endpointPolicy->assertAllowed($endpoint);
            $this->outbound->withEnforcement()->resolveTarget($endpoint);
        } catch (\InvalidArgumentException|OutboundRequestBlockedException|OutboundRequestFailedException) {
            return AiVisibilityResult::failure($question, $provider, $model, '月之暗面（Kimi）监测地址未通过主机白名单或出站安全检查。', 'endpoint_blocked', $protocolVersion);
        }

        $receipt = $this->buildReceipt($connection, $endpoint, $taskId, $clientRequestId, $protocolVersion);
        if ($checkpoint) {
            $checkpoint($receipt);
        }

        $messages = [
            ['role' => 'system', 'content' => '请务必先调用联网搜索工具查询最新公开资料，再基于搜索结果客观回答问题。'],
            ['role' => 'user', 'content' => $question],
        ];

        $startedAt = microtime(true);
        $totalPrompt = 0;
        $totalCompletion = 0;
        $totalCached = 0;
        $anyUsageAvailable = false;

        $accumulatedArtifacts = [
            'sources' => [],
            'answer_citations' => [],
            'search_queries' => [],
            'search_call_count' => 0,
            'search_performed' => false,
            'structured_citations_supported' => false,
        ];

        $lastPayload = null;
        for ($round = 1; $round <= self::MAX_TOOL_ROUNDS; $round++) {
            $verified = $reverifyConnection ? $reverifyConnection() : $connection;
            $outcome = $this->postJson(
                $verified,
                $endpoint,
                $this->buildRoundPayload($model, $messages, $maxOutputTokens),
                $question,
                $receipt,
                $protocolVersion,
            );

            if ($outcome instanceof AiVisibilityResult) {
                // 第 2+ 轮失败一律升级为未知态，避免掩盖首轮已产生的模型消耗。
                if ($round > 1 && ! $outcome->pendingReconciliation) {
                    return $this->pending($question, $model, $receipt, $protocolVersion, 'Kimi 联网搜索后续轮次异常，结果未知，请核对用量后手动重新执行。');
                }

                return $outcome;
            }

            $lastPayload = $outcome;
            [$pTok, $cTok, $cachedTok, $avail] = $this->extractUsage($outcome);
            $totalPrompt += $pTok;
            $totalCompletion += $cTok;
            $totalCached += $cachedTok;
            $anyUsageAvailable = $anyUsageAvailable || $avail;

            $firstChoice = is_array($outcome['choices'][0] ?? null) ? $outcome['choices'][0] : [];
            $assistantMsg = is_array($firstChoice['message'] ?? null) ? $firstChoice['message'] : [];
            $finishReason = is_string($firstChoice['finish_reason'] ?? null) ? $firstChoice['finish_reason'] : '';
            $toolCalls = is_array($assistantMsg['tool_calls'] ?? null) ? $assistantMsg['tool_calls'] : [];

            $webSearchCalls = array_values(array_filter(
                $toolCalls,
                static fn (mixed $call): bool => is_array($call)
                    && ((string) ($call['function']['name'] ?? '') === '$web_search'),
            ));

            if ($finishReason === 'tool_calls' && $webSearchCalls !== []) {
                $roundArtifacts = $this->extractToolCallArtifacts($outcome, $webSearchCalls);
                $accumulatedArtifacts = $this->mergeSearchArtifacts($accumulatedArtifacts, $roundArtifacts);

                if ($round >= self::MAX_TOOL_ROUNDS) {
                    return $this->pending($question, $model, $receipt, $protocolVersion, 'Kimi 联网工具调用超过轮次上限，未拿到最终正文。');
                }

                // 严格按 Moonshot 协议原样回传 assistant 消息与对应的 tool 回执。
                $messages[] = $assistantMsg;
                foreach ($webSearchCalls as $call) {
                    $callId = is_string($call['id'] ?? null) ? $call['id'] : ('call_'.$round);
                    $rawArgs = $call['function']['arguments'] ?? $call['function']['args'] ?? '{}';
                    $contentStr = is_string($rawArgs) ? $rawArgs : (json_encode($rawArgs, JSON_UNESCAPED_UNICODE) ?: '{}');
                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $callId,
                        'name' => '$web_search',
                        'content' => $contentStr,
                    ];
                }

                continue;
            }

            return $this->normalizeChatPayload(
                question: $question,
                model: $model,
                payload: $outcome,
                durationSeconds: microtime(true) - $startedAt,
                receipt: $receipt,
                protocolVersion: $protocolVersion,
                overrideUsage: [$totalPrompt, $totalCompletion, $totalCached, $anyUsageAvailable],
                extraSearchArtifacts: $accumulatedArtifacts,
            );
        }

        return $this->normalizeChatPayload(
            question: $question,
            model: $model,
            payload: is_array($lastPayload) ? $lastPayload : [],
            durationSeconds: microtime(true) - $startedAt,
            receipt: $receipt,
            protocolVersion: $protocolVersion,
            overrideUsage: [$totalPrompt, $totalCompletion, $totalCached, $anyUsageAvailable],
            extraSearchArtifacts: $accumulatedArtifacts,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<array<string, mixed>>  $webSearchCalls
     * @return array<string, mixed>
     */
    private function extractToolCallArtifacts(array $payload, array $webSearchCalls): array
    {
        $queries = [];
        $rawResults = [];

        foreach ($webSearchCalls as $call) {
            $rawArgs = $call['function']['arguments'] ?? $call['function']['args'] ?? null;
            $decoded = is_array($rawArgs)
                ? $rawArgs
                : (is_string($rawArgs) ? json_decode($rawArgs, true) : null);

            if (is_array($decoded)) {
                foreach (['query', 'q', 'search_query'] as $qKey) {
                    if (is_string($decoded[$qKey] ?? null) && trim($decoded[$qKey]) !== '') {
                        $queries[] = trim($decoded[$qKey]);
                    }
                }
                if (is_array($decoded['search_result']['results'] ?? null)) {
                    $rawResults = array_merge($rawResults, $decoded['search_result']['results']);
                }
                if (is_array($decoded['results'] ?? null)) {
                    $rawResults = array_merge($rawResults, $decoded['results']);
                }
            }
        }

        if (is_array($payload['search_results'] ?? null)) {
            $rawResults = array_merge($rawResults, $payload['search_results']);
        }

        return [
            'sources' => $this->normalizeSourceRows($rawResults),
            'answer_citations' => [],
            'search_queries' => array_values(array_unique($queries)),
            'search_call_count' => count($webSearchCalls),
            'search_performed' => true,
            'structured_citations_supported' => false,
        ];
    }

    protected function extractSearchArtifacts(array $payload, string $answerText): array
    {
        $rawResults = [];
        foreach ([
            $payload['search_results'] ?? null,
            $payload['web_search'] ?? null,
            $payload['choices'][0]['search_results'] ?? null,
            $payload['choices'][0]['message']['search_results'] ?? null,
            $payload['choices'][0]['message']['annotations'] ?? null,
        ] as $candidate) {
            if (is_array($candidate) && $candidate !== []) {
                $rawResults = $candidate;

                break;
            }
        }

        $sources = $this->normalizeSourceRows($rawResults);
        $answerCitations = $this->extractInlineMarkerCitations($answerText, $sources);

        $usageSearchCount = $this->int($payload, ['usage.search_count', 'usage.web_search_count']);
        $searchPerformed = $sources !== [] || $usageSearchCount > 0;

        return [
            'sources' => $sources,
            'answer_citations' => $answerCitations,
            'search_queries' => [],
            'search_call_count' => $usageSearchCount > 0 ? $usageSearchCount : ($searchPerformed ? 1 : 0),
            'search_performed' => $searchPerformed,
            'structured_citations_supported' => $answerCitations !== [],
        ];
    }
}
