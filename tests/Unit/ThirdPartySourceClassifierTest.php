<?php

namespace Tests\Unit;

use App\Services\Geo\AiVisibility\ThirdPartySourceClassifier;
use PHPUnit\Framework\TestCase;

class ThirdPartySourceClassifierTest extends TestCase
{
    public function test_classifies_cn_sea_and_global_platforms_deterministically(): void
    {
        $classifier = new ThirdPartySourceClassifier;

        // 品牌/竞品归属优先于第三方平台规则
        $brand = $classifier->classify('mp.weixin.qq.com', 'brand');
        $this->assertSame(ThirdPartySourceClassifier::CAT_OFFICIAL_BRAND, $brand['category_key']);
        $this->assertFalse($brand['is_third_party']);

        $comp = $classifier->classify('example-comp.com', 'competitor');
        $this->assertSame(ThirdPartySourceClassifier::CAT_COMPETITOR_OFFICIAL, $comp['category_key']);
        $this->assertFalse($comp['is_third_party']);

        // 子域名最长匹配优先：mp.weixin.qq.com（公众号）vs news.qq.com（新闻门户）
        $wechat = $classifier->classify('mp.weixin.qq.com', 'third_party');
        $this->assertSame(ThirdPartySourceClassifier::CAT_OFFICIAL_ACCOUNT_SOCIAL, $wechat['category_key']);
        $this->assertSame('微信公众号', $wechat['platform_label']);

        $qqNews = $classifier->classify('news.qq.com', 'third_party');
        $this->assertSame(ThirdPartySourceClassifier::CAT_NEWS_PORTAL, $qqNews['category_key']);
        $this->assertSame('腾讯新闻', $qqNews['platform_label']);

        // 百度子域区分：百家号 vs 百科
        $bjh = $classifier->classify('baijiahao.baidu.com', 'third_party');
        $this->assertSame(ThirdPartySourceClassifier::CAT_OFFICIAL_ACCOUNT_SOCIAL, $bjh['category_key']);

        $baike = $classifier->classify('baike.baidu.com', 'third_party');
        $this->assertSame(ThirdPartySourceClassifier::CAT_ENCYCLOPEDIA_REFERENCE, $baike['category_key']);

        // 新马与海外垂媒、新闻与政府机构
        $pgSg = $classifier->classify('www.propertyguru.com.sg', 'third_party');
        $this->assertSame(ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA, $pgSg['category_key']);
        $this->assertSame('PropertyGuru SG', $pgSg['platform_label']);

        $edgeMy = $classifier->classify('theedgemalaysia.com', 'third_party');
        $this->assertSame(ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA, $edgeMy['category_key']);

        $zaobao = $classifier->classify('www.zaobao.com.sg', 'third_party');
        $this->assertSame(ThirdPartySourceClassifier::CAT_NEWS_PORTAL, $zaobao['category_key']);

        $govSg = $classifier->classify('www.ura.gov.sg', 'third_party');
        $this->assertSame(ThirdPartySourceClassifier::CAT_ENCYCLOPEDIA_REFERENCE, $govSg['category_key']);

        $g2 = $classifier->classify('www.g2.com', 'third_party');
        $this->assertSame(ThirdPartySourceClassifier::CAT_VERTICAL_INDUSTRY_MEDIA, $g2['category_key']);

        // 未命中已知平台的独立域名诚实归为「其他第三方站点」
        $other = $classifier->classify('niche-blog.example.com', 'third_party');
        $this->assertSame(ThirdPartySourceClassifier::CAT_OTHER_THIRD_PARTY, $other['category_key']);
        $this->assertTrue($other['is_third_party']);
    }

    public function test_normalizes_urls_for_backlink_matching_while_preserving_content_query_params(): void
    {
        $classifier = new ThirdPartySourceClassifier;

        // 微信公众号与带追踪参数的 URL 归一化一致，保留 __biz/mid/idx/sn 业务参数
        $a = $classifier->normalizeUrlForMatching('https://mp.weixin.qq.com/s?__biz=MzA1&mid=100&idx=1&sn=abc&utm_source=wechat&chksm=xyz#rd');
        $b = $classifier->normalizeUrlForMatching('http://MP.WEIXIN.QQ.COM/s/?sn=abc&idx=1&mid=100&__biz=MzA1&from=timeline&isappinstalled=0');
        $this->assertSame($a, $b);
        $this->assertStringContainsString('__biz=MzA1', (string) $a);
        $this->assertStringNotContainsString('utm_source', (string) $a);
        $this->assertStringNotContainsString('chksm', (string) $a);

        // 不同文章 ID 绝不误合并
        $c = $classifier->normalizeUrlForMatching('https://mp.weixin.qq.com/s?__biz=MzA1&mid=200&idx=1&sn=def');
        $this->assertNotSame($a, $c);

        // 非 http(s) 或含凭证链接一律拒绝
        $this->assertNull($classifier->normalizeUrlForMatching('javascript:alert(1)'));
        $this->assertNull($classifier->normalizeUrlForMatching('https://user:pass@example.com/post'));
    }
}
