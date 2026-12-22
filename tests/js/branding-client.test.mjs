import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const source = readFileSync(new URL('../../public/geo-branding.js', import.meta.url), 'utf8');
const topbarTemplate = readFileSync(new URL('../../resources/views/partials/workspace-topbar.blade.php', import.meta.url), 'utf8');
const internalCodePattern = /settings:update|platform:operations|\/api\/v1\//;

function makeNode(extra = {}) {
  const classes = new Set();
  return {
    value: '',
    textContent: '',
    src: '/brand/yanji/v1/yanji-compact.svg',
    alt: '言及',
    className: '',
    hidden: false,
    disabled: false,
    files: [],
    dataset: {},
    listeners: {},
    scrolled: false,
    focused: false,
    classList: {
      add(name) { classes.add(name); },
      remove(name) { classes.delete(name); },
      has(name) { return classes.has(name); },
    },
    removeAttribute(attr) { delete this[attr]; },
    addEventListener(type, fn) { this.listeners[type] = fn; },
    scrollIntoView() { this.scrolled = true; },
    focus() { this.focused = true; },
    ...extra,
  };
}

class FakeFormData {
  constructor() { this.entries = []; }
  append(key, value) { this.entries.push([key, value]); }
}

function setup({
  brandingHandler,
  fetchHandler,
  urlApi = {
    createObjectURL: (blob) => `blob:fixture/${blob?.name || 'img'}`,
    revokeObjectURL: () => {},
  },
  session = { tenant: { id: 10, name: 'Workspace A' }, user: { id: 1, role: 'platform_admin' } },
} = {}) {
  const calls = [];
  const fetchCalls = [];
  const navigated = [];
  const toasts = [];
  const revoked = [];
  const state = { session };
  let loader = null;

  const topbarLogo = makeNode({
    dataset: { brandLogo: 'true', brandVariant: 'compact', brandDefaultSrc: '/brand/yanji/v1/yanji-compact.svg' },
    width: 128,
    height: 44,
  });
  const brandNameSpan = makeNode({ textContent: '言及' });

  const nodes = {
    workspaceState: makeNode({ dataset: { sessionReady: 'false' } }),
    brandSettingsCard: makeNode(),
    brandSettingsHelp: makeNode(),
    brandEffectiveSource: makeNode(),
    brandPreviewImg: makeNode(),
    brandPreviewTitle: makeNode(),
    brandPreviewCaption: makeNode(),
    brandScopeField: makeNode({ hidden: true }),
    brandScopeSelect: makeNode({ value: 'instance', disabled: true }),
    brandNameInput: makeNode({ disabled: true }),
    brandLogoInput: makeNode({ disabled: true }),
    brandLogoFileHint: makeNode(),
    saveBrandSettings: makeNode({ disabled: true }),
    resetBrandSettings: makeNode({ disabled: true }),
    brandSettingsMessage: makeNode(),
    brandSettingsForm: makeNode(),
  };

  const documentObj = {
    title: '工作台 · 言及',
    documentElement: { dataset: { brandName: '言及' } },
    getElementById: (id) => nodes[id] || null,
    querySelectorAll: (selector) => {
      if (selector === 'img[data-brand-logo="true"]') return [topbarLogo];
      if (selector === '[data-brand-name-text]') return [brandNameSpan];
      return [];
    },
  };

  const GEO = {
    state,
    api: async (path, options = {}) => {
      calls.push({ path, options });
      return brandingHandler(path, options);
    },
    authHeaders: (extra = {}) => ({ Authorization: 'Bearer test-token', ...extra }),
    setMessage(node, message, tone = '') {
      if (node) {
        node.textContent = message;
        node.tone = tone;
      }
    },
    validationMessage(error) { return error?.message || ''; },
    async withBusyButton(_btn, _label, fn) { return fn(); },
    confirmWorkspaceAction: async () => true,
    setActiveWorkspaceView(view, opts) { navigated.push({ view, opts }); },
    toast(msg, tone) { toasts.push({ msg, tone }); },
    registerViewLoader(view, fn) {
      assert.equal(view, 'personal-settings');
      loader = fn;
    },
  };

  const wrappedUrl = urlApi
    ? {
        ...urlApi,
        revokeObjectURL: (u) => {
          revoked.push(u);
          urlApi.revokeObjectURL?.(u);
        },
      }
    : undefined;

  const fakeFetch = fetchHandler
    ? async (url, opts) => {
        fetchCalls.push({ url, opts });
        return fetchHandler(url, opts);
      }
    : async (url, opts) => {
        fetchCalls.push({ url, opts });
        return { ok: true, blob: async () => ({ name: 'workspace-logo.png' }) };
      };

  const win = { GEO, addEventListener() {} };
  vm.runInNewContext(source, {
    window: win,
    document: documentObj,
    FormData: FakeFormData,
    URL: wrappedUrl,
    fetch: fakeFetch,
    console,
  });

  return {
    GEO,
    nodes,
    topbarLogo,
    brandNameSpan,
    documentObj,
    state,
    calls,
    fetchCalls,
    navigated,
    toasts,
    revoked,
    load: () => loader(),
  };
}

