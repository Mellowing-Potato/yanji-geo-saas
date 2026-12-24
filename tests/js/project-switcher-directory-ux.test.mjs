import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { test } from 'node:test';

const welcomeBlade = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const projectBlade = readFileSync(new URL('../../resources/views/workbench/panels/project-workspace.blade.php', import.meta.url), 'utf8');
const shellCss = readFileSync(new URL('../../public/geo-shell.css', import.meta.url), 'utf8');
const workspaceCss = readFileSync(new URL('../../public/geo-workspace-ui.css', import.meta.url), 'utf8');
const directoryScript = readFileSync(new URL('../../public/geo-project-directory.js', import.meta.url), 'utf8');

class MockNode {
  constructor(tag = 'div', id = '') {
    this.tagName = tag.toUpperCase();
    this.id = id;
    this.className = '';
    this.type = '';
    this.textContent = '';
    this.dataset = {};
    this.attrs = {};
    this.children = [];
    this.listeners = {};
    this.focused = false;
  }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  getAttribute(k) { return this.attrs[k]; }
  appendChild(child) { this.children.push(child); return child; }
  addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }
  async click() {
    for (const fn of this.listeners.click || []) {
      await fn({ preventDefault() {}, target: this, currentTarget: this });
    }
  }
  focus() { this.focused = true; }
}

function createHarness({ role = 'admin', projects = [], selectedProject = null, confirmResult = true, apiImpl } = {}) {
  const nodes = new Map();
  const byId = (id) => {
    if (!nodes.has(id)) nodes.set(id, new MockNode('div', id));
    return nodes.get(id);
  };
  const document = {
    getElementById: byId,
    createElement: (tag) => new MockNode(tag),
  };

  const state = {
    session: { user: { id: 1, role }, tenant: { id: 10, subdomain: 'demo' } },
    projects: projects.map((p) => ({ ...p })),
    selectedProject: selectedProject ? { ...selectedProject } : null,
    selectedAnalysisId: 1,
    selectedExecutionId: 2,
    selectedArticleId: 3,
    analyses: [{ id: 1 }],
    skillExecutions: [{ id: 2 }],
    articles: [{ id: 3 }],
  };

  const calls = {
    selectedIds: [],
    views: [],
    api: [],
    confirmedMessages: [],
    renderProjects: 0,
    loadProjects: [],
    loadTrash: 0,
    forgotRemembered: 0,
    cancelledNav: 0,
    messages: [],
  };

  let selectImpl = async (id) => {
    calls.selectedIds.push(id);
    const found = state.projects.find((p) => Number(p.id) === Number(id)) || { id, name: `项目 ${id}` };
    state.selectedProject = found;
  };

  const GEO = {
    state,
    elements: {
      deleteProjectButton: byId('deleteProjectButton'),
      createProjectMessage: byId('createProjectMessage'),
    },
    recentProjectStorageKey: () => `${state.session.tenant.id}:${state.session.user.id}`,
    cancelProjectNavigation: () => { calls.cancelledNav++; },
    selectProject: (id) => selectImpl(id),
    openWorkspaceView: (view) => { calls.views.push(view); },
    ensureTrashRetention: async () => 7,
    trashRetentionDays: () => 7,
    confirmWorkspaceAction: async (msg) => {
      calls.confirmedMessages.push(msg);
      return confirmResult;
    },
    withBusyButton: async (_btn, _label, fn) => fn(),
    api: async (url, options = {}) => {
      calls.api.push({ url, options });
      if (apiImpl) return apiImpl(url, options);
      return { ok: true };
    },
    setMessage: (node, text, variant = '') => {
      if (node) node.textContent = text;
      calls.messages.push({ id: node?.id, text, variant });
    },
    validationMessage: (err) => err?.message || '请求失败',
    forgetRememberedProject: () => { calls.forgotRemembered++; },
    loadProjects: async (nextId) => {
      calls.loadProjects.push(nextId);
      state.selectedProject = state.projects.find((p) => Number(p.id) === Number(nextId)) || null;
    },
    renderProjects: () => { calls.renderProjects++; },
    loadProjectTrash: async () => { calls.loadTrash++; },
  };

  const windowListeners = {};
  const sandbox = createContext({
    GEO,
    globalThis: {
      GEO,
      location: { hash: '#projects/list' },
      addEventListener: (type, fn) => { (windowListeners[type] ||= []).push(fn); },
    },
    document,
    Number,
    String,
    Object,
  });
  runInContext(directoryScript, sandbox);

  return {
    GEO,
    state,
    calls,
    byId,
    navigateHash(hash) {
      sandbox.globalThis.location.hash = hash;
      for (const fn of windowListeners.hashchange || []) fn();
    },
    setSelectImpl(fn) { selectImpl = fn; },
  };
}

