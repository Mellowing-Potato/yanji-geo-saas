import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const welcomeBlade = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const materialsBlade = readFileSync(new URL('../../resources/views/workbench/panels/materials.blade.php', import.meta.url), 'utf8');
const script = readFileSync(new URL('../../public/geo-image-generate.js', import.meta.url), 'utf8');

class FakeEl {
  constructor(tag = 'div', id = '') {
    this.tagName = tag.toUpperCase();
    this.id = id;
    this.hidden = false;
    this.disabled = false;
    this.value = '';
    this.textContent = '';
    this.className = '';
    this.src = '';
    this.href = '';
    this.download = '';
    this.alt = '';
    this.dataset = {};
    this.children = [];
    this.attrs = {};
    this.listeners = new Map();
  }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  getAttribute(k) { return this.attrs[k] ?? (k === 'src' ? this.src : k === 'href' ? this.href : undefined); }
  addEventListener(type, fn) {
    if (!this.listeners.has(type)) this.listeners.set(type, []);
    this.listeners.get(type).push(fn);
  }
  emit(type, event = {}) {
    for (const fn of this.listeners.get(type) || []) fn(event);
  }
  appendChild(child) { this.children.push(child); return child; }
  replaceChildren(...nodes) { this.children = [...nodes]; }
  querySelectorAll() { return []; }
}

function createHarness() {
  const panel = new FakeEl('div', 'matImageGeneratePanel');
  panel.hidden = true;
  const openBtn = new FakeEl('button', 'matImageGenerateButton');
  openBtn.hidden = true;
  const emptyOpenBtn = new FakeEl('button', 'matEmptyImageGenerateButton');
  emptyOpenBtn.hidden = true;
  const cancelBtn = new FakeEl('button', 'matCancelImageGenerateButton');
  const submitBtn = new FakeEl('button', 'matImageGenerateSubmit');
  const statusEl = new FakeEl('p', 'matImageGenerateStatus');
  const previewEl = new FakeEl('div', 'matImageGeneratePreview');
  previewEl.hidden = true;
  const configLinkBtn = new FakeEl('button', 'matImageConfigLink');
  configLinkBtn.hidden = true;
  const matRows = new FakeEl('tbody', 'matRows');
  const thumbImgs = [];
  matRows.querySelectorAll = (sel) => (sel === 'img.mat-thumb' ? thumbImgs : []);
  const form = new FakeEl('form', 'matImageGenerateForm');
  form.elements = {
    prompt: new FakeEl('textarea', 'matImagePrompt'),
    size: Object.assign(new FakeEl('select', 'matImageSize'), { value: '1024x1024' }),
    title: new FakeEl('input', 'matImageTitle'),
  };

  const nodes = {
    matImageGeneratePanel: panel,
    matImageGenerateButton: openBtn,
    matEmptyImageGenerateButton: emptyOpenBtn,
    matCancelImageGenerateButton: cancelBtn,
    matImageGenerateForm: form,
    matImageGenerateSubmit: submitBtn,
    matImageGenerateStatus: statusEl,
    matImageGeneratePreview: previewEl,
    matImageConfigLink: configLinkBtn,
    matRows,
  };

  const calls = [];
  const fetchCalls = [];
  const pending = [];
  let blobSeq = 0;
  let loadMaterialsCalls = 0;
  let openedView = null;

  const state = {
    session: { tenant: { id: 1 }, user: { id: 10 } },
    materialsType: 'image',
    selectedProject: { id: 42 },
  };
  const GEO = {
    state,
    authHeaders(extra = {}) {
      return { Authorization: 'Bearer test-token', 'X-Tenant': 'ws-1', ...extra };
    },
    api(path, options) {
      calls.push({ path, method: options?.method || 'GET', body: options?.body ? JSON.parse(options.body) : null });
      return new Promise((resolve, reject) => pending.push({ resolve, reject }));
    },
    setMessage(el, text) { if (el) el.textContent = text; },
    validationMessage(err) { return err?.message || '请求失败'; },
    async loadMaterials() { loadMaterialsCalls++; },
    openWorkspaceView(view) { openedView = view; },
  };

  const document = {
    getElementById: (id) => nodes[id] || null,
    querySelectorAll: () => [],
    createElement: (tag) => new FakeEl(tag),
  };

  const fakeFetch = async (url, opts) => {
    fetchCalls.push({ url, opts });
    return { ok: true, blob: async () => ({ size: 128, type: 'image/png' }) };
  };
  const revoked = [];
  class FakeURL extends URL {
    static createObjectURL() { return `blob:http://127.0.0.1/mock-${++blobSeq}`; }
    static revokeObjectURL(u) { revoked.push(u); }
  }

  vm.runInNewContext(script, {
    window: { GEO, addEventListener() {}, open() {} },
    document,
    fetch: fakeFetch,
    URL: FakeURL,
    Symbol,
    Promise,
  });

  return {
    GEO, state, nodes, form, calls, fetchCalls, pending, thumbImgs, revoked,
    get loadMaterialsCalls() { return loadMaterialsCalls; },
    get openedView() { return openedView; },
  };
}

