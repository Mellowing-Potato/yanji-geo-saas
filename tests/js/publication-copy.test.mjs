import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/geo-publication-copy.js', import.meta.url), 'utf8');
const manualPublishJs = readFileSync(new URL('../../public/geo-manual-publish.js', import.meta.url), 'utf8');
const blade = readFileSync(new URL('../../resources/views/manual-publish.blade.php', import.meta.url), 'utf8');

class Element {
  constructor(tag) {
    this.tagName = tag;
    this.textContent = '';
    this.className = '';
    this.value = '';
    this.hidden = false;
    this.isConnected = true;
    this.events = {};
  }
  addEventListener(type, cb) { (this.events[type] ||= []).push(cb); }
  click() { return Promise.all((this.events.click || []).map(cb => cb())); }
}

const settle = async () => {
  await new Promise(setImmediate);
  await new Promise(setImmediate);
  await new Promise(setImmediate);
};

function harness({
  platform = 'toutiao',
  type = 'post',
  clipboardMode = 'full', // full | text_only | empty_obj | missing | deny_write | deny_write_text
  hasClipboardItem = true,
  payloadOverride = {},
  apiError = null,
} = {}) {
  const copied = [];
  const requests = [];
  let clipboardStarts = 0;
  let pendingRelease = null;
  let pendingPromise = null;

  const titleButton = new Element('button');
  const bodyButton = new Element('button');
  const messageEl = new Element('span');
  const manualBox = new Element('label');
  manualBox.hidden = true;
  const manualLabel = new Element('span');
  const manualTextarea = new Element('textarea');

  const publication = {
    id: 88,
    revision: 4,
    platform,
    type,
    status: 'in_progress',
    risk_status: 'clean',
  };

  let clipboard;
  if (clipboardMode === 'missing') {
    clipboard = undefined;
  } else if (clipboardMode === 'empty_obj') {
    clipboard = {};
  } else {
    clipboard = {};
    if (clipboardMode !== 'text_only') {
      clipboard.write = async (items) => {
        clipboardStarts++;
        if (clipboardMode === 'deny_write') throw new Error('NotAllowedError');
        const out = {};
        for (const [mime, value] of Object.entries(items[0].data)) {
          out[mime] = await (await value).text();
        }
        copied.push(out);
      };
    }
    clipboard.writeText = async (text) => {
      if (clipboardMode === 'deny_write_text') throw new Error('NotAllowedError');
      copied.push({ 'text/plain': text });
    };
  }

  const context = vm.createContext({
    window: {},
    navigator: { clipboard },
    Blob,
    Promise,
    encodeURIComponent,
    ClipboardItem: hasClipboardItem ? class { constructor(data) { this.data = data; } } : undefined,
  });
  vm.runInContext(source, context);

  const meta = context.window.GEO_PUBLICATION_COPY.formatMeta(platform, type);
  const defaultPayload = {
    publication_id: 88,
    revision: 4,
    platform,
    format: meta.format,
    format_label: meta.label,
    copy_button_label: meta.buttonLabel,
    title: '测试文章标题',
    html: meta.rich
      ? (platform === 'wechat'
        ? '<section data-geo-export="wechat-article" style="font-size:16px;"><p><strong>加粗</strong></p></section>'
        : '<article><h2>小节</h2><p><strong>加粗</strong></p></article>')
      : null,
    markdown: meta.format === 'markdown' ? '## 小节\n\n**加粗**' : null,
    plain_text: meta.format === 'markdown' ? '## 小节\n\n**加粗**' : '小节\n加粗',
    automatic_remote_save: false,
    ...payloadOverride,
  };

  const mounted = context.window.GEO_PUBLICATION_COPY.mount({
    publication,
    titleButton,
    bodyButton,
    messageEl,
    manualBox,
    manualLabel,
    manualTextarea,
    projectQuery: 'project_id=12',
    async apiGet(url) {
      requests.push(url);
      if (pendingPromise) await pendingPromise;
      if (apiError) throw new Error(apiError);
      return { data: defaultPayload };
    },
  });

  return {
    context,
    mounted,
    titleButton,
    bodyButton,
    messageEl,
    manualBox,
    manualLabel,
    manualTextarea,
    copied,
    requests,
    payload: defaultPayload,
    get clipboardStarts() { return clipboardStarts; },
    pause() {
      pendingPromise = new Promise(resolve => { pendingRelease = resolve; });
      return () => { pendingPromise = null; pendingRelease(); };
    },
  };
}

