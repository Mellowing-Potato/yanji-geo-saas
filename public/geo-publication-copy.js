/* Platform-aware one-click copy for manual publications with honest clipboard failure fallback. */
(function () {
  'use strict';

  var RICH_HTML_PLATFORMS = ['toutiao', 'baijiahao', 'sohu', 'netease'];
  var MARKDOWN_PLATFORMS = ['csdn', 'juejin', 'tencent_cloud'];

  function formatMeta(platform, type) {
    if (type !== 'post') {
      return { format: 'plain_text', label: '纯文本', buttonLabel: '复制正文', rich: false };
    }
    if (platform === 'wechat') {
      return { format: 'wechat_html', label: '公众号内联样式 HTML', buttonLabel: '复制公众号排版正文', rich: true };
    }
    if (RICH_HTML_PLATFORMS.indexOf(platform) !== -1) {
      return { format: 'rich_html', label: '通用富文本', buttonLabel: '复制富文本正文', rich: true };
    }
    if (MARKDOWN_PLATFORMS.indexOf(platform) !== -1) {
      return { format: 'markdown', label: '原生 Markdown', buttonLabel: '复制 Markdown 正文', rich: false };
    }
    return { format: 'plain_text', label: '纯文本', buttonLabel: '复制正文', rich: false };
  }

  function makeError(code, message) {
    var err = new Error(message);
    err.code = code;
    return err;
  }

  function hasTextClipboard() {
    return typeof navigator !== 'undefined'
      && !!navigator.clipboard
      && typeof navigator.clipboard.writeText === 'function';
  }

  function hasRichClipboard() {
    return typeof navigator !== 'undefined'
      && !!navigator.clipboard
      && typeof navigator.clipboard.write === 'function'
      && typeof ClipboardItem === 'function';
  }

  function manualTextFor(data, kind) {
    if (!data) return '';
    if (kind === 'title') return data.title || '';
    if (data.format === 'markdown') return data.markdown || data.plain_text || '';
    if (data.html) return data.plain_text || data.html;
    return data.plain_text || '';
  }

  function writeClipboard(options) {
    var rich = !!(options && options.rich);
    var html = options && options.html;
    var text = String((options && options.text) || '');

    if (rich) {
      if (!hasRichClipboard()) {
        return Promise.reject(makeError('clipboard_rich_unavailable', '当前浏览器不支持富文本剪贴板，请从下方手动复制。'));
      }
      if (typeof html !== 'string' || !html.length) {
        return Promise.reject(makeError('empty_payload', '富文本内容为空，请刷新后重试。'));
      }
      try {
        var item = new ClipboardItem({
          'text/html': new Blob([html], { type: 'text/html' }),
          'text/plain': new Blob([text], { type: 'text/plain' })
        });
        return Promise.resolve(navigator.clipboard.write([item])).catch(function () {
          throw makeError('clipboard_denied', '剪贴板写入被拒绝，请从下方手动复制。');
        });
      } catch (error) {
        return Promise.reject(error && error.code ? error : makeError('clipboard_denied', '剪贴板写入失败，请从下方手动复制。'));
      }
    }

    if (!hasTextClipboard()) {
      return Promise.reject(makeError('clipboard_unavailable', '当前浏览器未提供剪贴板接口，请从下方手动复制。'));
    }
    try {
      return Promise.resolve(navigator.clipboard.writeText(text)).catch(function () {
        throw makeError('clipboard_denied', '剪贴板写入被拒绝，请从下方手动复制。');
      });
    } catch (error) {
      return Promise.reject(error && error.code ? error : makeError('clipboard_denied', '剪贴板写入失败，请从下方手动复制。'));
    }
  }

  function copyPublication(options) {
    var publication = options.publication;
    var kind = options.kind === 'title' ? 'title' : 'body';
    var meta = formatMeta(publication.platform, publication.type);
    var isStale = typeof options.isStale === 'function' ? options.isStale : function () { return false; };
    var onStatus = typeof options.onStatus === 'function' ? options.onStatus : function () {};
    var onManualFallback = typeof options.onManualFallback === 'function' ? options.onManualFallback : function () {};

    var query = 'revision=' + encodeURIComponent(publication.revision);
    if (options.projectQuery) query += '&' + options.projectQuery;
    var url = '/api/v1/manual-publications/' + publication.id + '/copy-payload?' + query;

    onStatus('正在准备' + (kind === 'title' ? '标题' : meta.label + '正文') + '…', false);

    var dataPromise = Promise.resolve().then(function () {
      return options.apiGet(url);
    }).then(function (response) {
      var data = response && response.data;
      if (!data || data.publication_id !== publication.id || data.platform !== publication.platform
        || data.automatic_remote_save !== false) {
        throw makeError('invalid_payload', '复制内容未准备完整，请刷新后重试。');
      }
      if (kind === 'title' && !String(data.title || '').trim()) {
        throw makeError('empty_title', '当前发布单缺少标题，请检查关联文章。');
      }
      return data;
    });
    dataPromise.catch(function () {});

    var wantsRich = kind === 'body' && meta.rich;

    if (wantsRich && !hasRichClipboard()) {
      return dataPromise.then(function (data) {
        if (isStale()) return { ok: false, code: 'stale' };
        var msg = '当前浏览器不支持富文本剪贴板，请从下方手动复制框复制。';
        onManualFallback(manualTextFor(data, kind), data, kind);
        onStatus(msg, true);
        return { ok: false, code: 'clipboard_rich_unavailable', message: msg };
      }, function (error) {
        if (isStale()) return { ok: false, code: 'stale' };
        var msg = (error && error.message) || '复制内容准备失败，请刷新后重试。';
        onStatus(msg, true);
        return { ok: false, code: (error && error.code) || 'fetch_failed', message: msg };
      });
    }

    if (!wantsRich && !hasTextClipboard()) {
      return dataPromise.then(function (data) {
        if (isStale()) return { ok: false, code: 'stale' };
        var msg = '当前浏览器未提供剪贴板接口，请从下方手动复制框复制。';
        onManualFallback(manualTextFor(data, kind), data, kind);
        onStatus(msg, true);
        return { ok: false, code: 'clipboard_unavailable', message: msg };
      }, function (error) {
        if (isStale()) return { ok: false, code: 'stale' };
        var msg = (error && error.message) || '复制内容准备失败，请刷新后重试。';
        onStatus(msg, true);
        return { ok: false, code: (error && error.code) || 'fetch_failed', message: msg };
      });
    }

    var writePromise;
    if (wantsRich) {
      var htmlBlobPromise = dataPromise.then(function (data) {
        if (isStale()) throw makeError('stale', '页面已切换');
        if (typeof data.html !== 'string' || !data.html.length) {
          throw makeError('empty_payload', '富文本内容缺失，请刷新后重试。');
        }
        return new Blob([data.html], { type: 'text/html' });
      });
      var plainBlobPromise = dataPromise.then(function (data) {
        if (isStale()) throw makeError('stale', '页面已切换');
        return new Blob([String(data.plain_text || '')], { type: 'text/plain' });
      });
      htmlBlobPromise.catch(function () {});
      plainBlobPromise.catch(function () {});
      try {
        writePromise = Promise.resolve(navigator.clipboard.write([new ClipboardItem({
          'text/html': htmlBlobPromise,
          'text/plain': plainBlobPromise
        })]));
      } catch (error) {
        writePromise = Promise.reject(error);
      }
    } else {
      writePromise = dataPromise.then(function (data) {
        if (isStale()) throw makeError('stale', '页面已切换');
        var text = kind === 'title'
          ? String(data.title || '')
          : (data.format === 'markdown' ? String(data.markdown || data.plain_text || '') : String(data.plain_text || ''));
        return navigator.clipboard.writeText(text);
      });
    }

    return Promise.all([dataPromise, writePromise]).then(function (results) {
      var data = results[0];
      if (isStale()) return { ok: false, code: 'stale' };
      var label = kind === 'title' ? '标题' : ((data.format_label || meta.label) + '正文');
      var msg = '已复制' + label + '，请到平台粘贴。';
      onStatus(msg, false);
      return { ok: true, format: data.format, message: msg };
    }, function (error) {
      if (isStale() || (error && error.code === 'stale')) return { ok: false, code: 'stale' };
      return dataPromise.then(function (data) {
        if (isStale()) return { ok: false, code: 'stale' };
        var msg = (error && error.code === 'empty_payload')
          ? error.message
          : '剪贴板写入被拒绝或不可用，请从下方手动复制框复制。';
        onManualFallback(manualTextFor(data, kind), data, kind);
        onStatus(msg, true);
        return { ok: false, code: 'clipboard_denied', message: msg };
      }, function (fetchError) {
        if (isStale()) return { ok: false, code: 'stale' };
        var msg = (fetchError && fetchError.message) || '复制失败，请刷新后重试。';
        onStatus(msg, true);
        return { ok: false, code: (fetchError && fetchError.code) || 'fetch_failed', message: msg };
      });
    });
  }

  function mount(options) {
    var titleButton = options.titleButton;
    var bodyButton = options.bodyButton;
    var messageEl = options.messageEl;
    var manualBox = options.manualBox;
    var manualLabel = options.manualLabel;
    var manualTextarea = options.manualTextarea;
    var publication = options.publication;
    var generation = 0;

    function isConnected() {
      var anchor = bodyButton || titleButton || messageEl;
      return !anchor || anchor.isConnected !== false;
    }

    function setStatus(text, isError) {
      if (!messageEl || !isConnected()) return;
      messageEl.textContent = text;
      messageEl.className = 'form-msg ' + (isError ? 'err' : 'ok');
    }

    function showManual(text, data, kind) {
      if (!manualBox || !manualTextarea || !isConnected()) return;
      manualBox.hidden = false;
      if (manualLabel) {
        var fmt = kind === 'title' ? '标题' : ((data && data.format_label) || formatMeta(publication.platform, publication.type).label);
        manualLabel.textContent = '手动复制（' + fmt + '，请全选复制后粘贴到目标平台）';
      }
      manualTextarea.value = text;
    }

    function hideManual() {
      if (manualBox) manualBox.hidden = true;
    }

    function run(kind) {
      var seq = ++generation;
      hideManual();
      return copyPublication({
        publication: publication,
        kind: kind,
        apiGet: options.apiGet,
        projectQuery: options.projectQuery || '',
        isStale: function () { return seq !== generation || !isConnected(); },
        onStatus: setStatus,
        onManualFallback: showManual
      });
    }

    if (titleButton) {
      titleButton.addEventListener('click', function () { run('title'); });
    }
    if (bodyButton) {
      bodyButton.addEventListener('click', function () { run('body'); });
    }

    return { copy: run };
  }

  window.GEO_PUBLICATION_COPY = {
    formatMeta: formatMeta,
    writeClipboard: writeClipboard,
    copyPublication: copyPublication,
    mount: mount
  };
})();
