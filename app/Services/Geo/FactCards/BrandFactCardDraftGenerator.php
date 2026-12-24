<?php

namespace App\Services\Geo\FactCards;

use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Services\Billing\AssistUsageRecorder;
use App\Services\Contracts\AiProvider;
use App\Services\DTOs\AiProviderCallResult;
use App\Services\Enums\SkillCategory;
use App\Services\Geo\AiVisibility\AiVisibilityEntityConfigService;
use App\Support\OperationalTextRedactor;
use App\Support\TenantContext;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * GEO-05 增效：从本项目已就绪知识库文档 AI 抽取品牌事实卡「待审草稿」。
 *
 * 严格边界：
 *  - 必须显式由用户触发，仅在本次调用一次当前工作区对话模型；
 *  - 未配置模型直接 422 报错，绝不伪造模拟事实卡；
 *  - 模型调用结果未知或抛出传输异常时绝不自动重发，避免重复计费；
 *  - 抽取结果 100% 强制落库为 `review_status = 'draft'`、`is_public_exportable = false`、
 *    绑定 `evidence_document_id` 与 `evidence_tier = 'self_reported'`，必须经人工审批后才生效。
 */
final class BrandFactCardDraftGenerator
{
    public const DEFAULT_MAX_CARDS = 8;

    public const MAX_CARDS_PER_REQUEST = 15;

    public const MAX_SOURCE_CHARS = 16000;

    private const READY_STATUSES = ['ready', 'indexed', 'completed'];

    public function __construct(
        private readonly AiProvider $aiProvider,
        private readonly BrandFactCardService $factCardService,
        private readonly AiVisibilityEntityConfigService $entityConfigService,
        private readonly AssistUsageRecorder $assistRecorder,
    ) {}

