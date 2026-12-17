<?php

namespace Tests\Feature;

use App\Services\DTOs\SkillBrief;
use App\Services\SkillAgent\SkillAgentRunnerService;
use App\Services\SkillAgent\SkillDeliveryAssembler;
use Tests\TestCase;

/**
 * 交付内容组装 · 特征化测试（计划 §7 第 3 步：`SkillAgentRunnerService` 按职责拆小的第六桶）。
 *
 * 模型产出之后、交给渲染脚本与文章库之前的那几件纯准备工作搬进了 `SkillDeliveryAssembler`：
 * 补品牌字段 / 全景输入补齐 / 注入表头、把 explainer 结构化输出拼成可发布正文、
 * 给质量报告补两条 publishable 检查、按谱顺序拼 markdown 报告。
 *
 * 冻结的是"交付出去的东西长什么样"：正文拼法、字符数闸、品牌字段补齐、没写完的节怎么标注。
 */
class SkillDeliveryAssemblerTest extends TestCase
{
    private function brief(): SkillBrief
    {
        return new SkillBrief(
            skillId: 'yao-geo-explainer-builder',
            projectId: 1,
            userId: 2,
            fields: ['brand_name' => '示例品牌', 'brand_url' => 'https://example.test'],
            query: null,
        );
    }

    public function test_publishable_article_content_is_frozen(): void
    {
        $assembler = app(SkillDeliveryAssembler::class);

        $content = $assembler->publishableArticleContent('yao-geo-explainer-builder', [
            'title' => '示例标题',
            'article_sections' => [
                ['heading' => '第一节', 'body' => '第一段正文。'],
                ['heading' => '第二节', 'body' => ['第二段第一句。', '第二段第二句。']],
            ],
        ], 'FALLBACK');

        $this->assertSame(
            "# 示例标题\n\n## 第一节\n\n第一段正文。\n\n## 第二节\n\n第二段第一句。\n\n第二段第二句。\n",
            $content,
        );

        // paragraphs 形状（另一种节结构）同样要认
        $paragraphs = $assembler->publishableArticleContent('yao-geo-explainer-builder', [
            'title' => 'T',
            'article_sections' => [['heading' => 'H', 'paragraphs' => ['p1', 'p2']]],
        ], 'FALLBACK');
        $this->assertStringContainsString('## H', $paragraphs);
        $this->assertStringContainsString('p1', $paragraphs);
        $this->assertStringContainsString('p2', $paragraphs);

        // 只对 explainer 生效；标题或分节缺失时一律回落到 fallback（不许拼出半截正文）
        $this->assertSame('FALLBACK', $assembler->publishableArticleContent('yao-geo-panorama-audit', ['title' => 'T', 'article_sections' => [['heading' => 'H', 'body' => 'B']]], 'FALLBACK'));
        $this->assertSame('FALLBACK', $assembler->publishableArticleContent('yao-geo-explainer-builder', ['article_sections' => [['heading' => 'H', 'body' => 'B']]], 'FALLBACK'));
    }

    public function test_publishable_article_checks_are_frozen(): void
    {
        $assembler = app(SkillDeliveryAssembler::class);
        $report = ['passed' => true, 'score' => 80, 'checks' => [['name' => '内容长度', 'passed' => true]]];

        // 2500 字（去空白后）落在 2000–4000 区间 → 字符数检查通过
        $ok = $assembler->withPublishableChecks($report, 'yao-geo-explainer-builder', str_repeat('字', 2500));
        $chars = collect($ok['checks'])->firstWhere('name', 'publishable_article_2000_to_4000_chars');
        $this->assertSame(2500, $chars['chars']);
        $this->assertTrue($chars['passed']);
        $this->assertSame(2000, $chars['minimum']);
        $this->assertSame(4000, $chars['maximum']);
        // 还必须有"正文与审查一致"这条；它没通过时整份报告判不通过并给出待办
        $this->assertFalse($ok['passed'], '新增检查未通过时报告不能判通过');
        $this->assertContains('publishable_article_matches_review', $ok['issues']);
        $this->assertSame('修复后重新检查', $ok['next_action']);

        $short = $assembler->withPublishableChecks($report, 'yao-geo-explainer-builder', str_repeat('字', 1500));
        $this->assertContains('publishable_article_2000_to_4000_chars', $short['issues'], '低于 2000 字必须进待办');

        // 非 explainer 技能不动报告
        $untouched = $assembler->withPublishableChecks($report, 'yao-geo-panorama-audit', '短');
        $this->assertSame($report, $untouched);
    }

