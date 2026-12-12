<?php

namespace Tests\Unit;

use App\Services\Publishing\PublicationPlatform;
use PHPUnit\Framework\TestCase;

class PublicationDraftUrlTest extends TestCase
{
    public function test_public_wechat_urls_and_existing_other_platforms_are_accepted(): void
    {
        foreach ([
            ['wechat', 'https://mp.weixin.qq.com/s/Public_Article-123'],
            ['wechat', 'https://mp.weixin.qq.com/s?__biz=Example&mid=123&idx=1&sn=abcd'],
            ['xiaohongshu', 'https://www.xiaohongshu.com/explore/1234567890abcdef12345678?xsec_token=share-token'],
            ['weibo', 'https://weibo.com/1234567890/AbCd1234'],
            ['zhihu', 'https://zhuanlan.zhihu.com/p/123456789'],
            ['custom', 'https://customer.example.test/posts/1'],
            ['toutiao', 'https://www.toutiao.com/article/7412345678901234567/'],
            ['toutiao', 'https://www.toutiao.com/w/1801234567890123/'],
            ['toutiao', 'https://m.toutiao.com/i7412345678901234567/'],
            ['baijiahao', 'https://baijiahao.baidu.com/s?id=1801234567890123456&wfr=spider&for=pc'],
            ['sohu', 'https://www.sohu.com/a/812345678_121123456'],
            ['sohu', 'https://m.sohu.com/a/812345678_121123456/'],
            ['netease', 'https://www.163.com/dy/article/JABCDEF00512B07B.html'],
            ['csdn', 'https://blog.csdn.net/example_user/article/details/141234567'],
            ['juejin', 'https://juejin.cn/post/7412345678901234567'],
            ['tencent_cloud', 'https://cloud.tencent.com/developer/article/2412345'],
        ] as [$platform, $url]) {
            $this->assertTrue(PublicationPlatform::acceptsPublishedUrl($platform, $url), $url);
        }
    }

    public function test_editors_profile_pages_and_session_bearing_urls_are_not_public_evidence(): void
    {
        foreach ([
            ['wechat', 'https://mp.weixin.qq.com/'],
            ['wechat', 'https://mp.weixin.qq.com/cgi-bin/appmsg?action=edit&appmsgid=123'],
            ['wechat', 'https://mp.weixin.qq.com/cgi-bin/home?token=private'],
            ['wechat', 'https://mp.weixin.qq.com/s/Public?token=private'],
            ['wechat', 'https://mp.weixin.qq.com/s?__biz[]=Example&mid[]=123&idx=1&sn=abcd'],
            ['wechat', 'https://mp.weixin.qq.com/s?__biz=Example&mid=123&idx=1&sn=abcd&tempkey=preview'],
            ['xiaohongshu', 'https://creator.xiaohongshu.com/publish/publish'],
            ['xiaohongshu', 'https://www.xiaohongshu.com/user/profile/1234567890abcdef12345678'],
            ['weibo', 'https://weibo.com/u/1234567890'],
            ['weibo', 'https://weibo.com/1234567890'],
            ['weibo', 'https://weibo.com/compose'],
            ['weibo', 'https://card.weibo.com/article/v5/editor#/draft/123456'],
            ['zhihu', 'https://zhuanlan.zhihu.com/p/123456789?access_token=private'],
            ['custom', 'https://customer.example.test/post/1?password=private'],
            // Editors, dashboards and creator backends share the same registrable domain.
            ['toutiao', 'https://mp.toutiao.com/profile_v4/graphic/publish'],
            ['toutiao', 'https://mp.toutiao.com/profile_v4/graphic/articles'],
            ['toutiao', 'https://www.toutiao.com/c/user/token/MS4wLjABAAAAexample/'],
            ['toutiao', 'https://www.toutiao.com/'],
            ['baijiahao', 'https://baijiahao.baidu.com/builder/rc/edit?type=news'],
            ['baijiahao', 'https://baijiahao.baidu.com/s?id=draft-123'],
            ['baijiahao', 'https://baijiahao.baidu.com/s'],
            ['baijiahao', 'https://author.baidu.com/home?app_id=1234567890'],
            ['sohu', 'https://mp.sohu.com/mpfe/v4/contentManagement/news/addarticle'],
            ['sohu', 'https://mp.sohu.com/profile?xpt=example'],
            ['sohu', 'https://www.sohu.com/'],
            ['netease', 'https://mp.163.com/#/article-publish'],
            ['netease', 'https://www.163.com/dy/media/T1234567890123.html'],
            ['netease', 'https://www.163.com/news/article/JABCDEF00512B07B.html?token=private'],
            ['csdn', 'https://mp.csdn.net/mp_blog/creation/editor'],
            ['csdn', 'https://editor.csdn.net/md/?articleId=141234567'],
            ['csdn', 'https://blog.csdn.net/example_user'],
            ['juejin', 'https://juejin.cn/editor/drafts/7412345678901234567'],
            ['juejin', 'https://juejin.cn/user/1234567890123456'],
            ['juejin', 'https://juejin.cn/post/7412345678901234567?sessionid=private'],
            ['tencent_cloud', 'https://cloud.tencent.com/developer/article/write'],
            ['tencent_cloud', 'https://cloud.tencent.com/developer/user/1234567'],
            // A public page on another platform must not be accepted for the selected platform.
            ['toutiao', 'https://www.sohu.com/a/812345678_121123456'],
            ['juejin', 'https://blog.csdn.net/example_user/article/details/141234567'],
        ] as [$platform, $url]) {
            $this->assertFalse(PublicationPlatform::acceptsPublishedUrl($platform, $url), $url);
        }
    }

    public function test_new_domestic_platforms_accept_their_public_profile_hosts_for_accounts(): void
    {
        foreach ([
            ['toutiao', 'https://www.toutiao.com/c/user/token/MS4wLjABAAAAexample/'],
            ['baijiahao', 'https://author.baidu.com/home?app_id=1234567890'],
            ['sohu', 'https://mp.sohu.com/profile?xpt=example'],
            ['netease', 'https://www.163.com/dy/media/T1234567890123.html'],
            ['csdn', 'https://blog.csdn.net/example_user'],
            ['juejin', 'https://juejin.cn/user/1234567890123456'],
            ['tencent_cloud', 'https://cloud.tencent.com/developer/user/1234567'],
        ] as [$platform, $url]) {
            $this->assertTrue(PublicationPlatform::acceptsUrl($platform, $url), $url);
        }

        $this->assertFalse(PublicationPlatform::acceptsUrl('baijiahao', 'https://www.baidu.com/s?wd=example'));
        $this->assertFalse(PublicationPlatform::acceptsUrl('netease', 'https://evil163.com/dy/article/JABCDEF00512B07B.html'));
        $this->assertFalse(PublicationPlatform::acceptsUrl('juejin', 'https://juejin.cn.example.test/post/1'));
    }
}
