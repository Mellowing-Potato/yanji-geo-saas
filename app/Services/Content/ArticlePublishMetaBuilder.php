<?php

namespace App\Services\Content;

use App\Models\Article;
use App\Models\Author;
use App\Models\Project;
use App\Services\Geo\ProjectContentEntityProfileService;
use App\Services\Geo\ProjectWritingGroundTruthBuilder;
use App\Support\TenantContext;
use Illuminate\Validation\ValidationException;

/**
 * M4：文章级确定性独立站 Publish Meta 与 Schema.org JSON-LD @graph 构建器（纯 PHP、零模型调用、零外部请求）。
 *
 * 铁律：
 * 1. 零编造红线：缺失 canonical_url / sameAs / contactPoint / bylineAuthor / meta_description 时绝不捏造，
 *    仅从已确认配置读取并把缺项记入 completeness_warnings；严禁把内部登录账号（User）或 @handle 当作公开作者/机构；
 * 2. XSS 防护：HTML 标签属性与标题统一经 htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') 转义，
 *    JSON-LD 采用 JSON_HEX_TAG 并显式兜底转义 '</' -> '<\/'，阻断 </script> 闭合注入；
 * 3. 确定性正文抽取：严格忽略 Markdown 代码围栏（``` / ~~~），按真实结构按需生成 HowTo / ItemList / FAQPage。
 */
final class ArticlePublishMetaBuilder
{
    private readonly ProjectContentEntityProfileService $entityProfileService;

    private readonly ProjectWritingGroundTruthBuilder $groundTruthBuilder;

    private readonly TitleGeoEvaluator $titleEvaluator;

    public function __construct(
        ?ProjectContentEntityProfileService $entityProfileService = null,
        ?ProjectWritingGroundTruthBuilder $groundTruthBuilder = null,
        ?TitleGeoEvaluator $titleEvaluator = null,
    ) {
        $this->entityProfileService = $entityProfileService ?? new ProjectContentEntityProfileService;
        $this->groundTruthBuilder = $groundTruthBuilder ?? new ProjectWritingGroundTruthBuilder($this->entityProfileService);
        $this->titleEvaluator = $titleEvaluator ?? new TitleGeoEvaluator;
    }

    /**
     * @return array<string, mixed>
     */
    public function build(Article $article, ?Project $project = null): array
    {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $article->tenant_id !== (int) $tenantId) {
            abort(404);
        }

        $resolvedProject = $project ?? Project::withoutGlobalScopes()
            ->where('tenant_id', (int) $article->tenant_id)
            ->whereKey((int) $article->project_id)
            ->firstOrFail();

        if ((int) $resolvedProject->tenant_id !== (int) $article->tenant_id) {
            abort(404);
        }

        $profile = $this->entityProfileService->resolve($resolvedProject);
        $groundTruth = $this->groundTruthBuilder->buildForProject($resolvedProject);
        $activeFactCards = is_array($groundTruth['active_fact_cards'] ?? null)
            ? $groundTruth['active_fact_cards']
            : [];

        $bodyMarkdown = (string) ($article->body_markdown ?? '');
        $nonFencedLines = $this->extractNonFencedLines($bodyMarkdown);
        $plainBody = implode("\n", $nonFencedLines);

        $warnings = [];

        $lang = $this->resolveLanguage((string) ($profile['target_market'] ?? 'domestic'), $plainBody, (string) ($article->title ?? ''));
        $rawTitle = trim((string) ($article->title ?? ''));
        $seoTitle = trim((string) ($article->seo_title ?? '')) ?: $rawTitle;
        $h1 = $this->extractFirstH1($nonFencedLines) ?: $rawTitle;

        if ($seoTitle === '') {
            $warnings[] = $this->warning('missing_seo_title', 'seo_title', '文章缺少标题与 SEO Title，发布前请补充主标题。');
        }

        $rawMetaDesc = trim((string) ($article->seo_description ?? ''));
        if ($rawMetaDesc === '') {
            $rawMetaDesc = trim((string) ($article->summary ?? ''));
        }

        $metaDescEquivLen = $this->titleEvaluator->zhEquivalentLength($rawMetaDesc);
        $metaDescChars = mb_strlen($rawMetaDesc, 'UTF-8');
        $metaDescTruncated = $rawMetaDesc !== '' && preg_match('/(?:\.{3}|…)$/u', $rawMetaDesc) === 1;

        if ($rawMetaDesc === '') {
            $warnings[] = $this->warning('missing_meta_description', 'meta_description', '缺少 seo_description 与摘要（summary），未自动编造描述。');
        } elseif ($metaDescTruncated) {
            $warnings[] = $this->warning('truncated_meta_description', 'meta_description', '当前 Meta Description 以省略号结尾，建议补全为完整结论句。');
        } elseif ($lang === 'zh-CN' && ($metaDescEquivLen < 45.0 || $metaDescEquivLen > 140.0)) {
            $warnings[] = $this->warning(
                'suboptimal_meta_description_length',
                'meta_description',
                sprintf('当前中文 Meta Description 等宽字数为 %.1f（推荐 70–120 字）。', $metaDescEquivLen),
            );
        } elseif ($lang === 'en' && ($metaDescChars < 80 || $metaDescChars > 170)) {
            $warnings[] = $this->warning(
                'suboptimal_meta_description_length',
                'meta_description',
                sprintf('当前英文 Meta Description 长度为 %d 字符（推荐 120–155 字符）。', $metaDescChars),
            );
        }

