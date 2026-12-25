import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const template = readFileSync(new URL('../../resources/views/workbench/panels/project-workspace.blade.php', import.meta.url), 'utf8');
const welcomeTemplate = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const topbarTemplate = readFileSync(new URL('../../resources/views/partials/workspace-topbar.blade.php', import.meta.url), 'utf8');
const pageNavScript = readFileSync(new URL('../../public/geo-page-navigation.js', import.meta.url), 'utf8');
const script = readFileSync(new URL('../../public/geo-entry-onboarding.js', import.meta.url), 'utf8');

// 1. Template contracts for 3-step guide, streamlined project form, Day-1 spotlight, progressive disclosure & persistent guide
assert.match(template, /id="onboardingGuide"/, 'Fresh project panel must include the 3-step onboarding guide.');
assert.match(template, /id="onboardingGoModels"[^>]*data-open-workspace-view="aikeys"/, 'Step 1 must link straight to #aikeys.');
assert.doesNotMatch(template, /id="createProjectMoreFields"/, 'Create form must stay streamlined without the confusing advanced-diagnosis drawer.');
assert.match(template, /id="createProjectLaterNote"[^>]*>[\s\S]*项目设置[\s\S]*AI 一键推荐/, 'Create form must clearly tell users keywords/competitors/goals can be filled or AI-recommended in Project Settings after creation.');
assert.match(template, /id="projectHomeDay1Card"[^>]*hidden/, 'Day-1 first-skill card must start hidden until evaluated for a fresh project.');
assert.match(template, /id="projectAdvancedToolbox"/, 'Project Home must group the 6 advanced operational panels inside a progressive-disclosure toolbox.');
for (const bodyId of [
  'periodicReportPanelBody',
  'factCardsPanelBody',
  'remediationPanelBody',
  'publicationChecksPanelBody',
  'monitoringSchedulePanelBody',
]) {
  assert.match(template, new RegExp(`id="${bodyId}"[^>]*hidden`), `${bodyId} must start collapsed on Day 1.`);
  assert.match(template, new RegExp(`data-home-panel-toggle="${bodyId}"[^>]*aria-expanded="false"`), `${bodyId} must have an aria-expanded="false" toggle.`);
}
assert.match(welcomeTemplate, /id="sidebarModelSetupAlert"[^>]*data-open-workspace-view="aikeys"[^>]*hidden/, 'Main sidebar bottom bar must expose a direct model setup alert when text model is missing.');
assert.match(topbarTemplate, /id="workspaceGuideButton"/, 'Shared topbar must expose a persistent beginner guide button.');
assert.match(topbarTemplate, /id="workspaceGuideDialog"/, 'Shared topbar must mount the 4-step GEO onboarding guide dialog.');

class FakeClassList {
  constructor(initial = []) { this.set = new Set(initial); }
  toggle(name, force) {
    if (force === undefined) {
      if (this.set.has(name)) { this.set.delete(name); return false; }
      this.set.add(name); return true;
    }
    if (force) this.set.add(name); else this.set.delete(name);
    return Boolean(force);
  }
  contains(name) { return this.set.has(name); }
}

class FakeNode {
  constructor(classes = []) {
    this.dataset = {};
    this.classList = new FakeClassList(classes);
    this.listeners = new Map();
    this.hidden = false;
    this.textContent = '';
  }
  addEventListener(name, fn) {
    if (!this.listeners.has(name)) this.listeners.set(name, []);
    this.listeners.get(name).push(fn);
  }
  click() {
    for (const fn of this.listeners.get('click') || []) fn({ preventDefault() {} });
  }
}

