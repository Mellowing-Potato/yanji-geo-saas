/* Strict public-article URL classifier & sanitizer for PUB-04 public-URL backfill.
 * Mirrors App\Services\Publishing\PublicationPlatform::acceptsPublishedUrl():
 * rejects editors, dashboards, profiles, homepages, and credentialed query parameters. */
(() => {
  'use strict';

  const FORBIDDEN_QUERY_KEYS = new Set(['token', 'access_token', 'auth_token', 'password', 'sessionid', 'session_id']);
  const WECHAT_FORBIDDEN_QUERY_KEYS = new Set(['tempkey', 'key', 'pass_ticket']);

  const RULES = [
    {
      platform: 'toutiao',
      match(u) {
        if (!/^(?:www\.|m\.)?toutiao\.com$/.test(u.hostname)) return null;
        if (!/^\/(?:(?:article|w)\/\d+|[ai]\d+)\/?$/.test(u.pathname)) return null;
        return u.origin + u.pathname;
      },
    },
    {
      platform: 'baijiahao',
      match(u) {
        if (u.hostname !== 'baijiahao.baidu.com' || !/^\/s\/?$/.test(u.pathname)) return null;
        const id = u.searchParams.get('id');
        if (!id || !/^\d+$/.test(id)) return null;
        return u.origin + '/s?id=' + id;
      },
    },
    {
      platform: 'sohu',
      match(u) {
        if (!/^(?:www\.|m\.)?sohu\.com$/.test(u.hostname)) return null;
        if (!/^\/a\/\d+_\d+\/?$/.test(u.pathname)) return null;
        return u.origin + u.pathname;
      },
    },
    {
      platform: 'netease',
      match(u) {
        if (!/^(?:www\.|m\.)?163\.com$/.test(u.hostname)) return null;
        if (!/^\/dy\/article\/[A-Za-z0-9]{8,32}\.html$/.test(u.pathname)) return null;
        return u.origin + u.pathname;
      },
    },
    {
      platform: 'csdn',
      match(u) {
        if (u.hostname !== 'blog.csdn.net') return null;
        if (!/^\/[A-Za-z0-9_-]{1,64}\/article\/details\/\d+\/?$/.test(u.pathname)) return null;
        return u.origin + u.pathname;
      },
    },
    {
      platform: 'juejin',
      match(u) {
        if (u.hostname !== 'juejin.cn') return null;
        if (!/^\/post\/\d+\/?$/.test(u.pathname)) return null;
        return u.origin + u.pathname;
      },
    },
    {
      platform: 'tencent_cloud',
      match(u) {
        if (u.hostname !== 'cloud.tencent.com') return null;
        if (!/^\/developer\/article\/\d+\/?$/.test(u.pathname)) return null;
        return u.origin + u.pathname;
      },
    },
    {
      platform: 'zhihu',
      match(u) {
        if (u.hostname !== 'zhihu.com' && !u.hostname.endsWith('.zhihu.com')) return null;
        if (!/^\/(?:p\/\d+|question\/\d+\/answer\/\d+)\/?$/.test(u.pathname)) return null;
        return u.origin + u.pathname;
      },
    },
    {
      platform: 'wechat',
      match(u) {
        if (u.hostname !== 'mp.weixin.qq.com') return null;
        for (const key of u.searchParams.keys()) {
          if (WECHAT_FORBIDDEN_QUERY_KEYS.has(key.toLowerCase())) return null;
        }
        if (/^\/s\/[A-Za-z0-9_-]+\/?$/.test(u.pathname)) {
          return u.origin + u.pathname;
        }
        if (u.pathname === '/s') {
          const biz = u.searchParams.get('__biz');
          const mid = u.searchParams.get('mid');
          const idx = u.searchParams.get('idx');
          const sn = u.searchParams.get('sn');
          if (biz && /^\d+$/.test(mid || '') && /^\d+$/.test(idx || '') && sn) {
            return `${u.origin}/s?__biz=${encodeURIComponent(biz)}&mid=${mid}&idx=${idx}&sn=${encodeURIComponent(sn)}`;
          }
        }
        return null;
      },
    },
    {
      platform: 'xiaohongshu',
      match(u) {
        if (!/^(?:www\.)?xiaohongshu\.com$/.test(u.hostname)) return null;
        if (!/^\/(?:explore|discovery\/item)\/[A-Za-z0-9]+\/?$/.test(u.pathname)) return null;
        return u.origin + u.pathname;
      },
    },
    {
      platform: 'weibo',
      match(u) {
        if (!/^(?:www\.|m\.|card\.)?(?:weibo\.com|weibo\.cn)$/.test(u.hostname)) return null;
        if (u.pathname === '/' || /^\/(?:u|n|profile|compose|drafts?)(?:\/|$)/i.test(u.pathname) || /^\/\d+\/?$/.test(u.pathname)) {
          return null;
        }
        if (/\/(?:edit|editor|write|drafts?)(?:\/|$)/i.test(u.pathname)) return null;
        if (/^\/ttarticle\/p\/show$/.test(u.pathname)) {
          const id = u.searchParams.get('id');
          return id && /^\d+$/.test(id) ? `${u.origin}/ttarticle/p/show?id=${id}` : null;
        }
        if (/^\/\d+\/[A-Za-z0-9]+\/?$/.test(u.pathname)) {
          return u.origin + u.pathname;
        }
        return null;
      },
    },
  ];

  function classifyPublicUrl(rawUrl, expectedPlatform = null) {
    let u;
    try {
      u = new URL(String(rawUrl || '').trim());
    } catch {
      return { ok: false, reason: 'invalid_url' };
    }
    if ((u.protocol !== 'https:' && u.protocol !== 'http:') || u.username || u.password) {
      return { ok: false, reason: 'unsafe_url' };
    }
    if (u.port && u.port !== '80' && u.port !== '443') {
      return { ok: false, reason: 'unsafe_port' };
    }
    for (const key of u.searchParams.keys()) {
      if (FORBIDDEN_QUERY_KEYS.has(key.toLowerCase())) {
        return { ok: false, reason: 'credential_query_forbidden' };
      }
    }
    for (const rule of RULES) {
      if (expectedPlatform && rule.platform !== expectedPlatform) continue;
      const sanitized = rule.match(u);
      if (sanitized) {
        return { ok: true, platform: rule.platform, url: sanitized };
      }
    }
    return { ok: false, reason: 'not_public_article' };
  }

  globalThis.YANJI_PUBLIC_URL_RULES = Object.freeze({
    classifyPublicUrl,
  });
})();
