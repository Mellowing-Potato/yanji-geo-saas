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

    public const CAT_RECRUITMENT_CREDIT = 'recruitment_credit';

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
        self::CAT_RECRUITMENT_CREDIT => [
            'label' => '招聘与企业征信',
            'is_third_party' => true,
            'order' => 7,
        ],
        self::CAT_COMPETITOR_OFFICIAL => [
            'label' => '竞品官网域名',
            'is_third_party' => false,
            'order' => 8,
        ],
        self::CAT_OTHER_THIRD_PARTY => [
            'label' => '其他第三方站点',
            'is_third_party' => true,
            'order' => 9,
        ],
    ];

    /**
     * 允许项目级自定义规则映射的第三方信源类别（禁止自定义规则冒充品牌官网或竞品官网）。
     *
     * @var list<string>
     */
    public const CUSTOMIZABLE_CATEGORIES = [
        self::CAT_OFFICIAL_ACCOUNT_SOCIAL,
        self::CAT_VERTICAL_INDUSTRY_MEDIA,
        self::CAT_ENCYCLOPEDIA_REFERENCE,
        self::CAT_NEWS_PORTAL,
        self::CAT_ECOMMERCE_MARKETPLACE,
        self::CAT_RECRUITMENT_CREDIT,
        self::CAT_OTHER_THIRD_PARTY,
    ];

    /**
     * 精确/子域名优先规则（按最长后缀匹配，确保 mp.weixin.qq.com 优先于 qq.com，
     * baike.baidu.com 与 baijiahao.baidu.com 优先于 baidu.com）。
     *
     * 架构保持开放（已包含全球/新马基础规则），并重点细化中国全行业高频 AI 引用信源
     * （官号社区、B2B/科技/财经/工业制造/医疗/汽车/房产家居/文旅/企查/法务/百科标准/新闻门户/电商）。
     *
     * @var array<string, array{category: string, platform: string}>
     */
    private const HOST_RULES = [
        // ── 官号与内容社区（中国全行业深化 + 全球基础）──
        'mp.weixin.qq.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '微信公众号'],
        'weixin.qq.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '微信生态'],
        'baijiahao.baidu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '百家号'],
        'zhidao.baidu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '百度知道'],
        'tieba.baidu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '百度贴吧'],
        'mp.sohu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '搜狐号'],
        'mp.163.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '网易号'],
        'dy.163.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '网易号'],
        'page.om.qq.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '企鹅号'],
        'zhihu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '知乎'],
        'xiaohongshu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '小红书'],
        'xhslink.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '小红书'],
        'weibo.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '微博'],
        'weibo.cn' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '微博'],
        'toutiao.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '今日头条'],
        'douyin.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '抖音'],
        'kuaishou.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '快手'],
        'bilibili.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '哔哩哔哩'],
        'jianshu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '简书'],
        'meipian.cn' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '美篇'],
        'csdn.net' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'CSDN'],
        'juejin.cn' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '稀土掘金'],
        'cnblogs.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '博客园'],
        'segmentfault.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'SegmentFault 思否'],
        'oschina.net' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '开源中国'],
        '51cto.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '51CTO'],
        'cloud.tencent.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '腾讯云开发者社区'],
        'developer.aliyun.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '阿里云开发者社区'],
        'bbs.huaweicloud.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '华为云社区'],
        'woshipm.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '人人都是产品经理'],
        'sspai.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '少数派'],
        'smzdm.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '什么值得买'],
        'douban.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '豆瓣'],
        'xueqiu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '雪球'],
        'hupu.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => '虎扑'],
        'nga.cn' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'NGA 玩家社区'],
        'ngabbs.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'NGA 玩家社区'],
        'v2ex.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'V2EX'],
        'chiphell.com' => ['category' => self::CAT_OFFICIAL_ACCOUNT_SOCIAL, 'platform' => 'Chiphell'],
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

        // ── 百科、词条、学术文档与权威参考 ──
        'baike.baidu.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '百度百科'],
        'wenku.baidu.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '百度文库'],
        'baike.sogou.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '搜狗百科'],
        'baike.so.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '360 百科'],
        'mbalib.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'MBA智库'],
        'cnki.net' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '中国知网'],
        'wanfangdata.com.cn' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '万方数据'],
        'cqvip.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '维普网'],
        'doc88.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '道客巴巴'],
        'max.book118.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '原创力文档'],
        'gb688.cn' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '国家标准公开系统'],
        'cninfo.com.cn' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '巨潮资讯'],
        'sse.com.cn' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '上交所'],
        'szse.cn' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '深交所'],
        'hkexnews.hk' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => '港交所披露易'],
        'gitee.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'Gitee'],
        'wikipedia.org' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'Wikipedia'],
        'wikidata.org' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'Wikidata'],
        'github.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'GitHub'],
        'readthedocs.io' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'Read the Docs'],
        'developer.mozilla.org' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'MDN'],
        'stackoverflow.com' => ['category' => self::CAT_ENCYCLOPEDIA_REFERENCE, 'platform' => 'Stack Overflow'],

        // ── 垂媒与行业评测（中国全行业深化：科技/财经/工业制造/企查/医疗/汽车/房产家居/消费文旅/职场法务 + 全球基础）──
        '36kr.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '36氪'],
        'huxiu.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '虎嗅'],
        'tmtpost.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '钛媒体'],
        'iyiou.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '亿欧'],
        'infoq.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'InfoQ'],
        'leiphone.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '雷峰网'],
        'qbitai.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '量子位'],
        'jiqizhixin.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '机器之心'],
        'aibase.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'AIbase'],
        'ifanr.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '爱范儿'],
        'pingwest.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '品玩'],
        'geekpark.net' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '极客公园'],
        'cyzone.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '创业邦'],
        'pedaily.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '投资界'],
        'itjuzi.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'IT桔子'],
        'ithome.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'IT之家'],
        'mydrivers.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '快科技'],
        'zol.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '中关村在线'],
        'pconline.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '太平洋科技'],
        'jiemian.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '界面新闻'],
        'caixin.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '财新'],
        'yicai.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '第一财经'],
        'cls.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '财联社'],
        'wallstreetcn.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '华尔街见闻'],
        'eastmoney.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '东方财富'],
        'hexun.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '和讯'],
        'jrj.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '金融界'],
        'eeo.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '经济观察网'],
        'nbd.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '每日经济新闻'],
        '21jingji.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '21世纪经济报道'],
        'stcn.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '证券时报'],
        'cnstock.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '上海证券报'],
        'cs.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '中证网'],
        // 招聘与企业征信（独立成类，避免混入垂媒与行业评测）
        'qcc.com' => ['category' => self::CAT_RECRUITMENT_CREDIT, 'platform' => '企查查'],
        'tianyancha.com' => ['category' => self::CAT_RECRUITMENT_CREDIT, 'platform' => '天眼查'],
        'qixin.com' => ['category' => self::CAT_RECRUITMENT_CREDIT, 'platform' => '启信宝'],
        'aiqicha.baidu.com' => ['category' => self::CAT_RECRUITMENT_CREDIT, 'platform' => '爱企查'],
        // 工业制造、电子、大宗与供应链
        'gongkong.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '中国工控网'],
        'ofweek.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'OFweek维科网'],
        'eefocus.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '与非网'],
        'elecfans.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '电子发烧友'],
        'mysteel.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '我的钢铁网'],
        'sci99.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '卓创资讯'],
        'ebrun.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '亿邦动力'],
        'cifnews.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '雨果跨境'],
        'amz123.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'AMZ123'],
        // 医疗健康
        'dxy.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '丁香园'],
        'dxy.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '丁香医生'],
        'haodf.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '好大夫在线'],
        'youlai.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '有来医生'],
        'mfk.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '民福康'],
        // 汽车与出行
        'autohome.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '汽车之家'],
        'dongchedi.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '懂车帝'],
        'yiche.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '易车'],
        'bitauto.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '易车'],
        'xcar.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '爱卡汽车'],
        'pcauto.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '太平洋汽车'],
        // 房产、家居与装修
        'fang.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '房天下'],
        'anjuke.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '安居客'],
        'ke.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '贝壳找房'],
        'lianjia.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '链家'],
        'leyoujia.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '乐有家'],
        'leju.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '乐居'],
        'focus.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '搜狐焦点'],
        'house365.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '365淘房'],
        'zhuge.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '诸葛找房'],
        'to8to.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '土巴兔'],
        'pchouse.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '太平洋家居'],
        // 消费、本地生活、文旅、职场与营销法务
        'dianping.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '大众点评'],
        'meituan.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '美团'],
        'ctrip.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '携程'],
        'qunar.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '去哪儿'],
        'fliggy.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '飞猪'],
        'ly.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '同程旅行'],
        'mafengwo.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '马蜂窝'],
        'qyer.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '穷游'],
        'liepin.com' => ['category' => self::CAT_RECRUITMENT_CREDIT, 'platform' => '猎聘'],
        'zhipin.com' => ['category' => self::CAT_RECRUITMENT_CREDIT, 'platform' => 'BOSS直聘'],
        'maimai.cn' => ['category' => self::CAT_RECRUITMENT_CREDIT, 'platform' => '脉脉'],
        'kanzhun.com' => ['category' => self::CAT_RECRUITMENT_CREDIT, 'platform' => '看准网'],
        'jobui.com' => ['category' => self::CAT_RECRUITMENT_CREDIT, 'platform' => '职友集'],
        '51job.com' => ['category' => self::CAT_RECRUITMENT_CREDIT, 'platform' => '前程无忧'],
        'zhaopin.com' => ['category' => self::CAT_RECRUITMENT_CREDIT, 'platform' => '智联招聘'],
        'lagou.com' => ['category' => self::CAT_RECRUITMENT_CREDIT, 'platform' => '拉勾招聘'],
        'zcool.com.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '站酷'],
        'digitaling.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '数英网'],
        'socialbeta.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => 'SocialBeta'],
        'lawtime.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '法律快车'],
        '64365.com' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '华律网'],
        'findlaw.cn' => ['category' => self::CAT_VERTICAL_INDUSTRY_MEDIA, 'platform' => '找法网'],
        // 海外与东南亚基础垂媒（保持架构开放）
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
        'cctv.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '央视网'],
        'gmw.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '光明网'],
        'ce.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '中国经济网'],
        'cnr.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '央广网'],
        'cri.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '国际在线'],
        'cyol.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '中青在线'],
        'youth.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '中国青年网'],
        'china.com.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '中国网'],
        'china.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '中华网'],
        'chinanews.com.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '中新网'],
        'chinanews.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '中新网'],
        'huanqiu.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '环球网'],
        'chinadaily.com.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => 'China Daily'],
        'bjnews.com.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '新京报'],
        'guancha.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '观察者网'],
        'southcn.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '南方网'],
        'ycwb.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '金羊网'],
        'xhby.net' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '新华报业网'],
        'zjol.com.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '浙江在线'],
        'scol.com.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '四川在线'],
        'redstarnews.cn' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '红星新闻'],
        'jimunews.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '极目新闻'],
        'shangyounews.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '上游新闻'],
        'cankaoxiaoxi.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '参考消息'],
        'ynet.com' => ['category' => self::CAT_NEWS_PORTAL, 'platform' => '北青网'],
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

        // ── 电商、B2B 采购与交易平台 ──
        'jd.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '京东'],
        'tmall.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '天猫'],
        'taobao.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '淘宝'],
        'pinduoduo.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '拼多多'],
        'yangkeduo.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '拼多多'],
        '1688.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '1688'],
        'suning.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '苏宁易购'],
        'vip.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '唯品会'],
        'dewu.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '得物'],
        'poizon.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '得物'],
        'goofish.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '闲鱼'],
        'dangdang.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '当当'],
        'hc360.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '慧聪网'],
        'made-in-china.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => '中国制造网'],
        'alibaba.com' => ['category' => self::CAT_ECOMMERCE_MARKETPLACE, 'platform' => 'Alibaba.com'],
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
     * 按域名、归属关系及可选项目级自定义规则输出确定的多平台信源分类。
     *
     * 优先级：
     *  1. ownership=brand / competitor（品牌与竞品官方确认域名不可被第三方规则覆盖）；
     *  2. 项目级自定义域名规则（最长后缀匹配，仅允许映射到 CUSTOMIZABLE_CATEGORIES）；
     *  3. 内置域名规则（最长后缀匹配）→ 政府/高校/科研后缀 → 泛国际电商域名；
     *  4. 诚实回退为「其他第三方站点」。
     *
     * @param  list<array{domain: string, category_key: string, platform_label?: string}>  $customRules
     * @return array{
     *   category_key: string,
     *   category_label: string,
     *   platform_label: string,
     *   is_third_party: bool,
     *   classification_source: string
     * }
     */
    public function classify(
        string $host,
        string $ownership = 'third_party',
        ?string $siteName = null,
        array $customRules = [],
    ): array {
        $normalizedHost = $this->normalizeHost($host);

        if ($ownership === 'brand') {
            return $this->pack(self::CAT_OFFICIAL_BRAND, '品牌官网', 'ownership');
        }

        if ($ownership === 'competitor') {
            return $this->pack(self::CAT_COMPETITOR_OFFICIAL, '竞品官网', 'ownership');
        }

        if ($normalizedHost !== '') {
            if ($customRules !== []) {
                $matchedCustom = $this->matchCustomRule($normalizedHost, $customRules);
                if ($matchedCustom !== null) {
                    return $this->pack($matchedCustom['category'], $matchedCustom['platform'], 'custom_rule');
                }
            }

            // 优先按最长后缀命中（mp.weixin.qq.com > weixin.qq.com > qq.com）。
            $matchedRule = $this->matchHostRule($normalizedHost);
            if ($matchedRule !== null) {
                return $this->pack($matchedRule['category'], $matchedRule['platform'], 'builtin_rule');
            }

            // 政府、科研与高校域名后缀（中/新/马/国际）。
            if ($this->isAuthorityInstitutionHost($normalizedHost)) {
                return $this->pack(self::CAT_ENCYCLOPEDIA_REFERENCE, '政府/科研与权威机构', 'builtin_rule');
            }

            // 泛国际电商二级域名（amazon.* / shopee.* / lazada.*）。
            if (preg_match('/(?:^|\.)(amazon|shopee|lazada)\.[a-z]{2,}(?:\.[a-z]{2,})?$/', $normalizedHost, $m) === 1) {
                return $this->pack(self::CAT_ECOMMERCE_MARKETPLACE, ucfirst($m[1]), 'builtin_rule');
            }
        }

        $fallbackLabel = is_string($siteName) && trim($siteName) !== ''
            ? mb_substr(trim($siteName), 0, 40, 'UTF-8')
            : '独立第三方站点';

        return $this->pack(self::CAT_OTHER_THIRD_PARTY, $fallbackLabel, 'fallback');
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
     * 返回供项目级自定义规则选择的可配置第三方分类清单。
     *
     * @return list<array{category_key: string, category_label: string}>
     */
    public static function customizableCategories(): array
    {
        $out = [];
        foreach (self::CUSTOMIZABLE_CATEGORIES as $key) {
            $out[] = [
                'category_key' => $key,
                'category_label' => self::categoryLabel($key),
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{domain: string, category_key: string, platform_label?: string}>  $customRules
     * @return array{category: string, platform: string}|null
     */
    private function matchCustomRule(string $normalizedHost, array $customRules): ?array
    {
        $ruleMap = [];
        foreach ($customRules as $rule) {
            if (! is_array($rule)) {
                continue;
            }
            $domain = $this->normalizeHost((string) ($rule['domain'] ?? ''));
            $category = (string) ($rule['category_key'] ?? '');
            if ($domain === '' || ! in_array($category, self::CUSTOMIZABLE_CATEGORIES, true)) {
                continue;
            }
            $label = trim((string) ($rule['platform_label'] ?? ''));
            $ruleMap[$domain] = [
                'category' => $category,
                'platform' => $label !== '' ? mb_substr($label, 0, 40, 'UTF-8') : $domain,
            ];
        }

        if ($ruleMap === []) {
            return null;
        }

        $parts = explode('.', $normalizedHost);
        $count = count($parts);
        for ($i = 0; $i < $count; $i++) {
            $candidate = implode('.', array_slice($parts, $i));
            if (isset($ruleMap[$candidate])) {
                return $ruleMap[$candidate];
            }
        }

        return null;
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
     * @return array{
     *   category_key: string,
     *   category_label: string,
     *   platform_label: string,
     *   is_third_party: bool,
     *   classification_source: string
     * }
     */
    private function pack(string $categoryKey, string $platformLabel, string $source = 'builtin_rule'): array
    {
        $meta = self::CATEGORY_META[$categoryKey] ?? self::CATEGORY_META[self::CAT_OTHER_THIRD_PARTY];

        return [
            'category_key' => $categoryKey,
            'category_label' => $meta['label'],
            'platform_label' => $platformLabel,
            'is_third_party' => $meta['is_third_party'],
            'classification_source' => $source,
        ];
    }
}
