<?php

namespace App\Services\Geo\FactCards;

use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\ProjectFactAuditRun;
use App\Models\ProjectFactConflict;
use App\Models\ProjectPublicationCheck;
use App\Models\ProjectSiteAudit;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/**
 * PR-2B：品牌事实卡公网穿透漏斗聚合服务（零模型调用、零外部网络请求、零数据库迁移）。
 *
 * 将本项目四阶段只读观测数据确定性对齐至同一套生效品牌事实卡集合：
 *  1. 生效品牌事实卡（已人工审批、有有效证据、未过期、已生效）
 *  2. 最新可读 GEO-04 官网技术体检（含 PR-2A 纯文本 / JSON-LD 正向存在性与图片/重脚本盲区标记）
 *  3. GEO-08 发布后公开页复核（按 source_type:source_id 去重取最新不可变快照；不可验证单列不计入缺失）
 *  4. 最新一次 GEO-05 AI 回答确定性幻觉核查批次
 */
final class BrandFactPenetrationFunnelService
{
    private const MAX_MATCHED_URLS_PER_CARD = 5;

    private const MAX_SITE_AUDITS_SCAN = 20;

    private const MAX_PUBLICATION_CHECKS_SCAN = 500;

    /**
     * @return array<string, mixed>
     */
    public function buildForProject(Project $project, ?CarbonImmutable $now = null): array
    {
        $tenantId = TenantContext::id();
        if ($tenantId === null || (int) $project->tenant_id !== $tenantId) {
            abort(404);
        }

        $checkedAt = $now ?? CarbonImmutable::now();

        // ── Stage 1: 生效品牌事实卡 ──
        $allCards = Schema::hasTable('project_brand_fact_cards')
            ? ProjectBrandFactCard::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->orderBy('id')
                ->get()
            : collect();

        $activeCards = [];
        $excludedBreakdown = [
            'draft' => 0,
            'needs_revalidation' => 0,
            'expired' => 0,
            'scheduled' => 0,
            'archived' => 0,
            'missing_evidence' => 0,
        ];

        foreach ($allCards as $card) {
            if ($card->isActiveGroundTruth($checkedAt)) {
                $activeCards[] = $card;

                continue;
            }

            if ($card->review_status === ProjectBrandFactCard::REVIEW_ARCHIVED) {
                $excludedBreakdown['archived']++;
            } elseif ($card->review_status === ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION) {
                $excludedBreakdown['needs_revalidation']++;
            } elseif ($card->review_status === ProjectBrandFactCard::REVIEW_DRAFT) {
                $excludedBreakdown['draft']++;
            } elseif (! $card->hasValidEvidence()) {
                $excludedBreakdown['missing_evidence']++;
            } elseif ($card->isExpired($checkedAt)) {
                $excludedBreakdown['expired']++;
            } elseif ($card->isNotYetEffective($checkedAt)) {
                $excludedBreakdown['scheduled']++;
            } else {
                $excludedBreakdown['draft']++;
            }
        }

        $excludedCount = array_sum($excludedBreakdown);
        $activeCount = count($activeCards);

        // ── Stage 2: 最新可读 GEO-04 官网体检 ──
        $siteAudit = $this->loadLatestSiteAuditEvidence($project);

        // ── Stage 3: GEO-08 按 source_type:source_id 去重最新不可变快照 ──
        $pubEvidence = $this->loadLatestPublicationCheckEvidence($project);

        // ── Stage 4: 最新一次 GEO-05 AI 幻觉核查批次 ──
        $aiEvidence = $this->loadLatestFactAuditEvidence($project);

        $siteStatus = $siteAudit['status'];
        $readableWithPresenceCount = $pubEvidence['readable_with_presence_count'];
        $hasPublicPresenceSource = $siteStatus === 'evaluated' || $readableWithPresenceCount > 0;
        $aiHasCheckedRuns = $aiEvidence['status'] === 'evaluated' && $aiEvidence['checked_runs_count'] > 0;

        $siteCoveredCount = 0;
        $pubCoveredCount = 0;
        $anyPublicCoveredCount = 0;
        $aiConsistentCardsCount = 0;
        $conflictCardsCount = 0;
        $cardRows = [];

        foreach ($activeCards as $card) {
            $cardId = (int) $card->id;

            // 官网状态
            $siteSurface = $siteAudit['matched_surfaces'][$cardId] ?? null;
            $siteMatched = $siteStatus === 'evaluated' && $siteSurface !== null;
            $siteConflictCount = (int) ($siteAudit['conflict_counts'][$cardId] ?? 0);
            $cardSiteStatus = match ($siteStatus) {
                'evaluated' => $siteMatched ? 'matched' : 'missing',
                'legacy_snapshot' => 'legacy_snapshot',
                default => 'not_audited',
            };

            // 已复核外链状态
            $pubMatchedCount = (int) ($pubEvidence['matched_counts'][$cardId] ?? 0);
            $pubMatched = $readableWithPresenceCount > 0 && $pubMatchedCount > 0;
            $pubDriftCount = (int) ($pubEvidence['drift_counts'][$cardId] ?? 0);
            $cardPubStatus = match (true) {
                $readableWithPresenceCount > 0 => $pubMatched ? 'matched' : 'missing',
                $pubEvidence['status'] === 'legacy_only' => 'legacy_only',
                $pubEvidence['status'] === 'unverifiable_only' => 'unverifiable_only',
                default => 'not_checked',
            };

            // AI 最新抽检状态
            $aiStats = $aiEvidence['by_card'][$cardId] ?? [
                'consistent_runs' => 0,
                'suspected_error_runs' => 0,
                'needs_verification_runs' => 0,
                'not_mentioned_runs' => 0,
                'confirmed_hallucination_runs' => 0,
            ];
            $cardAiStatus = match (true) {
                $aiEvidence['status'] !== 'evaluated' => 'not_audited',
                ! $aiHasCheckedRuns => 'no_runs',
                $aiStats['suspected_error_runs'] > 0 || $aiStats['confirmed_hallucination_runs'] > 0 => 'conflict',
                $aiStats['consistent_runs'] > 0 => 'consistent',
                $aiStats['needs_verification_runs'] > 0 => 'needs_verification',
                default => 'not_mentioned',
            };

            $hasConflict = $siteConflictCount > 0
                || $pubDriftCount > 0
                || $aiStats['suspected_error_runs'] > 0
                || $aiStats['confirmed_hallucination_runs'] > 0;
            $anyPublicMatched = $siteMatched || $pubMatched;

            if ($siteMatched) {
                $siteCoveredCount++;
            }
            if ($pubMatched) {
                $pubCoveredCount++;
            }
            if ($anyPublicMatched) {
                $anyPublicCoveredCount++;
            }
            if ($aiHasCheckedRuns && $aiStats['consistent_runs'] > 0) {
                $aiConsistentCardsCount++;
            }
            if ($hasConflict) {
                $conflictCardsCount++;
            }

            // 按严格优先级判定瓶颈
            if ($hasConflict) {
                $bottleneck = 'conflict_on_public_or_ai';
            } elseif ($hasPublicPresenceSource && ! $anyPublicMatched) {
                $bottleneck = $aiStats['consistent_runs'] > 0
                    ? 'ai_matched_without_public_evidence'
                    : 'missing_on_public_surfaces';
            } elseif ($anyPublicMatched && $aiStats['consistent_runs'] > 0) {
                $bottleneck = 'penetrated_to_ai';
            } elseif ($anyPublicMatched && $aiHasCheckedRuns && $aiStats['consistent_runs'] === 0) {
                $bottleneck = 'public_covered_ai_silent';
            } elseif (! $anyPublicMatched && $aiStats['consistent_runs'] > 0) {
                $bottleneck = 'ai_matched_without_public_evidence';
            } else {
                $bottleneck = 'pending_evidence';
            }

            $cardRows[] = [
                'id' => $cardId,
                'fact_type' => (string) $card->fact_type,
                'fact_type_label' => BrandFactCardService::factTypeLabel((string) $card->fact_type),
                'subject' => (string) $card->subject,
                'predicate' => (string) $card->predicate,
                'fact_value' => (string) $card->fact_value,
                'unit' => $card->unit,
                'evidence_tier' => (string) $card->evidence_tier,
                'version_number' => (int) $card->version_number,
                'site' => [
                    'status' => $cardSiteStatus,
                    'surface' => $siteMatched ? $siteSurface : null,
                    'conflict_count' => $siteConflictCount,
                ],
                'publications' => [
                    'status' => $cardPubStatus,
                    'matched_count' => $pubMatchedCount,
                    'readable_total' => $readableWithPresenceCount,
                    'drift_count' => $pubDriftCount,
                    'matched_urls' => array_values($pubEvidence['matched_urls'][$cardId] ?? []),
                ],
                'ai' => [
                    'status' => $cardAiStatus,
                    'consistent_runs' => (int) $aiStats['consistent_runs'],
                    'suspected_error_runs' => (int) $aiStats['suspected_error_runs'],
                    'needs_verification_runs' => (int) $aiStats['needs_verification_runs'],
                    'not_mentioned_runs' => (int) $aiStats['not_mentioned_runs'],
                    'confirmed_hallucination_runs' => (int) $aiStats['confirmed_hallucination_runs'],
                    'checked_runs_count' => (int) $aiEvidence['checked_runs_count'],
                ],
                'bottleneck' => $bottleneck,
                'bottleneck_label' => self::bottleneckLabel($bottleneck),
                'next_action_hint' => self::nextActionHint($bottleneck, $siteAudit['has_blindspot'], $aiHasCheckedRuns, $cardAiStatus),
            ];
        }

        return [
            'project' => [
                'id' => (int) $project->id,
                'name' => (string) $project->name,
                'brand_name' => (string) ($project->brand_name ?? ''),
            ],
            'funnel' => [
                'active_cards_count' => $activeCount,
                'excluded_cards_count' => $excludedCount,
                'excluded_cards_breakdown' => $excludedBreakdown,
                'site_covered_count' => $siteCoveredCount,
                'site_coverage_rate' => ($siteStatus === 'evaluated' && $activeCount > 0)
                    ? round($siteCoveredCount / $activeCount, 4)
                    : null,
                'publication_covered_count' => $pubCoveredCount,
                'publication_coverage_rate' => ($readableWithPresenceCount > 0 && $activeCount > 0)
                    ? round($pubCoveredCount / $activeCount, 4)
                    : null,
                'any_public_covered_count' => $anyPublicCoveredCount,
                'any_public_coverage_rate' => ($hasPublicPresenceSource && $activeCount > 0)
                    ? round($anyPublicCoveredCount / $activeCount, 4)
                    : null,
                'ai_consistent_cards_count' => $aiConsistentCardsCount,
                'ai_consistent_rate' => ($aiHasCheckedRuns && $activeCount > 0)
                    ? round($aiConsistentCardsCount / $activeCount, 4)
                    : null,
                'conflict_cards_count' => $conflictCardsCount,
            ],
            'sources' => [
                'site_audit' => [
                    'status' => $siteAudit['status'],
                    'audit_id' => $siteAudit['audit_id'],
                    'url' => $siteAudit['url'],
                    'audited_at' => $siteAudit['audited_at'],
                    'has_blindspot' => $siteAudit['has_blindspot'],
                    'blindspot_flags' => $siteAudit['blindspot_flags'],
                ],
                'publication_checks' => [
                    'status' => $pubEvidence['status'],
                    'total_sources_checked' => $pubEvidence['total_sources_checked'],
                    'readable_with_presence_count' => $readableWithPresenceCount,
                    'legacy_readable_count' => $pubEvidence['legacy_readable_count'],
                    'unverifiable_blocked_count' => $pubEvidence['unverifiable_blocked_count'],
                    'error_count' => $pubEvidence['error_count'],
                ],
                'fact_audit' => [
                    'status' => $aiEvidence['status'],
                    'audit_run_id' => $aiEvidence['audit_run_id'],
                    'checked_runs_count' => $aiEvidence['checked_runs_count'],
                    'audited_at' => $aiEvidence['audited_at'],
                ],
            ],
            'cards' => $cardRows,
            'disclaimers' => [
                'non_causal' => '漏斗各阶段为同期只读观测对齐（0 次模型调用），公网已写出不保证 AI 必然引用，AI 复述也不代表永久收录。',
                'evidence_boundary' => '仅统计已审批、有有效证据且未过期的生效品牌事实卡；旧版快照（缺少正向纯文本覆盖记录）单列提示补跑，绝不按 0% 误报。',
                'unverifiable_boundary' => '受 401/403/429、登录墙或验证码限制的外链标为「不可验证」，不计入未覆盖分母。',
            ],
        ];
    }

