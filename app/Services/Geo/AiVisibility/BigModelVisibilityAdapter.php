<?php

namespace App\Services\Geo\AiVisibility;

/**
 * Adapter 6 · 智谱清言（GLM / bigmodel）官方 OpenAI 兼容联网搜索适配器。
 *
 * 协议契约：
 *  - POST {base_url}/chat/completions，挂载 tools=[{"type":"web_search","web_search":{"enable":true,"search_result":true,"search_engine":"search_pro"}}]；
 *  - 解析顶层 web_search 数组（title / link / content / media / publish_date / refer）为检索参考；
 *  - 仅在正文实际出现 [ref_N] / [N] 角标命中来源时提取为正文引文。
 */
final class BigModelVisibilityAdapter extends AbstractChatSearchVisibilityAdapter
{
    public function provider(): string
    {
        return 'bigmodel';
    }

    public function defaultProtocolVersion(): string
    {
        return 'bigmodel_chat_search_v1';
    }

    protected function providerDisplayName(): string
    {
        return '智谱清言';
    }

    protected function buildRequestPayload(string $model, string $question, ?int $maxOutputTokens): array
    {
        return [
            'model' => $model,
            'messages' => [
                ['role' => 'user', 'content' => $question],
            ],
            'stream' => false,
            'tools' => [
                [
                    'type' => 'web_search',
                    'web_search' => [
                        'enable' => true,
                        'search_result' => true,
                        'search_engine' => 'search_pro',
                    ],
                ],
            ],
            'max_tokens' => $maxOutputTokens ?? 4096,
        ];
    }

    protected function extractSearchArtifacts(array $payload, string $answerText): array
    {
        $rawResults = [];
        foreach ([
            $payload['web_search'] ?? null,
            $payload['search_result'] ?? null,
            $payload['choices'][0]['web_search'] ?? null,
        ] as $candidate) {
            if (is_array($candidate) && $candidate !== []) {
                $rawResults = $candidate;

                break;
            }
        }

        $sources = $this->normalizeSourceRows($rawResults);
        $answerCitations = $this->extractInlineMarkerCitations($answerText, $sources);

        $queries = [];
        if (is_array($payload['search_intent'] ?? null)) {
            foreach ($payload['search_intent'] as $intent) {
                if (is_array($intent) && is_string($intent['keywords'] ?? null) && trim($intent['keywords']) !== '') {
                    $queries[] = trim($intent['keywords']);
                }
            }
        }
        $queries = array_values(array_unique($queries));

        $usageSearchCount = $this->int($payload, ['usage.web_search_count', 'usage.search_count']);
        $searchPerformed = $sources !== [] || $queries !== [] || $usageSearchCount > 0;
        $searchCallCount = $usageSearchCount > 0
            ? $usageSearchCount
            : ($searchPerformed ? max(1, count($queries)) : 0);

        return [
            'sources' => $sources,
            'answer_citations' => $answerCitations,
            'search_queries' => $queries,
            'search_call_count' => $searchCallCount,
            'search_performed' => $searchPerformed,
            'structured_citations_supported' => true,
        ];
    }
}