function mountOnboarding({ apiImpl }) {
  const factToggle = new FakeNode();
  factToggle.dataset.homePanelToggle = 'factCardsPanelBody';
  const attrs = new Map([['aria-expanded', 'false']]);
  factToggle.setAttribute = (k, v) => attrs.set(k, String(v));
  factToggle.getAttribute = (k) => attrs.get(k);
  factToggle.closest = (sel) => sel === '[data-home-panel-toggle]' ? factToggle : null;

  const nodes = {
    sidebarModelSetupAlert: Object.assign(new FakeNode(), { hidden: true }),
    onboardingGuide: new FakeNode(),
    onboardingModelBadge: new FakeNode(['md-badge', 'md-badge--neutral']),
    onboardingStepModel: new FakeNode(),
    onboardingStepProject: new FakeNode(),
    onboardingModelCopy: new FakeNode(),
    onboardingGoModels: new FakeNode(['md-btn', 'md-btn--primary', 'md-btn--sm']),
    projectHomeDay1Card: Object.assign(new FakeNode(), { hidden: true }),
    projectHomeDay1Badge: new FakeNode(['md-badge', 'md-badge--primary']),
    projectHomeDay1Title: new FakeNode(),
    projectHomeDay1Desc: new FakeNode(),
    projectHomeDay1Primary: new FakeNode(),
    projectHomeDay1Secondary: new FakeNode(),
    projectHomePublishedValue: Object.assign(new FakeNode(), { textContent: '0' }),
    projectHomeVisibilityValue: Object.assign(new FakeNode(), { textContent: '—' }),
    projectAdvancedToolbox: Object.assign(new FakeNode(), { open: false }),
    projectAdvancedToolboxChevron: Object.assign(new FakeNode(), { textContent: '展开工具箱' }),
    factCardsPanelBody: Object.assign(new FakeNode(), { hidden: true }),
    factCardsToggleButton: factToggle,
    projectHomeFactConflictsLink: new FakeNode(),
  };
  const calls = [];
  const actions = [];
  const state = {
    session: { tenant: { id: 1 }, user: { id: 10 } },
    selectedProject: null,
    aiKeys: [],
    projects: [],
    skills: [
      { id: 'yao-geo-intent-miner', name: '意图挖掘', stage_index: 0, available: true },
      { id: 'yao-geo-explainer-builder', name: '解释型文章', stage_index: 2, available: true },
    ],
  };
  const GEO = {
    state,
    elements: { aikeyList: null },
    api: async (path, options) => {
      calls.push({ path, method: options?.method || 'GET' });
      return apiImpl(path, options);
    },
    resolveCurrentStageIndex: (project) => Number(project?.current_stage ?? 0),
    openWorkspaceView: (view) => actions.push(['view', view]),
    openAnalysisWorkspace: () => actions.push(['analysis']),
    selectRecommendedSkill: (skill) => actions.push(['skill', skill.id]),
    renderProjectHome: () => actions.push(['baseHome']),
    renderProjectHomeQueue: () => actions.push(['baseQueue']),
  };
  vm.runInNewContext(script, {
    window: { GEO },
    document: {
      getElementById: (id) => nodes[id] || null,
      querySelector: (sel) => sel === '[data-home-panel-toggle="factCardsPanelBody"]' ? factToggle : null,
    },
  });
  return { GEO, state, nodes, calls, actions };
}

