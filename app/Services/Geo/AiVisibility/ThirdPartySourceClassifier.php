<?php

namespace App\Services\Geo\AiVisibility;

/**
 * 多平台第三方信源确定性分类器与公开链接规范化器（零模型调用、零外部依赖）。
 *
 * 设计原则：
 *  - 同时覆盖中文主流平台、东南亚（新马）与海外全球主流平台，绝不锁定单一地区或单一行业；
 *  - 品牌官网（ownership=brand）与竞品官网（ownership=competitor）优先级高于第三方规则；
 *  - 未命中已知平台规则的外部域名诚实归类为「其他第三方站点」，绝不编造行业标签或权威分。
 */
final class ThirdPartySourceClassifier
{
    public const CAT_OFFICIAL_BRAND = 'official_brand';

    public const CAT_OFFICIAL_ACCOUNT_SOCIAL = 'official_account_social';

    public const CAT_VERTICAL_INDUSTRY_MEDIA = 'vertical_industry_media';

    public const CAT_ENCYCLOPEDIA_REFERENCE = 'encyclopedia_reference';

    public const CAT_NEWS_PORTAL = 'news_portal';

    public const CAT_ECOMMERCE_MARKETPLACE = 'ecommerce_marketplace';

    public const CAT_COMPETITOR_OFFICIAL = 'competitor_official';

    public const CAT_OTHER_THIRD_PARTY = 'other_third_party';

    /** @var array<string, array{label: string, is_third_party: bool, order: int}> */
    public const CATEGORY_META = [
        self::CAT_OFFICIAL_BRAND => [
            'label' => '品牌官网与自有域名',
            'is_third_party' => false,
            'order' => 1,
        ],
        self::CAT_OFFICIAL_ACCOUNT_SOCIAL => [
            'label' => '官号与内容社区',
            'is_third_party' => true,
            'order' => 2,
        ],
        self::CAT_VERTICAL_INDUSTRY_MEDIA => [
            'label' => '垂媒与行业评测',
            'is_third_party' => true,
            'order' => 3,
        ],
        self::CAT_ENCYCLOPEDIA_REFERENCE => [
            'label' => '百科、词条与权威机构',
            'is_third_party' => true,
            'order' => 4,
        ],
        self::CAT_NEWS_PORTAL => [
            'label' => '综合新闻门户',
            'is_third_party' => true,
            'order' => 5,
        ],
        self::CAT_ECOMMERCE_MARKETPLACE => [
            'label' => '电商与交易平台',
            'is_third_party' => true,
            'order' => 6,
        ],
        self::CAT_COMPETITOR_OFFICIAL => [
            'label' => '竞品官网域名',
            'is_third_party' => false,
            'order' => 7,
        ],
        self::CAT_OTHER_THIRD_PARTY => [
            'label' => '其他第三方站点',
            'is_third_party' => true,
            'order' => 8,
        ],
    ];