    public function test_brand_enrichment_fills_only_missing_fields(): void
    {
        $assembler = app(SkillDeliveryAssembler::class);

        $filled = $assembler->enrichWithBrandInfo([], $this->brief());
        $this->assertSame('示例品牌', $filled['brand_name']);
        $this->assertSame('示例品牌', $filled['brand']);
        $this->assertSame('https://example.test', $filled['brand_url']);
        $this->assertSame('https://example.test', $filled['website']);
        $this->assertArrayHasKey('generated_at', $filled);
        $this->assertArrayHasKey('report_date', $filled);

        // 已有值不许被覆盖（用户填的优先）
        $kept = $assembler->enrichWithBrandInfo(['brand_name' => '已有', 'website' => 'https://existing.test'], $this->brief());
        $this->assertSame('已有', $kept['brand_name']);
        $this->assertSame('https://existing.test', $kept['website']);
        $this->assertSame('示例品牌', $kept['brand'], '没填过的字段照常补上');
    }

    public function test_markdown_report_assembly_marks_unfinished_sections(): void
    {
        $assembler = app(SkillDeliveryAssembler::class);
        $specs = [
            ['key' => 'one', 'label' => '第一节', 'fields' => ['s1']],
            ['key' => 'two', 'label' => '第二节', 'fields' => ['s2']],
            ['key' => 'three', 'label' => '第三节', 'fields' => ['s3']],
        ];

        // 按谱顺序拼（不是按写完顺序）；没写完但有半截的节要显式标注
        $report = $assembler->assembleMarkdownReport($specs, ['s1' => '第一节正文', 's2' => '第二节正文'], ['three' => '半截内容']);
        $this->assertSame(
            "第一节正文\n\n第二节正文\n\n> ⚠️ 「第三节」这一节没有写完，以下是已经写出来的部分。\n\n半截内容",
            $report,
        );

        // 没有半截就整节跳过 —— 绝不能不加标记地混进去
        $this->assertSame('第一节正文', $assembler->assembleMarkdownReport($specs, ['s1' => '第一节正文'], []));
    }

    public function test_prepare_structured_input_injects_headers_and_publishable_body(): void
    {
        $assembler = app(SkillDeliveryAssembler::class);
        $brief = $this->brief();

        $prepared = $assembler->prepareStructuredInput(['title' => 'T'], $brief);
        $this->assertSame(['title', 'brand_name', 'brand', 'brand_url', 'website', 'generated_at', 'report_date', '_user_provided_facts', 'publishable_article_markdown'], array_keys($prepared));
        $this->assertIsArray($prepared['_user_provided_facts'], '用户提供的事实要单独留一份给渲染与核对');
        $this->assertArrayHasKey('publishable_article_markdown', $prepared);
    }

    /** 服务侧可见行为不变（`buildPublishableArticleContent` 是公开入口，测试直接调它）。 */
    public function test_service_public_entry_point_is_unchanged(): void
    {
        $service = app(SkillAgentRunnerService::class);

        $content = $service->buildPublishableArticleContent('yao-geo-explainer-builder', [
            'title' => 'GEO 服务是什么',
            'core_answer' => '这是直接回答。',
            'article_sections' => [
                ['heading' => '第一节', 'paragraphs' => ['第一段。', '第二段。']],
                ['heading' => '第二节', 'body' => '第三段。'],
            ],
        ], 'FALLBACK');

        $this->assertStringStartsWith('# GEO 服务是什么', $content);
        $this->assertStringContainsString('## 第一节', $content);
        $this->assertStringContainsString('第二段。', $content);
        $this->assertStringContainsString('第三段。', $content);
    }

