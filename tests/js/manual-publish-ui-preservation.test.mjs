import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
const source = readFileSync(new URL('../../public/geo-manual-publish.js', import.meta.url), 'utf8');
const template = readFileSync(new URL('../../resources/views/manual-publish.blade.php', import.meta.url), 'utf8');
const contracts = JSON.parse(readFileSync(new URL('../fixtures/ui/manual-publish-form-contracts.json', import.meta.url), 'utf8'));
for (const [id, expected] of Object.entries(contracts)) {
  const form = template.match(new RegExp(`<form\\b[^>]*\\bid="${id}"[^>]*>[\\s\\S]*?</form>`))?.[0];
  assert.ok(form, `${id} remains mounted`);
  const actual = [...form.matchAll(/<(input|textarea|select)\b([^>]*)>/g)].map(([, tag, raw]) => {
    const attrs = Object.fromEntries([...raw.matchAll(/([\w-]+)(?:="([^"]*)")?/g)].map(m => [m[1], m[2] || true]));
    assert.ok(form.includes(`for="${attrs.id}"`), `${attrs.id} keeps an explicit label`);
    return { tag, ...Object.fromEntries(['id', 'name', 'type', 'required', 'disabled', 'readonly', 'checked', 'maxlength', 'min', 'max'].filter(k => k in attrs).map(k => [k, attrs[k]])) };
  });
  assert.deepEqual(actual, expected, `${id} retains field constraints and disabled assignment default`);
}

const ids = ['sec-list', 'sec-new', 'sec-detail', 'sec-settings'];
const state = { content: '未保存的内容', revision: 7, completeUrl: 'https://example.invalid/proof' };
let focused;
const sections = Object.fromEntries(ids.map(id => [id, {
  hidden: false, state,
  querySelector() { return { focus() { focused = id; } }; }, scrollIntoView() {},
  set innerHTML(_) { throw new Error('navigation must not remount the editor'); },
}]));
const links = ids.map(id => ({
  attrs: { href: '#' + id }, classList: { toggle() {} },
  getAttribute(name) { return this.attrs[name]; },
  setAttribute(name, value) { this.attrs[name] = value; },
  removeAttribute(name) { delete this.attrs[name]; },
  addEventListener(name, handler) { this[name] = handler; },
}));
const events = {};
const win = { location: { hash: '#sec-new' }, addEventListener(name, handler) { events[name] = handler; } };
const start = source.indexOf('  function showManualPublishSection(');
const end = source.indexOf('  /* ---------------- 启动', start);
const wire = new Function('$', '$$', 'window', `${source.slice(start, end)}; return wireManualPublishNav;`)(selector => sections[selector.slice(1)], () => links, win);
wire();
assert.equal(sections['sec-new'].hidden, false);
assert.equal(focused, undefined);
for (const id of ['sec-detail', 'sec-settings', 'sec-list', 'sec-new', 'sec-detail']) {
  win.location.hash = '#' + id; events.hashchange();
  assert.deepEqual(ids.filter(key => !sections[key].hidden), [id]);
  assert.equal(focused, id);
  assert.equal(links.find(link => link.attrs['aria-current'] === 'page').attrs.href, '#' + id);
}
assert.deepEqual(sections['sec-detail'].state, { content: '未保存的内容', revision: 7, completeUrl: 'https://example.invalid/proof' });

// Check the real dynamically generated editor, including the hidden concurrency revision.
const editStart = source.indexOf('  function renderEditForm(');
const editEnd = source.indexOf('  function showEditForm(', editStart);
const renderEdit = new Function('PLATFORMS', 'esc', 'isoToLocalInput', `${source.slice(editStart, editEnd)}; return renderEditForm;`)([['zhihu', '知乎']], String, String);
const editor = renderEdit({ type: 'comment', platform: 'zhihu', revision: 7, content: '待编辑内容' });
assert.match(editor, /type="hidden" id="editRevision" value="7"/);
const fieldIds = [...editor.matchAll(/<(?:input|textarea|select)\b[^>]*\bid="([^"]+)"/g)].map(m => m[1]);
assert.deepEqual(fieldIds, ['editRevision', 'editType', 'editPersona', 'editAccount', 'editPlatform', 'editCustomPlatform', 'editArticle', 'editContent', 'editTargetUrl', 'editTargetContext', 'editScheduledAt', 'editAssigned']);
assert.match(editor, /id="editAssigned" disabled/);
// The installer creates a platform administrator. Its own workspace settings
// must remain usable, while editors and other roles retain read-only settings.
const adminStart = source.indexOf('  function isAdmin(');
const adminEnd = source.indexOf('  function accountLoginUrl(', adminStart);
const visibilityStart = source.indexOf('  function applySettingsWriteVisibility(');
const visibilityEnd = source.indexOf('  /* ---------------- 文章选择器', visibilityStart);
for (const role of ['admin', 'platform_admin', 'editor', 'member', '']) {
  const fields = Object.fromEntries(['#personaForm', '#accountForm', '#personaListMsg', '#accountListMsg']
    .map(id => [id, { hidden: false, textContent: '' }]));
  const apply = new Function('userInfo', '$', `${source.slice(adminStart, adminEnd)}\n${source.slice(visibilityStart, visibilityEnd)}\nreturn applySettingsWriteVisibility;`)
    (() => ({ role }), selector => fields[selector]);
  apply();
  const readOnly = !['admin', 'platform_admin'].includes(role);
  assert.equal(fields['#personaForm'].hidden, readOnly, `${role}: persona settings access`);
  assert.equal(fields['#accountForm'].hidden, readOnly, `${role}: account settings access`);
  assert.equal(fields['#accountListMsg'].textContent.includes('仅管理员'), readOnly);
}

// Beginner zero-persona deadlock prevention: 0 personas reveals quick-init banner (1-click for admin, notice for editor);
// 1+ personas hides banner and auto-selects first active persona in #personaSel.
assert.match(template, /id="personaQuickInitBox"[^>]*hidden/);
assert.match(template, /id="quickCreateDefaultPersonaBtn"/);
{
  const personaStart = source.indexOf('  function syncPersonaQuickInit(');
  const personaEnd = source.indexOf('  /* 缺陷 C', personaStart);
  assert.ok(personaStart > 0 && personaEnd > personaStart, 'persona quick-init helpers exist');
  let activeRole = 'admin';
  let personas = [];
  const posted = [];
  const dom = {
    '#platformSel': { innerHTML: '', value: 'zhihu' },
    '#personaSel': { innerHTML: '', value: '', dispatchEvent() {} },
    '#accountPersonaSel': { innerHTML: '', value: '' },
    '#personaQuickInitBox': { hidden: true },
    '#quickCreateDefaultPersonaBtn': { hidden: false, disabled: false, textContent: '一键启用默认「品牌官方账号」' },
    '#personaQuickInitDesc': { textContent: '' },
    '#formMsg': { textContent: '', className: '' },
  };
  const helpers = new Function(
    '$', 'PLATFORMS', 'esc', 'isAdmin', 'apiGet', 'apiPost', 'loadSettings', 'Event',
    `${source.slice(personaStart, personaEnd)}; return { fillSelects, quickCreateDefaultPersona };`,
  )(
    (sel) => dom[sel] || null,
    [['zhihu', '知乎']],
    String,
    () => activeRole === 'admin',
    async () => ({ data: personas }),
    async (path, body) => {
      posted.push({ path, body });
      personas = [{ id: 15, name: body.name, is_active: true }];
      return { data: personas[0] };
    },
    () => {},
    class FakeEvent {},
  );

  // 0 personas for editor: shows box, hides admin create button
  activeRole = 'editor';
  helpers.fillSelects();
  await new Promise((r) => setImmediate(r));
  assert.equal(dom['#personaQuickInitBox'].hidden, false);
  assert.equal(dom['#quickCreateDefaultPersonaBtn'].hidden, true);
  assert.match(dom['#personaQuickInitDesc'].textContent, /联系工作区管理员/);

  // 0 personas for admin: shows 1-click button; clicking creates default persona and auto-selects it
  activeRole = 'admin';
  helpers.fillSelects();
  await new Promise((r) => setImmediate(r));
  assert.equal(dom['#quickCreateDefaultPersonaBtn'].hidden, false);
  helpers.quickCreateDefaultPersona();
  await new Promise((r) => setImmediate(r));
  await new Promise((r) => setImmediate(r));
  assert.equal(posted.length, 1);
  assert.equal(posted[0].path, '/api/v1/manual-publications/settings/personas');
  assert.equal(posted[0].body.name, '品牌官方账号');
  assert.equal(dom['#personaQuickInitBox'].hidden, true, 'Quick-init banner hides once an active persona exists.');
  assert.equal(dom['#personaSel'].value, '15', 'First active persona is auto-selected so novices are not blocked.');
}

// Empty approved/published article list on /manual-publish#sec-new reveals draft-approval guidance with project-scoped link.
{
  assert.match(template, /id="articleEmptyHint"[^>]*hidden/, 'manual-publish.blade.php must mount #articleEmptyHint hidden by default.');
  assert.match(template, /id="articleEmptyGoLibrary"[^>]*href="\/#content-library"/, 'Empty article hint must link back to #content-library.');
  const loadStart = source.indexOf('  function loadArticles(');
  const loadEnd = source.indexOf('\n  /* 类型联动', loadStart);
  assert.ok(loadStart > 0 && loadEnd > loadStart, 'loadArticles function must exist in geo-manual-publish.js.');
  const loadBody = source.slice(loadStart, loadEnd);
  const dom = {
    '#articleEmptyHint': { hidden: true },
    '#articleEmptyGoLibrary': { href: '', setAttribute(k, v) { this[k] = v; } },
  };
  let rows = [];
  let pq = 'project_id=7';
  const loadArticles = new Function('$', 'apiGet', 'projectQuery', 'esc', `${loadBody}\nreturn loadArticles;`)(
    (sel) => dom[sel] || null,
    async () => ({ data: rows }),
    () => pq,
    String,
  );
  const selectEl = { id: 'articleSel', innerHTML: '' };
  loadArticles(selectEl, null);
  await new Promise((r) => setImmediate(r));
  await new Promise((r) => setImmediate(r));
  assert.equal(dom['#articleEmptyHint'].hidden, false, 'Empty article list must reveal draft-approval guidance.');
  assert.equal(dom['#articleEmptyGoLibrary'].href, '/?project_id=7#content-library', 'Guidance link must preserve current project_id.');

  rows = [{ id: 101, title: '已审核文章', status: 'approved' }];
  loadArticles(selectEl, null);
  await new Promise((r) => setImmediate(r));
  await new Promise((r) => setImmediate(r));
  assert.equal(dom['#articleEmptyHint'].hidden, true, 'Hint must hide once at least one approved/published article exists.');
}

// Empty account list on /manual-publish#sec-new reveals #sec-settings shortcut (admin-gated),
// drops stale out-of-order responses, preserves valid selection, and refreshes on account save.
{
  assert.match(template, /id="accountEmptyHint"[^>]*hidden/, 'manual-publish.blade.php must mount #accountEmptyHint hidden by default.');
  assert.match(template, /id="accountEmptyGoSettings"[^>]*href="#sec-settings"/, 'Empty account hint must link to #sec-settings.');
  const acctStart = source.indexOf('  function accountMatches(');
  const acctEnd = source.indexOf('\n  /* ---------------- 新建表单', acctStart);
  assert.ok(acctStart > 0 && acctEnd > acctStart, 'account option helpers must exist in geo-manual-publish.js.');
  const acctBody = source.slice(acctStart, acctEnd);

  let activeRole = 'admin';
  let pendingResolvers = [];
  const dom = {
    '#accountSel': { innerHTML: '', value: '' },
    '#accountEmptyHint': { hidden: true },
    '#accountEmptyHintText': { textContent: '' },
    '#accountEmptyGoSettings': { hidden: false },
    '#personaSel': { value: '1' },
    '#platformSel': { value: 'zhihu' },
    '#customPlatform': { value: '' },
  };
  const { refreshAccountOptions } = new Function(
    '$', 'esc', 'platformLabel', 'isAdmin', 'apiGet',
    `${acctBody}\nreturn { refreshAccountOptions };`,
  )(
    (sel) => dom[sel] || null,
    String,
    (p) => ({ zhihu: '知乎', weibo: '微博' }[p] || p),
    () => activeRole === 'admin',
    () => new Promise((resolve) => pendingResolvers.push(resolve)),
  );

  // Admin with 0 matching accounts: shows hint + settings link
  activeRole = 'admin';
  refreshAccountOptions();
  pendingResolvers.shift()({ data: [] });
  await new Promise((r) => setImmediate(r));
  assert.equal(dom['#accountEmptyHint'].hidden, false);
  assert.equal(dom['#accountEmptyGoSettings'].hidden, false);
  assert.match(dom['#accountEmptyHintText'].textContent, /知乎/);

  // Editor with 0 matching accounts: shows admin-contact copy and hides shortcut link
  activeRole = 'editor';
  refreshAccountOptions();
  pendingResolvers.shift()({ data: [] });
  await new Promise((r) => setImmediate(r));
  assert.equal(dom['#accountEmptyHint'].hidden, false);
  assert.equal(dom['#accountEmptyGoSettings'].hidden, true);
  assert.match(dom['#accountEmptyHintText'].textContent, /联系工作区管理员/);

  // Out-of-order stale response must be ignored
  activeRole = 'admin';
  dom['#platformSel'].value = 'zhihu';
  refreshAccountOptions();
  const resolveStale = pendingResolvers.shift();
  dom['#platformSel'].value = 'weibo';
  refreshAccountOptions();
  const resolveFresh = pendingResolvers.shift();
  resolveFresh({ data: [{ id: 55, persona_id: 1, platform: 'weibo', account_name: '品牌微博', is_active: true }] });
  await new Promise((r) => setImmediate(r));
  assert.equal(dom['#accountEmptyHint'].hidden, true);
  assert.match(dom['#accountSel'].innerHTML, /品牌微博/);
  // Select the valid account, then resolve the stale empty response — selection and options must remain intact.
  dom['#accountSel'].value = '55';
  resolveStale({ data: [] });
  await new Promise((r) => setImmediate(r));
  assert.equal(dom['#accountEmptyHint'].hidden, true, 'Stale empty response must not show empty hint.');
  assert.match(dom['#accountSel'].innerHTML, /品牌微博/, 'Stale empty response must not overwrite fresh options.');
  assert.equal(dom['#accountSel'].value, '55');

  // Re-refresh preserves previously selected valid account
  refreshAccountOptions();
  pendingResolvers.shift()({ data: [{ id: 55, persona_id: 1, platform: 'weibo', account_name: '品牌微博', is_active: true }] });
  await new Promise((r) => setImmediate(r));
  assert.equal(dom['#accountSel'].value, '55', 'Refreshing matching accounts must preserve valid selection.');

  // submitAccountForm must invoke refreshAccountOptions after loadSettings
  const submitStart = source.indexOf('  function submitAccountForm(');
  const submitEnd = source.indexOf('\n  function resetAccountEditor(', submitStart);
  assert.ok(submitStart > 0 && submitEnd > submitStart);
  const submitBody = source.slice(submitStart, submitEnd);
  assert.match(submitBody, /loadSettings\(\);\s*refreshAccountOptions\(\);/, 'Saving an account must refresh #sec-new account dropdown.');
}

console.log('Manual publishing preserves form state, prevents 0-persona beginner deadlock, and grants both workspace administrator roles access to settings.');
