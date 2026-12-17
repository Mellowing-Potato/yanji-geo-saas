import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { test } from 'node:test';

const welcomeBlade = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const componentsCss = readFileSync(new URL('../../public/geo-components.css', import.meta.url), 'utf8');
const routesPhp = readFileSync(new URL('../../routes/api.php', import.meta.url), 'utf8');
const scriptSource = readFileSync(new URL('../../public/geo-article-polish.js', import.meta.url), 'utf8');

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
  }

  get nextSibling() {
    if (!this.parentNode) return null;
    const idx = this.parentNode.children.indexOf(this);
    return idx >= 0 && idx + 1 < this.parentNode.children.length
      ? this.parentNode.children[idx + 1]
      : null;
  }

  get innerHTML() {
    return this._innerHTML;
  }

  set innerHTML(val) {
    this._innerHTML = String(val ?? '');
    if (!this._ownerMap) return;
    // Register sub-elements by id so byId(...) resolves rendered controls
    const idRe = /<([a-z0-9]+)\b[^>]*\bid="([^"]+)"[^>]*>/gi;
    let m;
    while ((m = idRe.exec(this._innerHTML)) !== null) {
      const tag = m[1].toUpperCase();
      const childId = m[2];
      let el = this._ownerMap.get(childId);
      if (!el) {
        el = new MockElement(childId, tag, this._ownerMap);
        this._ownerMap.set(childId, el);
      }
      if (tag === 'SELECT') {
        const selBlockRe = new RegExp(`<select[^>]*id="${childId}"[^>]*>([\\s\\S]*?)<\\/select>`, 'i');
        const block = selBlockRe.exec(this._innerHTML);
        if (block) {
          const opt = /<option\s+value="([^"]*)"[^>]*selected/i.exec(block[1])
            || /<option\s+value="([^"]*)"/i.exec(block[1]);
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

  remove() {
    if (this._ownerMap && this.id) {
      this._ownerMap.delete(this.id);
    }
    if (this.parentNode) {
      this.parentNode.children = this.parentNode.children.filter((c) => c !== this);
    }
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

  const clDrawerMask = register('clDrawerMask');
  const clDrawerClose = register('clDrawerClose', 'BUTTON');
  const clDrawerBody = register('clDrawerBody');
  const clArticlePreview = register('clArticlePreview');
  const clGeoReadinessSec = register('clGeoReadinessSec');
  const clDistSec = register('clDistSec');
  clDrawerBody.appendChild(clArticlePreview);
  clDrawerBody.appendChild(clGeoReadinessSec);
  clDrawerBody.appendChild(clDistSec);

  const storage = new Map();
  const sessionStorage = {
    getItem: (k) => (storage.has(k) ? storage.get(k) : null),
    setItem: (k, v) => storage.set(k, String(v)),
    removeItem: (k) => storage.delete(k),
  };

  const apiCalls = [];
  const selectedSkills = [];
  let readinessReloads = 0;

  const state = {
    session: {
      user: options.user ?? { id: 12, role: 'editor' },
      tenant: options.tenant ?? { id: 5 },
    },
    selectedProject: options.selectedProject ?? { id: 88, name: '青松项目' },
    clDrawerArticle: options.article ?? {
      id: 301,
      project_id: 88,
      version: 1,
      status: 'published',
      title: '新品重磅发布',
      body_markdown: '# 新品重磅发布\n\n原始正文内容。',
    },
  };

  const apiImpl = options.apiImpl || (async () => ({}));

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
      return err?.message || '';
    },
    selectRecommendedSkill(skill) {
      selectedSkills.push(skill);
    },
    async clOpenDrawer(article) {
      state.clDrawerArticle = article;
      clDrawerMask.hidden = false;
    },
    clCloseDrawer() {
      clDrawerMask.hidden = true;
    },
    loadArticleGeoReadiness() {
      readinessReloads++;
    },
    registerViewLoader() {},
  };

  const skillArticleInput = new MockElement('skillArticleIdInput', 'INPUT', elementsMap);
  const context = createContext({
    window: { GEO },
    globalThis: { sessionStorage },
    sessionStorage,
    document: {
      getElementById(id) {
        return elementsMap.get(id) || null;
      },
      createElement(tag) {
        return new MockElement('', String(tag || 'DIV').toUpperCase(), elementsMap);
      },
      querySelector(sel) {
        if (sel === '#skillBriefForm [name="article_id"]') return skillArticleInput;
        return null;
      },
    },
    setTimeout,
    clearTimeout,
    console,
  });

  runInContext(scriptSource, context);

  return {
    GEO,
    state,
    elementsMap,
    storage,
    apiCalls,
    selectedSkills,
    skillArticleInput,
    getReadinessReloads: () => readinessReloads,
  };
}

