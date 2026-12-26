import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const welcomeBlade = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const uxScript = readFileSync(new URL('../../public/geo-workbench-ux.js', import.meta.url), 'utf8');
const skillsScript = readFileSync(new URL('../../public/geo-entry-skills.js', import.meta.url), 'utf8');

function escapeHtml(val) {
  return String(val ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;');
}

class FakeNode {
  constructor(tag = 'div', id = '') {
    this.tagName = tag.toUpperCase();
    this.id = id;
    this.className = '';
    this.textContent = '';
    this.placeholder = '';
    this.value = '';
    this.open = false;
    this.type = '';
    this.dataset = {};
    this._children = [];
    this.parentNode = null;
    this.listeners = new Map();
    this.classList = {
      contains: (cls) => this.className.split(/\s+/).includes(cls),
    };
  }
  get children() { return this._children; }
  get firstChild() { return this._children[0] || null; }
  replaceChildren(...nodes) {
    for (const old of this._children) old.parentNode = null;
    this._children = [];
    for (const n of nodes) this.appendChild(n);
  }
  appendChild(child) {
    if (child.parentNode) {
      const idx = child.parentNode._children.indexOf(child);
      if (idx >= 0) child.parentNode._children.splice(idx, 1);
    }
    child.parentNode = this;
    this._children.push(child);
    return child;
  }
  append(...nodes) { for (const n of nodes) this.appendChild(n); }
  prepend(node) {
    node.parentNode = this;
    this._children.unshift(node);
  }
  insertBefore(node, ref) {
    node.parentNode = this;
    const idx = this._children.indexOf(ref);
    if (idx < 0) this._children.push(node);
    else this._children.splice(idx, 0, node);
  }
  remove() {
    if (!this.parentNode) return;
    const idx = this.parentNode._children.indexOf(this);
    if (idx >= 0) this.parentNode._children.splice(idx, 1);
    this.parentNode = null;
  }
  addEventListener(type, fn) { this.listeners.set(type, fn); }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  querySelectorAll(sel) {
    const out = [];
    const walk = (node) => {
      for (const ch of node.children) {
        if (matches(ch, sel)) out.push(ch);
        walk(ch);
      }
    };
    walk(this);
    return out;
  }
}

function matches(node, sel) {
  for (const part of sel.split(',').map((s) => s.trim())) {
    if (part.startsWith('#') && node.id === part.slice(1)) return true;
    if (part.startsWith('.') && node.classList.contains(part.slice(1))) return true;
    if (part === '[required]' && node.required) return true;
    if (part === '[name="seed_keywords"]' && node.name === 'seed_keywords') return true;
    if (part === '[name="article_id"]' && node.name === 'article_id') return true;
    if (part === '[data-article-id-picker]' && node.dataset?.articleIdPicker === '1') return true;
    if (part.toUpperCase() === node.tagName) return true;
    if (part === '.stage-times dd' && node.tagName === 'DD') return true;
    if (part === '.stage-times dt' && node.tagName === 'DT') return true;
  }
  return false;
}

function createHarness() {
  const drawerBody = new FakeNode('div', 'projectStageDrawerBody');
  const times = new FakeNode('dl');
  times.className = 'stage-times';
  const dt1 = Object.assign(new FakeNode('dt'), { textContent: '开始时间' });
  const dd1 = Object.assign(new FakeNode('dd'), { textContent: '2026/12/07 14:41:57' });
  const dt2 = Object.assign(new FakeNode('dt'), { textContent: '完成时间' });
  const dd2 = Object.assign(new FakeNode('dd'), { textContent: '尚无记录' });
  times.append(dt1, dd1, dt2, dd2);
  drawerBody.appendChild(times);

  const form = new FakeNode('form', 'skillBriefForm');
  const reqLabel = new FakeNode('label');
  reqLabel.textContent = '业务领域（必填）';
  const reqInput = Object.assign(new FakeNode('input'), { required: true, value: '医学科研工具' });
  reqLabel.appendChild(reqInput);

  const seedLabel = new FakeNode('label');
  seedLabel.textContent = '种子关键词（可选）';
  const seedInput = Object.assign(new FakeNode('textarea'), { name: 'seed_keywords', placeholder: '每行一个关键词' });
  seedLabel.appendChild(seedInput);

  const queryLabel = new FakeNode('label');
  queryLabel.textContent = '补充说明（可选）';
  const queryInput = Object.assign(new FakeNode('textarea', 'skillBriefQuery'), { placeholder: '补充背景、偏好或执行要求' });
  queryLabel.appendChild(queryInput);

  const actions = new FakeNode('div');
  actions.className = 'form-actions';
  form.append(reqLabel, seedLabel, queryLabel, actions);

  const nodes = {
    projectStageDrawerBody: drawerBody,
    skillBriefForm: form,
    skillBriefQuery: queryInput,
    skillQuickIntentMinerButton: new FakeNode('button', 'skillQuickIntentMinerButton'),
  };
  const GEO = {
    state: { selectedProject: { id: 1 } },
    escapeHtml,
    async api() { return []; },
  };
  const document = {
    getElementById: (id) => nodes[id] || null,
    createElement: (tag) => new FakeNode(tag),
  };
  vm.runInNewContext(uxScript, { window: { GEO }, document, Date, Array, Number, String });
  return { GEO, state: GEO.state, nodes, drawerBody, form, dt2, dd2, seedInput, queryInput };
}

test('welcome.blade.php loads versioned geo-workbench-ux.js', () => {
  assert.match(welcomeBlade, /\/geo-workbench-ux\.js\?v=\{\{\s*\\App\\Support\\PublicAssetVersion::for\('geo-workbench-ux\.js'\)\s*\}\}/);
});

test('renderMarkdownReportHtml renders GFM tables, headings, lists and blocks XSS', () => {
  const { GEO } = createHarness();
  const md = [
    '# 意图挖掘报告',
    '',
    '| 关键词 | 意图 | 备注 |',
    '| --- | --- | --- |',
    '| **医学AI** | 选型 | <script>alert(1)</script> |',
    '',
    '- 要点一',
    '- 要点二',
  ].join('\n');
  const html = GEO.renderMarkdownReportHtml(md);
  assert.match(html, /<h2 class="report-md-h1">意图挖掘报告<\/h2>/);
  assert.match(html, /<table class="report-table"><thead><tr><th>关键词<\/th><th>意图<\/th><th>备注<\/th><\/tr><\/thead>/);
  assert.match(html, /<td><strong>医学AI<\/strong><\/td>/);
  assert.match(html, /&lt;script&gt;alert\(1\)&lt;\/script&gt;/);
  assert.doesNotMatch(html, /<script>/);
  assert.match(html, /<ul class="report-md-list"><li>要点一<\/li><li>要点二<\/li><\/ul>/);
});

test('stage drawer renders completed stage reports and replaces empty completed_at with latest output time', () => {
  const { GEO, drawerBody, dt2, dd2 } = createHarness();
  GEO.enhanceStageDrawerWithResults(0, [{
    stage_index: 0,
    completed_at: null,
    latest_execution_at: '2026-12-07T06:43:18.000Z',
    recent_results: [{
      execution_id: 2,
      skill_id: 'yao-geo-intent-miner',
      skill_name: '意图挖掘',
      article_id: 1,
      title: '品牌 AI 搜索意图挖掘分析',
      completed_at: '2026-12-07T06:43:18.000Z',
    }],
  }]);

  assert.equal(dt2.textContent, '最近产出时间');
  assert.notEqual(dd2.textContent, '尚无记录');
  const btn = drawerBody.querySelector('button');
  assert.ok(btn, 'Stage drawer must render a button to open the completed report.');
  assert.equal(btn.dataset.stageOpenResult, '1');
});

test('enhanceSkillBriefForm adds reassurance tip, improves placeholders, and collapses empty optional inputs', () => {
  const { form, seedInput, queryInput } = createHarness();
  const tip = form.querySelector('.skill-beginner-tip');
  assert.ok(tip);
  assert.match(tip.textContent, /选填项全部留空即可直接点/);
  assert.notEqual(seedInput.placeholder, '每行一个关键词');
  assert.notEqual(queryInput.placeholder, '补充背景、偏好或执行要求');
  const details = form.querySelector('.skill-optional-details');
  assert.ok(details, 'Optional inputs must be wrapped in collapsible details.');
  assert.equal(details.open, false, 'Empty optional inputs start collapsed.');
});

test('running skill with prepared checkpoint shows normal progress instead of alarming pending-verification warning', () => {
  const fnMatch = skillsScript.match(/function skillExecutionBillingLine\(execution\)\s*\{[\s\S]*?\n  \}/);
  assert.ok(fnMatch);
  const billingLine = new Function(
    'escapeHtml', 'formatNumber', 'isExecutionInFlight',
    `${fnMatch[0]}; return skillExecutionBillingLine;`,
  )(escapeHtml, (n) => String(n || 0), (s) => ['pending', 'running'].includes(String(s || '').toLowerCase()));

  const runningText = billingLine({
    status: 'running',
    token_usage: 0,
    billing: { model_call_count: 0, recovery_stage: 'model_attempt_prepared' },
  });
  assert.match(runningText, /模型正在思考并生成结果/);
  assert.doesNotMatch(runningText, /原模型请求待核验/);
  assert.doesNotMatch(runningText, /已记录 0 次模型调用/);
  assert.doesNotMatch(runningText, /0 tokens/);

  const runningNoStageZero = billingLine({
    status: 'running',
    token_usage: 0,
    billing: { model_call_count: 0, recovery_stage: '' },
  });
  assert.equal(runningNoStageZero, '');

  const runningWithCalls = billingLine({
    status: 'running',
    token_usage: 1200,
    billing: { model_call_count: 1, recovery_stage: 'model_attempt_prepared' },
  });
  assert.match(runningWithCalls, /已记录 1 次模型调用 · 1200 tokens/);

  const unknownText = billingLine({
    status: 'failed',
    token_usage: 0,
    billing: { model_call_count: 1, recovery_stage: 'model_attempt_unknown' },
  });
  assert.match(unknownText, /原模型请求待核验/);
  assert.match(unknownText, /已记录 1 次模型调用/);

  assert.match(skillsScript, /core_answer_80_to_120_chars:\s*"首段核心回答不在 80-120 字范围内"/);
});

test('localizeExecutionError translates legacy English skill fallback strings and wires into geo-entry-skills.js', () => {
  const { GEO } = createHarness();
  assert.equal(
    GEO.localizeExecutionError('Skill execution failed. Please review the brief and try again.'),
    '技能执行未完成，请核对输入信息与模型连接状态后重试。',
  );
  assert.equal(
    GEO.localizeExecutionError('Skill execution failed. Please try again or contact support.'),
    '技能执行未完成，请核对输入信息与模型连接状态后重试。',
  );
  assert.equal(GEO.localizeExecutionError('报告已经生成，但尚未达到正式交付标准。'), '报告已经生成，但尚未达到正式交付标准。');
  const harmonized = GEO.localizeExecutionError('结果未知，可手动重新执行', { status: 'billing_pending' });
  assert.match(harmonized, /系统未自动重发/);
  assert.match(harmonized, /核对供应商后台或「用量明细」/);
  assert.match(skillsScript, /GEO\.localizeExecutionError\(execution\.error_message,\s*execution\)/);
  assert.match(skillsScript, /<div class="md-alert md-alert--\$\{alertVariant\}"><div class="md-alert-body">\$\{alertBody\}<\/div><\/div>/);
});

test('syncProjectHomeFactMetric shows universal C-position fact/conflict KPI and drops stale project updates', () => {
  const { GEO, nodes, state } = createHarness();
  const link = { hidden: true };
  const val = { textContent: '' };
  const delta = { textContent: '' };
  nodes.projectHomeFactConflictsLink = link;
  nodes.projectHomeFactConflictsValue = val;
  nodes.projectHomeFactConflictsDelta = delta;

  state.selectedProject = { id: 12, name: '当前项目' };
  assert.equal(GEO.syncProjectHomeFactMetric(12, { activeFacts: 6, pendingConflicts: 2, activeBriefs: 1 }), true);
  assert.equal(link.hidden, false);
  assert.equal(val.textContent, '2 条待审');
  assert.equal(delta.textContent, '有效事实卡 6 张 · 纠偏单 1 份');

  // Stale project update must be rejected.
  assert.equal(GEO.syncProjectHomeFactMetric(99, { activeFacts: 1, pendingConflicts: 9 }), false);
  assert.equal(val.textContent, '2 条待审');

  // Reset on project switch hides until fresh data arrives.
  GEO.resetProjectHomeFactMetric({ id: 13 });
  assert.equal(link.hidden, true);
});

test('portable desktop mode hides multi-tenant platformAdminSection while server platform_admin keeps it', () => {
  const entrySrc = readFileSync(new URL('../../public/geo-entry.js', import.meta.url), 'utf8');
  const navSrc = readFileSync(new URL('../../public/geo-page-navigation.js', import.meta.url), 'utf8');
  const sidebarBlade = readFileSync(new URL('../../resources/views/partials/tenant-workspace-sidebar.blade.php', import.meta.url), 'utf8');
  assert.match(entrySrc, /const showPlatformAdmin = payload\?\.user\?\.role === "platform_admin" && config\.desktopMode !== true;/);
  assert.match(navSrc, /var showPlatformAdmin = user\.role === 'platform_admin' && sidebar\.dataset\.desktopMode !== 'true';/);
  assert.match(sidebarBlade, /data-desktop-mode=/);
});

test('clicking anywhere on date or datetime-local inputs invokes showPicker safely across workbench pages', () => {
  const navSrc = readFileSync(new URL('../../public/geo-page-navigation.js', import.meta.url), 'utf8');
  const listeners = new Map();
  const doc = {
    getElementById: () => null,
    querySelectorAll: () => [],
    addEventListener(type, fn) { listeners.set(type, fn); },
  };
  vm.runInNewContext(navSrc, {
    document: doc,
    window: { location: { search: '', pathname: '/manual-publish', origin: 'http://127.0.0.1:8010' }, addEventListener() {} },
    localStorage: { getItem: () => null, setItem() {} },
    URLSearchParams,
    Number,
    String,
    JSON,
  });
  const onClick = listeners.get('click');
  assert.equal(typeof onClick, 'function', 'geo-page-navigation.js must register a delegated click listener for date pickers');

  let datetimeOpened = 0;
  onClick({ target: { tagName: 'INPUT', type: 'datetime-local', disabled: false, readOnly: false, showPicker() { datetimeOpened++; } } });
  assert.equal(datetimeOpened, 1);

  let dateOpened = 0;
  onClick({ target: { tagName: 'INPUT', type: 'date', disabled: false, readOnly: false, showPicker() { dateOpened++; } } });
  assert.equal(dateOpened, 1);

  let textOpened = 0;
  onClick({ target: { tagName: 'INPUT', type: 'text', disabled: false, readOnly: false, showPicker() { textOpened++; } } });
  assert.equal(textOpened, 0);

  let disabledOpened = 0;
  onClick({ target: { tagName: 'INPUT', type: 'datetime-local', disabled: true, readOnly: false, showPicker() { disabledOpened++; } } });
  onClick({ target: { tagName: 'INPUT', type: 'date', disabled: false, readOnly: true, showPicker() { disabledOpened++; } } });
  assert.equal(disabledOpened, 0);

  // Unsupported browser (missing showPicker) or NotAllowedError must not throw.
  assert.doesNotThrow(() => {
    onClick({ target: { tagName: 'INPUT', type: 'datetime-local', disabled: false, readOnly: false } });
    onClick({ target: { tagName: 'INPUT', type: 'datetime-local', disabled: false, readOnly: false, showPicker() { throw new Error('NotAllowedError'); } } });
  });
});

test('desktop single-user mode upgrades article submit button to one-click finalize while multi-user mode keeps two-step review', async () => {
  const submitBtn = Object.assign(new FakeNode('button'), { textContent: '提交审核', dataset: { action: 'submit', id: '42' } });
  const rows = new FakeNode('tbody', 'clRows');
  rows.appendChild(submitBtn);
  const apiCalls = [];
  const toasts = [];
  let reloaded = 0;

  const makeCtx = (desktopMode) => {
    const GEO = {
      state: { selectedProject: { id: 1 }, clDrawerArticle: null },
      config: { desktopMode },
      escapeHtml,
      clToast(msg, variant) { toasts.push({ msg, variant }); },
      async loadContentLibrary() { reloaded++; },
      async api(path, opts) {
        apiCalls.push({ path, method: opts?.method || 'GET' });
        return { data: { id: 42, status: path.endsWith('/approve') ? 'approved' : 'pending' } };
      },
    };
    const btn = Object.assign(new FakeNode('button'), { textContent: '提交审核', dataset: { action: 'submit', id: '42' } });
    const tbody = new FakeNode('tbody', 'clRows');
    tbody.appendChild(btn);
    const doc = {
      getElementById: (id) => (id === 'clRows' ? tbody : null),
      createElement: (tag) => new FakeNode(tag),
    };
    vm.runInNewContext(uxScript, {
      window: { GEO, GEO_ENTRY_CONFIG: { desktopMode } },
      document: doc,
      Date, Array, Number, String, Set, Promise,
    });
    return { GEO, btn, tbody };
  };

  // Multi-user server mode must NOT alter submit-review button
  const serverCtx = makeCtx(false);
  serverCtx.GEO.enhanceDesktopArticleActions(serverCtx.tbody);
  assert.equal(serverCtx.btn.textContent, '提交审核');
  assert.equal(serverCtx.btn.dataset.desktopFinalize, undefined);

  // Portable desktop single-user mode upgrades button to 确认定稿 and chains submit-review -> approve
  const desktopCtx = makeCtx(true);
  desktopCtx.GEO.enhanceDesktopArticleActions(desktopCtx.tbody);
  assert.equal(desktopCtx.btn.textContent, '确认定稿');
  assert.equal(desktopCtx.btn.dataset.desktopFinalize, '1');

  await desktopCtx.GEO.finalizeDesktopArticle('42', desktopCtx.btn);
  assert.deepEqual(apiCalls, [
    { path: '/api/v1/articles/42/submit-review', method: 'POST' },
    { path: '/api/v1/articles/42/approve', method: 'POST' },
  ]);
  assert.equal(reloaded, 1);
  assert.ok(toasts.some((t) => t.variant === 'success' && /确认定稿/.test(t.msg)));
});

test('desktop MutationObserver on #clRows settles without infinite loop and preserves in-flight 定稿中… label', async () => {
  const MAX_DELIVERIES = 20;
  let deliveries = 0;
  const observers = [];

  class ReactiveNode {
    constructor(tagName, id = '') {
      this.tagName = String(tagName || 'DIV').toUpperCase();
      this.id = id;
      this.className = '';
      this.dataset = {};
      this.children = [];
      this.parentNode = null;
      this.listeners = {};
      this._textContent = '';
      this._title = '';
      this.disabled = false;
    }

    get textContent() {
      return this._textContent;
    }

    set textContent(val) {
      this._textContent = String(val ?? '');
      // Match real Chrome DOM: every textContent assignment replaces the child Text node
      // and fires a childList MutationRecord even when the string is unchanged.
      notifyMutate({ type: 'childList', target: this, addedNodes: [], removedNodes: [] });
    }

    get title() {
      return this._title;
    }

    set title(val) {
      this._title = String(val ?? '');
    }

    appendChild(child) {
      child.parentNode = this;
      this.children.push(child);
      notifyMutate({ type: 'childList', target: this, addedNodes: [child], removedNodes: [] });
      return child;
    }

    querySelectorAll(sel) {
      const out = [];
      const walk = (node) => {
        for (const c of node.children) {
          if (sel === 'button' && c.tagName === 'BUTTON') out.push(c);
          walk(c);
        }
      };
      walk(this);
      return out;
    }

    addEventListener(type, fn, opts) {
      (this.listeners[type] ||= []).push({ fn, opts });
    }
  }

  function notifyMutate(record) {
    for (const obs of observers) {
      for (const reg of obs.targets) {
        const isSelf = reg.target === record.target;
        let isDesc = false;
        if (!isSelf && reg.options.subtree) {
          let cur = record.target?.parentNode || null;
          while (cur) {
            if (cur === reg.target) { isDesc = true; break; }
            cur = cur.parentNode || null;
          }
        }
        if ((isSelf || isDesc) && record.type === 'childList' && reg.options.childList) {
          obs.enqueue(record);
          break;
        }
      }
    }
  }

  class MockMutationObserver {
    constructor(cb) {
      this.cb = cb;
      this.targets = [];
      this.records = [];
      this.scheduled = false;
      observers.push(this);
    }

    observe(target, options = {}) {
      if (target) this.targets.push({ target, options });
    }

    disconnect() {
      this.targets = [];
      this.records = [];
    }

    enqueue(rec) {
      this.records.push(rec);
      if (this.scheduled) return;
      this.scheduled = true;
      queueMicrotask(() => {
        this.scheduled = false;
        if (!this.records.length) return;
        deliveries += 1;
        if (deliveries > MAX_DELIVERIES) {
          this.records = [];
          return;
        }
        const batch = this.records.splice(0, this.records.length);
        this.cb(batch, this);
      });
    }
  }

  const rows = new ReactiveNode('tbody', 'clRows');
  let releaseSubmit;
  const submitGate = new Promise((resolve) => { releaseSubmit = resolve; });
  const GEO = {
    state: { selectedProject: { id: 1 }, clDrawerArticle: null },
    config: { desktopMode: true },
    escapeHtml,
    clToast() {},
    async loadContentLibrary() {},
    async api(path) {
      if (path.endsWith('/submit-review')) {
        await submitGate;
        return { data: { id: 7, status: 'pending' } };
      }
      return { data: { id: 7, status: 'approved' } };
    },
  };

  vm.runInNewContext(uxScript, {
    window: { GEO, GEO_ENTRY_CONFIG: { desktopMode: true } },
    document: {
      getElementById: (id) => (id === 'clRows' ? rows : null),
      createElement: (tag) => new ReactiveNode(tag),
    },
    MutationObserver: MockMutationObserver,
    queueMicrotask,
    Date, Array, Number, String, Set, Promise,
  });

  const submitBtn = new ReactiveNode('button');
  submitBtn.dataset = { action: 'submit', id: '7' };
  submitBtn.textContent = '提交审核';
  rows.appendChild(submitBtn);

  await new Promise((r) => setTimeout(r, 25));
  assert.ok(deliveries <= 2, `MutationObserver on #clRows must settle without infinite loop (got ${deliveries} deliveries)`);
  assert.equal(submitBtn.textContent, '确认定稿');
  assert.equal(submitBtn.dataset.desktopFinalize, '1');

  const deliveriesBeforeFinalize = deliveries;
  const pendingFinalize = GEO.finalizeDesktopArticle('7', submitBtn);
  await new Promise((r) => setTimeout(r, 20));
  assert.equal(submitBtn.textContent, '定稿中…', 'in-flight finalize button label must not be overwritten back to 确认定稿');
  assert.ok(deliveries - deliveriesBeforeFinalize <= 2, 'finalize state update must not loop observer');

  releaseSubmit();
  await pendingFinalize;
});

test('quality-gate blocked execution offers non-charging concise-retry prefill and save-as-editable-draft recovery', async () => {
  const { GEO, form, queryInput } = createHarness();
  const apiCalls = [];
  const messages = [];
  let openedView = null;
  GEO.api = async (path, opts) => {
    apiCalls.push({ path, method: opts?.method || 'GET', body: opts?.body ? JSON.parse(opts.body) : null });
    return { data: { id: 309, status: 'draft' } };
  };
  GEO.setMessage = (_el, text, variant) => { messages.push({ text, variant }); };
  GEO.clToast = (text, variant) => { messages.push({ text, variant }); };
  GEO.openWorkspaceView = (view) => { openedView = view; };
  GEO.elements = { skillMessage: new FakeNode('p', 'skillMessage') };
  GEO.skillExecutionText = (exec) => exec.result_text || '';

  const container = new FakeNode('div', 'skillExecutionResult');
  const nextCard = Object.assign(new FakeNode('div'), { className: 'skill-next-card' });
  const actionsRow = Object.assign(new FakeNode('div'), { className: 'skill-next-actions' });
  // Simulate real browser NodeList (iterable, has length, does NOT have Array.prototype.some)
  const rawQueryAll = actionsRow.querySelectorAll.bind(actionsRow);
  actionsRow.querySelectorAll = (sel) => {
    const items = rawQueryAll(sel);
    return {
      length: items.length,
      [Symbol.iterator]: function* () { yield* items; },
    };
  };
  nextCard.appendChild(actionsRow);
  container.appendChild(nextCard);

  const execution = {
    id: 501,
    project_id: 1,
    skill_id: 'yao-geo-explainer-builder',
    skill_name: '解释型文章',
    status: 'failed',
    article_id: null,
    result_text: '# 开源 GEO 工作台实战指南\n\n这是超过 4000 字的草稿正文。',
    quality_report: {
      passed: false,
      checks: [
        { name: 'publishable_article_2000_to_4000_chars', passed: false },
        { name: 'core_answer_80_to_120_chars', passed: false },
      ],
    },
  };

  assert.equal(typeof GEO.enhanceQualityBlockedResult, 'function');
  GEO.enhanceQualityBlockedResult(execution, container);

  const buttons = [...actionsRow.querySelectorAll('button')];
  const prefillBtn = buttons.find((b) => b.dataset.qualityRecovery === 'prefill');
  const saveDraftBtn = buttons.find((b) => b.dataset.qualityRecovery === 'save-draft');
  assert.ok(prefillBtn, 'Must render concise-retry prefill button');
  assert.ok(saveDraftBtn, 'Must render save-as-draft button for article skill with text');

  // 1. Clicking prefill must expand optional details, prefill #skillBriefQuery, and make ZERO network calls
  queryInput.value = '保留我原来的补充';
  prefillBtn.listeners.get('click')?.();
  assert.equal(apiCalls.length, 0, 'Prefill must never auto-submit or spend credits');
  const details = form.querySelector('.skill-optional-details');
  assert.equal(details.open, true);
  assert.match(queryInput.value, /保留我原来的补充/);
  assert.match(queryInput.value, /2200–3500 字/);
  assert.match(queryInput.value, /80–120 字/);

  // 2. Clicking save-as-draft saves strictly as draft (never approved/published)
  await saveDraftBtn.listeners.get('click')?.();
  assert.equal(apiCalls.length, 1);
  assert.equal(apiCalls[0].path, '/api/v1/articles');
  assert.equal(apiCalls[0].method, 'POST');
  assert.equal(apiCalls[0].body.status, 'draft');
  assert.equal(apiCalls[0].body.content_type, 'explainer');
  assert.equal(apiCalls[0].body.title, '开源 GEO 工作台实战指南');

  // Clicking the upgraded button opens content-library
  await saveDraftBtn.listeners.get('click')?.();
  assert.equal(openedView, 'content-library');

  // Passed or billing_pending executions must NOT receive recovery buttons
  const cleanActions = Object.assign(new FakeNode('div'), { className: 'skill-next-actions' });
  const cleanCard = Object.assign(new FakeNode('div'), { className: 'skill-next-card' });
  cleanCard.appendChild(cleanActions);
  const cleanBox = new FakeNode('div', 'skillExecutionResult');
  cleanBox.appendChild(cleanCard);
  GEO.enhanceQualityBlockedResult({ ...execution, quality_report: { passed: true } }, cleanBox);
  GEO.enhanceQualityBlockedResult({ ...execution, status: 'billing_pending' }, cleanBox);
  assert.equal(cleanActions.querySelectorAll('button').length, 0);
});

test('beginner quick intent-miner start shortcut cold-loads skills and routes to yao-geo-intent-miner', async () => {
  const { GEO, nodes, state } = createHarness();
  state.session = { tenant: { id: 1 } };
  state.selectedProject = { id: 7 };
  state.skills = [];
  let loaded = 0;
  const picked = [];
  GEO.loadSkills = async () => {
    loaded += 1;
    state.skills = [{ id: 'yao-geo-intent-miner', name: '意图挖掘' }];
  };
  GEO.selectRecommendedSkill = (skill) => { picked.push(skill.id); };

  await nodes.skillQuickIntentMinerButton.listeners.get('click')?.();
  assert.equal(loaded, 1, 'Cold start must load skills catalogue once.');
  assert.deepEqual(picked, ['yao-geo-intent-miner'], 'Must jump directly to intent miner skill.');
});

test('content-refiner article_id field mounts project article dropdown picker, syncs values, supports manual fallback, and discards stale responses', async () => {
  const { GEO, state } = createHarness();
  state.session = { tenant: { id: 1 } };
  state.selectedProject = { id: 12 };

  const refinerForm = new FakeNode('form', 'skillBriefForm');
  const articleLabel = new FakeNode('label');
  articleLabel.textContent = '文章 ID（必填）';
  const articleInput = Object.assign(new FakeNode('input'), { name: 'article_id', required: true, value: '' });
  articleLabel.appendChild(articleInput);
  refinerForm.appendChild(articleLabel);

  let resolveSlow;
  let callCount = 0;
  GEO.api = (path) => {
    callCount += 1;
    assert.equal(path, '/api/v1/projects/12/articles?per_page=100');
    return new Promise((r) => { resolveSlow = r; });
  };

  GEO.enhanceSkillArticleIdField(refinerForm);
  const picker = refinerForm.querySelector('[data-article-id-picker]');
  assert.ok(picker, 'Article picker select must be mounted before raw article_id input.');
  assert.throws(() => { 'use strict'; picker.children = []; }, TypeError, 'FakeNode.children must stay getter-only like real DOM Element.children.');
  assert.equal(callCount, 1);

  // Switch project before response arrives: stale response must be discarded
  state.selectedProject = { id: 99 };
  resolveSlow({ data: [{ id: 101, project_id: 12, title: '旧项目文章', status: 'draft', source_type: 'draft' }] });
  await new Promise((r) => setImmediate(r));
  assert.equal(picker.children.length, 0, 'Stale cross-project article response must be discarded.');

  // Fresh load on project 99 filters out geo_analysis / report / recycled / other projects and syncs selection
  const freshForm = new FakeNode('form', 'skillBriefForm');
  const freshLabel = new FakeNode('label');
  const freshInput = Object.assign(new FakeNode('input'), { name: 'article_id', required: true, value: '202' });
  freshLabel.appendChild(freshInput);
  freshForm.appendChild(freshLabel);

  GEO.api = async (path) => {
    assert.equal(path, '/api/v1/projects/99/articles?per_page=100');
    return {
      data: [
        { id: 201, project_id: 99, title: '企业知识库选型指南', status: 'approved', source_type: 'skill_execution', content_type: 'explainer' },
        { id: 202, project_id: 99, title: 'GEO 优化实操手册', status: 'draft', source_type: 'draft', content_type: 'general' },
        { id: 203, project_id: 99, title: '综合诊断报告', status: 'completed', source_type: 'geo_analysis', content_type: 'report' },
        { id: 206, project_id: 99, title: '意图挖掘报告', status: 'approved', source_type: 'skill_execution', content_type: 'report' },
        { id: 204, project_id: 99, title: '已废弃草稿', status: 'recycled', source_type: 'draft' },
        { id: 205, project_id: 88, title: '其他项目文章', status: 'draft', source_type: 'draft' },
      ],
    };
  };
  GEO.enhanceSkillArticleIdField(freshForm);
  await new Promise((r) => setImmediate(r));

  const freshPicker = freshForm.querySelector('[data-article-id-picker]');
  assert.equal(freshPicker.hidden, false);
  assert.deepEqual(
    [...freshPicker.children].map((o) => String(o.value)),
    ['', '201', '202', '__manual__'],
    'Picker must only list current-project non-recycled content articles plus placeholder and manual fallback.',
  );
  assert.equal(freshPicker.value, '202', 'Prefilled article_id must auto-select matching option.');
  assert.equal(freshInput.hidden, true, 'Matching dropdown selection hides raw numeric ID field.');

  // Picking another article updates article_id input
  freshPicker.value = '201';
  freshPicker.listeners.get('change')?.();
  assert.equal(freshInput.value, '201');
  assert.equal(freshInput.hidden, true);

  // Picking manual reveals raw input
  freshPicker.value = '__manual__';
  freshPicker.listeners.get('change')?.();
  assert.equal(freshInput.hidden, false, 'Choosing manual option reveals raw article_id input.');
});

test('content library manual draft composer validates, enforces viewer & double-submit guards, drops late cross-tenant responses, and preserves text on failure', async () => {
  const clTemplate = readFileSync(new URL('../../resources/views/workbench/panels/content-library.blade.php', import.meta.url), 'utf8');
  assert.match(clTemplate, /id="clCreateManualDraftButton"[^>]*>手动建草稿<\/button>/);
  assert.match(clTemplate, /id="clManualDraftCard"[^>]*hidden/);
  assert.match(clTemplate, /id="clEmptyCreateDraftButton"[^>]*>手动粘贴 \/ 新建草稿<\/button>/);
  assert.match(clTemplate, /不会自动公开发布/);
  assert.match(clTemplate, /提交审核通过后即可在人工发布中选用/);
  assert.match(clTemplate, /提交审核通过后即可去人工发布/);
  assert.match(clTemplate, /id="clNewArticleButton"[^>]*>写新文章<\/button>/);

  const makeEl = (tag, id, extra = {}) => Object.assign(new FakeNode(tag, id), { dataset: {}, value: '', hidden: false, disabled: false, textContent: '', ...extra });
  const nodes = {
    clCreateManualDraftButton: makeEl('button', 'clCreateManualDraftButton'),
    clEmptyCreateDraftButton: makeEl('button', 'clEmptyCreateDraftButton'),
    clManualDraftCard: makeEl('section', 'clManualDraftCard', { hidden: true }),
    clManualDraftCancel: makeEl('button', 'clManualDraftCancel'),
    clManualDraftCancelBottom: makeEl('button', 'clManualDraftCancelBottom'),
    clManualDraftForm: makeEl('form', 'clManualDraftForm'),
    clManualDraftTitleInput: makeEl('input', 'clManualDraftTitleInput'),
    clManualDraftTypeSelect: makeEl('select', 'clManualDraftTypeSelect', { value: 'general' }),
    clManualDraftBodyInput: makeEl('textarea', 'clManualDraftBodyInput'),
    clManualDraftSubmit: makeEl('button', 'clManualDraftSubmit', { textContent: '保存为草稿（不花模型费）' }),
    clManualDraftStatus: makeEl('p', 'clManualDraftStatus', { hidden: true }),
  };

  const state = { session: { tenant: { id: 1 }, user: { id: 10, role: 'viewer' } }, selectedProject: { id: 42 } };
  const calls = [];
  const messages = [];
  let reloads = 0;
  let apiImpl = async (path, opts) => {
    calls.push({ path, opts });
    return { id: 900, status: 'draft' };
  };
  const GEO = {
    state,
    elements: { clMessage: makeEl('div', 'clMessage') },
    escapeHtml,
    api: (path, opts) => apiImpl(path, opts),
    setMessage: (_el, text, tone) => messages.push({ text, tone }),
    clToast: (text, tone) => messages.push({ text, tone }),
    loadContentLibrary: async () => { reloads += 1; },
  };

  vm.runInNewContext(uxScript, {
    window: { GEO },
    document: {
      getElementById: (id) => nodes[id] || null,
      createElement: (tag) => makeEl(tag, ''),
    },
    MutationObserver: undefined,
    Date, Array, Number, String, Set, Map, Promise, JSON,
  });

  // Viewer is blocked cleanly without opening or calling API
  assert.equal(GEO.openManualDraftComposer(), false);
  assert.equal(nodes.clManualDraftCard.hidden, true);
  assert.equal(calls.length, 0);

  // Switch to admin and open composer
  state.session.user.role = 'admin';
  nodes.clEmptyCreateDraftButton.listeners.get('click')?.();
  assert.equal(nodes.clManualDraftCard.hidden, false);

  // Empty title blocks API call and shows inline validation
  nodes.clManualDraftTitleInput.value = '   ';
  await GEO.submitManualDraftForm({ preventDefault() {} });
  assert.equal(calls.length, 0);
  assert.equal(nodes.clManualDraftStatus.hidden, false);
  assert.equal(nodes.clManualDraftStatus.dataset.tone, 'danger');

  // Error keeps composer open and preserves user's pasted text
  nodes.clManualDraftTitleInput.value = '企业知识库如何做 GEO 优化';
  nodes.clManualDraftBodyInput.value = '第一段正文';
  nodes.clManualDraftTypeSelect.value = 'explainer';
  apiImpl = async () => { throw new Error('网络异常，请重试'); };
  await GEO.submitManualDraftForm({ preventDefault() {} });
  assert.equal(nodes.clManualDraftCard.hidden, false);
  assert.equal(nodes.clManualDraftBodyInput.value, '第一段正文');
  assert.match(nodes.clManualDraftStatus.textContent, /网络异常/);
  assert.equal(nodes.clManualDraftSubmit.disabled, false);

  // In-flight double-submit guard + exact payload
  let releaseSave;
  apiImpl = (path, opts) => {
    calls.push({ path, opts });
    return new Promise((resolve) => { releaseSave = resolve; });
  };
  const p1 = GEO.submitManualDraftForm({ preventDefault() {} });
  const p2 = GEO.submitManualDraftForm({ preventDefault() {} });
  assert.equal(calls.length, 1, 'Double-submit must only issue one POST /api/v1/articles.');
  assert.equal(nodes.clManualDraftSubmit.disabled, true);
  assert.equal(calls[0].path, '/api/v1/articles');
  assert.equal(calls[0].opts.method, 'POST');
  assert.deepEqual(JSON.parse(JSON.stringify(calls[0].opts.body)), {
    project_id: 42,
    title: '企业知识库如何做 GEO 优化',
    body_markdown: '第一段正文',
    content_type: 'explainer',
    status: 'draft',
    source_type: 'manual',
  });
  releaseSave({ id: 901, status: 'draft' });
  await Promise.all([p1, p2]);
  assert.equal(nodes.clManualDraftCard.hidden, true);
  assert.equal(nodes.clManualDraftTitleInput.value, '');
  assert.equal(nodes.clManualDraftBodyInput.value, '');
  assert.equal(reloads, 1);
  assert.match(messages.at(-1)?.text || '', /《企业知识库如何做 GEO 优化》/, 'Success toast/banner must include the saved draft title.');
  assert.match(messages.at(-1)?.text || '', /提交审核通过后.*人工发布/, 'Success toast/banner must clarify drafts need approval before manual publishing.');

  // Late response after project/tenant switch is discarded
  nodes.clCreateManualDraftButton.listeners.get('click')?.();
  nodes.clManualDraftTitleInput.value = '旧项目草稿';
  nodes.clManualDraftBodyInput.value = '旧正文';
  let releaseLate;
  apiImpl = () => new Promise((resolve) => { releaseLate = resolve; });
  const late = GEO.submitManualDraftForm({ preventDefault() {} });
  state.selectedProject = { id: 99 };
  releaseLate({ id: 902, status: 'draft' });
  await late;
  assert.equal(nodes.clManualDraftCard.hidden, false, 'Late response from previous project must not close the active composer.');
  assert.equal(reloads, 1, 'Late response must not reload content library for the new project.');
});

test('project home stage rail stacks into a readable multi-column grid on narrow viewports', () => {
  const projectHomeCss = readFileSync(new URL('../../public/geo-project-home.css', import.meta.url), 'utf8');
  const tabletMedia = projectHomeCss.match(/@media\s*\(max-width:\s*960px\)\s*\{([\s\S]*?)\n\}/);
  assert.ok(tabletMedia, 'geo-project-home.css must define a max-width: 960px layout rule for .ws-stage.');
  assert.match(tabletMedia[1], /\.ws-stage\s*\{[^}]*flex-direction:\s*column/);
  assert.match(tabletMedia[1], /\.ws-stage\s+\.stage-rail\s*\{[^}]*grid-template-columns:\s*repeat\(3,\s*minmax\(0,\s*1fr\)\)/);
  assert.match(tabletMedia[1], /\.ws-stage\s+\.stage-rail\s*\{[^}]*overflow-x:\s*visible/);
  assert.match(tabletMedia[1], /\.ws-stage\s+\.stage-name,\s*\.ws-stage\s+\.stage-state\s*\{[^}]*white-space:\s*nowrap/);
  assert.match(tabletMedia[1], /\.ws-stage\s*>\s*button\s*\{[^}]*align-self:\s*flex-start/);

  const tinyMedia = projectHomeCss.match(/@media\s*\(max-width:\s*360px\)\s*\{([\s\S]*?)\n\}/);
  assert.ok(tinyMedia, 'geo-project-home.css must collapse stage rail to 2 columns below 360px.');
  assert.match(tinyMedia[1], /\.ws-stage\s+\.stage-rail\s*\{[^}]*grid-template-columns:\s*repeat\(2,\s*minmax\(0,\s*1fr\)\)/);
});

test('clicking real #pjStageRail fetches stage timeline, preserves report links across drawer re-renders without loop, opens result, and drops stale/closed responses', async () => {
  const projectBlade = readFileSync(new URL('../../resources/views/workbench/panels/project-workspace.blade.php', import.meta.url), 'utf8');
  const railMatch = projectBlade.match(/<div\s+class="stage-rail"\s+id="([^"]+)"/);
  assert.ok(railMatch, 'project-workspace.blade.php must mount the real stage rail element.');
  const realRailId = railMatch[1];
  assert.equal(realRailId, 'pjStageRail');

  const observers = [];
  let observerDeliveries = 0;
  const MAX_DELIVERIES = 12;
  function notify(target) {
    for (const obs of observers) {
      if (obs.target === target) {
        observerDeliveries++;
        assert.ok(observerDeliveries <= MAX_DELIVERIES, `Stage drawer MutationObserver exceeded ${MAX_DELIVERIES} deliveries (possible infinite loop).`);
        obs.cb([{ type: 'childList', target }]);
      }
    }
  }
  class FakeMutationObserver {
    constructor(cb) { this.cb = cb; this.target = null; }
    observe(target) { this.target = target; observers.push(this); }
    disconnect() { this.target = null; }
  }

  const makeInteractiveNode = (tag, id = '') => {
    const node = new FakeNode(tag, id);
    const origAppend = node.appendChild.bind(node);
    const origReplace = node.replaceChildren.bind(node);
    node.appendChild = (ch) => { const r = origAppend(ch); notify(node); return r; };
    node.replaceChildren = (...ns) => { origReplace(...ns); notify(node); };
    node.closest = (sel) => {
      let cur = node;
      while (cur) {
        if (sel === '[data-project-stage]' && cur.dataset?.projectStage !== undefined) return cur;
        if (sel === '[data-stage-open-result]' && cur.dataset?.stageOpenResult !== undefined) return cur;
        cur = cur.parentNode;
      }
      return null;
    };
    return node;
  };

  const buildTimes = () => {
    const times = makeInteractiveNode('dl');
    times.className = 'stage-times';
    const dt1 = Object.assign(makeInteractiveNode('dt'), { textContent: '开始时间' });
    const dd1 = Object.assign(makeInteractiveNode('dd'), { textContent: '2026/12/26 09:24:25' });
    const dt2 = Object.assign(makeInteractiveNode('dt'), { textContent: '完成时间' });
    const dd2 = Object.assign(makeInteractiveNode('dd'), { textContent: '尚无记录' });
    times.append(dt1, dd1, dt2, dd2);
    return { times, dt2, dd2 };
  };

  const rail = makeInteractiveNode('div', realRailId);
  const stageBtn0 = makeInteractiveNode('button');
  stageBtn0.dataset.projectStage = '0';
  rail.appendChild(stageBtn0);

  const mask = Object.assign(makeInteractiveNode('div', 'projectStageDrawerMask'), { hidden: false });
  const drawer = makeInteractiveNode('aside', 'projectStageDrawer');
  const drawerBody = makeInteractiveNode('div', 'projectStageDrawerBody');
  const closeBtn = makeInteractiveNode('button', 'projectStageDrawerClose');
  let curTimes = buildTimes();
  drawerBody.appendChild(curTimes.times);
  drawer.appendChild(drawerBody);
  mask.appendChild(drawer);

  const nodes = {
    [realRailId]: rail,
    projectStageDrawerMask: mask,
    projectStageDrawer: drawer,
    projectStageDrawerBody: drawerBody,
    projectStageDrawerClose: closeBtn,
  };

  const apiCalls = [];
  let resolveTimeline;
  let closeCalls = 0;
  const openedResults = [];
  const state = {
    session: { tenant: { id: 1 }, user: { id: 10 } },
    selectedProject: { id: 5, name: '云盾知识库' },
  };
  const GEO = {
    state,
    escapeHtml,
    api: (path) => {
      apiCalls.push(path);
      return new Promise((resolve) => { resolveTimeline = resolve; });
    },
    closeProjectHomeStageDrawer: () => {
      closeCalls += 1;
      mask.hidden = true;
    },
    openResultPage: (id) => openedResults.push(id),
    renderProjectHome: () => {},
    renderProjectHomeStages: () => {},
  };

  vm.runInNewContext(uxScript, {
    window: { GEO },
    document: {
      getElementById: (id) => nodes[id] || null,
      createElement: (tag) => makeInteractiveNode(tag),
    },
    MutationObserver: FakeMutationObserver,
    Date, Array, Number, String, Set, Map, Promise, JSON,
  });

  // 1. Clicking real #pjStageRail triggers timeline fetch and renders direct report button
  rail.listeners.get('click')?.({ target: stageBtn0 });
  assert.deepEqual(apiCalls, ['/api/v1/projects/5/timeline']);
  resolveTimeline([{
    stage_index: 0,
    completed_at: null,
    latest_execution_at: '2026-12-26T01:24:25.000Z',
    recent_results: [{
      execution_id: 62,
      skill_id: 'yao-geo-intent-miner',
      skill_name: '意图挖掘',
      article_id: 12,
      title: '意图挖掘 Report #62',
      completed_at: '2026-12-26T01:25:00.000Z',
    }],
  }]);
  await new Promise((r) => setImmediate(r));

  assert.equal(curTimes.dt2.textContent, '最近产出时间');
  assert.notEqual(curTimes.dd2.textContent, '尚无记录');
  let reportBtn = drawerBody.querySelector('button');
  assert.ok(reportBtn, 'Clicking #pjStageRail must render 查看报告 button inside #projectStageDrawerBody.');
  assert.equal(reportBtn.dataset.stageOpenResult, '12');

  // 2. Host closure re-render (body.replaceChildren) must automatically restore report links without looping
  const deliveriesBefore = observerDeliveries;
  curTimes = buildTimes();
  drawerBody.replaceChildren(curTimes.times);
  assert.equal(curTimes.dt2.textContent, '最近产出时间', 'Drawer re-render must preserve 最近产出时间.');
  reportBtn = drawerBody.querySelector('button');
  assert.ok(reportBtn, 'Drawer re-render must restore .stage-results-block via fixed-point MutationObserver.');
  assert.equal(reportBtn.dataset.stageOpenResult, '12');
  assert.ok(observerDeliveries - deliveriesBefore <= 3, 'Observer must reach fixed point cleanly.');

  // 3. Clicking 查看报告 closes drawer and navigates to result page
  drawer.listeners.get('click')?.({ target: reportBtn });
  assert.equal(closeCalls, 1);
  assert.deepEqual(openedResults, [12]);

  // 4. Stale cross-project/cross-tenant response after switching project is discarded
  mask.hidden = false;
  curTimes = buildTimes();
  drawerBody.replaceChildren(curTimes.times);
  rail.listeners.get('click')?.({ target: stageBtn0 });
  const resolveStale = resolveTimeline;
  state.selectedProject = { id: 99, name: '其他项目' };
  GEO.renderProjectHome(state.selectedProject);
  curTimes = buildTimes();
  drawerBody.replaceChildren(curTimes.times);
  resolveStale([{
    stage_index: 0,
    completed_at: null,
    latest_execution_at: '2026-12-26T02:00:00.000Z',
    recent_results: [{
      execution_id: 77,
      skill_id: 'yao-geo-intent-miner',
      skill_name: '意图挖掘',
      article_id: 999,
      title: '旧项目报告',
      completed_at: '2026-12-26T02:00:00.000Z',
    }],
  }]);
  await new Promise((r) => setImmediate(r));
  assert.equal(drawerBody.querySelector('button'), null, 'Stale cross-project timeline response must not inject report links.');

  // 5. Closing drawer discards in-flight response for the closed drawer
  state.selectedProject = { id: 5, name: '云盾知识库' };
  GEO.renderProjectHome(state.selectedProject);
  mask.hidden = false;
  curTimes = buildTimes();
  drawerBody.replaceChildren(curTimes.times);
  rail.listeners.get('click')?.({ target: stageBtn0 });
  const resolveAfterClose = resolveTimeline;
  closeBtn.listeners.get('click')?.({});
  mask.hidden = true;
  resolveAfterClose([{
    stage_index: 0,
    completed_at: null,
    latest_execution_at: '2026-12-26T02:10:00.000Z',
    recent_results: [{ execution_id: 88, skill_id: 'yao-geo-intent-miner', skill_name: '意图挖掘', article_id: 88, title: '关闭后迟到报告', completed_at: '2026-12-26T02:10:00.000Z' }],
  }]);
  await new Promise((r) => setImmediate(r));
  assert.equal(drawerBody.querySelector('button'), null, 'Timeline response resolving after drawer close must not mutate closed drawer.');
  assert.doesNotMatch(uxScript, /projectHomeStageRail/, 'geo-workbench-ux.js must not reference nonexistent #projectHomeStageRail.');
});
