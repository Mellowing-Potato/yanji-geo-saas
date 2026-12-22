import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { webcrypto } from 'node:crypto';

const source = readFileSync(new URL('../../public/geo-browser-drafts.js', import.meta.url), 'utf8');
const blade = readFileSync(new URL('../../resources/views/manual-publish.blade.php', import.meta.url), 'utf8');
const mainJs = readFileSync(new URL('../../public/geo-manual-publish.js', import.meta.url), 'utf8');

class Element {
  constructor(tag) {
    this.tagName = tag;
    this.children = [];
    this.textContent = '';
    this.className = '';
    this.value = '';
    this.disabled = false;
    this.isConnected = true;
    this.events = {};
  }
  append(...children) { this.children.push(...children); }
  setAttribute() {}
  addEventListener(type, cb) { (this.events[type] ||= []).push(cb); }
}

const walk = n => [n, ...n.children.flatMap(walk)];
const settle = async () => { for (let i = 0; i < 6; i++) await new Promise(setImmediate); };

function mountUi({
  platform = 'toutiao',
  status = 'in_progress',
  delivery = null,
  stale = false,
  helper = true,
  helperVersion = '0.6.0',
  helperOrigin = 'http://localhost:8000',
  failStage = false,
  resultOverride = null,
  accountId,
  account,
} = {}) {
  const host = new Element('div');
  const requests = [];
  const posts = [];
  const listeners = new Set();
  const timers = new Map();
  let timerId = 0;
  const channel = `yanji-${platform}-draft`;

  const windowObj = {
    addEventListener(type, cb) { if (type === 'message') listeners.add(cb); },
    removeEventListener(type, cb) { if (type === 'message') listeners.delete(cb); },
    postMessage(msg) {
      posts.push(msg);
      if (msg.type === 'PROBE' && helper) {
        queueMicrotask(() => dispatch({
          type: 'PROBE_RESULT', requestId: msg.requestId, version: helperVersion, instanceOrigin: helperOrigin,
        }));
      }
      if (msg.type === 'START') {
        queueMicrotask(() => dispatch({
          type: 'STAGE', requestId: msg.requestId, stageId: 'stage-1',
          data: { stage: 'filling', delivery_id: 55, token: msg.payload.token },
        }));
      }
      if (msg.type === 'STAGE_ACK') {
        const startReq = posts.find(p => p.type === 'START');
        queueMicrotask(() => dispatch({
          type: 'RESULT',
          requestId: startReq.requestId,
          ...(resultOverride || (msg.ok
            ? { ok: true, saved: true, published: false, code: 'draft_saved' }
            : { ok: false, saved: false, published: false, code: 'receipt_not_confirmed' })),
        }));
      }
    },
  };
  function dispatch(data) {
    for (const cb of [...listeners]) {
      cb({ source: windowObj, origin: 'http://localhost:8000', data: { channel, ...data } });
    }
  }

  const ctx = vm.createContext({
    window: windowObj,
    document: { createElement: tag => new Element(tag) },
    crypto: webcrypto,
    location: { origin: 'http://localhost:8000' },
    URL,
    Date,
    Object,
    setTimeout(cb) { timers.set(++timerId, cb); return timerId; },
    clearTimeout(id) { timers.delete(id); },
  });
  vm.runInContext(source, ctx);

  const publication = {
    id: 42, revision: 3, platform, type: 'post', status, risk_status: 'clean',
    source_snapshot: { title: '测试草稿标题' },
  };
  if (accountId !== undefined) publication.account_id = accountId;
  if (account !== undefined) publication.account = account;

  ctx.window.GEO_BROWSER_DRAFTS.mount({
    host,
    publication,
    canTransition: true,
    async apiGet() { return { data: { delivery, stale } }; },
    async apiPost(path, data) {
      requests.push({ path, data });
      if (path.endsWith('/start')) {
        return {
          data: {
            delivery: { id: 55, status: 'prepared', publication_title: data.publication_title, article_version: 1 },
            request_token: 'tok-55',
            payload: { deliveryId: 55, token: 'tok-55', platform },
          },
        };
      }
      if (failStage) throw new Error('步骤校验失败');
      return { data: { id: 55, status: 'filling', publication_title: '测试草稿标题', article_version: 1 } };
    },
  });

  return {
    host, requests, posts, timers,
    findAll: (pred) => walk(host).filter(pred),
    button: () => walk(host).find(n => n.tagName === 'button'),
    heading: () => walk(host).find(n => n.className === 'k')?.textContent || '',
    message: () => walk(host).find(n => n.className?.startsWith('form-msg'))?.textContent || '',
  };
}

test('五个首批图文平台挂载浏览器草稿助手，微信公众号明确标明与官方接口并存', async () => {
  for (const platform of ['toutiao', 'wechat', 'sohu', 'netease', 'baijiahao']) {
    const h = mountUi({ platform });
    await settle();
    assert.ok(h.button(), platform);
    if (platform === 'wechat') {
      assert.match(h.heading(), /与官方接口并存/);
    }
    await h.button().events.click[0]();
    await settle();
    assert.match(h.message(), /草稿已保存.*尚未公开发布/);
    assert.ok(h.requests.every(r => !r.path.includes('/transition')));
  }
});

