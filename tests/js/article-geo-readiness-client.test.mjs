import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { test } from 'node:test';

const welcomeBlade = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const entrySource = readFileSync(new URL('../../public/geo-entry.js', import.meta.url), 'utf8');
const contentLibSource = readFileSync(new URL('../../public/geo-entry-content-library.js', import.meta.url), 'utf8');
const componentsCss = readFileSync(new URL('../../public/geo-components.css', import.meta.url), 'utf8');
const scriptSource = readFileSync(new URL('../../public/geo-article-readiness.js', import.meta.url), 'utf8');

const deferred = () => {
  let resolve, reject;
  const promise = new Promise((yes, no) => {
    resolve = yes;
    reject = no;
  });
  return { promise, resolve, reject };
};

class MockElement {
  constructor(id = '', tagName = 'DIV', onMutate = null) {
    this.id = id;
    this.tagName = tagName;
    this.className = '';
    this.hidden = false;
    this.value = '';
    this.type = '';
    this._textContent = '';
    this._innerHTML = '';
    this.dataset = {};
    this.attributes = {};
    this.listeners = {};
    this.children = [];
    this.parentNode = null;
    this.isConnected = true;
    this.removed = false;
    this._onMutate = onMutate;
    this.classList = {
      add: (...cls) => {
        const set = new Set(this.className.split(/\s+/).filter(Boolean));
        cls.forEach((c) => set.add(c));
        this.className = [...set].join(' ');
      },
    };
  }

  get textContent() {
    return this._textContent;
  }

  set textContent(val) {
    this._textContent = String(val ?? '');
    // Real browsers replace the child Text node on EVERY textContent assignment,
    // firing a childList MutationRecord even when the new string equals the old one.
    this._onMutate?.({ type: 'childList', target: this, addedNodes: [], removedNodes: [] });
  }

  get innerHTML() {
    return this._innerHTML;
  }

  set innerHTML(val) {
    this._innerHTML = String(val ?? '');
    this._onMutate?.({ type: 'childList', target: this, addedNodes: [], removedNodes: [] });
  }

  getAttribute(name) {
    return Object.prototype.hasOwnProperty.call(this.attributes, name) ? this.attributes[name] : null;
  }

  setAttribute(name, val) {
    this.attributes[name] = String(val);
    this._onMutate?.({ type: 'attributes', target: this, attributeName: name, addedNodes: [], removedNodes: [] });
  }

  addEventListener(type, fn) {
    (this.listeners[type] ||= []).push(fn);
  }

  dispatch(type, event = {}) {
    const payload = { preventDefault() {}, currentTarget: this, target: this, ...event };
    return (this.listeners[type] || []).map((fn) => fn(payload));
  }

  appendChild(child) {
    child.parentNode = this;
    child.isConnected = true;
    if (!child._onMutate && this._onMutate) child._onMutate = this._onMutate;
    this.children.push(child);
    if (this._ownerMap && child.id) {
      this._ownerMap.set(child.id, child);
    }
    this._onMutate?.({ type: 'childList', target: this, addedNodes: [child], removedNodes: [] });
    return child;
  }

  insertBefore(child, refNode) {
    child.parentNode = this;
    child.isConnected = true;
    if (!child._onMutate && this._onMutate) child._onMutate = this._onMutate;
    const idx = this.children.indexOf(refNode);
    if (idx >= 0) {
      this.children.splice(idx, 0, child);
    } else {
      this.children.push(child);
    }
    if (this._ownerMap && child.id) {
      this._ownerMap.set(child.id, child);
    }
    this._onMutate?.({ type: 'childList', target: this, addedNodes: [child], removedNodes: [] });
    return child;
  }

  remove() {
    this.removed = true;
    this.isConnected = false;
    if (this.parentNode) {
      this.parentNode.children = this.parentNode.children.filter((c) => c !== this);
    }
    if (this._ownerMap && this.id && this._ownerMap.get(this.id) === this) {
      this._ownerMap.delete(this.id);
    }
  }

  querySelector(selector) {
    if (selector === '.sa-findings-stack') {
      return this.children.find((c) => c.className.includes('sa-findings-stack')) || null;
    }
    const cmpMatch = selector.match(/^\[data-geo-compare-version="([^"]+)"\]$/);
    if (cmpMatch) {
      return this.children.find((c) => String(c.dataset?.geoCompareVersion || '') === cmpMatch[1]) || null;
    }
    const nameMatch = selector.match(/^\[name="([^"]+)"\]$/);
    if (nameMatch) {
      return this.children.find((c) => c.name === nameMatch[1]) || null;
    }
    return null;
  }

