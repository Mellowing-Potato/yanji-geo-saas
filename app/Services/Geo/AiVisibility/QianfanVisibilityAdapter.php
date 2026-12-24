<?php

namespace App\Services\Geo\AiVisibility;

/**
 * Adapter 5 · 百度千帆（文心 / qianfan）V2 官方联网搜索适配器。
 *
 * 协议契约：
 *  - POST {base_url}/chat/completions；
 *  - ERNIE 原生模型传 web_search={enable:true, enable_citation:true, enable_trace:true, search_mode:"required"}；
 *  - 千帆托管的非 ERNIE 模型传 web_search_options={search_mode:"required"}；
 *  - 解析顶层或 choices[0] 内的 search_results，按 ^[N]^ / [N] 角标分离正文引用。
 */
final class QianfanVisibilityAdapter extends AbstractChatSearchVisibilityAdapter
{
    public function provider(): string
    {
        return 'qianfan';
    }

    public function defaultProtocolVersion(): string
    {
        return 'qianfan_chat_search_v1';
    }

    protected function providerDisplayName(): string
    {
        return '百度千帆';
    }

    protected function buildRequestPayload(string $model, string $question, ?int $maxOutputTokens): array
    {
        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'user', 'content' => $question],
            ],
            'stream' => false,
            'max_tokens' => $maxOutputTokens ?? 4096,
        ];

        if (str_starts_with(strtolower(trim($model)), 'ernie')) {
            $payload['web_search'] = [
                'enable' => true,
                'enable_citation' => true,
                'enable_trace' => true,
                'search_mode' => 'required',
            ];
        } else {
            $payload['web_search_options'] = [
                'search_mode' => 'required',
            ];
        }

        return $payload;
    }

    protected function extractSearchArtifacts(array $payload, string $answerText): array
    {
        $rawResults = [];
        foreach ([
            $payload['search_results'] ?? null,
            $payload['choices'][0]['search_results'] ?? null,
            $payload['choices'][0]['message']['search_results'] ?? null,
            $payload['search_info']['search_results'] ?? null,
        ] as $candidate) {
            if (is_array($candidate) && $candidate !== []) {
                $rawResults = $candidate;

                break;
            }
        }

        $sources = $this->normalizeSourceRows($rawResults);
        $answerCitations = $this->extractInlineMarkerCitations($answerText, $sources);

        $queries = [];
        foreach ([
            $payload['search_queries'] ?? null,
            $payload['search_info']['search_queries'] ?? null,
            $payload['choices'][0]['search_queries'] ?? null,
        ] as $qList) {
            if (is_array($qList)) {
                foreach ($qList as $q) {
                    if (is_string($q) && trim($q) !== '') {
                        $queries[] = trim($q);
                    }
                }
            }
        }
        $queries = array_values(array_unique($queries));

        $usageSearchCount = $this->int($payload, ['usage.search_count', 'usage.web_search_count']);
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