test('版本过旧、实例不匹配或缺失助手时在调用服务端前拒绝', async () => {
  for (const opts of [
    { helper: false, pattern: /0\.6\.0/ },
    { helperVersion: '0.5.0', pattern: /更新到 0\.6\.0/ },
    { helperOrigin: 'http://other.localhost:9999', pattern: /实例地址与当前页面不一致/ },
  ]) {
    const h = mountUi(opts);
    await settle();
    const pending = h.button().events.click[0]();
    await settle();
    if (!opts.helper) for (const fn of [...h.timers.values()]) fn();
    await pending;
    assert.equal(h.requests.length, 0);
    assert.match(h.message(), opts.pattern);
  }
});

test('未知结果或已保存状态锁定发送按钮，服务端拒收步骤时 NACK 且不误报成功', async () => {
  const unknown = mountUi({ delivery: { status: 'unknown', publication_title: '标题', article_version: 1 } });
  await settle();
  assert.equal(unknown.button().disabled, true);

  const failed = mountUi({ failStage: true });
  await settle();
  await failed.button().events.click[0]();
  await settle();
  assert.equal(failed.posts.find(p => p.type === 'STAGE_ACK').ok, false);
  assert.doesNotMatch(failed.message(), /草稿已保存/);
});

test('模板按顺序加载 geo-browser-drafts.js 且手动发布面板已挂载', () => {
  const idx = blade.indexOf('/geo-browser-drafts.js?v=');
  const mainIdx = blade.indexOf('/geo-manual-publish.js?v=');
  assert.ok(idx > 0 && mainIdx > idx);
  assert.match(mainJs, /GEO_BROWSER_DRAFTS\.mount/);
});

test('已保存或待核对草稿渲染「打开草稿编辑页」与「草稿箱」入口，草稿态提示先推进到进行中', async () => {
  const savedUi = mountUi({
    platform: 'juejin',
    delivery: {
      status: 'saved',
      publication_title: '掘金标题',
      article_version: 1,
      draft_url: 'https://juejin.cn/editor/drafts/7719096262658965544',
    },
  });
  await settle();
  const anchors = savedUi.findAll(n => n.tagName === 'a');
  assert.ok(anchors.some(a => a.href === 'https://juejin.cn/editor/drafts/7719096262658965544' && /打开草稿编辑页/.test(a.textContent)));
  assert.ok(anchors.some(a => a.href === 'https://juejin.cn/creator/content/drafts' && /草稿箱/.test(a.textContent)));

  const unsafeUi = mountUi({
    platform: 'juejin',
    delivery: {
      status: 'unknown',
      publication_title: '掘金标题',
      article_version: 1,
      draft_url: 'javascript:alert(1)',
    },
  });
  await settle();
  const unsafeAnchors = unsafeUi.findAll(n => n.tagName === 'a');
  assert.ok(!unsafeAnchors.some(a => String(a.href || '').startsWith('javascript:')));

  const draftStatusUi = mountUi({ platform: 'juejin', status: 'draft' });
  await settle();
  assert.equal(draftStatusUi.button().disabled, true);
  assert.ok(draftStatusUi.findAll(n => n.tagName === 'p').some(p => !p.hidden && /推进到「进行中」/.test(p.textContent)));

  const readyStatusUi = mountUi({ platform: 'juejin', status: 'ready' });
  await settle();
  assert.equal(readyStatusUi.button().disabled, true);
  assert.ok(readyStatusUi.findAll(n => n.tagName === 'p').some(p => !p.hidden && /推进到「进行中」/.test(p.textContent)));

  for (const terminalStatus of ['completed', 'cancelled', 'failed', 'skipped']) {
    const terminalUi = mountUi({ platform: 'juejin', status: terminalStatus });
    await settle();
    assert.equal(terminalUi.button().disabled, true);
    assert.equal(
      terminalUi.findAll(n => n.tagName === 'p').some(p => !p.hidden && /推进到「进行中」/.test(p.textContent)),
      false,
      `Terminal status ${terminalStatus} must not instruct user to advance to in_progress`,
    );
  }
});

test('进行中但未绑定有效平台账号时禁用草稿助手按钮并提示补绑账号', async () => {
  const missingUi = mountUi({ platform: 'juejin', status: 'in_progress', accountId: null, account: null });
  await settle();
  assert.equal(missingUi.button().disabled, true);
  assert.ok(missingUi.findAll(n => n.tagName === 'p').some(p => !p.hidden
    && /尚未绑定有效的稀土掘金账号/.test(p.textContent)
    && /人设与账号/.test(p.textContent)
    && /编辑/.test(p.textContent)));

  const inactiveUi = mountUi({ platform: 'juejin', status: 'in_progress', accountId: 9, account: { id: 9, is_active: false } });
  await settle();
  assert.equal(inactiveUi.button().disabled, true);
  assert.ok(inactiveUi.findAll(n => n.tagName === 'p').some(p => !p.hidden && /尚未绑定有效的稀土掘金账号/.test(p.textContent)));

  const validUi = mountUi({ platform: 'juejin', status: 'in_progress', accountId: 9, account: { id: 9, is_active: true } });
  await settle();
  assert.equal(validUi.button().disabled, false);
  assert.equal(validUi.findAll(n => n.tagName === 'p').some(p => !p.hidden && /尚未绑定/.test(p.textContent)), false);

  assert.match(blade, /使用浏览器草稿助手需先绑定对应平台账号/);
  assert.doesNotMatch(blade, /未配置时也可保存草稿/);
});