    /**
     * @return array{
     *   status: string,
     *   http_status: int,
     *   message: string,
     *   data?: array<string, mixed>,
     *   action?: string
     * }
     */
    public function generateFromDocument(
        Project $project,
        int $documentId,
        ?int $actorId,
        int $maxCards = self::DEFAULT_MAX_CARDS,
        ?string $focusHint = null,
    ): array {
        $this->assertTenantOwnership($project);

        $document = $this->resolveReadyProjectDocument($project, $documentId);
        $sourceText = $this->collectDocumentText($project, $document);
        if ($sourceText === '') {
            throw ValidationException::withMessages([
                'document_id' => '所选知识库文档没有可用的文本切片，无法抽取事实卡草案。',
            ]);
        }

        $existingCards = ProjectBrandFactCard::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->get(['subject', 'predicate', 'fact_value']);

        $remainingCapacity = BrandFactCardService::MAX_CARDS_PER_PROJECT - $existingCards->count();
        if ($remainingCapacity <= 0) {
            throw ValidationException::withMessages([
                'document_id' => sprintf(
                    '当前项目已达 %d 条品牌事实卡上限，请先归档或清理部分条目后再抽取新草案。',
                    BrandFactCardService::MAX_CARDS_PER_PROJECT,
                ),
            ]);
        }

        $limit = min(max(1, $maxCards), self::MAX_CARDS_PER_REQUEST, $remainingCapacity);
        $entityConfig = $this->entityConfigService->resolve($project);
        $brandName = trim((string) ($entityConfig['brand']['name'] ?? $project->brand_name ?? $project->name ?? ''));
        $defaultLocale = 'zh-CN';

        $cleanFocus = $focusHint !== null ? mb_substr(trim($focusHint), 0, 300, 'UTF-8') : '';
        $systemPrompt = $this->buildSystemPrompt();
        $userPrompt = $this->buildUserPrompt(
            brandName: $brandName,
            brandUrl: trim((string) ($project->brand_url ?? '')),
            documentTitle: (string) $document->title,
            sourceText: $sourceText,
            maxCards: $limit,
            focusHint: $cleanFocus,
        );

        try {
            $callResult = $this->aiProvider->generate($userPrompt, $systemPrompt, [
                'json_object' => true,
                'temperature' => 0.1,
                'max_tokens' => 4096,
                'feature_id' => 'fact-card-draft-extract',
            ]);
        } catch (Throwable) {
            return [
                'status' => 'unknown_pending',
                'http_status' => 503,
                'action' => 'model_call_result_unknown',
                'message' => '模型调用结果未知，原请求未写入事实卡，也不会自动重发；请核对模型侧状态后再决定是否手动重新抽取。',
            ];
        }

        if (! $callResult->success) {
            return $this->handleFailedCall($project, $document, $actorId, $callResult);
        }

        $this->recordAssistUsageIfActorPresent($project, $document, $actorId, $callResult);

        $candidates = self::parseModelCandidates(
            (string) ($callResult->content ?? ''),
            $brandName !== '' ? $brandName : (string) $project->name,
            $defaultLocale,
            $limit,
        );

        if ($candidates === []) {
            return [
                'status' => 'empty_parse',
                'http_status' => 422,
                'message' => '模型返回内容中未能解析出结构化事实卡条目，未写入任何草稿；请更换文档或补充聚焦方向后重试。',
            ];
        }

        $existingFingerprints = [];
        foreach ($existingCards as $card) {
            $existingFingerprints[self::candidateFingerprint((string) $card->subject, (string) $card->predicate, (string) $card->fact_value)] = true;
        }

        $created = [];
        $skippedDuplicates = 0;
        $skippedInvalid = 0;

        foreach ($candidates as $candidate) {
            $fp = self::candidateFingerprint($candidate['subject'], $candidate['predicate'], $candidate['fact_value']);
            if (isset($existingFingerprints[$fp])) {
                $skippedDuplicates++;
                continue;
            }

            try {
                $card = $this->factCardService->create($project, [
                    'fact_type' => $candidate['fact_type'],
                    'subject' => $candidate['subject'],
                    'predicate' => $candidate['predicate'],
                    'fact_value' => $candidate['fact_value'],
                    'numeric_value' => $candidate['numeric_value'],
                    'unit' => $candidate['unit'],
                    'locale' => $candidate['locale'],
                    'aliases' => $candidate['aliases'],
                    'forbidden_claims' => $candidate['forbidden_claims'],
                    'evidence_tier' => ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED,
                    'evidence_document_id' => (int) $document->id,
                    'evidence_excerpt' => $candidate['evidence_excerpt'],
                    'is_public_exportable' => false,
                ], $actorId);
                $existingFingerprints[$fp] = true;
                $created[] = $this->factCardService->serializeCard($card);
            } catch (ValidationException) {
                $skippedInvalid++;
            }
        }

        $createdCount = count($created);
        $message = $createdCount > 0
            ? sprintf(
                '已从《%s》抽取 %d 条品牌事实卡草稿（均未自动审批，请逐条核对原文依据后点击「审批通过」）。',
                (string) $document->title,
                $createdCount,
            )
            : sprintf(
                '已解析《%s》，但候选条目均与现有事实卡重复（跳过重复 %d 条），未新增草稿。',
                (string) $document->title,
                $skippedDuplicates,
            );

        return [
            'status' => 'ok',
            'http_status' => $createdCount > 0 ? 201 : 200,
            'message' => $message,
            'data' => [
                'document' => [
                    'id' => (int) $document->id,
                    'title' => (string) $document->title,
                    'status' => (string) $document->status,
                ],
                'created_count' => $createdCount,
                'skipped_duplicate_count' => $skippedDuplicates,
                'skipped_invalid_count' => $skippedInvalid,
                'cards' => $created,
                'model_usage' => [
                    'provider' => $callResult->provider,
                    'model' => $callResult->model,
                    'prompt_tokens' => $callResult->promptTokens,
                    'completion_tokens' => $callResult->completionTokens,
                    'total_tokens' => $callResult->totalTokens,
                ],
            ],
        ];
    }

