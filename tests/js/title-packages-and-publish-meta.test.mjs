import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { test } from 'node:test';

const welcomeBlade = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const componentsCss = readFileSync(new URL('../../public/geo-components.css', import.meta.url), 'utf8');
const routesPhp = readFileSync(new URL('../../routes/api.php', import.meta.url), 'utf8');
const titlePkgSource = readFileSync(new URL('../../public/geo-title-packages.js', import.meta.url), 'utf8');
const publishMetaSource = readFileSync(new URL('../../public/geo-article-publish-meta.js', import.meta.url), 'utf8');

const deferred = () => {
  let resolve, reject;
  const promise = new Promise((yes, no) => {
    resolve = yes;
    reject = no;
  });
  return { promise, resolve, reject };
};

class MockMutationObserver {
  static instances = [];

  constructor(callback) {
    this.callback = callback;
    this.targets = [];
    this.records = [];
    this.scheduled = false;
    MockMutationObserver.instances.push(this);
  }

  observe(target, options = {}) {
    if (!target) return;
    this.targets.push({ target, options });
  }

  disconnect() {
    this.targets = [];
    this.records = [];
  }

  enqueue(record) {
    this.records.push(record);
    if (this.scheduled) return;
    this.scheduled = true;
    queueMicrotask(() => {
      this.scheduled = false;
      if (this.records.length === 0) return;
      const batch = this.records.splice(0, this.records.length);
      this.callback(batch, this);
    });
  }

  static notify(target, type, attributeName = null) {
    for (const obs of MockMutationObserver.instances) {
      for (const reg of obs.targets) {
        const isSelf = reg.target === target;
        let isDescendant = false;
        if (!isSelf && reg.options.subtree) {
          let cur = target?.parentNode || null;
          while (cur) {
            if (cur === reg.target) {
              isDescendant = true;
              break;
            }
            cur = cur.parentNode || null;
          }
        }
        if (!isSelf && !isDescendant) continue;

        if (type === 'childList' && reg.options.childList) {
          obs.enqueue({ type: 'childList', target });
          break;
        }
        if (type === 'attributes' && reg.options.attributes) {
          const filter = reg.options.attributeFilter;
          if (!Array.isArray(filter) || filter.includes(attributeName)) {
            obs.enqueue({ type: 'attributes', target, attributeName });
            break;
          }
        }
      }
    }
  }
}

class MockElement {
  constructor(id = '', tagName = 'DIV', ownerMap = null) {
    this.id = id;
    this.tagName = tagName;
    this.className = '';
    this._hidden = false;
    this.disabled = false;
    this.value = '';
    this.textContent = '';
    this._innerHTML = '';
    this.dataset = {};
    this.attributes = {};
    this.listeners = {};
    this.children = [];
    this.parentNode = null;
    this._ownerMap = ownerMap;
    this.focused = false;
    this.selected = false;
  }

  get hidden() {
    return this._hidden;
  }

  set hidden(val) {
    const next = Boolean(val);
    const changed = this._hidden !== next;
    this._hidden = next;
    if (changed) {
      MockMutationObserver.notify(this, 'attributes', 'hidden');
    }
  }

  setAttribute(name, value) {
    this.attributes[name] = String(value);
    if (name.startsWith('data-')) {
      const camel = name
        .slice(5)
        .replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
      this.dataset[camel] = String(value);
    }
    MockMutationObserver.notify(this, 'attributes', name);
  }

  get firstChild() {
    return this.children[0] || null;
  }

  get innerHTML() {
    return this._innerHTML;
  }

  set innerHTML(val) {
    this._innerHTML = String(val ?? '');
    if (this._ownerMap) {
      const tagRe = /<([a-z0-9]+)\b([^>]*)>/gi;
      let m;
      while ((m = tagRe.exec(this._innerHTML)) !== null) {
        const tag = m[1].toUpperCase();
        const attrs = m[2];
        const idMatch = /\bid="([^"]+)"/i.exec(attrs);
        if (!idMatch) continue;
        const childId = idMatch[1];
        let el = this._ownerMap.get(childId);
        if (!el) {
          el = new MockElement(childId, tag, this._ownerMap);
          this._ownerMap.set(childId, el);
        }
        el._hidden = /\bhidden\b/i.test(attrs);
        if (/\bdisabled\b/i.test(attrs)) el.disabled = true;
        else el.disabled = false;

        const valMatch = /\bvalue="([^"]*)"/i.exec(attrs);
        if (valMatch) {
          el.value = valMatch[1]
            .replaceAll('&quot;', '"')
            .replaceAll('&#39;', "'")
            .replaceAll('&lt;', '<')
            .replaceAll('&gt;', '>')
            .replaceAll('&amp;', '&');
        }
        if (tag === 'TEXTAREA') {
          const taRe = new RegExp(`<textarea[^>]*id="${childId}"[^>]*>([\\s\\S]*?)<\\/textarea>`, 'i');
          const ta = taRe.exec(this._innerHTML);
          if (ta) {
            el.value = ta[1]
              .replaceAll('&lt;', '<')
              .replaceAll('&gt;', '>')
              .replaceAll('&amp;', '&');
          }
        }
        if (tag === 'SELECT') {
          const selRe = new RegExp(`<select[^>]*id="${childId}"[^>]*>([\\s\\S]*?)<\\/select>`, 'i');
          const sel = selRe.exec(this._innerHTML);
          if (sel) {
            const opt = /<option\s+value="([^"]*)"[^>]*selected/i.exec(sel[1])
              || /<option\s+value="([^"]*)"/i.exec(sel[1]);
            if (opt) el.value = opt[1];
          }
        }
      }
    }
    MockMutationObserver.notify(this, 'childList');
  }

  addEventListener(type, fn) {
    (this.listeners[type] ||= []).push(fn);
  }

  dispatchEvent(type, eventInit = {}) {
    const target = eventInit.target || this;
    let cur = this;
    while (cur) {
      for (const fn of cur.listeners[type] || []) {
        fn({
          type,
          target,
          currentTarget: cur,
          preventDefault() {},
          ...eventInit,
        });
      }
      cur = cur.parentNode || null;
    }
  }

  appendChild(child) {
    child.parentNode = this;
    child._ownerMap = this._ownerMap;
    this.children.push(child);
    if (this._ownerMap && child.id) {
      this._ownerMap.set(child.id, child);
    }
    MockMutationObserver.notify(this, 'childList');
    return child;
  }

  insertBefore(child, refNode) {
    child.parentNode = this;
    child._ownerMap = this._ownerMap;
    const idx = this.children.indexOf(refNode);
    if (idx >= 0) this.children.splice(idx, 0, child);
    else this.children.push(child);
    if (this._ownerMap && child.id) {
      this._ownerMap.set(child.id, child);
    }
    MockMutationObserver.notify(this, 'childList');
    return child;
  }

  contains(node) {
    let cur = node;
    while (cur) {
      if (cur === this) return true;
      cur = cur.parentNode || null;
    }
    return false;
  }

  focus() {
    this.focused = true;
  }

  select() {
    this.selected = true;
  }

  querySelector(selector) {
    if (selector === '[data-state="loading"]') {
      return this.children.find((c) => c.dataset?.state === 'loading') || null;
    }
    if (selector === '[data-state="populated"]') {
      return this.children.find((c) => c.dataset?.state === 'populated') || null;
    }
    return null;
  }

  closest(selector) {
    let cur = this;
    while (cur) {
      if (selector === '[data-mat-tab]' && cur.dataset?.matTab) return cur;
      if (selector === '[data-tpkg-handoff]' && cur.dataset?.tpkgHandoff) return cur;
      if (selector === '[data-tpkg-close-draft]' && cur.dataset?.tpkgCloseDraft) return cur;
      cur = cur.parentNode || null;
    }
    return null;
  }
}