    /**
     * @return array{
     *   status: string,
     *   audit_id: ?int,
     *   url: ?string,
     *   audited_at: ?string,
     *   has_blindspot: bool,
     *   blindspot_flags: list<string>,
     *   matched_surfaces: array<int, string>,
     *   conflict_counts: array<int, int>
     * }
     */
    private function loadLatestSiteAuditEvidence(Project $project): array
    {
        $empty = [
            'status' => 'none',
            'audit_id' => null,
            'url' => null,
            'audited_at' => null,
            'has_blindspot' => false,
            'blindspot_flags' => [],
            'matched_surfaces' => [],
            'conflict_counts' => [],
        ];

        if (! Schema::hasTable('project_site_audits')) {
            return $empty;
        }

        // 在 PHP 内扫描最近 20 条记录，保证 SQLite 与 PostgreSQL 行为完全一致。
        $recentAudits = ProjectSiteAudit::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('audited_at')
            ->orderByDesc('id')
            ->limit(self::MAX_SITE_AUDITS_SCAN)
            ->get();

        $chosen = null;
        foreach ($recentAudits as $audit) {
            $consistency = is_array($audit->json_ld_diagnosis['brand_fact_consistency'] ?? null)
                ? $audit->json_ld_diagnosis['brand_fact_consistency']
                : null;
            if ($consistency !== null && ($consistency['status'] ?? null) === BrandFactPageConsistencyService::STATUS_SKIPPED) {
                continue;
            }
            if (($audit->json_ld_diagnosis['status'] ?? null) === 'skipped_unavailable_html') {
                continue;
            }
            $chosen = $audit;
            break;
        }

        if ($chosen === null) {
            return $empty;
        }

        $consistency = is_array($chosen->json_ld_diagnosis['brand_fact_consistency'] ?? null)
            ? $chosen->json_ld_diagnosis['brand_fact_consistency']
            : [];
        $hasPresence = is_array($consistency['presence'] ?? null);

        $blindspotFlags = [];
        $rawFlags = $chosen->crawl_facts['media_and_density']['blindspot_flags'] ?? [];
        if (is_array($rawFlags)) {
            foreach ($rawFlags as $flag) {
                if (is_string($flag) && trim($flag) !== '') {
                    $blindspotFlags[] = trim($flag);
                }
            }
        }
        $blindspotFlags = array_values(array_unique($blindspotFlags));

        $conflictCounts = [];
        foreach (is_array($consistency['findings'] ?? null) ? $consistency['findings'] : [] as $finding) {
            $cardId = (int) ($finding['fact_card_id'] ?? 0);
            if ($cardId > 0) {
                $conflictCounts[$cardId] = ($conflictCounts[$cardId] ?? 0) + 1;
            }
        }

        $matchedSurfaces = [];
        if ($hasPresence) {
            foreach (is_array($consistency['presence']['matched_cards'] ?? null) ? $consistency['presence']['matched_cards'] : [] as $entry) {
                $cardId = (int) ($entry['fact_card_id'] ?? 0);
                if ($cardId > 0) {
                    $surface = is_string($entry['surface'] ?? null) && trim($entry['surface']) !== ''
                        ? trim($entry['surface'])
                        : 'page_text';
                    $matchedSurfaces[$cardId] = $surface;
                }
            }
        }

        return [
            'status' => $hasPresence ? 'evaluated' : 'legacy_snapshot',
            'audit_id' => (int) $chosen->id,
            'url' => $this->sanitizePublicHttpUrl($chosen->final_url ?: $chosen->requested_url),
            'audited_at' => $chosen->audited_at?->toIso8601String(),
            'has_blindspot' => $blindspotFlags !== [],
            'blindspot_flags' => $blindspotFlags,
            'matched_surfaces' => $matchedSurfaces,
            'conflict_counts' => $conflictCounts,
        ];
    }