// 2. Missing text model: read-only GET metadata check (zero POST/test), Step 1 highlighted, Day-1 directs to #aikeys
{
  const env = mountOnboarding({
    apiImpl: async (path) => {
      if (path === '/api/v1/ai-keys') return { data: [] };
      if (path === '/api/v1/ai-keys/magpie') return { targets: [], profiles: [], bindings: {} };
      throw new Error(`Unexpected endpoint: ${path}`);
    },
  });
  env.GEO.syncOnboardingGuide();
  await env.GEO.ensureModelReadiness();
  assert.deepEqual(env.calls, [
    { path: '/api/v1/ai-keys', method: 'GET' },
    { path: '/api/v1/ai-keys/magpie', method: 'GET' },
  ], 'Readiness check must only read metadata and never probe models.');
  assert.equal(env.nodes.onboardingModelBadge.textContent, '需要先配文本模型');
  assert.equal(env.nodes.sidebarModelSetupAlert.hidden, false, 'Missing text model must reveal main sidebar model alert.');
  assert.equal(env.nodes.onboardingModelBadge.classList.contains('md-badge--warning'), true);
  assert.equal(env.nodes.onboardingStepModel.dataset.stepState, 'current');
  assert.equal(env.nodes.onboardingGoModels.classList.contains('md-btn--primary'), true);

  const day1Project = { id: 1, current_stage: 0, status: 'active', workflow_recommendations: [{ stage_index: 0, completed_skill_ids: [] }] };
  env.state.selectedProject = day1Project;
  env.GEO.renderProjectHome(day1Project);
  assert.equal(env.nodes.projectHomeDay1Card.hidden, false, 'Day-1 card must show on a fresh Stage-0 project.');
  assert.match(env.nodes.projectHomeDay1Primary.textContent, /前往配置文本模型/);
  env.nodes.projectHomeDay1Primary.click();
  assert.deepEqual(env.actions.at(-1), ['view', 'aikeys'], 'Missing model Day-1 CTA must route to #aikeys.');
}

// 3. Ready via Magpie binding alone: Step 1 done, Step 2 current, Day-1 primary launches Stage-0 skill
{
  const env = mountOnboarding({
    apiImpl: async (path) => {
      if (path === '/api/v1/ai-keys') return { data: [] };
      if (path === '/api/v1/ai-keys/magpie') {
        return {
          targets: [{ alias: 'local', base_url: 'http://127.0.0.1:3425/v1', auth_mode: 'loopback', revision: 'r1' }],
          profiles: [{ id: 7, slot: 'text', target_alias: 'local', base_url: 'http://127.0.0.1:3425/v1', auth_mode: 'loopback', target_revision: 'r1', enabled: true, model: 'fixture-chat' }],
          bindings: { text: { source_type: 'profile', profile_id: 7 } },
        };
      }
      throw new Error(`Unexpected endpoint: ${path}`);
    },
  });
  await env.GEO.ensureModelReadiness();
  assert.equal(env.nodes.onboardingModelBadge.textContent, '文本模型已就绪');
  assert.equal(env.nodes.sidebarModelSetupAlert.hidden, true, 'Ready text model must hide main sidebar model alert.');
  assert.equal(env.nodes.onboardingStepModel.dataset.stepState, 'done');
  assert.equal(env.nodes.onboardingStepProject.dataset.stepState, 'current');
  assert.equal(env.nodes.onboardingGoModels.classList.contains('md-btn--secondary'), true);

  const day1Project = { id: 2, current_stage: 0, status: 'active', workflow_recommendations: [{ stage_index: 0, completed_skill_ids: [] }] };
  env.state.selectedProject = day1Project;
  env.GEO.renderProjectHome(day1Project);
  assert.equal(env.nodes.projectHomeDay1Card.hidden, false);
  assert.equal(env.nodes.projectHomeDay1Primary.textContent, '运行「意图挖掘」');
  env.nodes.projectHomeDay1Primary.click();
  assert.deepEqual(env.actions.at(-1), ['skill', 'yao-geo-intent-miner']);
  env.nodes.projectHomeDay1Secondary.click();
  assert.deepEqual(env.actions.at(-1), ['analysis']);

  // Once a skill finishes or project moves past stage 0 or publishes an article, Day-1 card hides automatically
  env.GEO.syncDay1Spotlight({ ...day1Project, workflow_recommendations: [{ stage_index: 0, completed_skill_ids: ['yao-geo-intent-miner'] }] });
  assert.equal(env.nodes.projectHomeDay1Card.hidden, true, 'Completed skill must hide Day-1 card.');
  env.GEO.syncDay1Spotlight({ ...day1Project, current_stage: 1 });
  assert.equal(env.nodes.projectHomeDay1Card.hidden, true, 'Stage > 0 must hide Day-1 card.');
  env.nodes.projectHomePublishedValue.textContent = '2';
  env.GEO.syncDay1Spotlight(day1Project);
  assert.equal(env.nodes.projectHomeDay1Card.hidden, true, 'Published articles must hide Day-1 card.');
  env.nodes.projectHomePublishedValue.textContent = '0';
  env.nodes.projectHomeVisibilityValue.textContent = '9';
  env.GEO.syncDay1Spotlight(day1Project);
  assert.equal(env.nodes.projectHomeDay1Card.hidden, true, 'Completed visibility runs must hide Day-1 card.');
  env.nodes.projectHomeVisibilityValue.textContent = '—';
  env.GEO.syncDay1Spotlight({ ...day1Project, progress: 17 });
  assert.equal(env.nodes.projectHomeDay1Card.hidden, true, 'Non-zero project progress must hide Day-1 card.');
}

