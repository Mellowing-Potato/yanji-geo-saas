<?php

namespace App\Services\Geo\FactCards;

use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/**
 * 确定性公开页 × 品牌事实卡（GEO-05）一致性核查服务（零额外模型调用）。
 *
 * 共用于 GEO-04（官网技术体检：核验官网正文与 JSON-LD 是否残留过期口径/禁用误述）
 * 与 GEO-08（已发布公开链接漂移复核），确保全站口径一致：
 *  - 严格限定当前 tenant_id + project_id；
 *  - 仅消费人工审批生效（approved）及待复核（needs_revalidation）的品牌事实卡，绝不把未审批草稿当真值；
 *  - 零模型调用：确定性匹配禁用误述（forbidden_claims）、带单位数值口径漂移（pricing/metric_claim）与过期事实引用。
 */
final class BrandFactPageConsistencyService
{
    public const STATUS_CONSISTENT = 'consistent';

    public const STATUS_CONFLICTS_DETECTED = 'conflicts_detected';

    public const STATUS_NO_ACTIVE_CARDS = 'no_active_fact_cards';

    public const STATUS_SKIPPED = 'skipped_unavailable_html';

    /**
     * @return array{
     *   matched_cards_count: int,
     *   missing_cards_count: int,
     *   coverage_rate: ?float,
     *   matched_cards: list<array<string, mixed>>,
     *   missing_cards: list<array<string, mixed>>
     * }
     */
    public static function emptyPresence(): array
    {
        return [
            'matched_cards_count' => 0,
            'missing_cards_count' => 0,
            'coverage_rate' => null,
            'matched_cards' => [],
            'missing_cards' => [],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $jsonLdBlocks
     * @return array{
     *   status: string,
     *   active_cards_checked_count: int,
     *   conflict_count: int,
     *   high_severity_count: int,
     *   stale_reference_count: int,
     *   findings: list<array<string, mixed>>,
     *   presence: array{
     *     matched_cards_count: int,
     *     missing_cards_count: int,
     *     coverage_rate: ?float,
     *     matched_cards: list<array<string, mixed>>,
     *     missing_cards: list<array<string, mixed>>
     *   }
     * }
     */
    public function evaluate(
        Project $project,
        string $visibleText,
        string $pageTitle = '',
        array $jsonLdBlocks = [],
        ?CarbonImmutable $now = null,
    ): array {
        $checkedAt = $now ?? CarbonImmutable::now();

        $jsonLdTextParts = [];
        foreach ($jsonLdBlocks as $block) {
            if (is_array($block)) {
                $raw = $block['raw'] ?? null;
                if (is_string($raw) && trim($raw) !== '') {
                    $jsonLdTextParts[] = trim($raw);
                } elseif (isset($block['decoded']) && is_array($block['decoded'])) {
                    $encoded = json_encode($block['decoded'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if (is_string($encoded) && $encoded !== '') {
                        $jsonLdTextParts[] = $encoded;
                    }
                } elseif (is_string($block['raw_snippet'] ?? null) && trim($block['raw_snippet']) !== '') {
                    $jsonLdTextParts[] = trim($block['raw_snippet']);
                }
            } elseif (is_string($block) && trim($block) !== '') {
                $jsonLdTextParts[] = trim($block);
            }
        }
        $jsonLdText = implode("\n", $jsonLdTextParts);
        $haystack = trim(implode("\n", array_filter([$pageTitle, $visibleText, $jsonLdText], static fn (string $s): bool => trim($s) !== '')));

        if ($haystack === '' || ! Schema::hasTable('project_brand_fact_cards')) {
            return [
                'status' => $haystack === '' ? self::STATUS_SKIPPED : self::STATUS_NO_ACTIVE_CARDS,
                'active_cards_checked_count' => 0,
                'conflict_count' => 0,
                'high_severity_count' => 0,
                'stale_reference_count' => 0,
                'findings' => [],
                'presence' => self::emptyPresence(),
            ];
        }

        $cards = ProjectBrandFactCard::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereIn('review_status', [
                ProjectBrandFactCard::REVIEW_APPROVED,
                ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION,
            ])
            ->orderBy('id')
            ->get();

        if ($cards->isEmpty()) {
            return [
                'status' => self::STATUS_NO_ACTIVE_CARDS,
                'active_cards_checked_count' => 0,
                'conflict_count' => 0,
                'high_severity_count' => 0,
                'stale_reference_count' => 0,
                'findings' => [],
                'presence' => self::emptyPresence(),
            ];
        }

        $visibleSurface = trim(implode("\n", array_filter([$pageTitle, $visibleText], static fn (string $s): bool => trim($s) !== '')));
        $lowerVisible = mb_strtolower($visibleSurface, 'UTF-8');
        $lowerHaystack = mb_strtolower($haystack, 'UTF-8');
        $lowerJsonLd = mb_strtolower($jsonLdText, 'UTF-8');
        $findings = [];
        $matchedCards = [];
        $missingCards = [];
        $activeCardsChecked = 0;
        $highSeverityCount = 0;
        $staleReferenceCount = 0;

        foreach ($cards as $card) {
            if (! $card->isActiveGroundTruth($checkedAt)) {
                $isStaleOrExpired = $card->review_status === ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION
                    || ($card->hasValidEvidence() && $card->isExpired($checkedAt));
                $subject = trim((string) $card->subject);
                $predicate = trim((string) $card->predicate);
                if (
                    $isStaleOrExpired
                    && $subject !== ''
                    && $predicate !== ''
                    && str_contains($lowerHaystack, mb_strtolower($subject, 'UTF-8'))
                    && str_contains($lowerHaystack, mb_strtolower($predicate, 'UTF-8'))
                ) {
                    $staleReferenceCount++;
                    $findings[] = [
                        'code' => 'expired_or_stale_fact_referenced',
                        'severity' => 'low',
                        'surface' => ($lowerJsonLd !== '' && str_contains($lowerJsonLd, mb_strtolower($subject, 'UTF-8'))) ? 'page_and_jsonld' : 'page_text',
                        'fact_card_id' => (int) $card->id,
                        'fact_version_number' => (int) $card->version_number,
                        'expected_fact' => sprintf('%s %s：%s', $card->subject, $card->predicate, $card->fact_value),
                        'observed_snippet' => null,
                        'message' => sprintf('页面提及已过期或待复核事实「%s · %s」，请确认官网内容与事实卡是否需要同步更新', $card->subject, $card->predicate),
                    ];
                }
                continue;
            }

            $activeCardsChecked++;

            // 0. 正向存在性核验：区分页面纯文本 / JSON-LD / 均未命中，避免“0 冲突”被误读为“官网已公开写出”
            $inVisiblePresence = $this->cardMatchesSurface($card, $visibleSurface, $lowerVisible);
            $inJsonLdPresence = $this->cardMatchesSurface($card, $jsonLdText, $lowerJsonLd);
            if ($inVisiblePresence || $inJsonLdPresence) {
                $matchedCards[] = [
                    'fact_card_id' => (int) $card->id,
                    'fact_type' => (string) $card->fact_type,
                    'subject' => (string) $card->subject,
                    'predicate' => (string) $card->predicate,
                    'expected_value' => (string) $card->fact_value,
                    'surface' => $inVisiblePresence && $inJsonLdPresence
                        ? 'page_and_jsonld'
                        : ($inVisiblePresence ? 'page_text' : 'jsonld'),
                ];
            } else {
                $isNumericCard = in_array($card->fact_type, ['pricing', 'metric_claim'], true)
                    && $card->numeric_value !== null
                    && trim((string) ($card->unit ?? '')) !== '';
                $missingCards[] = [
                    'fact_card_id' => (int) $card->id,
                    'fact_type' => (string) $card->fact_type,
                    'subject' => (string) $card->subject,
                    'predicate' => (string) $card->predicate,
                    'expected_value' => (string) $card->fact_value,
                    'reason_hint' => match (true) {
                        $card->fact_type === 'official_website' => '页面纯文本与 JSON-LD 均未检出规范化官方域名',
                        $isNumericCard => '页面纯文本与 JSON-LD 均未检出期望数值与单位',
                        default => '页面纯文本与 JSON-LD 均未检出该事实值或别名',
                    },
                ];
            }

            // 1. 禁用误述（forbidden_claims）匹配（覆盖页面可见正文与 JSON-LD 原文）
            foreach (($card->forbidden_claims ?? []) as $claim) {
                $claimText = trim((string) $claim);
                if ($claimText === '') {
                    continue;
                }
                $pos = mb_stripos($haystack, $claimText, 0, 'UTF-8');
                if ($pos !== false) {
                    $inJsonLd = $lowerJsonLd !== '' && str_contains($lowerJsonLd, mb_strtolower($claimText, 'UTF-8'));
                    $inVisible = mb_stripos(trim($pageTitle.' '.$visibleText), $claimText, 0, 'UTF-8') !== false;
                    $surface = $inJsonLd && $inVisible ? 'page_and_jsonld' : ($inJsonLd ? 'jsonld' : 'page_text');
                    $highSeverityCount++;
                    $findings[] = [
                        'code' => 'forbidden_claim_present',
                        'severity' => 'high',
                        'surface' => $surface,
                        'fact_card_id' => (int) $card->id,
                        'fact_version_number' => (int) $card->version_number,
                        'expected_fact' => sprintf('%s %s：%s', $card->subject, $card->predicate, $card->fact_value),
                        'observed_snippet' => $this->extractWindowAround($haystack, $pos, mb_strlen($claimText, 'UTF-8')),
                        'message' => sprintf(
                            '%s出现与品牌事实卡 #%d（%s · %s）冲突的禁用说法「%s」，正确口径应为「%s」',
                            $surface === 'jsonld' ? '官网 JSON-LD 结构化数据' : ($surface === 'page_and_jsonld' ? '官网正文与 JSON-LD ' : '官网公开页正文'),
                            (int) $card->id,
                            $card->subject,
                            $card->predicate,
                            $claimText,
                            $card->fact_value,
                        ),
                    ];
                    break;
                }
            }

            // 2. 数值 + 单位类事实卡（pricing / metric_claim）漂移核验
            if (
                in_array($card->fact_type, ['pricing', 'metric_claim'], true)
                && $card->numeric_value !== null
                && trim((string) ($card->unit ?? '')) !== ''
            ) {
                $unit = trim((string) $card->unit);
                $expectedNum = (float) $card->numeric_value;
                $pattern = '/([0-9]+(?:,[0-9]{3})*(?:\.[0-9]+)?)\s*'.preg_quote($unit, '/').'/iu';
                if (preg_match_all($pattern, $haystack, $matches, PREG_OFFSET_CAPTURE)) {
                    $hasExpected = false;
                    $mismatchVal = null;
                    $mismatchRaw = null;
                    foreach ($matches[1] as $idx => $numMatch) {
                        $val = (float) str_replace(',', '', $numMatch[0]);
                        if (abs($val - $expectedNum) < 0.0001) {
                            $hasExpected = true;
                            break;
                        }
                        if ($mismatchVal === null) {
                            $mismatchVal = $numMatch[0];
                            $mismatchRaw = $matches[0][$idx][0];
                        }
                    }

                    $subjectMentioned = str_contains($lowerHaystack, mb_strtolower((string) $card->subject, 'UTF-8'));
                    if (! $hasExpected && $mismatchVal !== null && $subjectMentioned) {
                        $pos = mb_stripos($haystack, (string) $mismatchRaw, 0, 'UTF-8');
                        $inJsonLd = $lowerJsonLd !== '' && mb_stripos($jsonLdText, (string) $mismatchRaw, 0, 'UTF-8') !== false;
                        $surface = $inJsonLd ? 'page_and_jsonld' : 'page_text';
                        $highSeverityCount++;
                        $findings[] = [
                            'code' => 'numeric_fact_drift',
                            'severity' => 'high',
                            'surface' => $surface,
                            'fact_card_id' => (int) $card->id,
                            'fact_version_number' => (int) $card->version_number,
                            'expected_fact' => sprintf('%s %s：%s', $card->subject, $card->predicate, $card->fact_value),
                            'observed_snippet' => $pos !== false ? $this->extractWindowAround($haystack, $pos, mb_strlen((string) $mismatchRaw, 'UTF-8')) : (string) $mismatchRaw,
                            'message' => sprintf(
                                '官网页面出现数值「%s」，与已审批品牌事实卡 #%d（%s · %s = %s）不一致，请核实官网是否残留旧口径',
                                (string) $mismatchRaw,
                                (int) $card->id,
                                $card->subject,
                                $card->predicate,
                                $card->fact_value,
                            ),
                        ];
                    }
                }
            }
        }

        $status = $findings !== []
            ? self::STATUS_CONFLICTS_DETECTED
            : ($activeCardsChecked > 0 ? self::STATUS_CONSISTENT : self::STATUS_NO_ACTIVE_CARDS);

        $matchedCount = count($matchedCards);
        $missingCount = count($missingCards);
        $coverageRate = $activeCardsChecked > 0 ? round($matchedCount / $activeCardsChecked, 4) : null;

        return [
            'status' => $status,
            'active_cards_checked_count' => $activeCardsChecked,
            'conflict_count' => count($findings),
            'high_severity_count' => $highSeverityCount,
            'stale_reference_count' => $staleReferenceCount,
            'findings' => $findings,
            'presence' => [
                'matched_cards_count' => $matchedCount,
                'missing_cards_count' => $missingCount,
                'coverage_rate' => $coverageRate,
                'matched_cards' => $matchedCards,
                'missing_cards' => $missingCards,
            ],
        ];
    }

    private function cardMatchesSurface(ProjectBrandFactCard $card, string $surfaceText, string $lowerSurface): bool
    {
        if (trim($surfaceText) === '') {
            return false;
        }

        if ($card->fact_type === 'official_website') {
            $candidates = array_merge([$card->fact_value], is_array($card->aliases) ? $card->aliases : []);
            foreach ($candidates as $raw) {
                $token = $this->normalizeDomainToken((string) $raw);
                if ($token === '') {
                    continue;
                }
                if (str_contains($token, '.')) {
                    if (preg_match('/(?<![a-z0-9-])'.preg_quote($token, '/').'(?![a-z0-9-])/iu', $lowerSurface) === 1) {
                        return true;
                    }
                } elseif (str_contains($lowerSurface, $token)) {
                    return true;
                }
            }

            return false;
        }

        $collapsedSurface = preg_replace('/\s+/u', '', $lowerSurface) ?? $lowerSurface;

        if (
            in_array($card->fact_type, ['pricing', 'metric_claim'], true)
            && $card->numeric_value !== null
            && trim((string) ($card->unit ?? '')) !== ''
        ) {
            $unit = trim((string) $card->unit);
            $expectedNum = (float) $card->numeric_value;
            $pattern = '/([0-9]+(?:,[0-9]{3})*(?:\.[0-9]+)?)\s*'.preg_quote($unit, '/').'/iu';
            if (preg_match_all($pattern, $surfaceText, $matches)) {
                foreach ($matches[1] as $rawNum) {
                    $num = (float) str_replace(',', '', $rawNum);
                    if (abs($num - $expectedNum) < 0.0001) {
                        return true;
                    }
                }
            }

            $factValue = trim((string) $card->fact_value);
            if (mb_strlen($factValue, 'UTF-8') >= 3) {
                $collapsedValue = preg_replace('/\s+/u', '', mb_strtolower($factValue, 'UTF-8')) ?? '';
                if ($collapsedValue !== '' && str_contains($collapsedSurface, $collapsedValue)) {
                    return true;
                }
            }
            foreach (is_array($card->aliases) ? $card->aliases : [] as $alias) {
                $aliasText = trim((string) $alias);
                if (mb_strlen($aliasText, 'UTF-8') >= 2 && str_contains($lowerSurface, mb_strtolower($aliasText, 'UTF-8'))) {
                    return true;
                }
            }

            return false;
        }

        $phrases = [];
        $factValue = trim((string) $card->fact_value);
        if (mb_strlen($factValue, 'UTF-8') >= 2) {
            $phrases[] = $factValue;
        }
        foreach (is_array($card->aliases) ? $card->aliases : [] as $alias) {
            $aliasText = trim((string) $alias);
            if (mb_strlen($aliasText, 'UTF-8') >= 2) {
                $phrases[] = $aliasText;
            }
        }
        $leadingPart = trim((string) (preg_split('/[（(]/u', $factValue, 2)[0] ?? ''));
        if ($leadingPart !== $factValue && mb_strlen($leadingPart, 'UTF-8') >= 4) {
            $phrases[] = $leadingPart;
        }
        if (preg_match_all('/(?:SC\d{6,}|ISO\s*\d{4,5}(?:[-:]\d+)?|GB(?:\/T)?\s*\d{3,6}|CMMI\s*\d|HACCP|GMP)/iu', $factValue, $codeMatches)) {
            foreach ($codeMatches[0] as $code) {
                $codeText = trim((string) $code);
                if ($codeText !== '') {
                    $phrases[] = $codeText;
                }
            }
        }

        foreach (array_unique($phrases) as $phrase) {
            $lowerPhrase = mb_strtolower($phrase, 'UTF-8');
            if (str_contains($lowerSurface, $lowerPhrase)) {
                return true;
            }
            if (mb_strlen($lowerPhrase, 'UTF-8') >= 4) {
                $collapsedPhrase = preg_replace('/\s+/u', '', $lowerPhrase) ?? '';
                if ($collapsedPhrase !== '' && str_contains($collapsedSurface, $collapsedPhrase)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function normalizeDomainToken(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }
        $withoutScheme = preg_replace('~^https?://~i', '', $trimmed) ?? $trimmed;
        $authority = preg_split('~[/?#]~', $withoutScheme, 2)[0] ?? '';
        $authority = preg_replace('/:\d+$/', '', $authority) ?? $authority;
        $authority = preg_replace('/^www\./i', '', $authority) ?? $authority;

        return strtolower(trim($authority, ". \t\n\r\0\x0B"));
    }

    private function extractWindowAround(string $text, int $charPos, int $matchLen): string
    {
        $start = max(0, $charPos - 40);
        $len = $matchLen + 80;
        $chunk = mb_substr($text, $start, $len, 'UTF-8');

        return ($start > 0 ? '…' : '').trim($chunk).($start + $len < mb_strlen($text, 'UTF-8') ? '…' : '');
    }
}
