import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

class FakeOption {
  constructor(text, value) {
    this.textContent = text;
    this.value = value;
  }
}

class FakeNode {
  constructor(tag = 'div', attrs = {}) {
    this.tag = tag;
    this.value = '';
    this.checked = false;
    this.hidden = false;
    this.disabled = false;
    this.textContent = '';
    this.dataset = { ...(attrs.dataset || {}) };
    this.children = [];
    this.listeners = new Map();
    this.options = [];
  }

  addEventListener(type, fn) {
    const list = this.listeners.get(type) || [];
    list.push(fn);
    this.listeners.set(type, list);
  }

  dispatchEvent(event) {
    const list = this.listeners.get(event.type) || [];
    for (const fn of list) fn(event);
  }

  emit(type, extra = {}) {
    this.dispatchEvent({ type, target: this, ...extra });
  }

  replaceChildren(...nodes) {
    this.children = nodes;
    this.options = nodes;
  }

  querySelector(selector) {
    return this._selectors?.[selector] || null;
  }

  querySelectorAll(selector) {
    return this._selectorAll?.[selector] || [];
  }
}

function buildHarness({ apiImpl, aiKeys = [], session = { tenant: { id: 1 }, user: { id: 10 } } }) {
  const source = readFileSync(new URL('../../public/geo-entry-direct-model-discovery.js', import.meta.url), 'utf8');

  const providerOptions = [
    new FakeOption('DeepSeek', 'deepseek'),
    new FakeOption('阿里云百炼', 'dashscope'),
    new FakeOption('阿里云百炼（Token Plan）', 'dashscope_token_plan'),
    new FakeOption('OpenAI', 'openai'),
  ];
  const provider = new FakeNode('select');
  provider.options = providerOptions;
  provider.value = 'dashscope';

  const baseUrl = new FakeNode('input');
  baseUrl.value = 'https://dashscope.aliyuncs.com/compatible-mode/v1';

  const model = new FakeNode('input');
  model.value = 'qwen3.7-plus';

  const apiKey = new FakeNode('input');
  const jsonMode = new FakeNode('input');
  jsonMode.checked = true;

  const modelSelect = new FakeNode('select');
  modelSelect.hidden = true;
  const discoverBtn = new FakeNode('button');
  const urlHelp = new FakeNode('span');
  urlHelp.hidden = true;
  const nameHelp = new FakeNode('span');
  const message = new FakeNode('p');
  const customJson = new FakeNode('label');
  customJson.hidden = true;
  const syncWrap = new FakeNode('label');
  syncWrap.hidden = true;
  const syncCheckbox = new FakeNode('input');
  syncCheckbox.checked = true;
  const syncLabel = new FakeNode('span');

  const form = new FakeNode('form', { dataset: { modelSlot: 'text' } });
  form.elements = {
    provider,
    base_url: baseUrl,
    model,
    api_key: apiKey,
    json_mode: jsonMode,
  };
  form._selectors = {
    '[data-direct-model-select]': modelSelect,
    '[data-discover-models]': discoverBtn,
    '[data-model-url-help]': urlHelp,
    '[data-model-name-help]': nameHelp,
    '[data-model-message]': message,
    '[data-custom-json]': customJson,
    '[data-direct-sync-wrap]': syncWrap,
    '[data-direct-sync-checkbox]': syncCheckbox,
    '[data-direct-sync-label]': syncLabel,
  };

  const aikeyList = new FakeNode('div');
  aikeyList._selectorAll = { '[data-model-slot]': [form] };

  const state = {
    aiKeys,
    session,
    aiPresets: {
      deepseek: {
        name: 'DeepSeek',
        base_url: 'https://api.deepseek.com',
        json_mode: true,
        default_models: { text: 'deepseek-chat' },
      },
      dashscope: {
        name: '阿里云百炼',
        base_url: 'https://dashscope.aliyuncs.com/compatible-mode/v1',
        json_mode: true,
        default_models: { text: 'qwen3.7-plus' },
      },
      dashscope_token_plan: {
        name: '阿里云百炼（Token Plan）',
        base_url: 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1',
        json_mode: true,
        key_prefixes: [['sk', 'sp', ''].join('-')],
        default_models: { text: 'qwen3.7-plus', vision: 'qwen3.7-plus', image: 'wan2.7-image-pro' },
      },
    },
  };

  const messages = [];
  let syncCalls = 0;
  const timers = [];
  const fakeWindow = {
    GEO: {
      state,
      elements: { aikeyList },
      api: apiImpl,
      setMessage: (node, text, tone) => {
        if (node) {
          node.textContent = text;
          node.tone = tone;
        }
        messages.push({ text, tone });
      },
      validationMessage: (err) => err?.message || '请求失败',
      syncModelFormActions: () => {
        syncCalls += 1;
      },
      syncProviderModelSuggestion: () => {},
    },
  };

  const fn = new Function('window', 'globalThis', 'Option', 'setTimeout', 'clearTimeout', source);
  fn(
    fakeWindow,
    fakeWindow,
    FakeOption,
    (cb) => {
      const id = timers.length + 1;
      timers.push({ id, cb, cleared: false });
      return id;
    },
    (id) => {
      const entry = timers.find((t) => t.id === id);
      if (entry) entry.cleared = true;
    },
  );

  async function flushTimers() {
    for (const timer of timers.slice()) {
      if (!timer.cleared) {
        timer.cleared = true;
        await timer.cb();
      }
    }
    await Promise.resolve();
    await Promise.resolve();
  }

  return {
    GEO: fakeWindow.GEO,
    state,
    form,
    provider,
    baseUrl,
    model,
    apiKey,
    modelSelect,
    discoverBtn,
    urlHelp,
    nameHelp,
    message,
    syncWrap,
    syncCheckbox,
    syncLabel,
    flushTimers,
    getSyncCalls: () => syncCalls,
  };
}

