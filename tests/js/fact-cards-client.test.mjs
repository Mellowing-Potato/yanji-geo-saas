import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { test } from 'node:test';

const welcomeBlade = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const projectBlade = readFileSync(new URL('../../resources/views/workbench/panels/project-workspace.blade.php', import.meta.url), 'utf8');
const routesPhp = readFileSync(new URL('../../routes/api.php', import.meta.url), 'utf8');
const scriptSource = readFileSync(new URL('../../public/geo-fact-cards.js', import.meta.url), 'utf8');

const deferred = () => {
  let resolve, reject;
  const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
  return { promise, resolve, reject };
};

class MockElement {
  constructor(id = '') {
    this.id = id;
    this.value = '';
    this.checked = false;
    this.disabled = false;
    this.hidden = false;
    this.href = '';
    this.download = '';
    this.clicked = false;
    this.removed = false;
    this.textContent = '';
    this.innerHTML = '';
    this.dataset = {};
    this.listeners = {};
  }
  addEventListener(type, fn) {
    (this.listeners[type] ||= []).push(fn);
  }
  dispatch(type, event = {}) {
    const payload = { preventDefault() {}, currentTarget: this, target: this, ...event };
    return (this.listeners[type] || []).map((fn) => fn(payload));
  }
  click() {
    this.clicked = true;
  }
  remove() {
    this.removed = true;
  }
  closest() { return null; }
}

function createHarness(options = {}) {
  const elements = new Map();
  const ids = [
    'projectFactCardsSection',
    'factCardsExportJsonButton',
    'factCardsExportMdButton',
    'factCardsReloadButton',
    'factCardsSummaryGrid',
    'factCardCancelEditButton',
    'factCardAiDraftForm',
    'factCardAiDocSelect',
    'factCardAiMaxSelect',
    'factCardAiFocusInput',
    'factCardAiGenerateButton',
    'factCardAiMessage',
    'factCardForm',
    'factCardEditingId',
    'factCardTypeSelect',
    'factCardSubjectInput',
    'factCardPredicateInput',
    'factCardValueInput',
    'factCardNumericInput',
    'factCardUnitInput',
    'factCardEvidenceTierSelect',
    'factCardEvidenceUrlInput',
    'factCardEvidenceDocSelect',
    'factCardEffectiveFromInput',
    'factCardExpiresAtInput',
    'factCardLocaleInput',
    'factCardAliasesInput',
    'factCardForbiddenClaimsInput',
    'factCardExcerptInput',
    'factCardPublicExportCheck',
    'factCardSubmitButton',
    'factCardFormMessage',
    'factCardsStatusFilter',
    'factCardsExportMessage',
    'factCardsEmptyState',
    'factCardsList',
    'factAuditForm',
    'factAuditBatchInput',
    'factAuditEngineInput',
    'factAuditRunButton',
    'factAuditMessage',
    'factAuditHistoryWrap',
    'factAuditHistoryList',
    'factAuditEmptyState',
    'factAuditResultWrap',
    'factAuditDisclaimers',
    'factAuditMetricsGrid',
    'factConflictVerdictFilter',
    'factConflictsList',
    'factPenetrationModule',
    'factPenetrationReloadButton',
    'factPenetrationDisclaimer',
    'factPenetrationFunnelGrid',
    'factPenetrationSourcesBar',
    'factPenetrationFilter',
    'factPenetrationMessage',
    'factPenetrationEmptyState',
    'factPenetrationList',
  ];
  for (const id of ids) elements.set(id, new MockElement(id));
  elements.get('factCardsStatusFilter').value = 'all';
  elements.get('factConflictVerdictFilter').value = 'actionable';
  elements.get('factPenetrationFilter').value = 'all';
  elements.get('factCardTypeSelect').value = 'official_website';
  elements.get('factCardEvidenceTierSelect').value = 'self_reported';
  elements.get('factCardLocaleInput').value = 'zh-CN';
  elements.get('factCardAiMaxSelect').value = '8';

  const anchors = [];
  const state = {
    tenant: { id: 1, subdomain: 'alpha' },
    user: { id: 10, tenant_id: 1 },
    selectedProject: options.selectedProject ?? { id: 11, name: '青岚项目', brand_name: '青岚协作' },
  };
  const apiCalls = [];
  const apiImpl = options.api || (async (path, opts) => {
    apiCalls.push({ path, opts });
    if (path.endsWith('/fact-cards')) {
      return {
        project: { id: state.selectedProject.id, name: state.selectedProject.name, brand_name: state.selectedProject.brand_name },
        summary: { active_ground_truth_count: 1, needs_revalidation_count: 0, expired_count: 0, third_party_evidence_count: 1, self_reported_evidence_count: 0, public_exportable_count: 1 },
        knowledge_documents: [],
        data: [],
      };
    }
    if (path.endsWith('/fact-audits')) return { data: [] };
    return { data: null };
  });

  const windowObj = {
    GEO: {
      state,
      api: async (path, opts) => {
        apiCalls.push({ path, opts });
        return apiImpl(path, opts);
      },
      authHeaders: (extra = {}) => ({
        Accept: 'application/json',
        Authorization: 'Bearer tok_test_fact_cards',
        'X-Tenant': state.tenant.subdomain,
        ...extra,
      }),
      renderProjectHome(project) {
        state.selectedProject = project;
      },
      __viewLoaders: Object.create(null),
      registerViewLoader(view, loader) {
        (this.__viewLoaders[view] ||= []).push(loader);
      },
      runViewLoaders(view, tasks = []) {
        (this.__viewLoaders[view] || []).forEach((loader) => tasks.push(loader()));
        return tasks;
      },
    },
  };

  const documentObj = {
    getElementById: (id) => elements.get(id) || null,
    querySelector: () => null,
    createElement: (tag) => {
      const node = new MockElement(tag);
      if (tag === 'a') anchors.push(node);
      return node;
    },
    body: { appendChild() {} },
  };

  const urlApi = options.disableBlobUrl
    ? Object.assign(function FakeURL(u) { return new URL(u); }, {})
    : Object.assign(function FakeURL(u) { return new URL(u); }, {
        createObjectURL: () => 'blob:mock-fact-cards',
        revokeObjectURL: () => {},
      });

  const ctx = createContext({
    window: windowObj,
    document: documentObj,
    URL: urlApi,
    fetch: options.fetch || (async () => ({
      ok: true,
      status: 200,
      headers: { get: () => 'attachment; filename="brand-fact-cards-project-11.json"' },
      blob: async () => ({ size: 128 }),
    })),
    setTimeout: (fn) => { fn(); return 0; },
    console,
  });

  const source = options.sourceOverride ?? scriptSource;
  runInContext(source, ctx);
  return { elements, state, apiCalls, anchors, GEO: windowObj.GEO };
}