test('sidebar project switcher separates collection footer and removes single-project settings button', () => {
  const switcherMatch = welcomeBlade.match(/<div class="project-nav-children" id="projectNavChildren"[\s\S]*?<\/div>\s*<\/div>/);
  assert.ok(switcherMatch, 'projectNavChildren container must exist');
  const switcherHtml = switcherMatch[0];

  assert.doesNotMatch(switcherHtml, /id="projectCardSettings"/, 'single-project settings button must not live inside multi-project dropdown');
  assert.match(switcherHtml, /<div class="project-nav-footer">[\s\S]*id="projectCardAllProjects"[\s\S]*id="newProjectButton"[\s\S]*<\/div>/);
  assert.match(welcomeBlade, /src="\/geo-project-directory\.js\?v=/);

  assert.match(shellCss, /\.project-nav-footer[\s\S]*border-top:\s*1px solid var\(--md-border-subtle\)/);
  assert.match(shellCss, /\.project-nav-item\[aria-pressed="true"\][\s\S]*background:\s*var\(--md-primary-soft\)/);

  // Project settings page retains explicit full project name slots & directory feedback slot
  assert.match(projectBlade, /id="projectSettingsButton"/);
  assert.match(projectBlade, /id="projectDirectoryMessage"/);
  assert.match(projectBlade, /class="project-settings-target" id="projectSettingsName"/);
  assert.match(projectBlade, /class="pj-danger-target" id="deleteProjectTarget"/);
  assert.match(workspaceCss, /\.project-directory-card\b/);
  assert.match(workspaceCss, /\.project-directory-actions\b/);
});

test('directory project card preserves data-project-id, gates delete by admin role, and navigates cleanly to settings', async () => {
  const projects = [
    { id: 1, name: '星海文化传媒（初诊）' },
    { id: 2, name: '云杉工业软件' },
  ];

  // Viewer/member sees 设置 only, never 删除
  const memberHarness = createHarness({ role: 'member', projects, selectedProject: projects[0] });
  const memberCard = memberHarness.GEO.wrapDirectoryProjectCard(projects[1], new MockNode('button'));
  assert.equal(memberCard.dataset.projectId, '2');
  assert.equal(memberCard.dataset.selected, 'false');
  const memberBtns = memberCard.children[1].children;
  assert.deepEqual(memberBtns.map((b) => b.dataset.dirAction), ['settings']);

  // Admin sees both 设置 and 删除
  const adminHarness = createHarness({ role: 'admin', projects, selectedProject: projects[0] });
  const adminCard = adminHarness.GEO.wrapDirectoryProjectCard(projects[1], new MockNode('button'));
  assert.equal(adminCard.dataset.projectId, '2');
  const adminBtns = adminCard.children[1].children;
  assert.deepEqual(adminBtns.map((b) => b.dataset.dirAction), ['settings', 'delete']);
  assert.equal(adminBtns[0].getAttribute('aria-label'), '打开项目「云杉工业软件」设置');
  assert.equal(adminBtns[1].getAttribute('aria-label'), '删除项目「云杉工业软件」');

  // Clicking 设置 selects that exact project and navigates to projects/settings
  await adminBtns[0].click();
  assert.deepEqual(adminHarness.calls.selectedIds, [2]);
  assert.deepEqual(adminHarness.calls.views, ['projects/settings']);
  assert.equal(adminHarness.byId('projectSettingsTitle').focused, true);

  // Stale settings switch after workspace change must be discarded
  let releaseSelect;
  adminHarness.setSelectImpl(() => new Promise((resolve) => { releaseSelect = resolve; }));
  const stalePromise = adminHarness.GEO.openProjectSettingsById(1);
  adminHarness.state.session.tenant.id = 99;
  releaseSelect();
  await stalePromise;
  assert.equal(adminHarness.calls.views.length, 1);
});

test('directory delete removes non-selected project without disturbing selected project, and handles deleting selected project cleanly', async () => {
  const p1 = { id: 1, name: '星海文化传媒' };
  const p2 = { id: 2, name: '云杉工业软件' };

  // 1. Delete non-selected project (p2) while p1 is selected
  const h1 = createHarness({ role: 'admin', projects: [p1, p2], selectedProject: p1 });
  const card2 = h1.GEO.wrapDirectoryProjectCard(p2, new MockNode('button'));
  const deleteBtn2 = card2.children[1].children[1];
  await deleteBtn2.click();

  assert.equal(h1.calls.api.length, 1);
  assert.equal(h1.calls.api[0].url, '/api/v1/projects/2');
  assert.equal(h1.calls.api[0].options.method, 'DELETE');
  assert.match(h1.calls.confirmedMessages[0], /确定删除项目「云杉工业软件」吗？/);
  assert.match(h1.calls.confirmedMessages[0], /保留 7 天/);
  assert.equal(h1.state.selectedProject.id, 1, 'deleting non-selected project must keep current selected project intact');
  assert.deepEqual(h1.state.projects.map((p) => p.id), [1]);
  assert.equal(h1.calls.renderProjects, 1);
  assert.equal(h1.calls.loadTrash, 1);
  assert.match(h1.byId('projectDirectoryMessage').textContent, /已把项目「云杉工业软件」放进全局回收站/);

  // Leaving #projects/list clears stale directory status message so returning after restore stays clean
  h1.navigateHash('#projects/trash');
  assert.equal(h1.byId('projectDirectoryMessage').textContent, '');

  // 2. Delete selected project (p1) while p2 remains -> stays in projects/list and selects p2
  const h2 = createHarness({ role: 'admin', projects: [p1, p2], selectedProject: p1 });
  const card1 = h2.GEO.wrapDirectoryProjectCard(p1, new MockNode('button'));
  await card1.children[1].children[1].click();

  assert.equal(h2.calls.forgotRemembered, 1);
  assert.deepEqual(h2.calls.loadProjects, [2]);
  assert.deepEqual(h2.calls.views, ['projects/list']);
  assert.equal(h2.state.selectedProject.id, 2);
  assert.equal(h2.calls.loadTrash, 1);
  assert.match(h2.byId('projectDirectoryMessage').textContent, /已把项目「星海文化传媒」放进全局回收站/);

  // 3. syncProjectTargetLabels shows full unambiguous project name in settings & danger zone
  h2.GEO.syncProjectTargetLabels({ id: 9, name: '星海文化传媒有限公司（完整全称）' });
  assert.equal(h2.byId('projectSettingsName').textContent, '当前正在设置项目：星海文化传媒有限公司（完整全称）');
  assert.equal(h2.byId('deleteProjectTarget').textContent, '当前操作对象：星海文化传媒有限公司（完整全称）');
  assert.equal(h2.byId('deleteProjectButton').textContent, '将「星海文化传媒有限公司（完整全称）」移入回收站');
});
