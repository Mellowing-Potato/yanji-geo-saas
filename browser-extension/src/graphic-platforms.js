/* Declarative platform specifications for the 5 first-batch graphic channels (PUB-02).
 * Strict draft-only invariants: every adapter blocks publish buttons and strips session query tokens. */
(() => {
  'use strict';

  const FORBIDDEN_PUBLISH_PATTERN = /发布|发表|群发|推送|公开|提交审核|publish/i;

  const PLATFORMS = Object.freeze({
    toutiao: Object.freeze({
      key: 'toutiao',
      label: '今日头条',
      channel: 'yanji-toutiao-draft',
      origin: 'https://mp.toutiao.com',
      editorUrl: 'https://mp.toutiao.com/profile_v4/graphic/publish',
      titleLimit: 30,
      isEditorUrl(value) {
        try {
          const u = new URL(value);
          return u.origin === 'https://mp.toutiao.com' && !u.username && !u.password
            && /^\/profile_v4\/graphic\/publish(?:\/|$)/.test(u.pathname);
        } catch { return false; }
      },
      titleSelectors: ['textarea[placeholder*="标题"]', '.editor-title textarea', 'input[placeholder*="标题"]'],
      bodySelectors: ['.ProseMirror[contenteditable="true"]', '.syl-editor [contenteditable="true"]', '[contenteditable="true"]'],
      accountSelectors: ['.auth-avator-name', '.user-name', '.header-user-name'],
      draftButtonPattern: /^(?:存草稿|保存草稿|存入草稿箱)$/,
      savedTipPattern: /草稿已保存|已保存|保存成功|自动保存/,
    }),
    wechat: Object.freeze({
      key: 'wechat',
      label: '微信公众号',
      channel: 'yanji-wechat-draft',
      origin: 'https://mp.weixin.qq.com',
      editorUrl: 'https://mp.weixin.qq.com/',
      titleLimit: 64,
      isEditorUrl(value) {
        try {
          const u = new URL(value);
          return u.origin === 'https://mp.weixin.qq.com' && !u.username && !u.password
            && /^\/cgi-bin\/(?:appmsg|home)/.test(u.pathname);
        } catch { return false; }
      },
      titleSelectors: ['#title', 'textarea[placeholder*="标题"]', 'input[placeholder*="标题"]'],
      bodySelectors: ['.ProseMirror[contenteditable="true"]', '.edui-body-container[contenteditable="true"]', '#edui1_iframeholder iframe'],
      accountSelectors: ['.weui-desktop-account__nickname', '.account_inbox_switch .nickname'],
      draftButtonPattern: /^(?:保存为草稿|保存草稿|存草稿)$/,
      savedTipPattern: /已保存|草稿已保存|保存成功/,
    }),
    sohu: Object.freeze({
      key: 'sohu',
      label: '搜狐号',
      channel: 'yanji-sohu-draft',
      origin: 'https://mp.sohu.com',
      editorUrl: 'https://mp.sohu.com/mpfe/v4/contentManagement/news/addarticle',
      titleLimit: 64,
      isEditorUrl(value) {
        try {
          const u = new URL(value);
          return u.origin === 'https://mp.sohu.com' && !u.username && !u.password
            && /^\/mpfe\/v4\/contentManagement\/news\/addarticle(?:\/|$)/.test(u.pathname);
        } catch { return false; }
      },
      titleSelectors: ['input[placeholder*="标题"]', 'textarea[placeholder*="标题"]', '.article-title input'],
      bodySelectors: ['.ql-editor[contenteditable="true"]', '.ProseMirror[contenteditable="true"]', '[contenteditable="true"]'],
      accountSelectors: ['.user-name', '.mp-header-user', '.account-name'],
      draftButtonPattern: /^(?:存草稿|保存草稿)$/,
      savedTipPattern: /草稿已保存|已保存|保存成功/,
    }),
    netease: Object.freeze({
      key: 'netease',
      label: '网易号',
      channel: 'yanji-netease-draft',
      origin: 'https://mp.163.com',
      editorUrl: 'https://mp.163.com/#/article-publish',
      titleLimit: 64,
      isEditorUrl(value) {
        try {
          const u = new URL(value);
          return u.origin === 'https://mp.163.com' && !u.username && !u.password
            && (u.pathname === '/' || u.pathname === '')
            && /article-publish/i.test(u.hash || '');
        } catch { return false; }
      },
      titleSelectors: ['textarea[placeholder*="标题"]', 'input[placeholder*="标题"]'],
      bodySelectors: ['.public-DraftEditor-content[contenteditable="true"]', '.ql-editor[contenteditable="true"]', '[contenteditable="true"]'],
      accountSelectors: ['.user-name', '.account-name', '.header-user'],
      draftButtonPattern: /^(?:存草稿|保存草稿)$/,
      savedTipPattern: /草稿已保存|已保存|保存成功/,
    }),
    baijiahao: Object.freeze({
      key: 'baijiahao',
      label: '百家号',
      channel: 'yanji-baijiahao-draft',
      origin: 'https://baijiahao.baidu.com',
      editorUrl: 'https://baijiahao.baidu.com/builder/rc/edit?type=news',
      titleLimit: 64,
      isEditorUrl(value) {
        try {
          const u = new URL(value);
          return u.origin === 'https://baijiahao.baidu.com' && !u.username && !u.password
            && /^\/builder\/rc\/edit(?:\/|$)/.test(u.pathname);
        } catch { return false; }
      },
      titleSelectors: ['textarea[placeholder*="标题"]', 'input[placeholder*="标题"]', '.cheetah-input'],
      bodySelectors: ['iframe#ueditor_0', '.ProseMirror[contenteditable="true"]', '[contenteditable="true"]'],
      accountSelectors: ['.author-name', '.user-name', '.mp-user-name'],
      draftButtonPattern: /^(?:存草稿|保存草稿)$/,
      savedTipPattern: /草稿已保存|已保存|保存成功/,
    }),
  });

  function matchPage(href) {
    for (const spec of Object.values(PLATFORMS)) {
      if (spec.isEditorUrl(href)) return spec;
    }
    return null;
  }

  function isSafeDraftButton(text, spec) {
    const clean = String(text || '').replace(/\s+/g, '');
    if (!clean || FORBIDDEN_PUBLISH_PATTERN.test(clean)) return false;
    return spec.draftButtonPattern.test(clean);
  }

  globalThis.YANJI_GRAPHIC_PLATFORMS = Object.freeze({
    PLATFORMS,
    FORBIDDEN_PUBLISH_PATTERN,
    keys: () => Object.keys(PLATFORMS),
    get: (key) => PLATFORMS[key] || null,
    matchPage,
    isSafeDraftButton,
  });
})();
