<?php

namespace App\Services\Geo\PublicationCheck;

use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Project;
use App\Models\ProjectPublicationCheck;
use App\Services\Geo\AiVisibility\AiVisibilityEntityConfigService;
use App\Services\Geo\AiVisibility\ProjectSourceRuleService;
use App\Services\Geo\AiVisibility\ThirdPartySourceClassifier;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;

/**
 * 官号与垂媒发稿回链追踪服务（零模型调用、确定性 URL 精确匹配）。
 *
 * 诚实边界：
 *  1. 严格仅追踪本项目已公开发布且具备合法 http(s) URL 的文章记录（复用 GEO-08 listTargets 口径，
 *     草稿、未完成发布、无公开 URL 一律排除，绝不伪造“已发布”或“已引用”）；
 *  2. 仅统计本项目已入库且未归档的已完成 AI 可见性监测运行（严格按 tenant_id + project_id 双重隔离）；
 *  3. 严格区分「正文精确引用（exact_answer_cited）」「检索精确命中（exact_retrieval_cited）」
 *     与「仅同域名出现、本篇未命中（domain_only_seen）」，绝不把同域名其他页面的命中冒充为本篇发稿回链；
 *  4. 仅当存在合法发布时间且首次引用时间不早于发布时间时计算 `days_to_first_citation`，绝不输出负数或估算值。
 */
final class PublicationCitationTrackerService
{
    private const MAX_VISIBILITY_RUNS_SCAN = 2000;

    private const MAX_MATCHED_QUESTIONS_PER_PUB = 8;

    public const STATUS_EXACT_ANSWER_CITED = 'exact_answer_cited';

    public const STATUS_EXACT_RETRIEVAL_CITED = 'exact_retrieval_cited';

    public const STATUS_DOMAIN_ONLY_SEEN = 'domain_only_seen';

    public const STATUS_NOT_YET_CITED = 'not_yet_cited';

    public const STATUS_NO_VISIBILITY_RUNS = 'no_visibility_runs';

    public const FUNNEL_ANSWER_CITED = 'answer_cited';

    public const FUNNEL_RETRIEVAL_ONLY = 'retrieval_only';

    public const FUNNEL_PENDING_INDEX = 'pending_index';

    public const FUNNEL_CRAWL_BLOCKED = 'crawl_blocked';

    public const NON_CAUSAL_DISCLAIMER = '同固定问集发稿前后对照仅反映样本相关性变化，受引擎检索波动与外部因素影响，不构成直接因果证明。';

