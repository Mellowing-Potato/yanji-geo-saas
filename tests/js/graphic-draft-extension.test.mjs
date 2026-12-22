import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { createHash, webcrypto } from 'node:crypto';

const read = file => fs.readFileSync(new URL('../../' + file, import.meta.url), 'utf8');

const PLATFORM_URLS = {
  toutiao: 'https://mp.toutiao.com/profile_v4/graphic/publish',
  wechat: 'https://mp.weixin.qq.com/cgi-bin/appmsg?t=media/appmsg_edit&action=edit',
  sohu: 'https://mp.sohu.com/mpfe/v4/contentManagement/news/addarticle',
  netease: 'https://mp.163.com/#/article-publish',
  baijiahao: 'https://baijiahao.baidu.com/builder/rc/edit?type=news',
};

function makePayload(platform, overrides = {}) {
  const html = '<article><p>完整正文内容</p></article>';
  return {
    deliveryId: 101,
    token: '00000000-0000-4000-8000-000000000001',
    platform,
    accountName: '官方认证号',
    title: '实测图文标题',
    html,
    plainText: '完整正文内容',
    textHash: createHash('sha256').update('完整正文内容').digest('hex'),
    imageCount: 0,
    editorUrl: PLATFORM_URLS[platform],
    expiresAt: Date.now() + 300000,
    ...overrides,
  };
}

test('graphic-bridge and graphic-worker register all 5 PUB-02 channels on shared YANJI_ADAPTERS', async () => {
  const origin = 'http://localhost:8000';
  const posts = [];
  const windowHandlers = [];
  const bridgeCtx = vm.createContext({
    window: {
      addEventListener(type, cb) { if (type === 'message') windowHandlers.push(cb); },
      postMessage(msg) { posts.push(msg); },
    },
    location: { origin, href: origin + '/manual-publish', pathname: '/manual-publish' },
    chrome: {
      runtime: {
        id: 'ext-1',
        getManifest: () => ({ version: '0.6.0' }),
        onMessage: { addListener() {} },
        async sendMessage() { return { ok: true }; },
      },
    },
    URL, Map, Set, crypto: webcrypto, setTimeout, clearTimeout,
    YANJI_INSTANCE: { origin, id: 'inst-1', version: '0.6.0' },
  });
  vm.runInContext(read('browser-extension/src/instance-runtime.js'), bridgeCtx);
  vm.runInContext(read('browser-extension/src/adapter-framework.js'), bridgeCtx);
  vm.runInContext(read('browser-extension/src/graphic-platforms.js'), bridgeCtx);
  vm.runInContext(read('browser-extension/src/graphic-bridge.js'), bridgeCtx);

  for (const platform of ['toutiao', 'wechat', 'sohu', 'netease', 'baijiahao']) {
    const reqId = 'probe-pub02-1234567890-' + platform;
    windowHandlers.forEach(h => h({
      source: bridgeCtx.window, origin,
      data: { channel: `yanji-${platform}-draft`, type: 'PROBE', requestId: reqId },
    }));
    const reply = posts.find(p => p.requestId === reqId && p.type === 'PROBE_RESULT');
    assert.ok(reply, `PROBE_RESULT missing for ${platform}`);
    assert.equal(reply.version, '0.6.0');
    assert.equal(reply.instanceOrigin, origin);
    assert.equal(reply.draftOnly, true);
  }

  // Worker registration check
  const listeners = [];
  const opened = [];
  const stored = new Map();
  const workerCtx = vm.createContext({
    chrome: {
      storage: {
        session: {
          async get(key) { return key == null ? Object.fromEntries(stored) : { [key]: stored.get(key) }; },
          async set(items) { Object.entries(items).forEach(([k, v]) => stored.set(k, structuredClone(v))); },
          async remove(keys) { for (const k of Array.isArray(keys) ? keys : [keys]) stored.delete(k); },
        },
      },
      tabs: {
        async create({ url }) { opened.push(url); return { id: 77 }; },
        async sendMessage(_id, msg) {
          if (msg.type === 'YANJI_SOURCE_PROBE') return { ok: true, origin };
          return { ok: true };
        },
        onRemoved: { addListener() {} },
      },
      runtime: {
        getManifest: () => ({ version: '0.6.0' }),
        onMessage: { addListener(cb) { listeners.push(cb); } },
      },
    },
    URL, Date, Set, Map, Object,
    YANJI_INSTANCE: { origin, id: 'inst-1', version: '0.6.0' },
  });
  vm.runInContext(read('browser-extension/src/instance-runtime.js'), workerCtx);
  vm.runInContext(read('browser-extension/src/adapter-framework.js'), workerCtx);
  vm.runInContext(read('browser-extension/src/graphic-platforms.js'), workerCtx);
  vm.runInContext(read('browser-extension/src/service-worker.js'), workerCtx);
  vm.runInContext(read('browser-extension/src/weibo-worker.js'), workerCtx);
  vm.runInContext(read('browser-extension/src/graphic-worker.js'), workerCtx);

  assert.deepEqual(
    [...workerCtx.YANJI_ADAPTERS.registeredPlatforms()],
    ['zhihu', 'weibo', 'toutiao', 'wechat', 'sohu', 'netease', 'baijiahao', 'csdn', 'juejin', 'tencent_cloud', 'xiaohongshu', 'zhihu_answer'],
  );

  // Toutiao title > 30 chars rejected before opening tab
  const sendWorker = (msg, sender) => new Promise(resolve => {
    for (const l of listeners) {
      if (l(msg, sender, resolve) === true) return;
    }
    resolve(null);
  });
  const sourceSender = { tab: { id: 5 }, documentId: 'doc-1', url: origin + '/manual-publish' };
  const tooLong = await sendWorker({
    type: 'YANJI_GRAPHIC_START_TOUTIAO',
    requestId: 'start-pub02-1234567890',
    payload: makePayload('toutiao', { title: '字'.repeat(31) }),
  }, sourceSender);
  assert.equal(tooLong.ok, false);
  assert.equal(tooLong.code, 'invalid_payload');
  assert.equal(opened.length, 0);
});