    /**
     * 精确/子域名优先规则（按最长后缀匹配，确保 mp.weixin.qq.com 优先于 qq.com，
     * baike.baidu.com 与 baijiahao.baidu.com 优先于 baidu.com）。
     *
     * @var array<string, array{category: string, platform: string}>
     */
    private const HOST_RULES = [
        // ── 官号与内容社区（中文 + 东南亚 + 全球）──
        'mp.weixin.qq.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '微信公众号'],
        'weixin.qq.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '微信生态'],
        'baijiahao.baidu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '百家号'],
        'zhihu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '知乎'],
        'xiaohongshu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '小红书'],
        'xhslink.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '小红书'],
        'weibo.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '微博'],
        'weibo.cn' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '微博'],
        'toutiao.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '今日头条'],
        'douyin.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '抖音'],
        'bilibili.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '哔哩哔哩'],
        'jianshu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '简书'],
        'csdn.net' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'CSDN'],
        'juejin.cn' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '稀土掘金'],
        'cnblogs.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '博客园'],
        'douban.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '豆瓣'],
        'xueqiu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '雪球'],
        'medium.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'Medium'],
        'substack.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'Substack'],
        'linkedin.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'LinkedIn'],
        'reddit.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'Reddit'],
        'quora.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'Quora'],
        'youtube.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'YouTube'],
        'youtu.be' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'YouTube'],
        'x.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'X (Twitter)'],
        'twitter.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'X (Twitter)'],
        'facebook.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'Facebook'],
        'instagram.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'Instagram'],
        'threads.net' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'Threads'],
        'tiktok.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'TikTok'],
        'lemon8-app.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'Lemon8'],
        'hardwarezone.com.sg' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'HardwareZone SG'],
        'lowyat.net' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'Lowyat MY'],

        // ── 百科、词条与权威参考 ──
        'baike.baidu.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '百度百科'],
        'baike.sogou.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '搜狗百科'],
        'baike.so.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '360 百科'],
        'wikipedia.org' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'Wikipedia'],
        'wikidata.org' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'Wikidata'],
        'github.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'GitHub'],
        'readthedocs.io' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'Read the Docs'],
        'developer.mozilla.org' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'MDN'],
        'stackoverflow.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'Stack Overflow'],

        // ── 垂媒与行业评测（跨行业 · 中文 + 新马 + 全球）──
        '36kr.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '36氪'],
        'huxiu.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '虎嗅'],
        'tmtpost.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '钛媒体'],
        'iyiou.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '亿欧'],
        'infoq.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'InfoQ'],
        'leiphone.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '雷峰网'],
        'jiemian.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '界面新闻'],
        'caixin.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '财新'],
        'yicai.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '第一财经'],
        'zol.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '中关村在线'],
        'pconline.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '太平洋科技'],
        'autohome.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '汽车之家'],
        'dongchedi.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '懂车帝'],
        'fang.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '房天下'],
        'anjuke.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '安居客'],
        'ke.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '贝壳找房'],
        'lianjia.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '链家'],
        'leyoujia.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '乐有家'],
        'dianping.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '大众点评'],
        'ctrip.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '携程'],
        'mafengwo.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '马蜂窝'],
        'propertyguru.com.sg' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'PropertyGuru SG'],
        'propertyguru.com.my' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'PropertyGuru MY'],
        '99.co' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '99.co'],
        'edgeprop.sg' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'EdgeProp SG'],
        'edgeprop.my' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'EdgeProp MY'],
        'stackedhomes.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'StackedHomes'],
        'srx.com.sg' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'SRX'],
        'techinasia.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'Tech in Asia'],
        'vulcanpost.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'Vulcan Post'],
        'theedgemalaysia.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'The Edge MY'],
        'kr-asia.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'KrASIA'],
        'techcrunch.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'TechCrunch'],
        'theverge.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'The Verge'],
        'g2.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'G2'],
        'capterra.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'Capterra'],
        'trustpilot.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'Trustpilot'],
        'producthunt.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'Product Hunt'],
        'tripadvisor.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'TripAdvisor'],
        'tripadvisor.com.sg' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'TripAdvisor SG'],

        // ── 综合新闻门户 ──
        'thepaper.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '澎湃新闻'],
        '163.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '网易'],
        'sohu.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '搜狐'],
        'sina.com.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '新浪'],
        'news.qq.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '腾讯新闻'],
        'new.qq.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '腾讯新闻'],
        'qq.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '腾讯网'],
        'ifeng.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '凤凰网'],
        'xinhuanet.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '新华网'],
        'news.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '新华网'],
        'people.com.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '人民网'],
        'chinanews.com.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '中新网'],
        'chinanews.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '中新网'],
        'huanqiu.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '环球网'],
        'chinadaily.com.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => 'China Daily'],
        'zaobao.com.sg' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '联合早报'],
        'straitstimes.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => 'The Straits Times'],
        'channelnewsasia.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => 'CNA'],
        'sinchew.com.my' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '星洲日报'],
        'orientaldaily.com.my' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '东方日报 MY'],
        'reuters.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => 'Reuters'],
        'bloomberg.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => 'Bloomberg'],
        'bbc.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => 'BBC'],
        'bbc.co.uk' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => 'BBC'],
        'cnbc.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => 'CNBC'],
        'forbes.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => 'Forbes'],
        'yahoo.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => 'Yahoo'],
        'msn.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => 'MSN'],

        // ── 电商与交易平台 ──
        'jd.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '京东'],
        'tmall.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '天猫'],
        'taobao.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '淘宝'],
        'pinduoduo.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '拼多多'],
        '1688.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '1688'],
        'amazon.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => 'Amazon'],
        'amazon.sg' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => 'Amazon SG'],
        'shopee.sg' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => 'Shopee SG'],
        'shopee.com.my' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => 'Shopee MY'],
        'lazada.sg' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => 'Lazada SG'],
        'lazada.com.my' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => 'Lazada MY'],
        'carousell.sg' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => 'Carousell SG'],
        'carousell.com.my' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => 'Carousell MY'],
    ];

    /**
     * 常见追踪参数（URL 精确比对时剥离，避免同一篇文章因 utm/spm 分享参数被误判为未命中）。
     *
     * @var list<string>
     */
    private const TRACKING_QUERY_PREFIXES = ['utm_', 'share_'];

    /** @var list<string> */
    private const TRACKING_QUERY_KEYS = [
        'spm',
        'from',
        'isappinstalled',
        'chksm',
        'scene',
        'subscene',
        'clicktime',
        'enterid',
        'fbclid',
        'gclid',
        'igshid',
        'ref',
        'ref_src',
        'src',
        'source',
        'vd_source',
        'xsec_token',
        'xsec_source',
    ];

    /**
     * 按域名与归属关系输出确定的多平台信源分类。
     *
     * @return array{
     *   category_key: string,
     *   category_label: string,
     *   platform_label: string,
     *   is_third_party: bool
     * }
     */
    public function classify(string $host, string $ownership = 'third_party', ?string $siteName = null): array
    {
        $normalizedHost = $this->normalizeHost($host);

        if ($ownership === 'brand') {
            return $this->pack(self::CAT_OFFICIAL_BRAND, '品牌官网');
        }

        if ($ownership === 'competitor') {
            return $this->pack(self::CAT_COMPETITOR_OFFICIAL, '竞品官网');
        }

        if ($normalizedHost !== '') {
            // 优先按最长后缀命中（mp.weixin.qq.com > weixin.qq.com > qq.com）。
            $matchedRule = $this->matchHostRule($normalizedHost);
            if ($matchedRule !== null) {
                return $this->pack($matchedRule['category'], $matchedRule['platform']);
            }

            // 政府、科研与高校域名后缀（中/新/马/国际）。
            if ($this->isAuthorityInstitutionHost($normalizedHost)) {
                return $this->pack(self::CAT_ENCYCLOPEDIA_REFERENCE, '政府/科研与权威机构');
            }

            // 泛国际电商二级域名（amazon.* / shopee.* / lazada.*）。
            if (preg_match('/(?:^|\.)(amazon|shopee|lazada)\.[a-z]{2,}(?:\.[a-z]{2,})?$/', $normalizedHost, $m) === 1) {
                return $this->pack(self::CAT_ECOMMERCE_MARKETPLACE, ucfirst($m[1]));
            }
        }

        $fallbackLabel = is_string($siteName) && trim($siteName) !== ''
            ? mb_substr(trim($siteName), 0, 40, 'UTF-8')
            : '独立第三方站点';

        return $this->pack(self::CAT_OTHER_THIRD_PARTY, $fallbackLabel);
    }

    /**
     * 规范化公开 http(s) URL 供精确回链匹配（保留业务参数如 ?id=123 / ?__biz=...&mid=...&idx=...&sn=...，
     * 仅剥离纯追踪参数 utm_* / spm / from / fbclid / gclid 与末尾斜杠及锚点）。
     */
    public function normalizeUrlForMatching(?string $rawUrl): ?string
    {
        if (! is_string($rawUrl)) {
            return null;
        }
        $trimmed = trim($rawUrl);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F\s]/', $trimmed) === 1) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = $this->normalizeHost((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $portPart = ($port !== null && ! (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)))
            ? ':'.$port
            : '';

        $path = (string) ($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        if ($path !== '/') {
            $path = rtrim($path, '/');
            if ($path === '') {
                $path = '/';
            }
        }

        $queryStr = '';
        if (isset($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $params);
            if (is_array($params)) {
                $filtered = [];
                foreach ($params as $key => $val) {
                    $lowerKey = strtolower((string) $key);
                    if ($this->isTrackingParam($lowerKey)) {
                        continue;
                    }
                    $filtered[(string) $key] = $val;
                }
                if ($filtered !== []) {
                    ksort($filtered);
                    $queryStr = '?'.http_build_query($filtered, '', '&', PHP_QUERY_RFC3986);
                }
            }
        }

        // 统一按 host + port + path + sorted_query 作为跨协议（http/https）等价比对键。
        return $host.$portPart.$path.$queryStr;
    }

    public function normalizeHost(string $host): string
    {
        $clean = strtolower(trim($host, " \t\n\r\0\x0B."));
        if (str_starts_with($clean, 'www.')) {
            $clean = substr($clean, 4);
        }

        return $clean;
    }

    public static function categoryLabel(string $categoryKey): string
    {
        return self::CATEGORY_META[$categoryKey]['label'] ?? '其他第三方站点';
    }

    public static function categoryOrder(string $categoryKey): int
    {
        return self::CATEGORY_META[$categoryKey]['order'] ?? 99;
    }

    /**
     * @return array{category: string, platform: string}|null
     */
    private function matchHostRule(string $normalizedHost): ?array
    {
        $parts = explode('.', $normalizedHost);
        $count = count($parts);
        for ($i = 0; $i < $count; $i++) {
            $candidate = implode('.', array_slice($parts, $i));
            if (isset(self::HOST_RULES[$candidate])) {
                return self::HOST_RULES[$candidate];
            }
        }

        return null;
    }

    private function isAuthorityInstitutionHost(string $host): bool
    {
        return preg_match('/\.(gov|edu|mil)(?:\.[a-z]{2})?$/i', $host) === 1
            || preg_match('/\.ac\.[a-z]{2}$/i', $host) === 1;
    }

    private function isTrackingParam(string $lowerKey): bool
    {
        if (in_array($lowerKey, self::TRACKING_QUERY_KEYS, true)) {
            return true;
        }
        foreach (self::TRACKING_QUERY_PREFIXES as $prefix) {
            if (str_starts_with($lowerKey, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{category_key: string, category_label: string, platform_label: string, is_third_party: bool}
     */
    private function pack(string $categoryKey, string $platformLabel): array
    {
        $meta = self::CATEGORY_META[$categoryKey] ?? self::CATEGORY_META[self::CAT_OTHER_THIRD_PARTY];

        return [
            'category_key' => $categoryKey,
            'category_label' => $meta['label'],
            'platform_label' => $platformLabel,
            'is_third_party' => $meta['is_third_party'],
        ];
    }
}
