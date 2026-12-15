/* User-confirmed public-URL backfill helper for PUB-04.
 * Reads verified public article tabs from the browser helper and requires explicit user confirmation
 * before calling POST /api/v1/manual-publications/{id}/backfill-public-url. */
(function () {
  'use strict';

  var CHANNEL = 'yanji-public-url-backfill';
  var MIN_VERSION = '0.7.0';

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

  function el(tag, text, className) {
    var node = document.createElement(tag);
    if (text != null) node.textContent = text;
    if (className) node.className = className;
    return node;
  }

  function sendAndWait(payload, expectType, timeoutMs) {
    return new Promise(function (resolve, reject) {
      var requestId = crypto.randomUUID();
      var timer = setTimeout(function () {
        window.removeEventListener('message', onMsg);
        reject(new Error('未检测到新版言及草稿助手（需要 ' + MIN_VERSION + ' 或更新版本），请下载更新并刷新页面，或手动粘贴公开链接。'));
      }, timeoutMs || 1500);
      function onMsg(e) {
        if (e.source !== window || e.origin !== location.origin) return;
        var data = e.data || {};
        if (data.channel !== CHANNEL || data.type !== expectType || data.requestId !== requestId) return;
        clearTimeout(timer);
        window.removeEventListener('message', onMsg);
        resolve(data);
      }
      window.addEventListener('message', onMsg);
      window.postMessage(Object.assign({ channel: CHANNEL, requestId: requestId }, payload), location.origin);
    });
  }

  function mount(options) {
    var host = options && options.host;
    var publication = options && options.publication;
    if (!host || !publication || !options.canComplete) return null;

    var box = el('div', null, 'detail-block');
    var heading = el('div', '发布后回传公开链接（衔接 GEO-08 / GEO-08B）', 'k');
    var body = el('div', null, 'v');
    var scanBtn = el('button', '从浏览器读取已发布公开链接', 'md-btn md-btn--secondary md-btn--sm');
    scanBtn.type = 'button';
    var hint = el('p', '在目标平台完成公开发布并打开正式文章详情页后，点击读取并核对确认；若停留在「发布成功」中转页，请先点文章标题进入详情页。未拿到真实公开链接不会登记为已发布。', 'hint');
    var status = el('p', '', 'form-msg');
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');

    var confirmPanel = el('div', null, 'run-form');
    confirmPanel.hidden = true;
    var candidateSelect = el('select');
    var selectWrap = el('label', null, 'fld fld-wide');
    selectWrap.append(el('span', '检测到的公开文章页（请选择对应本文的一条）', 'fld-label'), candidateSelect);

    var checkWrap = el('label', null, 'platform-draft-check fld-wide');
    var confirmCheck = el('input');
    confirmCheck.type = 'checkbox';
    checkWrap.append(confirmCheck, el('span', '我已核对以上链接为本文在目标平台的真实公开文章地址'));

    var confirmBtn = el('button', '确认回填公开链接并完成发布单', 'md-btn md-btn--primary md-btn--sm');
    confirmBtn.type = 'button';

    confirmPanel.append(selectWrap, checkWrap, confirmBtn);
    body.append(scanBtn, hint, confirmPanel, status);
    box.append(heading, body);
    host.append(box);

    var detectedVersion = null;
    var busy = false;

    function connected() { return box.isConnected !== false; }
    function tell(text, isError) {
      if (!connected()) return;
      status.textContent = text;
      status.className = isError ? 'form-msg err' : 'form-msg ok';
    }

    scanBtn.addEventListener('click', async function () {
      if (busy || !connected()) return;
      busy = true;
      scanBtn.disabled = true;
      confirmPanel.hidden = true;
      confirmCheck.checked = false;
      tell('正在向浏览器助手读取当前打开的公开文章页…', false);
      try {
        var probed = await sendAndWait({ type: 'PROBE' }, 'PROBE_RESULT', 1200);
        if (probed.instanceOrigin && probed.instanceOrigin !== location.origin) {
          throw new Error('草稿助手绑定的实例地址与当前页面不一致，请重新下载当前实例的专属安装包。');
        }
        if (compareVersion(probed.version, MIN_VERSION) < 0) {
          throw new Error('草稿助手版本过旧，请更新到 ' + MIN_VERSION + ' 或更新版本后再读取公开链接。');
        }
        detectedVersion = probed.version;

        var scanned = await sendAndWait({ type: 'SCAN_PUBLIC_URLS', platform: publication.platform }, 'SCAN_RESULT', 3000);
        if (!connected()) return;
        var list = Array.isArray(scanned.candidates) ? scanned.candidates : [];
        if (!list.length) {
          tell('未在当前浏览器检测到该平台的公开文章页（编辑器、草稿页、发布成功中转页和主页不会作为公开链接）；若平台当前停留在「发布成功」中转页或列表页，请先点击文章标题打开正式文章详情页，再回来点击读取，或手动粘贴公开链接。', true);
          return;
        }
        candidateSelect.innerHTML = '';
        list.forEach(function (item) {
          var opt = document.createElement('option');
          opt.value = item.url;
          opt.textContent = (item.title ? item.title + ' · ' : '') + item.url;
          candidateSelect.appendChild(opt);
        });
        if (options.completeUrlInput && list[0] && list[0].url) {
          options.completeUrlInput.value = list[0].url;
        }
        confirmPanel.hidden = false;
        tell('检测到 ' + list.length + ' 个公开文章页，请勾选确认后再回填登记。', false);
      } catch (error) {
        tell((error && error.message) || '读取公开链接失败，请手动粘贴。', true);
      } finally {
        busy = false;
        if (connected()) scanBtn.disabled = false;
      }
    });

    candidateSelect.addEventListener('change', function () {
      if (options.completeUrlInput) options.completeUrlInput.value = candidateSelect.value;
    });

    confirmBtn.addEventListener('click', async function () {
      if (busy || !connected()) return;
      var chosenUrl = (candidateSelect.value || '').trim();
      if (!chosenUrl) {
        tell('请先选择有效的公开文章链接。', true);
        return;
      }
      if (!confirmCheck.checked) {
        tell('请先勾选确认该链接为本文的真实公开发布页。', true);
        return;
      }
      busy = true;
      confirmBtn.disabled = true;
      try {
        var resp = await options.apiPost('/api/v1/manual-publications/' + publication.id + '/backfill-public-url', {
          public_url: chosenUrl,
          revision: publication.revision,
          user_confirmed: true,
          source: 'browser_extension',
          helper_version: detectedVersion || MIN_VERSION
        });
        if (!connected()) return;
        tell((resp && resp.message) || '已回填真实公开链接并完成发布单。', false);
        if (typeof options.onCompleted === 'function') options.onCompleted();
      } catch (error) {
        tell((error && error.message) || '回填公开链接失败，请核对链接格式。', true);
      } finally {
        busy = false;
        if (connected()) confirmBtn.disabled = false;
      }
    });

    return { box: box };
  }

  window.GEO_PUBLIC_URL_BACKFILL = {
    CHANNEL: CHANNEL,
    MIN_VERSION: MIN_VERSION,
    mount: mount
  };
})();
