import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { webcrypto } from 'node:crypto';

const read = file => fs.readFileSync(new URL('../../' + file, import.meta.url), 'utf8');

test('public-url-rules accepts verified public article URLs, strips tracking params, and rejects editors/credentials', () => {
  const ctx = vm.createContext({ URL, Set, encodeURIComponent });
  vm.runInContext(read('browser-extension/src/public-url-rules.js'), ctx);
  const { classifyPublicUrl } = ctx.YANJI_PUBLIC_URL_RULES;

  for (const [platform, raw, expected] of [
    ['toutiao', 'https://www.toutiao.com/article/7412345678901234567/?utm_source=x', 'https://www.toutiao.com/article/7412345678901234567/'],
    ['baijiahao', 'https://baijiahao.baidu.com/s?id=1801234567890123456&wfr=spider', 'https://baijiahao.baidu.com/s?id=1801234567890123456'],
    ['sohu', 'https://www.sohu.com/a/812345678_121123456?scm=1', 'https://www.sohu.com/a/812345678_121123456'],
    ['netease', 'https://www.163.com/dy/article/JABCDEF00512B07B.html?f=post', 'https://www.163.com/dy/article/JABCDEF00512B07B.html'],
    ['csdn', 'https://blog.csdn.net/example_user/article/details/141234567?spm=1001', 'https://blog.csdn.net/example_user/article/details/141234567'],
    ['juejin', 'https://juejin.cn/post/7412345678901234567?utm_medium=test', 'https://juejin.cn/post/7412345678901234567'],
    ['tencent_cloud', 'https://cloud.tencent.com/developer/article/2412345?from=1', 'https://cloud.tencent.com/developer/article/2412345'],
    ['zhihu', 'https://zhuanlan.zhihu.com/p/123456789?utm_source=wechat', 'https://zhuanlan.zhihu.com/p/123456789'],
    ['zhihu', 'https://www.zhihu.com/question/123/answer/456?utm_id=0', 'https://www.zhihu.com/question/123/answer/456'],
    ['wechat', 'https://mp.weixin.qq.com/s/AbCdEf_12345?chksm=1', 'https://mp.weixin.qq.com/s/AbCdEf_12345'],
    ['xiaohongshu', 'https://www.xiaohongshu.com/explore/66abc12345?xsec_source=pc', 'https://www.xiaohongshu.com/explore/66abc12345'],
    ['weibo', 'https://weibo.com/ttarticle/p/show?id=2309405000000001&extra=1', 'https://weibo.com/ttarticle/p/show?id=2309405000000001'],
  ]) {
    const res = classifyPublicUrl(raw, platform);
    assert.equal(res.ok, true, `${platform}: ${raw}`);
    assert.equal(res.url, expected, platform);
  }

  for (const rejected of [
    'https://mp.toutiao.com/profile_v4/graphic/publish',
    'https://baijiahao.baidu.com/builder/rc/edit?type=news',
    'https://mp.sohu.com/mpfe/v4/contentManagement/news/addarticle',
    'https://mp.163.com/#/article-publish',
    'https://editor.csdn.net/md/',
    'https://juejin.cn/editor/drafts/7412345678901234567',
    'https://cloud.tencent.com/developer/article/write',
    'https://zhuanlan.zhihu.com/p/123456789/edit',
    'https://mp.weixin.qq.com/cgi-bin/appmsg?action=edit&token=secret',
    'https://mp.weixin.qq.com/s/AbCdEf?pass_ticket=secret',
    'https://www.toutiao.com/article/7412345678901234567/?token=secret',
    'https://creator.xiaohongshu.com/publish/publish',
  ]) {
    assert.equal(classifyPublicUrl(rejected).ok, false, `Must reject ${rejected}`);
  }
});