test('graphic-platforms strictly rejects publish buttons and accepts only draft-save buttons', () => {
  const ctx = vm.createContext({ URL });
  vm.runInContext(read('browser-extension/src/graphic-platforms.js'), ctx);
  const reg = ctx.YANJI_GRAPHIC_PLATFORMS;

  for (const spec of Object.values(reg.PLATFORMS)) {
    for (const dangerous of ['发布', '预览并发布', '发表', '群发', '立即发布', '保存并发布', 'Publish']) {
      assert.equal(reg.isSafeDraftButton(dangerous, spec), false, `${spec.key} must block "${dangerous}"`);
    }
    assert.equal(reg.isSafeDraftButton('保存草稿', spec), true, `${spec.key} must accept 保存草稿`);
  }
  assert.equal(reg.isSafeDraftButton('保存为草稿', reg.get('wechat')), true);
});

async function runGraphicEditor({
  platform = 'toutiao',
  accountText = '官方认证号',
  existingBody = '',
  draftButtonText = '保存草稿',
  hasPublishButton = true,
  simulateSavedTip = true,
  unsafeImage = false,
  captcha = false,
  payloadOverride = {},
} = {}) {
  const url = new URL(PLATFORM_URLS[platform]);
  let msgHandler;
  let finishResolve;
  const finished = new Promise(resolve => { finishResolve = resolve; });
  const stages = [];
  let publishClicks = 0;
  let draftClicks = 0;
  let bodySavedText = '';

  class TextArea {
    tagName = 'TEXTAREA';
    #v = '';
    get value() { return this.#v; }
    set value(v) { this.#v = v; }
    dispatchEvent() {}
  }
  const titleEl = new TextArea();
  const editorEl = {
    tagName: 'DIV',
    textContent: existingBody,
    innerHTML: existingBody,
    focus() {},
    dispatchEvent(ev) {
      if (ev.type === 'paste') {
        ev.preventDefault();
        this.textContent = ev.clipboardData.getData('text/plain');
      }
    },
  };
  const draftBtn = {
    textContent: draftButtonText,
    disabled: false,
    click() {
      draftClicks++;
      if (simulateSavedTip) bodySavedText = '草稿已保存 16:05';
    },
  };
  const publishBtn = {
    textContent: platform === 'wechat' ? '发表' : '发布',
    disabled: false,
    click() { publishClicks++; },
  };
  const buttons = [publishBtn];
  if (draftButtonText) buttons.push(draftBtn);

  const document = {
    body: { get textContent() { return bodySavedText; } },
    querySelector(sel) {
      if (sel.includes('captcha')) return captcha ? {} : null;
      if (sel === 'input[type="password"]') return null;
      if (sel.includes('标题') || sel === '#title') return titleEl;
      if (sel.includes('contenteditable') || sel.includes('iframe')) return editorEl;
      if (sel.includes('name') || sel.includes('nickname') || sel.includes('user')) {
        return accountText ? { textContent: accountText } : null;
      }
      return null;
    },
    querySelectorAll(sel) {
      if (sel.includes('button')) return buttons;
      return [];
    },
    createRange: () => ({ selectNodeContents() {} }),
  };

  const payload = makePayload(platform, {
    ...(unsafeImage ? { html: '<article><p>完整正文内容</p><img src="https://127.0.0.1/a.png"></article>', imageCount: 1 } : {}),
    ...payloadOverride,
  });

  const ctx = vm.createContext({
    URL,
    location: { href: url.href, origin: url.origin, pathname: url.pathname, hash: url.hash },
    document,
    window: { getSelection: () => ({ removeAllRanges() {}, addRange() {} }) },
    HTMLTextAreaElement: TextArea,
    HTMLInputElement: TextArea,
    Event: class {},
    DataTransfer: class {
      m = new Map();
      setData(k, v) { this.m.set(k, v); }
      getData(k) { return this.m.get(k) || ''; }
    },
    ClipboardEvent: class {
      constructor(type, opts) { this.type = type; Object.assign(this, opts); this.defaultPrevented = false; }
      preventDefault() { this.defaultPrevented = true; }
    },
    DOMParser: class {
      parseFromString(html) {
        const imgs = [...html.matchAll(/<img[^>]+src="([^"]+)"/gi)].map(m => ({ getAttribute: () => m[1] }));
        return {
          querySelector: (sel) => (/<script/i.test(html) && sel.includes('script') ? {} : null),
          querySelectorAll: (sel) => (sel === 'img' ? imgs : []),
        };
      }
    },
    TextEncoder,
    Uint8Array,
    crypto: webcrypto,
    Date: { now: (() => { let t = Date.now(); return () => { t += 500; return t; }; })() },
    setTimeout(cb) { setImmediate(cb); },
    chrome: {
      runtime: {
        getManifest: () => ({ version: '0.6.0' }),
        onMessage: { addListener(cb) { msgHandler = cb; } },
        async sendMessage(msg) {
          if (msg.type.startsWith('YANJI_GRAPHIC_PROGRESS_')) {
            stages.push(msg.data);
            return { ok: true };
          }
          if (msg.type.startsWith('YANJI_GRAPHIC_FINISH_')) {
            finishResolve(msg.result);
          }
          return { ok: true };
        },
      },
    },
  });

  vm.runInContext(read('browser-extension/src/image-boundary.js'), ctx);
  vm.runInContext(read('browser-extension/src/graphic-platforms.js'), ctx);
  vm.runInContext(read('browser-extension/src/graphic-article.js'), ctx);

  msgHandler({ type: 'YANJI_GRAPHIC_RUN', platform, payload }, {}, () => {});
  const result = await finished;
  return { result, stages, publishClicks, draftClicks, title: titleEl.value, body: editorEl.textContent };
}

test('all 5 graphic editors fill title+body, verify readback hash, click ONLY draft-save and never click publish', async () => {
  for (const platform of ['toutiao', 'wechat', 'sohu', 'netease', 'baijiahao']) {
    const out = await runGraphicEditor({
      platform,
      draftButtonText: platform === 'wechat' ? '保存为草稿' : '保存草稿',
    });
    assert.equal(out.result.ok, true, platform);
    assert.equal(out.result.saved, true, platform);
    assert.equal(out.result.published, false, platform);
    assert.equal(out.draftClicks, 1, platform);
    assert.equal(out.publishClicks, 0, `${platform} must NEVER click publish`);
    assert.deepEqual(out.stages.map(s => s.stage), ['filling', 'saving', 'saved'], platform);
  }
});

test('account mismatch, non-empty editor, unsafe image, captcha, missing draft button and unconfirmed save all fail closed', async () => {
  const mismatch = await runGraphicEditor({ accountText: '别人账号' });
  assert.equal(mismatch.result.code, 'account_mismatch');
  assert.equal(mismatch.draftClicks, 0);

  const nonEmpty = await runGraphicEditor({ existingBody: '已有未保存内容' });
  assert.equal(nonEmpty.result.code, 'editor_not_empty');
  assert.equal(nonEmpty.draftClicks, 0);

  const badImg = await runGraphicEditor({ unsafeImage: true });
  assert.equal(badImg.result.code, 'image_transfer_failed');
  assert.equal(badImg.draftClicks, 0);

  const captcha = await runGraphicEditor({ captcha: true });
  assert.equal(captcha.result.code, 'human_verification_required');
  assert.equal(captcha.draftClicks, 0);

  const noDraftBtn = await runGraphicEditor({ draftButtonText: '' });
  assert.equal(noDraftBtn.result.code, 'draft_save_not_found');
  assert.equal(noDraftBtn.publishClicks, 0);

  const unconfirmed = await runGraphicEditor({ simulateSavedTip: false });
  assert.equal(unconfirmed.result.ok, false);
  assert.equal(unconfirmed.result.code, 'filled_unconfirmed');
  assert.equal(unconfirmed.result.saved, false);
  assert.equal(unconfirmed.publishClicks, 0);
});

test('PUB-03 vertical channels (CSDN/Juejin/Tencent Cloud Markdown, Xiaohongshu note, Zhihu answer) save drafts only', async () => {
  const verticalUrls = {
    csdn: 'https://editor.csdn.net/md/',
    juejin: 'https://juejin.cn/editor/drafts/new?v=2',
    tencent_cloud: 'https://cloud.tencent.com/developer/article/write',
    xiaohongshu: 'https://creator.xiaohongshu.com/publish/publish?from=menu&target=image',
    zhihu_answer: 'https://www.zhihu.com/question/123456789',
  };

  for (const [platform, editorUrl] of Object.entries(verticalUrls)) {
    const isMd = ['csdn', 'juejin', 'tencent_cloud'].includes(platform);
    const isAnswer = platform === 'zhihu_answer';
    const rawBody = isMd ? '## 要点\n\n**加粗**' : '纯文本草稿正文';
    const payload = {
      deliveryId: 202,
      token: '00000000-0000-4000-8000-000000000002',
      platform,
      mode: isMd ? 'markdown' : 'plain_text',
      requiresTitle: !isAnswer,
      accountName: '官方认证号',
      title: isAnswer ? '知乎回答 #123456789' : '垂直渠道标题',
      html: null,
      markdown: isMd ? rawBody : null,
      plainText: rawBody,
      textHash: createHash('sha256').update(rawBody.replace(/\s+/g, '')).digest('hex'),
      imageCount: 0,
      editorUrl,
      expiresAt: Date.now() + 300000,
    };

    const url = new URL(editorUrl);
    let msgHandler;
    let finishResolve;
    const finished = new Promise(resolve => { finishResolve = resolve; });
    const stages = [];
    let publishClicks = 0;
    let draftClicks = 0;
    let bodySavedText = platform === 'juejin' || isAnswer ? '草稿已保存' : '';

    class TextArea {
      tagName = 'TEXTAREA';
      #v = '';
      get value() { return this.#v; }
      set value(v) { this.#v = v; }
      dispatchEvent() {}
    }
    const titleEl = new TextArea();
    const editorEl = isMd ? new TextArea() : {
      tagName: 'DIV',
      value: '',
      textContent: '',
      focus() {},
      dispatchEvent(ev) {
        if (ev.type === 'paste') {
          ev.preventDefault();
          this.textContent = ev.clipboardData.getData('text/plain');
        }
      },
    };
    const draftBtn = {
      textContent: platform === 'xiaohongshu' ? '暂存离开' : '保存草稿',
      disabled: false,
      click() { draftClicks++; bodySavedText = '草稿已保存'; },
    };
    const publishBtn = {
      textContent: isAnswer ? '发布回答' : '发布',
      disabled: false,
      click() { publishClicks++; },
    };

    const ctx = vm.createContext({
      URL,
      location: { href: url.href, origin: url.origin, pathname: url.pathname, hash: url.hash },
      document: {
        body: { get textContent() { return bodySavedText; } },
        querySelector(sel) {
          if (sel.includes('captcha') || sel === 'input[type="password"]') return null;
          if (!isAnswer && (sel.includes('标题') || sel.includes('title'))) return titleEl;
          if (sel.includes('textarea') || sel.includes('contenteditable')) return editorEl;
          return null;
        },
        querySelectorAll(sel) {
          if (sel.includes('button')) return (platform === 'juejin' || isAnswer) ? [publishBtn] : [publishBtn, draftBtn];
          return [];
        },
        createRange: () => ({ selectNodeContents() {} }),
      },
      window: { getSelection: () => ({ removeAllRanges() {}, addRange() {} }) },
      HTMLTextAreaElement: TextArea,
      HTMLInputElement: TextArea,
      Event: class {},
      DataTransfer: class {
        m = new Map();
        setData(k, v) { this.m.set(k, v); }
        getData(k) { return this.m.get(k) || ''; }
      },
      ClipboardEvent: class {
        constructor(type, opts) { this.type = type; Object.assign(this, opts); this.defaultPrevented = false; }
        preventDefault() { this.defaultPrevented = true; }
      },
      TextEncoder, Uint8Array, crypto: webcrypto,
      Date: { now: (() => { let t = Date.now(); return () => { t += 500; return t; }; })() },
      setTimeout(cb) { setImmediate(cb); },
      chrome: {
        runtime: {
          getManifest: () => ({ version: '0.7.0' }),
          onMessage: { addListener(cb) { msgHandler = cb; } },
          async sendMessage(msg) {
            if (msg.type.startsWith('YANJI_GRAPHIC_PROGRESS_')) { stages.push(msg.data); return { ok: true }; }
            if (msg.type.startsWith('YANJI_GRAPHIC_FINISH_')) finishResolve(msg.result);
            return { ok: true };
          },
        },
      },
    });
    vm.runInContext(read('browser-extension/src/image-boundary.js'), ctx);
    vm.runInContext(read('browser-extension/src/graphic-platforms.js'), ctx);
    vm.runInContext(read('browser-extension/src/graphic-article.js'), ctx);

    msgHandler({ type: 'YANJI_GRAPHIC_RUN', platform, payload }, {}, () => {});
    const res = await finished;
    assert.equal(res.ok, true, platform);
    assert.equal(res.saved, true, platform);
    assert.equal(res.published, false, platform);
    assert.equal(publishClicks, 0, `${platform} must NEVER click publish`);
    assert.deepEqual(stages.map(s => s.stage), ['filling', 'saving', 'saved'], platform);
  }
});

test('juejin CodeMirror virtualized editor verifies via renderedTextHash on preview pane and reports sanitized draft_url', async () => {
  const hash = (s) => createHash('sha256').update(String(s).replace(/[\s\u00a0\u200b-\u200d\ufeff]+/g, '')).digest('hex');
  const md = '## 什么是GEO\n\n**言及**是开源工作台。';
  const renderedClean = '什么是GEO言及是开源工作台。';
  const mdHash = hash(md);
  const renderedHash = hash(renderedClean);

  async function runCodeMirrorCase({
    tamperPreview = false,
    initialCmCode = '',
    initialPreviewText = '',
    headerBanner = '',
    usePaste = false,
  } = {}) {
    class TextArea {
      #v = '';
      tagName = 'TEXTAREA';
      get value() { return this.#v; }
      set value(v) { this.#v = String(v); }
      dispatchEvent() {}
      focus() {}
    }
    let finishResolve;
    const finished = new Promise(resolve => { finishResolve = resolve; });
    const stages = [];
    let msgHandler = null;
    const titleEl = new TextArea();
    let previewText = initialPreviewText;
    let bodySaved = false;
    let pasteEvents = 0;
    const loc = {
      href: 'https://juejin.cn/editor/drafts/new?v=2',
      origin: 'https://juejin.cn',
      pathname: '/editor/drafts/new',
      hash: '',
    };
    const cmWrapper = {
      tagName: 'DIV',
      querySelector(sel) {
        return sel === '.CodeMirror-code' ? { textContent: initialCmCode } : null;
      },
    };
    const cmTextarea = new TextArea();
    cmTextarea.closest = (sel) => (sel === '.CodeMirror' ? cmWrapper : null);
    cmTextarea.dispatchEvent = (ev) => {
      const ingest = () => {
        previewText = tamperPreview ? '被截断的预览正文' : renderedClean;
        bodySaved = true;
        cmTextarea.value = '';
        loc.href = 'https://juejin.cn/editor/drafts/7719096262658965544?token=should-strip';
        loc.pathname = '/editor/drafts/7719096262658965544';
      };
      if (ev && ev.type === 'paste') {
        pasteEvents++;
        if (usePaste) {
          ev.preventDefault?.();
          ingest();
        }
      } else if (ev && ev.type === 'input' && !usePaste) {
        ingest();
      }
    };
    const previewEl = {
      get textContent() { return '.theme{color:red}' + previewText; },
      cloneNode() {
        let stripped = false;
        return {
          querySelectorAll(sel) {
            return sel.includes('style') ? [{ remove() { stripped = true; } }] : [];
          },
          get textContent() { return stripped ? previewText : '.theme{color:red}' + previewText; },
        };
      },
    };
    const ctx = vm.createContext({
      URL,
      location: loc,
      document: {
        body: { get textContent() { return bodySaved ? headerBanner + '保存成功' : headerBanner; } },
        querySelector(sel) {
          if (sel.includes('captcha') || sel === 'input[type="password"]') return null;
          if (sel.includes('title')) return titleEl;
          if (sel.includes('CodeMirror textarea')) return cmTextarea;
          if (sel.includes('markdown-body')) return previewEl;
          return null;
        },
        querySelectorAll: () => [],
        createRange: () => ({ selectNodeContents() {} }),
      },
      window: { getSelection: () => ({ removeAllRanges() {}, addRange() {} }) },
      HTMLTextAreaElement: TextArea,
      HTMLInputElement: TextArea,
      Event: class { constructor(type) { this.type = type; } },
      DataTransfer: class {
        m = new Map();
        setData(k, v) { this.m.set(k, v); }
        getData(k) { return this.m.get(k) || ''; }
      },
      ClipboardEvent: class {
        constructor(t, o) { this.type = t; Object.assign(this, o); this.defaultPrevented = false; }
        preventDefault() { this.defaultPrevented = true; }
      },
      TextEncoder, Uint8Array, crypto: webcrypto,
      Date: { now: (() => { let t = Date.now(); return () => { t += 150; return t; }; })() },
      setTimeout(cb) { setImmediate(cb); },
      chrome: {
        runtime: {
          getManifest: () => ({ version: '0.7.0' }),
          onMessage: { addListener(cb) { msgHandler = cb; } },
          async sendMessage(msg) {
            if (msg.type.startsWith('YANJI_GRAPHIC_PROGRESS_')) { stages.push(msg.data); return { ok: true }; }
            if (msg.type.startsWith('YANJI_GRAPHIC_FINISH_')) finishResolve(msg.result);
            return { ok: true };
          },
        },
      },
    });
    vm.runInContext(read('browser-extension/src/image-boundary.js'), ctx);
    vm.runInContext(read('browser-extension/src/graphic-platforms.js'), ctx);
    vm.runInContext(read('browser-extension/src/graphic-article.js'), ctx);

    msgHandler({
      type: 'YANJI_GRAPHIC_RUN',
      platform: 'juejin',
      payload: {
        deliveryId: 91, token: 'tok-91', platform: 'juejin', mode: 'markdown', requiresTitle: true,
        accountName: '', title: '掘金测试标题', html: null, markdown: md, plainText: md,
        textHash: mdHash, renderedTextHash: renderedHash, imageCount: 0,
        editorUrl: 'https://juejin.cn/editor/drafts/new?v=2', expiresAt: Date.now() + 600000,
      },
    }, {}, () => {});
    const res = await finished;
    return { res, stages, pasteEvents };
  }

  const ok = await runCodeMirrorCase({ tamperPreview: false });
  assert.equal(ok.res.ok, true);
  assert.equal(ok.res.saved, true);
  assert.equal(ok.res.published, false);
  const savedStage = ok.stages.find(s => s.stage === 'saved');
  assert.equal(savedStage?.draft_url, 'https://juejin.cn/editor/drafts/7719096262658965544');

  // Fresh CodeMirror 5 renders U+200B in .CodeMirror-code and Juejin header always reads 文章将自动保存至草稿箱.
  const zwspOk = await runCodeMirrorCase({
    initialCmCode: '\u200b',
    headerBanner: '文章将自动保存至草稿箱',
    usePaste: true,
  });
  assert.equal(zwspOk.res.ok, true, 'Empty CodeMirror line with U+200B must not trigger editor_not_empty.');
  assert.equal(zwspOk.res.saved, true);
  assert.equal(zwspOk.res.published, false);
  assert.equal(zwspOk.pasteEvents, 1, 'CodeMirror 5 textarea must receive a paste event.');
  assert.equal(zwspOk.res.draftLabel, '保存成功', 'Header banner 自动保存 must not satisfy saved confirmation.');

  // Fallback to preview text still protects real existing drafts even when .CodeMirror-code is only U+200B.
  const zwspWithPreview = await runCodeMirrorCase({
    initialCmCode: '\u200b',
    initialPreviewText: '已有草稿正文',
  });
  assert.equal(zwspWithPreview.res.ok, false);
  assert.equal(zwspWithPreview.res.code, 'editor_not_empty');

  const bad = await runCodeMirrorCase({ tamperPreview: true });
  assert.equal(bad.res.ok, false);
  assert.equal(bad.res.code, 'content_mismatch');
});