  querySelectorAll(selector) {
    if (selector === '[data-cl-restore-version]') {
      const results = [];
      const walk = (node) => {
        for (const child of node.children || []) {
          if (child.dataset?.clRestoreVersion) results.push(child);
          walk(child);
        }
      };
      walk(this);
      return results;
    }
    return [];
  }

  closest(selector) {
    if (selector === '[data-geo-compare-version]' && this.dataset?.geoCompareVersion) return this;
    if (selector === '[data-geo-action]' && this.dataset?.geoAction) return this;
    return null;
  }
}

function sampleReadinessResponse(overrides = {}) {
  return {
    article_id: 101,
    project_id: 11,
    version: 2,
    model_calls: 0,
    readiness: {
      overall_score: 88,
      grade: 'A',
      readiness_cap: 100,
      cap_applied: false,
      dimensions: {
        topic_alignment: { score: 92, weight: 0.25, label: '主题与意图对齐' },
        understandability: { score: 85, weight: 0.25, label: '结构与可理解度' },
        citability_extractability: { score: 86, weight: 0.35, label: '可引用与片段抽取度' },
        technical_compliance: { score: 90, weight: 0.15, label: '技术与链接规范' },
      },
      metrics: {
        faq_ratio_pct: 12.5,
      },
      paragraphs: {
        total_count: 6,
        direct_ready_count: 5,
        rewritable_count: 1,
        low_density_count: 0,
        direct_ready_rate_pct: 83.3,
      },
      evidence_blocks: {
        M1_query_aligned_h1: { present: true, label: '问句对齐单 H1', detail: '单 H1 且对齐用户检索意图' },
        M2_direct_answer_lead: { present: true, label: '首屏直答导语', detail: '首屏前两段已给出定义或量化直答' },
        M3_key_facts_numbers: { present: true, label: '高密度带单位数字', detail: '带单位数字 8 处' },
        M4_definition_scope: { present: true, label: '明确定义与适用边界', detail: '包含清晰定义句式' },
        M5_comparison_table: { present: true, label: '结构化对比表', detail: '包含 1 张结构化对比表' },
        M6_ordered_steps: { present: true, label: '有序操作步骤', detail: '包含可抽取的有序操作步骤' },
        M7_attributed_quote: { present: false, label: '具名来源或引语', detail: '缺少具名出处引语' },
        M8_entity_fact_card: { present: true, label: '实体事实卡或结构化数据', detail: '已具备生效事实卡' },
        completed_count: 7,
        total_count: 8,
      },
      issues: [
        {
          code: 'missing_attributed_quote',
          dimension: 'citability_extractability',
          severity: 'low',
          message: '缺少具名标准、公开报告或已核实发言人引语支撑。',
          evidence: [],
        },
      ],
    },
    fact_card_consistency: {
      status: 'consistent',
      active_cards_checked_count: 3,
      conflict_count: 0,
      high_severity_count: 0,
      findings: [],
    },
    version_comparison: null,
    ...overrides,
  };
}

