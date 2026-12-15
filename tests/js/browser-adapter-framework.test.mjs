import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { webcrypto } from 'node:crypto';

const read = file => fs.readFileSync(new URL('../../' + file, import.meta.url), 'utf8');

function loadImageBoundary() {
  const ctx = vm.createContext({ URL });
  vm.runInContext(read('browser-extension/src/image-boundary.js'), ctx);
  return ctx.YANJI_IMAGE_BOUNDARY;
}

test('adapter framework keeps storage-only permissions, no host_permissions, and exact content script boundaries', () => {
  const manifest = JSON.parse(read('browser-extension/manifest.json'));
  assert.deepEqual(manifest.permissions, ['storage']);
  assert.equal(manifest.host_permissions, undefined);
  assert.equal(manifest.content_scripts.length, 5);
  assert.deepEqual(manifest.content_scripts[1].matches, [
    'https://zhuanlan.zhihu.com/write*',
    'https://zhuanlan.zhihu.com/p/*/edit*',
  ]);
  assert.deepEqual(manifest.content_scripts[2].matches, [
    'https://card.weibo.com/article/v5/editor*',
  ]);
  assert.deepEqual(manifest.content_scripts[3].matches, [
    'https://mp.toutiao.com/profile_v4/graphic/publish*',
    'https://mp.weixin.qq.com/cgi-bin/appmsg*',
    'https://mp.weixin.qq.com/cgi-bin/home*',
    'https://mp.sohu.com/mpfe/v4/contentManagement/news/addarticle*',
    'https://mp.163.com/*',
    'https://baijiahao.baidu.com/builder/rc/edit*',
    'https://editor.csdn.net/md*',
    'https://juejin.cn/editor/drafts/*',
    'https://cloud.tencent.com/developer/article/write*',
    'https://creator.xiaohongshu.com/publish/publish*',
    'https://www.zhihu.com/question/*',
  ]);

  const stored = new Map();
  const chrome = {
    storage: { session: { async get() { return {}; }, async set() {}, async remove() {} } },
    tabs: { async create() { return { id: 1 }; }, async sendMessage() {}, onRemoved: { addListener() {} } },
    runtime: { getManifest: () => ({ version: '0.5.0' }), onMessage: { addListener() {} } },
  };
  const ctx = vm.createContext({
    chrome, URL, Date, Set, Map, Object,
    YANJI_INSTANCE: { origin: 'http://localhost:8000', id: 'inst-1', version: '0.5.0' },
  });
  vm.runInContext(read('browser-extension/src/instance-runtime.js'), ctx);
  vm.runInContext(read('browser-extension/src/adapter-framework.js'), ctx);
  vm.runInContext(read('browser-extension/src/service-worker.js'), ctx);
  vm.runInContext(read('browser-extension/src/weibo-worker.js'), ctx);
  assert.deepEqual([...ctx.YANJI_ADAPTERS.registeredPlatforms()], ['zhihu', 'weibo']);
  assert.equal(stored.size, 0);
});

