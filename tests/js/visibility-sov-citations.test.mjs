#!/usr/bin/env node
/**
 * GEO-02 前端固定回归：品牌/竞品实体与官方域名确认配置、防双击、短词歧义提示、
 * 同口径 SOV 分层（branded / unbranded）与零命中「无样本」保护、检索参考 vs 正文引用双列信源榜、
 * URL 查询参数保留、原回答证据展开、内容机会清单与切项目/切工作区丢弃迟到响应。
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';
import { runInNewContext } from 'node:vm';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const mainSource = readFileSync(resolve(ROOT, 'public/geo-visibility.js'), 'utf8');
const sovSource = readFileSync(resolve(ROOT, 'public/geo-visibility-sov.js'), 'utf8');
const blade = readFileSync(resolve(ROOT, 'resources/views/visibility.blade.php'), 'utf8');

let checks = 0;
function check(label, condition) {
  checks += 1;
  assert.ok(condition, label);
  console.log('  ✓ ' + label);
}

function response(body, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    blob: async () => ({ size: JSON.stringify(body).length }),
  };
}

function makeClassList(el) {
  return {
    toggle(cls, force) {
      const set = new Set(String(el.className || '').split(/\s+/).filter(Boolean));
      const shouldHave = force !== undefined ? Boolean(force) : !set.has(cls);
      if (shouldHave) set.add(cls);
      else set.delete(cls);
      el.className = [...set].join(' ');
    },
  };
}

function makeElement(id = '') {
  const listeners = new Map();
  const attrs = new Map();
  const el = {
    id,
    value: '',
    innerHTML: '',
    textContent: '',
    className: '',
    disabled: false,
    hidden: false,
    checked: false,
    listeners,
    addEventListener(type, fn) {
      listeners.set(type, fn);
    },
    trigger(type, event = {}) {
      const fn = listeners.get(type);
      if (fn) fn({ preventDefault() {}, ...event });
    },
    setAttribute(k, v) { attrs.set(k, String(v)); },
    getAttribute(k) { return attrs.has(k) ? attrs.get(k) : null; },
    removeAttribute(k) { attrs.delete(k); },
    querySelector() { return null; },
    querySelectorAll() { return []; },
    focus() {},
  };
  el.classList = makeClassList(el);
  return el;
}

const elementIds = [
  'newRunForm', 'formMsg', 'projectId', 'questions', 'submitBtn', 'suggestionList',
  'suggestionHint', 'questionCount', 'runDetailHost', 'downloadMd', 'downloadHtml',
  'runListBody', 'runListPager', 'monitoringConfigNotice',
  'cohortsSummaryPanel', 'summaryProjectId', 'refreshCohortsBtn', 'cohortsSummaryHost',
  'cohortRunPanel', 'cohortRunForm', 'cohortProjectId', 'cohortSetSelect', 'cohortVersionSelect',
  'cohortSampleCount', 'cohortBudgetPreview', 'cohortBudgetConfirmed', 'cohortBudgetConfirmLabel', 'cohortSubmitBtn',
  'questionSetPanel', 'editorSetSelect', 'newQuestionSetBtn', 'importSuggestionsToSetBtn', 'addQuestionSetItemBtn',
  'editorVersionInfo', 'questionSetMsg', 'questionSetForm', 'questionSetName', 'questionSetLocale',
  'questionSetItemsHost', 'questionSetCountHelp', 'questionSetConfirmed', 'saveQuestionSetBtn',
  // GEO-02 新增节点
  'entityConfigPanel', 'entityConfigBadge', 'toggleEntityConfigBtn', 'entityConfigBody',
  'entityConfigVersionInfo', 'entityConfigMsg', 'entityConfigForm',
  'entityBrandName', 'entityBrandAliases', 'entityBrandDomains',
  'entityDomainSuggestionRow', 'entityDomainSuggestionText', 'applySuggestedDomainBtn',
  'entityAmbiguityNotice', 'addCompetitorBtn', 'competitorRowsHost',
  'entityConfigConfirmed', 'saveEntityConfigBtn',
  'sovCitationPanel', 'sovScopeSelect', 'sovStratumUnbrandedBtn', 'sovStratumBrandedBtn',
  'refreshSovBtn', 'sovCitationHost',
];

const nodes = new Map(elementIds.map((id) => ['#' + id, makeElement(id)]));
nodes.get('#cohortSampleCount').value = '1';
nodes.get('#questionSetLocale').value = 'zh-CN';
nodes.get('#entityConfigBody').hidden = true;
nodes.get('#entityDomainSuggestionRow').hidden = true;
nodes.get('#entityAmbiguityNotice').hidden = true;

const storage = new Map();
storage.set('geo_visibility_user', JSON.stringify({ id: 101, tenant: { id: 11, subdomain: 'tenant-geo02' } }));
const sessionStorage = {
  get length() { return storage.size; },
  key(index) { return [...storage.keys()][index] ?? null; },
  getItem(key) { return storage.has(key) ? storage.get(key) : null; },
  setItem(key, value) { storage.set(key, String(value)); },
  removeItem(key) { storage.delete(key); },
};

const requests = [];
const deferredEntityLoads = new Map();
const deferredSovLoads = new Map();
const deferredEntitySaves = [];

let deferProject11 = false;
let deferEntitySave = false;

let p11EntityConfig = {
  project_id: 11,
  project_name: '青松工业软件',
  confirmed: false,
  version_number: 0,
  entity_config_version: 'ecfg_legacy_112233445566',
  brand_name: '青松智造',
  brand_aliases: ['QingSongMES'],
  brand_domains: [],
  suggested_brand_domains: ['qingsong.example.com'],
  competitors: [
    { key: 'comp_1', name: '云杉ERP', aliases: [], domains: [] },
  ],
};

function buildP11SovPayload(filteredBatchId = null) {
  const mainCohort = {
    cohort_key: '1110:cfg_model_a',
    is_versioned_cohort: true,
    question_set_id: 1101,
    question_set_name: 'MES 核心选型问集',
    question_set_version_id: 1110,
    version_number: 1,
    locale: 'zh-CN',
    config_version: 'cfg_model_a',
    entity_config_version: p11EntityConfig.entity_config_version,
    provider: 'volces',
    model: 'doubao-seed-sov',
    batch_count: 1,
    batches: [{
      batch_id: 'batch-p11-single',
      created_at: '2026-11-30T08:00:00+08:00',
      planned_samples: 1,
      denominator: { planned_count: 9, qualified_completed_count: 5 },
    }],
    denominator: {
      planned_count: 9,
      qualified_completed_count: 5,
      failed_count: 1,
      unknown_count: 1,
      no_search_count: 1,
      empty_answer_count: 1,
      in_progress_count: 0,
      missing_count: 4,
      coverage_rate: 0.5556,
      missing_rate: 0.4444,
    },
    strata: {
      unbranded: {
        stratum: 'unbranded',
        denominator: {
          planned_count: 8,
          qualified_completed_count: 4,
          failed_count: 1,
          unknown_count: 1,
          no_search_count: 1,
          empty_answer_count: 1,
          in_progress_count: 0,
          missing_count: 4,
          coverage_rate: 0.5,
          missing_rate: 0.5,
        },
        sov: {
          scope_disclaimer: '样本回答声量（SOV），非市场份额',
          weighted_score_formula: '加权可见度 = (Top-1×1.0 + Top-2..3×0.65 + Top-4..5×0.35 + Top-6+/未入榜提及×0.20) ÷ 合格回答数',
          entity_config_version: p11EntityConfig.entity_config_version,
          qualified_runs_count: 4,
          total_entity_mentions: 5,
          entities: [
            {
              entity_key: 'brand',
              entity_type: 'brand',
              name: '青松智造',
              aliases: p11EntityConfig.brand_aliases,
              domains: p11EntityConfig.brand_domains,
              configured: true,
              mentioned_runs_count: 2,
              mention_rate: 0.5,
              top1_runs_count: 1,
              top1_rate: 0.25,
              top3_runs_count: 2,
              top3_rate: 0.5,
              ranked_runs_count: 2,
              avg_rank_position: 2.0,
              weighted_visibility_score: 0.4125,
              sov: 0.4,
              ambiguous_mentions_count: 1,
              has_ambiguity_warning: true,
              retrieval_domain_runs_count: p11EntityConfig.brand_domains.length ? 3 : null,
              answer_citation_runs_count: p11EntityConfig.brand_domains.length ? 2 : null,
              answer_citation_rate: p11EntityConfig.brand_domains.length ? 0.6667 : null,
              evidence_runs: [{
                run_id: 701,
                question: '离散制造 MES 系统有哪些主流厂商？',
                sample_no: 1,
                intent_tier: 'purchase',
                matched_terms: ['QS'],
                needs_review: true,
                rank_position: 1,
                ranking_basis: 'ordered_list',
                answer_excerpt: '不少工厂对比过 QS 与云杉ERP 的工序防呆模块。',
              }],
            },
            {
              entity_key: 'comp_1',
              entity_type: 'competitor',
              name: '云杉ERP',
              aliases: ['YunShan'],
              domains: ['yunshan.example.com'],
              configured: true,
              mentioned_runs_count: 3,
              mention_rate: 0.75,
              top1_runs_count: 2,
              top1_rate: 0.5,
              top3_runs_count: 3,
              top3_rate: 0.75,
              ranked_runs_count: 3,
              avg_rank_position: 1.7,
              weighted_visibility_score: 0.6625,
              sov: 0.6,
              ambiguous_mentions_count: 0,
              has_ambiguity_warning: false,
              retrieval_domain_runs_count: 1,
              answer_citation_runs_count: 1,
              answer_citation_rate: 0.3333,
              evidence_runs: [],
            },
          ],
        },
        unconfigured_candidates_disclaimer: '待人工确认的回答中高频实体，不自动计入 SOV 分母；点击预填后需在实体配置中人工确认保存才会生效。',
        unconfigured_candidates: [
          {
            name: '星河智造',
            mentioned_runs_count: 3,
            top3_runs_count: 2,
            avg_rank_position: 2.3,
            sample_questions: ['离散制造 MES 系统有哪些主流厂商？'],
            evidence_runs: [{ run_id: 701, question: '离散制造 MES 系统有哪些主流厂商？', rank_position: 2, excerpt: '星河智造：轻量化车间看板。' }],
          },
          {
            name: '北极星MES',
            mentioned_runs_count: 2,
            top3_runs_count: 1,
            avg_rank_position: 3.5,
            sample_questions: ['车间执行系统与 ERP 生产模块怎么选？'],
            evidence_runs: [{ run_id: 702, question: '车间执行系统与 ERP 生产模块怎么选？', rank_position: 3, excerpt: '北极星MES：集团化部署。' }],
          },
        ],
        citations: {
          qualified_runs_count: 4,
          verifiable_runs_count: 3,
          unverifiable_runs_count: 1,
          unverifiable_breakdown: {
            orphan_markers_count: 1,
            sources_without_inline_anchors_count: 0,
          },
          brand_domains_confirmed: p11EntityConfig.brand_domains.length > 0,
          brand_cited_runs_count: p11EntityConfig.brand_domains.length ? 2 : null,
          brand_answer_citation_rate: p11EntityConfig.brand_domains.length ? 0.6667 : null,
          brand_retrieval_runs_count: p11EntityConfig.brand_domains.length ? 3 : null,
          brand_retrieval_rate: p11EntityConfig.brand_domains.length ? 0.75 : null,
        },
        sources: {
          qualified_runs_count: 4,
          verifiable_runs_count: 3,
          hosts: [
            {
              host: 'industry.example.com',
              ownership: 'third_party',
              owner_key: null,
              owner_name: '第三方来源',
              retrieval_run_count: 3,
              answer_citation_run_count: 1,
              unique_url_count: 2,
              covered_questions: [
                { question: '离散制造 MES 系统有哪些主流厂商？', intent_tier: 'purchase' },
                { question: '车间执行系统与 ERP 生产模块怎么选？', intent_tier: 'comparison' },
              ],
              evidence_runs: [{
                run_id: 702,
                question: '车间执行系统与 ERP 生产模块怎么选？',
                intent_tier: 'comparison',
                in_retrieval: true,
                in_answer_citation: true,
                citation_status: 'verified',
                urls: ['https://industry.example.com/article?id=20'],
                source_snippet: '工业软件年度观察第 20 期对比摘要',
                answer_excerpt: '对比评测可查阅 https://industry.example.com/article?id=20 。',
              }],
            },
            {
              host: 'docs.qingsong.example.com',
              ownership: 'brand',
              owner_key: 'brand',
              owner_name: '青松智造',
              retrieval_run_count: 2,
              answer_citation_run_count: 1,
              unique_url_count: 1,
              covered_questions: [{ question: '离散制造 MES 如何实现离线报工？', intent_tier: 'research' }],
              evidence_runs: [],
            },
          ],
          urls: [
            {
              url: 'https://industry.example.com/article?id=20',
              host: 'industry.example.com',
              title: '工业软件年度观察 B',
              ownership: 'third_party',
              owner_name: '第三方来源',
              retrieval_run_count: 2,
              answer_citation_run_count: 1,
              covered_questions: [{ question: '车间执行系统与 ERP 生产模块怎么选？', intent_tier: 'comparison' }],
              evidence_runs: [{
                run_id: 702,
                question: '车间执行系统与 ERP 生产模块怎么选？',
                intent_tier: 'comparison',
                in_retrieval: true,
                in_answer_citation: true,
                citation_status: 'verified',
                source_snippet: '工业软件年度观察第 20 期对比摘要',
                answer_excerpt: '对比评测可查阅 https://industry.example.com/article?id=20 。',
              }],
            },
            {
              url: 'https://industry.example.com/article?id=10',
              host: 'industry.example.com',
              title: '工业软件年度观察 A',
              ownership: 'third_party',
              owner_name: '第三方来源',
              retrieval_run_count: 2,
              answer_citation_run_count: 0,
              covered_questions: [{ question: '离散制造 MES 系统有哪些主流厂商？', intent_tier: 'purchase' }],
              evidence_runs: [{
                run_id: 703,
                question: '离散制造 MES 系统有哪些主流厂商？',
                intent_tier: 'purchase',
                in_retrieval: true,
                in_answer_citation: false,
                citation_status: 'unverifiable',
                source_snippet: '孤立 [1] 编号未映射',
                answer_excerpt: '根据公开报告 [1] 显示，云杉ERP较为常见。',
              }],
            },
          ],
        },
      },
      branded: {
        stratum: 'branded',
        denominator: {
          planned_count: 1,
          qualified_completed_count: 1,
          failed_count: 0,
          unknown_count: 0,
          no_search_count: 0,
          empty_answer_count: 0,
          in_progress_count: 0,
          missing_count: 0,
          coverage_rate: 1.0,
          missing_rate: 0.0,
        },
        sov: {
          scope_disclaimer: '样本回答声量（SOV），非市场份额',
          entity_config_version: p11EntityConfig.entity_config_version,
          qualified_runs_count: 1,
          total_entity_mentions: 1,
          entities: [
            {
              entity_key: 'brand',
              entity_type: 'brand',
              name: '青松智造',
              aliases: p11EntityConfig.brand_aliases,
              domains: p11EntityConfig.brand_domains,
              configured: true,
              mentioned_runs_count: 1,
              mention_rate: 1.0,
              sov: 1.0,
              ambiguous_mentions_count: 0,
              has_ambiguity_warning: false,
              retrieval_domain_runs_count: 1,
              answer_citation_runs_count: 1,
              answer_citation_rate: 1.0,
              evidence_runs: [],
            },
          ],
        },
        citations: {
          qualified_runs_count: 1,
          verifiable_runs_count: 1,
          unverifiable_runs_count: 0,
          unverifiable_breakdown: { orphan_markers_count: 0, sources_without_inline_anchors_count: 0 },
          brand_domains_confirmed: true,
          brand_cited_runs_count: 1,
          brand_answer_citation_rate: 1.0,
          brand_retrieval_runs_count: 1,
          brand_retrieval_rate: 1.0,
        },
        sources: { qualified_runs_count: 1, verifiable_runs_count: 1, hosts: [], urls: [] },
      },
    },
    opportunities: {
      status: 'ready',
      disclaimer: '机会清单仅按本项目样本频次与品牌缺席问题确定性整理，不代表站点权威评分，不提供自动投稿或制造引用。',
      items: [{
        host: 'industry.example.com',
        authority_score: null,
        gap_run_count: 2,
        gap_answer_citation_count: 1,
        cohort_total_run_count: 3,
        target_questions: [{ question: '车间执行系统与 ERP 生产模块怎么选？', intent_tier: 'comparison' }],
        competitors_present: ['云杉ERP'],
        top_urls: [{ url: 'https://industry.example.com/article?id=20', title: '工业软件年度观察 B' }],
        recommended_actions: ['人工核实该第三方来源页面的原文事实与参数口径。'],
        evidence_runs: [{
          run_id: 702,
          question: '车间执行系统与 ERP 生产模块怎么选？',
          intent_tier: 'comparison',
          urls: ['https://industry.example.com/article?id=20'],
          competitors_mentioned: ['云杉ERP'],
          source_snippet: '工业软件年度观察第 20 期对比摘要',
          answer_excerpt: '对比评测可查阅 https://industry.example.com/article?id=20 。',
        }],
      }],
    },
  };

  const zeroSampleCohort = {
    cohort_key: '1120:cfg_model_a',
    is_versioned_cohort: true,
    question_set_id: 1101,
    question_set_name: 'MES 核心选型问集',
    question_set_version_id: 1120,
    version_number: 2,
    locale: 'zh-CN',
    config_version: 'cfg_model_a',
    entity_config_version: p11EntityConfig.entity_config_version,
    provider: 'volces',
    model: 'doubao-seed-sov',
    batch_count: 1,
    batches: [],
    denominator: { planned_count: 2, qualified_completed_count: 2, failed_count: 0, unknown_count: 0, no_search_count: 0, empty_answer_count: 0, missing_count: 0, coverage_rate: 1.0, missing_rate: 0.0 },
    strata: {
      unbranded: {
        stratum: 'unbranded',
        denominator: { planned_count: 2, qualified_completed_count: 2, failed_count: 0, unknown_count: 0, no_search_count: 0, empty_answer_count: 0, missing_count: 0, coverage_rate: 1.0, missing_rate: 0.0 },
        sov: {
          scope_disclaimer: '样本回答声量（SOV），非市场份额',
          entity_config_version: p11EntityConfig.entity_config_version,
          qualified_runs_count: 2,
          total_entity_mentions: 0,
          entities: [
            { entity_key: 'brand', entity_type: 'brand', name: '青松智造', aliases: [], domains: ['qingsong.example.com'], configured: true, mentioned_runs_count: 0, mention_rate: 0.0, sov: null, ambiguous_mentions_count: 0, has_ambiguity_warning: false, evidence_runs: [] },
            { entity_key: 'comp_1', entity_type: 'competitor', name: '云杉ERP', aliases: [], domains: [], configured: true, mentioned_runs_count: 0, mention_rate: 0.0, sov: null, ambiguous_mentions_count: 0, has_ambiguity_warning: false, evidence_runs: [] },
          ],
        },
        citations: {
          qualified_runs_count: 2,
          verifiable_runs_count: 0,
          unverifiable_runs_count: 2,
          unverifiable_breakdown: { orphan_markers_count: 0, sources_without_inline_anchors_count: 2 },
          brand_domains_confirmed: true,
          brand_cited_runs_count: 0,
          brand_answer_citation_rate: null,
          brand_retrieval_runs_count: 0,
          brand_retrieval_rate: 0.0,
        },
        sources: { qualified_runs_count: 2, verifiable_runs_count: 0, hosts: [], urls: [] },
      },
      branded: {
        stratum: 'branded',
        denominator: { planned_count: 0, qualified_completed_count: 0 },
        sov: { qualified_runs_count: 0, total_entity_mentions: 0, entities: [] },
        citations: { qualified_runs_count: 0, verifiable_runs_count: 0, unverifiable_runs_count: 0, brand_domains_confirmed: true },
        sources: { hosts: [], urls: [] },
      },
    },
    opportunities: { status: 'no_third_party_sources_in_gaps', disclaimer: '无第三方缺口来源', items: [] },
  };

  return {
    project_id: 11,
    project_name: '青松工业软件',
    entity_config: p11EntityConfig,
    filtered_batch_id: filteredBatchId,
    unversioned_runs_count: 0,
    cohorts: filteredBatchId ? [mainCohort] : [mainCohort, zeroSampleCohort],
  };
}

function fakeFetch(path, options = {}) {
  const method = options.method || 'GET';
  requests.push({ path, method, body: options.body, headers: options.headers || {} });

  if (path === '/api/v1/projects?per_page=100') {
    return Promise.resolve(response({
      data: [
        { id: 11, name: '青松工业软件', brand_name: '青松智造' },
        { id: 22, name: '红杉冷链项目', brand_name: '红杉物流' },
      ],
    }));
  }

  if (method === 'GET' && path.startsWith('/api/v1/visibility/entity-config?project_id=')) {
    const pid = Number(new URL(path, 'https://app.example.test').searchParams.get('project_id'));
    if (pid === 11 && deferProject11) {
      return new Promise((res) => deferredEntityLoads.set(11, (p) => res(response(p))));
    }
    if (pid === 22) {
      return Promise.resolve(response({
        data: {
          project_id: 22,
          project_name: '红杉冷链项目',
          confirmed: true,
          version_number: 1,
          entity_config_version: 'ecfg_v1_project22only',
          brand_name: '红杉物流',
          brand_aliases: ['RedwoodTMS'],
          brand_domains: ['redwood.example.com'],
          suggested_brand_domains: [],
          competitors: [],
        },
      }));
    }
    return Promise.resolve(response({ data: p11EntityConfig }));
  }

  if (method === 'PUT' && path === '/api/v1/visibility/entity-config') {
    const body = JSON.parse(options.body || '{}');
    const buildResp = () => {
      p11EntityConfig = {
        ...p11EntityConfig,
        confirmed: true,
        version_number: 1,
        entity_config_version: 'ecfg_v1_confirmed8899',
        brand_name: body.brand_name,
        brand_aliases: body.brand_aliases,
        brand_domains: body.brand_domains,
        suggested_brand_domains: [],
        competitors: body.competitors.map((c, idx) => ({
          key: c.key || ('comp_' + (idx + 1)),
          name: c.name,
          aliases: c.aliases || [],
          domains: c.domains || [],
        })),
      };
      return {
        message: '品牌与竞品实体配置已人工确认并更新（版本 ecfg_v1_confirmed8899）。',
        version_created: true,
        data: p11EntityConfig,
      };
    };
    if (deferEntitySave) {
      return new Promise((res) => deferredEntitySaves.push(() => res(response(buildResp()))));
    }
    return Promise.resolve(response(buildResp()));
  }

  if (method === 'GET' && path.startsWith('/api/v1/visibility/sov-summary?project_id=')) {
    const parsedUrl = new URL(path, 'https://app.example.test');
    const pid = Number(parsedUrl.searchParams.get('project_id'));
    const batchId = parsedUrl.searchParams.get('batch_id');
    if (pid === 11 && deferProject11) {
      return new Promise((res) => deferredSovLoads.set(11, (p) => res(response(p))));
    }
    if (pid === 22) {
      return Promise.resolve(response({
        data: {
          project_id: 22,
          project_name: '红杉冷链项目',
          entity_config: { entity_config_version: 'ecfg_v1_project22only' },
          filtered_batch_id: null,
          unversioned_runs_count: 1,
          cohorts: [],
        },
      }));
    }
    return Promise.resolve(response({ data: buildP11SovPayload(batchId) }));
  }

  if (path === '/api/v1/visibility/runs/702') {
    return Promise.resolve(response({
      data: { id: 702, project_id: 11, question: '车间执行系统与 ERP 生产模块怎么选？', status: 'completed', is_terminal: true, sources: [], search_queries: [], usage: {} },
    }));
  }

  if (path.startsWith('/api/v1/visibility/runs?per_page=')) {
    return Promise.resolve(response({ configured: true, data: [], meta: { current_page: 1, last_page: 1, total: 0 } }));
  }

  if (path.startsWith('/api/v1/visibility/cohorts-summary?project_id=')) {
    return Promise.resolve(response({ data: { project_id: 11, cohorts: [] } }));
  }

  return Promise.resolve(response({ data: [] }));
}

const browser = {
  console, Math, Date, Promise, Array, Object, String, Number, Boolean, JSON,
  setTimeout: () => 1,
  clearTimeout: () => {},
  URL,
  sessionStorage,
  localStorage: { getItem() { return null; }, setItem() {} },
  fetch: fakeFetch,
  document: {
    readyState: 'complete',
    addEventListener() {},
    querySelector(selector) { return nodes.get(selector) || null; },
    querySelectorAll() { return []; },
  },
  window: {
    location: { href: 'https://app.example.test/visibility?project_id=11#sec-list', hash: '#sec-list' },
    history: { replaceState() {} },
    addEventListener() {},
    GEO_VISIBILITY_CONFIG: { maxQuestions: 10, maxCohortQuestions: 20, maxSampleCount: 3 },
  },
};

const instrumentedMain = mainSource.replace(
  '  if (document.readyState === \'loading\') {\n    document.addEventListener(\'DOMContentLoaded\', function () { bind(); bootstrap(); });\n  } else { bind(); bootstrap(); }',
  '  window.testMain = { bindForm, bindCohortPanels, loadList, loadProjectChoices };',
);
runInNewContext(instrumentedMain, browser);
runInNewContext(sovSource, browser);
browser.window.testMain.bindForm();
browser.window.testMain.bindCohortPanels();

const flush = async (turns = 6) => {
  for (let i = 0; i < turns; i += 1) await new Promise(setImmediate);
};

console.log('\nGEO-02 · 品牌/竞品实体配置、同口径 SOV、双列信源榜与迟到响应隔离\n');

check('Blade 模板挂载实体配置面板、SOV 信源面板并按内容哈希加载 geo-visibility-sov.js',
  blade.includes('id="entityConfigPanel"')
  && blade.includes('id="sovCitationPanel"')
  && blade.includes('/geo-visibility-sov.js?v={{ $sovJsVersion }}')
  && blade.includes("PublicAssetVersion::for('geo-visibility-sov.js')"));

await browser.window.testMain.loadList();
await browser.window.testMain.loadProjectChoices();
await flush();

// 1. 实体与官方域名配置表单：兼容草稿自动展开、候选域名填入、短词歧义提示、人工确认与防双击。
check('未确认实体配置自动展开编辑区并显示候选官网域名提示',
  nodes.get('#entityConfigBody').hidden === false
  && nodes.get('#entityConfigBadge').textContent.includes('待人工确认')
  && nodes.get('#entityDomainSuggestionRow').hidden === false
  && nodes.get('#entityDomainSuggestionText').textContent.includes('qingsong.example.com')
  && nodes.get('#saveEntityConfigBtn').disabled === true);

nodes.get('#applySuggestedDomainBtn').trigger('click');
check('点击填入候选域名不会自动提交保存，仍须用户勾选人工确认',
  nodes.get('#entityBrandDomains').value === 'qingsong.example.com'
  && nodes.get('#saveEntityConfigBtn').disabled === true
  && !requests.some((r) => r.method === 'PUT' && r.path === '/api/v1/visibility/entity-config'));

nodes.get('#entityBrandAliases').value = 'QingSongMES, QS';
nodes.get('#entityBrandAliases').trigger('input');
check('输入短英文缩写别名 QS 时实时显示短词/歧义词待核查提示',
  nodes.get('#entityAmbiguityNotice').hidden === false
  && nodes.get('#entityAmbiguityNotice').innerHTML.includes('QS'));

nodes.get('#addCompetitorBtn').trigger('click');
nodes.get('#competitorRowsHost').trigger('input', {
  target: {
    value: '白桦制造',
    getAttribute(attr) {
      if (attr === 'data-comp-field') return 'name';
      if (attr === 'data-comp-index') return '1';
      return null;
    },
  },
});
nodes.get('#competitorRowsHost').trigger('input', {
  target: {
    value: 'baihua.example.com',
    getAttribute(attr) {
      if (attr === 'data-comp-field') return 'domainsText';
      if (attr === 'data-comp-index') return '1';
      return null;
    },
  },
});

deferEntitySave = true;
nodes.get('#entityConfigConfirmed').checked = true;
nodes.get('#entityConfigConfirmed').trigger('change');
check('补齐必填并勾选人工确认后启用实体保存按钮', nodes.get('#saveEntityConfigBtn').disabled === false);

nodes.get('#entityConfigForm').trigger('submit');
nodes.get('#entityConfigForm').trigger('submit');
const putReqs = requests.filter((r) => r.method === 'PUT' && r.path === '/api/v1/visibility/entity-config');
check('实体配置保存在途时拦截重复点击（仅发送 1 次 PUT 请求）', putReqs.length === 1);

const sentPutBody = JSON.parse(putReqs[0].body);
check('提交载荷携带确认标记、品牌别名、官方确认域名与竞品列表',
  sentPutBody.project_id === 11
  && sentPutBody.confirmed === true
  && sentPutBody.brand_domains[0] === 'qingsong.example.com'
  && sentPutBody.brand_aliases.includes('QS')
  && sentPutBody.competitors.length === 2
  && sentPutBody.competitors[1].name === '白桦制造');

deferredEntitySaves.shift()();
deferEntitySave = false;
await flush();

check('保存实体配置后更新版本徽标为 ecfg_v1_confirmed8899 并自动刷新 SOV 与引用率',
  nodes.get('#entityConfigBadge').textContent.includes('ecfg_v1_confirmed8899')
  && nodes.get('#sovCitationHost').innerHTML.includes('66.7%'));

// 2. 同口径 SOV 分层展示、分母拆解与双列高频信源榜。
const unbrandedHtml = nodes.get('#sovCitationHost').innerHTML;
check('默认展示非品牌词（unbranded）分层：SOV 40.0%、分母异常拆解、非市场份额声明与短词待核查标签',
  unbrandedHtml.includes('40.0%')
  && unbrandedHtml.includes('60.0%')
  && unbrandedHtml.includes('样本回答声量（SOV）')
  && unbrandedHtml.includes('非真实市场份额')
  && unbrandedHtml.includes('未执行搜索 1 条')
  && unbrandedHtml.includes('空回答 1 条')
  && unbrandedHtml.includes('孤立 [n] 编号 1 条')
  && unbrandedHtml.includes('待人工核查（1）'));

check('双列信源榜同时独立展示检索参考（retrieval_sources）与正文引用（answer_citations）以及机会清单',
  unbrandedHtml.includes('检索参考（retrieval_sources）')
  && unbrandedHtml.includes('正文引用（answer_citations）')
  && unbrandedHtml.includes('industry.example.com')
  && unbrandedHtml.includes('本品牌缺席回答出现 2 次')
  && unbrandedHtml.includes('不伪造权威评分'));

// 切换至完整 URL 明细视图，验证保留不同 query 参数。
nodes.get('#sovCitationHost').trigger('click', {
  target: {
    closest(sel) {
      if (sel === '[data-source-view]') {
        return { getAttribute: (a) => (a === 'data-source-view' ? 'urls' : null) };
      }
      return null;
    },
  },
});
const urlsViewHtml = nodes.get('#sovCitationHost').innerHTML;
check('切换至完整 URL 明细榜时完整保留 ?id=10 与 ?id=20 两条独立记录',
  urlsViewHtml.includes('https://industry.example.com/article?id=20')
  && urlsViewHtml.includes('https://industry.example.com/article?id=10'));

// 展开信源原回答证据并点击打开运行详情。
nodes.get('#sovCitationHost').trigger('click', {
  target: {
    closest(sel) {
      if (sel === '[data-sov-source-evidence]') {
        return {
          getAttribute(a) {
            if (a === 'data-sov-source-evidence') return '0';
            if (a === 'data-sov-source-mode') return 'urls';
            return null;
          },
        };
      }
      return null;
    },
  },
});
const evidenceHtml = nodes.get('#sovCitationHost').innerHTML;
check('点击展开证据显示原回答片段、运行编号与已对齐正文引用状态',
  evidenceHtml.includes('id="sovEvidenceViewer"')
  && evidenceHtml.includes('运行 #702')
  && evidenceHtml.includes('已对齐正文引用')
  && evidenceHtml.includes('对比评测可查阅 https://industry.example.com/article?id=20'));

nodes.get('#sovCitationHost').trigger('click', {
  target: {
    closest(sel) {
      if (sel === '[data-open-run-detail]') {
        return { getAttribute: (a) => (a === 'data-open-run-detail' ? '702' : null) };
      }
      return null;
    },
  },
});
await flush();
check('从证据卡片点击查看完整运行报告可联动主面板跳转 #sec-detail 加载详情',
  browser.window.location.hash === '#sec-detail'
  && requests.some((r) => r.path === '/api/v1/visibility/runs/702'));

// 3. 切换含品牌词（branded）分组严格独立展示，不与 unbranded 混算。
nodes.get('#sovStratumBrandedBtn').trigger('click');
const brandedHtml = nodes.get('#sovCitationHost').innerHTML;
check('切换至含品牌词（branded）分组独立展示 100.0% 声量，不混入非品牌词样本',
  brandedHtml.includes('含品牌词问集（branded）')
  && brandedHtml.includes('100.0%')
  && !brandedHtml.includes('未执行搜索 1 条'));

// 切回 unbranded 并切换到零命中同口径版本（total_entity_mentions = 0, sov = null），验证绝不显示 0% 市占率！
nodes.get('#sovStratumUnbrandedBtn').trigger('click');
nodes.get('#sovScopeSelect').value = 'cohort:1120:cfg_model_a';
nodes.get('#sovScopeSelect').trigger('change');
const zeroSampleHtml = nodes.get('#sovCitationHost').innerHTML;
check('零实体命中口径（SOV=null）严格显示「无样本」与「无可判定样本」，绝不伪装成 0% 市占率',
  zeroSampleHtml.includes('无样本')
  && zeroSampleHtml.includes('无可判定样本')
  && !zeroSampleHtml.includes('<td><strong>0.0%</strong></td>')
  && !zeroSampleHtml.includes('（unverifiable）'));

// PR-1A：验证排位 KPI、新表头列、历史/空值兜底、未配置竞品候选卡与一键预填不静默提交。
check('PR-1A KPI 栏并排展示提及率、首推率（Top-1）、前三率（Top-3）与样本 SOV',
  unbrandedHtml.includes('提及率')
  && unbrandedHtml.includes('首推率（Top-1）')
  && unbrandedHtml.includes('前三率（Top-3）')
  && unbrandedHtml.includes('样本回答声量（SOV）')
  && unbrandedHtml.includes('25.0%')
  && unbrandedHtml.includes('50.0%'));

check('PR-1A 实体对比表新增「首推率（Top-1）」「Top-3 率」「平均位次」列并格式化位次与空值兜底',
  unbrandedHtml.includes('<th>首推率（Top-1）</th>')
  && unbrandedHtml.includes('<th>Top-3 率</th>')
  && unbrandedHtml.includes('<th>平均位次</th>')
  && unbrandedHtml.includes('第 <strong>2.0</strong> 位')
  && unbrandedHtml.includes('第 <strong>1.7</strong> 位')
  && zeroSampleHtml.includes('—'));

check('PR-1A 渲染「未配置竞品发现」折叠卡且含免责声明与零内联 style',
  unbrandedHtml.includes('id="sovUnconfiguredCandidatesBox"')
  && unbrandedHtml.includes('回答中高频出现但未加入竞品表的品牌（2 个）')
  && unbrandedHtml.includes('不自动计入 SOV 分母')
  && unbrandedHtml.includes('data-prefill-competitor-name="星河智造"')
  && unbrandedHtml.includes('data-prefill-competitor-name="北极星MES"')
  && !/\sstyle=/i.test(unbrandedHtml));

// 切回 mainCohort 验证点击「预填到竞品配置」只改草稿并展开表单，绝不静默发 PUT 请求。
nodes.get('#sovScopeSelect').value = 'cohort:1110:cfg_model_a';
nodes.get('#sovScopeSelect').trigger('change');
const putCountBeforePrefill = requests.filter((r) => r.method === 'PUT' && r.path === '/api/v1/visibility/entity-config').length;
nodes.get('#entityConfigBody').hidden = true;
nodes.get('#entityConfigConfirmed').checked = true;
nodes.get('#entityConfigConfirmed').trigger('change');
nodes.get('#sovCitationHost').trigger('click', {
  target: {
    closest(sel) {
      if (sel === '[data-prefill-competitor-name]') {
        return { getAttribute: (a) => (a === 'data-prefill-competitor-name' ? '星河智造' : null) };
      }
      return null;
    },
  },
});
// 再次点击同一候选验证去重不重复追加。
nodes.get('#sovCitationHost').trigger('click', {
  target: {
    closest(sel) {
      if (sel === '[data-prefill-competitor-name]') {
        return { getAttribute: (a) => (a === 'data-prefill-competitor-name' ? '星河智造' : null) };
      }
      return null;
    },
  },
});
const putCountAfterPrefill = requests.filter((r) => r.method === 'PUT' && r.path === '/api/v1/visibility/entity-config').length;
const draftRowsHtml = nodes.get('#competitorRowsHost').innerHTML;
check('PR-1A 点击预填竞品仅展开并写入去重草稿、重置人工确认且 0 静默 PUT 请求',
  nodes.get('#entityConfigBody').hidden === false
  && draftRowsHtml.includes('星河智造')
  && (draftRowsHtml.match(/data-comp-index=/g) || []).length > 0
  && (draftRowsHtml.match(/value="星河智造"/g) || []).length === 1
  && nodes.get('#entityConfigConfirmed').checked === false
  && nodes.get('#saveEntityConfigBtn').disabled === true
  && putCountAfterPrefill === putCountBeforePrefill
  && nodes.get('#sovCitationHost').innerHTML.includes('已在配置草稿中'));

// 切回零样本 cohort，继续后续既有测试。
nodes.get('#sovScopeSelect').value = 'cohort:1120:cfg_model_a';
nodes.get('#sovScopeSelect').trigger('change');

// 当上游仅返回检索参考（verifiable=0）但已有官方域名检索命中率时，KPI 优先呈现检索参考命中率并同时明示正文引用无可判定样本
const noAnchorHtml = (() => {
  const prev = nodes.get('#sovScopeSelect').value;
  // zeroSampleHtml 使用的 cohort:1120:cfg_model_a 的 citations 含 verifiable_runs_count:0、brand_domains_confirmed:true
  return zeroSampleHtml;
})();
check('上游未返回正文锚点时证据与总览不泄露英文 unverifiable，并优先展示官方域名检索参考命中率',
  !noAnchorHtml.includes('unverifiable')
  && !evidenceHtml.includes('（unverifiable）')
  && noAnchorHtml.includes('官方域名检索参考命中率（正文引用：无可判定样本）'));
check('SOV 工程审计口径收纳进可折叠 details 摘要并保留完整配置/实体版本与异常样本提示',
  unbrandedHtml.includes('<details class="gv-sov-banner gv-audit-details">')
  && unbrandedHtml.includes('已隔离异常样本 4 条')
  && !brandedHtml.includes('已隔离异常样本')
  && unbrandedHtml.includes('展开审计明细')
  && unbrandedHtml.includes('cfg_model_a'));

// 切换到单批查看模式发起带 batch_id 的查询。
nodes.get('#sovScopeSelect').value = 'batch:batch-p11-single';
nodes.get('#sovScopeSelect').trigger('change');
await flush();
check('选择单批明细时向后端传递 batch_id 参数精确复算单轮结果',
  requests.some((r) => r.path === '/api/v1/visibility/sov-summary?project_id=11&batch_id=batch-p11-single'));

// 4. 切项目与切工作区严格丢弃迟到响应（LESSONS.md）+ 内存负向对照。
deferProject11 = true;
nodes.get('#projectId').value = '11';
nodes.get('#projectId').trigger('change');
check('已挂起项目 11 的实体配置与 SOV 统计在途请求',
  deferredEntityLoads.has(11) && deferredSovLoads.has(11));

nodes.get('#projectId').value = '22';
nodes.get('#projectId').trigger('change');
await flush();

// 项目 11 的迟到响应此时返回，必须被彻底丢弃。
deferredEntityLoads.get(11)({
  data: {
    ...p11EntityConfig,
    brand_name: '迟到旧项目品牌不应覆盖',
    entity_config_version: 'ecfg_stale_p11',
  },
});
deferredSovLoads.get(11)({
  data: {
    project_id: 11,
    cohorts: [{
      cohort_key: 'stale:p11',
      question_set_name: '迟到旧项目SOV不应渲染',
      version_number: 9,
      config_version: 'cfg_stale',
      entity_config_version: 'ecfg_stale_p11',
      batch_count: 1,
      denominator: { planned_count: 5, qualified_completed_count: 5 },
      strata: { unbranded: { denominator: { planned_count: 5, qualified_completed_count: 5 }, sov: { entities: [] }, citations: {}, sources: { hosts: [], urls: [] } }, branded: {} },
      opportunities: { items: [] },
    }],
  },
});
await flush();

check('切换项目后彻底丢弃上一项目的迟到实体配置与迟到 SOV 分析响应',
  nodes.get('#entityBrandName').value === '红杉物流'
  && nodes.get('#entityConfigBadge').textContent.includes('ecfg_v1_project22only')
  && !nodes.get('#sovCitationHost').innerHTML.includes('迟到旧项目SOV不应渲染')
  && nodes.get('#sovCitationHost').innerHTML.includes('暂无同口径声量与信源样本'));

// 内存负向对照：移除 loadSovSummary 的请求序号/项目/身份守卫后，迟到响应确实会覆盖当前项目（证明回归断言有效）。
const unguardedSovSource = sovSource.replace(
  'if (reqSeq !== state.sovLoadSeq || Number(currentProjectId()) !== Number(projectId) || !sameOwner(ownerSnap, currentOwner())) {',
  'if (false) {',
);
const controlNodes = new Map(elementIds.map((id) => ['#' + id, makeElement(id)]));
const controlDeferred = [];
const controlBrowser = {
  ...browser,
  document: {
    ...browser.document,
    querySelector(selector) { return controlNodes.get(selector) || null; },
  },
  window: {
    ...browser.window,
    GEO_VISIBILITY_BRIDGE: {
      apiGet(path) {
        if (path.startsWith('/api/v1/visibility/sov-summary?project_id=11')) {
          return new Promise((res) => controlDeferred.push((p) => res(p)));
        }
        return Promise.resolve({ data: { project_id: 22, cohorts: [] } });
      },
      apiReq: () => Promise.resolve({}),
      currentProjectId: () => Number(controlNodes.get('#projectId').value),
      visibilityOwner: () => ({ userId: 101, tenantId: 11 }),
      esc: (s) => String(s ?? ''),
      fmtInt: (n) => String(n ?? 0),
    },
  },
};
runInNewContext(unguardedSovSource, controlBrowser);
controlNodes.get('#projectId').value = '11';
controlBrowser.window.GEO_VISIBILITY_SOV.onProjectChange(11);
controlNodes.get('#projectId').value = '22';
controlBrowser.window.GEO_VISIBILITY_SOV.onProjectChange(22);
await flush();
controlDeferred[0]({
  data: {
    project_id: 11,
    cohorts: [{
      cohort_key: 'leak:11',
      question_set_name: '移除守卫后泄漏的旧项目SOV卡片',
      version_number: 1,
      config_version: 'cfg_leak',
      entity_config_version: 'ecfg_leak',
      batch_count: 1,
      denominator: { planned_count: 1, qualified_completed_count: 1 },
      strata: { unbranded: { denominator: { planned_count: 1, qualified_completed_count: 1 }, sov: { entities: [] }, citations: {}, sources: { hosts: [], urls: [] } }, branded: {} },
      opportunities: { items: [] },
    }],
  },
});
await flush();
check('内存移除迟到响应守卫时旧项目 SOV 数据确实污染当前视图（证明防串项目断言非空转）',
  controlNodes.get('#sovCitationHost').innerHTML.includes('移除守卫后泄漏的旧项目SOV卡片'));

// 测试多平台第三方信源分布图渲染（零内联 style）、未归类一键收编、自定义规则管理及点击平台类别筛选明细表
const distApiReqs = [];
let distCustomRules = [
  { domain: 'saved-media.example.cn', category_key: 'vertical_industry_media', category_label: '垂媒与行业评测', platform_label: '已存垂媒' },
];
let distUnclassified = [
  { host: 'niche-cn.example.cn', platform_label: '独立第三方站点', retrieval_run_count: 2, answer_citation_run_count: 1, unique_url_count: 2 },
];
const distNodes = new Map(elementIds.map((id) => ['#' + id, makeElement(id)]));
distNodes.get('#projectId').value = '11';
const distBrowser = {
  ...browser,
  document: {
    ...browser.document,
    querySelector: (sel) => distNodes.get(sel) || null,
  },
  window: {
    ...browser.window,
    GEO_VISIBILITY_BRIDGE: {
      apiGet: (path) => {
        if (path.startsWith('/api/v1/visibility/sov-summary')) {
          return Promise.resolve({
            data: {
              project_id: 11,
              source_rules: {
                project_id: 11,
                rules: distCustomRules,
                categories: [
                  { category_key: 'vertical_industry_media', category_label: '垂媒与行业评测' },
                  { category_key: 'official_account_social', category_label: '官号与内容社区' },
                ],
                max_rules: 100,
              },
              cohorts: [{
                cohort_key: 'dist:11',
                question_set_name: '多平台分布测试集',
                version_number: 1,
                config_version: 'cfg_dist',
                entity_config_version: 'ecfg_dist',
                batch_count: 1,
                denominator: { planned_count: 2, qualified_completed_count: 2 },
                strata: {
                  unbranded: {
                    denominator: { planned_count: 2, qualified_completed_count: 2 },
                    sov: { entities: [] },
                    citations: { qualified_runs_count: 2, verifiable_runs_count: 2, unverifiable_runs_count: 0, brand_domains_confirmed: false },
                    sources: {
                      platform_distribution: {
                        total_source_hosts: 2,
                        total_third_party_hosts: 2,
                        third_party_host_share: 1.0,
                        custom_rules_count: distCustomRules.length,
                        unclassified_top_hosts: distUnclassified,
                        categories: [
                          {
                            category_key: 'official_account_social',
                            category_label: '官号与内容社区',
                            is_third_party: true,
                            host_count: 1,
                            unique_url_count: 1,
                            retrieval_run_count: 2,
                            retrieval_rate: 1.0,
                            answer_citation_run_count: 1,
                            share_of_host_hits: 0.6,
                            top_hosts: [{ host: 'zhihu.com', platform_label: '知乎', retrieval_run_count: 2 }],
                          },
                          {
                            category_key: 'vertical_industry_media',
                            category_label: '垂媒与行业评测',
                            is_third_party: true,
                            host_count: 1,
                            unique_url_count: 1,
                            retrieval_run_count: 1,
                            retrieval_rate: 0.5,
                            answer_citation_run_count: 1,
                            share_of_host_hits: 0.4,
                            top_hosts: [{ host: 'propertyguru.com.sg', platform_label: 'PropertyGuru SG', retrieval_run_count: 1 }],
                          },
                        ],
                      },
                      hosts: [
                        { host: 'zhihu.com', ownership: 'third_party', platform_category: 'official_account_social', platform_category_label: '官号与内容社区', platform_label: '知乎', retrieval_run_count: 2, answer_citation_run_count: 1, unique_url_count: 1, covered_questions: [{ question: '问题A' }], evidence_runs: [] },
                        { host: 'propertyguru.com.sg', ownership: 'third_party', platform_category: 'vertical_industry_media', platform_category_label: '垂媒与行业评测', platform_label: 'PropertyGuru SG', retrieval_run_count: 1, answer_citation_run_count: 1, unique_url_count: 1, covered_questions: [{ question: '问题B' }], evidence_runs: [] },
                      ],
                      urls: [],
                    },
                  },
                  branded: { denominator: { planned_count: 0, qualified_completed_count: 0 }, sov: { entities: [] }, citations: {}, sources: { hosts: [], urls: [] } },
                },
                opportunities: { items: [] },
              }],
            },
          });
        }
        return Promise.resolve({ data: {} });
      },
      apiReq: (path, opts) => {
        const body = opts && opts.body ? JSON.parse(opts.body) : {};
        distApiReqs.push({ method: (opts && opts.method) || 'GET', path, body });
        if (path === '/api/v1/visibility/source-rules' && opts && opts.method === 'POST') {
          distCustomRules = distCustomRules.concat([{
            domain: body.domain,
            category_key: body.category_key,
            category_label: '垂媒与行业评测',
            platform_label: body.platform_label || body.domain,
          }]);
          distUnclassified = distUnclassified.filter((u) => u.host !== body.domain);
          return Promise.resolve({ message: '已保存项目自定义信源归类规则。', data: { rules: distCustomRules } });
        }
        if (path === '/api/v1/visibility/source-rules' && opts && opts.method === 'DELETE') {
          distCustomRules = distCustomRules.filter((r) => r.domain !== body.domain);
          return Promise.resolve({ message: '已移除该自定义信源规则。', data: { rules: distCustomRules } });
        }
        return Promise.resolve({});
      },
      currentProjectId: () => 11,
      visibilityOwner: () => ({ userId: 101, tenantId: 11 }),
      esc: (s) => String(s ?? ''),
      fmtInt: (n) => String(n ?? 0),
    },
  },
};
runInNewContext(sovSource, distBrowser);
distBrowser.window.GEO_VISIBILITY_SOV.onProjectChange(11);
await flush();
const distHtml = distNodes.get('#sovCitationHost').innerHTML;
check('多平台信源分布图渲染 #sovPlatformDistributionBox、未归类收编区与项目规则区且零内联 style',
  distHtml.includes('id="sovPlatformDistributionBox"')
  && distHtml.includes('id="sovUnclassifiedDomainsBox"')
  && distHtml.includes('niche-cn.example.cn')
  && distHtml.includes('id="sovCustomSourceRulesBox"')
  && distHtml.includes('saved-media.example.cn')
  && distHtml.includes('class="gv-dist-meter"')
  && !/\sstyle=/i.test(distHtml)
  && distHtml.includes('官号与内容社区')
  && distHtml.includes('PropertyGuru SG'));

// 点击未归类域名一键收编发送 POST /api/v1/visibility/source-rules 并刷新移除未归类项
distNodes.get('#sovCitationHost').trigger('click', {
  target: {
    closest(sel) {
      if (sel === '[data-save-quick-rule]') {
        return {
          getAttribute: (k) => (k === 'data-save-quick-rule' ? 'niche-cn.example.cn' : null),
          closest(rowSel) {
            if (rowSel === '[data-unclassified-row]') {
              return {
                querySelector(q) {
                  if (q === '[data-quick-rule-cat]') return { value: 'vertical_industry_media' };
                  if (q === '[data-quick-rule-label]') return { value: '华东工业网' };
                  return null;
                },
              };
            }
            return null;
          },
        };
      }
      return null;
    },
  },
});
await flush();
const postRuleReq = distApiReqs.find((r) => r.method === 'POST' && r.path === '/api/v1/visibility/source-rules');
check('点击未归类域名一键收编发送 POST /api/v1/visibility/source-rules 并刷新分布图',
  Boolean(postRuleReq)
  && postRuleReq.body.project_id === 11
  && postRuleReq.body.domain === 'niche-cn.example.cn'
  && postRuleReq.body.category_key === 'vertical_industry_media'
  && postRuleReq.body.platform_label === '华东工业网'
  && distNodes.get('#sovCitationHost').innerHTML.includes('华东工业网')
  && !distNodes.get('#sovCitationHost').innerHTML.includes('id="sovUnclassifiedDomainsBox"'));

// 点击移除规则发送 DELETE /api/v1/visibility/source-rules 并更新已配置列表
distNodes.get('#sovCitationHost').trigger('click', {
  target: {
    closest(sel) {
      if (sel === '[data-delete-source-rule]') {
        return { getAttribute: (k) => (k === 'data-delete-source-rule' ? 'saved-media.example.cn' : null) };
      }
      return null;
    },
  },
});
await flush();
const delRuleReq = distApiReqs.find((r) => r.method === 'DELETE' && r.path === '/api/v1/visibility/source-rules');
check('点击移除规则发送 DELETE /api/v1/visibility/source-rules 并更新已配置列表',
  Boolean(delRuleReq)
  && delRuleReq.body.project_id === 11
  && delRuleReq.body.domain === 'saved-media.example.cn'
  && !distNodes.get('#sovCitationHost').innerHTML.includes('saved-media.example.cn'));

// 点击「垂媒与行业评测」类别后，下方表格仅保留 propertyguru.com.sg，且原证据索引保持为 1
distNodes.get('#sovCitationHost').trigger('click', {
  target: {
    closest(sel) {
      if (sel === '[data-source-category]') return { getAttribute: () => 'vertical_industry_media' };
      return null;
    },
  },
});
const filteredHtml = distNodes.get('#sovCitationHost').innerHTML;
const tableStart = filteredHtml.indexOf('双列高频信源榜');
const tableHtml = filteredHtml.slice(tableStart);
check('点击多平台分布图类别可精确过滤下方信源表并保持原证据索引',
  tableHtml.includes('propertyguru.com.sg')
  && !tableHtml.includes('zhihu.com')
  && tableHtml.includes('data-sov-source-evidence="1"'));

console.log(`\n全部通过：${checks} 项断言\n`);