test('templates wire versioned geo-image-generate.js and materials image panel', () => {
  assert.match(welcomeBlade, /\/geo-image-generate\.js\?v=\{\{\s*\\App\\Support\\PublicAssetVersion::for\('geo-image-generate\.js'\)\s*\}\}/);
  assert.match(materialsBlade, /class="md-btn md-btn--secondary"[^>]*id="matGenerateButton"/);
  assert.match(materialsBlade, /class="md-btn md-btn--secondary"[^>]*id="matImageGenerateButton"/);
  assert.match(materialsBlade, /class="md-btn md-btn--secondary md-btn--sm"[^>]*id="matEmptyImageGenerateButton"/);
  assert.match(materialsBlade, /id="matImageGeneratePanel"/);
  assert.match(materialsBlade, /id="matImageGenerateForm"/);
});

test('empty-state image generate CTA syncs with image tab visibility and opens generator panel', () => {
  const h = createHarness();
  assert.equal(h.nodes.matEmptyImageGenerateButton.hidden, false);
  assert.equal(h.nodes.matImageGeneratePanel.hidden, true);
  h.nodes.matEmptyImageGenerateButton.emit('click');
  assert.equal(h.nodes.matImageGeneratePanel.hidden, false);

  h.state.materialsType = 'title';
  h.GEO.syncImageGenerateAvailability();
  assert.equal(h.nodes.matEmptyImageGenerateButton.hidden, true);
  assert.equal(h.nodes.matImageGeneratePanel.hidden, true);
});

test('double-click mutex prevents duplicate generation calls and renders authenticated blob preview', async () => {
  const h = createHarness();
  assert.equal(h.nodes.matImageGenerateButton.hidden, false, 'Image tab must reveal AI image generation button.');

  const tableImg = new FakeEl('img');
  tableImg.className = 'mat-thumb';
  tableImg.src = '/api/v1/materials/images/9/file';
  h.thumbImgs.push(tableImg);

  h.form.elements.prompt.value = 'Minimalist green diagram';
  h.form.elements.size.value = '1536x1024';
  const p1 = h.GEO.submitImageGeneration({ preventDefault() {} });
  const p2 = h.GEO.submitImageGeneration({ preventDefault() {} });
  assert.equal(h.calls.length, 1, 'Duplicate submit while busy must be blocked.');
  assert.equal(h.nodes.matImageGenerateSubmit.disabled, true);
  assert.deepEqual(h.calls[0].body, { prompt: 'Minimalist green diagram', size: '1536x1024', project_id: 42 });

  h.pending.shift().resolve({
    data: { id: 9, url: '/api/v1/materials/images/9/file', title: '配图', alt: '配图' },
    model: 'qwen-token-plan/qwen-image-3.0-pro',
    message: 'AI 配图已生成并保存到图片库。',
  });
  await Promise.all([p1, p2]);

  assert.equal(h.fetchCalls.length, 1, 'Private generated image must be fetched via authorized fetch, not raw img src.');
  assert.equal(h.fetchCalls[0].opts.headers.Authorization, 'Bearer test-token');
  assert.equal(h.nodes.matImageGeneratePreview.hidden, false);
  assert.match(h.nodes.matImageGeneratePreview.children[0].children[0].src, /^blob:/);
  assert.match(tableImg.src, /^blob:/, 'Table thumbnail must also hydrate to authenticated blob URL.');
  assert.equal(h.loadMaterialsCalls, 1);
  assert.equal(h.form.elements.prompt.value, '');
  assert.equal(h.nodes.matImageGenerateSubmit.disabled, false);
});

test('unconfigured image model reveals shortcut to model settings without fake preview', async () => {
  const h = createHarness();
  h.form.elements.prompt.value = 'Brand visual illustration';
  const req = h.GEO.submitImageGeneration({ preventDefault() {} });
  h.pending.shift().reject({ message: '未配置文生图模型', body: { code: 'image_model_not_configured' } });
  await req;

  assert.equal(h.nodes.matImageConfigLink.hidden, false);
  assert.equal(h.nodes.matImageGeneratePreview.hidden, true);
  h.nodes.matImageConfigLink.emit('click');
  assert.equal(h.openedView, 'aikeys');
});