test('mount, CSS tokens, zero inline style, and explicit billing disclosure hold for geo-article-polish.js', () => {
  assert.match(welcomeBlade, /geo-article-polish\.js/);
  assert.match(componentsCss, /\.geo-app\s+\.geo-polish-card\b/);
  assert.match(routesPhp, /quick-polish\/claim/);
  assert.match(routesPhp, /quick-polish\/seen/);
  assert.match(routesPhp, /quick-polish\/apply/);

  assert.doesNotMatch(scriptSource, /\bstyle\s*=/i);
  assert.doesNotMatch(scriptSource, /\.style\./);
  assert.doesNotMatch(scriptSource, /setProperty\s*\(/);

  const harness = createHarness();
  const sec = harness.elementsMap.get('clGeoPolishSec');
  assert.ok(sec, 'Polish section must mount inside article detail drawer');
  assert.match(sec.innerHTML, /将发起 1 次轻量模型调用，结果经你确认后才会保存/);
  assert.match(sec.innerHTML, /深改（预填内容优化技能）/);
});

test('executes strict claim -> polish -> seen confirmation flow and applies new_version reverting published to draft', async () => {
  const harness = createHarness({
    async apiImpl(path, opts = {}) {
      if (path.endsWith('/quick-polish/claim')) {
        return {
          object: 'article_quick_polish_claim',
          ok: true,
          article_id: 301,
          request_key: 'server-claimed-key-301',
          accepted: false,
        };
      }
      if (path.endsWith('/quick-polish')) {
        assert.equal(opts.headers?.['X-Idempotency-Key'], 'server-claimed-key-301');
        return {
          object: 'article_quick_polish',
          pending: false,
          article_id: 301,
          project_id: 88,
          depth: 'standard',
          target_market: 'domestic',
          polished: {
            title: '青松知识引擎如何私有化部署？',
            seo_title: '青松知识引擎如何私有化部署？',
            seo_description: '详解定义、19800 元/年标准定价与 3 步实施流程。',
            summary: '详解定义与 3 步实施流程。',
            body_markdown: '# 青松知识引擎如何私有化部署？\n\n青松知识引擎是一款自部署企业知识协同系统。',
            changes_summary: ['改为用户问句标题并补齐首段定义'],
            supplement_checklist: ['可按需补充客户授权案例'],
          },
          readiness_comparison: {
            before: { overall_score: 48, grade: 'D', paragraph_readiness: { direct_ready_rate_pct: 0 }, evidence_blocks: {} },
            after: {
              overall_score: 86,
              grade: 'A',
              paragraph_readiness: { direct_ready_rate_pct: 66 },
              evidence_blocks: { M1_query_aligned_h1: { present: true }, M2_direct_answer_lead: { present: true } },
            },
            delta: { overall_score: 38, direct_ready_rate_pct: 66 },
          },
          before_fact_consistency: { conflict_count: 1, conflicts: [] },
          after_fact_consistency: { conflict_count: 0, conflicts: [] },
          usage: { total_tokens: 920 },
        };
      }
      if (path.endsWith('/quick-polish/seen')) {
        assert.equal(opts.body?.request_key, 'server-claimed-key-301');
        return {
          object: 'article_quick_polish_seen',
          ok: true,
        };
      }
      if (path.endsWith('/quick-polish/apply')) {
        assert.equal(opts.body?.mode, 'new_version');
        return {
          object: 'article_quick_polish_applied',
          mode: 'new_version',
          model_calls: 0,
          article: {
            id: 301,
            project_id: 88,
            version: 2,
            status: 'draft',
            title: opts.body.title,
            body_markdown: opts.body.body_markdown,
          },
        };
      }
      throw new Error(`Unexpected path: ${path}`);
    },
  });

  const result = await harness.GEO.runQuickPolishForCurrentArticle();
  assert.ok(result);
  assert.deepEqual(
    harness.apiCalls.map((c) => c.path),
    [
      '/api/v1/articles/301/quick-polish/claim',
      '/api/v1/articles/301/quick-polish',
      '/api/v1/articles/301/quick-polish/seen',
    ],
  );
  assert.equal(harness.storage.size, 0, 'Pending storage entry must be cleared after /seen confirmation');

  const previewHost = harness.elementsMap.get('geoPolishPreviewHost');
  assert.match(previewHost.innerHTML, /\+38 分/);
  assert.match(previewHost.innerHTML, /本次新增/);
  assert.match(previewHost.innerHTML, /自动退回草稿（draft）/);

  const applied = await harness.GEO.applyPolishedArticle('new_version');
  assert.ok(applied);
  assert.equal(harness.state.clDrawerArticle.status, 'draft');
  assert.equal(harness.state.clDrawerArticle.version, 2);
  assert.equal(harness.getReadinessReloads(), 1);
});

test('retains unconfirmed claim key on pending=true without calling /seen or auto-resending, and deep-refine prefill enforces auto_execute=false', async () => {
  const harness = createHarness({
    async apiImpl(path) {
      if (path.endsWith('/quick-polish/claim')) {
        return {
          object: 'article_quick_polish_claim',
          ok: true,
          article_id: 301,
          request_key: 'frozen-timeout-key-301',
          accepted: false,
        };
      }
      if (path.endsWith('/quick-polish')) {
        return {
          object: 'article_quick_polish',
          article_id: 301,
          pending: true,
          frozen: true,
          action: 'idempotency_result_pending',
          message: '本次轻改发送状态未知，已冻结当前请求防止重复扣费。',
        };
      }
      throw new Error(`Must not call ${path} when pending=true`);
    },
  });

  const pendingBody = await harness.GEO.runQuickPolishForCurrentArticle();
  assert.equal(pendingBody?.pending, true);
  assert.deepEqual(
    harness.apiCalls.map((c) => c.path),
    [
      '/api/v1/articles/301/quick-polish/claim',
      '/api/v1/articles/301/quick-polish',
    ],
  );
  assert.equal(harness.storage.size, 1, 'Frozen pending request key must remain persisted for recovery');
  assert.match(harness.elementsMap.get('geoPolishStatusMsg').textContent, /冻结/);

  // Deep-refine prefill: zero API call, auto_execute strictly false
  const apiCountBeforeDeep = harness.apiCalls.length;
  const descriptor = harness.GEO.openDeepRefineForCurrentArticle();
  await new Promise((r) => setTimeout(r, 10));

  assert.equal(descriptor.skill_id, 'yao-geo-content-refiner');
  assert.equal(descriptor.auto_execute, false);
  assert.equal(harness.selectedSkills.length, 1);
  assert.equal(harness.selectedSkills[0].id, 'yao-geo-content-refiner');
  assert.equal(harness.skillArticleInput.value, '301');
  assert.equal(harness.apiCalls.length, apiCountBeforeDeep, 'Deep-refine prefill must make 0 API/model calls');
});