// 4. 403 / non-admin gracefully degrades to unknown without falsely flagging model as missing
{
  const env = mountOnboarding({
    apiImpl: async () => { throw Object.assign(new Error('Forbidden'), { status: 403 }); },
  });
  await env.GEO.ensureModelReadiness();
  assert.equal(env.nodes.onboardingModelBadge.textContent, '先确认文本模型');
  const day1Project = { id: 3, current_stage: 0, status: 'active', workflow_recommendations: [] };
  env.state.selectedProject = day1Project;
  env.GEO.renderProjectHome(day1Project);
  assert.equal(env.nodes.projectHomeDay1Card.hidden, false);
  assert.equal(env.nodes.projectHomeDay1Primary.textContent, '运行「意图挖掘」');

  // Clicking the Fact Conflicts KPI link auto-opens the advanced toolbox and expands Fact Cards
  assert.equal(env.nodes.projectAdvancedToolbox.open, false);
  assert.equal(env.nodes.factCardsPanelBody.hidden, true);
  env.nodes.projectHomeFactConflictsLink.click();
  assert.equal(env.nodes.projectAdvancedToolbox.open, true, 'Fact KPI link must open advanced toolbox.');
  assert.equal(env.nodes.projectAdvancedToolboxChevron.textContent, '收起工具箱');
  assert.equal(env.nodes.factCardsPanelBody.hidden, false, 'Fact KPI link must expand Fact Cards panel.');
  assert.equal(env.nodes.factCardsToggleButton.getAttribute('aria-expanded'), 'true');
  assert.equal(env.nodes.factCardsToggleButton.textContent, '收起');

  // Toggling via [data-home-panel-toggle] collapses and re-expands cleanly
  for (const fn of env.nodes.projectAdvancedToolbox.listeners.get('click') || []) {
    fn({ target: env.nodes.factCardsToggleButton });
  }
  assert.equal(env.nodes.factCardsPanelBody.hidden, true);
  assert.equal(env.nodes.factCardsToggleButton.getAttribute('aria-expanded'), 'false');
  assert.equal(env.nodes.factCardsToggleButton.textContent, '展开');
}

