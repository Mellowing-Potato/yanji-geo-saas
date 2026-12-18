<?php

namespace Tests\Unit;

use App\Services\Content\ArticleGeoReadinessAnalyzer;
use PHPUnit\Framework\TestCase;

class ArticleGeoReadinessAnalyzerTest extends TestCase
{
    private ArticleGeoReadinessAnalyzer $analyzer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->analyzer = new ArticleGeoReadinessAnalyzer;
    }

    public function test_high_quality_geo_article_achieves_grade_a_and_completes_all_eight_evidence_blocks(): void
    {
        $markdown = <<<'MD'
- **SEO Title**: 企业如何自建 GEO 内容工作台？2026 选型与部署实操指南
- **Meta Description**: 本文面向技术与内容团队，系统拆解自部署 GEO 内容工作台的核心定义、4 类部署指标对比、3 步快速落地流程与品牌事实核查标准，帮助团队降低幻觉风险并提升 AI 检索引用率。

# 企业如何自建 GEO 内容工作台？2026 选型与部署实操指南

GEO 内容工作台是一套面向生成式搜索引擎优化的自部署内容工程系统，核心定位是把品牌已核实事实、结构化对比证据与多渠道草稿流转统一收敛到同一本地知识底座，单实例内存占用低于 256MB。

相比纯手工排版，结构化工作台可将单篇技术长文的事实核查耗时从 45 分钟缩短至 8 分钟，并在 3 个主流联网问答引擎中保持统一口径。

## 核心事实速览

- 适用团队规模：3 人至 50 人的技术与内容增长团队，单工作区支持 30 张生效事实卡。
- 本地检索响应：1024 维向量本地检索平均耗时 12ms，支持 SQLite 与 PostgreSQL 双引擎。

## 自建方案与托管方案有哪些关键差异？

在数据边界与长期成本维度，自建本地工作台相比外部托管平台具备更清晰的凭据隔离能力，API 密钥仅保存在本地加密数据库中，零中心化中转抽成。

| 评估维度 | 本地自部署方案 | 外部中心化托管 |
| --- | --- | --- |
| 凭据存储 | 本地 AES-256 加密，0 第三方留存 | 托管于外部服务商多租户库 |
| 单篇边际成本 | 仅消耗自有模型约 2500 tokens | 按席位月费加超额套餐计价 |

## 如何分三步完成冷启动落地？

1. 第一步：整理 10 条至 20 条业务高频事实卡，明确产品参数、价格单位与禁用误述清单。
2. 第二步：导入不少于 15 个真实用户提问构建固定问集，每轮执行 3 次重复采样建立曝光基线。
3. 第三步：按每 250 字一个小标题重写核心科普页，并在发布前完成零模型费事实冲突体检。

根据中国信通院 2026 年公开技术白皮书指出：“具备明确实体边界、定量指标与来源归因的技术文档，在检索增强生成重排阶段具有更高的片段采信稳定性。”

## 常见问题（FAQ）

**Q1: 没配置外部模型密钥能否运行体检？**
确定性体检、事实卡冲突扫描与 JSON-LD 生成均为纯本地计算，消耗 0 次模型调用。
MD;

        $result = $this->analyzer->analyze($markdown, [
            'site_domain' => 'example.com',
        ]);

        $this->assertSame('markdown', $result['format']);
        $this->assertSame('zh', $result['lang']);
        $this->assertSame(100, $result['readiness_cap']);
        $this->assertGreaterThanOrEqual(85, $result['overall_score']);
        $this->assertSame('A', $result['grade']);
        $this->assertSame(8, $result['evidence_blocks']['completed_count']);

        foreach ([
            'M1_query_aligned_h1',
            'M2_direct_answer_lead',
            'M3_key_facts_numbers',
            'M4_definition_scope',
            'M5_comparison_table',
            'M6_ordered_steps',
            'M7_attributed_quote',
            'M8_entity_fact_card',
        ] as $key) {
            $this->assertTrue($result['evidence_blocks'][$key]['present'], "{$key} 应判定为已完成");
        }

        $this->assertLessThanOrEqual(25.0, $result['metrics']['faq_ratio_pct']);
        $this->assertCount(6, $result['rag_funnel']);
    }

    public function test_paragraph_readiness_hard_caps_enforce_55_72_85_and_100_thresholds(): void
    {
        // 1) 0/5 段就绪 (0% < 20%) -> 硬封顶 55 (D 级)
        $zeroReady = <<<'MD'
- **SEO Title**: 为什么企业需要关注生成式引擎检索的内容结构化设计指南
- **Meta Description**: 详细介绍企业在日常内容建设中需要关注的结构化表达方法、团队协作流程、审核机制与日常维护注意事项，帮助编辑建立清晰一致的写作规范与页面检查习惯。

# 为什么企业需要关注生成式引擎检索的内容结构化设计指南

## 背景观察一
很多团队平时写文章喜欢铺陈宏大叙事却忽略了读者真正关心的问题背景。

## 背景观察二
另一些作者习惯把大量背景感想堆在一起但没有留下任何可核对的具体细节。

## 背景观察三
如果缺少明确的信息组织层次读者往往很难在短时间内抓住文章想表达的重点。

## 背景观察四
日常审稿时我们也经常看到段落之间缺乏清晰衔接和具体业务边界的泛泛讨论。

## 背景观察五
因此我们需要重新审视日常内容编辑流程并逐步改善页面整体的表达清晰度。
MD;
        $r55 = $this->analyzer->analyze($zeroReady, ['has_entity_fact_card' => true]);
        $this->assertLessThan(20.0, $r55['paragraphs']['direct_ready_rate_pct']);
        $this->assertSame(55, $r55['readiness_cap']);
        $this->assertLessThanOrEqual(55, $r55['dimensions']['citability_extractability']['score']);
        $this->assertLessThanOrEqual(55, $r55['overall_score']);
        $this->assertSame('D', $r55['grade']);

        // 2) 1/4 段就绪 (25% in [20%, 40%)) -> 硬封顶 72 (最高 C 级)
        $rate25 = <<<'MD'
- **SEO Title**: 企业知识库向量检索切分策略选型与日常维护操作指南
- **Meta Description**: 梳理企业知识库文档切分的核心概念、常见实施环节与维护检查要点，帮助技术团队理解不同文档格式在检索系统中的基础表现并持续优化内容结构质量。

# 企业知识库向量检索切分策略选型与日常维护操作指南

知识库切片策略是指将长文档按语义边界拆分为 300 字至 600 字独立检索单元的处理机制，可将召回准确率稳定在较高区间。

## 常见误区说明
不少团队在初期导入文档时没有关注标题层级与段落衔接的完整性。

## 团队协作建议
编辑与开发应当定期沟通文档格式约定以减少后续手工清理负担。

## 日常巡检安排
定期回顾历史稿件有助于发现表述含糊或信息陈旧的段落并及时修订。
MD;
        $r72 = $this->analyzer->analyze($rate25, ['has_entity_fact_card' => true]);
        $this->assertSame(25.0, $r72['paragraphs']['direct_ready_rate_pct']);
        $this->assertSame(72, $r72['readiness_cap']);
        $this->assertLessThanOrEqual(72, $r72['dimensions']['citability_extractability']['score']);
        $this->assertLessThanOrEqual(72, $r72['overall_score']);
        $this->assertContains($r72['grade'], ['C', 'D']);

        // 3) 2/4 段就绪 (50% in [40%, 60%)) -> 硬封顶 85
        $rate50 = <<<'MD'
- **SEO Title**: 企业知识库向量检索切分策略选型与日常维护操作指南
- **Meta Description**: 梳理企业知识库文档切分的核心概念、常见实施环节与维护检查要点，帮助技术团队理解不同文档格式在检索系统中的基础表现并持续优化内容结构质量。

# 企业知识库向量检索切分策略选型与日常维护操作指南

知识库切片策略是指将长文档按语义边界拆分为 300 字至 600 字独立检索单元的处理机制，单次检索延迟可控制在 20ms 以内。

相比固定字节硬切分，按二级标题切分能减少 35% 的跨段上下文断裂，2026 年实测更适合技术手册。

## 团队协作建议
编辑与开发应当定期沟通文档格式约定以减少后续手工清理负担。

## 日常巡检安排
定期回顾历史稿件有助于发现表述含糊或信息陈旧的段落并及时修订。
MD;
        $r85 = $this->analyzer->analyze($rate50, ['has_entity_fact_card' => true]);
        $this->assertSame(50.0, $r85['paragraphs']['direct_ready_rate_pct']);
        $this->assertSame(85, $r85['readiness_cap']);
        $this->assertLessThanOrEqual(85, $r85['dimensions']['citability_extractability']['score']);
        $this->assertLessThanOrEqual(85, $r85['overall_score']);

        // 4) 3/4 段就绪 (75% >= 60%) -> 硬封顶 100
        $rate75 = <<<'MD'
- **SEO Title**: 企业知识库向量检索切分策略选型与日常维护操作指南
- **Meta Description**: 梳理企业知识库文档切分的核心概念、常见实施环节与维护检查要点，帮助技术团队理解不同文档格式在检索系统中的基础表现并持续优化内容结构质量。

# 企业知识库向量检索切分策略选型与日常维护操作指南

知识库切片策略是指将长文档按语义边界拆分为 300 字至 600 字独立检索单元的处理机制，单次检索延迟可控制在 20ms 以内。

相比固定字节硬切分，按二级标题切分能减少 35% 的跨段上下文断裂，2026 年实测更适合技术手册。

## 如何配置重叠窗口参数？
建议将相邻切片重叠窗口设为 60 字至 80 字，既保留指代上下文又避免索引体积膨胀超过 15%。

## 日常巡检安排
定期回顾历史稿件有助于发现表述含糊或信息陈旧的段落并及时修订。
MD;
        $r100 = $this->analyzer->analyze($rate75, ['has_entity_fact_card' => true]);
        $this->assertSame(75.0, $r100['paragraphs']['direct_ready_rate_pct']);
        $this->assertSame(100, $r100['readiness_cap']);
    }

    public function test_eight_evidence_blocks_detect_negative_cases_accurately(): void
    {
        $poor = <<<'MD'
## 某公司重磅发布全新一代智能营销方案

今天我们非常高兴地向大家介绍团队近期的一些思考与心路历程，欢迎持续关注后续动态。
MD;

        $result = $this->analyzer->analyze($poor);
        $this->assertSame(0, $result['evidence_blocks']['completed_count']);
        foreach ([
            'M1_query_aligned_h1',
            'M2_direct_answer_lead',
            'M3_key_facts_numbers',
            'M4_definition_scope',
            'M5_comparison_table',
            'M6_ordered_steps',
            'M7_attributed_quote',
            'M8_entity_fact_card',
        ] as $key) {
            $this->assertFalse($result['evidence_blocks'][$key]['present'], "{$key} 在残缺稿件上应判定为未完成");
        }
    }

    public function test_faq_ratio_guardrail_flags_above_25_percent_and_passes_at_or_below_25_percent(): void
    {
        $body = "# 本地部署工作台如何配置备份策略？\n\n"
            ."本地备份策略是指在升级或日常运维前对 SQLite 数据库与上传附件生成一致性快照的保护机制，可在 15 秒内完成恢复。\n\n"
            ."## 备份保留周期\n\n"
            .str_repeat('建议生产环境保留最近 7 天每日快照与最近 4 周归档文件，单份快照体积通常小于 50MB。', 4)
            ."\n\n## 常见问题（FAQ）\n\n";

        $shortFaq = $body.'**Q1: 备份是否中断线上访问？** 在线热备耗时小于 3 秒，不中断只读查询。';
        $passResult = $this->analyzer->analyze($shortFaq);
        $this->assertLessThanOrEqual(25.0, $passResult['metrics']['faq_ratio_pct']);
        $this->assertNotContains('faq_ratio_exceeded', array_column($passResult['issues'], 'code'));

        $heavyFaq = $body.str_repeat("**Q: 常见问题解答条目？** 这里是一段占篇幅很大的问答内容，用来模拟超过四分之一篇幅的纯问答堆砌段落。\n\n", 5);
        $failResult = $this->analyzer->analyze($heavyFaq);
        $this->assertGreaterThan(25.0, $failResult['metrics']['faq_ratio_pct']);
        $this->assertContains('faq_ratio_exceeded', array_column($failResult['issues'], 'code'));
    }

    public function test_negative_pivot_patterns_and_vague_hype_terms_are_detected(): void
    {
        $markdown = <<<'MD'
# 企业知识库选型指南

我们的产品拥有行业领先的架构与遥遥领先的推理速度，100%保证收录且全网最强。

GEO 优化不是简单堆砌关键词，而是通过结构化事实提升答案可抽取性；它并非传统买量，而是长期资产建设。
MD;

        $result = $this->analyzer->analyze($markdown);
        $issueCodes = array_column($result['issues'], 'code');

        $this->assertContains('vague_hype_terms', $issueCodes);
        $this->assertContains('negative_pivot_pattern', $issueCodes);
        $this->assertNotEmpty($result['metrics']['vague_hype_terms']);
        $this->assertGreaterThanOrEqual(2, count($result['metrics']['negative_pivot_matches']));
    }

    public function test_four_false_positive_boundary_protections(): void
    {
        // 边界 1：短中文（15 字无英文）必判 zh，绝不误判 en
        $shortZh = $this->analyzer->analyze('本地知识库支持离线加密备份恢复');
        $this->assertSame(15, mb_strlen('本地知识库支持离线加密备份恢复', 'UTF-8'));
        $this->assertSame('zh', $shortZh['lang']);

        // 纯英文对照判 en
        $pureEn = $this->analyzer->analyze('# What Is Generative Engine Optimization?'."\n\n".'Generative engine optimization is a structured content engineering framework that improves citation accuracy by 25% in 2026 benchmarks.');
        $this->assertSame('en', $pureEn['lang']);

        // 边界 2：> 300 字符后的两段式附录截断（附录中的夸张词不污染正文主体）
        $mainClean = "# 企业如何评估本地向量数据库延迟？\n\n"
            ."向量检索延迟是指从提交查询向量到返回前 10 条相似文本切片的端到端耗时，本地部署通常稳定在 15ms 以内。\n\n"
            ."## 测试基准环境\n\n"
            .str_repeat('在 8 核内存 16GB 的标准开发机上导入 5000 条技术切片后，连续执行 100 次冷热混合查询记录分位耗时。', 4);
        $this->assertGreaterThan(300, mb_strlen($mainClean, 'UTF-8'));

        $withAppendix = $mainClean."\n\n## 2. 补充说明与参考来源\n\n以下为内部自检备注：若正文出现全网最强、100%保证收录等禁用词须删除。";
        $truncatedResult = $this->analyzer->analyze($withAppendix);
        $this->assertTrue($truncatedResult['appendix_truncated']);
        $this->assertNotContains('vague_hype_terms', array_column($truncatedResult['issues'], 'code'));

        // 边界 3 + 边界 4：列表前缀 `- **Meta Description**: ...` + 「核心定位 / 更适合 / 是…平台」定义识别 + 1 H2 + 4 H3 合并分段不误报
        $mixedHeadingsMd = <<<'MD'
- **SEO Title**: 面向中小技术团队的本地文档协作工作台选型与实施指南
- **Meta Description**: 本文解析本地文档协作工作台的核心定位与适用团队边界，拆解权限隔离、版本快照、离线备份与检索延迟四项关键评估指标，帮助中小团队高效完成方案评估。

# 面向中小技术团队的本地文档协作工作台选型与实施指南

言及是一套本地优先的内容协作平台，核心定位是帮助技术团队管理结构化事实，更适合注重数据主权的自托管场景。

## 核心评估维度拆解

### 1. 多工作区租户数据隔离能力
每个工作区拥有独立的项目归属校验与加密凭据存储，跨工作区访问严格返回 404 状态码，保障 100% 边界清晰度。

### 2. 正文版本快照与回滚颗粒度
每次修改标题或正文自动递增版本号并保存完整快照，支持在 3 秒内对比任意两个历史版本的段落差异与元数据变更。

### 3. 本地备份恢复与无人值守升级
升级脚本在替换二进制文件前自动创建一致性数据库快照，若健康检查在 30 秒内未通过则自动回滚至升级前状态。

### 4. 确定性内容体检与链接规范核查
内置纯本地静态规则扫描器，在 10ms 内完成标题层级、带单位数字密度与链接协议核查，全程消耗 0 次外部模型调用。
MD;

        $boundaryResult = $this->analyzer->analyze($mixedHeadingsMd);
        $boundaryIssues = array_column($boundaryResult['issues'], 'code');

        $this->assertNotContains('missing_meta_description', $boundaryIssues, '带列表前缀的 Meta Description 必须被正确提取');
        $this->assertTrue($boundaryResult['evidence_blocks']['M4_definition_scope']['present'], '扩展中文定义句式必须被识别');
        $this->assertTrue($boundaryResult['evidence_blocks']['M2_direct_answer_lead']['present'], '首段是…平台/核心定位/更适合应识别为首屏直答');
        $this->assertSame(1, $boundaryResult['metrics']['h2_count']);
        $this->assertSame(4, $boundaryResult['metrics']['h3_count']);
        $this->assertSame('h2_h3_merged', $boundaryResult['metrics']['segmentation_mode']);
        $this->assertSame(5, $boundaryResult['metrics']['effective_section_headings']);
        $this->assertNotContains('long_unsegmented_sections', $boundaryIssues, '1 个 H2 + 4 个 H3 应按合并分段计算，不得误报长段未切分');
    }

    public function test_php85_utf8_cjk_urls_and_fullwidth_parentheses_remain_valid_utf8_and_detect_link_issues(): void
    {
        $markdown = <<<'MD'
# 技术文档链接规范测试指南

技术文档链接规范是指在公开网页中统一使用加密协议与描述性锚文本的发布准则，可提升 20% 抓取稳定性（2026 年样本内实测）。

请参考 **官方知识库（http://example.com/wiki/银杏叶提取物?utm_source=weekly）** 以及更多链接：
- [了解更多](https://example.com/docs/产品手册?utm_medium=nav)
- [点击这里](https://partner.example.org/报告/2026年度总结）
- [阅读全文](https://example.com/blog/部署指南)
- ![](https://example.com/assets/diagram.png)
MD;

        $result = $this->analyzer->analyze($markdown, [
            'site_domain' => 'example.com',
        ]);

        $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->assertIsString($encoded);
        $this->assertTrue(mb_check_encoding($encoded, 'UTF-8'));

        $issueCodes = array_column($result['issues'], 'code');
        $this->assertContains('insecure_http_links', $issueCodes);
        $this->assertContains('internal_link_utm_params', $issueCodes);
        $this->assertContains('generic_anchor_text', $issueCodes);
        $this->assertContains('images_missing_alt', $issueCodes);

        $parsedCjk = ArticleGeoReadinessAnalyzer::sanitizeAndParseUrl('https://example.com/wiki/银杏）');
        $this->assertNotNull($parsedCjk);
        $this->assertSame('example.com', $parsedCjk['host']);
        $this->assertSame('/wiki/银杏', $parsedCjk['path']);
        $this->assertTrue(mb_check_encoding($parsedCjk['path'], 'UTF-8'));
    }

    public function test_compare_computes_accurate_score_readiness_evidence_and_resolved_issue_deltas(): void
    {
        $before = <<<'MD'
## 某品牌重磅发布新一代产品

我们提供行业领先的服务，不是传统工具，而是全新体验，欢迎点击了解更多。
MD;

        $after = <<<'MD'
- **SEO Title**: 企业如何评估本地内容体检引擎？核心指标与三步接入指南
- **Meta Description**: 详解本地内容体检引擎的定义边界、四维评分权重对比表与三步实施清单，帮助团队在零模型费用前提下持续改进文章结构与可引用性。

# 企业如何评估本地内容体检引擎？核心指标与三步接入指南

本地内容体检引擎是一套零模型费用的确定性规则评估工具，可在 15ms 内扫描文章的四维指标与 8 类证据块完备度。

| 维度 | 权重 | 核心核查项 |
| --- | --- | --- |
| 可引用度 | 35% | 段落就绪率硬封顶与带单位数字密度 |
| 主题对齐 | 25% | 单 H1 问句意图与首屏直答 |

## 如何分三步接入现有审稿流？

1. 第一步：在保存草稿后调用只读体检接口核查 8 大证据块缺口。
2. 第二步：对照品牌已审批事实卡修正禁用误述与过期数值口径。

根据团队 2026 年公开工程规范指出：“所有公开技术文档在分发前均应通过确定性结构与事实基线核查。”
MD;

        $comparison = $this->analyzer->compare(
            ['body_markdown' => $before],
            ['body_markdown' => $after, 'options' => ['has_entity_fact_card' => true]],
        );

        $this->assertGreaterThan(30, $comparison['delta']['overall_score']);
        $this->assertSame('D', $comparison['delta']['grade_before']);
        $this->assertContains($comparison['delta']['grade_after'], ['A', 'B']);
        $this->assertGreaterThan(40.0, $comparison['delta']['direct_ready_rate_pct']);
        $this->assertGreaterThanOrEqual(6, $comparison['delta']['evidence_blocks']['completed_count_delta']);
        $this->assertContains('M1_query_aligned_h1', $comparison['delta']['evidence_blocks']['newly_completed']);
        $this->assertContains('M5_comparison_table', $comparison['delta']['evidence_blocks']['newly_completed']);
        $this->assertContains('missing_h1', $comparison['delta']['issues_resolved']);
        $this->assertContains('vague_hype_terms', $comparison['delta']['issues_resolved']);
        $this->assertContains('negative_pivot_pattern', $comparison['delta']['issues_resolved']);
        $this->assertFalse($comparison['before']['evidence_blocks']['M4_definition_scope']['present'], '“不是传统工具”否定句不得误判为正面定义');
    }

    public function test_html_mode_audits_document_metadata_schema_and_technical_compliance(): void
    {
        $incompleteHtml = <<<'HTML'
<!doctype html>
<html>
<head>
  <title>示例官网页面</title>
</head>
<body>
  <h1>企业知识库如何做结构化改造？</h1>
  <p>企业知识库结构化改造是指将散乱文档转化为具备定义、表格与带单位指标的可抽取页面，检索命中率在 2026 年实测提升 30%。</p>
  <img src="https://example.com/chart.png" alt="">
  <p><a href="https://authority.example.org/spec" rel="nofollow">公开技术规范</a></p>
  <footer>© 2022 Example Corp.</footer>
</body>
</html>
HTML;

        $result = $this->analyzer->analyze($incompleteHtml, [
            'site_domain' => 'example.com',
            'current_year' => 2026,
        ]);

        $this->assertSame('html', $result['format']);
        $codes = array_column($result['issues'], 'code');
        $this->assertContains('html_missing_lang', $codes);
        $this->assertContains('html_missing_viewport', $codes);
        $this->assertContains('html_missing_canonical', $codes);
        $this->assertContains('html_missing_open_graph', $codes);
        $this->assertContains('html_external_nofollow', $codes);
        $this->assertContains('html_missing_figure_caption', $codes);
        $this->assertContains('html_missing_visible_date', $codes);
        $this->assertContains('html_outdated_copyright_year', $codes);
        $this->assertContains('images_missing_alt', $codes);
    }

    public function test_markdown_tables_contribute_quantified_numbers_hype_and_negative_pivots_without_entering_paragraphs(): void
    {
        $markdown = <<<'MD'
# 企业部署方案对比说明

本文按部署架构与运维边界整理两类方案的核心差异供技术团队评估参考。

| 评估指标 | 本地自托管方案 | 传统外部方案 |
| --- | --- | --- |
| 检索响应耗时 | 平均延迟 12ms，单节点内存低于 256MB | 依赖公网往返约 180ms |
| 断网容灾能力 | 支持 72 小时本地队列，不是简单缓存，而是持久化日志 | 断网即停服 |
| 宣传口径核查 | 架构行业领先，全网最强 | 标准商业支持 |
MD;

        $result = $this->analyzer->analyze($markdown);
        $issueCodes = array_column($result['issues'], 'code');

        $this->assertSame(1, $result['metrics']['table_count']);
        $this->assertSame(1, $result['paragraphs']['total_count'], '表格行不得混入散文段落分母');
        $this->assertGreaterThanOrEqual(4, $result['metrics']['quantified_number_count'], '表格内的带单位数字必须被计入');
        $this->assertTrue($result['evidence_blocks']['M3_key_facts_numbers']['present']);
        $this->assertContains('vague_hype_terms', $issueCodes, '表格内的模糊夸张词必须被检出');
        $this->assertContains('行业领先', $result['metrics']['vague_hype_terms']);
        $this->assertContains('negative_pivot_pattern', $issueCodes, '表格内的否定转向句式必须被检出');
    }

    public function test_markdown_h1_numbers_and_volume_are_counted_once_without_duplication(): void
    {
        $markdown = <<<'MD'
# 提升 25% 检索命中率指南

结构化改写是指将长文按语义边界拆成独立知识单元的编辑方法。
MD;

        $result = $this->analyzer->analyze($markdown);
        $this->assertSame(1, $result['metrics']['quantified_number_count'], 'H1 中的带单位数字 25% 只能计数 1 次，不得因重复拼接翻倍');

        $onlyH1 = $this->analyzer->analyze('# 十个中文字符标题测试');
        $this->assertSame(10, $onlyH1['metrics']['volume'], '纯 H1 文本字数不得双倍计数');
    }
}