test('image boundary rejects unsafe protocols, private/local hosts, credentials, octal/int IPs, >20 images and active tags', () => {
  const boundary = loadImageBoundary();

  for (const unsafeUrl of [
    'http://images.example.test/a.png',
    'data:image/png;base64,AAAA',
    'blob:https://example.test/123',
    'file:///etc/passwd',
    'javascript:alert(1)',
    'https://localhost/a.png',
    'https://sub.localhost/a.png',
    'https://printer.local/a.png',
    'https://svc.internal/a.png',
    'https://127.0.0.1/a.png',
    'https://10.0.0.1/a.png',
    'https://172.16.0.1/a.png',
    'https://192.168.1.1/a.png',
    'https://169.254.169.254/a.png',
    'https://100.64.0.1/a.png',
    'https://[::1]/a.png',
    'https://2130706433/a.png',
    'https://0x7f000001/a.png',
    'https://0177.0.0.1/a.png',
    'https://user:pass@example.com/a.png',
  ]) {
    assert.equal(boundary.validateImageUrl(unsafeUrl).ok, false, `Must reject ${unsafeUrl}`);
    const zhihuRes = boundary.preparePlainTextWithImages(`正文\n![图](${unsafeUrl})`);
    assert.equal(zhihuRes.ok, false, `Zhihu boundary must reject ${unsafeUrl}`);
    assert.equal(zhihuRes.code, 'image_not_supported', unsafeUrl);
  }

  const okUrl = boundary.validateImageUrl('https://wx3.sinaimg.cn/large/abc123.jpg', { allowedHostSuffixes: ['sinaimg.cn'] });
  assert.equal(okUrl.ok, true);
  assert.equal(okUrl.alreadyHosted, true);

  const manyImages = Array.from({ length: 21 }, (_, i) => `![图${i}](https://images.example.test/${i}.png)`).join('\n');
  const overLimit = boundary.preparePlainTextWithImages(manyImages);
  assert.equal(overLimit.ok, false);
  assert.equal(overLimit.code, 'too_many_images');

  const activeTag = boundary.preparePlainTextWithImages('正文<script>alert(1)</script>');
  assert.equal(activeTag.ok, false);
  assert.equal(activeTag.code, 'unsupported_content');
});

