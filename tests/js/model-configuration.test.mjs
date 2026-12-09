import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

// Execute the actual form handlers with isolated DOM/API fixtures, without a model call.
const source = readFileSync(new URL('../../public/geo-entry.js', import.meta.url), 'utf8');
const start = source.indexOf('  async function loadAiKeys(');
const end = source.indexOf('  // Knowledge Base (RAG)', start);
assert(start >= 0 && end > start);
const fields = Object.fromEntries(['provider', 'base_url', 'model', 'api_key', 'label', 'json_mode'].map(name => [name, { value: '', checked: false, dataset: {}, placeholder: '' }]));
const message = {}, status = {}, jsonMode = {}, nameHelp = { textContent: '' };
const submitButton = { disabled: false }, testButton = { disabled: false };
const actionButtons = [{ dataset: { aikeyAction: 'toggle' } }, { dataset: { aikeyAction: 'delete' } }];
const buttons = [submitButton, testButton, ...actionButtons];
const form = {
  dataset: { modelSlot: 'embedding' }, elements: fields,
  reset() { Object.values(fields).forEach(field => { field.value = ''; field.checked = false; field.dataset = {}; }); fields.provider.value = 'openai'; },
  reportValidity: () => true,
  querySelector: selector => ({
    '[data-model-message]': message,
    '[data-model-status]': status,
    '[data-custom-json]': jsonMode,
    '[data-model-name-help]': nameHelp,
    'button[type="submit"]': submitButton,
    '[data-test-model]': testButton,
  }[selector]),
  querySelectorAll: selector => selector === '[data-aikey-action]' ? actionButtons : buttons,
};
const otherFields = Object.fromEntries(Object.keys(fields).map(name => [name, { value: '', checked: false, dataset: {}, placeholder: '' }]));
const otherMessage = {}, otherStatus = {}, otherJsonMode = {};
const otherForm = {
  dataset: { modelSlot: 'text' }, elements: otherFields,
  reset() { Object.values(otherFields).forEach(field => { field.value = ''; field.checked = false; }); otherFields.provider.value = 'openai'; },
  querySelector: selector => ({ '[data-model-message]': otherMessage, '[data-model-status]': otherStatus, '[data-custom-json]': otherJsonMode }[selector]),
  querySelectorAll: () => [],
};
const maskedKey = 'sk-test-form-connection'.slice(0, 4) + '••••tion';
const state = {
  aiKeys: [],
  aiPresets: {
    openai: { base_url: 'https://api.example.test/v1', json_mode: true },
    dashscope: {
      base_url: 'https://dashscope.example.test/v1',
      json_mode: true,
      embeddings: true,
      embedding_models: ['qwen3.7-text-embedding', 'qwen3.7-text-embedding-flash', 'text-embedding-v4', 'text-embedding-v3'],
      default_embedding_model: 'qwen3.7-text-embedding',
      default_models: { text: 'qwen3.7-plus', vision: 'qwen3.7-plus', image: 'qwen-image-3.0-pro', embedding: 'qwen3.7-text-embedding', visibility: 'qwen3.7-plus' },
    },
    volces: {
      base_url: 'https://ark.example.test/api/v3',
      json_mode: true,
      embeddings: true,
      embedding_models: [],
      default_models: { text: 'doubao-seed-2-0-lite-260428', vision: 'doubao-seed-2-0-lite-260428', image: 'doubao-seedream-3-0-t2i-250415', embedding: 'doubao-embedding-vision-251215', visibility: 'doubao-seed-2-0-lite-260428' },
    },
  },
};
let resolveRequest;
const calls = [];
const handlers = new Function('state', 'elements', 'api', 'FormData', 'setMessage', 'validationMessage', 'confirmWorkspaceAction',
  source.slice(start, end) + '\nreturn { renderAiKeys, submitModelConfiguration, modelConfigurationPayload, syncProviderModelSuggestion, syncModelFormActions };'
)(state, { aikeyList: { querySelectorAll: () => [form, otherForm] }, aikeysMessage: {} }, async (path, options) => {
  calls.push({ path, options });
  if (path === '/api/v1/ai-keys' && !options) return { data: state.aiKeys, presets: state.aiPresets };
  return new Promise((resolve, reject) => { resolveRequest = { resolve, reject }; });
}, class {
  constructor(input) { this.fields = input.elements; }
  get(name) { return name === 'json_mode' ? (this.fields[name].checked ? 'on' : null) : this.fields[name].value; }
}, (node, text, tone) => { node.textContent = text; node.tone = tone; }, error => error.message, async () => true);

handlers.renderAiKeys();
assert.equal(status.textContent, '未配置');
assert.equal(fields.base_url.value, 'https://api.example.test/v1');
assert.equal(submitButton.disabled, true, 'Unconfigured slot with empty API Key must disable save CTA.');
assert.equal(testButton.disabled, true, 'Unconfigured slot with empty API Key must disable test CTA.');
assert(buttons.slice(2).every(button => button.hidden));
assert.equal(calls.length, 0, 'Rendering configuration must not spend tokens.');