    /**
     * @return array{
     *   status: string,
     *   total_sources_checked: int,
     *   readable_with_presence_count: int,
     *   legacy_readable_count: int,
     *   unverifiable_blocked_count: int,
     *   error_count: int,
     *   matched_counts: array<int, int>,
     *   drift_counts: array<int, int>,
     *   matched_urls: array<int, list<array<string, mixed>>>
     * }
     */
    private function loadLatestPublicationCheckEvidence(Project $project): array
    {
        $result = [
            'status' => 'none',
            'total_sources_checked' => 0,
            'readable_with_presence_count' => 0,
            'legacy_readable_count' => 0,
            'unverifiable_blocked_count' => 0,
            'error_count' => 0,
            'matched_counts' => [],
            'drift_counts' => [],
            'matched_urls' => [],
        ];

        if (! Schema::hasTable('project_publication_checks')) {
            return $result;
        }

        $checks = ProjectPublicationCheck::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('checked_at')
            ->orderByDesc('id')
            ->limit(self::MAX_PUBLICATION_CHECKS_SCAN)
            ->get();

        $seenSources = [];
        foreach ($checks as $check) {
            $sourceKey = $check->source_type.':'.$check->source_id;
            if (isset($seenSources[$sourceKey])) {
                continue;
            }
            $seenSources[$sourceKey] = true;
            $result['total_sources_checked']++;

            if ($check->check_status === ProjectPublicationCheck::STATUS_UNVERIFIABLE_BLOCKED) {
                $result['unverifiable_blocked_count']++;

                continue;
            }

            if ($check->check_status === ProjectPublicationCheck::STATUS_MISSING_OR_ERROR) {
                $result['error_count']++;

                continue;
            }

            // ok 或 drift_detected
            $presence = $check->diff_summary['brand_fact_presence'] ?? null;
            if (is_array($presence)) {
                $result['readable_with_presence_count']++;
                $safeUrl = $this->sanitizePublicHttpUrl($check->final_url ?: $check->requested_url);
                $seenCardIdsInCheck = [];
                foreach (is_array($presence['matched_cards'] ?? null) ? $presence['matched_cards'] : [] as $entry) {
                    $cardId = (int) ($entry['fact_card_id'] ?? 0);
                    if ($cardId <= 0 || isset($seenCardIdsInCheck[$cardId])) {
                        continue;
                    }
                    $seenCardIdsInCheck[$cardId] = true;
                    $result['matched_counts'][$cardId] = ($result['matched_counts'][$cardId] ?? 0) + 1;

                    if ($safeUrl !== null) {
                        $bucket = $result['matched_urls'][$cardId] ?? [];
                        if (count($bucket) < self::MAX_MATCHED_URLS_PER_CARD) {
                            $bucket[] = [
                                'url' => $safeUrl,
                                'source_type' => (string) $check->source_type,
                                'source_id' => (int) $check->source_id,
                                'page_title' => $check->page_title ? (string) $check->page_title : null,
                                'surface' => is_string($entry['surface'] ?? null) ? trim($entry['surface']) : 'page_text',
                                'checked_at' => $check->checked_at?->toIso8601String(),
                            ];
                            $result['matched_urls'][$cardId] = $bucket;
                        }
                    }
                }
            } else {
                $result['legacy_readable_count']++;
            }

            foreach (is_array($check->fact_drift_findings) ? $check->fact_drift_findings : [] as $finding) {
                $cardId = (int) ($finding['fact_card_id'] ?? 0);
                if ($cardId > 0) {
                    $result['drift_counts'][$cardId] = ($result['drift_counts'][$cardId] ?? 0) + 1;
                }
            }
        }

        $result['status'] = match (true) {
            $result['readable_with_presence_count'] > 0 => 'evaluated',
            $result['legacy_readable_count'] > 0 => 'legacy_only',
            $result['unverifiable_blocked_count'] > 0 => 'unverifiable_only',
            default => 'none',
        };

        return $result;
    }