function createHarness(options = {}) {
  MockMutationObserver.instances = [];
  const elementsMap = new Map();
  const register = (id, tag = 'DIV') => {
    const el = new MockElement(id, tag, elementsMap);
    elementsMap.set(id, el);
    return el;
  };

  const materialsPanel = register('materialsPanel', 'SECTION');
  const matHostParent = register('matPanelCard', 'DIV');
  const matTabs = register('matTabs', 'DIV');
  const matTabTitle = register('matTabTitle', 'BUTTON');
  matTabTitle.dataset.matTab = 'title';
  const matTabKeyword = register('matTabKeyword', 'BUTTON');
  matTabKeyword.dataset.matTab = 'keyword';
  matTabs.appendChild(matTabTitle);
  matTabs.appendChild(matTabKeyword);

  const matHost = register('matHost', 'DIV');
  const matPopulated = register('matStatePopulated', 'DIV');
  matPopulated.dataset.state = 'populated';
  const matLoading = register('matStateLoading', 'DIV');
  matLoading.dataset.state = 'loading';
  matLoading._hidden = true;
  const matRows = register('matRows', 'TBODY');
  matPopulated.appendChild(matRows);
  matHost.appendChild(matPopulated);
  matHost.appendChild(matLoading);

  materialsPanel.appendChild(matHostParent);
  matHostParent.appendChild(matTabs);
  matHostParent.appendChild(matHost);

  const contentLibraryPanel = register('contentLibraryPanel', 'SECTION');
  contentLibraryPanel.appendChild(register('clHeader', 'DIV'));
  contentLibraryPanel.appendChild(register('clBodyPanel', 'DIV'));

  const skillBriefForm = register('skillBriefForm', 'FORM');
  const skillTopicInput = register('skillTopicInput', 'INPUT');
  const resultPageBody = register('resultPageBody', 'ARTICLE');
  const assetResult = register('assetResult', 'ARTICLE');
  const publishingPanel = register('publishingPanel', 'SECTION');

  const clDrawerMask = register('clDrawerMask');
  const clDrawerClose = register('clDrawerClose', 'BUTTON');
  const clDrawerBody = register('clDrawerBody');
  const clArticlePreview = register('clArticlePreview');
  const clDistSec = register('clDistSec');
  clDrawerBody.appendChild(clArticlePreview);
  clDrawerBody.appendChild(clDistSec);

  const apiCalls = [];
  const selectedSkills = [];
  const viewLoaders = {};
  let loadSkillsCalls = 0;
  let loadContentLibraryCalls = 0;
  let openDrawerCalls = 0;
  let openedViews = [];

  const state = {
    session: options.session !== undefined
      ? options.session
      : {
          user: { id: 9, role: 'admin' },
          tenant: { id: 4, subdomain: 'alpha' },
        },
    materialsType: options.materialsType ?? 'title',
    skills: options.skills ?? [],
    selectedProject: options.selectedProject ?? { id: 77, name: '青松项目' },
    clDrawerArticle: options.article ?? {
      id: 501,
      project_id: 77,
      version: 2,
      status: 'published',
      title: '青松知识引擎如何私有化部署？',
      body_markdown: '# 青松知识引擎如何私有化部署？\n\n正文。',
    },
  };

  const apiImpl = options.apiImpl || (async (path) => {
    if (path.includes('/publish-meta')) {
      return {
        object: 'article_publish_meta',
        article_id: 501,
        project_id: 77,
        version: 2,
        model_calls: 0,
        publish_meta: {
          lang: 'zh-CN',
          seo_title: '青松知识引擎如何私有化部署？ | 青松数科',
          h1: '青松知识引擎如何私有化部署？',
          meta_description: '详解三步私有化安装、多租户隔离与事实卡核验流程。',
          meta_description_info: { present: true, chars: 26, zh_equiv_len: 26, is_truncated: false },
          canonical_url: 'https://example.com/guides/deploy',
          schema_types: ['Organization', 'WebSite', 'Person', 'Article', 'HowTo'],
          json_ld_json: '{\n  "@context": "https://schema.org",\n  "@graph": []\n}',
          head_html_snippet: '<title>青松知识引擎如何私有化部署？</title>\n<script type="application/ld+json">{"@context":"https://schema.org","@graph":[]}</script>',
          completeness_warnings: [],
        },
      };
    }
    return { object: 'title_list', data: [], packages: [], model_calls: 0 };
  });

  const closureTryParseJsonValue = (raw) => {
    if (typeof raw !== 'string') return null;
    try {
      return JSON.parse(raw);
    } catch {
      return null;
    }
  };
  const closureRenderCompactTitleReport = (data) => {
    const count = Array.isArray(data?.title_candidates) ? data.title_candidates.length : 0;
    return `<div class="compact-report">base(${count})</div>`;
  };

  const GEO = {
    state,
    elements: {
      clDrawerMask,
      clDrawerClose,
      clDrawerBody,
      resultPageBody,
      assetResult,
    },
    tryParseJsonValue: closureTryParseJsonValue,
    async api(path, opts = {}) {
      apiCalls.push({ path, opts });
      return apiImpl(path, opts);
    },
    escapeHtml(val) {
      return String(val ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#39;');
    },
    validationMessage(err) {
      return err?.body?.message || err?.message || '';
    },
    registerViewLoader(view, fn) {
      (viewLoaders[view] ||= []).push(fn);
    },
    openWorkspaceView(view) {
      openedViews.push(view);
    },
    async loadMaterials() {},
    renderCompactTitleReport(data) {
      return closureRenderCompactTitleReport(data);
    },
    renderStructuredReportHtml(data) {
      // Mirrors real geo-entry-reports.js:183-193 closure call (does NOT call GEO.renderCompactTitleReport)
      const parsed = closureTryParseJsonValue(data) || data;
      if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
        return '<div class="report-doc"><p class="muted">暂无结构化内容。</p></div>';
      }
      if (
        Array.isArray(parsed.title_candidates)
        && typeof parsed.recommended_id === 'string'
        && typeof parsed.recommendation === 'string'
        && Array.isArray(parsed.usage_advice)
      ) {
        return closureRenderCompactTitleReport(parsed);
      }
      return '<div class="report-doc">generic-structured-report</div>';
    },
    renderProjectHome() {},
    async loadSkills() {
      loadSkillsCalls++;
      state.skills = [
        {
          id: 'yao-geo-explainer-builder',
          name: '解释型文章',
          brief_fields: [{ name: 'topic', type: 'text' }],
        },
        {
          id: 'yao-geo-comparison-builder',
          name: '对比型文章',
          brief_fields: [{ name: 'comparison_topic', type: 'text' }],
        },
      ];
    },
    selectRecommendedSkill(skill) {
      selectedSkills.push(skill);
    },
    async loadContentLibrary() {
      loadContentLibraryCalls++;
    },
    async clOpenDrawer(article) {
      openDrawerCalls++;
      state.clDrawerArticle = article;
      clDrawerMask.hidden = false;
    },
    clCloseDrawer() {
      clDrawerMask.hidden = true;
    },
    clIsArticle(article) {
      return article?.content_type !== 'geo_analysis';
    },
    renderResultPageLoaded(article) {
      state.resultArticle = article;
    },
  };

  const navObj = options.navigator !== undefined ? options.navigator : {};

  const context = createContext({
    window: { GEO, navigator: navObj, MutationObserver: MockMutationObserver },
    globalThis: { navigator: navObj, MutationObserver: MockMutationObserver },
    navigator: navObj,
    MutationObserver: MockMutationObserver,
    queueMicrotask,
    document: {
      getElementById(id) {
        return elementsMap.get(id) || null;
      },
      createElement(tag) {
        return new MockElement('', String(tag || 'DIV').toUpperCase(), elementsMap);
      },
      querySelector(sel) {
        if (
          sel === '#skillBriefForm [name="topic"]'
          || sel === '#skillBriefForm [name="comparison_topic"]'
        ) {
          return skillTopicInput;
        }
        if (sel === '#skillBriefForm [name="seo_title"]') {
          return elementsMap.get('skillPrefillSeoTitle') || null;
        }
        if (sel === '#skillBriefForm [name="seo_description"]') {
          return elementsMap.get('skillPrefillSeoDesc') || null;
        }
        if (sel === '#skillBriefForm [name="og_title"]') {
          return elementsMap.get('skillPrefillOgTitle') || null;
        }
        if (sel === '#skillBriefForm [name="og_description"]') {
          return elementsMap.get('skillPrefillOgDesc') || null;
        }
        return null;
      },
    },
    setTimeout,
    clearTimeout,
    console,
  });

  runInContext(titlePkgSource, context);
  runInContext(publishMetaSource, context);

  return {
    GEO,
    state,
    elementsMap,
    apiCalls,
    selectedSkills,
    skillTopicInput,
    viewLoaders,
    openedViews,
    getLoadSkillsCalls: () => loadSkillsCalls,
    getLoadContentLibraryCalls: () => loadContentLibraryCalls,
    getOpenDrawerCalls: () => openDrawerCalls,
    setNavigator(nextNav) {
      context.navigator = nextNav;
      context.window.navigator = nextNav;
      context.globalThis.navigator = nextNav;
    },
  };
}

