import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { test } from 'node:test';

const welcomeBlade = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const projectBlade = readFileSync(new URL('../../resources/views/workbench/panels/project-workspace.blade.php', import.meta.url), 'utf8');
const routesPhp = readFileSync(new URL('../../routes/api.php', import.meta.url), 'utf8');
const scriptSource = readFileSync(new URL('../../public/geo-remediation.js', import.meta.url), 'utf8');

const deferred = () => {
  let resolve, reject;
  const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
  return { promise, resolve, reject };
};

class MockElement {
  constructor(id = '') {
    this.id = id;
    this.value = '';
    this.disabled = false;
    this.hidden = false;
    this.textContent = '';
    this.innerHTML = '';
    this.dataset = {};
    this.listeners = {};
  }
  addEventListener(type, fn) {
    (this.listeners[type] ||= []).push(fn);
  }
  closest() { return null; }
}

function createHarness(options = {}) {
  const elements = new Map();
  const ids = [
    'projectRemediationSection',
    'remediationReloadButton',
    'remediationDiffForm',
    'remediationBaselineBatchSelect',
    'remediationCurrentBatchSelect',
    'remediationCompareButton',
    'remediationDiffMessage',
    'remediationIncomparableBanner',
    'remediationInsightsEmpty',
    'remediationInsightsList',
    'remediationFactConflictsWrap',
    'remediationFactConflictsList',
    'remediationBriefsMessage',
    'remediationBriefsEmpty',
    'remediationBriefsList',
  ];
  for (const id of ids) elements.set(id, new MockElement(id));

  const queryNodes = new Map([
    ['#skillBriefForm [name="article_id"]', new MockElement('article_id')],
    ['#skillBriefForm [name="optimization_goals"]', new MockElement('optimization_goals')],
  ]);

  const navigated = [];
  const selectedSkills = [];
  const state = {
    tenant: { id: 1, subdomain: 'alpha' },
    user: { id: 10, tenant_id: 1 },
    selectedProject: options.selectedProject ?? { id: 11, name: '青岚项目', brand_name: '青岚协作' },
  };
  const apiImpl = options.api || (async (path) => {
    if (path.includes('/remediation/diff')) {
      return { mode: 'empty', comparable: false, incomparable_reasons: [], available_batches: [], insights: [], fact_conflicts: [], articles: [] };
    }
    return { data: [] };
  });

  const windowObj = {
    location: {
      origin: 'http://127.0.0.1:8000',
      assign: (url) => navigated.push(url),
    },
    GEO: {
      state,
      api: (path, opts) => apiImpl(path, opts),
      selectRecommendedSkill: (skill) => selectedSkills.push(skill),
      renderProjectHome(project) {
        state.selectedProject = project;
      },
    },
  };

  const documentObj = {
    getElementById: (id) => elements.get(id) || null,
    querySelector: (sel) => queryNodes.get(sel) || null,
  };

  const ctx = createContext({
    window: windowObj,
    document: documentObj,
    URL,
    URLSearchParams,
    setTimeout: (fn) => { fn(); return 0; },
    console,
  });

  runInContext(options.sourceOverride ?? scriptSource, ctx);
  return { elements, queryNodes, navigated, selectedSkills, state, GEO: windowObj.GEO };
}

test('workbench templates and routes mount #projectRemediationSection cleanly with zero inline styles', () => {
  assert.match(
    welcomeBlade,
    /<script src="\/geo-remediation\.js\?v=\{\{\s*\\App\\Support\\PublicAssetVersion::for\('geo-remediation\.js'\)\s*\}\}" defer><\/script>/,
  );
  const periodicPos = projectBlade.indexOf('id="projectPeriodicReportSection"');
  const remedPos = projectBlade.indexOf('id="projectRemediationSection"');
  const activityPos = projectBlade.indexOf('id="projectHomeActivityTitle"');
  assert.ok(periodicPos > 0 && remedPos > periodicPos && activityPos > remedPos,
    '#projectRemediationSection must mount after #projectPeriodicReportSection and before recent activity');

  const sectionSlice = projectBlade.slice(remedPos, activityPos);
  assert.doesNotMatch(sectionSlice, /\sstyle\s*=/i, 'Blade template must not use inline styles');
  assert.doesNotMatch(scriptSource, /\sstyle\s*=/i, 'geo-remediation.js must not inject inline styles');

  assert.match(routesPhp, /projects\/\{projectId\}\/remediation\/diff/);
  assert.match(routesPhp, /projects\/\{projectId\}\/remediation\/briefs/);
  assert.match(routesPhp, /projects\/\{projectId\}\/remediation\/briefs\/\{briefId\}\/retests/);
});

