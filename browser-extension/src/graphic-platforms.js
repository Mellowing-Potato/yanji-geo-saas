/* Declarative platform specifications for the 5 first-batch graphic channels (PUB-02).
 * Strict draft-only invariants: every adapter blocks publish buttons and strips session query tokens. */
(() => {
  'use strict';

  const FORBIDDEN_PUBLISH_PATTERN = /发布|发表|群发|推送|公开|提交审核|提交回答|发布回答|发布笔记|publish/i;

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
      mode: 'rich_html',
      requiresTitle: true,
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
    csdn: Object.freeze({
      key: 'csdn',
      label: 'CSDN',
      channel: 'yanji-csdn-draft',
      origin: 'https://editor.csdn.net',
      editorUrl: 'https://editor.csdn.net/md/',
      titleLimit: 100,
      mode: 'markdown',
      requiresTitle: true,
      isEditorUrl(value) {
        try {
          const u = new URL(value);
          return u.origin === 'https://editor.csdn.net' && !u.username && !u.password
            && /^\/md(?:\/|$)/.test(u.pathname);
        } catch { return false; }
      },
      titleSelectors: ['input.article-bar__title', 'input[placeholder*="标题"]', 'textarea[placeholder*="标题"]'],
      bodySelectors: ['.editor__inner[contenteditable="true"]', '.CodeMirror textarea', 'textarea.markdown-input'],
      previewSelectors: ['.preview__inner', '.markdown_views', '.markdown-body'],
      accountSelectors: ['.user-name', '.csdn-profile-nickName'],
      draftButtonPattern: /^(?:保存草稿|存草稿)$/,
      savedTipPattern: /草稿已保存|已保存|保存成功/,
    }),
    juejin: Object.freeze({
      key: 'juejin',
      label: '稀土掘金',
      channel: 'yanji-juejin-draft',
      origin: 'https://juejin.cn',
      editorUrl: 'https://juejin.cn/editor/drafts/new?v=2',
      titleLimit: 100,
      mode: 'markdown',
      requiresTitle: true,
      autoSavesDraft: true,
      isEditorUrl(value) {
        try {
          const u = new URL(value);
          return u.origin === 'https://juejin.cn' && !u.username && !u.password
            && /^\/editor\/drafts\/(?:new|\d+)(?:\/|$)/.test(u.pathname);
        } catch { return false; }
      },
      titleSelectors: ['input.title-input', 'input[placeholder*="标题"]'],
      bodySelectors: ['.CodeMirror textarea', '.bytemd-editor textarea', '[contenteditable="true"]'],
      previewSelectors: ['.bytemd-preview .markdown-body', '.markdown-body'],
      accountSelectors: ['.user-name', '.avatar-wrapper'],
      draftButtonPattern: /^(?:保存草稿|存草稿)$/,
      savedTipPattern: /保存成功|已保存|草稿已保存|自动保存/,
    }),
    tencent_cloud: Object.freeze({
      key: 'tencent_cloud',
      label: '腾讯云开发者社区',
      channel: 'yanji-tencent_cloud-draft',
      origin: 'https://cloud.tencent.com',
      editorUrl: 'https://cloud.tencent.com/developer/article/write',
      titleLimit: 100,
      mode: 'markdown',
      requiresTitle: true,
      isEditorUrl(value) {
        try {
          const u = new URL(value);
          return u.origin === 'https://cloud.tencent.com' && !u.username && !u.password
            && /^\/developer\/article\/write(?:\/|$)/.test(u.pathname);
        } catch { return false; }
      },
      titleSelectors: ['textarea[placeholder*="标题"]', 'input[placeholder*="标题"]'],
      bodySelectors: ['.CodeMirror textarea', '.qa-r-editor textarea', '[contenteditable="true"]'],
      previewSelectors: ['.qa-r-editor .markdown-body', '.markdown-body'],
      accountSelectors: ['.user-name', '.cdc-header__user-name'],
      draftButtonPattern: /^(?:存草稿|保存草稿)$/,
      savedTipPattern: /草稿已保存|已保存|保存成功/,
    }),
    xiaohongshu: Object.freeze({
      key: 'xiaohongshu',
      label: '小红书图文笔记',
      channel: 'yanji-xiaohongshu-draft',
      origin: 'https://creator.xiaohongshu.com',
      editorUrl: 'https://creator.xiaohongshu.com/publish/publish?from=menu&target=image',
      titleLimit: 20,
      mode: 'plain_text',
      requiresTitle: true,
      isEditorUrl(value) {
        try {
          const u = new URL(value);
          return u.origin === 'https://creator.xiaohongshu.com' && !u.username && !u.password
            && /^\/publish\/publish(?:\/|$)/.test(u.pathname);
        } catch { return false; }
      },
      titleSelectors: ['input[placeholder*="标题"]', 'input.d-text'],
      bodySelectors: ['.ql-editor[contenteditable="true"]', '.tiptap[contenteditable="true"]', '[contenteditable="true"]'],
      accountSelectors: ['.account-name', '.user-name', '.creator-name'],
      draftButtonPattern: /^(?:暂存离开|存草稿|保存草稿)$/,
      savedTipPattern: /草稿已保存|已保存|暂存成功|保存成功/,
    }),
    zhihu_answer: Object.freeze({
      key: 'zhihu_answer',
      label: '知乎回答',
      channel: 'yanji-zhihu_answer-draft',
      origin: 'https://www.zhihu.com',
      editorUrl: null,
      titleLimit: 0,
      mode: 'plain_text',
      requiresTitle: false,
      autoSavesDraft: true,
      isEditorUrl(value) {
        try {
          const u = new URL(value);
          return (u.origin === 'https://www.zhihu.com' || u.origin === 'https://zhihu.com')
            && !u.username && !u.password
            && /^\/question\/\d{1,20}(?:\/|$)/.test(u.pathname);
        } catch { return false; }
      },
      openEditorSelectors: ['button.QuestionHeader-writeAnswerButton', 'button[aria-label*="写回答"]'],
      titleSelectors: [],
      bodySelectors: ['.AnswerForm-editor .public-DraftEditor-content[contenteditable="true"]', '.public-DraftEditor-content[contenteditable="true"]'],
      accountSelectors: ['.AppHeaderProfileMenu-item'],
      draftButtonPattern: /^(?:存草稿|保存草稿)$/,
      savedTipPattern: /草稿已保存|已保存|自动保存/,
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

  function sanitizeDraftUrl(rawUrl, spec) {
    if (!spec || typeof rawUrl !== 'string' || !rawUrl.trim()) return null;
    try {
      const u = new URL(rawUrl);
      if (u.protocol !== 'https:' || u.username || u.password) return null;
      if (!spec.isEditorUrl(u.href)) return null;
      return `${u.origin}${u.pathname}`;
    } catch {
      return null;
    }
  }

  globalThis.YANJI_GRAPHIC_PLATFORMS = Object.freeze({
    PLATFORMS,
    FORBIDDEN_PUBLISH_PATTERN,
    keys: () => Object.keys(PLATFORMS),
    get: (key) => PLATFORMS[key] || null,
    matchPage,
    isSafeDraftButton,
    sanitizeDraftUrl,
  });
})();