function createHarness(options = {}) {
  const map = new Map();
  const makeEl = (id, tag = 'DIV') => {
    const el = new MockElement(id, tag);
    el._ownerMap = map;
    if (id) map.set(id, el);
    return el;
  };

  const clDrawerBody = makeEl('clDrawerBody');
  const clDrawerClose = makeEl('clDrawerClose', 'BUTTON');
  const clDrawerMask = makeEl('clDrawerMask', 'DIV');
  const clArticlePreview = makeEl('clArticlePreview');
  const clDistSec = makeEl('clDistSec');
  const clVerSec = makeEl('clVerSec');
  const siteAuditJsonLdFindings = makeEl('siteAuditJsonLdFindings');
  const findingsStack = makeEl('', 'DIV');
  findingsStack.className = 'sa-findings-stack';
  siteAuditJsonLdFindings.appendChild(findingsStack);

  clDrawerBody.appendChild(clArticlePreview);
  clDrawerBody.appendChild(clDistSec);
  clDrawerBody.appendChild(clVerSec);

  const verRowVal = makeEl('', 'SPAN');
  const restoreBtn = makeEl('', 'BUTTON');
  restoreBtn.dataset.clRestoreVersion = '77';
  verRowVal.appendChild(restoreBtn);
  clVerSec.appendChild(verRowVal);

  const apiCalls = [];
  const viewLoaders = {};
  const state = {
    selectedProject: { id: 11, name: '示例项目' },
    clDrawerArticle: { id: 101, project_id: 11, version: 2, title: '示例文章' },
    ...(options.state || {}),
  };

  const GEO = {
    state,
    elements: { clDrawerBody, clDrawerClose, clDrawerMask },
    api: async (url, init) => {
      apiCalls.push({ url, init });
      if (options.apiHandler) return options.apiHandler(url, init);
      return sampleReadinessResponse();
    },
    escapeHtml: (v) => String(v ?? '')
      .replaceAll('&', '&amp;')
      .replaceAll('<', '&lt;')
      .replaceAll('>', '&gt;')
      .replaceAll('"', '&quot;'),
    formatNumber: (n) => Number(n || 0).toLocaleString('en-US'),
    registerViewLoader: (view, fn) => {
      (viewLoaders[view] ||= []).push(fn);
    },
    clOpenDrawer: async (article) => {
      state.clDrawerArticle = article;
    },
    clCloseDrawer: () => {
      state.clDrawerArticle = null;
    },
    clIsArticle: (article) => article?.content_type !== 'geo_analysis',
    renderResultPageLoaded: (article) => {
      state.resultArticle = article;
    },
  };

  const observerStats = { deliveries: 0, maxDeliveries: options.maxObserverDeliveries ?? 20 };
  const observers = [];
  const onMutate = options.enableMutationObserver
    ? (record) => {
        for (const obs of observers) {
          for (const reg of obs.targets) {
            const isSelf = reg.target === record.target;
            let isDescendant = false;
            if (!isSelf && reg.options.subtree) {
              let cur = record.target?.parentNode || null;
              while (cur) {
                if (cur === reg.target) {
                  isDescendant = true;
                  break;
                }
                cur = cur.parentNode || null;
              }
            }
            if (!isSelf && !isDescendant) continue;
            if (record.type === 'childList' && reg.options.childList) {
              obs.enqueue(record);
              break;
            }
          }
        }
      }
    : null;

  class MockMutationObserver {
    constructor(cb) {
      this.cb = cb;
      this.targets = [];
      this.records = [];
      this.scheduled = false;
      observers.push(this);
    }

    observe(target, opts = {}) {
      if (target) this.targets.push({ target, options: opts });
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
        if (this.records.length === 0) return;
        observerStats.deliveries += 1;
        if (observerStats.deliveries > observerStats.maxDeliveries) {
          this.records = [];
          return;
        }
        const batch = this.records.splice(0, this.records.length);
        this.cb(batch, this);
      });
    }
  }

  const document = {
    getElementById: (id) => {
      if (map.has(id)) return map.get(id);
      if (id === 'clGeoReadinessCopyStatus') {
        const sec = map.get('clGeoReadinessSec');
        if (sec && sec.innerHTML.includes('id="clGeoReadinessCopyStatus"')) {
          const statusNode = makeEl('clGeoReadinessCopyStatus');
          return statusNode;
        }
      }
      return null;
    },
    addEventListener: () => {},
    createElement: (tag) => {
      const el = new MockElement('', String(tag).toUpperCase(), onMutate);
      el._ownerMap = map;
      return el;
    },
  };

  if (onMutate) {
    for (const el of map.values()) {
      el._onMutate = onMutate;
    }
    verRowVal._onMutate = onMutate;
    restoreBtn._onMutate = onMutate;
  }

  const context = createContext({
    window: { GEO },
    globalThis: { navigator: options.navigator ?? undefined },
    navigator: options.navigator ?? undefined,
    document,
    MutationObserver: options.enableMutationObserver ? MockMutationObserver : undefined,
    console,
    Promise,
    encodeURIComponent,
  });
  context.globalThis.window = context.window;
  context.globalThis.document = document;

  runInContext(scriptSource, context);

  return { GEO, state, map, apiCalls, viewLoaders, clDrawerBody, clDrawerClose, clDrawerMask, clVerSec, verRowVal, restoreBtn, siteAuditJsonLdFindings, findingsStack, makeEl, observerStats };
}