    public function __construct(
        private readonly PublicationDriftCheckService $driftCheckService,
        private readonly AiVisibilityEntityConfigService $entityConfigService,
        private readonly ThirdPartySourceClassifier $sourceClassifier = new ThirdPartySourceClassifier,
        private readonly ProjectSourceRuleService $sourceRuleService = new ProjectSourceRuleService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summarizeBacklinks(Project $project): array
    {
        $this->assertTenantOwnership($project);

        $targetsData = $this->driftCheckService->listTargets($project);
        $targets = is_array($targetsData['targets'] ?? null) ? $targetsData['targets'] : [];
        $excludedDraftCount = (int) ($targetsData['excluded_draft_count'] ?? 0);

        $entityConfig = $this->entityConfigService->resolve($project);
        $customSourceRules = $this->sourceRuleService->rulesForClassifier($project);
        $brandTerms = array_values(array_unique(array_filter([
            trim((string) ($entityConfig['brand_name'] ?? '')),
            ...(is_array($entityConfig['brand_aliases'] ?? null) ? $entityConfig['brand_aliases'] : []),
        ], static fn (mixed $t): bool => is_string($t) && trim($t) !== '')));
        $brandDomains = array_values(array_unique(array_filter(array_map(
            fn ($d): string => $this->sourceClassifier->normalizeHost((string) $d),
            is_array($entityConfig['brand_domains'] ?? null) ? $entityConfig['brand_domains'] : [],
        ))));

        $runs = AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereNull('archived_at')
            ->where('status', AiVisibilityRun::STATUS_COMPLETED)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::MAX_VISIBILITY_RUNS_SCAN)
            ->get([
                'id',
                'batch_id',
                'comparison_group_id',
                'question_set_version_id',
                'provider',
                'model',
                'question',
                'answer_text',
                'metadata',
                'completed_at',
                'created_at',
            ]);

        $runIds = $runs->pluck('id')->all();
        $sourcesByRun = $runIds !== []
            ? AiVisibilitySource::query()
                ->where('tenant_id', $project->tenant_id)
                ->whereIn('run_id', $runIds)
                ->orderBy('rank')
                ->orderBy('id')
                ->get(['id', 'run_id', 'url', 'domain', 'title', 'site_name'])
                ->groupBy('run_id')
            : collect();

        // 按规范化 URL、规范化 Host 及固定问集批次建立确定性倒排索引（按 run 去重）。
        $urlIndex = [];
        $hostIndex = [];
        $versionBatches = [];

        foreach ($runs as $run) {
            $runId = (int) $run->id;
            $observedCarbon = $run->completed_at ?? $run->created_at;
            $observedAt = $observedCarbon?->toIso8601String();
            $engineLabel = $this->resolveEngineLabel($run);

            $retrievalNormUrls = [];
            $retrievalHosts = [];
            foreach ($sourcesByRun->get($runId, collect()) as $src) {
                $norm = $this->sourceClassifier->normalizeUrlForMatching((string) $src->url);
                if ($norm !== null) {
                    $retrievalNormUrls[$norm] = true;
                }
                $h = $this->extractHost((string) $src->url, (string) ($src->domain ?? ''));
                if ($h !== '') {
                    $retrievalHosts[$h] = true;
                }
            }

            $answerNormUrls = [];
            $answerHosts = [];
            foreach ($this->extractExplicitAnswerUrls($run) as $rawAnswerUrl) {
                $norm = $this->sourceClassifier->normalizeUrlForMatching($rawAnswerUrl);
                if ($norm !== null) {
                    $answerNormUrls[$norm] = true;
                }
                $h = $this->extractHost($rawAnswerUrl, '');
                if ($h !== '') {
                    $answerHosts[$h] = true;
                }
            }

            $allNormUrls = array_unique([...array_keys($retrievalNormUrls), ...array_keys($answerNormUrls)]);
            foreach ($allNormUrls as $normUrl) {
                $inAnswer = isset($answerNormUrls[$normUrl]);
                $inRetrieval = isset($retrievalNormUrls[$normUrl]);
                $urlIndex[$normUrl][] = [
                    'run_id' => $runId,
                    'question' => (string) $run->question,
                    'provider' => (string) ($run->provider ?? ''),
                    'model' => (string) ($run->model ?? ''),
                    'engine_label' => $engineLabel,
                    'in_answer_citation' => $inAnswer,
                    'in_retrieval_source' => $inRetrieval,
                    'match_type' => $inAnswer ? 'answer_citation' : 'retrieval_source',
                    'observed_at' => $observedAt,
                ];
            }

            foreach (array_keys($retrievalHosts) as $host) {
                $hostIndex[$host]['retrieval_run_count'] = ($hostIndex[$host]['retrieval_run_count'] ?? 0) + 1;
            }
            foreach (array_keys($answerHosts) as $host) {
                $hostIndex[$host]['answer_citation_run_count'] = ($hostIndex[$host]['answer_citation_run_count'] ?? 0) + 1;
            }

            if ($run->question_set_version_id !== null && $observedCarbon !== null) {
                $verId = (int) $run->question_set_version_id;
                $grpKey = (string) ($run->comparison_group_id ?: $run->batch_id ?: ('run-'.$runId));
                if (! isset($versionBatches[$verId][$grpKey])) {
                    $versionBatches[$verId][$grpKey] = [
                        'group_key' => $grpKey,
                        'batch_at' => CarbonImmutable::parse($observedCarbon->toIso8601String()),
                        'qualified_runs_count' => 0,
                        'brand_mentioned_runs_count' => 0,
                        'exact_norm_urls' => [],
                        'hosts' => [],
                    ];
                }
                $obsImm = CarbonImmutable::parse($observedCarbon->toIso8601String());
                if ($obsImm->greaterThan($versionBatches[$verId][$grpKey]['batch_at'])) {
                    $versionBatches[$verId][$grpKey]['batch_at'] = $obsImm;
                }
                $answerText = trim((string) ($run->answer_text ?? ''));
                if ($answerText !== '') {
                    $versionBatches[$verId][$grpKey]['qualified_runs_count']++;
                    if ($brandTerms !== []) {
                        foreach ($brandTerms as $term) {
                            if (mb_stripos($answerText, $term, 0, 'UTF-8') !== false) {
                                $versionBatches[$verId][$grpKey]['brand_mentioned_runs_count']++;
                                break;
                            }
                        }
                    }
                }
                foreach ($allNormUrls as $normUrl) {
                    $versionBatches[$verId][$grpKey]['exact_norm_urls'][$normUrl] = ($versionBatches[$verId][$grpKey]['exact_norm_urls'][$normUrl] ?? 0) + 1;
                }
                $allHosts = array_unique([...array_keys($retrievalHosts), ...array_keys($answerHosts)]);
                foreach ($allHosts as $h) {
                    $versionBatches[$verId][$grpKey]['hosts'][$h] = ($versionBatches[$verId][$grpKey]['hosts'][$h] ?? 0) + 1;
                }
            }
        }

        $runsScanned = $runs->count();
        $items = [];
        $categorySummary = [];

        $exactCitedCount = 0;
        $exactAnswerCitedCount = 0;
        $exactRetrievalOnlyCount = 0;
        $domainOnlyCount = 0;
        $notYetCitedCount = 0;
        $funnelAnswerCited = 0;
        $funnelRetrievalOnly = 0;
        $funnelPendingIndex = 0;
        $funnelCrawlBlocked = 0;
        $beforeAfterComparableCount = 0;
        $beforeAfterImprovedExactCount = 0;

        foreach ($targets as $target) {
            $url = (string) ($target['url'] ?? '');
            $normUrl = $this->sourceClassifier->normalizeUrlForMatching($url);
            $host = $this->extractHost($url, '');
            $ownership = $this->isBrandHost($host, $brandDomains) ? 'brand' : 'third_party';
            $classified = $this->sourceClassifier->classify($host, $ownership, null, $customSourceRules);

            $exactMatches = ($normUrl !== null && isset($urlIndex[$normUrl])) ? $urlIndex[$normUrl] : [];
            $answerCount = 0;
            $retrievalCount = 0;
            $enginesMap = [];
            $firstCitedAt = null;
            $lastCitedAt = null;

            foreach ($exactMatches as $m) {
                if ($m['in_answer_citation']) {
                    $answerCount++;
                }
                if ($m['in_retrieval_source']) {
                    $retrievalCount++;
                }
                if ($m['engine_label'] !== '') {
                    $enginesMap[$m['engine_label']] = true;
                }
                if (is_string($m['observed_at']) && $m['observed_at'] !== '') {
                    if ($firstCitedAt === null || $m['observed_at'] < $firstCitedAt) {
                        $firstCitedAt = $m['observed_at'];
                    }
                    if ($lastCitedAt === null || $m['observed_at'] > $lastCitedAt) {
                        $lastCitedAt = $m['observed_at'];
                    }
                }
            }

            $totalMatchedRuns = count($exactMatches);
            $domainRetrievalRuns = (int) ($hostIndex[$host]['retrieval_run_count'] ?? 0);
            $domainAnswerRuns = (int) ($hostIndex[$host]['answer_citation_run_count'] ?? 0);

            if ($answerCount > 0) {
                $status = self::STATUS_EXACT_ANSWER_CITED;
                $exactCitedCount++;
                $exactAnswerCitedCount++;
            } elseif ($retrievalCount > 0) {
                $status = self::STATUS_EXACT_RETRIEVAL_CITED;
                $exactCitedCount++;
                $exactRetrievalOnlyCount++;
            } elseif ($runsScanned === 0) {
                $status = self::STATUS_NO_VISIBILITY_RUNS;
                $notYetCitedCount++;
            } elseif ($domainRetrievalRuns > 0 || $domainAnswerRuns > 0) {
                $status = self::STATUS_DOMAIN_ONLY_SEEN;
                $domainOnlyCount++;
                $notYetCitedCount++;
            } else {
                $status = self::STATUS_NOT_YET_CITED;
                $notYetCitedCount++;
            }

            $publishedAtIso = is_string($target['published_at'] ?? null) ? $target['published_at'] : null;
            $daysToFirstCitation = $this->computeDaysBetween($publishedAtIso, $firstCitedAt);

            // 最近命中的问题排在前面（最多保留 8 条避免返回过大）
            $recentMatches = array_slice(array_reverse($exactMatches), 0, self::MAX_MATCHED_QUESTIONS_PER_PUB);

            $catKey = $classified['category_key'];
            if (! isset($categorySummary[$catKey])) {
                $categorySummary[$catKey] = [
                    'category_key' => $catKey,
                    'category_label' => $classified['category_label'],
                    'is_third_party' => $classified['is_third_party'],
                    'published_count' => 0,
                    'exact_cited_count' => 0,
                    'exact_answer_cited_count' => 0,
                ];
            }
            $categorySummary[$catKey]['published_count']++;
            if ($totalMatchedRuns > 0) {
                $categorySummary[$catKey]['exact_cited_count']++;
            }
            if ($answerCount > 0) {
                $categorySummary[$catKey]['exact_answer_cited_count']++;
            }

            $latestCheck = is_array($target['latest_check'] ?? null) ? $target['latest_check'] : null;
            $latestCheckStatus = (string) ($latestCheck['check_status'] ?? '');
            $isCrawlBlocked = in_array($latestCheckStatus, [
                ProjectPublicationCheck::STATUS_UNVERIFIABLE_BLOCKED,
                ProjectPublicationCheck::STATUS_MISSING_OR_ERROR,
            ], true);

            if ($status === self::STATUS_EXACT_ANSWER_CITED) {
                $funnelStage = self::FUNNEL_ANSWER_CITED;
                $funnelAnswerCited++;
            } elseif ($status === self::STATUS_EXACT_RETRIEVAL_CITED) {
                $funnelStage = self::FUNNEL_RETRIEVAL_ONLY;
                $funnelRetrievalOnly++;
            } elseif ($isCrawlBlocked) {
                $funnelStage = self::FUNNEL_CRAWL_BLOCKED;
                $funnelCrawlBlocked++;
            } else {
                $funnelStage = self::FUNNEL_PENDING_INDEX;
                $funnelPendingIndex++;
            }

            $beforeAfter = $this->buildBeforeAfterComparison(
                versionBatches: $versionBatches,
                publishedAtIso: $publishedAtIso,
                normUrl: $normUrl,
                host: $host,
                hasBrandTerms: $brandTerms !== [],
            );
            if ($beforeAfter['comparable'] === true) {
                $beforeAfterComparableCount++;
                if ((int) ($beforeAfter['delta_exact_url_runs'] ?? 0) > 0) {
                    $beforeAfterImprovedExactCount++;
                }
            }

            $items[] = [
                'source_type' => $target['source_type'],
                'source_id' => (int) $target['source_id'],
                'source_label' => (string) ($target['source_label'] ?? ''),
                'article_id' => $target['article_id'] ?? null,
                'article_title' => $target['article_title'] ?? null,
                'article_version' => $target['article_version'] ?? null,
                'url' => $url,
                'host' => $host,
                'platform_category' => $catKey,
                'platform_category_label' => $classified['category_label'],
                'platform_label' => $classified['platform_label'],
                'published_at' => $publishedAtIso,
                'attribution_status' => $status,
                'attribution_status_label' => self::statusLabel($status),
                'funnel_stage' => $funnelStage,
                'funnel_stage_label' => self::funnelStageLabel($funnelStage),
                'answer_citation_run_count' => $answerCount,
                'retrieval_run_count' => $retrievalCount,
                'total_matched_run_count' => $totalMatchedRuns,
                'domain_only_run_count' => $totalMatchedRuns === 0 ? ($domainRetrievalRuns + $domainAnswerRuns) : 0,
                'cited_engines' => array_keys($enginesMap),
                'first_cited_at' => $firstCitedAt,
                'last_cited_at' => $lastCitedAt,
                'days_to_first_citation' => $daysToFirstCitation,
                'cited_questions' => $recentMatches,
                'before_after' => $beforeAfter,
                'latest_check' => $latestCheck,
            ];
        }

        usort($items, static function (array $a, array $b): int {
            $rank = static fn (string $st): int => match ($st) {
                self::STATUS_EXACT_ANSWER_CITED => 1,
                self::STATUS_EXACT_RETRIEVAL_CITED => 2,
                self::STATUS_DOMAIN_ONLY_SEEN => 3,
                self::STATUS_NOT_YET_CITED => 4,
                default => 5,
            };
            $rA = $rank($a['attribution_status']);
            $rB = $rank($b['attribution_status']);
            if ($rA !== $rB) {
                return $rA <=> $rB;
            }
            if ($a['total_matched_run_count'] !== $b['total_matched_run_count']) {
                return $b['total_matched_run_count'] <=> $a['total_matched_run_count'];
            }

            return strcmp((string) ($b['published_at'] ?? ''), (string) ($a['published_at'] ?? ''));
        });

        $byCategory = array_values($categorySummary);
        usort($byCategory, static function (array $a, array $b): int {
            if ($a['published_count'] !== $b['published_count']) {
                return $b['published_count'] <=> $a['published_count'];
            }

            return ThirdPartySourceClassifier::categoryOrder($a['category_key']) <=> ThirdPartySourceClassifier::categoryOrder($b['category_key']);
        });

        $publishedCount = count($items);

        return [
            'project_id' => (int) $project->id,
            'summary' => [
                'published_url_count' => $publishedCount,
                'excluded_draft_count' => $excludedDraftCount,
                'visibility_runs_scanned' => $runsScanned,
                'exact_cited_count' => $exactCitedCount,
                'exact_answer_cited_count' => $exactAnswerCitedCount,
                'exact_retrieval_only_count' => $exactRetrievalOnlyCount,
                'domain_only_seen_count' => $domainOnlyCount,
                'not_yet_cited_count' => $notYetCitedCount,
                'exact_citation_rate' => ($publishedCount > 0 && $runsScanned > 0)
                    ? round($exactCitedCount / $publishedCount, 4)
                    : null,
                'funnel' => [
                    'answer_cited_count' => $funnelAnswerCited,
                    'retrieval_only_count' => $funnelRetrievalOnly,
                    'pending_index_count' => $funnelPendingIndex,
                    'crawl_blocked_count' => $funnelCrawlBlocked,
                ],
                'before_after_summary' => [
                    'comparable_items_count' => $beforeAfterComparableCount,
                    'improved_exact_url_count' => $beforeAfterImprovedExactCount,
                    'non_causal_disclaimer' => self::NON_CAUSAL_DISCLAIMER,
                ],
            ],
            'by_platform_category' => $byCategory,
            'items' => $items,
            'disclaimers' => [
                'zero_model_calls' => '发稿回链追踪全程 0 次模型调用，仅按本项目已保存 AI 监测样本执行确定性 URL 精确匹配。',
                'draft_boundary' => '仅纳入已公开发布且具备合法公开 http(s) URL 的官号/垂媒/官网发文记录，草稿箱与未完成发布绝不计入。',
                'attribution_boundary' => '「正文精确引用」与「检索精确命中」均要求完整文章链接匹配（仅剥离 utm/spm 等分享追踪参数）；同域名其他文章命中单列为「仅同域名出现」，绝不冒充本篇发稿被引用。',
            ],
        ];
    }

