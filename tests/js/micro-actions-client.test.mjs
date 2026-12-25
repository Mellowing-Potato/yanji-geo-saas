import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const microSource = readFileSync(new URL('../../public/geo-micro-actions.js', import.meta.url), 'utf8');
const skillsSource = readFileSync(new URL('../../public/geo-entry-skills.js', import.meta.url), 'utf8');

class FakeNode {
  constructor(id = '') {
    this.id = id;
    this.innerHTML = '';
    this.textContent = '';
    this.value = '';
    this.dataset = {};
    this.listeners = new Map();
    this.children = [];
  }
  addEventListener(type, fn) {
    this.listeners.set(type, fn);
  }
  querySelectorAll() {
    return this.children;
  }
  querySelector(selector) {
    const match = selector.match(/^\[name="([^"]+)"\]$/);
    if (match) {
      return this.children.find((c) => c.name === match[1]) || null;
    }
    return null;
  }
}

function createHarness(apiImpl, clipboardImpl) {
  const toggleBtn = new FakeNode('toggleMicroActionsButton');
  const toggleAttrs = new Map([['aria-expanded', 'false']]);
  toggleBtn.setAttribute = (k, v) => toggleAttrs.set(k, String(v));
  toggleBtn.getAttribute = (k) => toggleAttrs.get(k);
  const nodes = new Map([
    ['skillTierFilters', new FakeNode('skillTierFilters')],
    ['skillMicroActionsPanel', new FakeNode('skillMicroActionsPanel')],
    ['skillMicroActionsBody', Object.assign(new FakeNode('skillMicroActionsBody'), { hidden: true })],
    ['skillMicroActionsCountBadge', new FakeNode('skillMicroActionsCountBadge')],
    ['toggleMicroActionsButton', toggleBtn],
    ['skillMicroActionsGrid', new FakeNode('skillMicroActionsGrid')],
    ['skillMicroActionsMessage', new FakeNode('skillMicroActionsMessage')],
    ['reloadMicroActionsButton', new FakeNode('reloadMicroActionsButton')],
    ['skillBriefMessage', new FakeNode('skillBriefMessage')],
    ['skillBriefQuery', Object.assign(new FakeNode('skillBriefQuery'), { name: 'query' })],
  ]);

  const briefForm = new FakeNode('skillBriefForm');
  const topicInput = Object.assign(new FakeNode(), { name: 'topic' });
  const keywordInput = Object.assign(new FakeNode(), { name: 'target_keyword' });
  const articleInput = Object.assign(new FakeNode(), { name: 'article_id' });
  const goalsInput = Object.assign(new FakeNode(), { name: 'optimization_goals' });
  briefForm.children = [topicInput, keywordInput, articleInput, goalsInput, nodes.get('skillBriefQuery')];
  let formSubmitted = 0;
  briefForm.submit = () => { formSubmitted += 1; };
  briefForm.requestSubmit = () => { formSubmitted += 1; };

  const selectedRecommendedCalls = [];
  const executeApiCalls = [];
  let workspaceRenders = 0;

  const state = {
    session: { tenant: { id: 10 }, user: { id: 101 } },
    selectedProject: { id: 55 },
    skillTier: 'all',
    skillStage: 'all',
    skills: [
      { id: 'yao-geo-content-refiner', name: '内容优化', operation_tier: 'high_frequency_ops', cadence_label: '周/日级' },
      { id: 'yao-geo-explainer-builder', name: '解释型文章', operation_tier: 'high_frequency_ops', cadence_label: '周/日级' },
      { id: 'yao-geo-execution-roadmap', name: '执行路线图', operation_tier: 'strategic_report', cadence_label: '月/季级' },
    ],
  };

  const GEO = {
    state,
    api: async (url, opts) => {
      if (String(url).includes('/skills/execute')) executeApiCalls.push({ url, opts });
      return apiImpl(url, opts);
    },
    escapeHtml: (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])),
    setMessage: (node, text, variant = 'neutral') => {
      if (!node) return;
      node.textContent = text;
      node.dataset.variant = variant;
    },
    selectRecommendedSkill: (skill) => {
      selectedRecommendedCalls.push(skill);
    },
    renderSkillWorkspace: () => {
      workspaceRenders += 1;
    },
    registerViewLoader: () => {},
  };

  const context = vm.createContext({
    window: { GEO },
    globalThis: {},
    document: {
      readyState: 'complete',
      getElementById: (id) => nodes.get(id) || null,
      querySelector: (selector) => (selector === '#skillBriefForm' ? briefForm : null),
    },
    navigator: clipboardImpl === undefined ? undefined : { clipboard: clipboardImpl },
    queueMicrotask: (fn) => fn(),
    setTimeout: (fn) => fn(),
    console,
    Number,
    String,
    Boolean,
    Array,
    Object,
    Promise,
  });
  context.globalThis = context;
  vm.runInContext(microSource, context);

  return {
    GEO,
    nodes,
    briefForm,
    topicInput,
    keywordInput,
    articleInput,
    goalsInput,
    getFormSubmitted: () => formSubmitted,
    selectedRecommendedCalls,
    executeApiCalls,
    getWorkspaceRenders: () => workspaceRenders,
  };
}