    public function test_core_answer_check_supports_markdown_fallback_without_weakening_structured_contract(): void
    {
        $assembler = app(SkillDeliveryAssembler::class);
        $opening95 = str_repeat('字', 95);

        // 1. 纯 Markdown 兜底模式（structured 为空）提取标题后首段并执行同一 80–120 字校验
        $mdWithOpening = "# 示例标题\n\n{$opening95}\n\n## 一、详细说明\n\n更多内容。";
        $fallbackOk = $assembler->coreAnswerCheck([], $mdWithOpening);
        $this->assertTrue($fallbackOk['passed']);
        $this->assertSame(95, $fallbackOk['chars']);

        // 2. 显式「## 核心回答」小节优先被提取
        $mdWithHeading = "# 示例标题\n\n导语很短。\n\n## 核心回答\n\n**{$opening95}**\n\n## 二、展开";
        $headingOk = $assembler->coreAnswerCheck([], $mdWithHeading);
        $this->assertTrue($headingOk['passed']);
        $this->assertSame(95, $headingOk['chars']);

        // 3. 兜底模式下字数不足 80 或超过 120 依然必须判不通过（不放宽闸门）
        $tooShort = $assembler->coreAnswerCheck([], "# 标题\n\n".str_repeat('短', 40)."\n\n## 节");
        $this->assertFalse($tooShort['passed']);
        $this->assertSame(40, $tooShort['chars']);

        $tooLong = $assembler->coreAnswerCheck([], "# 标题\n\n".str_repeat('长', 150)."\n\n## 节");
        $this->assertFalse($tooLong['passed']);
        $this->assertSame(150, $tooLong['chars']);

        // 4. 结构化渲染模式（structured 非空但缺少 core_answer）绝不回落到 Markdown 放行
        $structuredMissing = $assembler->coreAnswerCheck(['title' => '示例标题'], $mdWithOpening);
        $this->assertFalse($structuredMissing['passed']);
        $this->assertSame(0, $structuredMissing['chars']);

        // 5. withPublishableChecks 在纯 Markdown 兜底模式（structured 为空）必须透传 $content 进行首段核验
        $mdArticle = "# 示例标题\n\n{$opening95}\n\n## 一、展开\n\n".str_repeat('正', 2400);
        $checked = $assembler->withPublishableChecks(
            ['passed' => true, 'checks' => [], 'publishable_article_sha256' => hash('sha256', $mdArticle)],
            'yao-geo-explainer-builder',
            $mdArticle,
            [],
        );
        $coreEntry = collect($checked['checks'])->firstWhere('name', 'core_answer_80_to_120_chars');
        $this->assertIsArray($coreEntry);
        $this->assertTrue($coreEntry['passed'], 'withPublishableChecks must pass $content to coreAnswerCheck in fallback mode');
        $this->assertSame(95, $coreEntry['chars']);
        $this->assertTrue($checked['passed']);
    }