    /**
     * 解析并归一化模型返回的 JSON 候选事实卡列表（纯函数，便于离线回归验证）。
     *
     * @return list<array{
     *   fact_type: string,
     *   subject: string,
     *   predicate: string,
     *   fact_value: string,
     *   numeric_value: ?float,
     *   unit: ?string,
     *   locale: string,
     *   aliases: list<string>,
     *   forbidden_claims: list<string>,
     *   evidence_excerpt: ?string
     * }>
     */
    public static function parseModelCandidates(
        string $rawContent,
        string $defaultSubject,
        string $defaultLocale = 'zh-CN',
        int $maxCards = self::DEFAULT_MAX_CARDS,
    ): array {
        $decoded = self::decodeJsonPayload($rawContent);
        if (! is_array($decoded)) {
            return [];
        }

        $rawList = null;
        if (isset($decoded['cards']) && is_array($decoded['cards'])) {
            $rawList = $decoded['cards'];
        } elseif (isset($decoded['facts']) && is_array($decoded['facts'])) {
            $rawList = $decoded['facts'];
        } elseif (array_is_list($decoded)) {
            $rawList = $decoded;
        }

        if (! is_array($rawList) || $rawList === []) {
            return [];
        }

        $limit = max(1, min(self::MAX_CARDS_PER_REQUEST, $maxCards));
        $normalized = [];
        $seen = [];

        foreach ($rawList as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (count($normalized) >= $limit) {
                break;
            }

            $rawType = strtolower(trim((string) ($item['fact_type'] ?? 'custom')));
            $factType = in_array($rawType, ProjectBrandFactCard::FACT_TYPES, true) ? $rawType : 'custom';

            $subject = self::truncateText((string) ($item['subject'] ?? ''), 200);
            if ($subject === '') {
                $subject = self::truncateText($defaultSubject, 200);
            }
            $predicate = self::truncateText((string) ($item['predicate'] ?? ''), 200);
            $factValue = self::truncateText((string) ($item['fact_value'] ?? ''), 2000);

            if ($subject === '' || $predicate === '' || $factValue === '') {
                continue;
            }
            if (self::isNegativeObservationDraft($factValue)) {
                continue;
            }

            $fp = self::candidateFingerprint($subject, $predicate, $factValue);
            if (isset($seen[$fp])) {
                continue;
            }
            $seen[$fp] = true;

            $numericValue = null;
            if (array_key_exists('numeric_value', $item) && $item['numeric_value'] !== null && $item['numeric_value'] !== '') {
                if (is_numeric($item['numeric_value'])) {
                    $numericValue = round((float) $item['numeric_value'], 4);
                }
            }

            $unit = self::truncateText((string) ($item['unit'] ?? ''), 60);
            $unit = $unit !== '' ? $unit : null;

            $locale = self::truncateText((string) ($item['locale'] ?? $defaultLocale), 24);
            if ($locale === '') {
                $locale = $defaultLocale;
            }

            $aliases = self::normalizeStringArray($item['aliases'] ?? [], BrandFactCardService::MAX_ALIASES, 120);
            $forbiddenClaims = self::normalizeStringArray($item['forbidden_claims'] ?? [], BrandFactCardService::MAX_FORBIDDEN_CLAIMS, 200);

            $excerpt = self::truncateText((string) ($item['evidence_excerpt'] ?? ''), 2000);
            $excerpt = $excerpt !== '' ? $excerpt : null;

            $normalized[] = [
                'fact_type' => $factType,
                'subject' => $subject,
                'predicate' => $predicate,
                'fact_value' => $factValue,
                'numeric_value' => $numericValue,
                'unit' => $unit,
                'locale' => $locale,
                'aliases' => $aliases,
                'forbidden_claims' => $forbiddenClaims,
                'evidence_excerpt' => $excerpt,
            ];
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    private function handleFailedCall(
        Project $project,
        KnowledgeDocument $document,
        ?int $actorId,
        AiProviderCallResult $callResult,
    ): array {
        $preSend = ! empty($callResult->gateway['pre_send_rejection']);
        if ($preSend) {
            $safeError = OperationalTextRedactor::redact($callResult->errorMessage);

            return [
                'status' => 'pre_send_error',
                'http_status' => 422,
                'message' => (is_string($safeError) && $safeError !== '')
                    ? $safeError
                    : '当前工作区尚未配置可用的对话模型，请先在「模型设置」中完成配置后再抽取事实卡草案。',
            ];
        }

        $gatewayStatus = (string) ($callResult->gateway['status'] ?? '');
        $isUnknown = $gatewayStatus === '' || $gatewayStatus === 'unknown';

        $this->recordAssistUsageIfActorPresent($project, $document, $actorId, $callResult);

        if ($isUnknown) {
            return [
                'status' => 'unknown_pending',
                'http_status' => 503,
                'action' => 'model_call_result_unknown',
                'message' => '模型调用结果未知，原请求未写入事实卡，也不会自动重发；请核对模型侧状态后再决定是否手动重新抽取。',
            ];
        }

        $safeError = OperationalTextRedactor::redact($callResult->errorMessage);

        return [
            'status' => 'provider_error',
            'http_status' => 502,
            'message' => (is_string($safeError) && $safeError !== '') ? $safeError : '模型调用失败，未写入任何事实卡草案。',
        ];
    }

    private function recordAssistUsageIfActorPresent(
        Project $project,
        KnowledgeDocument $document,
        ?int $actorId,
        AiProviderCallResult $callResult,
    ): void {
        if ($actorId === null || $actorId <= 0) {
            return;
        }

        $this->assistRecorder->record(
            projectId: (int) $project->id,
            userId: $actorId,
            result: $callResult,
            kind: 'ai-assist-fact-cards',
            label: '从知识库抽取品牌事实卡草案',
            category: SkillCategory::GeoResearch,
            metadata: [
                'document_id' => (int) $document->id,
            ],
        );
    }

    private function resolveReadyProjectDocument(Project $project, int $documentId): KnowledgeDocument
    {
        $doc = KnowledgeDocument::withoutGlobalScopes()
            ->with('knowledgeBase:id,tenant_id,project_id')
            ->where('tenant_id', $project->tenant_id)
            ->where('id', $documentId)
            ->where('status', '!=', 'deleting')
            ->first();

        if (! $doc) {
            throw ValidationException::withMessages([
                'document_id' => '所选知识库文档不存在或已删除。',
            ]);
        }

        $docProjectId = $doc->project_id ?: $doc->knowledgeBase?->project_id;
        if ((int) $docProjectId !== (int) $project->id) {
            throw ValidationException::withMessages([
                'document_id' => '仅允许从当前项目归属的知识库文档抽取事实卡，不可跨项目引用。',
            ]);
        }

        if (! in_array((string) $doc->status, self::READY_STATUSES, true)) {
            throw ValidationException::withMessages([
                'document_id' => '所选知识库文档尚未解析就绪，请等待解析完成后再抽取事实卡草案。',
            ]);
        }

        return $doc;
    }

    private function collectDocumentText(Project $project, KnowledgeDocument $document): string
    {
        $chunks = KnowledgeChunk::withoutGlobalScopes()
            ->where('tenant_id', $project->tenant_id)
            ->where('document_id', $document->id)
            ->orderBy('chunk_index')
            ->orderBy('id')
            ->get(['section_title', 'content']);

        $parts = [];
        $usedChars = 0;

        foreach ($chunks as $chunk) {
            $body = trim((string) $chunk->content);
            if ($body === '') {
                continue;
            }
            $title = trim((string) ($chunk->section_title ?? ''));
            $segment = $title !== '' ? "【{$title}】\n{$body}" : $body;
            $segLen = mb_strlen($segment, 'UTF-8');

            if ($usedChars + $segLen > self::MAX_SOURCE_CHARS) {
                $remaining = self::MAX_SOURCE_CHARS - $usedChars;
                if ($remaining > 80) {
                    $parts[] = mb_substr($segment, 0, $remaining, 'UTF-8');
                }
                break;
            }

            $parts[] = $segment;
            $usedChars += $segLen + 2;
        }

        return trim(implode("\n\n", $parts));
    }

    private function buildSystemPrompt(): string
    {
        return implode("\n", [
            '你是严谨的品牌事实核查资料整理助手。你的任务是从用户提供的企业/项目内部文档原文中，提取适合沉淀为「品牌事实卡（待审草稿）」的可核验事实条目。',
            '严格要求：',
            '1. 只能提取原文中明确出现的事实，严禁猜测、补全或编造原文没有的数字、价格、网址、资质、日期或适用范围。',
            '2. 优先提取高价值、易在 AI 回答中出现幻觉的核心事实：官网域名、价格与收费、关键参数/指标、产品/服务范围、资质认证、适用对象、品牌身份定位。',
            '3. 严禁把「公网未检索到 / 暂未找到 / 暂无公开信息 / 待首访补采 / 缺失项」等否定或暂缺观测状态抽成事实卡。',
            '4. 每条事实必须附带 evidence_excerpt（直接摘录自原文的支撑句，不超过 240 字），方便人工复核。',
            '5. 若原文没有可核验的明确事实，返回 {"cards": []}，绝不硬凑。',
            '6. 仅输出合法 JSON 对象，不要包含 Markdown 解释性废话。',
        ]);
    }

    private function buildUserPrompt(
        string $brandName,
        string $brandUrl,
        string $documentTitle,
        string $sourceText,
        int $maxCards,
        string $focusHint,
    ): string {
        $lines = [
            "项目品牌名：{$brandName}",
            $brandUrl !== '' ? "参考官网：{$brandUrl}" : '参考官网：（未填）',
            "来源文档标题：{$documentTitle}",
            "本次最多提取条数：{$maxCards}",
        ];
        if ($focusHint !== '') {
            $lines[] = "用户重点关注方向：{$focusHint}";
        }
        $lines[] = '';
        $lines[] = '请返回如下 JSON 结构：';
        $lines[] = '{"cards":[{"fact_type":"official_website|pricing|product_scope|qualification|target_audience|metric_claim|brand_identity|custom","subject":"品牌或产品主语","predicate":"属性/维度名称","fact_value":"规范事实值","numeric_value":null,"unit":null,"locale":"zh-CN","aliases":[],"forbidden_claims":[],"evidence_excerpt":"原文依据摘录"}]}';
        $lines[] = '';
        $lines[] = '以下为来源文档原文节选：';
        $lines[] = '---';
        $lines[] = $sourceText;
        $lines[] = '---';

        return implode("\n", $lines);
    }

    private function assertTenantOwnership(Project $project): void
    {
        if (TenantContext::has() && (int) $project->tenant_id !== TenantContext::id()) {
            abort(404);
        }
    }

    /**
     * @return mixed
     */
    private static function decodeJsonPayload(string $rawContent)
    {
        $trimmed = trim($rawContent);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/```(?:json)?\s*(.*?)\s*```/is', $trimmed, $m) === 1) {
            $trimmed = trim($m[1]);
        }

        $decoded = json_decode($trimmed, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        $firstBrace = strpos($trimmed, '{');
        $lastBrace = strrpos($trimmed, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $slice = substr($trimmed, $firstBrace, $lastBrace - $firstBrace + 1);
            $decoded = json_decode($slice, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @param  mixed  $raw
     * @return list<string>
     */
    private static function normalizeStringArray($raw, int $maxItems, int $maxLength): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        $seen = [];
        foreach ($raw as $val) {
            if (! is_scalar($val)) {
                continue;
            }
            $text = self::truncateText((string) $val, $maxLength);
            if ($text === '') {
                continue;
            }
            $key = mb_strtolower($text, 'UTF-8');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $text;
            if (count($out) >= $maxItems) {
                break;
            }
        }

        return $out;
    }

    private static function truncateText(string $text, int $maxLength): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($clean === '') {
            return '';
        }

        return mb_strlen($clean, 'UTF-8') > $maxLength
            ? mb_substr($clean, 0, $maxLength, 'UTF-8')
            : $clean;
    }

    private static function isNegativeObservationDraft(string $factValue): bool
    {
        return preg_match(
            '/^(?:公网|网络|目前|当前)?(?:暂未|未|尚未)(?:检索到|查到|找到|发现|提供|披露|公开|确认)|^(?:暂无|缺少|缺失)(?:独立官网|官网|公开|官方|可核实)|待(?:首访|客户)?(?:补采|补充|确认)/u',
            trim($factValue),
        ) === 1;
    }

    private static function candidateFingerprint(string $subject, string $predicate, string $factValue): string
    {
        return mb_strtolower(trim($subject), 'UTF-8')
            .'|'
            .mb_strtolower(trim($predicate), 'UTF-8')
            .'|'
            .mb_strtolower(trim($factValue), 'UTF-8');
    }
}
