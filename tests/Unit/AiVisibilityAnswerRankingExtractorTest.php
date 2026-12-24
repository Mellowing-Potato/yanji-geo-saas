<?php

namespace Tests\Unit;

use App\Services\Reports\AiVisibilityAnswerRankingExtractor;
use PHPUnit\Framework\TestCase;

class AiVisibilityAnswerRankingExtractorTest extends TestCase
{
    private AiVisibilityAnswerRankingExtractor $extractor;

    /**
     * @var list<array<string, mixed>>
     */
    private array $entities;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extractor = new AiVisibilityAnswerRankingExtractor;
        $this->entities = [
            [
                'key' => 'brand',
                'type' => 'brand',
                'name' => '青松智造',
                'aliases' => ['QingSongMES'],
                'terms' => [
                    ['term' => '青松智造', 'ambiguous' => false],
                    ['term' => 'QingSongMES', 'ambiguous' => false],
                ],
            ],
            [
                'key' => 'comp_yunshan',
                'type' => 'competitor',
                'name' => '云杉ERP',
                'aliases' => ['YunShan'],
                'terms' => [
                    ['term' => '云杉ERP', 'ambiguous' => false],
                    ['term' => 'YunShan', 'ambiguous' => false],
                ],
            ],
            [
                'key' => 'comp_baihua',
                'type' => 'competitor',
                'name' => '白桦制造',
                'aliases' => [],
                'terms' => [
                    ['term' => '白桦制造', 'ambiguous' => false],
                ],
            ],
        ];
    }

    public function test_ranks_ordered_markdown_list_with_top1_top3_and_tail_positions(): void
    {
        $answer = <<<'MD'
以下是值得关注的离散制造 MES 厂商：

1. **青松智造**：专注多工序报工与追溯。
2. **星河智造**：轻量化车间看板。
3. **北极星MES**：适合中大型集团。
4. **云杉ERP**：财务与车间一体化。
5. **天枢工业**：强调设备物联采集。
6. **白桦制造**：覆盖流程与离散混合场景。
MD;

        $result = $this->extractor->analyze($answer, $this->entities, $this->allMentionedHits());

        $this->assertSame([
            'rank_position' => 1,
            'is_top1' => true,
            'is_top3' => true,
            'ranking_basis' => 'ordered_list',
        ], $result['entity_rankings']['brand']);

        $this->assertSame([
            'rank_position' => 4,
            'is_top1' => false,
            'is_top3' => false,
            'ranking_basis' => 'ordered_list',
        ], $result['entity_rankings']['comp_yunshan']);

        $this->assertSame([
            'rank_position' => 6,
            'is_top1' => false,
            'is_top3' => false,
            'ranking_basis' => 'ordered_list',
        ], $result['entity_rankings']['comp_baihua']);

        $candidateNames = array_column($result['unconfigured_candidates'], 'name');
        $this->assertSame(['星河智造', '北极星MES', '天枢工业'], $candidateNames);
        $this->assertSame(2, $result['unconfigured_candidates'][0]['rank_position']);
        $this->assertTrue($result['unconfigured_candidates'][0]['is_top3']);
        $this->assertSame(3, $result['unconfigured_candidates'][1]['rank_position']);
        $this->assertTrue($result['unconfigured_candidates'][1]['is_top3']);
        $this->assertSame(5, $result['unconfigured_candidates'][2]['rank_position']);
        $this->assertFalse($result['unconfigured_candidates'][2]['is_top3']);
    }

    public function test_assigns_global_sequential_rank_across_nested_grouped_sections(): void
    {
        $markdownGrouped = <<<'MD'
### 一、华东产区推荐
1. **云杉ERP**：财务车间一体
2. **白桦制造**：流程工艺
### 二、西南产区推荐
1. **青松智造**：离散制造追溯
MD;

        $result = $this->extractor->analyze($markdownGrouped, $this->entities, $this->allMentionedHits());
        $this->assertSame(1, $result['entity_rankings']['comp_yunshan']['rank_position']);
        $this->assertSame(2, $result['entity_rankings']['comp_baihua']['rank_position']);
        $this->assertSame(3, $result['entity_rankings']['brand']['rank_position']);
        $this->assertFalse($result['entity_rankings']['brand']['is_top1']);
        $this->assertTrue($result['entity_rankings']['brand']['is_top3']);
        $this->assertSame('ordered_list', $result['entity_rankings']['brand']['ranking_basis']);

        $bareGrouped = <<<'MD'
一、产区A
1. 云杉ERP
2. 白桦制造
二、产区B
1. 青松智造
MD;

        $bareResult = $this->extractor->analyze($bareGrouped, $this->entities, $this->allMentionedHits());
        $this->assertSame(1, $bareResult['entity_rankings']['comp_yunshan']['rank_position']);
        $this->assertSame(2, $bareResult['entity_rankings']['comp_baihua']['rank_position']);
        $this->assertSame(3, $bareResult['entity_rankings']['brand']['rank_position']);
        $this->assertFalse($bareResult['entity_rankings']['brand']['is_top1']);
        $this->assertTrue($bareResult['entity_rankings']['brand']['is_top3']);
    }

    public function test_supports_numbered_headings_and_chinese_list_markers(): void
    {
        $headings = <<<'MD'
### 1. **云杉ERP**
适合财务车间一体化工厂。
#### 2. **青松智造**
适合电子装配离散制造。
MD;
        $headingResult = $this->extractor->analyze($headings, $this->entities, [
            'brand' => ['mentioned' => true],
            'comp_yunshan' => ['mentioned' => true],
            'comp_baihua' => ['mentioned' => false],
        ]);
        $this->assertSame(1, $headingResult['entity_rankings']['comp_yunshan']['rank_position']);
        $this->assertSame(2, $headingResult['entity_rankings']['brand']['rank_position']);
        $this->assertSame('ordered_list', $headingResult['entity_rankings']['brand']['ranking_basis']);

        $chineseMarkers = <<<'MD'
1、**青松智造**：离线报工能力强。
（2）**云杉ERP**：ERP 集成较完善。
MD;
        $markerResult = $this->extractor->analyze($chineseMarkers, $this->entities, [
            'brand' => ['mentioned' => true],
            'comp_yunshan' => ['mentioned' => true],
            'comp_baihua' => ['mentioned' => false],
        ]);
        $this->assertSame(1, $markerResult['entity_rankings']['brand']['rank_position']);
        $this->assertSame(2, $markerResult['entity_rankings']['comp_yunshan']['rank_position']);
    }

    public function test_prioritizes_heading_match_over_body_contrast_mention(): void
    {
        $answer = <<<'MD'
1. **云杉ERP**：相比青松智造，云杉ERP更侧重财务。
2. **青松智造**：专注离散制造。
MD;

        $result = $this->extractor->analyze($answer, $this->entities, [
            'brand' => ['mentioned' => true],
            'comp_yunshan' => ['mentioned' => true],
            'comp_baihua' => ['mentioned' => false],
        ]);

        $this->assertSame(1, $result['entity_rankings']['comp_yunshan']['rank_position']);
        $this->assertSame(2, $result['entity_rankings']['brand']['rank_position']);
    }

    public function test_falls_back_to_first_mention_order_for_pure_prose(): void
    {
        $answer = '目前离散制造领域中，云杉ERP知名度较高，其次青松智造与白桦制造也常见于选型清单。';

        $result = $this->extractor->analyze($answer, $this->entities, $this->allMentionedHits());

        $this->assertSame([
            'rank_position' => 1,
            'is_top1' => true,
            'is_top3' => true,
            'ranking_basis' => 'first_mention_order',
        ], $result['entity_rankings']['comp_yunshan']);

        $this->assertSame([
            'rank_position' => 2,
            'is_top1' => false,
            'is_top3' => true,
            'ranking_basis' => 'first_mention_order',
        ], $result['entity_rankings']['brand']);

        $this->assertSame([
            'rank_position' => 3,
            'is_top1' => false,
            'is_top3' => true,
            'ranking_basis' => 'first_mention_order',
        ], $result['entity_rankings']['comp_baihua']);

        // 纯段落体不臆造未配置竞品候选
        $this->assertSame([], $result['unconfigured_candidates']);
    }

    public function test_deduplicates_repeated_entity_and_handles_unranked_outro_mention(): void
    {
        $answer = <<<'MD'
1. **云杉ERP**：综合财务方案。
2. **青松智造**：多工序报工。
3. **白桦制造**：流程工艺。
4. **星河智造**：轻量化方案。
5. **青松智造**：补充提及离线缓存能力。

补充说明：另外也有团队关注其他未上榜方案。
MD;

        $result = $this->extractor->analyze($answer, $this->entities, $this->allMentionedHits());
        $this->assertSame(2, $result['entity_rankings']['brand']['rank_position']);

        $outroAnswer = <<<'MD'
1. **云杉ERP**：综合财务方案。
2. **白桦制造**：流程工艺。

总结：如果偏重离散报工，也可以额外评估青松智造。
MD;

        $outroResult = $this->extractor->analyze($outroAnswer, $this->entities, $this->allMentionedHits());
        $this->assertSame(1, $outroResult['entity_rankings']['comp_yunshan']['rank_position']);
        $this->assertSame(2, $outroResult['entity_rankings']['comp_baihua']['rank_position']);
        $this->assertSame([
            'rank_position' => null,
            'is_top1' => false,
            'is_top3' => false,
            'ranking_basis' => 'unranked_mention',
        ], $outroResult['entity_rankings']['brand']);
    }

    public function test_filters_stopwords_advice_phrases_configured_aliases_duplicates_and_references(): void
    {
        $answer = <<<'MD'
## 主流推荐
1. **QingSongMES**：本品牌别名应排除。
2. **YunShan**：竞品别名应排除。
3. **星河智造**：未配置候选。
4. **星河智造**：同回答重复出现应保留最早第 3 位。
5. **北极星MES**：第二个候选。
6. **天枢工业**：第三个候选。

## 选购建议
1. **选购建议**：优先看稳定性。
2. **避坑指南**：避免隐藏费用。
3. **核心优势**：按需部署。
4. **总结**：先试点再推广。
5. **注意事项**：明确 SLA。
6. **选型要点**：关注对接成本。
7. 优先核实工厂资质与交付周期。

## 参考来源
1. **某行业白皮书**：不应被抽取为竞品候选。
2. **参考来源**：不应抽取。
MD;

        $result = $this->extractor->analyze($answer, $this->entities, [
            'brand' => ['mentioned' => true],
            'comp_yunshan' => ['mentioned' => true],
            'comp_baihua' => ['mentioned' => false],
        ]);

        $candidates = $result['unconfigured_candidates'];
        $this->assertSame(['星河智造', '北极星MES', '天枢工业'], array_column($candidates, 'name'));
        $this->assertSame(3, $candidates[0]['rank_position']);
        $this->assertSame(5, $candidates[1]['rank_position']);
        $this->assertSame(6, $candidates[2]['rank_position']);
        $this->assertSame([
            'rank_position' => null,
            'is_top1' => false,
            'is_top3' => false,
            'ranking_basis' => 'not_mentioned',
        ], $result['entity_rankings']['comp_baihua']);
    }

    public function test_weight_for_rank_matches_transparent_formula(): void
    {
        $this->assertSame(0.0, $this->extractor->weightForRank(1, false));
        $this->assertSame(1.0, $this->extractor->weightForRank(1, true));
        $this->assertSame(0.65, $this->extractor->weightForRank(2, true));
        $this->assertSame(0.65, $this->extractor->weightForRank(3, true));
        $this->assertSame(0.35, $this->extractor->weightForRank(4, true));
        $this->assertSame(0.35, $this->extractor->weightForRank(5, true));
        $this->assertSame(0.20, $this->extractor->weightForRank(6, true));
        $this->assertSame(0.20, $this->extractor->weightForRank(null, true));
    }

    public function test_filters_action_verbs_advice_sections_and_promise_phrases_while_keeping_real_peers(): void
    {
        $answer = <<<'MD'
## 区域代表服务商
1. **星海文化传媒有限公司**：本地短视频与新媒体服务。
2. **云帆数字科技有限公司**：电商直播代运营。

## 如何选择与避坑建议
1. **实地考察**：核查办公场地与团队规模。
2. **对照数据**：要求查看近 3 个月真实后台。
3. **慎重选择**：警惕"保证播放量/涨粉"承诺。
4. **区分"一次性交付"与"持续运营"**：签清服务边界。
5. **签订合同**：明确考核指标与退出机制。
6. **低价诱惑**：避免隐藏投流费用。
MD;

        $result = $this->extractor->analyze($answer, $this->entities, [
            'brand' => ['mentioned' => false],
            'comp_yunshan' => ['mentioned' => false],
            'comp_baihua' => ['mentioned' => false],
        ]);
        $names = array_column($result['unconfigured_candidates'], 'name');
        $this->assertSame(['星海文化传媒有限公司', '云帆数字科技有限公司'], $names);
    }

    /**
     * @return array<string, array{mentioned: bool}>
     */
    private function allMentionedHits(): array
    {
        return [
            'brand' => ['mentioned' => true],
            'comp_yunshan' => ['mentioned' => true],
            'comp_baihua' => ['mentioned' => true],
        ];
    }
}