test('Blade script tags, route registration, token CSS, and zero inline-style guardrails hold for M4 scripts', () => {
  assert.match(welcomeBlade, /geo-title-packages\.js/);
  assert.match(welcomeBlade, /geo-article-publish-meta\.js/);
  assert.match(routesPhp, /articles\/\{article\}\/publish-meta/);
  assert.match(componentsCss, /\.geo-app\s+\.geo-tpkg-item\b/);
  assert.match(componentsCss, /\.geo-app\s+\.geo-pubmeta-card\b/);

  for (const src of [titlePkgSource, publishMetaSource]) {
    assert.doesNotMatch(src, /\bstyle\s*=/i);
    assert.doesNotMatch(src, /\.style\./);
    assert.doesNotMatch(src, /setProperty\s*\(/);
  }
  assert.doesNotMatch(componentsCss, /transition\s*:\s*all\b/i);
  assert.doesNotMatch(componentsCss, /ease-in-out/i);
});

test('renders title packages with cannibalization warning and performs zero-cost cold-start prefill to explainer, comparison, and new draft', async () => {
  const samplePackage = {
    id: 'T1',
    material_title_id: 88,
    title: '青松数科 vs 传统维基：离线部署权限怎么对比？',
    seo_title: '青松数科 vs 传统维基：离线部署权限怎么对比？ | 青松数科',
    h1: '青松数科 vs 传统维基：离线部署权限怎么对比？',
    meta_description: '围绕离线部署权限、多租户隔离与运维成本梳理结构化选型要点。',
    og_title: '青松数科 vs 传统维基选型对比',
    og_description: '梳理多租户隔离与免容器部署核对清单。',
    recommended_content_type: 'comparison',
    recommended_skill_id: 'yao-geo-comparison-builder',
    required_evidence_blocks: ['M1_query_aligned_h1', 'M2_direct_answer_lead', 'M5_comparison_table', 'M8_entity_fact_card'],
    geo_eval: {
      zh_equiv_len: 23.0,
      length_status: 'optimal',
      is_optimal_length: true,
      is_pr_tone: false,
      vague_absolutes: [],
      negative_pivots: [],
      editorial_scores_provided: true,
      weighted_score_100: 90,
      cannibalization: {
        checked: true,
        threshold: 0.65,
        has_conflict: true,
        max_similarity: 0.78,
        conflicts: [
          {
            article_id: 309,
            title: '青松数科与传统维基离线部署权限对比',
            matched_field: 'title',
            similarity: 0.78,
            status: 'published',
          },
        ],
      },
    },
  };

  let savedDraftBody = null;
  const harness = createHarness({
    skills: [], // Cold start: skills not loaded yet
    async apiImpl(path, opts = {}) {
      if (path.startsWith('/api/v1/materials/titles')) {
        return {
          object: 'title_list',
          data: [{ id: 88, title: samplePackage.title }],
          packages: [samplePackage],
          model_calls: 0,
        };
      }
      if (path === '/api/v1/articles' && opts.method === 'POST') {
        savedDraftBody = opts.body;
        return {
          id: 612,
          project_id: 77,
          version: 1,
          status: 'draft',
          ...opts.body,
        };
      }
      if (path.includes('/publish-meta')) {
        return { object: 'article_publish_meta', article_id: 501, publish_meta: { schema_types: [], completeness_warnings: [] } };
      }
      throw new Error(`Unexpected API call: ${path}`);
    },
  });

  await harness.GEO.loadMaterialTitlePackages();
  const matHost = harness.elementsMap.get('matTitlePackagesHost');
  assert.ok(matHost);
  assert.match(matHost.innerHTML, /#309《青松数科与传统维基离线部署权限对比》/);
  assert.match(matHost.innerHTML, /78%/);
  assert.match(matHost.innerHTML, /GEOLab 加权 90 分/);

  // Compact report augmentation also renders cannibalization & handoff buttons
  const reportHtml = harness.GEO.renderCompactTitleReport({
    title_packages: [samplePackage],
  });
  assert.match(reportHtml, /id="reportTitlePackagesHost"/);
  assert.match(reportHtml, /站内防关键词蚕食提醒/);

  // 1) Cold-start handoff to explainer: awaits loadSkills(), auto_execute=false, 0 API/model calls!
  const apiCountBefore = harness.apiCalls.length;
  const explainerPrefill = await harness.GEO.handoffTitlePackage(samplePackage, 'explainer');
  await new Promise((r) => setTimeout(r, 10));

  assert.equal(harness.getLoadSkillsCalls(), 1, 'Cold-start handoff must await GEO.loadSkills()');
  assert.equal(explainerPrefill.skill_id, 'yao-geo-explainer-builder');
  assert.equal(explainerPrefill.auto_execute, false);
  assert.equal(harness.skillTopicInput.value, samplePackage.title);
  assert.equal(harness.elementsMap.get('skillPrefillSeoTitle').value, samplePackage.seo_title);
  assert.equal(harness.elementsMap.get('skillPrefillSeoDesc').value, samplePackage.meta_description);
  assert.equal(harness.elementsMap.get('skillPrefillOgTitle').value, samplePackage.og_title);
  assert.equal(harness.elementsMap.get('skillPrefillOgDesc').value, samplePackage.og_description);
  assert.equal(harness.apiCalls.length, apiCountBefore, 'Skill handoff must make 0 API/model calls');

  // 2) Handoff to comparison: uses already-loaded skills, auto_execute=false, 0 API/model calls
  const compPrefill = await harness.GEO.handoffTitlePackage(samplePackage, 'comparison');
  assert.equal(compPrefill.skill_id, 'yao-geo-comparison-builder');
  assert.equal(compPrefill.auto_execute, false);
  assert.equal(harness.apiCalls.length, apiCountBefore);

  // 3) Handoff to new_draft: opens composer with seo_title/seo_description/og_* prefilled, 0 API calls until user submits!
  const draftPrefill = await harness.GEO.handoffTitlePackage(samplePackage, 'new_draft');
  assert.equal(draftPrefill.auto_execute, false);
  assert.equal(harness.apiCalls.length, apiCountBefore, 'Opening new draft composer must not auto-create or charge');
  assert.equal(harness.elementsMap.get('tpkgDraftSeoTitle').value, samplePackage.seo_title);
  assert.equal(harness.elementsMap.get('tpkgDraftSeoDesc').value, samplePackage.meta_description);
  assert.equal(harness.elementsMap.get('tpkgDraftOgTitle').value, samplePackage.og_title);
  assert.equal(harness.elementsMap.get('tpkgDraftOgDesc').value, samplePackage.og_description);

  // User explicitly clicks save on draft composer -> saves draft (0 model calls), refreshes loadContentLibrary() & clOpenDrawer()
  const createdDraft = await harness.GEO.submitTitlePackageDraftForm({ preventDefault() {} });
  assert.equal(createdDraft.id, 612);
  assert.equal(savedDraftBody.status, 'draft');
  assert.equal(savedDraftBody.seo_title, samplePackage.seo_title);
  assert.equal(savedDraftBody.og_title, samplePackage.og_title);
  assert.equal(harness.getLoadContentLibraryCalls(), 1);
  assert.equal(harness.getOpenDrawerCalls(), 1);
});

test('publish-meta panel enforces honest clipboard failure when clipboard API is missing or rejects, and succeeds when writeText resolves', async () => {
  // Case 1: navigator.clipboard is completely missing
  const harness = createHarness({
    navigator: {},
  });
  await new Promise((r) => setTimeout(r, 10));

  const metaSec = harness.elementsMap.get('clGeoPublishMetaSec');
  assert.ok(metaSec, 'Publish meta section must mount in article detail drawer');
  assert.match(metaSec.innerHTML, /Organization/);
  assert.match(metaSec.innerHTML, /HowTo/);

  const missingOk = await harness.GEO.copyArticlePublishMeta('head');
  assert.equal(missingOk, false, 'Missing navigator.clipboard.writeText must honestly return false');
  assert.equal(harness.elementsMap.get('geoPubMetaManualWrap').hidden, false, 'Manual fallback box must open when clipboard is unavailable');
  assert.match(harness.elementsMap.get('geoPubMetaManualCopyBox').value, /application\/ld\+json/);
  assert.match(harness.elementsMap.get('geoPubMetaStatusMsg').textContent, /不支持剪贴板自动写入/);
  assert.doesNotMatch(harness.elementsMap.get('geoPubMetaStatusMsg').textContent, /^已复制/);

  // Case 2: navigator.clipboard.writeText exists but rejects (permission denied)
  harness.setNavigator({
    clipboard: {
      async writeText() {
        throw new Error('NotAllowedError');
      },
    },
  });
  const rejectedOk = await harness.GEO.copyArticlePublishMeta('jsonld');
  assert.equal(rejectedOk, false, 'Rejected writeText promise must honestly return false');
  assert.equal(harness.elementsMap.get('geoPubMetaManualWrap').hidden, false);
  assert.match(harness.elementsMap.get('geoPubMetaManualCopyBox').value, /@graph/);
  assert.match(harness.elementsMap.get('geoPubMetaStatusMsg').textContent, /失败|被拒绝/);

  // Case 3: navigator.clipboard.writeText resolves cleanly
  let copiedText = '';
  harness.setNavigator({
    clipboard: {
      async writeText(val) {
        copiedText = val;
      },
    },
  });
  const resolvedOk = await harness.GEO.copyArticlePublishMeta('head');
  assert.equal(resolvedOk, true);
  assert.match(copiedText, /<title>青松知识引擎如何私有化部署？<\/title>/);
  assert.equal(harness.elementsMap.get('geoPubMetaManualWrap').hidden, true, 'Manual box hides after verified copy');
  assert.match(harness.elementsMap.get('geoPubMetaStatusMsg').textContent, /^已复制/);
});

test('viewer role disables title handoff buttons and late responses across tenant/article switch are discarded', async () => {
  const firstMetaReq = deferred();
  const viewerHarness = createHarness({
    session: {
      user: { id: 33, role: 'viewer' },
      tenant: { id: 4, subdomain: 'alpha' },
    },
    apiImpl(path) {
      if (path.includes('/articles/501/publish-meta')) return firstMetaReq.promise;
      return Promise.resolve({
        object: 'title_list',
        data: [{ id: 1, title: '只读标题' }],
        packages: [{ id: 'T1', title: '只读标题', geo_eval: { zh_equiv_len: 20, length_status: 'optimal', cannibalization: {} } }],
      });
    },
  });

  await viewerHarness.GEO.loadMaterialTitlePackages();
  const matHtml = viewerHarness.elementsMap.get('matTitlePackagesHost').innerHTML;
  assert.match(matHtml, /data-tpkg-handoff="explainer" disabled/);
  assert.equal(await viewerHarness.GEO.handoffTitlePackage({ title: '只读标题' }, 'explainer'), false);

  // Switch tenant/account while article 501 publish-meta request from old tenant is still in-flight
  viewerHarness.state.session = {
    user: { id: 99, role: 'admin' },
    tenant: { id: 12, subdomain: 'beta' },
  };
  const sec = viewerHarness.elementsMap.get('clGeoPublishMetaSec');
  sec.innerHTML = '<div class="current-tenant-marker">新工作区当前内容</div>';

  firstMetaReq.resolve({
    object: 'article_publish_meta',
    article_id: 501,
    publish_meta: {
      seo_title: '旧租户迟到元数据（严禁覆盖）',
      schema_types: ['Article'],
      completeness_warnings: [],
    },
  });
  await new Promise((r) => setTimeout(r, 10));

  assert.doesNotMatch(sec.innerHTML, /旧租户迟到元数据/);
  assert.match(sec.innerHTML, /新工作区当前内容/);
});

test('GEO.renderStructuredReportHtml renders #reportTitlePackagesHost via closure-internal compact report path, handles JSON string input without duplication, and delegates clicks in #resultPageBody and #assetResult', async () => {
  const reportPkg = {
    id: 'C1',
    title: '企业知识库私有化部署如何验收？',
    seo_title: '企业知识库私有化部署如何验收？ | 青松数科',
    h1: '企业知识库私有化部署如何验收？',
    meta_description: '从租户隔离、事实卡溯源与免容器脚本三项指标核对私有化验收清单。',
    og_title: '企业知识库私有化验收清单',
    og_description: '三项核心验收标准与证据块指南。',
    recommended_content_type: 'explainer',
    required_evidence_blocks: ['M1_query_aligned_h1', 'M6_ordered_steps'],
    geo_eval: {
      zh_equiv_len: 16.0,
      length_status: 'acceptable',
      cannibalization: { checked: true, has_conflict: false, conflicts: [] },
    },
  };

  const compactPayload = {
    report_title: '标题优化报告',
    title_candidates: [
      { id: 'C1', title: reportPkg.title, intent: '私有化验收', why_it_works: '直击验收动作', scores: {} },
    ],
    recommended_id: 'C1',
    recommendation: '优先作为科普指南主标题',
    usage_advice: ['搭配有序步骤证据块'],
    title_packages: [reportPkg],
  };

  const harness = createHarness({
    skills: [
      {
        id: 'yao-geo-explainer-builder',
        name: '解释型文章',
        brief_fields: [{ name: 'topic', type: 'text' }],
      },
      {
        id: 'yao-geo-comparison-builder',
        name: '对比型文章',
        brief_fields: [{ name: 'comparison_topic', type: 'text' }],
      },
    ],
  });
  await new Promise((r) => setTimeout(r, 10));

  // 1) Object payload through real closure-style GEO.renderStructuredReportHtml (does NOT call GEO.renderCompactTitleReport)
  const structuredHtml = harness.GEO.renderStructuredReportHtml(compactPayload, { omitTitle: true, reader: true });
  assert.match(structuredHtml, /id="reportTitlePackagesHost"/, 'renderStructuredReportHtml must append #reportTitlePackagesHost');
  assert.equal((structuredHtml.match(/id="reportTitlePackagesHost"/g) || []).length, 1, 'must not duplicate #reportTitlePackagesHost');

  // 2) JSON string payload parsed via GEO.tryParseJsonValue
  const fromJsonHtml = harness.GEO.renderStructuredReportHtml(JSON.stringify(compactPayload));
  assert.match(fromJsonHtml, /id="reportTitlePackagesHost"/, 'JSON string input must also append #reportTitlePackagesHost');
  assert.equal((fromJsonHtml.match(/id="reportTitlePackagesHost"/g) || []).length, 1);

  // 3) Click delegation on #resultPageBody
  const resultPageBody = harness.elementsMap.get('resultPageBody');
  resultPageBody.innerHTML = structuredHtml;
  const resultBtn = new MockElement('', 'BUTTON', harness.elementsMap);
  resultBtn.dataset = { tpkgSource: 'report', tpkgIndex: '0', tpkgHandoff: 'explainer' };
  resultPageBody.appendChild(resultBtn);

  const apiBefore = harness.apiCalls.length;
  resultBtn.dispatchEvent('click');
  await new Promise((r) => setTimeout(r, 10));

  assert.equal(harness.state.pendingSkillPrefill?.skill_id, 'yao-geo-explainer-builder');
  assert.equal(harness.state.pendingSkillPrefill?.title, reportPkg.title);
  assert.equal(harness.state.pendingSkillPrefill?.auto_execute, false);
  assert.equal(harness.apiCalls.length, apiBefore, 'Delegated report handoff in #resultPageBody must make 0 API/model calls');

  // 4) Click delegation on #assetResult (geo-entry.js:2219 articleStructuredReport path)
  const assetResult = harness.elementsMap.get('assetResult');
  assetResult.innerHTML = `<section class="structured-report">${fromJsonHtml}</section>`;
  const assetBtn = new MockElement('', 'BUTTON', harness.elementsMap);
  assetBtn.dataset = { tpkgSource: 'report', tpkgIndex: '0', tpkgHandoff: 'comparison' };
  assetResult.appendChild(assetBtn);

  assetBtn.dispatchEvent('click');
  await new Promise((r) => setTimeout(r, 10));

  assert.equal(harness.state.pendingSkillPrefill?.skill_id, 'yao-geo-comparison-builder');
  assert.equal(harness.state.pendingSkillPrefill?.seo_title, reportPkg.seo_title);
  assert.equal(harness.state.pendingSkillPrefill?.auto_execute, false);
  assert.equal(harness.apiCalls.length, apiBefore, 'Delegated report handoff in #assetResult must make 0 API/model calls');
});

test('closure-local material tab switch immediately hides/clears #matTitlePackagesHost, #matRows mutation auto-refreshes title packages, and clearing selectedProject discards stale response', async () => {
  let currentPackages = [
    {
      id: 'T1',
      material_title_id: 10,
      title: '第一版标题：私有化部署指南',
      seo_title: '第一版标题：私有化部署指南',
      h1: '第一版标题：私有化部署指南',
      meta_description: '第一版描述',
      geo_eval: { zh_equiv_len: 13, length_status: 'too_short', cannibalization: {} },
    },
  ];
  let titleFetchGate = null;

  const harness = createHarness({
    apiImpl(path) {
      if (path.startsWith('/api/v1/materials/titles')) {
        if (titleFetchGate) return titleFetchGate.promise;
        return Promise.resolve({
          object: 'title_list',
          data: currentPackages.map((p) => ({ id: p.material_title_id, title: p.title })),
          packages: currentPackages,
          model_calls: 0,
        });
      }
      return Promise.resolve({
        object: 'article_publish_meta',
        article_id: 501,
        publish_meta: { schema_types: [], completeness_warnings: [] },
      });
    },
  });

  await harness.GEO.loadMaterialTitlePackages();
  const pkgHost = harness.elementsMap.get('matTitlePackagesHost');
  assert.ok(pkgHost);
  assert.equal(pkgHost.hidden, false);
  assert.match(pkgHost.innerHTML, /第一版标题：私有化部署指南/);

  // 1) Simulate closure-local matActivateTab('keyword'): updates state.materialsType + clicks #matTabs (does NOT call GEO.loadMaterials)
  harness.state.materialsType = 'keyword';
  harness.elementsMap.get('matTabKeyword').dispatchEvent('click');

  assert.equal(pkgHost.hidden, true, 'Switching to keyword tab via #matTabs must immediately hide #matTitlePackagesHost');
  assert.equal(pkgHost.innerHTML, '', 'Switching to keyword tab via #matTabs must immediately clear #matTitlePackagesHost');

  // 2) Switch back to title tab via #matTabs click -> reloads packages
  harness.state.materialsType = 'title';
  harness.elementsMap.get('matTabTitle').dispatchEvent('click');
  await new Promise((r) => setTimeout(r, 15));

  assert.equal(pkgHost.hidden, false);
  assert.match(pkgHost.innerHTML, /第一版标题：私有化部署指南/);

  // 3) Simulate programmatic closure-local tab switch without #matTabs click (state.materialsType='image' + #matHost state mutation)
  harness.state.materialsType = 'image';
  harness.elementsMap.get('matStateLoading').hidden = false;
  await new Promise((r) => setTimeout(r, 15));

  assert.equal(pkgHost.hidden, true, '#matHost mutation on non-title tab must hide #matTitlePackagesHost');
  assert.equal(pkgHost.innerHTML, '', '#matHost mutation on non-title tab must clear #matTitlePackagesHost');
  harness.elementsMap.get('matStateLoading').hidden = true;

  // 4) Return to title tab and simulate closure-local add/edit/delete title mutating #matRows directly
  harness.state.materialsType = 'title';
  currentPackages = [
    {
      id: 'T1',
      material_title_id: 11,
      title: '新增后自动刷新的第二版标题：企业知识库怎么选？',
      seo_title: '新增后自动刷新的第二版标题：企业知识库怎么选？',
      h1: '新增后自动刷新的第二版标题：企业知识库怎么选？',
      meta_description: '第二版描述',
      geo_eval: { zh_equiv_len: 23, length_status: 'optimal', cannibalization: {} },
    },
  ];
  const titleCallsBeforeMutation = harness.apiCalls.filter((c) => c.path.startsWith('/api/v1/materials/titles')).length;
  const matRows = harness.elementsMap.get('matRows');
  matRows.innerHTML = '<tr><td>临时刷新 1</td></tr>';
  matRows.innerHTML = '<tr><td>新增后自动刷新的第二版标题：企业知识库怎么选？</td></tr>';
  await new Promise((r) => setTimeout(r, 20));

  const titleCallsAfterMutation = harness.apiCalls.filter((c) => c.path.startsWith('/api/v1/materials/titles')).length;
  assert.equal(
    titleCallsAfterMutation - titleCallsBeforeMutation,
    1,
    'Multiple synchronous #matRows mutations must coalesce into 1 automatic /api/v1/materials/titles refresh without self-triggering',
  );
  assert.equal(pkgHost.hidden, false);
  assert.match(pkgHost.innerHTML, /新增后自动刷新的第二版标题：企业知识库怎么选？/);

  // 5) Tightened stale-project guard: clearing state.selectedProject = null while project 77 request is in-flight must discard stale response
  titleFetchGate = deferred();
  const inFlightPromise = harness.GEO.loadMaterialTitlePackages();
  pkgHost.innerHTML = '<div class="fresh-no-project-state">当前无项目基线</div>';
  harness.state.selectedProject = null;

  titleFetchGate.resolve({
    object: 'title_list',
    data: [{ id: 99, title: '旧项目 77 迟到防蚕食结果' }],
    packages: [
      {
        id: 'T9',
        material_title_id: 99,
        title: '旧项目 77 迟到防蚕食结果',
        geo_eval: { zh_equiv_len: 20, length_status: 'optimal', cannibalization: {} },
      },
    ],
  });
  const staleRes = await inFlightPromise;
  assert.equal(staleRes, null, 'Clearing selectedProject to null during in-flight request must discard stale project response');
  assert.doesNotMatch(pkgHost.innerHTML, /旧项目 77 迟到防蚕食结果/);
  assert.match(pkgHost.innerHTML, /当前无项目基线/);
});

test('unchecked cannibalization shows 待选项目查重 instead of 无站内撞题, and concurrent publish-meta drawer sync fires only 1 request', async () => {
  const publishMetaGate = deferred();
  let failFirstMeta = false;
  let metaAttempts = 0;

  const harness = createHarness({
    selectedProject: null,
    apiImpl(path) {
      if (path.startsWith('/api/v1/materials/titles')) {
        return Promise.resolve({
          object: 'title_list',
          data: [
            { id: 1, title: '未选项目待查重标题示例：GEO 如何落地？' },
            { id: 2, title: '已完成项目查重无冲突标题示例：GEO 验收清单' },
          ],
          packages: [
            {
              id: 'MAT-1',
              material_title_id: 1,
              title: '未选项目待查重标题示例：GEO 如何落地？',
              seo_title: '未选项目待查重标题示例：GEO 如何落地？',
              h1: '未选项目待查重标题示例：GEO 如何落地？',
              meta_description: '描述 A',
              geo_eval: {
                zh_equiv_len: 19,
                length_status: 'optimal',
                cannibalization: { checked: false, has_conflict: false, conflicts: [] },
              },
            },
            {
              id: 'MAT-2',
              material_title_id: 2,
              title: '已完成项目查重无冲突标题示例：GEO 验收清单',
              seo_title: '已完成项目查重无冲突标题示例：GEO 验收清单',
              h1: '已完成项目查重无冲突标题示例：GEO 验收清单',
              meta_description: '描述 B',
              geo_eval: {
                zh_equiv_len: 21,
                length_status: 'optimal',
                cannibalization: { checked: true, has_conflict: false, conflicts: [] },
              },
            },
          ],
          model_calls: 0,
        });
      }
      if (path.includes('/publish-meta')) {
        metaAttempts += 1;
        if (metaAttempts === 1 && failFirstMeta) {
          return Promise.reject(new Error('模拟首次失败'));
        }
        if (metaAttempts === 1) {
          return publishMetaGate.promise;
        }
        return Promise.resolve({
          object: 'article_publish_meta',
          article_id: 501,
          publish_meta: {
            seo_title: '重试后成功标题',
            schema_types: ['Article'],
            completeness_warnings: [],
          },
        });
      }
      return Promise.resolve({ object: 'ok' });
    },
  });

  // 1) Unchecked cannibalization must render 待选项目查重 (not 无站内撞题)
  await harness.GEO.loadMaterialTitlePackages();
  const pkgHost = harness.elementsMap.get('matTitlePackagesHost');
  assert.ok(pkgHost);
  const firstCardMatch = pkgHost.innerHTML.match(/data-tpkg-card="MAT-1"[\s\S]*?(?=data-tpkg-card="MAT-2")/);
  const secondCardMatch = pkgHost.innerHTML.match(/data-tpkg-card="MAT-2"[\s\S]*$/);
  assert.ok(firstCardMatch, 'MAT-1 card should render');
  assert.ok(secondCardMatch, 'MAT-2 card should render');
  assert.match(firstCardMatch[0], /待选项目查重/);
  assert.doesNotMatch(firstCardMatch[0], /无站内撞题/);
  assert.match(secondCardMatch[0], /无站内撞题/);

  // 2) Concurrent drawer sync while first publish-meta fetch is in-flight must NOT trigger duplicate GET
  const metaCallsBefore = harness.apiCalls.filter((c) => c.path.includes('/publish-meta')).length;
  // Reset drawer article to trigger fresh open
  harness.state.clDrawerArticle = { id: 501, project_id: 77, version: 3, title: '去重验证文章' };
  const pA = harness.GEO.syncDrawerPublishMetaSection();
  // Simulate sibling drawer sections appending while request is still in-flight
  harness.GEO.syncDrawerPublishMetaSection();
  harness.GEO.syncDrawerPublishMetaSection();
  const metaCallsDuringFlight = harness.apiCalls.filter((c) => c.path.includes('/publish-meta')).length;
  assert.equal(
    metaCallsDuringFlight - metaCallsBefore,
    1,
    'Concurrent syncDrawerPublishMetaSection calls for same article signature must only issue 1 GET /publish-meta',
  );

  publishMetaGate.resolve({
    object: 'article_publish_meta',
    article_id: 501,
    publish_meta: {
      seo_title: '去重验证文章 | 青松数科',
      schema_types: ['Organization', 'Article'],
      completeness_warnings: [],
    },
  });
  await pA;
  await new Promise((r) => setTimeout(r, 15));

  // 3) If a publish-meta load fails, loadedSignature resets so next sync can retry
  failFirstMeta = true;
  metaAttempts = 0;
  harness.state.clDrawerArticle = { id: 502, project_id: 77, version: 1, title: '失败重试文章' };
  await harness.GEO.loadArticlePublishMeta(harness.state.clDrawerArticle, { prefix: 'clPubMeta', force: true });
  const callsAfterFailure = harness.apiCalls.filter((c) => c.path.includes('/articles/502/publish-meta')).length;
  assert.equal(callsAfterFailure, 1);

  await harness.GEO.syncDrawerPublishMetaSection();
  const callsAfterRetry = harness.apiCalls.filter((c) => c.path.includes('/articles/502/publish-meta')).length;
  assert.equal(callsAfterRetry, 2, 'Failed publish-meta request must clear loadedSignature so subsequent sync retries');
});

test('#result article view mounts M4 publish-meta card, keeps honest clipboard fallback, and hides on non-article reports', async () => {
  const harness = createHarness({
    navigator: {}, // clipboard intentionally unavailable
    apiImpl: async (path) => {
      if (path.includes('/articles/601/publish-meta')) {
        return {
          object: 'article_publish_meta',
          article_id: 601,
          project_id: 77,
          version: 1,
          model_calls: 0,
          publish_meta: {
            lang: 'zh-CN',
            seo_title: '龙帮薄脆风干牛肉选购指南',
            h1: '龙帮薄脆风干牛肉选购指南',
            meta_description: '详解配料表与工艺差异。',
            meta_description_info: { present: true, chars: 11, zh_equiv_len: 11, is_truncated: false },
            canonical_url: 'https://example.com/beef-guide',
            schema_types: ['Organization', 'Article', 'FAQPage'],
            json_ld_json: '{"@context":"https://schema.org","@graph":[{"@type":"Article"}]}',
            head_html_snippet: '<title>龙帮薄脆风干牛肉选购指南</title>',
            completeness_warnings: [],
          },
        };
      }
      return { object: 'ok' };
    },
  });

  const resultPanel = new MockElement('resultPanel', 'SECTION', harness.elementsMap);
  const reportUseOptions = new MockElement('reportUseOptions', 'DETAILS', harness.elementsMap);
  harness.elementsMap.set('resultPanel', resultPanel);
  harness.elementsMap.set('reportUseOptions', reportUseOptions);
  resultPanel.appendChild(reportUseOptions);

  harness.GEO.renderResultPageLoaded({ id: 601, project_id: 77, version: 1, content_type: 'explainer', title: '龙帮指南' });
  await new Promise((r) => setTimeout(r, 20));

  const host = harness.elementsMap.get('resultGeoPublishMetaSec');
  assert.ok(host, '#resultGeoPublishMetaSec must be mounted inside #resultPanel');
  assert.equal(host.hidden, false);
  assert.match(host.innerHTML, /龙帮薄脆风干牛肉选购指南/);
  assert.match(host.innerHTML, /FAQPage/);
  assert.match(host.innerHTML, /resultPageMetaCopyJsonLdBtn/);

  // Honest clipboard failure when navigator.clipboard is missing
  const copied = await harness.GEO.copyArticlePublishMeta('jsonld', 'resultPageMeta');
  assert.equal(copied, false);
  const statusEl = harness.elementsMap.get('resultPageMetaStatusMsg');
  const manualBox = harness.elementsMap.get('resultPageMetaManualCopyBox');
  if (statusEl) assert.match(statusEl.className, /is-danger/);
  if (manualBox) assert.match(manualBox.value, /"@graph"/);

  // Switching to non-article report hides & clears #resultGeoPublishMetaSec
  harness.GEO.renderResultPageLoaded({ id: 100, project_id: 77, content_type: 'geo_analysis', title: '综合诊断' });
  assert.equal(host.hidden, true);
  assert.equal(host.innerHTML, '');
});