function defaultPayload(overrides = {}) {
  return {
    data: {
      workspace: { brand_name: null, has_custom_logo: false, logo_url: null, logo_version: null, logo_mime: null },
      instance: { brand_name: null, has_custom_logo: false, logo_url: null, logo_version: null, logo_mime: null },
      effective: { brand_name: '言及', logo_source: 'default', logo_url: '/brand/yanji/v1/yanji-compact.svg', logo_version: null },
      defaults: { brand_name: '言及', compact_logo_url: '/brand/yanji/v1/yanji-compact.svg' },
      permissions: { can_manage_workspace: true, can_manage_instance: true },
      limits: { max_logo_bytes: 2 * 1024 * 1024, max_brand_name_length: 40, allowed_mimes: ['image/png', 'image/jpeg', 'image/webp'] },
      ...overrides,
    },
  };
}

test('topbar omits standalone change-logo button while settings controls and shortcut stay working', async () => {
  assert.doesNotMatch(topbarTemplate, /topbarBrandEditButton|换 Logo/);

  const adminPage = setup({ brandingHandler: async () => defaultPayload() });
  await adminPage.load();
  assert.equal(adminPage.nodes.brandScopeField.hidden, false);
  assert.equal(adminPage.nodes.brandScopeSelect.value, 'instance');
  assert.equal(adminPage.nodes.brandLogoInput.disabled, false);
  assert.equal(adminPage.nodes.saveBrandSettings.disabled, false);

  adminPage.GEO.openBrandSettingsShortcut();
  assert.equal(adminPage.navigated.length, 1);
  assert.equal(adminPage.navigated[0].view, 'personal-settings');
  assert.equal(adminPage.nodes.brandSettingsCard.scrolled, true);
  assert.equal(adminPage.nodes.brandLogoInput.focused, true);

  const memberPage = setup({
    brandingHandler: async () => defaultPayload({ permissions: { can_manage_workspace: false, can_manage_instance: false } }),
  });
  await memberPage.load();
  assert.equal(memberPage.nodes.saveBrandSettings.disabled, true);
  assert.equal(memberPage.nodes.brandLogoInput.disabled, true);
  assert.doesNotMatch(memberPage.nodes.brandSettingsHelp.textContent, internalCodePattern);
});

test('client rejects SVG files before making any network request', async () => {
  const page = setup({ brandingHandler: async () => defaultPayload() });
  await page.load();
  const initialCalls = page.calls.length;

  page.nodes.brandLogoInput.files = [{ name: 'bad.svg', type: 'image/svg+xml', size: 120 }];
  page.nodes.brandLogoInput.listeners.change({ target: page.nodes.brandLogoInput });

  assert.equal(page.nodes.brandLogoInput.value, '');
  assert.equal(page.nodes.brandSettingsMessage.tone, 'danger');
  assert.match(page.nodes.brandSettingsMessage.textContent, /不支持 SVG/);
  assert.equal(page.calls.length, initialCalls);
});

test('uploading PNG in instance scope posts FormData to /api/v1/platform/branding and updates logo and title', async () => {
  const page = setup({
    brandingHandler: async (path, options) => {
      if (path === '/api/v1/branding') return defaultPayload();
      if (path === '/api/v1/platform/branding' && options.method === 'POST') {
        assert.ok(options.body instanceof FakeFormData);
        return {
          ...defaultPayload({
            instance: { brand_name: '焱森', has_custom_logo: true, logo_url: '/brand/custom/instance-logo?v=abc', logo_version: 'abc', logo_mime: 'image/png' },
            effective: { brand_name: '焱森', logo_source: 'instance', logo_url: '/brand/custom/instance-logo?v=abc', logo_version: 'abc' },
          }),
          message: '实例品牌标识已保存。',
        };
      }
      throw new Error(`Unexpected call: ${path}`);
    },
  });

  await page.load();
  page.nodes.brandNameInput.value = '焱森';
  page.nodes.brandLogoInput.files = [{ name: 'yansen.png', type: 'image/png', size: 2048 }];
  page.nodes.brandLogoInput.listeners.change({ target: page.nodes.brandLogoInput });
  await page.nodes.brandSettingsForm.listeners.submit({ preventDefault() {} });

  const post = page.calls.find((c) => c.options?.method === 'POST');
  assert.equal(post.path, '/api/v1/platform/branding');
  assert.deepEqual(post.options.body.entries.map(([k]) => k), ['brand_name', 'logo']);
  assert.equal(page.topbarLogo.src, '/brand/custom/instance-logo?v=abc');
  assert.equal(page.topbarLogo.alt, '焱森');
  assert.equal(page.documentObj.title, '工作台 · 焱森');
  assert.equal(page.documentObj.documentElement.dataset.brandName, '焱森');
  assert.equal(page.brandNameSpan.textContent, '焱森');
  assert.equal(page.nodes.brandSettingsMessage.tone, 'success');
});