    /**
     * @return array{
     *   status: string,
     *   audit_run_id: ?int,
     *   checked_runs_count: int,
     *   audited_at: ?string,
     *   by_card: array<int, array<string, int>>
     * }
     */
    private function loadLatestFactAuditEvidence(Project $project): array
    {
        $empty = [
            'status' => 'none',
            'audit_run_id' => null,
            'checked_runs_count' => 0,
            'audited_at' => null,
            'by_card' => [],
        ];

        if (! Schema::hasTable('project_fact_audit_runs') || ! Schema::hasTable('project_fact_conflicts')) {
            return $empty;
        }

        $latestRun = ProjectFactAuditRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('audited_at')
            ->orderByDesc('id')
            ->first();

        if ($latestRun === null) {
            return $empty;
        }

        $conflicts = ProjectFactConflict::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('audit_run_id', $latestRun->id)
            ->get(['fact_card_id', 'verdict', 'human_status']);

        $byCard = [];
        foreach ($conflicts as $row) {
            $cardId = (int) ($row->fact_card_id ?? 0);
            if ($cardId <= 0) {
                continue;
            }
            $byCard[$cardId] ??= [
                'consistent_runs' => 0,
                'suspected_error_runs' => 0,
                'needs_verification_runs' => 0,
                'not_mentioned_runs' => 0,
                'confirmed_hallucination_runs' => 0,
            ];

            switch ($row->verdict) {
                case ProjectFactConflict::VERDICT_CONSISTENT:
                    $byCard[$cardId]['consistent_runs']++;
                    break;
                case ProjectFactConflict::VERDICT_SUSPECTED_ERROR:
                    $byCard[$cardId]['suspected_error_runs']++;
                    break;
                case ProjectFactConflict::VERDICT_NEEDS_VERIFICATION:
                    $byCard[$cardId]['needs_verification_runs']++;
                    break;
                default:
                    $byCard[$cardId]['not_mentioned_runs']++;
                    break;
            }

            if ($row->human_status === ProjectFactConflict::HUMAN_CONFIRMED) {
                $byCard[$cardId]['confirmed_hallucination_runs']++;
            }
        }

        return [
            'status' => 'evaluated',
            'audit_run_id' => (int) $latestRun->id,
            'checked_runs_count' => (int) $latestRun->checked_runs_count,
            'audited_at' => $latestRun->audited_at?->toIso8601String(),
            'by_card' => $byCard,
        ];
    }