// 5. Persistent topbar guide modal opens, closes, and routes SPA views and standalone pages with project_id
{
  const trigger = new FakeNode();
  const closeBtn = new FakeNode();
  let closeRestoredFocus = false;
  trigger.focus = () => { closeRestoredFocus = true; };
  closeBtn.focus = () => {};
  const dialog = Object.assign(new FakeNode(), {
    open: false,
    showModal() { this.open = true; },
    close() {
      this.open = false;
      for (const fn of this.listeners.get('close') || []) fn();
    },
  });
  const topbar = { inert: false };
  const assignedUrls = [];
  const spaViews = [];
  const guideNodes = {
    workspaceGuideButton: trigger,
    workspaceGuideDialog: dialog,
    workspaceGuideClose: closeBtn,
  };
  const navCtx = vm.createContext({
    document: {
      activeElement: trigger,
      getElementById: (id) => guideNodes[id] || null,
      querySelector: (sel) => sel === '.workspace-topbar' ? topbar : null,
      querySelectorAll: () => [],
      addEventListener() {},
    },
    window: {
      location: { search: '?project_id=42', href: 'http://127.0.0.1:8000/?project_id=42', assign: (u) => assignedUrls.push(u) },
      addEventListener() {},
    },
    localStorage: { getItem: () => null, setItem() {} },
    URL,
    URLSearchParams,
    Number,
    String,
    JSON,
    Promise,
    Map,
    Date,
  });
  navCtx.globalThis = navCtx;
  navCtx.GEO = { setActiveWorkspaceView: (v) => spaViews.push(v) };
  vm.runInContext(pageNavScript, navCtx);
  navCtx.window.GEO_SHELL.init({ session: { user: { id: 1, role: 'admin' }, tenant: { id: 1, subdomain: 'demo' } }, selectedProject: { id: 42 }, clAllTotal: null, clAllArticles: [] }, (v) => spaViews.push(v), {});

  trigger.click();
  assert.equal(dialog.open, true, 'Guide button opens modal dialog.');
  for (const fn of dialog.listeners.get('click') || []) {
    fn({ target: { closest: () => ({ dataset: { guideTarget: 'aikeys' } }) } });
  }
  assert.equal(dialog.open, false);
  assert.equal(closeRestoredFocus, true, 'Closing guide dialog restores previous focus.');
  assert.deepEqual(spaViews, ['aikeys'], 'Guide SPA target routes directly to #aikeys.');

  trigger.click();
  for (const fn of dialog.listeners.get('click') || []) {
    fn({ target: { closest: () => ({ dataset: { guidePage: 'visibility' } }) } });
  }
  assert.deepEqual(assignedUrls, ['/visibility?project_id=42#sec-new'], 'Guide standalone page link preserves current project_id and lands on #sec-new.');
}