test('workbench templates and routes mount #projectFactCardsSection cleanly with zero inline styles', () => {
  assert.match(
    welcomeBlade,
    /<script src="\/geo-fact-cards\.js\?v=\{\{\s*\\App\\Support\\PublicAssetVersion::for\('geo-fact-cards\.js'\)\s*\}\}" defer><\/script>/,
  );
  const periodicPos = projectBlade.indexOf('id="projectPeriodicReportSection"');
  const factCardsPos = projectBlade.indexOf('id="projectFactCardsSection"');
  const activityPos = projectBlade.indexOf('id="projectHomeActivityTitle"');
  assert.ok(periodicPos > 0 && factCardsPos > periodicPos && activityPos > factCardsPos,
    '#projectFactCardsSection must mount after #projectPeriodicReportSection and before recent activity');

  const sectionSlice = projectBlade.slice(factCardsPos, activityPos);
  assert.doesNotMatch(sectionSlice, /\sstyle\s*=/i, 'Blade template must not use inline styles');
  assert.doesNotMatch(scriptSource, /\sstyle\s*=/i, 'geo-fact-cards.js must not inject inline styles');

  assert.match(routesPhp, /projects\/\{projectId\}\/fact-cards\/export\/\{format\}/);
  assert.match(routesPhp, /projects\/\{projectId\}\/fact-audits/);
  assert.match(routesPhp, /projects\/\{projectId\}\/fact-conflicts\/\{conflictId\}/);
});

