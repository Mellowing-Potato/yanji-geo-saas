/* Browser-extension draft assistant panel for first-batch graphic channels (PUB-02).
 * Always draft-only; coexists with WeChat official API and manual one-click copy. */
(function () {
  'use strict';

  var MIN_VERSION = '0.6.0';
  var PLATFORMS = {
    toutiao: { label: '今日头条', channel: 'yanji-toutiao-draft', titleLimit: 30, requiresTitle: true, minVersion: '0.6.0', draftsBoxUrl: 'https://mp.toutiao.com/profile_v4/graphic/articles' },
    wechat: { label: '微信公众号', channel: 'yanji-wechat-draft', titleLimit: 64, requiresTitle: true, coexistsOfficial: true, minVersion: '0.6.0', draftsBoxUrl: 'https://mp.weixin.qq.com/' },
    sohu: { label: '搜狐号', channel: 'yanji-sohu-draft', titleLimit: 64, requiresTitle: true, minVersion: '0.6.0', draftsBoxUrl: 'https://mp.sohu.com/mpfe/v4/contentManagement/news/list' },
    netease: { label: '网易号', channel: 'yanji-netease-draft', titleLimit: 64, requiresTitle: true, minVersion: '0.6.0', draftsBoxUrl: 'https://mp.163.com/' },
    baijiahao: { label: '百家号', channel: 'yanji-baijiahao-draft', titleLimit: 64, requiresTitle: true, minVersion: '0.6.0', draftsBoxUrl: 'https://baijiahao.baidu.com/builder/rc/content' },
    csdn: { label: 'CSDN', channel: 'yanji-csdn-draft', titleLimit: 100, requiresTitle: true, minVersion: '0.7.0', draftsBoxUrl: 'https://mp.csdn.net/mp_blog/manage/article' },
    juejin: { label: '稀土掘金', channel: 'yanji-juejin-draft', titleLimit: 100, requiresTitle: true, minVersion: '0.7.0', draftsBoxUrl: 'https://juejin.cn/creator/content/drafts' },
    tencent_cloud: { label: '腾讯云开发者社区', channel: 'yanji-tencent_cloud-draft', titleLimit: 100, requiresTitle: true, minVersion: '0.7.0', draftsBoxUrl: 'https://cloud.tencent.com/developer/creator/draft' },
    xiaohongshu: { label: '小红书图文笔记', channel: 'yanji-xiaohongshu-draft', titleLimit: 20, requiresTitle: true, minVersion: '0.7.0', draftsBoxUrl: 'https://creator.xiaohongshu.com/creator/notemanage' },
    zhihu_answer: { label: '知乎回答', channel: 'yanji-zhihu_answer-draft', titleLimit: 0, requiresTitle: false, minVersion: '0.7.0', draftsBoxUrl: 'https://www.zhihu.com/creator/manage/creation/all' }
  };

  var ERRORS = {
    login_required: '请先在当前 Chrome 用户资料中登录目标平台创作者后台，再重试。',
    account_mismatch: '目标平台当前登录账号与发布单绑定账号不一致，已停止写入。',
    human_verification_required: '目标平台要求人工验证，请在打开的页面完成后重试。',
    editor_not_found: '未找到平台图文编辑器，请确认页面加载完成或平台是否改版；可使用上方一键复制人工粘贴。',
    editor_not_empty: '目标编辑器已有未清空内容，已停止写入以免覆盖。',
    too_many_images: '正文图片超过上限（最多 20 张），已停止写入草稿。',
    image_transfer_failed: '正文包含不受支持或非公开 HTTPS 的图片地址（如 base64、本地或内网地址），已停止写入。',
    unsupported_content: '正文包含不受支持的嵌入标签，已停止写入草稿。',
    content_mismatch: '写入后的标题或正文未通过回读一致性校验，已停止登记草稿，请人工检查草稿箱。',
    filled_unconfirmed: '内容已填入编辑器，但未观察到平台保存草稿确认，言及不会标为已保存；请在平台页面人工核对并保存草稿。',
    draft_save_not_found: '未找到安全的「保存草稿」按钮（系统绝不点击发布按钮），请在打开的编辑器中手动保存草稿。',
    already_running: '这张发布单已有草稿任务运行，请等待当前任务结果。',
    receipt_not_confirmed: '言及未能确认写入步骤，已停止后续写入，请先检查目标平台草稿箱。',
    editor_closed: '目标平台编辑页已关闭，请核对草稿箱与发送记录。',
    request_expired: '草稿写入请求已过期，请检查平台草稿箱后再操作。'
  };

  function compareVersion(actual, minimum) {
    if (typeof actual !== 'string' || !/^\d+(?:\.\d+){0,3}$/.test(actual)) return -1;
    var a = actual.split('.').map(Number);
    var b = String(minimum).split('.').map(Number);
    var len = Math.max(a.length, b.length);
    for (var i = 0; i < len; i++) {
      var diff = (a[i] || 0) - (b[i] || 0);
      if (diff !== 0) return diff > 0 ? 1 : -1;
    }
    return 0;
  }

  function safeHttpsUrl(value) {
    if (typeof value !== 'string') return '';
    var trimmed = value.trim();
    if (!/^https:\/\/[^\s]+$/i.test(trimmed)) return '';
    try {
      var u = new URL(trimmed);
      if (u.protocol !== 'https:' || u.username || u.password) return '';
      return u.href;
    } catch (_) {
      return '';
    }
  }

  function el(tag, text, className) {
    var node = document.createElement(tag);
    if (text != null) node.textContent = text;
    if (className) node.className = className;
    return node;
  }

  function resolveChannel(platformOrPub, maybeType, maybeTargetUrl) {
    var platform = typeof platformOrPub === 'object' && platformOrPub ? platformOrPub.platform : platformOrPub;
    var type = typeof platformOrPub === 'object' && platformOrPub ? platformOrPub.type : maybeType;
    var targetUrl = typeof platformOrPub === 'object' && platformOrPub ? platformOrPub.target_url : maybeTargetUrl;
    if (type === 'post' && Object.prototype.hasOwnProperty.call(PLATFORMS, platform) && platform !== 'zhihu_answer') {
      return platform;
    }
    if (type === 'comment' && platform === 'zhihu' && /^https:\/\/(?:www\.)?zhihu\.com\/question\/\d{1,20}(?:\/|\?|#|$)/.test(String(targetUrl || '').trim())) {
      return 'zhihu_answer';
    }
    return null;
  }

  function isSupported(platformOrPub, type, targetUrl) {
    return resolveChannel(platformOrPub, type, targetUrl) !== null;
  }

  function mount(options) {
    var host = options && options.host;
    var publication = options && options.publication;
    var channelKey = publication ? resolveChannel(publication) : null;
    if (!host || !publication || !channelKey) return null;

    var meta = PLATFORMS[channelKey];
    var minVersion = meta.minVersion || MIN_VERSION;
    var channel = meta.channel;
    var path = '/api/v1/manual-publications/' + publication.id + '/browser-draft';

    var box = el('div', null, 'detail-block');
    var headingText = meta.coexistsOfficial
      ? meta.label + '浏览器草稿助手（与官方接口并存）'
      : meta.label + '浏览器草稿助手';
    var heading = el('div', headingText, 'k');
    var body = el('div', null, 'v');
    var status = el('p', '正在读取浏览器草稿记录…', 'hint');
    var titleWrap = el('label', null, 'fld fld-wide');
    var titleInput = el('input');
    titleInput.type = 'text';
    titleInput.maxLength = 128;
    titleInput.value = (publication.source_snapshot && publication.source_snapshot.title) || '';
    var titleHint = el('p', '', 'hint');
    titleWrap.append(el('span', '本渠道草稿标题（最多 ' + meta.titleLimit + ' 字符，不修改原文章）', 'fld-label'), titleInput);
    if (!meta.requiresTitle) {
      titleWrap.hidden = true;
      titleHint.hidden = true;
    }

    var sendBtn = el('button', '发送到' + meta.label + '草稿箱', 'md-btn md-btn--secondary md-btn--sm');
    sendBtn.type = 'button';
    sendBtn.disabled = true;

    var actionsRow = el('div', null, 'button-row');
    var openDraftLink = el('a', '打开草稿编辑页', 'md-btn md-btn--ghost md-btn--sm');
    openDraftLink.target = '_blank';
    openDraftLink.rel = 'noopener noreferrer';
    openDraftLink.hidden = true;
    var openDraftsBoxLink = el('a', '打开' + meta.label + '草稿箱', 'md-btn md-btn--ghost md-btn--sm');
    openDraftsBoxLink.target = '_blank';
    openDraftsBoxLink.rel = 'noopener noreferrer';
    var defaultDraftsBox = safeHttpsUrl(meta.draftsBoxUrl || '');
    if (defaultDraftsBox) {
      openDraftsBoxLink.href = defaultDraftsBox;
      openDraftsBoxLink.hidden = false;
    } else {
      openDraftsBoxLink.hidden = true;
    }
    actionsRow.append(sendBtn, openDraftLink, openDraftsBoxLink);

    var stateHint = el('p', '', 'hint');
    stateHint.hidden = true;

    var hint = el(
      'p',
      '需要 Chrome 中的言及发布草稿助手 ' + minVersion + ' 或更新版本并登录目标平台（实验适配，仅保存草稿，绝不点击公开发布；正式发布后请回填真实公开链接）。',
      'hint'
    );
    var message = el('p', '', 'form-msg');
    message.setAttribute('role', 'status');
    message.setAttribute('aria-live', 'polite');

    body.append(status, titleWrap, titleHint, actionsRow, stateHint, hint, message);
    box.append(heading, body);
    host.append(box);

    var delivery = null;
    var stale = false;
    var busy = false;
    var stopActive = null;

    function connected() { return box.isConnected !== false; }
    function updateTitleCount() {
      titleHint.textContent = '当前 ' + titleInput.value.length + ' / ' + meta.titleLimit + ' 字符。';
    }
    titleInput.addEventListener('input', updateTitleCount);
    updateTitleCount();

    function tell(text, isError) {
      if (!connected()) return;
      message.textContent = text;
      message.className = isError ? 'form-msg err' : 'form-msg ok';
    }

    function render(d, isStale) {
      delivery = d;
      stale = !!isStale;
      var labels = {
        prepared: '等待助手接收',
        filling: '正在编辑器填入内容',
        saving: '正在保存平台草稿',
        saved: '助手已保存草稿（尚未公开发布）',
        unknown: '写入结果待核对，请先检查目标平台草稿箱，勿重复创建',
        failed: '写入前已停止，可重试'
      };
      if (d) {
        status.textContent = (labels[d.status] || '待核对')
          + ' · ' + d.publication_title
          + ' · 文章 v' + d.article_version
          + (d.draft_label ? ' · ' + d.draft_label : '')
          + (stale ? ' · 历史记录：文章、发布单或账号已变化' : '')
          + (d.verified_at ? ' · 最近确认：' + new Date(d.verified_at).toLocaleString('zh-CN', { hour12: false }) : '');
        titleInput.value = d.publication_title || titleInput.value;
        titleInput.disabled = !['prepared', 'failed'].includes(d.status);
        updateTitleCount();
      } else {
        status.textContent = '尚无浏览器草稿记录；点击下方按钮将在目标平台编辑器中填入并仅保存草稿。';
        titleInput.disabled = false;
      }

      var safeDraftUrl = d && d.draft_url ? safeHttpsUrl(d.draft_url) : '';
      if (safeDraftUrl) {
        openDraftLink.href = safeDraftUrl;
        openDraftLink.hidden = false;
      } else {
        openDraftLink.href = '';
        openDraftLink.hidden = true;
      }

      var hasAccountField = Object.prototype.hasOwnProperty.call(publication, 'account_id')
        || Object.prototype.hasOwnProperty.call(publication, 'account');
      var missingAccount = hasAccountField
        && (!publication.account_id || (publication.account && publication.account.is_active === false));

      if (['draft', 'ready'].includes(publication.status)) {
        stateHint.textContent = '请先点击上方「开始发布」或在下方「流转操作」推进到「进行中」，即可启用浏览器草稿助手。';
        stateHint.hidden = false;
      } else if (publication.status === 'in_progress' && missingAccount) {
        stateHint.textContent = '该发布单尚未绑定有效的' + meta.label + '账号：请先在下方「人设与账号」新建' + meta.label + '账号，再点击本发布单右上角「编辑」绑定账号后即可发送草稿。';
        stateHint.hidden = false;
      } else {
        stateHint.textContent = '';
        stateHint.hidden = true;
      }

      var blockedByState = !!d && !['prepared', 'failed'].includes(d.status);
      sendBtn.disabled = busy || stale || !options.canTransition
        || publication.status !== 'in_progress'
        || publication.risk_status === 'blocked'
        || missingAccount
        || blockedByState;
    }

    async function refresh() {
      try {
        var resp = await options.apiGet(path);
        if (connected() && resp && resp.data) {
          var boxUrl = safeHttpsUrl(resp.data.drafts_box_url || meta.draftsBoxUrl || '');
          if (boxUrl) {
            openDraftsBoxLink.href = boxUrl;
            openDraftsBoxLink.hidden = false;
          }
          render(resp.data.delivery, resp.data.stale);
        }
      } catch (error) {
        tell((error && error.message) || '读取浏览器草稿记录失败，请刷新。', true);
      }
    }

    function post(data) {
      window.postMessage(Object.assign({ channel: channel }, data), location.origin);
    }

    function probe() {
      return new Promise(function (resolve, reject) {
        var probeId = crypto.randomUUID();
        var timer = setTimeout(function () {
          window.removeEventListener('message', onProbe);
          reject(new Error('未检测到新版草稿助手（需要 ' + minVersion + ' 或更新版本），请从本页使用说明下载更新并刷新页面。'));
        }, 1200);
        function onProbe(e) {
          if (e.source !== window || e.origin !== location.origin) return;
          var data = e.data || {};
          if (data.channel !== channel || data.type !== 'PROBE_RESULT' || data.requestId !== probeId) return;
          clearTimeout(timer);
          window.removeEventListener('message', onProbe);
          if (data.instanceOrigin && data.instanceOrigin !== location.origin) {
            reject(new Error('草稿助手绑定的实例地址与当前页面不一致，请下载当前实例的专属安装包。'));
            return;
          }
          if (compareVersion(data.version, minVersion) < 0) {
            reject(new Error('草稿助手版本过旧，请更新到 ' + minVersion + ' 或更新版本后刷新页面。'));
            return;
          }
          resolve(data);
        }
        window.addEventListener('message', onProbe);
        post({ type: 'PROBE', requestId: probeId });
      });
    }

    sendBtn.addEventListener('click', async function () {
      if (busy || stale || !connected()) return;
      var requestedTitle = meta.requiresTitle ? titleInput.value.trim() : '';
      if (meta.requiresTitle && !requestedTitle) {
        tell('请先填写本渠道草稿标题。', true);
        return;
      }
      busy = true;
      sendBtn.disabled = true;
      titleInput.disabled = true;
      tell('正在检测草稿助手版本与实例绑定…', false);
      try {
        await probe();
        if (!connected()) return;
        var startBody = { revision: publication.revision };
        if (meta.requiresTitle) startBody.publication_title = requestedTitle;
        var started = await options.apiPost(path + '/start', startBody);
        if (!connected()) return;
        render(started.data.delivery, false);
        var requestId = crypto.randomUUID();
        await new Promise(function (resolve) {
          var timer = setTimeout(function () {
            cleanup();
            tell('等待草稿结果超时，请先检查目标平台草稿箱；系统不会自动重复发送。', true);
            resolve();
          }, 180000);
          function cleanup() {
            clearTimeout(timer);
            window.removeEventListener('message', onMessage);
            stopActive = null;
          }
          stopActive = cleanup;
          async function onMessage(e) {
            if (e.source !== window || e.origin !== location.origin) return;
            var m = e.data || {};
            if (m.channel !== channel || m.requestId !== requestId) return;
            if (m.type === 'STAGE') {
              if (!connected()) {
                post({ type: 'STAGE_ACK', stageId: m.stageId, ok: false });
                return;
              }
              try {
                if (m.data?.delivery_id !== started.data.payload.deliveryId || m.data?.token !== started.data.request_token) {
                  throw new Error('发送凭据不一致。');
                }
                var updated = await options.apiPost(path + '/progress', m.data);
                if (connected()) render(updated.data, false);
                post({ type: 'STAGE_ACK', stageId: m.stageId, ok: true });
              } catch (error) {
                tell((error && error.message) || '写入步骤未被言及确认，已停止后续写入。', true);
                post({ type: 'STAGE_ACK', stageId: m.stageId, ok: false });
              }
              return;
            }
            if (m.type === 'RESULT') {
              cleanup();
              if (m.ok && m.saved && m.published === false) {
                tell(meta.label + '草稿已保存。尚未公开发布，请在目标平台检查并发布后再回填公开链接。', false);
              } else {
                tell(ERRORS[m.code] || '草稿写入未完成，请人工检查目标平台草稿箱。', true);
              }
              resolve();
            }
          }
          window.addEventListener('message', onMessage);
          post({ type: 'START', requestId: requestId, payload: started.data.payload });
          tell('正在打开' + meta.label + '编辑器核对账号并填入草稿…', false);
        });
      } catch (error) {
        tell((error && error.message) || '发送未能开始。', true);
      } finally {
        busy = false;
        if (connected()) {
          await refresh();
        } else if (stopActive) {
          stopActive();
        }
      }
    });

    refresh();
    return { refresh: refresh };
  }

  window.GEO_BROWSER_DRAFTS = {
    PLATFORMS: PLATFORMS,
    MIN_VERSION: MIN_VERSION,
    resolveChannel: resolveChannel,
    isSupported: isSupported,
    mount: mount
  };
})();