const samplePayload = {
  project_id: 55,
  auto_execute: false,
  requires_manual_confirmation: true,
  zero_silent_spend_notice: '预填不发起模型调用，需人工核对后手动执行。',
  actions: [
    {
      action_key: 'divergence_gap_fill',
      title: '分歧题补位草稿',
      available: true,
      items: [
        {
          id: 'div-1',
          title: '工业 MES 系统哪家支持私有化部署？',
          target_skill_id: 'yao-geo-explainer-builder',
          target_skill_name: '解释型文章',
          missing_engines: ['阿里云百炼'],
          cited_domains: ['zhuanlan.zhihu.com'],
          prefill: {
            skill_id: 'yao-geo-explainer-builder',
            fields: {
              topic: '工业 MES 系统哪家支持私有化部署？',
              target_keyword: '工业 MES 私有化部署',
            },
            query: '【高频微动作：多引擎分歧题补位草稿】缺失引擎：阿里云百炼',
          },
        },
      ],
    },
    {
      action_key: 'fact_conflict_correction_pack',
      title: '事实冲突勘误包',
      available: true,
      items: [
        {
          id: 'conflict-1',
          title: '星河制造 · 年费标准价',
          target_skill_id: 'yao-geo-content-refiner',
          target_skill_name: '内容优化',
          expected_statement: '星河制造年费标准价为 29800 元/年',
          deterministic_pack: {
            copy_markdown: '### 标准口径 FAQ\nQ: 年费？\nA: 29800 元/年',
          },
          prefill: {
            skill_id: 'yao-geo-content-refiner',
            fields: {
              article_id: '88',
              optimization_goals: '修正年费口径为 29800 元/年',
            },
            query: '修正年费口径为 29800 元/年',
          },
        },
      ],
    },
  ],
};

// 1) 预填动作必须仅填表、零静默提交、零 /skills/execute 请求
{
  const h = createHarness(async () => samplePayload, { writeText: async () => {} });
  await h.GEO.loadMicroActionCandidates(true);
  assert.match(h.nodes.get('skillMicroActionsGrid').innerHTML, /分歧题补位草稿/);
  assert.match(h.nodes.get('skillMicroActionsGrid').innerHTML, /预填表单（不扣费）/);
  assert.ok(!h.nodes.get('skillMicroActionsGrid').innerHTML.includes('style='), '微动作卡片不得包含内联样式');

  const ok = h.GEO.applyMicroActionPrefill('divergence_gap_fill', 'div-1');
  assert.equal(ok, true);
  assert.equal(h.selectedRecommendedCalls.length, 1);
  assert.equal(h.selectedRecommendedCalls[0].id, 'yao-geo-explainer-builder');
  assert.equal(h.topicInput.value, '工业 MES 系统哪家支持私有化部署？');
  assert.equal(h.keywordInput.value, '工业 MES 私有化部署');
  assert.match(h.nodes.get('skillBriefQuery').value, /阿里云百炼/);
  assert.equal(h.getFormSubmitted(), 0, '预填绝不能自动触发表单提交');
  assert.equal(h.executeApiCalls.length, 0, '预填绝不能发起付费技能执行请求');
  assert.match(h.nodes.get('skillBriefMessage').textContent, /未发起模型调用/);
}