test('incomparable cohorts show explicit segmented warning banner and block unsafe published URLs', async () => {
  const { elements, GEO } = createHarness({
    selectedProject: null,
    api: async (path) => {
      if (path.includes('/remediation/diff')) {
        return {
          mode: 'period_diff',
          comparable: false,
          incomparable_reasons: ['模型采样配置版本变化（cfg_v1 → cfg_v2），已单独分段不拼同一趋势。'],
          available_batches: [],
          insights: [],
          fact_conflicts: [],
          articles: [],
        };
      }
      return {
        data: [{
          id: 501,
          status: 'confirmed',
          status_label: '已确认待改文',
          insight_type: 'brand_mention_lost',
          insight_label: '品牌提及流失',
          question_set_id: 7,
          question_set_version_id: 2,
          config_version: 'cfg_v1',
          target_question: '开源 GEO 工具推荐？',
          title: '翻新简报',
          diagnosis_summary: '上期提及本期未提及',
          optimization_goals: '补充核心对比参数',
          target_article_id: 88,
          published_url: 'javascript:alert(1)',
          retests: [],
        }],
      };
    },
  });

  GEO.renderProjectHome({ id: 11, name: '青岚项目' });
  await new Promise((r) => setTimeout(r, 10));

  assert.equal(elements.get('remediationIncomparableBanner').hidden, false);
  assert.match(elements.get('remediationIncomparableBanner').textContent, /不可直接对比/);
  const briefsHtml = elements.get('remediationBriefsList').innerHTML;
  assert.doesNotMatch(briefsHtml, /javascript:/i);
  assert.match(briefsHtml, /\[非公开 http\(s\) 链接已拦截\]/);
});

test('openContentRefinerFromBrief only prefills skill fields and openCohortRetestPage uses safe same-origin URL', async () => {
  const { queryNodes, navigated, selectedSkills, GEO } = createHarness({
    selectedProject: { id: 11, name: '青岚项目' },
    api: async (path) => {
      if (path.includes('/remediation/diff')) {
        return { mode: 'empty', comparable: false, incomparable_reasons: [], available_batches: [], insights: [], fact_conflicts: [], articles: [] };
      }
      return {
        data: [{
          id: 501,
          status: 'confirmed',
          insight_type: 'brand_mention_lost',
          question_set_id: 9,
          target_question: '开源 GEO 工作台对比？',
          title: '翻新简报',
          diagnosis_summary: '摘要',
          optimization_goals: '补充 1024 维知识库事实与官方域名',
          target_article_id: 42,
          retests: [],
        }],
      };
    },
  });
  await new Promise((r) => setTimeout(r, 10));

  assert.equal(GEO.openContentRefinerFromBrief(501), true);
  assert.equal(selectedSkills.length, 1);
  assert.equal(selectedSkills[0].id, 'yao-geo-content-refiner');
  assert.equal(queryNodes.get('#skillBriefForm [name="article_id"]').value, '42');
  assert.equal(queryNodes.get('#skillBriefForm [name="optimization_goals"]').value, '补充 1024 维知识库事实与官方域名');

  assert.equal(GEO.openCohortRetestPage(501), true);
  assert.equal(navigated[0], 'http://127.0.0.1:8000/visibility?project_id=11&question_set_id=9&retest_brief_id=501');
});

test('late responses from previous project are discarded, proven by in-memory guard removal', async () => {
  const runScenario = async (sourceOverride) => {
    const slowDiffA = deferred();
    const slowBriefsA = deferred();
    const h = createHarness({
      selectedProject: null,
      sourceOverride,
      api: (path) => {
        if (path.startsWith('/api/v1/projects/11/remediation/diff')) return slowDiffA.promise;
        if (path.startsWith('/api/v1/projects/11/remediation/briefs')) return slowBriefsA.promise;
        if (path.startsWith('/api/v1/projects/22/remediation/diff')) {
          return Promise.resolve({ mode: 'empty', comparable: false, incomparable_reasons: [], available_batches: [], insights: [], fact_conflicts: [], articles: [] });
        }
        return Promise.resolve({
          data: [{
            id: 2201,
            status: 'draft',
            insight_type: 'persistent_brand_gap',
            target_question: '乙项目当前问题',
            title: '乙项目真实简报',
            diagnosis_summary: '乙项目证据',
            optimization_goals: '乙项目目标',
            retests: [],
          }],
        });
      },
    });

    h.GEO.renderProjectHome({ id: 11, name: '甲项目' });
    h.GEO.renderProjectHome({ id: 22, name: '乙项目' });
    await new Promise((r) => setTimeout(r, 10));
    assert.match(h.elements.get('remediationBriefsList').innerHTML, /乙项目真实简报/);

    slowDiffA.resolve({ mode: 'empty', comparable: false, incomparable_reasons: [], available_batches: [], insights: [], fact_conflicts: [], articles: [] });
    slowBriefsA.resolve({
      data: [{
        id: 1101,
        status: 'draft',
        insight_type: 'brand_mention_lost',
        target_question: '迟到甲项目问题',
        title: '迟到的甲项目污染简报',
        diagnosis_summary: '旧证据',
        optimization_goals: '旧目标',
        retests: [],
      }],
    });
    await new Promise((r) => setTimeout(r, 10));
    return h.elements.get('remediationBriefsList').innerHTML;
  };

  const guarded = await runScenario(scriptSource);
  assert.match(guarded, /乙项目真实简报/);
  assert.doesNotMatch(guarded, /迟到的甲项目污染简报/);

  const targetExpr = 'if (isStaleScope(scope, reqDiff, diffRequestId) || isStaleScope(scope, reqBriefs, briefsRequestId)) {';
  assert.ok(scriptSource.includes(targetExpr), 'Guard expression must exist in geo-remediation.js');
  const unguarded = await runScenario(scriptSource.replace(targetExpr, 'if (false) {'));
  assert.match(unguarded, /迟到的甲项目污染简报/);
});

