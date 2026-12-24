<?php

namespace App\Services\Geo\AiVisibility;

use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\Project;
use App\Models\SkillExecution;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * GEO-07：固定问集创建、人工确认校验与不可变版本演化服务。
 */
final class AiVisibilityQuestionSetService
{
    public function __construct(
        private readonly AiVisibilityConfigurationResolver $config,
    ) {}

    /**
     * 创建新的项目固定问集及首个不可变版本（v1）。
     *
     * @param  array<string, mixed>  $data
     * @return array{question_set: AiVisibilityQuestionSet, version: AiVisibilityQuestionSetVersion, version_created: bool}
     */
    public function create(Project $project, int $userId, array $data): array
    {
        $locale = $this->normalizeLocale($data['locale'] ?? null);
        $items = $this->normalizeItems($data['items'] ?? [], []);
        $contentHash = $this->computeContentHash($locale, $items);
        $brandedCount = count(array_filter($items, static fn (array $item): bool => $item['is_branded']));
        $unbrandedCount = count($items) - $brandedCount;
        $changeSummary = $this->cleanNullableString($data['change_summary'] ?? null, 255)
            ?? '初始创建（'.count($items).' 题）';

        return DB::transaction(function () use (
            $project,
            $userId,
            $data,
            $locale,
            $items,
            $contentHash,
            $brandedCount,
            $unbrandedCount,
            $changeSummary,
        ): array {
            $questionSet = AiVisibilityQuestionSet::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'created_by' => $userId,
                'updated_by' => $userId,
                'name' => trim((string) $data['name']),
                'description' => $this->cleanNullableString($data['description'] ?? null, 1000),
                'locale' => $locale,
                'latest_version_number' => 1,
                'status' => AiVisibilityQuestionSet::STATUS_ACTIVE,
            ]);

            $version = AiVisibilityQuestionSetVersion::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'question_set_id' => $questionSet->id,
                'version_number' => 1,
                'locale' => $locale,
                'question_count' => count($items),
                'branded_count' => $brandedCount,
                'unbranded_count' => $unbrandedCount,
                'content_hash' => $contentHash,
                'change_summary' => $changeSummary,
                'created_by' => $userId,
            ]);

            $this->insertVersionItems($project, $questionSet, $version, $items);

            $questionSet->update([
                'current_version_id' => $version->id,
                'latest_version_number' => 1,
            ]);

            return [
                'question_set' => $questionSet->fresh(),
                'version' => $version->load('items'),
                'version_created' => true,
            ];
        });
    }

    /**
     * 更新固定问集：只要问项（文本/品牌词标记/意图分层/优先级/顺序/增删）或语言有变化，
     * 自动生成新的不可变 version_number，旧版本及旧问项绝不原地覆写。
     *
     * @param  array<string, mixed>  $data
     * @return array{question_set: AiVisibilityQuestionSet, version: AiVisibilityQuestionSetVersion, version_created: bool}
     */
    public function update(AiVisibilityQuestionSet $questionSet, int $userId, array $data): array
    {
        return DB::transaction(function () use ($questionSet, $userId, $data): array {
            $locked = AiVisibilityQuestionSet::query()
                ->whereKey($questionSet->id)
                ->lockForUpdate()
                ->firstOrFail();

            $previousVersion = AiVisibilityQuestionSetVersion::query()
                ->with('items')
                ->where('question_set_id', $locked->id)
                ->whereKey($locked->current_version_id)
                ->firstOrFail();

            $locale = array_key_exists('locale', $data)
                ? $this->normalizeLocale($data['locale'])
                : $previousVersion->locale;

            $previousByQuestion = [];
            $previousByKey = [];
            foreach ($previousVersion->items as $existingItem) {
                $previousByQuestion[$existingItem->question] = $existingItem;
                $previousByKey[$existingItem->item_key] = $existingItem;
            }

            $items = $this->normalizeItems($data['items'] ?? [], $previousByQuestion);
            $contentHash = $this->computeContentHash($locale, $items);

            $name = array_key_exists('name', $data) ? trim((string) $data['name']) : $locked->name;
            $description = array_key_exists('description', $data)
                ? $this->cleanNullableString($data['description'], 1000)
                : $locked->description;

            if ($contentHash === $previousVersion->content_hash) {
                $locked->update([
                    'name' => $name,
                    'description' => $description,
                    'updated_by' => $userId,
                ]);

                return [
                    'question_set' => $locked->fresh(),
                    'version' => $previousVersion,
                    'version_created' => false,
                ];
            }

            $nextVersionNumber = (int) $locked->latest_version_number + 1;
            $brandedCount = count(array_filter($items, static fn (array $item): bool => $item['is_branded']));
            $unbrandedCount = count($items) - $brandedCount;
            $changeSummary = $this->cleanNullableString($data['change_summary'] ?? null, 255)
                ?? $this->describeDiff($previousVersion, $previousByKey, $locale, $items, $nextVersionNumber);

            $project = Project::withTrashed()->whereKey($locked->project_id)->firstOrFail();

            $newVersion = AiVisibilityQuestionSetVersion::query()->create([
                'tenant_id' => $locked->tenant_id,
                'project_id' => $locked->project_id,
                'question_set_id' => $locked->id,
                'version_number' => $nextVersionNumber,
                'locale' => $locale,
                'question_count' => count($items),
                'branded_count' => $brandedCount,
                'unbranded_count' => $unbrandedCount,
                'content_hash' => $contentHash,
                'change_summary' => $changeSummary,
                'created_by' => $userId,
            ]);

            $this->insertVersionItems($project, $locked, $newVersion, $items);

            $locked->update([
                'name' => $name,
                'description' => $description,
                'locale' => $locale,
                'current_version_id' => $newVersion->id,
                'latest_version_number' => $nextVersionNumber,
                'updated_by' => $userId,
            ]);

            return [
                'question_set' => $locked->fresh(),
                'version' => $newVersion->load('items'),
                'version_created' => true,
            ];
        });
    }

    /**
     * PR-1B：零模型费确定性评估固定问集健康度（全部为软警告，绝不硬阻断用户保存或发起监测）。
     *
     * 支持两种入参形态：
     *  - 题目数组 list<array|AiVisibilityQuestionSetItem>
     *  - 计数摘要 ['branded_count' => int, 'unbranded_count' => int]
     *
     * @param  array<mixed>  $items
     * @return array{
     *   level: 'healthy'|'caution'|'lightweight_baseline',
     *   level_label: string,
     *   total_count: int,
     *   unbranded_count: int,
     *   branded_count: int,
     *   unbranded_ratio: ?float,
     *   min_swing_pct: ?float,
     *   planned_samples: int,
     *   warnings: list<array{code: string, severity: string, message: string}>
     * }
     */
    public function evaluateHealth(array $items, int $plannedSamples = 1): array
    {
        $samples = max(1, $plannedSamples);

        if (array_key_exists('branded_count', $items) || array_key_exists('unbranded_count', $items)) {
            $brandedCount = max(0, (int) ($items['branded_count'] ?? 0));
            $unbrandedCount = max(0, (int) ($items['unbranded_count'] ?? 0));
        } else {
            $brandedCount = 0;
            $unbrandedCount = 0;
            foreach ($items as $item) {
                if ($item instanceof AiVisibilityQuestionSetItem) {
                    $isBranded = (bool) $item->is_branded;
                } elseif (is_array($item)) {
                    if (array_key_exists('is_branded', $item) && $item['is_branded'] !== null && $item['is_branded'] !== '') {
                        $isBranded = (bool) filter_var($item['is_branded'], FILTER_VALIDATE_BOOL);
                    } else {
                        $isBranded = strtolower(trim((string) ($item['brand_type'] ?? ''))) === 'branded';
                    }
                } else {
                    continue;
                }

                if ($isBranded) {
                    $brandedCount++;
                } else {
                    $unbrandedCount++;
                }
            }
        }

        $totalCount = $brandedCount + $unbrandedCount;
        $unbrandedRatio = $totalCount > 0 ? round($unbrandedCount / $totalCount, 4) : null;
        $minSwingPct = $unbrandedCount > 0 ? round(100 / $unbrandedCount, 1) : null;

        $warnings = [];
        if ($unbrandedCount === 0) {
            $warnings[] = [
                'code' => 'no_unbranded_questions',
                'severity' => 'high',
                'message' => '缺少非品牌词，无法评估自然品类可见性',
            ];
        } elseif ($unbrandedRatio !== null && $unbrandedRatio < 0.70) {
            $warnings[] = [
                'code' => 'high_branded_ratio',
                'severity' => 'warn',
                'message' => '含品牌词占比偏高（>30%），对外评估请严格仅看非品牌分层',
            ];
        }

        if ($unbrandedCount > 0 && $unbrandedCount < 15) {
            $swingDisplay = fmod((float) $minSwingPct, 1.0) === 0.0
                ? (string) (int) $minSwingPct
                : number_format((float) $minSwingPct, 1, '.', '');
            $warnings[] = [
                'code' => 'lightweight_sample_size',
                'severity' => 'info',
                'message' => '轻量摸底样本（单题即影响 '.$swingDisplay.'%），正式基线建议 ≥ 20 道非品牌泛词',
            ];
        }

        if ($samples < 2) {
            $warnings[] = [
                'code' => 'single_sample_variance',
                'severity' => 'info',
                'message' => '单次采样受大模型随机波动影响较大，正式复测建议 2–3 次采样',
            ];
        }

        if ($unbrandedCount === 0 || ($unbrandedRatio !== null && $unbrandedRatio < 0.70)) {
            $level = 'caution';
            $levelLabel = '需注意口径';
        } elseif ($unbrandedCount < 15 || $samples < 2) {
            $level = 'lightweight_baseline';
            $levelLabel = '轻量摸底';
        } else {
            $level = 'healthy';
            $levelLabel = '标准基线';
        }

        return [
            'level' => $level,
            'level_label' => $levelLabel,
            'total_count' => $totalCount,
            'unbranded_count' => $unbrandedCount,
            'branded_count' => $brandedCount,
            'unbranded_ratio' => $unbrandedRatio,
            'min_swing_pct' => $minSwingPct,
            'planned_samples' => $samples,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function evaluateVersionHealth(AiVisibilityQuestionSetVersion $version, int $plannedSamples = 1): array
    {
        return $this->evaluateHealth([
            'branded_count' => (int) $version->branded_count,
            'unbranded_count' => (int) $version->unbranded_count,
        ], $plannedSamples);
    }

    /**
     * PR-1B：从已完成的 yao-geo-intent-miner 报告只读抽取待审固定问集草稿（0 模型调用、0 写库）。
     * 优先读 structured.question_bank，缺失时回退确定性解析 Markdown 中 Q001..Qnnn 行。
     *
     * @return array<string, mixed>
     */
    public function extractDraftFromIntentExecution(Project $project, SkillExecution $execution): array
    {
        $maxQuestions = $this->config->maxCohortQuestions();
        $brandTerms = $this->brandTerms($project);
        $output = is_array($execution->output_data) ? $execution->output_data : [];

        $rawEntries = [];
        $extractionSource = 'structured_question_bank';
        $questionBank = data_get($output, 'structured.question_bank', []);

        if (! is_array($questionBank) || $questionBank === []) {
            $fallbackBank = $this->extractQuestionBankFromResultText($this->extractExecutionResultText($output));
            if ($fallbackBank !== []) {
                $questionBank = $fallbackBank;
                $extractionSource = 'result_text_json';
            }
        }

        if (is_array($questionBank)) {
            foreach ($questionBank as $row) {
                if (is_string($row)) {
                    $q = trim($row);
                    if ($q !== '') {
                        $rawEntries[] = [
                            'source_question_id' => null,
                            'question' => $q,
                            'cluster' => null,
                            'intent_type' => '',
                            'priority' => 'P1',
                        ];
                    }
                    continue;
                }
                if (! is_array($row)) {
                    continue;
                }
                $q = trim((string) ($row['question'] ?? ($row['standalone_rewrite'] ?? '')));
                if ($q === '') {
                    continue;
                }
                $rawEntries[] = [
                    'source_question_id' => $this->cleanNullableString($row['question_id'] ?? null, 32),
                    'question' => $q,
                    'cluster' => $this->cleanNullableString($row['cluster'] ?? null, 120),
                    'intent_type' => (string) ($row['intent_type'] ?? ''),
                    'priority' => (string) ($row['priority'] ?? 'P1'),
                ];
            }
        }

        if ($rawEntries === []) {
            $extractionSource = 'markdown_q_pattern';
            $markdown = $this->extractExecutionMarkdown($output);
            if ($markdown === '') {
                $markdown = $this->extractExecutionResultText($output);
            }
            if ($markdown !== '') {
                $rawEntries = $this->parseIntentQuestionsFromMarkdown($markdown);
            }
        }

        $items = [];
        $seen = [];
        $brandedCount = 0;
        $unbrandedCount = 0;
        $defaultSelectedCount = 0;

        foreach ($rawEntries as $entry) {
            if (count($items) >= $maxQuestions) {
                break;
            }
            $question = mb_substr(trim($entry['question']), 0, 500, 'UTF-8');
            if ($question === '') {
                continue;
            }
            $dedupKey = mb_strtolower($question, 'UTF-8');
            if (isset($seen[$dedupKey])) {
                continue;
            }
            $seen[$dedupKey] = true;

            $isBranded = $this->containsAnyTerm($question, $brandTerms);
            $intentTier = $this->resolveIntentTierHint($question, (string) ($entry['cluster'] ?? ''), (string) ($entry['intent_type'] ?? ''));
            $rawPriority = strtoupper(trim($entry['priority']));
            $priority = in_array($rawPriority, AiVisibilityQuestionSetItem::PRIORITIES, true) ? $rawPriority : 'P1';
            $defaultSelected = ! $isBranded;

            if ($isBranded) {
                $brandedCount++;
            } else {
                $unbrandedCount++;
            }
            if ($defaultSelected) {
                $defaultSelectedCount++;
            }

            $items[] = [
                'source_question_id' => $entry['source_question_id'],
                'question' => $question,
                'source_cluster' => $entry['cluster'],
                'priority' => $priority,
                'is_branded' => $isBranded,
                'brand_type' => $isBranded ? 'branded' : 'unbranded',
                'suggested_is_branded' => $isBranded,
                'suggested_brand_type' => $isBranded ? 'branded' : 'unbranded',
                'intent_tier' => $intentTier,
                'suggested_intent_tier' => $intentTier,
                'default_selected' => $defaultSelected,
            ];
        }

        $defaultSelectedItems = array_values(array_filter(
            $items,
            static fn (array $item): bool => $item['default_selected'],
        ));
        $healthTarget = $defaultSelectedItems !== [] ? $defaultSelectedItems : $items;

        $isDraftSource = $execution->status !== 'completed';

        return [
            'execution_id' => $execution->id,
            'project_id' => $project->id,
            'source_status' => (string) $execution->status,
            'is_draft_source' => $isDraftSource,
            'draft_notice' => $isDraftSource
                ? '该意图挖掘报告为未达正式交付标准的编辑稿，以下候选题目仅供人工复核筛选，导入前请逐条确认。'
                : null,
            'extraction_source' => $extractionSource,
            'total_extracted' => count($items),
            'unbranded_count' => $unbrandedCount,
            'branded_count' => $brandedCount,
            'default_selected_count' => $defaultSelectedCount,
            'health' => $this->evaluateHealth($healthTarget, AiVisibilityQuestionSet::DEFAULT_SAMPLE_COUNT),
            'items' => $items,
        ];
    }

    /**
     * 快速估算已完成意图挖掘执行中的题库数量（供下拉框展示）。
     */
    public function countIntentQuestionsHint(SkillExecution $execution): ?int
    {
        $output = is_array($execution->output_data) ? $execution->output_data : [];
        $questionBank = data_get($output, 'structured.question_bank', []);
        if (is_array($questionBank) && $questionBank !== []) {
            return count($questionBank);
        }
        $fallbackBank = $this->extractQuestionBankFromResultText($this->extractExecutionResultText($output));
        if ($fallbackBank !== []) {
            return count($fallbackBank);
        }
        $markdown = $this->extractExecutionMarkdown($output);
        if ($markdown === '') {
            $markdown = $this->extractExecutionResultText($output);
        }
        if ($markdown !== '') {
            $parsed = $this->parseIntentQuestionsFromMarkdown($markdown);

            return $parsed !== [] ? count($parsed) : null;
        }

        return null;
    }

    private function extractExecutionResultText(array $output): string
    {
        foreach (['result_text', 'markdown_content'] as $key) {
            if (is_string($output[$key] ?? null) && trim($output[$key]) !== '') {
                return trim($output[$key]);
            }
        }

        return '';
    }

    /**
     * 从 result_text（```json 代码块或裸 JSON）确定性兜底提取 question_bank。
     *
     * @return list<mixed>
     */
    private function extractQuestionBankFromResultText(string $resultText): array
    {
        $trimmed = trim($resultText);
        if ($trimmed === '') {
            return [];
        }

        $candidates = [];
        if (preg_match_all('/```(?:json)?\s*([\s\S]*?)```/iu', $trimmed, $matches) > 0) {
            foreach ($matches[1] as $block) {
                $candidates[] = trim($block);
            }
        }
        $candidates[] = $trimmed;

        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }
            $decoded = json_decode($candidate, true);
            if (! is_array($decoded)) {
                $firstBrace = strpos($candidate, '{');
                $lastBrace = strrpos($candidate, '}');
                if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
                    $decoded = json_decode(substr($candidate, $firstBrace, $lastBrace - $firstBrace + 1), true);
                }
            }
            if (is_array($decoded) && is_array($decoded['question_bank'] ?? null) && $decoded['question_bank'] !== []) {
                return array_values($decoded['question_bank']);
            }
        }

        return [];
    }

    /**
     * 为候选问题提供草稿分层建议（不落库，须经用户人工确认后保存）。
     *
     * @param  list<array{question: string, cluster: ?string, priority: ?string}>  $suggestions
     * @return list<array<string, mixed>>
     */
    public function enrichSuggestions(Project $project, array $suggestions): array
    {
        $brandTerms = $this->brandTerms($project);

        return array_map(function (array $entry) use ($brandTerms): array {
            $question = (string) ($entry['question'] ?? '');
            $cluster = $entry['cluster'] ?? null;
            $rawPriority = strtoupper(trim((string) ($entry['priority'] ?? 'P1')));
            $priority = in_array($rawPriority, AiVisibilityQuestionSetItem::PRIORITIES, true) ? $rawPriority : 'P1';
            $isBranded = $this->containsAnyTerm($question, $brandTerms);

            return [
                'question' => $question,
                'cluster' => $cluster,
                'priority' => $priority,
                'suggested_is_branded' => $isBranded,
                'suggested_brand_type' => $isBranded ? 'branded' : 'unbranded',
                'suggested_intent_tier' => $this->inferIntentTier($question, (string) ($cluster ?? '')),
            ];
        }, $suggestions);
    }

    /**
     * @return list<string>
     */
    public function brandTerms(Project $project): array
    {
        $terms = [];
        $primary = trim((string) ($project->brand_name ?? ''));
        if ($primary !== '') {
            $terms[] = $primary;
        }
        $aliases = data_get($project->settings, 'brand_aliases', []);
        if (is_array($aliases)) {
            foreach ($aliases as $alias) {
                if (is_string($alias) && trim($alias) !== '') {
                    $terms[] = trim($alias);
                }
            }
        }

        return array_values(array_unique($terms));
    }

    /**
     * @param  array<int, mixed>  $rawItems
     * @param  array<string, AiVisibilityQuestionSetItem>  $previousByQuestion
     * @return list<array{
     *   sort_order: int,
     *   item_key: string,
     *   question: string,
     *   is_branded: bool,
     *   intent_tier: string,
     *   priority: string,
     *   source_cluster: ?string
     * }>
     */
    private function normalizeItems(array $rawItems, array $previousByQuestion): array
    {
        $maxQuestions = $this->config->maxCohortQuestions();
        if ($rawItems === [] || count($rawItems) > $maxQuestions) {
            throw ValidationException::withMessages([
                'items' => '固定问集需包含 1 至 '.$maxQuestions.' 条核心问题。',
            ]);
        }

        $normalized = [];
        $seenQuestions = [];
        $usedKeys = [];

        foreach (array_values($rawItems) as $index => $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages([
                    "items.$index" => '问项格式无效。',
                ]);
            }

            $question = trim((string) ($raw['question'] ?? ''));
            if ($question === '') {
                throw ValidationException::withMessages([
                    "items.$index.question" => '问题内容不能为空。',
                ]);
            }
            if (mb_strlen($question) > 500) {
                throw ValidationException::withMessages([
                    "items.$index.question" => '单条问题不能超过 500 个字符。',
                ]);
            }
            if (isset($seenQuestions[$question])) {
                throw ValidationException::withMessages([
                    "items.$index.question" => '同一固定问集中不能包含重复问题。',
                ]);
            }
            $seenQuestions[$question] = true;

            $isBranded = $this->resolveIsBranded($raw, $index);
            $intentTier = strtolower(trim((string) ($raw['intent_tier'] ?? '')));
            if (! in_array($intentTier, AiVisibilityQuestionSetItem::INTENT_TIERS, true)) {
                throw ValidationException::withMessages([
                    "items.$index.intent_tier" => '意图分层必须为 research、comparison 或 purchase。',
                ]);
            }

            $priority = strtoupper(trim((string) ($raw['priority'] ?? 'P1')));
            if ($priority === '') {
                $priority = 'P1';
            }
            if (! in_array($priority, AiVisibilityQuestionSetItem::PRIORITIES, true)) {
                throw ValidationException::withMessages([
                    "items.$index.priority" => '优先级必须为 P0、P1 或 P2。',
                ]);
            }

            $requestedKey = isset($raw['item_key']) ? trim((string) $raw['item_key']) : '';
            if ($requestedKey !== '') {
                if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $requestedKey) !== 1) {
                    throw ValidationException::withMessages([
                        "items.$index.item_key" => 'item_key 仅支持字母、数字、下划线与短横线（最长 64 字符）。',
                    ]);
                }
                if (isset($usedKeys[$requestedKey])) {
                    throw ValidationException::withMessages([
                        "items.$index.item_key" => '同一版本内 item_key 不能重复。',
                    ]);
                }
                $itemKey = $requestedKey;
            } elseif (isset($previousByQuestion[$question]) && ! isset($usedKeys[$previousByQuestion[$question]->item_key])) {
                $itemKey = $previousByQuestion[$question]->item_key;
            } else {
                do {
                    $itemKey = 'q_'.bin2hex(random_bytes(6));
                } while (isset($usedKeys[$itemKey]));
            }
            $usedKeys[$itemKey] = true;

            $normalized[] = [
                'sort_order' => $index,
                'item_key' => $itemKey,
                'question' => $question,
                'is_branded' => $isBranded,
                'intent_tier' => $intentTier,
                'priority' => $priority,
                'source_cluster' => $this->cleanNullableString($raw['source_cluster'] ?? ($raw['cluster'] ?? null), 120),
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function resolveIsBranded(array $raw, int $index): bool
    {
        $hasBool = array_key_exists('is_branded', $raw) && $raw['is_branded'] !== null && $raw['is_branded'] !== '';
        $hasType = array_key_exists('brand_type', $raw) && $raw['brand_type'] !== null && $raw['brand_type'] !== '';

        if (! $hasBool && ! $hasType) {
            throw ValidationException::withMessages([
                "items.$index.is_branded" => '必须明确标注问题是否含品牌提示词（branded / unbranded）。',
            ]);
        }

        $fromBool = null;
        if ($hasBool) {
            $parsed = filter_var($raw['is_branded'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($parsed === null) {
                throw ValidationException::withMessages([
                    "items.$index.is_branded" => 'is_branded 必须为布尔值。',
                ]);
            }
            $fromBool = $parsed;
        }

        $fromType = null;
        if ($hasType) {
            $brandType = strtolower(trim((string) $raw['brand_type']));
            if (! in_array($brandType, AiVisibilityQuestionSetItem::BRAND_TYPES, true)) {
                throw ValidationException::withMessages([
                    "items.$index.brand_type" => 'brand_type 必须为 branded 或 unbranded。',
                ]);
            }
            $fromType = $brandType === 'branded';
        }

        if ($fromBool !== null && $fromType !== null && $fromBool !== $fromType) {
            throw ValidationException::withMessages([
                "items.$index.brand_type" => 'is_branded 与 brand_type 取值冲突。',
            ]);
        }

        return $fromBool ?? $fromType;
    }

    private function normalizeLocale(mixed $raw): string
    {
        $locale = trim((string) ($raw ?? ''));
        if ($locale === '') {
            return AiVisibilityQuestionSet::DEFAULT_LOCALE;
        }
        if (preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,2}$/', $locale) !== 1) {
            throw ValidationException::withMessages([
                'locale' => '语言/地区标识格式无效（示例：zh-CN、en-US）。',
            ]);
        }

        return $locale;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function computeContentHash(string $locale, array $items): string
    {
        $canonical = [
            'locale' => $locale,
            'items' => array_map(static fn (array $item): array => [
                'sort_order' => $item['sort_order'],
                'item_key' => $item['item_key'],
                'question' => $item['question'],
                'is_branded' => $item['is_branded'],
                'intent_tier' => $item['intent_tier'],
                'priority' => $item['priority'],
            ], $items),
        ];

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function insertVersionItems(
        Project $project,
        AiVisibilityQuestionSet $questionSet,
        AiVisibilityQuestionSetVersion $version,
        array $items,
    ): void {
        foreach ($items as $item) {
            AiVisibilityQuestionSetItem::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'question_set_id' => $questionSet->id,
                'question_set_version_id' => $version->id,
                'sort_order' => $item['sort_order'],
                'item_key' => $item['item_key'],
                'question' => $item['question'],
                'is_branded' => $item['is_branded'],
                'intent_tier' => $item['intent_tier'],
                'priority' => $item['priority'],
                'source_cluster' => $item['source_cluster'],
            ]);
        }
    }

    /**
     * @param  array<string, AiVisibilityQuestionSetItem>  $previousByKey
     * @param  list<array<string, mixed>>  $nextItems
     */
    private function describeDiff(
        AiVisibilityQuestionSetVersion $previousVersion,
        array $previousByKey,
        string $nextLocale,
        array $nextItems,
        int $nextVersionNumber,
    ): string {
        $added = 0;
        $modified = 0;
        $seenKeys = [];

        foreach ($nextItems as $item) {
            $key = $item['item_key'];
            $seenKeys[$key] = true;
            if (! isset($previousByKey[$key])) {
                $added++;

                continue;
            }
            $prev = $previousByKey[$key];
            if (
                $prev->question !== $item['question']
                || (bool) $prev->is_branded !== $item['is_branded']
                || $prev->intent_tier !== $item['intent_tier']
                || $prev->priority !== $item['priority']
                || (int) $prev->sort_order !== $item['sort_order']
            ) {
                $modified++;
            }
        }

        $removed = 0;
        foreach ($previousByKey as $oldKey => $_) {
            if (! isset($seenKeys[$oldKey])) {
                $removed++;
            }
        }

        $parts = [];
        if ($previousVersion->locale !== $nextLocale) {
            $parts[] = '语言 '.$previousVersion->locale.' → '.$nextLocale;
        }
        if ($added > 0) {
            $parts[] = '新增 '.$added.' 题';
        }
        if ($modified > 0) {
            $parts[] = '调整 '.$modified.' 题';
        }
        if ($removed > 0) {
            $parts[] = '移除 '.$removed.' 题';
        }

        return '升至 v'.$nextVersionNumber.'（'.($parts !== [] ? implode('、', $parts) : '问集调整').'）';
    }

    /**
     * @param  list<string>  $terms
     */
    private function containsAnyTerm(string $text, array $terms): bool
    {
        foreach ($terms as $term) {
            if ($term !== '' && mb_stripos($text, $term) !== false) {
                return true;
            }
        }

        return false;
    }

    private function extractExecutionMarkdown(array $output): string
    {
        foreach (['markdown', 'content', 'report', 'text', 'raw_text'] as $key) {
            if (is_string($output[$key] ?? null) && trim($output[$key]) !== '') {
                return $output[$key];
            }
        }
        $structuredMd = data_get($output, 'structured.markdown');
        if (is_string($structuredMd) && trim($structuredMd) !== '') {
            return $structuredMd;
        }

        return '';
    }

    /**
     * @return list<array{source_question_id: ?string, question: string, cluster: ?string, intent_type: string, priority: string}>
     */
    private function parseIntentQuestionsFromMarkdown(string $markdown): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $markdown);
        $lines = explode("\n", $normalized);
        $currentCluster = null;
        $entries = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            if (preg_match('/^#{1,6}\s+(.+)$/u', $trimmed, $headingMatch) === 1) {
                $cleanHeading = trim(preg_replace('/[*_`~]/u', '', $headingMatch[1]) ?? $headingMatch[1]);
                if ($cleanHeading !== '' && mb_strlen($cleanHeading, 'UTF-8') <= 80) {
                    $currentCluster = $cleanHeading;
                }
                continue;
            }

            $qId = null;
            $question = null;
            $priority = 'P1';

            // 表格行：| Q001 | 问题文本 | P0 |
            if (str_starts_with($trimmed, '|') && preg_match('/^\|\s*\*{0,2}(Q\d{1,4})\*{0,2}\s*\|(.+)$/iu', $trimmed, $tableMatch) === 1) {
                $qId = strtoupper($tableMatch[1]);
                $cells = array_map(
                    static fn (string $c): string => trim(preg_replace('/[*_`~]/u', '', $c) ?? $c),
                    explode('|', rtrim($tableMatch[2], '|')),
                );
                foreach ($cells as $cell) {
                    if ($cell === '' || preg_match('/^:?-{2,}:?$/', $cell) === 1) {
                        continue;
                    }
                    if (in_array(strtoupper($cell), AiVisibilityQuestionSetItem::PRIORITIES, true)) {
                        $priority = strtoupper($cell);
                        continue;
                    }
                    if ($question === null && mb_strlen($cell, 'UTF-8') >= 4) {
                        $question = $cell;
                    }
                }
            } elseif (preg_match('/^(?:[-*•]|\d+[.)、．])?\s*\*{0,2}(Q\d{1,4})\*{0,2}\s*[：:\-—·]\s*(.+)$/iu', $trimmed, $listMatch) === 1) {
                // 列表/段落行：- **Q002**：问题文本  或  3. Q003：问题文本
                $qId = strtoupper($listMatch[1]);
                $candidate = trim(preg_replace('/[*_`~]/u', '', $listMatch[2]) ?? $listMatch[2]);
                if (preg_match('/[（(\s]*(P[012])[）)\s]*$/i', $candidate, $prioMatch) === 1) {
                    $priority = strtoupper($prioMatch[1]);
                    $candidate = trim(preg_replace('/[（(\s]*P[012][）)\s]*$/i', '', $candidate) ?? $candidate);
                }
                if (mb_strlen($candidate, 'UTF-8') >= 4) {
                    $question = $candidate;
                }
            }

            if ($qId !== null && $question !== null) {
                $entries[] = [
                    'source_question_id' => $qId,
                    'question' => $question,
                    'cluster' => $currentCluster,
                    'intent_type' => '',
                    'priority' => $priority,
                ];
            }
        }

        return $entries;
    }

    private function resolveIntentTierHint(string $question, string $cluster, string $rawIntentType): string
    {
        $v = mb_strtolower(trim($rawIntentType), 'UTF-8');
        if ($v !== '') {
            if (in_array($v, ['comparison', 'compare', '对比', '方案对比', '竞品对比', '评测'], true) || str_contains($v, '对比')) {
                return AiVisibilityQuestionSetItem::INTENT_COMPARISON;
            }
            if (in_array($v, ['purchase', 'buy', 'decision', '购买', '购买决策', '决策', '转化', '选型购买'], true) || str_contains($v, '购买') || str_contains($v, '决策')) {
                return AiVisibilityQuestionSetItem::INTENT_PURCHASE;
            }
            if (in_array($v, ['research', 'awareness', '认知', '研究', '研究认知', '科普'], true)) {
                return AiVisibilityQuestionSetItem::INTENT_RESEARCH;
            }
        }

        return $this->inferIntentTier($question, $cluster);
    }

    private function inferIntentTier(string $question, string $cluster): string
    {
        $combined = $question.' '.$cluster;
        if (preg_match('/对比|相比|还是|区别|差异|优缺点|哪家好|vs/iu', $combined) === 1) {
            return AiVisibilityQuestionSetItem::INTENT_COMPARISON;
        }
        if (preg_match('/推荐|多少钱|报价|价格|费用|收费|怎么选|选购|值得买|服务商|供应商|合作|购买/iu', $combined) === 1) {
            return AiVisibilityQuestionSetItem::INTENT_PURCHASE;
        }

        return AiVisibilityQuestionSetItem::INTENT_RESEARCH;
    }

    private function cleanNullableString(mixed $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, $maxLength);
    }
}