    public function test_comparison_and_ranking_strip_editorial_appendices_and_fallback_safely_when_unmarked(): void
    {
        $assembler = app(SkillDeliveryAssembler::class);

        $comparisonBody = "## 第一部分：内容主体\n\n"
            ."# 2026 企业私有化知识库对比：青松数科 vs 传统文档库\n\n"
            ."青松数科是一款面向中型研发团队的自部署知识协同系统，支持细粒度权限隔离与结构化检索；传统文档库更侧重静态归档与目录浏览，在多租户审计与问答抽取上需要额外插件配合。\n\n"
            ."## 核心能力对比表\n\n"
            ."| 对比维度 | 青松数科 | 传统文档库 |\n"
            ."| --- | --- | --- |\n"
            ."| 部署方式 | 支持单机免容器与私有云自部署 | 依赖独立数据库与外部搜索组件 |\n"
            ."| 权限边界 | 工作区级强隔离与字段脱敏 | 目录级共享为主 |\n\n"
            ."## 适用场景建议\n\n"
            ."1. 需要内网合规审计的研发与交付团队优先评估青松数科。\n"
            ."2. 仅做静态规章归档且无检索问答需求的小团队可维持传统文档库。\n";

        $comparisonWithAppendix = $comparisonBody
            ."\n---\n\n"
            ."## 第二部分：补充说明与参考来源\n\n"
            ."| 来源编号 | 类型 | 说明 |\n| --- | --- | --- |\n| S1 | 用户提交资料 | 待外部核验 |\n\n"
            ."## 发布前自检清单\n\n"
            ."- [x] 未编造第三方市场份额百分比\n";

        $cleanComparison = $assembler->publishableArticleContent(
            'yao-geo-comparison-builder',
            [],
            $comparisonWithAppendix,
        );

        $this->assertStringStartsWith('# 2026 企业私有化知识库对比：青松数科 vs 传统文档库', $cleanComparison);
        $this->assertStringNotContainsString('第一部分：内容主体', $cleanComparison);
        $this->assertStringContainsString('| 部署方式 | 支持单机免容器与私有云自部署 |', $cleanComparison);
        $this->assertStringNotContainsString('补充说明与参考来源', $cleanComparison);
        $this->assertStringNotContainsString('发布前自检清单', $cleanComparison);

        $rankingWithNumberedAppendix = "# 2026 离散制造设备协同系统选型盘点\n\n"
            ."离散制造设备协同系统是指连接车间排程、工艺主数据与异常留痕的工业软件方案。本文按部署门槛、主数据兼容度与审计可追溯性三个公开维度梳理常见方案选型要点，帮助制造数字化团队建立清晰评估基线。\n\n"
            ."## 一、评选维度与评估前提\n\n"
            ."评估聚焦三个可核验工程指标：单厂区初始化步骤数、标准接口协议覆盖数与角色审计粒度。\n\n"
            ."## 二、代表性方案适用场景梳理\n\n"
            ."1. **云帆智造协同版**：适用于多工序离散装配车间，内置 12 类标准工艺模板。\n"
            ."2. **通用开源工单套件**：适用于单产线轻量报工，需自行扩展工艺版本校验。\n\n"
            ."## 五、研究依据与参考来源\n\n"
            ."- 本报告仅引用用户提交参数，未采样外部非公开报价。\n\n"
            ."## 六、需要用户补充确认的信息\n\n"
            ."- 请在正式发布前补充实施案例授权编号。\n";

        $cleanRanking = $assembler->publishableArticleContent(
            'yao-geo-ranking-article-builder',
            [],
            $rankingWithNumberedAppendix,
        );

        $this->assertStringStartsWith('# 2026 离散制造设备协同系统选型盘点', $cleanRanking);
        $this->assertStringContainsString('## 二、代表性方案适用场景梳理', $cleanRanking);
        $this->assertStringNotContainsString('研究依据与参考来源', $cleanRanking);
        $this->assertStringNotContainsString('需要用户补充确认的信息', $cleanRanking);

        // 无两段式边界标记时安全回退原全文，不丢任何正文
        $unmarkedMarkdown = "# 纯正文对比稿\n\n这是一篇没有附录分界标题的完整对比文章正文，包含核心定义、适用范围与选型结论。";
        $this->assertSame(
            $unmarkedMarkdown,
            $assembler->publishableArticleContent('yao-geo-comparison-builder', [], $unmarkedMarkdown),
        );

        // 当 fallback 为原始 JSON 或空串而 structured 含 sections 时，自动提取非附录章节拼成正文
        $structuredRanking = [
            'title' => '2026 团队知识工具盘点',
            'sections' => [
                ['title' => '核心选型标准', 'paragraphs' => ['围绕部署成本、权限隔离与检索准确度三个维度评估。']],
                ['title' => '方案盘点与适用团队', 'paragraphs' => ['自部署方案适合看重数据边界的团队。']],
                ['title' => '补充说明与参考来源', 'paragraphs' => ['内部来源台账，不应进入公开发布正文。']],
            ],
        ];
        $fromStructured = $assembler->publishableArticleContent(
            'yao-geo-ranking-article-builder',
            $structuredRanking,
            '{"title":"2026 团队知识工具盘点"}',
        );
        $this->assertStringStartsWith('# 2026 团队知识工具盘点', $fromStructured);
        $this->assertStringContainsString('## 方案盘点与适用团队', $fromStructured);
        $this->assertStringNotContainsString('内部来源台账', $fromStructured);
    }
}