    /**
     * 基于公开链接发布时间，严格限定同一 question_set_version_id 寻找「发稿前最近一期」与「发稿后最新一期」对照。
     * 任一侧缺失时诚实标为 comparable=false，绝不跨问集混算或伪造基线。
     *
     * @param  array<int, array<string, array<string, mixed>>>  $versionBatches
     * @return array<string, mixed>
     */
    private function buildBeforeAfterComparison(
        array $versionBatches,
        ?string $publishedAtIso,
        ?string $normUrl,
        string $host,
        bool $hasBrandTerms,
    ): array {
        if ($publishedAtIso === null || trim($publishedAtIso) === '') {
            return [
                'comparable' => false,
                'reason' => 'missing_published_at',
                'question_set_version_id' => null,
                'before' => null,
                'after' => null,
                'delta_exact_url_runs' => null,
                'delta_domain_runs' => null,
                'delta_brand_mention_rate' => null,
                'non_causal_disclaimer' => self::NON_CAUSAL_DISCLAIMER,
            ];
        }

        try {
            $pubAt = CarbonImmutable::parse($publishedAtIso);
        } catch (\Throwable) {
            return [
                'comparable' => false,
                'reason' => 'invalid_published_at',
                'question_set_version_id' => null,
                'before' => null,
                'after' => null,
                'delta_exact_url_runs' => null,
                'delta_domain_runs' => null,
                'delta_brand_mention_rate' => null,
                'non_causal_disclaimer' => self::NON_CAUSAL_DISCLAIMER,
            ];
        }

        $bestPair = null;
        foreach ($versionBatches as $versionId => $groups) {
            $latestBefore = null;
            $latestAfter = null;
            foreach ($groups as $grp) {
                /** @var CarbonImmutable $batchAt */
                $batchAt = $grp['batch_at'];
                if ($batchAt->lessThan($pubAt)) {
                    if ($latestBefore === null || $batchAt->greaterThan($latestBefore['batch_at'])) {
                        $latestBefore = $grp;
                    }
                } else {
                    if ($latestAfter === null || $batchAt->greaterThan($latestAfter['batch_at'])) {
                        $latestAfter = $grp;
                    }
                }
            }
            if ($latestBefore !== null && $latestAfter !== null) {
                if ($bestPair === null || $latestAfter['batch_at']->greaterThan($bestPair['after']['batch_at'])) {
                    $bestPair = [
                        'version_id' => (int) $versionId,
                        'before' => $latestBefore,
                        'after' => $latestAfter,
                    ];
                }
            }
        }

        if ($bestPair === null) {
            return [
                'comparable' => false,
                'reason' => 'missing_same_version_before_and_after_batches',
                'question_set_version_id' => null,
                'before' => null,
                'after' => null,
                'delta_exact_url_runs' => null,
                'delta_domain_runs' => null,
                'delta_brand_mention_rate' => null,
                'non_causal_disclaimer' => self::NON_CAUSAL_DISCLAIMER,
            ];
        }

        $packPoint = static function (array $grp) use ($normUrl, $host, $hasBrandTerms): array {
            $qual = (int) $grp['qualified_runs_count'];
            $mentioned = (int) $grp['brand_mentioned_runs_count'];
            $exactRuns = $normUrl !== null ? (int) ($grp['exact_norm_urls'][$normUrl] ?? 0) : 0;
            $domainRuns = $host !== '' ? (int) ($grp['hosts'][$host] ?? 0) : 0;

            return [
                'batch_at' => $grp['batch_at']->toIso8601String(),
                'qualified_runs_count' => $qual,
                'exact_url_runs_count' => $exactRuns,
                'domain_runs_count' => $domainRuns,
                'brand_mention_rate' => ($hasBrandTerms && $qual > 0) ? round($mentioned / $qual, 4) : null,
            ];
        };

        $beforePoint = $packPoint($bestPair['before']);
        $afterPoint = $packPoint($bestPair['after']);

        return [
            'comparable' => true,
            'reason' => null,
            'question_set_version_id' => $bestPair['version_id'],
            'before' => $beforePoint,
            'after' => $afterPoint,
            'delta_exact_url_runs' => $afterPoint['exact_url_runs_count'] - $beforePoint['exact_url_runs_count'],
            'delta_domain_runs' => $afterPoint['domain_runs_count'] - $beforePoint['domain_runs_count'],
            'delta_brand_mention_rate' => ($beforePoint['brand_mention_rate'] !== null && $afterPoint['brand_mention_rate'] !== null)
                ? round($afterPoint['brand_mention_rate'] - $beforePoint['brand_mention_rate'], 4)
                : null,
            'non_causal_disclaimer' => self::NON_CAUSAL_DISCLAIMER,
        ];
    }

