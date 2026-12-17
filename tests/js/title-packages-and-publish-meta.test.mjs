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

class MockElement {
  constructor(id = '', tagName = 'DIV', ownerMap = null) {
    this.id = id;
    this.tagName = tagName;
    this.className = '';
    this.hidden = false;
    this.disabled = false;
    this.value = '';
    this.textContent = '';
    this._innerHTML = '';
    this.dataset = {};
    this.listeners = {};
    this.children = [];
    this.parentNode = null;
    this._ownerMap = ownerMap;
    this.focused = false;
    this.selected = false;
  }

  get firstChild() {
    return this.children[0] || null;
  }

  get innerHTML() {
    return this._innerHTML;
  }

  set innerHTML(val) {
    this._innerHTML = String(val ?? '');
    if (!this._ownerMap) return;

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
      if (/\bhidden\b/i.test(attrs)) el.hidden = true;
      else el.hidden = false;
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

  addEventListener(type, fn) {
    (this.listeners[type] ||= []).push(fn);
  }

  appendChild(child) {
    child.parentNode = this;
    child._ownerMap = this._ownerMap;
    this.children.push(child);
    if (this._ownerMap && child.id) {
      this._ownerMap.set(child.id, child);
    }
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
    return child;
  }

  focus() {
    this.focused = true;
  }

  select() {
    this.selected = true;
  }

  querySelector() {
    return null;
  }

  closest() {
    return null;
  }
}

function createHarness(options = {}) {
  const elementsMap = new Map();
  const register = (id, tag = 'DIV') => {
    const el = new MockElement(id, tag, elementsMap);
    elementsMap.set(id, el);
    return el;
  };

  const materialsPanel = register('materialsPanel', 'SECTION');
  const matHostParent = register('matPanelCard', 'DIV');
  const matHost = register('matHost', 'DIV');
  materialsPanel.appendChild(matHostParent);
  matHostParent.appendChild(matHost);

  const contentLibraryPanel = register('contentLibraryPanel', 'SECTION');
  contentLibraryPanel.appendChild(register('clHeader', 'DIV'));
  contentLibraryPanel.appendChild(register('clBodyPanel', 'DIV'));

  const skillBriefForm = register('skillBriefForm', 'FORM');
  const skillTopicInput = register('skillTopicInput', 'INPUT');
  const resultPageBody = register('resultPageBody', 'ARTICLE');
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

  const GEO = {
    state,
    elements: {
      clDrawerMask,
      clDrawerClose,
      clDrawerBody,
    },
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
    renderCompactTitleReport() {
      return '<div class="compact-report">base</div>';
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
  };

  const navObj = options.navigator !== undefined ? options.navigator : {};

  const context = createContext({
    window: { GEO, navigator: navObj },
    globalThis: { navigator: navObj },
    navigator: navObj,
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