        $canonicalUrl = $this->validateHttpsPublicUrl($article->canonical_url, $warnings);
        $canonicalBaseUrl = $this->cleanPublicUrl($profile['canonical_base_url'] ?? null);
        $brandLogo = $this->cleanPublicUrl($profile['brand_logo'] ?? null);
        $articleOgImage = $this->cleanPublicUrl($article->og_image);
        $effectiveOgImage = $articleOgImage ?? $brandLogo;

        if ($effectiveOgImage === null) {
            $warnings[] = $this->warning('missing_og_image', 'og_image', '未配置文章封面图（og_image）或项目官方 Logo，已省略 og:image。');
        }

        $orgName = $this->resolveSafeOrganizationName($resolvedProject, $profile, $warnings);
        $ogTitle = trim((string) ($article->og_title ?? '')) ?: $seoTitle;
        $ogDescription = trim((string) ($article->og_description ?? '')) ?: $rawMetaDesc;

        $og = [
            'og:type' => 'article',
            'og:title' => $ogTitle !== '' ? $ogTitle : null,
            'og:description' => $ogDescription !== '' ? $ogDescription : null,
            'og:site_name' => $orgName !== '' ? $orgName : null,
            'og:image' => $effectiveOgImage,
            'og:url' => $canonicalUrl,
        ];

        $bylineAuthor = $this->resolveBylineAuthor($article);
        if ($bylineAuthor === null) {
            $warnings[] = $this->warning('missing_byline_author', 'byline_author_id', '文章尚未绑定公开署名作者（byline_author），未生成 Person 节点且未泄漏内部操作账号。');
        }

        if ($canonicalBaseUrl === null) {
            $warnings[] = $this->warning('missing_organization_url', 'canonical_base_url', '项目内容实体档案尚未配置官方规范基址（canonical_base_url），Organization/WebSite 未编造 url。');
        }

        $sameAs = is_array($profile['official_same_as'] ?? null) ? array_values($profile['official_same_as']) : [];
        if ($sameAs === []) {
            $warnings[] = $this->warning('missing_same_as', 'official_same_as', '项目内容实体档案尚未配置官方权威主页链接（sameAs），已省略该属性。');
        }

        $contactPoint = is_array($profile['contact_point'] ?? null) ? $profile['contact_point'] : null;
        if ($contactPoint === null) {
            $warnings[] = $this->warning('missing_contact_point', 'contact_point', '项目内容实体档案尚未配置公开联系口径（contactPoint），已省略该属性。');
        }

        $graphNodes = $this->buildJsonLdGraphNodes(
            article: $article,
            lang: $lang,
            seoTitle: $seoTitle,
            h1: $h1,
            metaDescription: $rawMetaDesc,
            canonicalUrl: $canonicalUrl,
            canonicalBaseUrl: $canonicalBaseUrl,
            orgName: $orgName,
            brandLogo: $brandLogo,
            effectiveOgImage: $effectiveOgImage,
            sameAs: $sameAs,
            contactPoint: $contactPoint,
            profile: $profile,
            bylineAuthor: $bylineAuthor,
            activeFactCards: $activeFactCards,
            nonFencedLines: $nonFencedLines,
        );

        $jsonLdGraph = [
            '@context' => 'https://schema.org',
            '@graph' => $graphNodes,
        ];

        $jsonLdJson = $this->encodeSafeJsonLd($jsonLdGraph);
        $headHtmlSnippet = $this->buildHeadHtmlSnippet(
            seoTitle: $seoTitle,
            metaDescription: $rawMetaDesc,
            canonicalUrl: $canonicalUrl,
            og: $og,
            jsonLdJson: $jsonLdJson,
        );