    public static function funnelStageLabel(string $stage): string
    {
        return match ($stage) {
            self::FUNNEL_ANSWER_CITED => '正文已引用',
            self::FUNNEL_RETRIEVAL_ONLY => '检索已参考',
            self::FUNNEL_CRAWL_BLOCKED => '抓取受限待复核',
            default => '已发稿待收录',
        };
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_EXACT_ANSWER_CITED => '正文精确引用',
            self::STATUS_EXACT_RETRIEVAL_CITED => '检索精确命中',
            self::STATUS_DOMAIN_ONLY_SEEN => '仅同域名出现（本篇未命中）',
            self::STATUS_NO_VISIBILITY_RUNS => '暂无 AI 监测样本',
            default => '暂未被 AI 命中',
        };
    }

    /**
     * @return list<string>
     */
    private function extractExplicitAnswerUrls(AiVisibilityRun $run): array
    {
        $urls = [];
        $text = (string) ($run->answer_text ?? '');
        if ($text !== '' && preg_match_all('/https?:\/\/[^\s<>"\'\)\]\}，。；、！？」】）]+/u', $text, $matches) > 0) {
            foreach ($matches[0] as $raw) {
                $clean = rtrim($raw, '.,;:!?');
                if ($clean !== '') {
                    $urls[] = $clean;
                }
            }
        }

        $meta = is_array($run->metadata) ? $run->metadata : [];
        foreach (['answer_citations', 'citations'] as $key) {
            if (! is_array($meta[$key] ?? null)) {
                continue;
            }
            foreach ($meta[$key] as $cit) {
                if (is_string($cit) && str_starts_with(strtolower(trim($cit)), 'http')) {
                    $urls[] = trim($cit);
                } elseif (is_array($cit) && is_string($cit['url'] ?? null) && trim($cit['url']) !== '') {
                    $urls[] = trim($cit['url']);
                }
            }
        }

        return array_values(array_unique($urls));
    }

    private function resolveEngineLabel(AiVisibilityRun $run): string
    {
        $meta = is_array($run->metadata) ? $run->metadata : [];
        $customLabel = trim((string) ($meta['engine_label'] ?? $meta['connection_label'] ?? ''));
        if ($customLabel !== '') {
            return $customLabel;
        }

        $provider = strtolower(trim((string) ($run->provider ?? '')));

        return match ($provider) {
            'volces', 'ark', 'doubao' => '豆包',
            'dashscope', 'bailian', 'qwen' => '通义千问',
            'openai' => 'OpenAI',
            default => $provider !== '' ? $provider : (string) ($run->model ?: 'AI 监测'),
        };
    }

    private function extractHost(string $url, string $fallbackDomain): string
    {
        $parsedHost = parse_url($url, PHP_URL_HOST);
        $raw = is_string($parsedHost) && $parsedHost !== '' ? $parsedHost : $fallbackDomain;

        return $this->sourceClassifier->normalizeHost($raw);
    }

    /**
     * @param  list<string>  $brandDomains
     */
    private function isBrandHost(string $host, array $brandDomains): bool
    {
        if ($host === '' || $brandDomains === []) {
            return false;
        }
        foreach ($brandDomains as $bd) {
            if ($bd === '') {
                continue;
            }
            if ($host === $bd || str_ends_with($host, '.'.$bd)) {
                return true;
            }
        }

        return false;
    }

    private function computeDaysBetween(?string $publishedAtIso, ?string $firstCitedAtIso): ?float
    {
        if ($publishedAtIso === null || $firstCitedAtIso === null) {
            return null;
        }
        try {
            $pub = CarbonImmutable::parse($publishedAtIso);
            $cit = CarbonImmutable::parse($firstCitedAtIso);
            if ($cit->lt($pub)) {
                return null;
            }

            return round($pub->diffInSeconds($cit) / 86400, 1);
        } catch (\Throwable) {
            return null;
        }
    }

    private function assertTenantOwnership(Project $project): void
    {
        if (TenantContext::has() && (int) $project->tenant_id !== TenantContext::id()) {
            abort(404);
        }
    }
}