test('pasting Token Plan key auto-adapts URL, fetches models, selects recommended, and prepares global slot sync', async () => {
  const requests = [];
  const h = buildHarness({
    aiKeys: [{ id: 2, slot: 'vision', provider: 'openai', model: 'gpt-4.1-mini' }],
    apiImpl: async (path, options) => {
      requests.push({ path, body: JSON.parse(options.body) });
      return {
        success: true,
        provider: 'dashscope_token_plan',
        provider_name: '阿里云百炼（Token Plan）',
        base_url: 'https://coding.dashscope.aliyuncs.com/v1',
        auto_adapted: true,
        adapted_reason: '已自动匹配 Coding Plan 官方端点。',
        recommended_model: 'qwen4-max',
        recommended_slots: {
          text: 'qwen4-max',
          vision: 'qwen4-max',
          image: 'wan2.7-image-pro',
        },
        models: [
          { id: 'qwen4-max', display_name: 'qwen4-max', recommended: true, recommendation_tag: '推荐 · 长文与诊断' },
          { id: 'qwen3.7-plus', display_name: 'qwen3.7-plus', recommended: true, recommendation_tag: '推荐 · 长文与诊断' },
        ],
      };
    },
  });

  h.apiKey.value = ['sk', 'sp', 'test', 'token-plan-12345'].join('-');
  h.apiKey.emit('input');

  assert.equal(h.provider.value, 'dashscope_token_plan');
  assert.equal(h.baseUrl.value, 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1');
  assert.equal(h.urlHelp.hidden, true, 'Typing or pasting must not unhide urlHelp above API Key input.');

  await h.flushTimers();

  assert.equal(requests.length, 1);
  assert.equal(requests[0].path, '/api/v1/ai-keys/models');
  assert.equal(requests[0].body.provider, 'dashscope_token_plan');
  assert.equal(h.baseUrl.value, 'https://coding.dashscope.aliyuncs.com/v1');
  assert.equal(h.urlHelp.hidden, true, 'Auto-adaptation status must render inside message line without layout shift above API Key.');
  assert.match(h.message.textContent, /Coding Plan|已自动匹配|已读取/);
  assert.equal(h.modelSelect.hidden, false);
  assert.equal(h.model.hidden, true, 'Duplicate model text input must be hidden when a discovered model is selected.');
  assert.equal(h.modelSelect.value, 'qwen4-max');
  assert.equal(h.model.value, 'qwen4-max');
  assert.match(h.modelSelect.options[0].textContent, /默认 · 长文与诊断/);
  assert.match(h.modelSelect.options[1].textContent, /推荐 · 长文与诊断/);
  assert.equal(h.nameHelp.textContent, '已拉取 2 个可用模型，默认使用 qwen4-max（可点击下拉切换其他模型）。');

  assert.equal(h.syncWrap.hidden, false);
  assert.equal(h.syncCheckbox.checked, true);
  assert.deepEqual(JSON.parse(h.form.dataset.syncSlotsJson), { image: 'wan2.7-image-pro' });
  assert.match(h.syncLabel.textContent, /wan2\.7-image-pro/);
  assert.ok(h.getSyncCalls() >= 1);

  h.modelSelect.value = '__manual__';
  h.modelSelect.emit('change');
  assert.equal(h.model.hidden, false, 'Choosing manual option must reveal model text input.');

  h.modelSelect.value = 'qwen3.7-plus';
  h.modelSelect.emit('change');
  assert.equal(h.model.value, 'qwen3.7-plus');
  assert.equal(h.model.hidden, true, 'Choosing a discovered model again must hide model text input.');

  h.GEO.syncDirectModelDiscoveryUi('text');
  assert.equal(h.modelSelect.hidden, true);
  assert.equal(h.model.hidden, false, 'Resetting discovery state must restore model text input.');
});

test('auto recommended model collapses duplicate text input and labels it as default', async () => {
  const h = buildHarness({
    apiImpl: async () => ({
      success: true,
      provider: 'dashscope_token_plan',
      base_url: 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1',
      recommended_model: 'auto',
      recommended_slots: { text: 'auto' },
      models: [
        { id: 'auto', display_name: 'auto', auto: true, recommended: true, recommendation_tag: '推荐 · 自动路由' },
        { id: 'qwen4-max', display_name: 'qwen4-max', recommended: true, recommendation_tag: '推荐 · 长文与诊断' },
      ],
    }),
  });

  h.apiKey.value = ['sk', 'sp', 'test', 'auto-model-12345'].join('-');
  h.apiKey.emit('input', { inputType: 'insertFromPaste' });
  await h.flushTimers();

  assert.equal(h.modelSelect.hidden, false);
  assert.equal(h.model.hidden, true);
  assert.equal(h.model.value, 'auto');
  assert.equal(h.modelSelect.options[0].textContent, 'auto（默认 · 自动路由）');
  assert.match(h.nameHelp.textContent, /默认使用 auto.*可点击下拉切换/);
});

test('stale out-of-order and cross-workspace discovery responses are discarded', async () => {
  const resolvers = [];
  const h = buildHarness({
    apiImpl: () => new Promise((resolve) => {
      resolvers.push(resolve);
    }),
  });

  h.apiKey.value = ['sk', 'sp', 'test', 'first-key-12345'].join('-');
  h.discoverBtn.emit('click');
  h.apiKey.value = ['sk', 'sp', 'test', 'second-key-12345'].join('-');
  h.discoverBtn.emit('click');
  assert.equal(resolvers.length, 2);

  resolvers[1]({
    success: true,
    provider: 'dashscope_token_plan',
    base_url: 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1',
    recommended_model: 'qwen4-max',
    recommended_slots: { text: 'qwen4-max' },
    models: [{ id: 'qwen4-max', display_name: 'qwen4-max', recommended: true, recommendation_tag: '推荐 · 长文与诊断' }],
  });
  await Promise.resolve();
  await Promise.resolve();
  assert.equal(h.model.value, 'qwen4-max');

  // Late first response must NOT overwrite second result.
  resolvers[0]({
    success: true,
    provider: 'dashscope_token_plan',
    base_url: 'https://coding.dashscope.aliyuncs.com/v1',
    recommended_model: 'stale-model',
    recommended_slots: { text: 'stale-model' },
    models: [{ id: 'stale-model', display_name: 'stale-model' }],
  });
  await Promise.resolve();
  await Promise.resolve();
  assert.equal(h.model.value, 'qwen4-max');
  assert.equal(h.baseUrl.value, 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1');

  // Cross-workspace late response must be discarded.
  h.discoverBtn.emit('click');
  h.state.session = { tenant: { id: 2 }, user: { id: 99 } };
  resolvers[2]({
    success: true,
    provider: 'dashscope_token_plan',
    base_url: 'https://coding-intl.dashscope.aliyuncs.com/v1',
    recommended_model: 'other-tenant-model',
    recommended_slots: { text: 'other-tenant-model' },
    models: [{ id: 'other-tenant-model', display_name: 'other-tenant-model' }],
  });
  await Promise.resolve();
  await Promise.resolve();
  assert.equal(h.model.value, 'qwen4-max');
});

test('delete and backspace cancel pending or in-flight discovery and clear owned message', async () => {
  const resolvers = [];
  let calls = 0;
  const h = buildHarness({
    apiImpl: () => new Promise((resolve) => {
      calls += 1;
      resolvers.push(resolve);
    }),
  });

  // Paste then immediately backspace before debounce fires -> 0 requests sent.
  const fullKey = ['sk', 'sp', 'test', 'delete-cancel-12345'].join('-');
  h.apiKey.value = fullKey;
  h.apiKey.emit('input', { inputType: 'insertFromPaste' });
  h.apiKey.emit('keydown', { key: 'Backspace' });
  h.apiKey.value = fullKey.slice(0, -1);
  h.apiKey.emit('input', { inputType: 'deleteContentBackward' });
  await h.flushTimers();
  assert.equal(calls, 0, 'Backspacing after paste must cancel pending debounce and send 0 discovery requests.');

  // Start an actual in-flight discovery, then delete to empty -> stale response discarded and message cleared.
  h.apiKey.value = fullKey;
  h.apiKey.emit('input', { inputType: 'insertFromPaste' });
  await h.flushTimers();
  assert.equal(calls, 1);
  assert.ok(h.message.textContent.length > 0);

  h.apiKey.value = '';
  h.apiKey.emit('input', { inputType: 'deleteContentBackward' });
  assert.equal(h.message.textContent, '', 'Clearing API Key must clear discovery status message.');

  resolvers[0]({
    success: true,
    provider: 'dashscope_token_plan',
    base_url: 'https://coding.dashscope.aliyuncs.com/v1',
    recommended_model: 'late-should-be-ignored',
    recommended_slots: { text: 'late-should-be-ignored' },
    models: [{ id: 'late-should-be-ignored', display_name: 'late-should-be-ignored' }],
  });
  await Promise.resolve();
  await Promise.resolve();
  assert.notEqual(h.model.value, 'late-should-be-ignored');
  assert.equal(h.message.textContent, '');
});

test('auto-discovery works globally for non-Alibaba providers and stays quiet on unsupported_catalog', async () => {
  const requests = [];
  const h = buildHarness({
    apiImpl: async (path, options) => {
      requests.push({ path, body: JSON.parse(options.body) });
      return {
        success: true,
        provider: 'deepseek',
        base_url: 'https://api.deepseek.com',
        recommended_model: 'deepseek-reasoner',
        recommended_slots: { text: 'deepseek-reasoner' },
        models: [
          { id: 'deepseek-reasoner', display_name: 'deepseek-reasoner', recommended: true, recommendation_tag: '推荐 · 长文与诊断' },
          { id: 'deepseek-chat', display_name: 'deepseek-chat' },
        ],
      };
    },
  });

  h.provider.value = 'deepseek';
  h.baseUrl.value = 'https://api.deepseek.com';
  h.model.value = 'deepseek-chat';
  h.apiKey.value = 'sk-test-deepseek-1234567890';
  h.apiKey.emit('input', { inputType: 'insertFromPaste' });
  await h.flushTimers();

  assert.equal(requests.length, 1);
  assert.equal(requests[0].body.provider, 'deepseek');
  assert.equal(h.model.value, 'deepseek-reasoner');
  assert.equal(h.modelSelect.hidden, false);

  // Quiet fallback on unsupported_catalog during automatic discovery; explicit click shows error.
  const h2 = buildHarness({
    apiImpl: async () => {
      const err = new Error('该服务不支持自动读取模型列表。');
      err.body = { error_code: 'unsupported_catalog', message: '该服务不支持自动读取模型列表。' };
      throw err;
    },
  });
  h2.provider.value = 'deepseek';
  h2.baseUrl.value = 'https://api.deepseek.com';
  h2.model.value = 'deepseek-chat';
  h2.apiKey.value = 'sk-test-deepseek-9876543210';
  h2.apiKey.emit('input', { inputType: 'insertFromPaste' });
  await h2.flushTimers();
  assert.equal(h2.message.textContent, '', 'Automatic discovery must stay quiet on unsupported_catalog.');

  h2.discoverBtn.emit('click');
  await Promise.resolve();
  await Promise.resolve();
  assert.equal(h2.message.tone, 'danger');
  assert.match(h2.message.textContent, /不支持自动读取模型列表/);
});