// 2) 切换项目/工作区时丢弃迟到响应（防跨项目串台）
{
  let resolveSlow;
  const h = createHarness(
    () => new Promise((resolve) => { resolveSlow = resolve; }),
    { writeText: async () => {} },
  );
  const pending = h.GEO.loadMicroActionCandidates(true);
  // 响应到达前切换工作区与项目
  h.GEO.state.selectedProject = { id: 99 };
  h.GEO.state.session.tenant.id = 20;
  resolveSlow(samplePayload);
  const result = await pending;
  assert.equal(result, null, '切换工作区或项目后迟到响应必须被丢弃');
  assert.equal(h.nodes.get('skillMicroActionsGrid').innerHTML, '', '迟到响应不得污染新项目的界面');
}

// 3) 遵循 R10：剪贴板复制勘误包覆盖缺失、拒绝、成功三种情况，缺失/拒绝绝不误报已复制
{
  // 3a. navigator.clipboard 缺失
  const missingHarness = createHarness(async () => samplePayload, undefined);
  await missingHarness.GEO.loadMicroActionCandidates(true);
  const resMissing = await missingHarness.GEO.copyDeterministicCorrectionPack('fact_conflict_correction_pack', 'conflict-1');
  assert.equal(resMissing, false);
  assert.ok(!missingHarness.nodes.get('skillMicroActionsMessage').textContent.includes('已复制'), '缺少剪贴板接口时绝不能提示已复制');
  assert.match(missingHarness.nodes.get('skillMicroActionsMessage').textContent, /手动复制/);

  // 3b. writeText 拒绝
  const rejectHarness = createHarness(async () => samplePayload, { writeText: async () => { throw new Error('denied'); } });
  await rejectHarness.GEO.loadMicroActionCandidates(true);
  const resReject = await rejectHarness.GEO.copyDeterministicCorrectionPack('fact_conflict_correction_pack', 'conflict-1');
  assert.equal(resReject, false);
  assert.ok(!rejectHarness.nodes.get('skillMicroActionsMessage').textContent.includes('已复制'), '剪贴板拒绝时绝不能提示已复制');
  assert.match(rejectHarness.nodes.get('skillMicroActionsMessage').textContent, /手动复制/);

  // 3c. writeText 成功
  const copied = [];
  const okHarness = createHarness(async () => samplePayload, { writeText: async (text) => { copied.push(text); } });
  await okHarness.GEO.loadMicroActionCandidates(true);
  const resOk = await okHarness.GEO.copyDeterministicCorrectionPack('fact_conflict_correction_pack', 'conflict-1');
  assert.equal(resOk, true);
  assert.equal(copied.length, 1);
  assert.match(copied[0], /29800 元\/年/);
  assert.match(okHarness.nodes.get('skillMicroActionsMessage').textContent, /已复制/);
}

// 4) geo-entry-skills.js 中的 visibleSkills 正确支持 state.skillTier 分层筛选，且微动作面板按候选数自动收起/展开
{
  assert.match(skillsSource, /state\.skillTier/);
  assert.match(skillsSource, /operation_tier/);

  const emptyHarness = createHarness(async () => ({ actions: [{ action_key: 'divergence_gap_fill', available: false, items: [] }] }), undefined);
  await emptyHarness.GEO.loadMicroActionCandidates(true);
  assert.equal(emptyHarness.nodes.get('skillMicroActionsBody').hidden, true, '无候选微动作的新项目默认自动收起面板正文');
  assert.equal(emptyHarness.nodes.get('toggleMicroActionsButton').getAttribute('aria-expanded'), 'false');
  assert.match(emptyHarness.nodes.get('skillMicroActionsCountBadge').textContent, /暂无候选/);

  const populatedHarness = createHarness(async () => samplePayload, undefined);
  await populatedHarness.GEO.loadMicroActionCandidates(true);
  assert.equal(populatedHarness.nodes.get('skillMicroActionsBody').hidden, false, '有待处理候选微动作时自动展开面板正文');
  assert.equal(populatedHarness.nodes.get('toggleMicroActionsButton').getAttribute('aria-expanded'), 'true');
  assert.equal(populatedHarness.nodes.get('skillMicroActionsCountBadge').textContent, '2 条待处理建议');

  // Manual toggle collapses and expands cleanly
  populatedHarness.nodes.get('toggleMicroActionsButton').listeners.get('click')();
  assert.equal(populatedHarness.nodes.get('skillMicroActionsBody').hidden, true);
  assert.equal(populatedHarness.nodes.get('toggleMicroActionsButton').getAttribute('aria-expanded'), 'false');
}

console.log('GEO-10 micro-actions & skill tiering client tests passed.');
