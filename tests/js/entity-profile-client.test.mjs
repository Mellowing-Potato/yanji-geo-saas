import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { test } from 'node:test';

const welcomeBlade = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const projectBlade = readFileSync(new URL('../../resources/views/workbench/panels/project-workspace.blade.php', import.meta.url), 'utf8');
const projectCss = readFileSync(new URL('../../public/geo-project-home.css', import.meta.url), 'utf8');
const routesPhp = readFileSync(new URL('../../routes/api.php', import.meta.url), 'utf8');
const scriptSource = readFileSync(new URL('../../public/geo-entity-profile.js', import.meta.url), 'utf8');

const deferred = () => {
  let resolve, reject;
  const promise = new Promise((yes, no) => {
    resolve = yes;
    reject = no;
  });
  return { promise, resolve, reject };
};

class MockElement {
  constructor(id = '') {
    this.id = id;
    this.value = '';
    this.disabled = false;
    this.hidden = false;
    this.className = '';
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

  closest() {
    return null;
  }
}

function createHarness(options = {}) {
  const elements = new Map();
  const staticIds = [
    'projectEntityProfileModule',
    'entityProfileDetails',
    'epConfiguredBadge',
    'entityProfileForm',
    'epLegalNameInput',
    'epTargetMarketSelect',
    'epCanonicalUrlInput',
    'epBrandLogoInput',
    'epAlternateNamesInput',
    'epOfficialSameAsInput',
    'epPricingSummaryInput',
    'epContactNameInput',
    'epContactRoleInput',
    'epContactEmailInput',
    'epContactPhoneInput',
    'epContactLocationInput',
    'epContactUrlInput',
    'epAddQuoteButton',
    'epQuotesList',
    'epSaveButton',
    'epReloadButton',
    'epUpdatedMeta',
    'entityProfileMessage',
  ];

  for (const id of staticIds) {
    elements.set(id, new MockElement(id));
  }
  elements.get('epTargetMarketSelect').value = 'domestic';

  const getOrCreateQuoteInput = (id) => {
    if (!elements.has(id) && /^epQuote(?:Speaker|Role|Org|Tier|Url|Text)_\d+$/.test(id)) {
      elements.set(id, new MockElement(id));
    }
    return elements.get(id) || null;
  };

  // Sync dynamic quote inputs when epQuotesList.innerHTML is rendered
  const quotesListEl = elements.get('epQuotesList');
  let rawHtml = '';
  Object.defineProperty(quotesListEl, 'innerHTML', {
    get() {
      return rawHtml;
    },
    set(html) {
      rawHtml = String(html || '');
      for (const key of [...elements.keys()]) {
        if (/^epQuote(?:Speaker|Role|Org|Tier|Url|Text)_\d+$/.test(key)) {
          elements.delete(key);
        }
      }
      const inputRe = /<input[^>]*id="(epQuote[^"]+)"[^>]*value="([^"]*)"/g;
      let match;
      while ((match = inputRe.exec(rawHtml)) !== null) {
        const el = getOrCreateQuoteInput(match[1]);
        el.value = match[2];
      }
      const textareaRe = /<textarea[^>]*id="(epQuoteText_\d+)"[^>]*>([\s\S]*?)<\/textarea>/g;
      while ((match = textareaRe.exec(rawHtml)) !== null) {
        const el = getOrCreateQuoteInput(match[1]);
        el.value = match[2];
      }
      const selectRe = /<select[^>]*id="(epQuoteTier_\d+)"[^>]*>([\s\S]*?)<\/select>/g;
      while ((match = selectRe.exec(rawHtml)) !== null) {
        const el = getOrCreateQuoteInput(match[1]);
        const selMatch = /<option value="([^"]+)" selected>/.exec(match[2]);
        el.value = selMatch ? selMatch[1] : 'L2_draft_pending_confirm';
      }
    },
  });

  const apiCalls = [];
  const viewLoaders = {};
  let baseRenderCalls = 0;

  const state = {
    session: options.session !== undefined
      ? options.session
      : {
          user: { id: 7, role: 'admin' },
          tenant: { id: 3, subdomain: 'alpha' },
        },
    ...(options.user !== undefined ? { user: options.user } : {}),
    selectedProject: options.selectedProject ?? null,
  };

  const apiImpl = options.apiImpl || (async (path, opts) => ({ data: {} }));

  const GEO = {
    state,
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
    setMessage(node, text, variant = 'neutral') {
      if (!node) return;
      node.textContent = String(text || '');
      node.dataset.variant = variant;
    },
    validationMessage(err) {
      return err?.message || '';
    },
    formatDate(val) {
      return String(val || '');
    },
    registerViewLoader(view, fn) {
      (viewLoaders[view] ||= []).push(fn);
    },
    renderProjectHome() {
      baseRenderCalls++;
    },
  };

  const context = createContext({
    window: { GEO },
    document: {
      getElementById(id) {
        return elements.get(id) || null;
      },
    },
    URL,
    console,
  });

  runInContext(scriptSource, context);

  return {
    GEO,
    state,
    elements,
    apiCalls,
    viewLoaders,
    getBaseRenderCalls: () => baseRenderCalls,
  };
}

