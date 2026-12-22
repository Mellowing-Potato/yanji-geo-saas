<?php

namespace App\Services\Publishing;

final class PublicationPlatform
{
    private const PLATFORMS = [
        'zhihu' => ['知乎', ['zhihu.com']],
        'xiaohongshu' => ['小红书', ['xiaohongshu.com', 'xhslink.com']],
        'weibo' => ['微博', ['weibo.com', 'weibo.cn']],
        'wechat' => ['微信', ['mp.weixin.qq.com']],
        'douyin' => ['抖音', ['douyin.com']],
        'bilibili' => ['B站', ['bilibili.com', 'b23.tv']],
        'reddit' => ['Reddit', ['reddit.com', 'redd.it']],
        'x' => ['X', ['x.com', 'twitter.com']],
        'linkedin' => ['LinkedIn', ['linkedin.com']],
        'toutiao' => ['今日头条', ['toutiao.com']],
        'baijiahao' => ['百家号', ['baijiahao.baidu.com', 'author.baidu.com']],
        'sohu' => ['搜狐号', ['sohu.com']],
        'netease' => ['网易号', ['163.com']],
        'csdn' => ['CSDN', ['csdn.net']],
        'juejin' => ['稀土掘金', ['juejin.cn']],
        'tencent_cloud' => ['腾讯云开发者社区', ['cloud.tencent.com']],
        'custom' => ['自定义平台', []],
    ];

    /**
     * Public article pages for platforms whose editors, dashboards and profiles share the same
     * registrable domain. Only these exact host/path shapes count as evidence of a public post.
     *
     * @var array<string, list<array{0: string, 1: string}>>
     */
    private const PUBLIC_ARTICLE_PATTERNS = [
        'toutiao' => [
            ['~^(?:www\.|m\.)?toutiao\.com$~', '~^/(?:article|w)/\d+/?$~'],
            ['~^(?:www\.|m\.)?toutiao\.com$~', '~^/[ai]\d+/?$~'],
        ],
        'baijiahao' => [
            ['~^baijiahao\.baidu\.com$~', '~^/s/?$~'],
        ],
        'sohu' => [
            ['~^(?:www\.|m\.)?sohu\.com$~', '~^/a/\d+_\d+/?$~'],
        ],
        'netease' => [
            ['~^(?:www\.|m\.)?163\.com$~', '~^/dy/article/[A-Za-z0-9]{8,32}\.html$~'],
        ],
        'csdn' => [
            ['~^blog\.csdn\.net$~', '~^/[A-Za-z0-9_-]{1,64}/article/details/\d+/?$~'],
        ],
        'juejin' => [
            ['~^juejin\.cn$~', '~^/post/\d+/?$~'],
        ],
        'tencent_cloud' => [
            ['~^cloud\.tencent\.com$~', '~^/developer/article/\d+/?$~'],
        ],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::PLATFORMS);
    }

    public static function label(string $platform, ?string $custom = null): string
    {
        return $platform === 'custom' && trim((string) $custom) !== ''
            ? trim($custom) : (self::PLATFORMS[$platform][0] ?? $platform);
    }

    public static function acceptsUrl(string $platform, string $url): bool
    {
        $parts = parse_url($url);
        if (! filter_var($url, FILTER_VALIDATE_URL) || ! is_array($parts)
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && ! in_array($parts['port'], [80, 443], true))) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        if ($platform === 'custom') {
            return $host !== '';
        }
        foreach (self::PLATFORMS[$platform][1] ?? [] as $domain) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return true;
            }
        }

        return false;
    }

    public static function isOfficialDomain(string $host): bool
    {
        $normalized = rtrim(strtolower(trim($host)), '.');
        if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        foreach (self::PLATFORMS as $key => $meta) {
            if ($key === 'custom') {
                continue;
            }
            foreach ($meta[1] as $domain) {
                if ($normalized === $domain || str_ends_with($normalized, '.'.$domain)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function acceptsPublishedUrl(string $platform, string $url): bool
    {
        if (! self::acceptsUrl($platform, $url)) {
            return false;
        }
        $path = parse_url($url, PHP_URL_PATH) ?: '/';
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if (array_intersect(array_map('strtolower', array_keys($query)), ['token', 'access_token', 'auth_token', 'password', 'sessionid', 'session_id'])) {
            return false;
        }
        if ($platform === 'zhihu') {
            return (bool) preg_match('~^/(?:p/\d+|question/\d+/answer/\d+)/?$~', $path);
        }
        if ($platform === 'wechat') {
            if (array_intersect(array_map('strtolower', array_keys($query)), ['tempkey', 'key', 'pass_ticket'])) {
                return false;
            }

            return (bool) preg_match('~^/s/[A-Za-z0-9_-]+/?$~', $path)
                || ($path === '/s' && is_string($query['__biz'] ?? null) && $query['__biz'] !== ''
                    && is_string($query['mid'] ?? null) && ctype_digit($query['mid'])
                    && is_string($query['idx'] ?? null) && ctype_digit($query['idx'])
                    && is_string($query['sn'] ?? null) && $query['sn'] !== '');
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (isset(self::PUBLIC_ARTICLE_PATTERNS[$platform])) {
            return self::matchesPublicArticle($platform, $host, $path, $query);
        }
        if ($platform === 'xiaohongshu' && ($host === 'creator.xiaohongshu.com'
            || preg_match('~^/user/profile(?:/|$)~i', $path))) {
            return false;
        }
        if ($platform === 'weibo' && (preg_match('~^/(?:u|n|profile|compose|drafts?)(?:/|$)~i', $path)
            || preg_match('~^/\d+/?$~', $path))) {
            return false;
        }

        // A platform homepage or editor is not evidence of a public post.
        return $path !== '/' && ! preg_match('~/(?:edit|editor|write|drafts?)(?:/|$)~i', $path);
    }

    /** @param array<array-key, mixed> $query */
    private static function matchesPublicArticle(string $platform, string $host, string $path, array $query): bool
    {
        if ($platform === 'baijiahao') {
            $id = $query['id'] ?? null;
            if (! is_string($id) || ! ctype_digit($id)) {
                return false;
            }
        }
        foreach (self::PUBLIC_ARTICLE_PATTERNS[$platform] as [$hostPattern, $pathPattern]) {
            if (preg_match($hostPattern, $host) && preg_match($pathPattern, $path)) {
                return true;
            }
        }

        return false;
    }
}