test('unsafe non-http(s) evidence and remediation URLs are blocked while valid https links render safely', async () => {
  const { elements, GEO } = createHarness({
    selectedProject: null,
    api: async (path) => {
      if (path.endsWith('/fact-cards')) {
        return {
          project: { id: 11, name: '青岚项目', brand_name: '青岚协作' },
          summary: { active_ground_truth_count: 1, needs_revalidation_count: 0, expired_count: 0, third_party_evidence_count: 1, self_reported_evidence_count: 0, public_exportable_count: 1 },
          knowledge_documents: [],
          data: [
            {
              id: 1,
              fact_type: 'official_website',
              fact_type_label: '官网与域名',
              subject: '青岚协作',
              predicate: '官网',
              fact_value: 'https://qinglan.example.com',
              evidence_tier: 'third_party',
              evidence_url: 'javascript:alert(1)',
              evidence_source_status: 'intact',
              has_valid_evidence: true,
              effective_state: 'active',
              review_status: 'approved',
              version_number: 1,
              is_public_exportable: true,
            },
            {
              id: 2,
              fact_type: 'pricing',
              fact_type_label: '价格与收费',
              subject: '青岚协作',
              predicate: '年费',
              fact_value: '999',
              unit: '元/年',
              evidence_tier: 'self_reported',
              evidence_url: 'https://qinglan.example.com/pricing',
              evidence_source_status: 'intact',
              has_valid_evidence: true,
              effective_state: 'active',
              review_status: 'approved',
              version_number: 2,
              is_public_exportable: false,
            },
          ],
        };
      }
      return { data: [] };
    },
  });

  GEO.renderProjectHome({ id: 11, name: '青岚项目', brand_name: '青岚协作' });
  await new Promise((r) => setTimeout(r, 10));

  const html = elements.get('factCardsList').innerHTML;
  assert.doesNotMatch(html, /javascript:/i, 'javascript: scheme must never render in href');
  assert.match(html, /\[非公开 http\(s\) 链接已拦截\]/);
  assert.match(html, /href="https:\/\/qinglan\.example\.com\/pricing"/);
});

test('late responses from previous project/workspace are discarded instead of overwriting active project', async () => {
  const slowCardsA = deferred();
  const slowAuditsA = deferred();
  const fastCardsB = {
    project: { id: 22, name: '乙项目', brand_name: '乙品牌' },
    summary: { active_ground_truth_count: 1, needs_revalidation_count: 0, expired_count: 0, third_party_evidence_count: 0, self_reported_evidence_count: 1, public_exportable_count: 0 },
    knowledge_documents: [],
    data: [{
      id: 202,
      fact_type: 'brand_identity',
      fact_type_label: '品牌身份',
      subject: '乙品牌',
      predicate: '定位',
      fact_value: '乙品牌独立事实',
      evidence_tier: 'self_reported',
      evidence_url: 'https://b.example.com',
      has_valid_evidence: true,
      effective_state: 'active',
      review_status: 'approved',
      version_number: 1,
      is_public_exportable: false,
    }],
  };

  const runScenario = async (sourceOverride) => {
    const dCardsA = deferred();
    const dAuditsA = deferred();
    const h = createHarness({
      selectedProject: null,
      sourceOverride,
      api: (path) => {
        if (path === '/api/v1/projects/11/fact-cards') return dCardsA.promise;
        if (path === '/api/v1/projects/11/fact-audits') return dAuditsA.promise;
        if (path === '/api/v1/projects/22/fact-cards') return Promise.resolve(fastCardsB);
        if (path === '/api/v1/projects/22/fact-audits') return Promise.resolve({ data: [] });
        return Promise.resolve({ data: [] });
      },
    });

    h.GEO.renderProjectHome({ id: 11, name: '甲项目', brand_name: '甲品牌' });
    h.GEO.renderProjectHome({ id: 22, name: '乙项目', brand_name: '乙品牌' });
    await new Promise((r) => setTimeout(r, 10));
    assert.match(h.elements.get('factCardsList').innerHTML, /乙品牌独立事实/);

    dCardsA.resolve({
      project: { id: 11, name: '甲项目', brand_name: '甲品牌' },
      summary: { active_ground_truth_count: 1, needs_revalidation_count: 0, expired_count: 0, third_party_evidence_count: 0, self_reported_evidence_count: 1, public_exportable_count: 0 },
      knowledge_documents: [],
      data: [{
        id: 101,
        fact_type: 'brand_identity',
        fact_type_label: '品牌身份',
        subject: '甲品牌',
        predicate: '定位',
        fact_value: '迟到的甲品牌旧数据',
        evidence_tier: 'self_reported',
        evidence_url: 'https://a.example.com',
        has_valid_evidence: true,
        effective_state: 'active',
        review_status: 'approved',
        version_number: 1,
        is_public_exportable: false,
      }],
    });
    dAuditsA.resolve({ data: [] });
    await new Promise((r) => setTimeout(r, 10));
    return h.elements.get('factCardsList').innerHTML;
  };

  // Guarded implementation keeps Project B and rejects late Project A payload.
  const guardedHtml = await runScenario(scriptSource);
  assert.match(guardedHtml, /乙品牌独立事实/);
  assert.doesNotMatch(guardedHtml, /迟到的甲品牌旧数据/);

  // In-memory mutation removing scope guard proves this test catches regressions.
  const targetExpr = 'if (isStaleScope(scope, reqId, cardsRequestId) || isStaleScope(scope, auditReqId, auditsRequestId)) {';
  assert.ok(scriptSource.includes(targetExpr), 'Guard expression must exist in geo-fact-cards.js');
  const unguardedSource = scriptSource.replace(targetExpr, 'if (false) {');
  const unguardedHtml = await runScenario(unguardedSource);
  assert.match(unguardedHtml, /迟到的甲品牌旧数据/, 'Without scope guard, late Project A payload overwrites Project B');
  void slowCardsA;
  void slowAuditsA;
});