        return [
            'lang' => $lang,
            'seo_title' => $seoTitle,
            'h1' => $h1,
            'meta_description' => $rawMetaDesc !== '' ? $rawMetaDesc : null,
            'meta_description_info' => [
                'present' => $rawMetaDesc !== '',
                'chars' => $metaDescChars,
                'zh_equiv_len' => $metaDescEquivLen,
                'is_truncated' => $metaDescTruncated,
            ],
            'canonical_url' => $canonicalUrl,
            'og' => $og,
            'schema_types' => array_values(array_map(static fn (array $node): string => (string) $node['@type'], $graphNodes)),
            'json_ld_graph' => $jsonLdGraph,
            'json_ld_json' => $jsonLdJson,
            'head_html_snippet' => $headHtmlSnippet,
            'completeness_warnings' => $warnings,
        ];
    }

    /**
     * @param  list<string>  $sameAs
     * @param  array<string, mixed>|null  $contactPoint
     * @param  array<string, mixed>  $profile
     * @param  list<array<string, mixed>>  $activeFactCards
     * @param  list<string>  $nonFencedLines
     * @return list<array<string, mixed>>
     */
    private function buildJsonLdGraphNodes(
        Article $article,
        string $lang,
        string $seoTitle,
        string $h1,
        string $metaDescription,
        ?string $canonicalUrl,
        ?string $canonicalBaseUrl,
        string $orgName,
        ?string $brandLogo,
        ?string $effectiveOgImage,
        array $sameAs,
        ?array $contactPoint,
        array $profile,
        ?Author $bylineAuthor,
        array $activeFactCards,
        array $nonFencedLines,
    ): array {
        $nodes = [];

        $baseIdPrefix = $canonicalBaseUrl !== null
            ? rtrim($canonicalBaseUrl, '/')
            : '';
        $articleIdPrefix = $canonicalUrl ?? ($baseIdPrefix !== '' ? $baseIdPrefix.'/articles/'.(int) $article->id : '');

        $orgId = ($baseIdPrefix !== '' ? $baseIdPrefix : '').'/#organization';
        $websiteId = ($baseIdPrefix !== '' ? $baseIdPrefix : '').'/#website';
        $articleNodeId = ($canonicalUrl !== null ? $canonicalUrl : '').'#article';

        // 1. Organization（严禁编造 url / sameAs / contactPoint / 个人 handle）
        $hasOrg = $orgName !== '';
        if ($hasOrg) {
            $orgNode = [
                '@type' => 'Organization',
                '@id' => $orgId,
                'name' => $orgName,
            ];

            $legalName = trim((string) ($profile['legal_name'] ?? ''));
            if ($legalName !== '' && $legalName !== $orgName) {
                $orgNode['legalName'] = $legalName;
            }

            $altNames = is_array($profile['effective_alternate_names'] ?? null)
                ? array_values(array_filter($profile['effective_alternate_names'], static fn ($v): bool => is_string($v) && trim($v) !== ''))
                : [];
            if ($altNames !== []) {
                $orgNode['alternateName'] = $altNames;
            }

            if ($canonicalBaseUrl !== null) {
                $orgNode['url'] = $canonicalBaseUrl;
            }

            if ($brandLogo !== null) {
                $orgNode['logo'] = [
                    '@type' => 'ImageObject',
                    'url' => $brandLogo,
                ];
            }

            if ($sameAs !== []) {
                $orgNode['sameAs'] = $sameAs;
            }

            $schemaContact = $this->buildSchemaContactPoint($contactPoint);
            if ($schemaContact !== null) {
                $orgNode['contactPoint'] = $schemaContact;
            }

            $knowsAbout = $this->extractVerifiedKnowsAbout($activeFactCards);
            if ($knowsAbout !== []) {
                $orgNode['knowsAbout'] = $knowsAbout;
            }

            $nodes[] = $orgNode;

            // 2. WebSite（关联 Organization @id，无 canonical_base_url 时绝不捏造 url）
            $websiteNode = [
                '@type' => 'WebSite',
                '@id' => $websiteId,
                'name' => $orgName,
                'inLanguage' => $lang,
                'publisher' => ['@id' => $orgId],
            ];
            if ($canonicalBaseUrl !== null) {
                $websiteNode['url'] = $canonicalBaseUrl;
            }
            $nodes[] = $websiteNode;
        }

        // 3. Person（仅当绑定同租户公开署名作者 bylineAuthor 时生成）
        $personId = null;
        if ($bylineAuthor !== null) {
            $personId = ($articleIdPrefix !== '' ? $articleIdPrefix : '').'#author-'.(int) $bylineAuthor->id;
            $personNode = [
                '@type' => 'Person',
                '@id' => $personId,
                'name' => trim((string) $bylineAuthor->name),
            ];

            $bio = trim((string) ($bylineAuthor->bio ?? ''));
            if ($bio !== '') {
                $personNode['description'] = $bio;
            }

            $authorUrl = $this->cleanPublicUrl($bylineAuthor->external_link);
            if ($authorUrl !== null) {
                $personNode['url'] = $authorUrl;
            }

            $authorAvatar = $this->cleanPublicUrl($bylineAuthor->avatar_url);
            if ($authorAvatar !== null) {
                $personNode['image'] = $authorAvatar;
            }

            if ($hasOrg) {
                $personNode['worksFor'] = ['@id' => $orgId];
            }

            $nodes[] = $personNode;
        }

        // 4. Article
        $headline = $h1 !== '' ? $h1 : $seoTitle;
        $articleNode = [
            '@type' => 'Article',
            '@id' => $articleNodeId,
            'headline' => $headline,
            'inLanguage' => $lang,
        ];

        if ($seoTitle !== '' && $seoTitle !== $headline) {
            $articleNode['name'] = $seoTitle;
        }
        if ($metaDescription !== '') {
            $articleNode['description'] = $metaDescription;
        }
        if ($canonicalUrl !== null) {
            $articleNode['url'] = $canonicalUrl;
            $articleNode['mainEntityOfPage'] = [
                '@type' => 'WebPage',
                '@id' => $canonicalUrl,
            ];
        }
        if ($effectiveOgImage !== null) {
            $articleNode['image'] = $effectiveOgImage;
        }
        if ($article->published_at !== null && $article->status === Article::STATUS_PUBLISHED) {
            $articleNode['datePublished'] = $article->published_at->toIso8601String();
        }
        if ($article->updated_at !== null) {
            $articleNode['dateModified'] = $article->updated_at->toIso8601String();
        }
        if ($personId !== null) {
            $articleNode['author'] = ['@id' => $personId];
        }
        if ($hasOrg) {
            $articleNode['publisher'] = ['@id' => $orgId];
            $articleNode['isPartOf'] = ['@id' => $websiteId];
        }

        $verifiedCitations = $this->extractVerifiedCitations($activeFactCards, $profile);
        if ($verifiedCitations !== []) {
            $articleNode['citation'] = $verifiedCitations;
        }

        $nodes[] = $articleNode;

        // 5. HowTo（仅当正文非 FAQ 区解析出 >= 2 步明确有序步骤时生成）
        $howToSteps = $this->extractHowToSteps($nonFencedLines);
        if (count($howToSteps) >= 2) {
            $nodes[] = [
                '@type' => 'HowTo',
                '@id' => ($canonicalUrl ?? '').'#howto',
                'name' => $howToSteps[0]['section_heading'] !== '' ? $howToSteps[0]['section_heading'] : $headline,
                'inLanguage' => $lang,
                'step' => array_values(array_map(static fn (array $step, int $idx): array => [
                    '@type' => 'HowToStep',
                    'position' => $idx + 1,
                    'name' => $step['name'],
                    'text' => $step['text'],
                ], $howToSteps, array_keys($howToSteps))),
            ];
        }

        // 6. ItemList（仅当 content_type 为 ranking / comparison 且解析出 >= 2 个明确条目时生成）
        $contentType = strtolower(trim((string) ($article->content_type ?? '')));
        if (in_array($contentType, ['ranking', 'comparison'], true)) {
            $listItems = $this->extractRankingOrComparisonItems($nonFencedLines, $headline);
            if (count($listItems) >= 2) {
                $nodes[] = [
                    '@type' => 'ItemList',
                    '@id' => ($canonicalUrl ?? '').'#itemlist',
                    'name' => $headline,
                    'numberOfItems' => count($listItems),
                    'itemListElement' => array_values(array_map(static fn (string $name, int $idx): array => [
                        '@type' => 'ListItem',
                        'position' => $idx + 1,
                        'name' => $name,
                    ], $listItems, array_keys($listItems))),
                ];
            }
        }

        // 7. FAQPage（仅当正文确定性解析出明确问答对时生成）
        $faqPairs = $this->extractFaqPairs($nonFencedLines);
        if ($faqPairs !== []) {
            $nodes[] = [
                '@type' => 'FAQPage',
                '@id' => ($canonicalUrl ?? '').'#faq',
                'inLanguage' => $lang,
                'mainEntity' => array_values(array_map(static fn (array $qa): array => [
                    '@type' => 'Question',
                    'name' => $qa['question'],
                    'acceptedAnswer' => [
                        '@type' => 'Answer',
                        'text' => $qa['answer'],
                    ],
                ], $faqPairs)),
            ];
        }

        return $nodes;
    }

    /**
     * 安全编码 JSON-LD：启用 JSON_HEX_TAG（将 < 与 > 编码为 \u003C / \u003E）并二次兜底转义 '</' -> '<\/'，
     * 彻底杜绝任何恶意标题/正文中的 </script> 闭合注入，同时保证 json_decode() 100% 合法还原。
     *
     * @param  array<string, mixed>  $graph
     */
    private function encodeSafeJsonLd(array $graph): string
    {
        $encoded = json_encode(
            $graph,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_THROW_ON_ERROR,
        );

        return str_replace('</', '<\/', $encoded);
    }

    /**
     * @param  array<string, ?string>  $og
     */
    private function buildHeadHtmlSnippet(
        string $seoTitle,
        string $metaDescription,
        ?string $canonicalUrl,
        array $og,
        string $jsonLdJson,
    ): string {
        $lines = [];

        if ($seoTitle !== '') {
            $lines[] = '<title>'.$this->escHtml($seoTitle).'</title>';
        }
        if ($metaDescription !== '') {
            $lines[] = '<meta name="description" content="'.$this->escHtml($metaDescription).'">';
        }
        if ($canonicalUrl !== null) {
            $lines[] = '<link rel="canonical" href="'.$this->escHtml($canonicalUrl).'">';
        }

        foreach ($og as $property => $content) {
            if ($content === null || trim($content) === '') {
                continue;
            }
            $lines[] = '<meta property="'.$this->escHtml($property).'" content="'.$this->escHtml($content).'">';
        }

        $lines[] = '<script type="application/ld+json">';
        $lines[] = $jsonLdJson;
        $lines[] = '</script>';

        return implode("\n", $lines);
    }

    private function escHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * 逐行剥离 ``` / ~~~ 代码围栏内容，防止代码示例污染 H1 / HowTo / ItemList / FAQ 抽取。
     *
     * @return list<string>
     */
    private function extractNonFencedLines(string $markdown): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $markdown);
        $lines = explode("\n", $normalized);
        $out = [];
        $inFence = false;
        $fenceChar = '';
        $fenceLen = 0;

        foreach ($lines as $line) {
            if (! $inFence) {
                if (preg_match('/^\s*(`{3,}|~{3,})/', $line, $m) === 1) {
                    $inFence = true;
                    $fenceChar = $m[1][0];
                    $fenceLen = strlen($m[1]);

                    continue;
                }
                $out[] = $line;
            } else {
                $closePattern = '/^\s*'.preg_quote($fenceChar, '/').'{'.$fenceLen.',}\s*$/';
                if (preg_match($closePattern, $line) === 1) {
                    $inFence = false;
                    $fenceChar = '';
                    $fenceLen = 0;
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $lines
     */
    private function extractFirstH1(array $lines): string
    {
        foreach ($lines as $line) {
            if (preg_match('/^\s*#\s+(.+?)\s*#*\s*$/u', $line, $m) === 1) {
                return $this->cleanInlineMarkdown($m[1]);
            }
        }

        return '';
    }

    /**
     * 提取正文非 FAQ、非纯榜单盘点区域内的连续有序步骤（至少 2 步才返回；优先选择含步骤/操作线索的小节）。
     *
     * @param  list<string>  $lines
     * @return list<array{section_heading: string, name: string, text: string}>
     */
    private function extractHowToSteps(array $lines): array
    {
        $currentHeading = '';
        $inFaqOrRoundup = false;
        $groups = [];
        $currentGroup = [];

        $flushGroup = static function () use (&$groups, &$currentGroup, &$currentHeading): void {
            if (count($currentGroup) >= 2) {
                $isStepHeading = preg_match('/(?:步骤|流程|操作|实施|部署|搭建|排查|设置|指南|清单|如何|怎么|\bhow\b|\bsteps?\b|\bguide\b)/iu', $currentHeading) === 1;
                $groups[] = [
                    'priority' => $isStepHeading ? 1 : 0,
                    'items' => $currentGroup,
                ];
            }
            $currentGroup = [];
        };

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            if (preg_match('/^(#{1,4})\s+(.+?)\s*#*\s*$/u', $trimmed, $hm) === 1) {
                $flushGroup();
                $headingText = $this->cleanInlineMarkdown($hm[2]);
                $level = strlen($hm[1]);
                if ($level <= 2) {
                    $isPureRoundup = preg_match('/(?:方案盘点|榜单|排行榜|排名盘点|\bTop\s*\d+\b)/iu', $headingText) === 1
                        && preg_match('/(?:步骤|流程|操作|部署|实施)/iu', $headingText) !== 1;
                    $inFaqOrRoundup = $this->isFaqHeading($headingText) || $isPureRoundup;
                    $currentHeading = $headingText;
                }

                continue;
            }

            if ($inFaqOrRoundup) {
                continue;
            }

            if (preg_match('/^(\d+)[.、)\）]\s+(.+)$/u', $trimmed, $sm) === 1) {
                $rawBody = trim($sm[2]);
                $stepName = '';
                $stepText = $this->cleanInlineMarkdown($rawBody);

                if (preg_match('/^\*{2}([^*]+)\*{2}\s*[:：\-—]?\s*(.*)$/u', $rawBody, $bm) === 1) {
                    $stepName = $this->cleanInlineMarkdown($bm[1]);
                    $rest = $this->cleanInlineMarkdown($bm[2]);
                    $stepText = $rest !== '' ? $stepName.'：'.$rest : $stepName;
                } else {
                    $stepName = mb_strlen($stepText, 'UTF-8') > 36
                        ? mb_substr($stepText, 0, 36, 'UTF-8').'…'
                        : $stepText;
                }

                if ($stepText !== '') {
                    $currentGroup[] = [
                        'section_heading' => $currentHeading,
                        'name' => $stepName !== '' ? $stepName : '步骤 '.(count($currentGroup) + 1),
                        'text' => $stepText,
                    ];
                }

                continue;
            }

            $flushGroup();
        }

        $flushGroup();

        if ($groups === []) {
            return [];
        }

        usort($groups, static fn (array $a, array $b): int => ($b['priority'] <=> $a['priority']) ?: (count($b['items']) <=> count($a['items'])));

        return array_slice($groups[0]['items'], 0, 15);
    }

    /**
     * 为榜单/对比文章确定性抽取候选方案条目（优先提取明确编号方案或对比表列头/行首对象，过滤泛化表头词）。
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function extractRankingOrComparisonItems(array $lines, string $headline): array
    {
        $items = [];
        $seen = [];
        $inFaq = false;

        $pushItem = static function (string $raw) use (&$items, &$seen, $headline): void {
            $clean = trim($raw);
            if ($clean === '' || mb_strlen($clean, 'UTF-8') < 2 || mb_strlen($clean, 'UTF-8') > 80) {
                return;
            }
            if ($clean === $headline) {
                return;
            }
            if (preg_match('/^(?:对比维度|评估维度|维度|指标|项目|序号|排名|参数|说明|备注|常见问题|总结|结论|核心结论|适用场景|选型建议|---+|:-+:?)$/iu', $clean) === 1) {
                return;
            }
            $key = mb_strtolower($clean, 'UTF-8');
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $items[] = $clean;
        };

        // 1. 优先识别非步骤/非 FAQ 章节内的 H3 编号条目（如 "### 1. 青松数科企业版"）或加粗编号条目（"1. **青松数科企业版**：..."）
        $inNonItemSection = false;
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (preg_match('/^(#{2,3})\s+(.+?)\s*#*\s*$/u', $trimmed, $hm) === 1) {
                $headingText = $this->cleanInlineMarkdown($hm[2]);
                $level = strlen($hm[1]);
                if ($level === 2) {
                    $inFaq = $this->isFaqHeading($headingText);
                    $inNonItemSection = $inFaq || $this->isNonItemListSectionHeading($headingText);
                    if (! $inNonItemSection && preg_match('/^TOP\s*\d+\s*[.、:：\-—\s]\s*(.+)$/iu', $headingText, $tm) === 1) {
                        $pushItem($tm[1]);
                    }
                } elseif (! $inFaq && ! $inNonItemSection && preg_match('/^(?:TOP\s*\d+|\d+)\s*[.、:：\-—]\s*(.+)$/iu', $headingText, $nm) === 1) {
                    $candidate = trim($nm[1]);
                    if (! $this->isEditorialSectionName($candidate)) {
                        $pushItem($candidate);
                    }
                }

                continue;
            }

            if ($inFaq || $inNonItemSection) {
                continue;
            }

            if (preg_match('/^(?:\d+)[.、)\）]\s+\*{2}([^*\n]{2,60})\*{2}\s*[:：\-—]/u', $trimmed, $bm) === 1) {
                $pushItem($this->cleanInlineMarkdown($bm[1]));
            }
        }

        if (count($items) >= 2) {
            return array_slice($items, 0, 20);
        }

        // 2. 回退从标题 "A vs B" 或 Markdown 对比表表头提取对比对象
        if (preg_match('/[:：]\s*([^:：|]{2,40}?)\s+(?:vs\.?|VS\.?|对比|与)\s+([^?？|]{2,40})/u', $headline, $vm) === 1) {
            $pushItem($this->cleanInlineMarkdown($vm[1]));
            $pushItem($this->cleanInlineMarkdown($vm[2]));
        }

        if (count($items) < 2) {
            $lineCount = count($lines);
            for ($i = 0; $i < $lineCount - 1; $i++) {
                $headerLine = trim($lines[$i]);
                $sepLine = trim($lines[$i + 1]);
                if (str_contains($headerLine, '|') && preg_match('/^\|?\s*:?-{3,}:?\s*(?:\|\s*:?-{3,}:?\s*)+\|?$/', $sepLine) === 1) {
                    $cells = array_values(array_filter(array_map('trim', explode('|', trim($headerLine, '|')))));
                    if (count($cells) >= 3 && preg_match('/(?:维度|指标|项目|特性|能力|Criterion|Dimension|Feature)/iu', $cells[0]) === 1) {
                        foreach (array_slice($cells, 1) as $colHeader) {
                            $pushItem($this->cleanInlineMarkdown($colHeader));
                        }
                        if (count($items) >= 2) {
                            break;
                        }
                    }
                }
            }
        }

        return array_slice($items, 0, 20);
    }

    /**
     * 确定性抽取 FAQ 问答对：支持 FAQ 章节下的问句小标题 + 回答段，或显式 Q:/问： + A:/答： 对。
     *
     * @param  list<string>  $lines
     * @return list<array{question: string, answer: string}>
     */
    private function extractFaqPairs(array $lines): array
    {
        $pairs = [];
        $inFaqSection = false;
        $currentQuestion = '';
        $currentAnswerLines = [];

        $flushCurrent = function () use (&$pairs, &$currentQuestion, &$currentAnswerLines): void {
            $q = trim($currentQuestion);
            $a = trim(implode(' ', array_filter(array_map(
                fn (string $l): string => $this->cleanInlineMarkdown($l),
                $currentAnswerLines,
            ))));
            if ($q !== '' && $a !== '' && mb_strlen($a, 'UTF-8') >= 6) {
                $pairs[] = [
                    'question' => $q,
                    'answer' => $a,
                ];
            }
            $currentQuestion = '';
            $currentAnswerLines = [];
        };

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if (preg_match('/^(#{1,4})\s+(.+?)\s*#*\s*$/u', $trimmed, $hm) === 1) {
                $flushCurrent();
                $level = strlen($hm[1]);
                $headingText = $this->cleanInlineMarkdown($hm[2]);

                if ($level <= 2) {
                    $inFaqSection = $this->isFaqHeading($headingText);

                    continue;
                }

                if ($inFaqSection) {
                    $qText = preg_replace('/^(?:Q\d*\s*[:：.、\-—]\s*|问\s*[:：]\s*)/iu', '', $headingText) ?? $headingText;
                    $currentQuestion = trim($qText);
                }

                continue;
            }

            // 显式 Q: / 问： 行（可在任意节或 FAQ 节内）
            if (preg_match('/^(?:\*{0,2})(?:Q\d*|问|Question)\s*[:：]\s*(?:\*{0,2})\s*(.+)$/iu', $trimmed, $qm) === 1) {
                $flushCurrent();
                $currentQuestion = $this->cleanInlineMarkdown($qm[1]);

                continue;
            }

            if ($currentQuestion !== '') {
                if (preg_match('/^(?:\*{0,2})(?:A\d*|答|Answer)\s*[:：]\s*(?:\*{0,2})\s*(.+)$/iu', $trimmed, $am) === 1) {
                    $currentAnswerLines[] = $am[1];
                    $flushCurrent();

                    continue;
                }

                if ($inFaqSection && $trimmed !== '' && ! str_starts_with($trimmed, '|') && ! preg_match('/^-{3,}$/', $trimmed)) {
                    $currentAnswerLines[] = $trimmed;
                }
            }
        }

        $flushCurrent();

        return array_slice($pairs, 0, 15);
    }

    private function isFaqHeading(string $heading): bool
    {
        return preg_match('/(?:\bFAQ\b|常见问题|高频问题|常见疑问|问答汇总|\bQ\s*&\s*A\b|Frequently\s+Asked\s+Questions)/iu', $heading) === 1;
    }

    private function isEditorialSectionName(string $text): bool
    {
        return preg_match('/^(?:研究方法|评选维度|评估维度|选型标准|核心结论|适用场景|常见问题|FAQ|总结|概述|背景)/iu', $text) === 1;
    }

    private function isNonItemListSectionHeading(string $heading): bool
    {
        $core = preg_replace('/^(?:[0-9]+|[一二三四五六七八九十]+)\s*[.、:：)\）·\-—]\s*/u', '', trim($heading)) ?? trim($heading);

        return preg_match(
            '/(?:步骤|流程|操作指南|实施清单|检查清单|落地指南|研究方法|方法论|评选维度|评估维度|评估标准|核心结论|选型建议|总结|常见问题|\bFAQ\b|\bHow\s+to\b|\bSteps?\b)/iu',
            $core,
        ) === 1;
    }

    private function resolveLanguage(string $targetMarket, string $plainBody, string $title): string
    {
        $sample = trim($title."\n".$plainBody);
        $cjkCount = preg_match_all('/[\x{4E00}-\x{9FFF}]/u', $sample);
        $latinWords = preg_match_all('/[A-Za-z]{2,}/', $sample);

        if ($cjkCount === 0 && ($targetMarket === ProjectContentEntityProfileService::MARKET_GLOBAL || $latinWords > 0)) {
            return 'en';
        }

        if ($targetMarket === ProjectContentEntityProfileService::MARKET_GLOBAL && $latinWords > 0 && $cjkCount < max(6, (int) round($latinWords * 0.6))) {
            return 'en';
        }

        return 'zh-CN';
    }

    /**
     * @param  array<string, mixed>  $profile
     * @param  list<array{code: string, field: string, message: string}>  $warnings
     */
    private function resolveSafeOrganizationName(Project $project, array $profile, array &$warnings): string
    {
        $candidates = [
            trim((string) ($profile['brand_name'] ?? '')),
            trim((string) ($project->brand_name ?? '')),
            trim((string) ($profile['legal_name'] ?? '')),
            trim((string) ($project->name ?? '')),
        ];

        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }
            if (str_starts_with($candidate, '@')) {
                $warnings[] = $this->warning(
                    'organization_handle_rejected',
                    'organization.name',
                    "候选名称「{$candidate}」疑似个人账号 @handle，未写入 Organization.name。",
                );

                continue;
            }

            return $candidate;
        }

        $warnings[] = $this->warning('missing_organization_name', 'organization.name', '缺少有效的品牌或机构名称，未生成 Organization 节点。');

        return '';
    }

    private function resolveBylineAuthor(Article $article): ?Author
    {
        $bylineId = (int) ($article->byline_author_id ?? 0);
        if ($bylineId <= 0) {
            return null;
        }

        if ($article->relationLoaded('bylineAuthor')) {
            $loaded = $article->getRelation('bylineAuthor');
            if ($loaded instanceof Author && (int) $loaded->tenant_id === (int) $article->tenant_id && trim((string) $loaded->name) !== '') {
                return $loaded;
            }

            return null;
        }

        $found = Author::withoutGlobalScopes()
            ->where('tenant_id', (int) $article->tenant_id)
            ->whereKey($bylineId)
            ->first();

        return ($found !== null && trim((string) $found->name) !== '') ? $found : null;
    }

    /**
     * @param  list<array{code: string, field: string, message: string}>  $warnings
     */
    private function validateHttpsPublicUrl(mixed $rawUrl, array &$warnings): ?string
    {
        $trimmed = is_string($rawUrl) ? trim($rawUrl) : '';
        if ($trimmed === '') {
            $warnings[] = $this->warning('missing_canonical_url', 'canonical_url', '文章尚未设置规范链接（canonical_url），未编造 URL。');

            return null;
        }

        $valid = $this->cleanPublicUrl($trimmed);
        if ($valid === null) {
            $warnings[] = $this->warning('invalid_canonical_url', 'canonical_url', '文章当前 canonical_url 不是合法的公开链接，已自动忽略。');

            return null;
        }

        if (! str_starts_with(strtolower($valid), 'https://')) {
            $warnings[] = $this->warning('non_https_canonical_url', 'canonical_url', '文章 canonical_url 未使用 https:// 加密协议，独立站规范链接仅采纳 https 地址。');

            return null;
        }

        return $valid;
    }

    private function cleanPublicUrl(mixed $rawUrl): ?string
    {
        if (! is_string($rawUrl) || trim($rawUrl) === '') {
            return null;
        }

        try {
            return $this->entityProfileService->validateNullablePublicUrl($rawUrl, 'url');
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>|null  $contactPoint
     * @return array<string, string>|null
     */
    private function buildSchemaContactPoint(?array $contactPoint): ?array
    {
        if ($contactPoint === null) {
            return null;
        }

        $node = [
            '@type' => 'ContactPoint',
            'contactType' => trim((string) ($contactPoint['role'] ?? ''))
                ?: (trim((string) ($contactPoint['name'] ?? '')) ?: 'customer support'),
        ];

        if (! empty($contactPoint['name'])) {
            $node['name'] = (string) $contactPoint['name'];
        }
        if (! empty($contactPoint['email'])) {
            $node['email'] = (string) $contactPoint['email'];
        }
        if (! empty($contactPoint['phone'])) {
            $node['telephone'] = (string) $contactPoint['phone'];
        }
        $cpUrl = $this->cleanPublicUrl($contactPoint['url'] ?? null);
        if ($cpUrl !== null) {
            $node['url'] = $cpUrl;
        }
        if (! empty($contactPoint['location'])) {
            $node['areaServed'] = (string) $contactPoint['location'];
        }

        return (count($node) > 2 || trim((string) ($contactPoint['role'] ?? '')) !== '') ? $node : null;
    }

    /**
     * @param  list<array<string, mixed>>  $activeFactCards
     * @return list<string>
     */
    private function extractVerifiedKnowsAbout(array $activeFactCards): array
    {
        $topics = [];
        $seen = [];
        foreach ($activeFactCards as $card) {
            $predicate = trim((string) ($card['predicate'] ?? $card['fact_key'] ?? ''));
            $subject = trim((string) ($card['subject'] ?? ''));
            $key = $predicate !== '' ? $predicate : $subject;
            if ($key === '' || mb_strlen($key, 'UTF-8') > 80) {
                continue;
            }
            $folded = mb_strtolower($key, 'UTF-8');
            if (isset($seen[$folded])) {
                continue;
            }
            $seen[$folded] = true;
            $topics[] = $key;
            if (count($topics) >= 10) {
                break;
            }
        }

        return $topics;
    }

    /**
     * 从项目生效品牌事实卡与 L1 已核实引语中提取已校验公开出处 URL（零编造）。
     *
     * @param  list<array<string, mixed>>  $activeFactCards
     * @param  array<string, mixed>  $profile
     * @return list<string>
     */
    private function extractVerifiedCitations(array $activeFactCards, array $profile): array
    {
        $urls = [];
        $seen = [];

        foreach ($activeFactCards as $card) {
            $url = $this->cleanPublicUrl($card['evidence_url'] ?? null);
            if ($url !== null && ! isset($seen[$url])) {
                $seen[$url] = true;
                $urls[] = $url;
            }
        }

        $quotes = is_array($profile['attributed_quotes'] ?? null) ? $profile['attributed_quotes'] : [];
        foreach ($quotes as $quote) {
            if (($quote['verification_tier'] ?? '') !== ProjectContentEntityProfileService::QUOTE_TIER_L1) {
                continue;
            }
            $url = $this->cleanPublicUrl($quote['source_url'] ?? null);
            if ($url !== null && ! isset($seen[$url])) {
                $seen[$url] = true;
                $urls[] = $url;
            }
        }

        return array_slice($urls, 0, 15);
    }

    private function cleanInlineMarkdown(string $text): string
    {
        $cleaned = preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', '$1', $text) ?? $text;
        $cleaned = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/`([^`]+)`/u', '$1', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/(\*{1,3}|_{1,3}|~~)(.+?)\1/u', '$2', $cleaned) ?? $cleaned;

        return trim(preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned);
    }

    /**
     * @return array{code: string, field: string, message: string}
     */
    private function warning(string $code, string $field, string $message): array
    {
        return [
            'code' => $code,
            'field' => $field,
            'message' => $message,
        ];
    }
}