fields.api_key.value = 'sk-test-form-connection';
fields.model.value = 'test-embedding';
handlers.syncModelFormActions(form);
assert.equal(submitButton.disabled, false, 'Filled API Key and model must enable save CTA.');
assert.equal(testButton.disabled, false, 'Filled API Key and model must enable test CTA.');
const testing = handlers.submitModelConfiguration(form, true);
assert(buttons.every(button => button.disabled));
await handlers.submitModelConfiguration(form, true);
assert.equal(calls.length, 1, 'Double click cannot create a second connection test.');
assert.equal(calls[0].path, '/api/v1/ai-keys/test');
assert.equal(JSON.parse(calls[0].options.body).slot, 'embedding');
resolveRequest.resolve({ success: true, message: '连接测试通过。', verification_token: 'test-proof' });
await testing;
assert.equal(form.dataset.verificationToken, 'test-proof');
assert.equal(message.tone, 'success');
assert.equal(calls.length, 1, 'A successful probe does not save a model automatically.');

const rejected = handlers.submitModelConfiguration(form, false);
resolveRequest.reject(new Error('当前知识库已用原模型生成向量。更换模型前，请先删除知识库中的材料，再重新导入。'));
await rejected;
assert.equal(message.tone, 'danger');
assert.match(message.textContent, /先删除知识库中的材料/);
assert.equal(fields.api_key.value, 'sk-test-form-connection', 'A rejected save preserves the user input.');
assert(buttons.every(button => !button.disabled));

state.aiKeys = [{ id: 1, slot: 'embedding', provider: 'openai', model: 'test-embedding',
  base_url: 'https://api.example.test/v1', key_preview: maskedKey, is_active: true }];
otherFields.model.value = 'test-unsaved-text';
otherFields.api_key.value = 'sk-test-unsaved-text';
otherFields.label.value = '尚未保存的配置';
otherForm.dataset.verificationToken = 'test-other-proof';
const saving = handlers.submitModelConfiguration(form, false);
assert.equal(JSON.parse(calls.at(-1).options.body).verification_token, 'test-proof');
resolveRequest.resolve({ message: '模型配置已保存' });
await saving;
assert.notEqual(fields.api_key.value, 'sk-test-form-connection', 'Saved plaintext API Key must never stay in DOM.');
assert.equal(fields.api_key.value, '****************', 'Configured slot must show non-empty masked **** sentinel.');
assert.equal(fields.api_key.dataset.masked, 'true');
assert.equal(handlers.modelConfigurationPayload(form).api_key, '', 'Untouched masked sentinel must submit empty api_key so backend preserves existing encrypted key.');
assert.equal(submitButton.disabled, true, 'Saved unchanged configuration must gray out save CTA.');
assert.equal(testButton.disabled, false, 'Saved configuration must keep test CTA enabled.');
assert.equal(form.dataset.verificationToken, undefined);
assert.equal(status.textContent, '已启用 · ' + maskedKey);
assert(buttons.slice(2).every(button => !button.hidden));
fields.label.value = '已更新备注';
handlers.syncModelFormActions(form);
assert.equal(submitButton.disabled, false, 'Editing a saved configuration must re-enable save CTA.');
assert.equal(otherFields.api_key.value, 'sk-test-unsaved-text', 'Saving one model must preserve another model\'s unsaved Key.');
assert.equal(otherFields.model.value, 'test-unsaved-text');
assert.equal(otherFields.label.value, '尚未保存的配置');
assert.equal(otherForm.dataset.verificationToken, 'test-other-proof', 'Saving one slot must preserve another slot\'s connection proof.');
assert.equal(calls.filter(call => call.path.endsWith('/test')).length, 1);

// Unconfigured embedding provider preset auto-fills recommended 1024-dim model and guidance without overwriting saved keys.
fields.provider.value = 'dashscope';
fields.model.value = '';
handlers.syncProviderModelSuggestion(form, null);
assert.equal(fields.model.value, 'qwen3.7-text-embedding', 'Unconfigured dashscope embedding must auto-fill qwen3.7-text-embedding.');
assert.match(nameHelp.textContent, /qwen3\.7-text-embedding.*text-embedding-v4/);
fields.model.value = 'text-embedding-v3';
handlers.syncProviderModelSuggestion(form, { model: 'text-embedding-v3' });
assert.equal(fields.model.value, 'text-embedding-v3', 'Saved embedding model must not be overwritten by default suggestion.');

// Volces embedding & other slots also auto-fill official default models when unconfigured.
fields.provider.value = 'volces';
fields.model.value = '';
handlers.syncProviderModelSuggestion(form, null);
assert.equal(fields.model.value, 'doubao-embedding-vision-251215', 'Unconfigured volces embedding must auto-fill official default model.');
assert.match(nameHelp.textContent, /doubao-embedding-vision-251215.*测试连接/);

otherFields.provider.value = 'dashscope';
otherFields.model.value = '';
handlers.syncProviderModelSuggestion(otherForm, null);
assert.equal(otherFields.model.value, 'qwen3.7-plus', 'Unconfigured text slot must auto-fill provider official default model.');

for (const [slot, expected] of [['vision', 'qwen3.7-plus'], ['image', 'qwen-image-3.0-pro'], ['visibility', 'doubao-seed-2-0-lite-260428']]) {
  const slotFields = { provider: { value: slot === 'visibility' ? 'volces' : 'dashscope' }, model: { value: '' } };
  const slotHelp = { textContent: '' };
  handlers.syncProviderModelSuggestion({
    dataset: { modelSlot: slot },
    elements: slotFields,
    querySelector: (sel) => sel === '[data-model-name-help]' ? slotHelp : null,
  }, null);
  assert.equal(slotFields.model.value, expected, `Unconfigured ${slot} slot must auto-fill ${expected}.`);
  assert.match(slotHelp.textContent, new RegExp(expected));
}

console.log('Model configuration: masked credentials, explicit probe, duplicate prevention, lock error, all-slot default model autofill and save passed.');