test('public-url-worker tracks announced public pages, pings live tabs, and rejects foreign sources', async () => {
  const origin = 'http://localhost:8000';
  const stored = new Map();
  let onMsg;
  let onRemoved;
  let tabAlive = true;

  const chrome = {
    storage: {
      session: {
        async get(key) { return key == null ? Object.fromEntries(stored) : { [key]: stored.get(key) }; },
        async set(items) { Object.entries(items).forEach(([k, v]) => stored.set(k, structuredClone(v))); },
        async remove(keys) { for (const k of Array.isArray(keys) ? keys : [keys]) stored.delete(k); },
      },
    },
    tabs: {
      async sendMessage(tabId, msg) {
        if (msg.type === 'YANJI_PUBLIC_PAGE_PING') {
          if (!tabAlive) throw new Error('Tab closed');
          return { ok: true, candidate: { platform: 'juejin', url: 'https://juejin.cn/post/7412345678901234567', title: '掘金公开文章' } };
        }
        return null;
      },
      onRemoved: { addListener(cb) { onRemoved = cb; } },
    },
    runtime: {
      getManifest: () => ({ version: '0.7.0' }),
      onMessage: { addListener(cb) { onMsg = cb; } },
    },
  };

  const ctx = vm.createContext({
    chrome, URL, Set, Date, Object, encodeURIComponent,
    YANJI_INSTANCE: { origin, id: 'inst-1', version: '0.7.0' },
  });
  vm.runInContext(read('browser-extension/src/instance-runtime.js'), ctx);
  vm.runInContext(read('browser-extension/src/public-url-rules.js'), ctx);
  vm.runInContext(read('browser-extension/src/public-url-worker.js'), ctx);

  const send = (msg, sender) => new Promise(resolve => onMsg(msg, sender, resolve));

  // Announce valid public page
  const ann = await send(
    { type: 'YANJI_PUBLIC_PAGE_ANNOUNCE', candidate: { platform: 'juejin', url: 'https://juejin.cn/post/7412345678901234567', title: '掘金公开文章' } },
    { tab: { id: 91 }, url: 'https://juejin.cn/post/7412345678901234567' },
  );
  assert.equal(ann.ok, true);

  // Reject foreign source scanning
  const foreign = await send(
    { type: 'YANJI_SCAN_PUBLIC_URLS', platform: 'juejin' },
    { tab: { id: 5 }, documentId: 'd1', url: 'https://evil.example.com/manual-publish' },
  );
  assert.equal(foreign.ok, false);
  assert.equal(foreign.code, 'wrong_source');

  // Valid source gets live candidate for juejin, empty for toutiao
  const okScan = await send(
    { type: 'YANJI_SCAN_PUBLIC_URLS', platform: 'juejin' },
    { tab: { id: 5 }, documentId: 'd1', url: origin + '/manual-publish' },
  );
  assert.equal(okScan.ok, true);
  assert.equal(okScan.candidates.length, 1);
  assert.equal(okScan.candidates[0].url, 'https://juejin.cn/post/7412345678901234567');

  const otherPlatform = await send(
    { type: 'YANJI_SCAN_PUBLIC_URLS', platform: 'toutiao' },
    { tab: { id: 5 }, documentId: 'd1', url: origin + '/manual-publish' },
  );
  assert.equal(otherPlatform.candidates.length, 0);

  // Closed tab removed
  onRemoved(91);
  await new Promise(setImmediate);
  assert.equal(stored.size, 0);
});

test('geo-public-url-backfill UI requires explicit user confirmation before posting backfill-public-url', async () => {
  class Element {
    constructor(tag) {
      this.tagName = tag; this.children = []; this.textContent = ''; this.className = '';
      this.value = ''; this.checked = false; this.disabled = false; this.hidden = false;
      this.isConnected = true; this.events = {};
    }
    append(...c) { this.children.push(...c); }
    appendChild(c) { this.children.push(c); if (!this.value && c.value) this.value = c.value; return c; }
    setAttribute() {}
    addEventListener(t, cb) { (this.events[t] ||= []).push(cb); }
  }
  const walk = n => [n, ...n.children.flatMap(walk)];
  const host = new Element('div');
  const completeUrlInput = new Element('input');
  const listeners = new Set();
  const requests = [];
  let completedCalls = 0;

  const win = {
    addEventListener(t, cb) { if (t === 'message') listeners.add(cb); },
    removeEventListener(t, cb) { if (t === 'message') listeners.delete(cb); },
    postMessage(msg) {
      if (msg.type === 'PROBE') {
        queueMicrotask(() => listeners.forEach(cb => cb({
          source: win, origin: 'http://localhost:8000',
          data: { channel: 'yanji-public-url-backfill', type: 'PROBE_RESULT', requestId: msg.requestId, version: '0.7.0', instanceOrigin: 'http://localhost:8000' },
        })));
      }
      if (msg.type === 'SCAN_PUBLIC_URLS') {
        queueMicrotask(() => listeners.forEach(cb => cb({
          source: win, origin: 'http://localhost:8000',
          data: {
            channel: 'yanji-public-url-backfill', type: 'SCAN_RESULT', requestId: msg.requestId, ok: true,
            candidates: [{ platform: 'juejin', url: 'https://juejin.cn/post/7412345678901234567', title: '掘金文章' }],
          },
        })));
      }
    },
  };

  const ctx = vm.createContext({
    window: win,
    document: { createElement: tag => new Element(tag) },
    crypto: webcrypto,
    location: { origin: 'http://localhost:8000' },
    setTimeout, clearTimeout, Object, Array,
  });
  vm.runInContext(read('public/geo-public-url-backfill.js'), ctx);

  ctx.window.GEO_PUBLIC_URL_BACKFILL.mount({
    host,
    publication: { id: 88, revision: 4, platform: 'juejin', status: 'in_progress' },
    canComplete: true,
    completeUrlInput,
    async apiPost(path, data) {
      requests.push({ path, data });
      return { message: '已回填真实公开链接并完成发布单，已纳入 GEO-08 漂移复核与 GEO-08B 回链漏斗。' };
    },
    onCompleted() { completedCalls++; },
  });

  const buttons = walk(host).filter(n => n.tagName === 'button');
  const scanBtn = buttons.find(b => b.textContent.includes('从浏览器读取'));
  const confirmBtn = buttons.find(b => b.textContent.includes('确认回填'));
  const checkbox = walk(host).find(n => n.tagName === 'input' && n.type === 'checkbox');
  const status = walk(host).find(n => n.className.startsWith('form-msg'));

  await scanBtn.events.click[0]();
  assert.equal(completeUrlInput.value, 'https://juejin.cn/post/7412345678901234567');

  // Without checking confirmation checkbox, nothing is posted!
  await confirmBtn.events.click[0]();
  assert.equal(requests.length, 0);
  assert.match(status.textContent, /勾选确认/);

  // After explicit confirmation, posts to /backfill-public-url
  checkbox.checked = true;
  await confirmBtn.events.click[0]();
  assert.equal(requests.length, 1);
  assert.equal(requests[0].path, '/api/v1/manual-publications/88/backfill-public-url');
  assert.equal(requests[0].data.user_confirmed, true);
  assert.equal(requests[0].data.public_url, 'https://juejin.cn/post/7412345678901234567');
  assert.equal(completedCalls, 1);

  // Blade script loading order
  const blade = read('resources/views/manual-publish.blade.php');
  assert.ok(blade.indexOf('/geo-public-url-backfill.js?v=') > 0);
  assert.ok(blade.indexOf('/geo-public-url-backfill.js?v=') < blade.indexOf('/geo-manual-publish.js?v='));
});