test('missing Blob/createObjectURL interface fails honestly without claiming export succeeded', async () => {
  const { elements, GEO } = createHarness({
    selectedProject: { id: 11, name: '青岚项目', brand_name: '青岚协作' },
    disableBlobUrl: true,
  });
  await new Promise((r) => setTimeout(r, 10));

  const ok = await GEO.exportPublicFactCards('json');
  assert.equal(ok, false);
  const msg = elements.get('factCardsExportMessage').textContent;
  assert.doesNotMatch(msg, /已导出/);
  assert.match(msg, /不支持文件下载接口/);
});

test('in-flight audit lock prevents duplicate submission clicks', async () => {
  const pendingAudit = deferred();
  let postCount = 0;
  const { GEO } = createHarness({
    selectedProject: { id: 11, name: '青岚项目', brand_name: '青岚协作' },
    api: (path, opts) => {
      if (path.endsWith('/fact-audits') && opts?.method === 'POST') {
        postCount++;
        return pendingAudit.promise;
      }
      if (path.endsWith('/fact-cards')) {
        return Promise.resolve({ project: { id: 11, brand_name: '青岚协作' }, summary: {}, knowledge_documents: [], data: [] });
      }
      return Promise.resolve({ data: [] });
    },
  });
  await new Promise((r) => setTimeout(r, 10));

  const first = GEO.submitFactAuditForm({ preventDefault() {} });
  const second = await GEO.submitFactAuditForm({ preventDefault() {} });
  assert.equal(second, false);
  assert.equal(postCount, 1);

  pendingAudit.resolve({ message: '核查完成', data: { id: 77, summary_payload: {}, conflicts: [] } });
  assert.equal(await first, true);
});

test('fact card renderer does not duplicate unit when fact_value already includes it', async () => {
  const { elements } = createHarness({
    selectedProject: { id: 11, name: '青岚项目', brand_name: '青岚协作' },
    api: async (path) => {
      if (path.endsWith('/fact-cards')) {
        return {
          project: { id: 11, name: '青岚项目', brand_name: '青岚协作' },
          summary: { active_ground_truth_count: 2 },
          knowledge_documents: [],
          data: [
            { id: 1, fact_type: 'pricing', fact_type_label: '价格与收费', subject: '青岚协作', predicate: '起步价', fact_value: '标准版 170 万起', unit: '万起', review_status: 'approved', review_status_label: '生效真值', evidence_tier: 'self_reported', evidence_tier_label: '品牌自报证据', version_number: 1 },
            { id: 2, fact_type: 'metric_claim', fact_type_label: '关键参数', subject: '青岚协作', predicate: '响应时长', fact_value: '200', unit: 'ms', review_status: 'approved', review_status_label: '生效真值', evidence_tier: 'self_reported', evidence_tier_label: '品牌自报证据', version_number: 1 },
          ],
        };
      }
      return { data: [] };
    },
  });
  await new Promise((r) => setTimeout(r, 15));
  const html = elements.get('factCardsList').innerHTML;
  assert.match(html, /标准版 170 万起/);
  assert.doesNotMatch(html, /万起\s+万起/);
  assert.match(html, /200 ms/);
});