// 6. Plain-language business labels replace internal engineering ticket codes & academic jargon while retaining rigorous secondary hints
{
  const visibilityTemplate = readFileSync(new URL('../../resources/views/visibility.blade.php', import.meta.url), 'utf8');
  const pubChecksScript = readFileSync(new URL('../../public/geo-publication-checks.js', import.meta.url), 'utf8');
  const readinessScript = readFileSync(new URL('../../public/geo-article-readiness.js', import.meta.url), 'utf8');
  const backfillScript = readFileSync(new URL('../../public/geo-public-url-backfill.js', import.meta.url), 'utf8');
  const siteAuditScript = readFileSync(new URL('../../public/geo-site-audit.js', import.meta.url), 'utf8');
  const entryScript = readFileSync(new URL('../../public/geo-entry.js', import.meta.url), 'utf8');

  // Fact card & project home plain-Chinese labels
  assert.match(template, /for="factCardSubjectInput">品牌或产品名/);
  assert.match(template, /for="factCardPredicateInput">核对项（如官网、价格、认证）/);
  assert.match(template, /for="factCardValueInput">官方标准答案/);
  assert.match(template, /id="factAuditModuleTitle">② AI 回答事实核对与人工复核（按标准答案自动比对）<\/h3>/);
  assert.match(template, /id="factAuditRunButton"[^>]*>开始自动核对事实<\/button>/);
  assert.match(template, /不影响历史 AI 回答监测的统计对比口径/);
  assert.match(template, /id="factPenetrationModuleTitle">④ 品牌标准信息覆盖进度（官网 → 公开外链 → AI 回答）<\/h3>/);
  assert.match(template, /旧快照禁止覆写 · 一键转入内容翻新待办/);
  assert.match(template, /响应中断自动暂停阈值（条 · 防重复扣费）/);
  assert.doesNotMatch(template, /谓语\/属性|监测口径版本哈希|一键转入 GEO-03|未知结果熔断阈值/);

  // No internal GEO-0x ticket IDs in user-facing UI strings
  for (const [label, src] of [
    ['project-workspace.blade.php', template],
    ['geo-publication-checks.js', pubChecksScript.replace(/\/\*[\s\S]*?\*\//g, '')],
    ['geo-article-readiness.js', readinessScript.replace(/\/\*[\s\S]*?\*\//g, '')],
    ['geo-public-url-backfill.js', backfillScript.replace(/\/\*[\s\S]*?\*\//g, '')],
    ['geo-site-audit.js', siteAuditScript.replace(/\/\*[\s\S]*?\*\//g, '')],
  ]) {
    assert.doesNotMatch(src, /GEO-0[1-9]B?/, `${label} must not leak internal roadmap ticket codes into user-facing UI strings.`);
  }

  // Visibility & Knowledge Base plain-Chinese headings with rigorous secondary explanations intact
  assert.match(visibilityTemplate, /核心问题库历次监测对比（同口径概览）/);
  assert.match(visibilityTemplate, /仅对相同「问集版本 \+ 配置版本」汇总比较/);
  assert.match(visibilityTemplate, /id="sovStratumUnbrandedBtn"[^>]*>行业泛搜提问（不含品牌名）<\/button>/);
  assert.match(visibilityTemplate, /id="sovStratumBrandedBtn"[^>]*>点名品牌提问（含品牌名）<\/button>/);
  assert.match(entryScript, /上传产品文档或网页资料供 AI 写作查阅引用/);
  assert.doesNotMatch(entryScript, /管理 RAG 知识库与企业知识档案/);
}

// 9. Mobile topbar compaction prevents logo/menu overlap after adding #workspaceGuideButton
{
  const shellCss = readFileSync(new URL('../../public/geo-shell.css', import.meta.url), 'utf8');
  const mobileBlock = shellCss.match(/@media\s*\(max-width:\s*640px\)\s*\{([\s\S]*?)\n\}/);
  assert.ok(mobileBlock, 'geo-shell.css must define a consolidated @media (max-width: 640px) block.');
  assert.match(mobileBlock[1], /\.topbar-context\s*\{[^}]*flex:\s*0 0 auto/, 'Mobile topbar must prevent .topbar-context from shrinking under logo + menu.');
  assert.match(mobileBlock[1], /\.workspace-create\s*\{\s*display:\s*none;/, 'Mobile topbar must hide redundant create menu button below 640px to preserve the 128px brand logo.');
  assert.match(mobileBlock[1], /\.workspace-global-actions\s*\{[^}]*margin-left:\s*auto;\s*gap:\s*var\(--md-space-1\)/, 'Mobile topbar must right-align and compact .workspace-global-actions.');
  assert.match(mobileBlock[1], /\.workspace-guide-button\s*\{[^}]*height:\s*32px/, 'Mobile topbar must compact .workspace-guide-button.');
}

// 10. Sidebar alert wording and visibility cohort plain-Chinese labels (no raw English parentheticals)
{
  const visibilityScript = readFileSync(new URL('../../public/geo-visibility.js', import.meta.url), 'utf8');
  const visibilityTemplate = readFileSync(new URL('../../resources/views/visibility.blade.php', import.meta.url), 'utf8');
  assert.match(welcomeTemplate, /id="sidebarModelSetupAlert"[^>]*>未配模型<\/button>/, 'Sidebar model alert must explicitly state "未配模型".');
  for (const [label, src] of [
    ['visibility.blade.php', visibilityTemplate],
    ['geo-visibility.js', visibilityScript],
  ]) {
    for (const token of ['（unbranded）', '（branded）', '（branded / unbranded）', '（research）', '（comparison）', '（purchase）']) {
      assert.ok(!src.includes(token), `${label} must not expose raw English jargon ${token}.`);
    }
  }
}

console.log('Onboarding UX: 3-step guide, read-only model readiness, Magpie detection, Day-1 spotlight, progressive disclosure and persistent guide passed.');