test('workspace custom logo fetches with authHeaders and fails explicitly when URL.createObjectURL is unavailable', async () => {
  const wsPayload = defaultPayload({
    workspace: { brand_name: '甲工作区', has_custom_logo: true, logo_url: '/api/v1/branding/workspace/logo?v=w1', logo_version: 'w1', logo_mime: 'image/webp' },
    effective: { brand_name: '甲工作区', logo_source: 'workspace', logo_url: '/api/v1/branding/workspace/logo?v=w1', logo_version: 'w1' },
  });

  const okPage = setup({ brandingHandler: async () => wsPayload });
  await okPage.load();
  assert.equal(okPage.fetchCalls.length, 1);
  assert.equal(okPage.fetchCalls[0].url, '/api/v1/branding/workspace/logo?v=w1');
  assert.equal(okPage.fetchCalls[0].opts.headers.Authorization, 'Bearer test-token');
  assert.match(okPage.topbarLogo.src, /^blob:fixture\//);

  const missingUrlPage = setup({ brandingHandler: async () => wsPayload, urlApi: null });
  const loaded = await missingUrlPage.load();
  assert.equal(loaded, false);
  assert.equal(missingUrlPage.nodes.brandSettingsMessage.tone, 'danger');
  assert.equal(missingUrlPage.topbarLogo.src, '/brand/yanji/v1/yanji-compact.svg');
});

test('late branding response from previous workspace identity is discarded and cannot overwrite current workspace', async () => {
  let resolveOld;
  let callNum = 0;
  const page = setup({
    brandingHandler: () => {
      callNum++;
      if (callNum === 1) {
        return new Promise((resolve) => { resolveOld = resolve; });
      }
      return Promise.resolve(defaultPayload({
        instance: { brand_name: '新工作区品牌', has_custom_logo: true, logo_url: '/brand/custom/instance-logo?v=new', logo_version: 'new', logo_mime: 'image/png' },
        effective: { brand_name: '新工作区品牌', logo_source: 'instance', logo_url: '/brand/custom/instance-logo?v=new', logo_version: 'new' },
      }));
    },
  });

  const firstLoad = page.load();
  page.state.session = { tenant: { id: 22, name: 'Workspace B' }, user: { id: 2, role: 'platform_admin' } };
  await page.load();

  resolveOld(defaultPayload({
    instance: { brand_name: '旧工作区品牌', has_custom_logo: true, logo_url: '/brand/custom/instance-logo?v=old', logo_version: 'old', logo_mime: 'image/png' },
    effective: { brand_name: '旧工作区品牌', logo_source: 'instance', logo_url: '/brand/custom/instance-logo?v=old', logo_version: 'old' },
  }));
  const staleResult = await firstLoad;

  assert.equal(staleResult, true, 'superseded loadBranding must not return false and trigger a spurious view-load failure banner');
  assert.equal(page.topbarLogo.src, '/brand/custom/instance-logo?v=new');
  assert.equal(page.documentObj.title, '工作台 · 新工作区品牌');
});

test('reset restores default SVG and brand name via DELETE', async () => {
  const custom = defaultPayload({
    instance: { brand_name: '焱森', has_custom_logo: true, logo_url: '/brand/custom/instance-logo?v=v1', logo_version: 'v1', logo_mime: 'image/png' },
    effective: { brand_name: '焱森', logo_source: 'instance', logo_url: '/brand/custom/instance-logo?v=v1', logo_version: 'v1' },
  });
  const page = setup({
    brandingHandler: async (path, options) => {
      if (path === '/api/v1/branding') return custom;
      if (path === '/api/v1/platform/branding' && options.method === 'DELETE') {
        return { ...defaultPayload(), message: '实例品牌标识已恢复默认。' };
      }
      throw new Error(`Unexpected call: ${path}`);
    },
  });

  await page.load();
  assert.equal(page.topbarLogo.src, '/brand/custom/instance-logo?v=v1');
  await page.nodes.resetBrandSettings.listeners.click();
  assert.equal(page.topbarLogo.src, '/brand/yanji/v1/yanji-compact.svg');
  assert.equal(page.documentObj.title, '工作台 · 言及');
  assert.equal(page.nodes.brandSettingsMessage.tone, 'success');
});