    private function sanitizePublicHttpUrl(?string $raw): ?string
    {
        $url = trim((string) ($raw ?? ''));
        if ($url === '' || preg_match('/[\x00-\x1F\x7F\s]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $url;
    }

    private static function bottleneckLabel(string $code): string
    {
        return match ($code) {
            'conflict_on_public_or_ai' => '存在冲突/漂移',
            'missing_on_public_surfaces' => '公网未写出',
            'public_covered_ai_silent' => '公网已覆盖 · AI 未提及',
            'penetrated_to_ai' => '已穿透至 AI',
            'ai_matched_without_public_evidence' => 'AI 已命中 · 缺公网证据',
            default => '待补证据',
        };
    }

    private static function nextActionHint(string $code, bool $siteHasBlindspot, bool $aiHasCheckedRuns = false, string $cardAiStatus = 'not_audited'): string
    {
        return match ($code) {
            'conflict_on_public_or_ai' => '优先人工复核冲突摘录，修正客户自有官网或已发外链的过期口径，再重跑复核与 AI 核查。',
            'missing_on_public_surfaces' => $siteHasBlindspot
                ? '当前官网存在图片化或重脚本盲区，建议将关键事实补充为纯文本与 JSON-LD，并在对外稿件中同步写明。'
                : '官网与已复核外链均未检出该事实，建议在核心落地页纯文本及对外说明稿件中显式写出。',
            'public_covered_ai_silent' => '公网已有写出但最新抽检未被 AI 复述（不构成错误），可评估补充场景化问答内容并持续同口径复测。',
            'penetrated_to_ai' => '本次只读观测已在公网与 AI 回答中对齐一致，建议按周期复核防止后续版本漂移。',
            'ai_matched_without_public_evidence' => 'AI 回答已命中该事实但当前已检查公网未见出处，建议补跑官网/外链体检或在官网公开固证。',
            default => $aiHasCheckedRuns
                ? ($cardAiStatus === 'needs_verification'
                    ? '最新 AI 抽检命中相关表述（待人工复核）但缺少公网出处证据；建议在官网或权威平台公开固证后复核。'
                    : '最新 AI 抽检未提及该事实且尚无官网或已登记外链证据；建议在官网或权威第三方平台公开写出该标准口径，并登记链接追踪。')
                : '请先完成一次官网技术体检、已公开链接复核或 AI 幻觉核查，再观察完整穿透链路。',
        };
    }
}