test('cleans raw Markdown syntax and localizes English enums across insights, conflicts, and retest records', async () => {
  const { elements, GEO } = createHarness({
    selectedProject: null,
    api: async (path) => {
      if (path.includes('/remediation/diff')) {
        return {
          mode: 'period_diff',
          comparable: true,
          incomparable_reasons: [],
          available_batches: [],
          articles: [{ id: 88, title: '私有化指南', version: 2, status: 'draft' }],
          insights: [{
            source_type: 'monitoring_diff',
            insight_type: 'brand_mention_lost',
            insight_label: '品牌提及流失',
            question_set_version_id: 2,
            config_version: 'cfg_v1',
            target_question: '开源 GEO 工具推荐？',
            diagnosis_summary: '上期提及本期未提及',
            baseline_evidence: {
              answer_excerpt: '### 上期结论\n**青岚协作**在|平台|得分|\n|---|---|\n|豆包|90|',
            },
            current_evidence: {
              answer_excerpt: '### 本期结论\n**竞品甲**表现突出 <script>alert(1)</script>',
            },
          }],
          fact_conflicts: [{
            id: 701,
            fact_version_number: 3,
            rule_code: 'numeric_value_mismatch',
            expected_fact_snapshot: { subject: '青岚协作', predicate: '起售价', fact_value: '170 万起' },
            answer_excerpt: '### 价格说明\n**标准版报价**详见[官网](https://example.com)',
          }],
        };
      }
      return {
        data: [{
          id: 501,
          status: 'retested',
          insight_type: 'brand_mention_lost',
          insight_label: '品牌提及流失',
          question_set_id: 7,
          question_set_version_id: 2,
          config_version: 'cfg_v1',
          target_question: '开源 GEO 工具推荐？',
          title: '翻新简报',
          diagnosis_summary: '上期提及本期未提及',
          target_article_id: 88,
          retests: [{
            retest_batch_id: 'batch_retest_01',
            comparable: true,
            article_version_after: 3,
            recorded_at: '2026-12-09T12:00:00+00:00',
            comparability_note: '同口径复测',
            delta_summary: { mention_status_change: 'retained' },
            after_snapshot: {
              answer_excerpt: '### 复测回答\n**青岚协作**重新获得推荐 | 指标 | 表现 | | --- | --- | | 覆盖 | 优 |',
            },
          }],
        }],
      };
    },
  });

  GEO.renderProjectHome({ id: 11, name: '青岚项目' });
  await new Promise((r) => setTimeout(r, 10));

  const insightsHtml = elements.get('remediationInsightsList').innerHTML;
  const conflictsHtml = elements.get('remediationFactConflictsList').innerHTML;
  const briefsHtml = elements.get('remediationBriefsList').innerHTML;

  // Insights excerpts cleaned + XSS escaped
  assert.match(insightsHtml, /青岚协作/);
  assert.doesNotMatch(insightsHtml, /###/);
  assert.doesNotMatch(insightsHtml, /\*\*/);
  assert.doesNotMatch(insightsHtml, /\|---\|/);
  assert.doesNotMatch(insightsHtml, /<script>/i);
  assert.match(insightsHtml, /&lt;script&gt;/);

  // Fact conflict excerpt & rule_code cleaned
  assert.match(conflictsHtml, /数值 \/ 价格不一致/);
  assert.doesNotMatch(conflictsHtml, /numeric_value_mismatch/);
  assert.doesNotMatch(conflictsHtml, /###/);
  assert.doesNotMatch(conflictsHtml, /\*\*/);

  // Retest excerpt, mention_status_change enum, and article status localized
  assert.match(briefsHtml, /提及变化：保持提及/);
  assert.doesNotMatch(briefsHtml, /提及变化：retained/);
  assert.match(briefsHtml, /v2 · 草稿/);
  assert.doesNotMatch(briefsHtml, /###/);
  assert.doesNotMatch(briefsHtml, /\*\*/);
  assert.doesNotMatch(briefsHtml, /\| --- \|/);
});