test('geo-article-readiness adheres to real window.GEO contract, token CSS, and zero inline styles', () => {
  assert.match(
    welcomeBlade,
    /PublicAssetVersion::for\('geo-article-readiness\.js'\)/,
    'welcome.blade.php must load geo-article-readiness.js with PublicAssetVersion',
  );

  const contentLibIdx = welcomeBlade.indexOf('geo-entry-content-library.js');
  const readinessIdx = welcomeBlade.indexOf('geo-article-readiness.js');
  assert.ok(contentLibIdx > 0 && readinessIdx > contentLibIdx, 'geo-article-readiness.js must load after geo-entry-content-library.js');

  assert.doesNotMatch(scriptSource, /style\s*=/i, 'zero inline style="" attributes allowed');
  assert.doesNotMatch(scriptSource, /\.style\./, 'zero imperative .style.* mutations allowed');
  assert.doesNotMatch(scriptSource, /setProperty\s*\(/, 'zero CSS setProperty calls allowed');
  assert.doesNotMatch(scriptSource, /GEO_WORKBENCH|apiFetch|buildHeaders|GEO\.byId/, 'must not reference fake host globals');
  assert.doesNotMatch(componentsCss, /transition\s*:\s*all\b|ease-in-out/i, 'must not introduce transition: all or ease-in-out');

  // Verify every core host member referenced on GEO exists in real geo-entry.js / geo-entry-content-library.js
  for (const member of ['api', 'state', 'elements', 'escapeHtml', 'formatNumber', 'registerViewLoader']) {
    assert.ok(entrySource.includes(member), `geo-entry.js must define window.GEO.${member}`);
  }
  for (const drawerFn of ['clOpenDrawer', 'clCloseDrawer']) {
    assert.ok(contentLibSource.includes(drawerFn), `geo-entry-content-library.js must export GEO.${drawerFn}`);
  }
});

test('late responses from superseded article or project requests are strictly discarded', async () => {
  const firstReq = deferred();
  const secondReq = deferred();

  const h = createHarness({
    apiHandler: (url) => {
      if (url.includes('/articles/101/geo-readiness')) return firstReq.promise;
      if (url.includes('/articles/202/geo-readiness')) return secondReq.promise;
      throw new Error(`Unexpected URL: ${url}`);
    },
  });

  const p1 = h.GEO.loadArticleGeoReadiness({ id: 101, project_id: 11, version: 1, title: '旧文章' });

  // User switches drawer to Article #202 before #101 finishes
  h.state.clDrawerArticle = { id: 202, project_id: 11, version: 3, title: '新文章' };
  const p2 = h.GEO.loadArticleGeoReadiness(h.state.clDrawerArticle);

  secondReq.resolve(sampleReadinessResponse({
    article_id: 202,
    version: 3,
    readiness: {
      ...sampleReadinessResponse().readiness,
      overall_score: 91,
      grade: 'A',
    },
  }));
  const res2 = await p2;
  assert.equal(res2?.article_id, 202);

  const secAfterSecond = h.map.get('clGeoReadinessSec');
  assert.ok(secAfterSecond);
  assert.match(secAfterSecond.innerHTML, /91 \/ 100/);

  // Now stale #101 response arrives late with score 42 / grade D — must be discarded!
  firstReq.resolve(sampleReadinessResponse({
    article_id: 101,
    version: 1,
    readiness: {
      ...sampleReadinessResponse().readiness,
      overall_score: 42,
      grade: 'D',
    },
  }));
  const res1 = await p1;
  assert.equal(res1, null, 'superseded response must return null');
  assert.match(secAfterSecond.innerHTML, /91 \/ 100/, 'DOM must keep latest article score');
  assert.doesNotMatch(secAfterSecond.innerHTML, /42 \/ 100/, 'stale response must never overwrite active drawer');
});

test('version comparison toggle renders delta banner and exits cleanly back to current version', async () => {
  const h = createHarness({
    apiHandler: (url) => {
      if (url.includes('compare_version_id=77')) {
        return sampleReadinessResponse({
          version_comparison: {
            compared_version: { id: 77, version: 1, title: '初版标题' },
            delta: {
              overall_score: 34,
              grade_before: 'D',
              grade_after: 'A',
              direct_ready_rate_pct: 58.3,
              evidence_blocks: { completed_count_delta: 5 },
              issues_resolved_count: 4,
            },
          },
        });
      }
      return sampleReadinessResponse({ version_comparison: null });
    },
  });

  await h.GEO.loadArticleGeoReadiness(h.state.clDrawerArticle);
  const cmpBtn = h.verRowVal.querySelector('[data-geo-compare-version="77"]');
  assert.ok(cmpBtn, 'compare button must be injected next to historical version restore button');
  assert.equal(cmpBtn.textContent, '对比就绪度');

  // Switch to comparing against version 77
  await h.GEO.loadArticleGeoReadiness(h.state.clDrawerArticle, '77');
  const sec = h.map.get('clGeoReadinessSec');
  assert.match(sec.innerHTML, /历史 v1 → 当前 v2/);
  assert.match(sec.innerHTML, /\+34 分/);
  assert.match(sec.innerHTML, /\+58\.3%/);
  assert.match(sec.innerHTML, /4 项/);
  assert.equal(cmpBtn.textContent, '退出对比');

  // Exit comparison
  await h.GEO.loadArticleGeoReadiness(h.state.clDrawerArticle, '');
  assert.doesNotMatch(sec.innerHTML, /clGeoVersionDeltaBox/);
  assert.equal(cmpBtn.textContent, '对比就绪度');
});

test('clipboard copy fails honestly when navigator.clipboard is missing or rejects and succeeds only on writeText resolve', async () => {
  // 1) Missing navigator.clipboard
  const hMissing = createHarness({ navigator: {} });
  await hMissing.GEO.loadArticleGeoReadiness(hMissing.state.clDrawerArticle);
  const okMissing = await hMissing.GEO.copyArticleReadinessSummary();
  assert.equal(okMissing, false);
  const statusMissing = hMissing.map.get('clGeoReadinessCopyStatus');
  assert.ok(statusMissing.className.includes('is-danger'));
  assert.match(statusMissing.innerHTML, /不支持自动写入剪贴板/);
  assert.doesNotMatch(statusMissing.innerHTML, /已复制/);

  // 2) Rejected navigator.clipboard.writeText
  const hReject = createHarness({
    navigator: {
      clipboard: {
        writeText: async () => {
          throw new Error('NotAllowedError');
        },
      },
    },
  });
  await hReject.GEO.loadArticleGeoReadiness(hReject.state.clDrawerArticle);
  const okReject = await hReject.GEO.copyArticleReadinessSummary();
  assert.equal(okReject, false);
  const statusReject = hReject.map.get('clGeoReadinessCopyStatus');
  assert.ok(statusReject.className.includes('is-danger'));
  assert.match(statusReject.innerHTML, /手动选中下方体检摘要复制/);
  assert.doesNotMatch(statusReject.innerHTML, /已复制/);

  // 3) Successful navigator.clipboard.writeText
  let copiedText = '';
  const hOk = createHarness({
    navigator: {
      clipboard: {
        writeText: async (txt) => {
          copiedText = txt;
        },
      },
    },
  });
  await hOk.GEO.loadArticleGeoReadiness(hOk.state.clDrawerArticle);
  const okSuccess = await hOk.GEO.copyArticleReadinessSummary();
  assert.equal(okSuccess, true);
  assert.match(copiedText, /88\/100/);
  const statusOk = hOk.map.get('clGeoReadinessCopyStatus');
  assert.ok(statusOk.className.includes('is-success'));
  assert.match(statusOk.innerHTML, /已复制 GEO 就绪度体检摘要/);
});

test('GEO-04 site audit content_readiness renders when evaluated and degrades gracefully on legacy snapshots', () => {
  const h = createHarness();

  // Legacy snapshot without content_readiness -> zero box injected, no error
  h.GEO.renderSiteAuditContentReadiness({
    id: 501,
    json_ld_diagnosis: { status: 'consistent' },
  });
  assert.equal(h.map.get('siteAuditContentReadinessBox'), undefined);

  // Evaluated snapshot -> renders #siteAuditContentReadinessBox
  h.GEO.renderSiteAuditContentReadiness({
    id: 502,
    json_ld_diagnosis: {
      status: 'consistent',
      content_readiness: {
        status: 'evaluated',
        overall_score: 82,
        grade: 'B',
        readiness_cap: 85,
        dimensions: {
          topic_alignment: { score: 88 },
          understandability: { score: 80 },
          citability_extractability: { score: 78 },
          technical_compliance: { score: 86 },
        },
        paragraphs: { direct_ready_rate_pct: 52.5 },
        evidence_blocks: { completed_count: 6, total_count: 8 },
        top_issues: [{ severity: 'medium', message: '缺少结构化对比表' }],
      },
    },
  });
  const box = h.map.get('siteAuditContentReadinessBox');
  assert.ok(box, 'content_readiness box must be appended for evaluated snapshots');
  assert.match(box.innerHTML, /B 级 · 82\/100/);
  assert.match(box.innerHTML, /直答率 52\.5%/);
  assert.match(box.innerHTML, /缺少结构化对比表/);

  // Switching back to a legacy snapshot removes the previous box cleanly
  h.GEO.renderSiteAuditContentReadiness({
    id: 501,
    json_ld_diagnosis: { status: 'consistent' },
  });
  assert.equal(h.map.get('siteAuditContentReadinessBox'), undefined);
});

test('in-editor preview posts to /api/v1/articles/geo-readiness/preview without model calls', async () => {
  const h = createHarness({
    apiHandler: (url, init) => {
      assert.equal(url, '/api/v1/articles/geo-readiness/preview');
      assert.equal(init?.method, 'POST');
      const parsed = JSON.parse(init.body);
      assert.equal(parsed.project_id, 11);
      return sampleReadinessResponse({ article_id: null });
    },
  });

  const out = h.makeEl('clEditorGeoPreviewOutput');
  out.hidden = true;
  const res = await h.GEO.previewArticleGeoReadiness({
    project_id: 11,
    title: '预览标题',
    body_markdown: '# 预览标题\n\n预览正文是指用于测试内存只读体检的示例段落，耗时 5ms。',
  });

  assert.equal(res?.model_calls, 0);
  assert.equal(out.hidden, false);
  assert.match(out.innerHTML, /当前编辑稿 GEO 就绪度预览/);
});

test('in-editor form preview preserves article seo_title, seo_description, and canonical_url to avoid score drift', async () => {
  let postedPayload = null;
  const h = createHarness({
    state: {
      clDrawerArticle: {
        id: 101,
        project_id: 11,
        version: 2,
        title: '旧标题',
        seo: {
          title: '企业自建 GEO 内容工作台 2026 选型实操指南',
          description: '详解自部署 GEO 内容工作台的定义边界、四维指标对比表与三步落地流程，帮助技术团队降低幻觉风险并提升检索引用率。',
          canonical_url: 'https://example.com/guides/geo-workbench',
        },
      },
    },
    apiHandler: (url, init) => {
      if (url === '/api/v1/articles/geo-readiness/preview') {
        postedPayload = JSON.parse(init.body);
      }
      return sampleReadinessResponse({ article_id: null });
    },
  });

  const form = h.makeEl('clArticleEditForm', 'FORM');
  const titleInput = h.makeEl('', 'INPUT');
  titleInput.name = 'title';
  titleInput.value = '新编辑标题';
  const bodyInput = h.makeEl('', 'TEXTAREA');
  bodyInput.name = 'body_markdown';
  bodyInput.value = '# 新编辑标题\n\n编辑后的正文内容包含 15ms 实测延迟指标。';
  form.appendChild(titleInput);
  form.appendChild(bodyInput);
  h.clDrawerBody.appendChild(form);
  const out = h.makeEl('clEditorGeoPreviewOutput');
  form.appendChild(out);

  await h.GEO.previewArticleGeoReadiness();

  assert.ok(postedPayload, 'preview endpoint must receive JSON payload');
  assert.equal(postedPayload.project_id, 11);
  assert.equal(postedPayload.title, '新编辑标题');
  assert.equal(postedPayload.seo_title, '企业自建 GEO 内容工作台 2026 选型实操指南');
  assert.equal(
    postedPayload.seo_description,
    '详解自部署 GEO 内容工作台的定义边界、四维指标对比表与三步落地流程，帮助技术团队降低幻觉风险并提升检索引用率。',
  );
  assert.equal(postedPayload.canonical_url, 'https://example.com/guides/geo-workbench');

  // Also verify flat seo_title / seo_description / canonical_url fields on clDrawerArticle
  h.state.clDrawerArticle = {
    id: 101,
    project_id: 11,
    version: 2,
    title: '旧标题',
    seo_title: '扁平字段 SEO 标题',
    seo_description: '扁平字段 SEO 描述',
    canonical_url: 'https://example.com/flat-canonical',
  };
  await h.GEO.previewArticleGeoReadiness();
  assert.equal(postedPayload.seo_title, '扁平字段 SEO 标题');
  assert.equal(postedPayload.seo_description, '扁平字段 SEO 描述');
  assert.equal(postedPayload.canonical_url, 'https://example.com/flat-canonical');
});

test('closing drawer via closure-internal close button or loading reset clears stale version comparison on same article reopen', async () => {
  const h = createHarness({
    apiHandler: (url) => sampleReadinessResponse({
      version_comparison: url.includes('compare_version_id=77')
        ? {
          compared_version: { id: 77, version: 1, title: 'v1' },
          delta: { overall_score: 20, grade_before: 'C', grade_after: 'A', direct_ready_rate_pct: 30, evidence_blocks: { completed_count_delta: 3 }, issues_resolved_count: 2 },
        }
        : null,
    }),
  });

  // 1) Compare version 77 on Article #101
  await h.GEO.loadArticleGeoReadiness(h.state.clDrawerArticle, '77');
  assert.match(h.apiCalls.at(-1).url, /compare_version_id=77/);

  // 2) Simulate closure-internal clCloseDrawer() via #clDrawerClose click (does NOT call GEO.clCloseDrawer)
  h.clDrawerClose.dispatch('click');
  h.clDrawerMask.hidden = true;
  h.state.clDrawerArticle = null;

  // Reopen the SAME Article #101 via internal render + syncDrawerEnhancements
  h.clDrawerMask.hidden = false;
  h.state.clDrawerArticle = { id: 101, project_id: 11, version: 2, title: '示例文章' };
  const sec = h.map.get('clGeoReadinessSec');
  if (sec) sec.remove();
  h.GEO.syncArticleReadinessDrawer();
  await Promise.resolve();

  assert.equal(
    h.apiCalls.at(-1).url,
    '/api/v1/articles/101/geo-readiness',
    'reopening same article after #clDrawerClose click must not retain compare_version_id=77',
  );

  // 3) Compare version 77 again, then simulate closure-internal clOpenDrawer transitioning through .cl2-loading
  await h.GEO.loadArticleGeoReadiness(h.state.clDrawerArticle, '77');
  assert.match(h.apiCalls.at(-1).url, /compare_version_id=77/);

  const previewNode = h.map.get('clArticlePreview');
  if (previewNode) previewNode.remove();
  const sec2 = h.map.get('clGeoReadinessSec');
  if (sec2) sec2.remove();
  h.clDrawerBody.innerHTML = '<div class="cl2-loading">加载中…</div>';
  h.GEO.syncArticleReadinessDrawer();

  // Finish loading same article detail
  h.clDrawerBody.innerHTML = '';
  const freshPreview = h.makeEl('clArticlePreview');
  h.clDrawerBody.appendChild(freshPreview);
  h.GEO.syncArticleReadinessDrawer();
  await Promise.resolve();

  assert.equal(
    h.apiCalls.at(-1).url,
    '/api/v1/articles/101/geo-readiness',
    'transitioning through .cl2-loading must reset compare_version_id for same article',
  );
});

test('multi-version drawer MutationObserver reaches fixed point without infinite microtask freeze', async () => {
  const h = createHarness({
    enableMutationObserver: true,
    maxObserverDeliveries: 15,
    apiHandler: (url) => sampleReadinessResponse({
      version_comparison: url.includes('compare_version_id=77')
        ? {
          compared_version: { id: 77, version: 1, title: 'v1' },
          delta: { overall_score: 18, grade_before: 'C', grade_after: 'A', direct_ready_rate_pct: 25, evidence_blocks: { completed_count_delta: 2 }, issues_resolved_count: 1 },
        }
        : null,
    }),
  });

  // Simulate real drawer render adding a version row inside #clDrawerBody under active MutationObserver
  const freshRow = new MockElement('', 'DIV', h.clDrawerBody._onMutate);
  const freshRestore = new MockElement('', 'BUTTON', h.clDrawerBody._onMutate);
  freshRestore.dataset.clRestoreVersion = '77';
  freshRow.appendChild(freshRestore);
  h.clVerSec.appendChild(freshRow);

  // Flush microtasks & macrotasks — under the old unconditional textContent assignment bug,
  // MutationObserver would loop infinitely and hit maxObserverDeliveries.
  await new Promise((r) => setTimeout(r, 25));

  assert.ok(
    h.observerStats.deliveries <= 4,
    `MutationObserver must settle without infinite loop (got ${h.observerStats.deliveries} deliveries)`,
  );

  const cmpBtn = freshRow.querySelector('[data-geo-compare-version="77"]');
  assert.ok(cmpBtn, 'version row must receive compare button');
  assert.equal(cmpBtn.textContent, '对比就绪度');
  assert.equal(cmpBtn.getAttribute('aria-pressed'), 'false');

  // Toggle compare on -> label updates to 退出对比 and still settles cleanly
  const deliveriesBeforeToggle = h.observerStats.deliveries;
  await h.GEO.loadArticleGeoReadiness(h.state.clDrawerArticle, '77');
  await new Promise((r) => setTimeout(r, 25));

  assert.equal(cmpBtn.textContent, '退出对比');
  assert.equal(cmpBtn.getAttribute('aria-pressed'), 'true');
  assert.ok(
    h.observerStats.deliveries - deliveriesBeforeToggle <= 4,
    `toggling version compare must settle without looping (delta=${h.observerStats.deliveries - deliveriesBeforeToggle})`,
  );
});

test('projects view loader preserves GEO-04 content_readiness box for same project and clears it on project switch', () => {
  const h = createHarness({
    state: { selectedProject: { id: 11, name: '示例项目' } },
  });

  h.GEO.renderSiteAuditContentReadiness({
    id: 901,
    project_id: 11,
    json_ld_diagnosis: {
      status: 'consistent',
      content_readiness: {
        status: 'evaluated',
        overall_score: 55,
        grade: 'D',
        readiness_cap: 55,
        dimensions: {
          topic_alignment: { score: 75 },
          understandability: { score: 85 },
          citability_extractability: { score: 45 },
          technical_compliance: { score: 80 },
        },
        paragraphs: { direct_ready_rate_pct: 0 },
        evidence_blocks: { completed_count: 3, total_count: 8 },
        top_issues: [{ severity: 'high', message: '首屏缺乏直答结论' }],
      },
    },
  });

  assert.ok(h.map.get('siteAuditContentReadinessBox'), 'content_readiness box must exist after audit render');

  // Re-entering #projects for the SAME project must NOT drop the box
  for (const loader of h.viewLoaders.projects || []) loader();
  assert.ok(
    h.map.get('siteAuditContentReadinessBox'),
    'returning to #projects for the same project must preserve #siteAuditContentReadinessBox',
  );

  // Switching to a DIFFERENT project must clear the stale box
  h.state.selectedProject = { id: 22, name: '另一个项目' };
  for (const loader of h.viewLoaders.projects || []) loader();
  assert.equal(
    h.map.get('siteAuditContentReadinessBox'),
    undefined,
    'switching to a different project must remove stale #siteAuditContentReadinessBox',
  );
});

test('#result article view mounts M1 readiness card, discards stale responses, and hides on non-article reports', async () => {
  const first = deferred();
  const second = deferred();
  const h = createHarness({
    apiHandler: (url) => {
      if (url.includes('/articles/301/geo-readiness')) return first.promise;
      if (url.includes('/articles/302/geo-readiness')) return second.promise;
      return sampleReadinessResponse();
    },
  });

  const resultPanel = h.makeEl('resultPanel', 'SECTION');
  const reportUseOptions = h.makeEl('reportUseOptions', 'DETAILS');
  resultPanel.appendChild(reportUseOptions);

  // Trigger article #301 then immediately switch to article #302
  h.GEO.renderResultPageLoaded({ id: 301, project_id: 11, version: 1, content_type: 'explainer', title: '旧文章' });
  h.GEO.renderResultPageLoaded({ id: 302, project_id: 11, version: 2, content_type: 'comparison', title: '新文章' });

  second.resolve(sampleReadinessResponse({
    article_id: 302,
    version: 2,
    readiness: { ...sampleReadinessResponse().readiness, overall_score: 88, grade: 'B' },
  }));
  await new Promise((r) => setTimeout(r, 15));

  const sec = h.map.get('resultGeoReadinessSec');
  assert.ok(sec, '#resultGeoReadinessSec must be mounted inside #resultPanel');
  assert.equal(sec.hidden, false);
  assert.match(sec.innerHTML, /88 \/ 100/);
  assert.match(sec.innerHTML, /resultGeoReadinessCopyStatus/);

  // Late response from #301 must be ignored
  first.resolve(sampleReadinessResponse({
    article_id: 301,
    version: 1,
    readiness: { ...sampleReadinessResponse().readiness, overall_score: 39, grade: 'D' },
  }));
  await new Promise((r) => setTimeout(r, 15));
  assert.match(sec.innerHTML, /88 \/ 100/);
  assert.doesNotMatch(sec.innerHTML, /39 \/ 100/);

  // Switching to a non-article report (geo_analysis) hides and clears #resultGeoReadinessSec
  h.GEO.renderResultPageLoaded({ id: 99, project_id: 11, content_type: 'geo_analysis', title: '综合诊断' });
  assert.equal(sec.hidden, true);
  assert.equal(sec.innerHTML, '');
});