test('zhihu adapter converts valid HTTPS images to manual placeholders and reports manualImages in draft-only receipt', async () => {
  let handler;
  let now = 0;
  let writes = 0;
  let pastedBody = '';
  let cloudChecked = true;
  let mutationCallback;
  const editor = {
    nodeType: 1, tagName: 'DIV', textContent: '', focus() {},
    get childNodes() { return [{ nodeType: 3, nodeValue: this.textContent }]; },
    dispatchEvent(event) {
      writes++;
      pastedBody = event.clipboardData.getData('text/plain');
      event.preventDefault();
      this.textContent = pastedBody;
      cloudChecked = false;
      mutationCallback?.();
      cloudChecked = true;
      return false;
    },
  };
  class TextArea {
    #v = '';
    get value() { return this.#v; }
    set value(v) { this.#v = v; }
    dispatchEvent() {}
  }
  const title = new TextArea();
  const profileLink = { href: 'https://www.zhihu.com/people/test-author', getClientRects: () => [{}] };
  const document = {
    querySelectorAll: () => [profileLink],
    querySelector(sel) {
      if (sel.startsWith('iframe[')) return null;
      if (sel === 'button.AppHeader-profileEntry') return { click() {}, getAttribute: () => 'true' };
      if (sel.startsWith('textarea[')) return title;
      if (sel.startsWith('.public-DraftEditor-content')) return editor;
      if (sel === '.DraftStatusTip') return { textContent: '刚刚 · 草稿', querySelector: () => (cloudChecked ? {} : null) };
      return null;
    },
    createRange: () => ({ selectNodeContents() {} }),
  };
  const ctx = vm.createContext({
    URL, document, HTMLTextAreaElement: TextArea,
    location: { hostname: 'zhuanlan.zhihu.com', origin: 'https://zhuanlan.zhihu.com', pathname: '/p/888/edit' },
    Node: { TEXT_NODE: 3, ELEMENT_NODE: 1 },
    Event: class {},
    DataTransfer: class {
      m = new Map();
      setData(k, v) { this.m.set(k, v); }
      getData(k) { return this.m.get(k) || ''; }
    },
    ClipboardEvent: class {
      constructor(t, o) { this.type = t; Object.assign(this, o); this.defaultPrevented = false; }
      preventDefault() { this.defaultPrevented = true; }
    },
    MutationObserver: class {
      constructor(cb) { mutationCallback = cb; }
      observe() {}
      disconnect() {}
    },
    Date: { now: () => now },
    setTimeout(cb, ms) { now += ms; cb(); },
    window: { getSelection: () => ({ removeAllRanges() {}, addRange() {} }) },
    chrome: { runtime: { onMessage: { addListener(cb) { handler = cb; } }, sendMessage: () => Promise.resolve() } },
  });
  vm.runInContext(read('browser-extension/src/image-boundary.js'), ctx);
  vm.runInContext(read('browser-extension/src/zhihu-article.js'), ctx);

  // 1) Unsafe image stops before touching the editor.
  const rejected = await new Promise(resolve => handler({
    type: 'YANJI_FILL_DRAFT',
    payload: {
      title: '带坏图', body: '正文\n![内网图](https://127.0.0.1/secret.png)',
      profileUrl: 'https://www.zhihu.com/people/test-author', replaceExisting: false, draftUrl: null,
    },
  }, null, resolve));
  assert.equal(rejected.ok, false);
  assert.equal(rejected.code, 'image_not_supported');
  assert.equal(rejected.published, false);
  assert.equal(writes, 0);
  await new Promise(setImmediate);

  // 2) Valid HTTPS image converts to explicit manual placeholder and reports manualImages = 1.
  const ok = await new Promise(resolve => handler({
    type: 'YANJI_FILL_DRAFT',
    payload: {
      title: '带图草稿', body: '第一段\n![架构图](https://images.example.test/arch.png)\n结尾',
      profileUrl: 'https://www.zhihu.com/people/test-author', replaceExisting: false, draftUrl: null,
    },
  }, null, resolve));
  assert.equal(ok.ok, true);
  assert.equal(ok.saved, true);
  assert.equal(ok.published, false);
  assert.equal(ok.imagePolicy, 'manual_placeholder');
  assert.equal(ok.imageCount, 1);
  assert.equal(ok.manualImages, 1);
  assert.equal(ok.transferredImages, 0);
  assert.equal(pastedBody, '第一段\n【图片：架构图，请在平台补充】\n结尾');
});

test('manual-publish Zhihu sync probes helper version and instance origin before requesting draft payload', async () => {
  const src = read('public/geo-manual-publish.js');
  const start = src.indexOf('  function compareHelperVersion(');
  const end = src.indexOf('  async function syncZhihuDraft(', start);
  assert.ok(start > 0 && end > start);

  async function runProbe(replyPayload) {
    const listeners = new Set();
    const timers = new Map();
    let tid = 0;
    const win = {
      location: { origin: 'http://localhost:8000' },
      crypto: webcrypto,
      addEventListener(type, cb) { if (type === 'message') listeners.add(cb); },
      removeEventListener(type, cb) { if (type === 'message') listeners.delete(cb); },
      setTimeout(cb) { timers.set(++tid, cb); return tid; },
      clearTimeout(id) { timers.delete(id); },
      postMessage(msg) {
        if (replyPayload) {
          queueMicrotask(() => {
            for (const cb of [...listeners]) {
              cb({ source: win, origin: 'http://localhost:8000', data: { channel: msg.channel, type: 'PROBE_RESULT', requestId: msg.requestId, ...replyPayload } });
            }
          });
        }
      },
    };
    const probe = new Function('window', `${src.slice(start, end)}\nreturn probePublishingHelper;`)(win);
    const p = probe('yanji-zhihu-draft', '0.5.0');
    if (!replyPayload) {
      for (const fn of [...timers.values()]) fn();
    }
    return p;
  }

  await assert.rejects(runProbe(null), /0\.5\.0/);
  await assert.rejects(runProbe({ version: '0.4.0', instanceOrigin: 'http://localhost:8000' }), /版本过旧/);
  await assert.rejects(runProbe({ version: '0.5.0', instanceOrigin: 'http://other.localhost:9999' }), /实例地址与当前页面不一致/);
  const passed = await runProbe({ version: '0.5.0', instanceOrigin: 'http://localhost:8000' });
  assert.equal(passed.version, '0.5.0');
});