test('geo-public-url-backfill guides users away from post-publish redirect pages when no public page is detected', async () => {
  class Element {
    constructor(tag) {
      this.tagName = tag; this.children = []; this.textContent = ''; this.className = '';
      this.value = ''; this.checked = false; this.disabled = false; this.hidden = false;
      this.isConnected = true; this.events = {};
    }
    append(...c) { this.children.push(...c); }
    appendChild(c) { this.children.push(c); return c; }
    setAttribute() {}
    addEventListener(t, cb) { (this.events[t] ||= []).push(cb); }
  }
  const walk = n => [n, ...n.children.flatMap(walk)];
  const host = new Element('div');
  const listeners = new Set();

  const win = {
    addEventListener(t, cb) { if (t === 'message') listeners.add(cb); },
    removeEventListener(t, cb) { if (t === 'message') listeners.delete(cb); },
    postMessage(msg) {
      if (msg.type === 'PROBE') {
        queueMicrotask(() => listeners.forEach(cb => cb({
          source: win, origin: 'http://localhost:8000',
          data: { channel: 'yanji-public-url-backfill', type: 'PROBE_RESULT', requestId: msg.requestId, version: '0.7.0', instanceOrigin: 'http://localhost:8000' },
        })));
      }
      if (msg.type === 'SCAN_PUBLIC_URLS') {
        queueMicrotask(() => listeners.forEach(cb => cb({
          source: win, origin: 'http://localhost:8000',
          data: { channel: 'yanji-public-url-backfill', type: 'SCAN_RESULT', requestId: msg.requestId, ok: true, candidates: [] },
        })));
      }
    },
  };

  const ctx = vm.createContext({
    window: win,
    document: { createElement: tag => new Element(tag) },
    crypto: webcrypto,
    location: { origin: 'http://localhost:8000' },
    setTimeout, clearTimeout, Object, Array,
  });
  vm.runInContext(read('public/geo-public-url-backfill.js'), ctx);

  ctx.window.GEO_PUBLIC_URL_BACKFILL.mount({
    host,
    publication: { id: 89, revision: 1, platform: 'juejin', status: 'in_progress' },
    canComplete: true,
    apiPost: async () => ({}),
  });

  const scanBtn = walk(host).find(n => n.tagName === 'button' && n.textContent.includes('从浏览器读取'));
  const status = walk(host).find(n => n.className.startsWith('form-msg'));
  await scanBtn.events.click[0]();

  assert.match(status.textContent, /发布成功.*中转页/);
  assert.match(status.textContent, /点击文章标题打开正式文章详情页/);
});
