<?php

namespace App\Services\Geo\AiVisibility;

/**
 * Adapter 4 · 腾讯混元（元宝生态 / hunyuan）官方 OpenAI 兼容联网搜索适配器。
 *
 * 协议契约：
 *  - POST {base_url}/chat/completions，开启 enable_enhancement=true、force_search_enhancement=true、citation=true、search_info=true；
 *  - 解析响应中的 search_info.search_results / search_info.results 为检索参考（retrieval_source）；
 *  - 仅在正文实际出现 [N] 角标且命中 search_info 时记录为正文引用（answer_citations）。
 */
final class HunyuanVisibilityAdapter extends AbstractChatSearchVisibilityAdapter
{
    public function provider(): string
    {
        return 'hunyuan';
    }

    public function defaultProtocolVersion(): string
    {
        return 'hunyuan_chat_search_v1';
    }

    protected function providerDisplayName(): string
    {
        return '腾讯混元';
    }

    protected function buildRequestPayload(string $model, string $question, ?int $maxOutputTokens): array
    {
        return [
            'model' => $model,
            'messages' => [
                ['role' => 'user', 'content' => $question],
            ],
            'stream' => false,
            'enable_enhancement' => true,
            'force_search_enhancement' => true,
            'citation' => true,
            'search_info' => true,
            'max_tokens' => $maxOutputTokens ?? 4096,
        ];
    }

    protected function extractSearchArtifacts(array $payload, string $answerText): array
    {
        $searchInfo = is_array($payload['search_info'] ?? null)
            ? $payload['search_info']
            : (is_array($payload['choices'][0]['search_info'] ?? null) ? $payload['choices'][0]['search_info'] : []);

        $rawResults = [];
        foreach (['search_results', 'results'] as $key) {
            if (is_array($searchInfo[$key] ?? null)) {
                $rawResults = $searchInfo[$key];

                break;
            }
        }
        if ($rawResults === [] && is_array($payload['search_results'] ?? null)) {
            $rawResults = $payload['search_results'];
        }

        $sources = $this->normalizeSourceRows($rawResults);
        $answerCitations = $this->extractInlineMarkerCitations($answerText, $sources);

        $queries = [];
        foreach (['search_queries', 'queries'] as $qKey) {
            if (is_array($searchInfo[$qKey] ?? null)) {
                foreach ($searchInfo[$qKey] as $q) {
                    if (is_string($q) && trim($q) !== '') {
                        $queries[] = trim($q);
                    }
                }
            }
        }
        if (is_string($searchInfo['query'] ?? null) && trim($searchInfo['query']) !== '') {
            $queries[] = trim($searchInfo['query']);
        }
        $queries = array_values(array_unique($queries));

        $usageSearchCount = $this->int($payload, ['usage.search_count', 'search_info.search_count']);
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