test('switching workspace discards late image generation response', async () => {
  const h = createHarness();
  h.form.elements.prompt.value = 'Workspace A graphic';
  const req = h.GEO.submitImageGeneration({ preventDefault() {} });
  h.state.session = { tenant: { id: 2 }, user: { id: 20 } };
  h.pending.shift().resolve({
    data: { id: 99, url: '/api/v1/materials/images/99/file', title: 'A', alt: 'A' },
    model: 'qwen-token-plan/qwen-image-3.0-pro',
  });
  await req;

  assert.equal(h.nodes.matImageGeneratePreview.hidden, true, 'Late response from previous workspace must be discarded.');
  assert.equal(h.loadMaterialsCalls, 0);
});

test('article reading drawer hydrates private thumbnails via authorized blob URL and hides placeholder', async () => {
  const h = createHarness();
  const drawerImg = new FakeEl('img');
  drawerImg.className = 'cl2-img-thumb';
  drawerImg.hidden = true;
  drawerImg.dataset = { privateImageUrl: '/api/v1/materials/images/12/file' };
  const placeholder = new FakeEl('div');
  placeholder.className = 'cl2-img-ph';
  placeholder.classList = { contains: (c) => c === 'cl2-img-ph' };
  placeholder.hidden = false;
  drawerImg.nextElementSibling = placeholder;

  const drawerGrid = new FakeEl('div', 'clImgGrid');
  drawerGrid.querySelectorAll = (sel) => (sel === 'img.cl2-img-thumb' ? [drawerImg] : []);

  await h.GEO.hydratePrivateImageElements(drawerGrid, 'img.cl2-img-thumb');

  assert.equal(h.fetchCalls.length, 1);
  assert.equal(h.fetchCalls[0].url, '/api/v1/materials/images/12/file');
  assert.equal(h.fetchCalls[0].opts.headers.Authorization, 'Bearer test-token');
  assert.match(drawerImg.src, /^blob:/, 'Drawer thumbnail must hydrate to authorized blob URL.');
  assert.equal(drawerImg.hidden, false, 'Hydrated drawer thumbnail must be revealed.');
  assert.equal(placeholder.hidden, true, 'Fallback placeholder must be hidden once thumbnail hydrates.');

  // Content library script must wire clRenderDrawerImages to GEO.renderDrawerImageGrid.
  const clScript = readFileSync(new URL('../../public/geo-entry-content-library.js', import.meta.url), 'utf8');
  assert.match(clScript, /GEO\.renderDrawerImageGrid\(grid,\s*images,\s*escapeHtml\)/);
  assert.match(script, /safeDrawerImageUrl/);
  assert.match(script, /class="cl2-img-thumb"/);
});

test('material image row avoids unauthenticated src/href for private images and localizes source labels', async () => {
  const h = createHarness();
  const escapeHtml = (v) => String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  const actions = '<td><button>编辑</button></td>';

  const privateRow = h.GEO.renderMaterialImageRow(
    { id: 1, url: '/api/v1/materials/images/1/file', title: '封面图', alt: '封面', source: 'ai_generated' },
    actions,
    escapeHtml,
  );
  assert.doesNotMatch(privateRow, /src="\/api\/v1\/materials\/images\//, 'Private image row must not emit raw img src that triggers 401.');
  assert.doesNotMatch(privateRow, /href="\/api\/v1\/materials\/images\//, 'Private image row must not emit raw anchor href that triggers 401.');
  assert.match(privateRow, /data-private-image-url="\/api\/v1\/materials\/images\/1\/file"/);
  assert.match(privateRow, /data-private-image-open="\/api\/v1\/materials\/images\/1\/file"/);
  assert.match(privateRow, /AI 生成/);
  assert.doesNotMatch(privateRow, /ai_generated/);

  const externalRow = h.GEO.renderMaterialImageRow(
    { id: 2, url: 'https://cdn.example.com/photo.jpg', title: '外链图', alt: '外链', source: 'manual' },
    actions,
    escapeHtml,
  );
  assert.match(externalRow, /src="https:\/\/cdn\.example\.com\/photo\.jpg"/);
  assert.match(externalRow, /href="https:\/\/cdn\.example\.com\/photo\.jpg"/);
  assert.match(externalRow, /手动录入/);

  const unsafeRow = h.GEO.renderMaterialImageRow(
    { id: 3, url: 'javascript:alert(1)', title: '恶意', source: 'upload' },
    actions,
    escapeHtml,
  );
  assert.doesNotMatch(unsafeRow, /href="javascript:/);
  assert.doesNotMatch(unsafeRow, /src="javascript:/);
  assert.match(unsafeRow, /本地上传/);

  const clScript = readFileSync(new URL('../../public/geo-entry-content-library.js', import.meta.url), 'utf8');
  assert.match(clScript, /globalThis\.GEO\.renderMaterialImageRow\(item,\s*actions,\s*esc\)/);
});