test('Blade, CSS, route parity, and zero inline-style guardrails hold for geo-entity-profile.js', () => {
  assert.match(welcomeBlade, /geo-entity-profile\.js/);
  assert.match(projectBlade, /id="projectEntityProfileModule"/);
  assert.match(projectCss, /\.ep-quote-card\b/);
  assert.match(routesPhp, /content-entity-profile/);

  // Zero inline style attributes or JS style mutations
  assert.doesNotMatch(scriptSource, /\bstyle\s*=/i);
  assert.doesNotMatch(scriptSource, /\.style\./);
  assert.doesNotMatch(scriptSource, /setProperty\s*\(/);
});

test('loads project entity profile, adds/removes L1/L2 quotes, and saves clean PUT payload', async () => {
  let savedPayload = null;
  const harness = createHarness({
    selectedProject: { id: 42, name: '青松数科' },
    async apiImpl(path, opts = {}) {
      if (opts.method === 'PUT') {
        savedPayload = opts.body;
        return {
          message: '已保存项目内容实体档案。',
          data: {
            configured: true,
            ...opts.body,
            updated_at: '2026-12-17T15:00:00+08:00',
          },
        };
      }
      return {
        data: {
          project_id: 42,
          configured: true,
          legal_name: '上海青松数科信息技术有限公司',
          target_market: 'bilingual',
          canonical_base_url: 'https://example.com',
          brand_logo: 'https://example.com/logo.png',
          alternate_names: ['青松数科', 'QingSong Cloud'],
          official_same_as: ['https://github.com/example/qingsong'],
          pricing_summary: '企业版 19800 元/年起',
          contact_point: {
            name: '企业支持团队',
            role: '售前顾问',
            email: 'support@example.com',
            phone: '400-000-0000',
            location: '上海',
            url: 'https://example.com/contact',
          },
          attributed_quotes: [
            {
              speaker: '林蔚',
              role: '首席架构师',
              organization: '青松数科',
              quote: '结构化事实卡显著降低了跨引擎引用偏差。',
              verification_tier: 'L1_verified',
              source_url: 'https://example.com/blog/quote',
            },
          ],
          updated_at: '2026-12-17T14:00:00+08:00',
        },
      };
    },
  });

  // Allow initial load promise to flush
  await new Promise((r) => setTimeout(r, 10));

  assert.equal(harness.elements.get('epLegalNameInput').value, '上海青松数科信息技术有限公司');
  assert.equal(harness.elements.get('epTargetMarketSelect').value, 'bilingual');
  assert.match(harness.elements.get('epConfiguredBadge').textContent, /L1 1 \/ L2 0/);

  // Add a second quote (defaults to L2_draft_pending_confirm)
  assert.equal(harness.GEO.addEntityProfileQuoteRow(), true);
  harness.elements.get('epQuoteSpeaker_1').value = '陈瑶';
  harness.elements.get('epQuoteRole_1').value = '产品总监';
  harness.elements.get('epQuoteOrg_1').value = '星河实验室';
  harness.elements.get('epQuoteText_1').value = '私有化部署简化了内部安全合规评审流程。';

  // Switch market to global and add another sameAs link
  harness.elements.get('epTargetMarketSelect').value = 'global';
  harness.elements.get('epOfficialSameAsInput').value = 'https://github.com/example/qingsong\nhttps://www.linkedin.com/company/example';

  const ok = await harness.GEO.submitEntityProfileForm({ preventDefault() {} });
  assert.equal(ok, true);
  assert.ok(savedPayload);
  assert.equal(savedPayload.target_market, 'global');
  assert.deepEqual([...savedPayload.official_same_as], [
    'https://github.com/example/qingsong',
    'https://www.linkedin.com/company/example',
  ]);
  assert.equal(savedPayload.attributed_quotes.length, 2);
  assert.equal(savedPayload.attributed_quotes[0].verification_tier, 'L1_verified');
  assert.equal(savedPayload.attributed_quotes[1].speaker, '陈瑶');
  assert.equal(savedPayload.attributed_quotes[1].verification_tier, 'L2_draft_pending_confirm');
  assert.match(harness.elements.get('epConfiguredBadge').textContent, /出海英文/);
  assert.match(harness.elements.get('epConfiguredBadge').textContent, /L1 1 \/ L2 1/);

  // Remove first quote row
  assert.equal(harness.GEO.removeEntityProfileQuoteRow(0), true);
  assert.equal(harness.elements.get('epQuoteSpeaker_0').value, '陈瑶');
});

test('discards late stale project response when user switches projects mid-flight', async () => {
  const firstReq = deferred();
  const secondReq = deferred();

  const harness = createHarness({
    selectedProject: null,
    apiImpl(path) {
      if (path.includes('/projects/101/')) return firstReq.promise;
      if (path.includes('/projects/202/')) return secondReq.promise;
      return Promise.resolve({ data: {} });
    },
  });

  harness.state.selectedProject = { id: 101, name: '旧项目' };
  const p1 = harness.GEO.loadProjectEntityProfile(harness.state.selectedProject);

  harness.state.selectedProject = { id: 202, name: '新项目' };
  const p2 = harness.GEO.loadProjectEntityProfile(harness.state.selectedProject);

  secondReq.resolve({
    data: {
      project_id: 202,
      configured: true,
      legal_name: '新项目法定主体有限公司',
      target_market: 'global',
      attributed_quotes: [],
    },
  });
  await p2;

  assert.equal(harness.elements.get('epLegalNameInput').value, '新项目法定主体有限公司');

  // Late response from project 101 arrives afterwards — must be discarded!
  firstReq.resolve({
    data: {
      project_id: 101,
      configured: true,
      legal_name: '迟到旧项目主体（不应覆盖）',
      target_market: 'domestic',
      attributed_quotes: [],
    },
  });
  await p1;

  assert.equal(harness.elements.get('epLegalNameInput').value, '新项目法定主体有限公司');
  assert.equal(harness.elements.get('epTargetMarketSelect').value, 'global');
});

test('enforces viewer read-only lock via real state.session.user.role', async () => {
  let putCalls = 0;
  const viewerHarness = createHarness({
    session: {
      user: { id: 21, role: 'viewer' },
      tenant: { id: 5, subdomain: 'viewer-ws' },
    },
    selectedProject: { id: 42, name: '只读项目' },
    async apiImpl(path, opts = {}) {
      if (opts.method === 'PUT') {
        putCalls++;
        return { data: {} };
      }
      return {
        data: {
          project_id: 42,
          configured: true,
          legal_name: '只读主体名称',
          target_market: 'domestic',
          attributed_quotes: [
            {
              speaker: '林蔚',
              role: '架构师',
              organization: '青松数科',
              quote: '只读模式下不应允许修改或移除。',
              verification_tier: 'L1_verified',
            },
          ],
        },
      };
    },
  });

  await new Promise((r) => setTimeout(r, 10));

  assert.equal(viewerHarness.elements.get('epSaveButton').disabled, true, 'viewer save button must be disabled via state.session.user.role');
  assert.equal(viewerHarness.elements.get('epAddQuoteButton').disabled, true, 'viewer add-quote button must be disabled');
  assert.equal(viewerHarness.GEO.addEntityProfileQuoteRow(), false, 'viewer must not add quote rows');
  assert.equal(viewerHarness.GEO.removeEntityProfileQuoteRow(0), false, 'viewer must not remove quote rows');
  const saveOk = await viewerHarness.GEO.submitEntityProfileForm({ preventDefault() {} });
  assert.equal(saveOk, false);
  assert.equal(putCalls, 0);
});

test('discards late same-projectId response when state.session switches tenant or user mid-flight', async () => {
  // Same projectId=42 across tenant/account switch: late response from old tenant/account must be discarded
  const tenantAReq = deferred();
  const switchHarness = createHarness({
    session: {
      user: { id: 7, role: 'admin' },
      tenant: { id: 3, subdomain: 'tenant-a' },
    },
    selectedProject: null,
    apiImpl() {
      return tenantAReq.promise;
    },
  });

  switchHarness.state.selectedProject = { id: 42, name: 'Tenant A Project 42' };
  const pendingTenantALoad = switchHarness.GEO.loadProjectEntityProfile(switchHarness.state.selectedProject);

  // User switches workspace/account while new workspace also happens to have project id 42
  switchHarness.state.session = {
    user: { id: 18, role: 'admin' },
    tenant: { id: 9, subdomain: 'tenant-b' },
  };
  switchHarness.state.selectedProject = { id: 42, name: 'Tenant B Project 42' };
  switchHarness.elements.get('epLegalNameInput').value = '新租户当前编辑态';

  // Late response from Tenant A (without triggering a second load yet) arrives and MUST be discarded by scope mismatch!
  tenantAReq.resolve({
    data: {
      project_id: 42,
      configured: true,
      legal_name: '旧租户迟到主体（严禁跨租户污染同 ID 项目）',
      target_market: 'domestic',
      attributed_quotes: [],
    },
  });
  await pendingTenantALoad;

  assert.equal(
    switchHarness.elements.get('epLegalNameInput').value,
    '新租户当前编辑态',
    'Late response from previous tenant/account with same projectId must be discarded',
  );
});