test('头条/百家号/搜狐号/网易号按通用富文本写入 text/html + text/plain 并保持点击手势', async () => {
  for (const platform of ['toutiao', 'baijiahao', 'sohu', 'netease']) {
    const h = harness({ platform });
    const release = h.pause();
    const pending = h.mounted.copy('body');
    assert.equal(h.clipboardStarts, 1, `${platform}: ClipboardItem starts synchronously in click gesture`);
    release();
    const res = await pending;
    assert.equal(res.ok, true, platform);
    assert.equal(h.requests[0], '/api/v1/manual-publications/88/copy-payload?revision=4&project_id=12');
    assert.equal(h.copied[0]['text/html'], h.payload.html);
    assert.equal(h.copied[0]['text/plain'], h.payload.plain_text);
    assert.match(h.messageEl.textContent, /已复制通用富文本正文/);
    assert.equal(h.messageEl.className, 'form-msg ok');
    assert.equal(h.manualBox.hidden, true);
  }
});

test('CSDN/稀土掘金/腾讯云开发者社区按原生 Markdown 写入纯文本剪贴板，不触发富文本 ClipboardItem', async () => {
  for (const platform of ['csdn', 'juejin', 'tencent_cloud']) {
    const h = harness({ platform, hasClipboardItem: false });
    const res = await h.mounted.copy('body');
    assert.equal(res.ok, true, platform);
    assert.equal(h.clipboardStarts, 0);
    assert.equal(h.copied[0]['text/plain'], '## 小节\n\n**加粗**');
    assert.equal(h.copied[0]['text/html'], undefined);
    assert.match(h.messageEl.textContent, /已复制原生 Markdown正文/);
    assert.equal(h.manualBox.hidden, true);
  }
});

test('公众号格式通过富文本剪贴板写入内联样式 HTML', async () => {
  const h = harness({ platform: 'wechat' });
  const res = await h.mounted.copy('body');
  assert.equal(res.ok, true);
  assert.match(h.copied[0]['text/html'], /data-geo-export="wechat-article"/);
  assert.match(h.messageEl.textContent, /已复制公众号内联样式 HTML正文/);
});

test('剪贴板接口缺失或方法不完整时不误报成功，展开手动复制框并提示手动复制', async () => {
  for (const [platform, clipboardMode, hasClipboardItem] of [
    ['csdn', 'missing', false],
    ['csdn', 'empty_obj', false],
    ['toutiao', 'missing', true],
    ['toutiao', 'text_only', true],
    ['toutiao', 'full', false],
  ]) {
    const h = harness({ platform, clipboardMode, hasClipboardItem });
    const res = await h.mounted.copy('body');
    assert.equal(res.ok, false, `${platform}/${clipboardMode}`);
    assert.equal(h.copied.length, 0);
    assert.doesNotMatch(h.messageEl.textContent, /已复制/);
    assert.match(h.messageEl.textContent, /手动复制/);
    assert.equal(h.messageEl.className, 'form-msg err');
    assert.equal(h.manualBox.hidden, false);
    assert.ok(h.manualTextarea.value.length > 0);
  }
});

test('剪贴板写入被拒绝时不误报成功，展开手动复制框并保留已准备内容', async () => {
  const md = harness({ platform: 'juejin', clipboardMode: 'deny_write_text' });
  const mdRes = await md.mounted.copy('body');
  assert.equal(mdRes.ok, false);
  assert.equal(mdRes.code, 'clipboard_denied');
  assert.doesNotMatch(md.messageEl.textContent, /已复制/);
  assert.match(md.messageEl.textContent, /手动复制/);
  assert.equal(md.manualBox.hidden, false);
  assert.equal(md.manualTextarea.value, '## 小节\n\n**加粗**');

  const rich = harness({ platform: 'baijiahao', clipboardMode: 'deny_write' });
  const richRes = await rich.mounted.copy('body');
  assert.equal(richRes.ok, false);
  assert.equal(richRes.code, 'clipboard_denied');
  assert.doesNotMatch(rich.messageEl.textContent, /已复制/);
  assert.match(rich.messageEl.textContent, /手动复制/);
  assert.equal(rich.manualBox.hidden, false);
  assert.equal(rich.manualTextarea.value, '小节\n加粗');
});

test('页面切换或被新点击取代后的迟到响应不会写入剪贴板或覆盖提示', async () => {
  const h = harness({ platform: 'csdn' });
  const release = h.pause();
  const pending = h.mounted.copy('body');
  h.bodyButton.isConnected = false;
  release();
  const res = await pending;
  await settle();
  assert.equal(res.ok, false);
  assert.equal(res.code, 'stale');
  assert.equal(h.copied.length, 0);
});

test('模板按顺序加载 geo-publication-copy.js，且 geo-manual-publish.js 接入统一复制模块', () => {
  const copyIdx = blade.indexOf('/geo-publication-copy.js?v=');
  const mainIdx = blade.indexOf('/geo-manual-publish.js?v=');
  assert.ok(copyIdx > 0 && mainIdx > copyIdx, 'geo-publication-copy.js must load before geo-manual-publish.js');
  assert.match(manualPublishJs, /GEO_PUBLICATION_COPY\.formatMeta/);
  assert.match(manualPublishJs, /GEO_PUBLICATION_COPY\.mount/);
  assert.doesNotMatch(manualPublishJs, /navigator\.clipboard\.writeText/);
});