test('fact-check conflict list cleans raw Markdown in answer_excerpt and localizes rule_code with XSS escaping', async () => {
  const { elements, GEO } = createHarness({
    selectedProject: null,
    api: async (path) => {
      if (path.endsWith('/fact-cards')) {
        return {
          project: { id: 11, name: '青岚项目', brand_name: '青岚协作' },
          summary: { active_ground_truth_count: 1 },
          knowledge_documents: [{ id: 3, title: '产品白皮书', status: 'ready' }],
          data: [],
        };
      }
      if (path.endsWith('/fact-audits')) {
        return { data: [{ id: 901, suspected_conflict_count: 1, needs_verification_count: 0, not_mentioned_count: 0, checked_runs_count: 1, skipped_runs_count: 0 }] };
      }
      if (path.endsWith('/fact-audits/901')) {
        return {
          data: {
            id: 901,
            checked_runs_count: 1,
            skipped_runs_count: 0,
            active_facts_count: 1,
            expired_or_unapproved_facts_count: 0,
            suspected_conflict_count: 1,
            needs_verification_count: 0,
            consistent_count: 0,
            not_mentioned_count: 0,
            summary_payload: {
              disclaimers: {
                deterministic_boundary: '本次核查为确定性规则比对。',
                no_false_error: '未提及绝不判错。',
              },
            },
            conflicts: [{
              id: 8001,
              verdict: 'suspected_error',
              verdict_label: '疑似错误',
              human_status: 'pending_review',
              rule_code: 'official_domain_mismatch',
              fact_version_number: 2,
              visibility_run_id: 55,
              visibility_run: { engine_label: '豆包', question: '青岚协作官网是什么？' },
              expected_fact_snapshot: { subject: '青岚协作', predicate: '官网域名', fact_value: 'qinglan.example.com' },
              answer_excerpt: '### 官网信息\n**青岚协作**官网为[误报域名](https://wrong.example.com)\n| 项 | 值 |\n| --- | --- |\n| 域名 | wrong.example.com | <script>alert(2)</script>',
              observed_claim: 'wrong.example.com',
              remediation_suggestion: '补充官网声明',
            }],
          },
        };
      }
      return { data: [] };
    },
  });

  GEO.renderProjectHome({ id: 11, name: '青岚项目', brand_name: '青岚协作' });
  await new Promise((r) => setTimeout(r, 15));

  const docSelectHtml = elements.get('factCardEvidenceDocSelect').innerHTML;
  assert.match(docSelectHtml, /已就绪/);
  assert.doesNotMatch(docSelectHtml, /（ready）/);

  const conflictHtml = elements.get('factConflictsList').innerHTML;
  assert.match(conflictHtml, /规则：官网域名不一致/);
  assert.doesNotMatch(conflictHtml, /official_domain_mismatch/);
  assert.match(conflictHtml, /青岚协作/);
  assert.doesNotMatch(conflictHtml, /###/);
  assert.doesNotMatch(conflictHtml, /\*\*/);
  assert.doesNotMatch(conflictHtml, /\| --- \|/);
  assert.doesNotMatch(conflictHtml, /<script>/i);
  assert.match(conflictHtml, /&lt;script&gt;/);

  const disclaimerHtml = elements.get('factAuditDisclaimers').innerHTML;
  assert.match(disclaimerHtml, /<details class="fc-audit-details">/);
  assert.match(disclaimerHtml, /展开边界声明/);
  assert.match(disclaimerHtml, /本次核查为确定性规则比对。/);
});

test('AI fact card draft extraction filters ready docs, enforces in-flight mutex, and discards stale-project responses', async () => {
  assert.match(routesPhp, /fact-cards\/generate-drafts/);
  assert.match(projectBlade, /id="factCardAiDraftForm"/);
  assert.match(projectBlade, /绝不自动审批/);

  let genDeferred = deferred();
  let generateCalls = 0;

  const { elements, GEO } = createHarness({
    selectedProject: null,
    api: async (path, opts) => {
      if (path.endsWith('/fact-cards')) {
        const pid = path.includes('/11/') ? 11 : 12;
        return {
          project: { id: pid, name: `项目${pid}`, brand_name: `品牌${pid}` },
          summary: { active_ground_truth_count: 0, draft_count: 0 },
          knowledge_documents: pid === 11
            ? [
                { id: 101, title: '解析中的资料.pptx', status: 'processing' },
                { id: 102, title: '客户产品手册.pptx', status: 'ready' },
              ]
            : [],
          data: [],
        };
      }
      if (path.endsWith('/fact-audits')) return { data: [] };
      if (path.endsWith('/fact-cards/generate-drafts')) {
        generateCalls++;
        assert.equal(opts.method, 'POST');
        assert.equal(opts.body.document_id, 102);
        assert.equal(opts.body.max_cards, 8);
        return genDeferred.promise;
      }
      return { data: [] };
    },
  });

  GEO.renderProjectHome({ id: 11, name: '项目11', brand_name: '品牌11' });
  await new Promise((r) => setTimeout(r, 15));

  // 仅已就绪文档进入 AI 抽取下拉框，处理中文档不出现。
  const aiDocSelect = elements.get('factCardAiDocSelect');
  assert.match(aiDocSelect.innerHTML, /客户产品手册\.pptx/);
  assert.doesNotMatch(aiDocSelect.innerHTML, /解析中的资料\.pptx/);
  assert.equal(aiDocSelect.value, '102');
  assert.equal(elements.get('factCardAiGenerateButton').disabled, false);

  // 连续触发两次提交，在途互斥锁必须拦截第二次请求。
  elements.get('factCardsStatusFilter').value = 'active';
  const p1 = GEO.submitFactCardAiDraftForm();
  const p2 = GEO.submitFactCardAiDraftForm();
  assert.equal(await p2, false);
  assert.equal(generateCalls, 1);
  assert.equal(elements.get('factCardAiGenerateButton').disabled, true);

  // 请求未返回前切换项目：迟到响应必须被静默丢弃，不得污染新项目状态。
  GEO.renderProjectHome({ id: 12, name: '项目12', brand_name: '品牌12' });
  await new Promise((r) => setTimeout(r, 15));
  assert.equal(elements.get('factCardAiGenerateButton').disabled, true);

  genDeferred.resolve({ message: '旧项目抽取完成（应被丢弃）', data: { created_count: 2 } });
  assert.equal(await p1, false);
  assert.equal(elements.get('factCardAiMessage').textContent, '');

  // 切回项目 11 后再次提交并正常完成：提示成功并将 active 筛选切至 draft 便于立即审批。
  genDeferred = deferred();
  GEO.renderProjectHome({ id: 11, name: '项目11', brand_name: '品牌11' });
  await new Promise((r) => setTimeout(r, 15));
  elements.get('factCardsStatusFilter').value = 'active';
  const p3 = GEO.submitFactCardAiDraftForm();
  genDeferred.resolve({ message: '已从《客户产品手册.pptx》抽取 2 条品牌事实卡草稿', data: { created_count: 2 } });
  assert.equal(await p3, true);
  assert.match(elements.get('factCardAiMessage').textContent, /抽取 2 条/);
  assert.equal(elements.get('factCardsStatusFilter').value, 'draft');
});

test('returning to #projects view reloads ready knowledge documents for AI fact-card draft extraction', async () => {
  let docs = [];
  const { elements, GEO } = createHarness({
    selectedProject: { id: 11, name: '项目11', brand_name: '品牌11' },
    api: async (path) => {
      if (path.endsWith('/fact-cards')) {
        return {
          project: { id: 11, name: '项目11', brand_name: '品牌11' },
          summary: { active_ground_truth_count: 0, needs_revalidation_count: 0, expired_count: 0, third_party_evidence_count: 0, self_reported_evidence_count: 0, public_exportable_count: 0 },
          knowledge_documents: docs,
          data: [],
        };
      }
      if (path.endsWith('/fact-audits')) return { data: [] };
      return { data: [] };
    },
  });

  await new Promise((r) => setTimeout(r, 15));
  assert.equal(elements.get('factCardAiGenerateButton').disabled, true);
  assert.match(elements.get('factCardAiDocSelect').innerHTML, /暂无已就绪知识库文档/);

  // 模拟用户在企业知识库上传新文档并解析完成，再通过侧栏切回 #projects 视图。
  docs = [{ id: 12, title: '产品版本日志.xlsx', status: 'ready', chunk_count: 2 }];
  assert.ok((GEO.__viewLoaders.projects || []).length >= 1, 'geo-fact-cards.js 必须注册 projects 视图加载器');
  await Promise.all(GEO.runViewLoaders('projects'));

  assert.equal(elements.get('factCardAiGenerateButton').disabled, false);
  assert.match(elements.get('factCardAiDocSelect').innerHTML, /#12 · 产品版本日志\.xlsx/);
  assert.equal(elements.get('factCardAiDocSelect').value, '12');
});

test('exportPublicFactCards authenticates via GEO.authHeaders (Authorization + X-Tenant) instead of nonexistent GEO.buildHeaders', async () => {
  const seenFetches = [];
  const { elements, anchors, GEO } = createHarness({
    selectedProject: { id: 11, name: '项目11', brand_name: '品牌11' },
    fetch: async (url, init) => {
      seenFetches.push({ url, init });
      return {
        ok: true,
        status: 200,
        headers: { get: () => 'attachment; filename="yanji-geo-brand-fact-cards-project-11.json"' },
        blob: async () => ({ size: 256 }),
      };
    },
  });

  await new Promise((r) => setTimeout(r, 15));
  const ok = await GEO.exportPublicFactCards('json');
  assert.equal(ok, true);
  assert.equal(seenFetches.length, 1);
  assert.equal(seenFetches[0].url, '/api/v1/projects/11/fact-cards/export/json');
  assert.equal(seenFetches[0].init.headers.Authorization, 'Bearer tok_test_fact_cards');
  assert.equal(seenFetches[0].init.headers['X-Tenant'], 'alpha');
  assert.equal(anchors[0].download, 'yanji-geo-brand-fact-cards-project-11.json');
  assert.match(elements.get('factCardsExportMessage').textContent, /已导出公开事实卡/);
});

test('penetration funnel renders KPIs, honest legacy/unverifiable states, filters bottlenecks, blocks unsafe URLs, and escapes XSS', async () => {
  assert.match(routesPhp, /projects\/\{projectId\}\/fact-cards\/penetration-funnel/);
  const modulePos = projectBlade.indexOf('id="factPenetrationModule"');
  const nextSectionPos = projectBlade.indexOf('id="projectRemediationSection"');
  assert.ok(modulePos > 0 && nextSectionPos > modulePos, '#factPenetrationModule must sit inside #projectFactCardsSection before #projectRemediationSection');
  assert.doesNotMatch(projectBlade.slice(modulePos, nextSectionPos), /\sstyle\s*=/i, 'Blade template for penetration funnel must have zero inline styles');

  const samplePayload = {
    funnel: {
      active_cards_count: 2,
      excluded_cards_count: 1,
      site_covered_count: 1,
      site_coverage_rate: null,
      publication_covered_count: 1,
      publication_coverage_rate: 0.5,
      any_public_covered_count: 1,
      any_public_coverage_rate: 0.5,
      ai_consistent_cards_count: 1,
      ai_consistent_rate: 0.5,
      conflict_cards_count: 0,
    },
    sources: {
      site_audit: { status: 'legacy_snapshot', audit_id: 10, has_blindspot: false },
      publication_checks: {
        status: 'evaluated',
        readable_with_presence_count: 2,
        legacy_readable_count: 0,
        unverifiable_blocked_count: 1,
        error_count: 0,
      },
      fact_audit: { status: 'evaluated', audit_run_id: 20, checked_runs_count: 3 },
    },
    disclaimers: {
      non_causal: '同期只读观测对齐。',
      evidence_boundary: '旧版快照单列提示补跑。',
      unverifiable_boundary: '不可验证链接不计入缺失。',
    },
    cards: [
      {
        id: 1,
        fact_type: 'official_website',
        fact_type_label: '官网与域名',
        subject: '星澜科技',
        predicate: '官方网站',
        fact_value: 'https://xinglan.example.com',
        version_number: 1,
        site: { status: 'legacy_snapshot', surface: null, conflict_count: 0 },
        publications: {
          status: 'matched',
          matched_count: 1,
          readable_total: 2,
          drift_count: 0,
          matched_urls: [
            { url: 'https://media.example.com/ok', page_title: '<script>alert(1)</script>报道' },
            { url: 'javascript:alert(2)', page_title: '恶意链接' },
          ],
        },
        ai: { status: 'consistent', consistent_runs: 2, suspected_error_runs: 0, needs_verification_runs: 0, not_mentioned_runs: 1, confirmed_hallucination_runs: 0 },
        bottleneck: 'penetrated_to_ai',
        bottleneck_label: '已穿透至 AI',
        next_action_hint: '持续周期复核。',
      },
      {
        id: 2,
        fact_type: 'metric_claim',
        fact_type_label: '关键参数',
        subject: '星澜科技',
        predicate: '响应时长',
        fact_value: '50 ms',
        version_number: 1,
        site: { status: 'legacy_snapshot', surface: null, conflict_count: 0 },
        publications: { status: 'missing', matched_count: 0, readable_total: 2, drift_count: 0, matched_urls: [] },
        ai: { status: 'not_mentioned', consistent_runs: 0, suspected_error_runs: 0, needs_verification_runs: 0, not_mentioned_runs: 3, confirmed_hallucination_runs: 0 },
        bottleneck: 'missing_on_public_surfaces',
        bottleneck_label: '公网未写出',
        next_action_hint: '在官网与稿件补充纯文本。',
      },
    ],
  };

  const { elements } = createHarness({
    selectedProject: { id: 11, name: '星澜项目', brand_name: '星澜科技' },
    api: async (path) => {
      if (path.endsWith('/fact-cards/penetration-funnel')) return samplePayload;
      if (path.endsWith('/fact-cards')) return { project: { id: 11, brand_name: '星澜科技' }, summary: {}, knowledge_documents: [], data: [] };
      return { data: [] };
    },
  });

  await new Promise((r) => setTimeout(r, 15));

  const gridHtml = elements.get('factPenetrationFunnelGrid').innerHTML;
  assert.match(gridHtml, /旧快照待补跑/);
  assert.match(gridHtml, />—</);
  assert.match(gridHtml, /50%/);
  assert.match(elements.get('factPenetrationSourcesBar').textContent, /不可验证 1 篇（不计入缺失）/);

  const listHtml = elements.get('factPenetrationList').innerHTML;
  assert.match(listHtml, /href="https:\/\/media\.example\.com\/ok"/);
  assert.doesNotMatch(listHtml, /javascript:/i);
  assert.match(listHtml, /\[非公开 http\(s\) 链接已拦截\]/);
  assert.doesNotMatch(listHtml, /<script>/i);
  assert.match(listHtml, /&lt;script&gt;/);

  // 瓶颈筛选器只保留匹配卡片。
  elements.get('factPenetrationFilter').value = 'missing_on_public_surfaces';
  elements.get('factPenetrationFilter').dispatch('change');
  const filteredHtml = elements.get('factPenetrationList').innerHTML;
  assert.match(filteredHtml, /响应时长/);
  assert.doesNotMatch(filteredHtml, /官方网站/);
});

test('penetration funnel discards late responses after switching projects (verified with guard mutation)', async () => {
  const runScenario = async (sourceOverride) => {
    const slowA = deferred();
    const h = createHarness({
      selectedProject: null,
      sourceOverride,
      api: (path) => {
        if (path === '/api/v1/projects/11/fact-cards/penetration-funnel') return slowA.promise;
        if (path === '/api/v1/projects/22/fact-cards/penetration-funnel') {
          return Promise.resolve({
            funnel: { active_cards_count: 1, excluded_cards_count: 0, site_covered_count: 1, site_coverage_rate: 1, publication_covered_count: 0, publication_coverage_rate: null, ai_consistent_cards_count: 0, ai_consistent_rate: null, conflict_cards_count: 0 },
            sources: { site_audit: { status: 'evaluated', audit_id: 22 }, publication_checks: { status: 'none' }, fact_audit: { status: 'none' } },
            disclaimers: {},
            cards: [{ id: 2201, subject: '乙品牌', predicate: '当前项目事实', fact_value: 'B值', version_number: 1, site: { status: 'matched', surface: 'page_text', conflict_count: 0 }, publications: { status: 'not_checked', matched_count: 0, readable_total: 0, drift_count: 0, matched_urls: [] }, ai: { status: 'not_audited', consistent_runs: 0, suspected_error_runs: 0, needs_verification_runs: 0, not_mentioned_runs: 0, confirmed_hallucination_runs: 0 }, bottleneck: 'pending_evidence', bottleneck_label: '待补证据', next_action_hint: '' }],
          });
        }
        if (path.endsWith('/fact-cards')) return Promise.resolve({ project: { id: 0, brand_name: '' }, summary: {}, knowledge_documents: [], data: [] });
        return Promise.resolve({ data: [] });
      },
    });

    h.GEO.renderProjectHome({ id: 11, name: '甲项目', brand_name: '甲品牌' });
    h.GEO.renderProjectHome({ id: 22, name: '乙项目', brand_name: '乙品牌' });
    await new Promise((r) => setTimeout(r, 15));
    assert.match(h.elements.get('factPenetrationList').innerHTML, /乙品牌/);

    slowA.resolve({
      funnel: { active_cards_count: 1, excluded_cards_count: 0, site_covered_count: 1, site_coverage_rate: 1, publication_covered_count: 0, publication_coverage_rate: null, ai_consistent_cards_count: 0, ai_consistent_rate: null, conflict_cards_count: 0 },
      sources: { site_audit: { status: 'evaluated', audit_id: 11 }, publication_checks: { status: 'none' }, fact_audit: { status: 'none' } },
      disclaimers: {},
      cards: [{ id: 1101, subject: '迟到的甲品牌穿透旧数据', predicate: '旧项目', fact_value: 'A值', version_number: 1, site: { status: 'matched', surface: 'page_text', conflict_count: 0 }, publications: { status: 'not_checked', matched_count: 0, readable_total: 0, drift_count: 0, matched_urls: [] }, ai: { status: 'not_audited', consistent_runs: 0, suspected_error_runs: 0, needs_verification_runs: 0, not_mentioned_runs: 0, confirmed_hallucination_runs: 0 }, bottleneck: 'pending_evidence', bottleneck_label: '待补证据', next_action_hint: '' }],
    });
    await new Promise((r) => setTimeout(r, 15));
    return h.elements.get('factPenetrationList').innerHTML;
  };

  const guarded = await runScenario(scriptSource);
  assert.match(guarded, /乙品牌/);
  assert.doesNotMatch(guarded, /迟到的甲品牌穿透旧数据/);

  const targetExpr = 'if (isStaleScope(scope, reqId, penetrationRequestId)) return null;';
  assert.ok(scriptSource.includes(targetExpr), 'penetrationRequestId stale-scope guard must exist');
  const unguarded = await runScenario(scriptSource.replace(targetExpr, 'if (false) return null;'));
  assert.match(unguarded, /迟到的甲品牌穿透旧数据/, 'Without guard, late Project A penetration payload overwrites Project B');
});
