import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { test } from 'node:test';

const welcomeBlade = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const projectBlade = readFileSync(new URL('../../resources/views/workbench/panels/project-workspace.blade.php', import.meta.url), 'utf8');
const routesPhp = readFileSync(new URL('../../routes/api.php', import.meta.url), 'utf8');
const scriptSource = readFileSync(new URL('../../public/geo-site-audit.js', import.meta.url), 'utf8');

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
  focus() {}
  closest() { return null; }
}

function sampleAudit(overrides = {}) {
  return {
    id: 701,
    project_id: 11,
    requested_url: 'https://brand.example.com/guide',
    final_url: 'https://www.brand.example.com/guide',
    http_status: 200,
    verdict: 'attention',
    audited_at: '2026-11-30T08:30:00+08:00',
    crawl_facts: {
      http_status: 200,
      final_url: 'https://www.brand.example.com/guide',
      content_type: 'text/html; charset=utf-8',
      html_bytes: 6420,
      first_paint_char_count: 420,
      h1_count: 1,
      title: '星河套件选型指南',
      meta_description: '面向研发团队的技术指南。',
      readability_label: '静态 HTML 正文可读（首屏提取 420 字）',
      redirect_chain: [
        { hop: 1, from: 'https://brand.example.com/guide', to: 'https://www.brand.example.com/guide' },
      ],
      indexability: {
        has_noindex: false,
        has_nosnippet: false,
        meta_robots: 'index, follow',
        meta_googlebot: null,
        x_robots_tag: null,
      },
      canonical: {
        status: 'self',
        label: '自指规范（canonical 与当前最终地址一致）',
        resolved_url: 'https://www.brand.example.com/guide',
      },
      sitemap: {
        exists: true,
        valid_xml: true,
        url: 'https://www.brand.example.com/sitemap.xml',
        url_count: 18,
        contains_target_url: true,
      },
      evidence_snippets: {
        http_response: 'HTTP 200 · https://www.brand.example.com/guide',
        title_tag: '<title>星河套件选型指南</title>',
        canonical_tag: '<link rel="canonical" href="https://www.brand.example.com/guide">',
      },
      fetched_at: '2026-11-30T08:30:00+08:00',
      crawl_disclaimer: '成功抓取不等于已被搜索引擎收录或被 AI 引用；真实爬虫还会受 CDN/WAF 与质量评估影响。',
      ...(overrides.crawl_facts || {}),
    },
    robots_diagnosis: {
      target_path: '/guide',
      search_status: 'all_allowed',
      training_status: 'all_restricted',
      separation_notice: '搜索检索爬虫与模型训练爬虫控制目的相互独立，切勿为提升搜索可见性而无差别放行训练爬虫。',
      guidance: '搜索检索爬虫全部放行；训练爬虫（GPTBot）已受限，无需为提升搜索可见性而放行训练爬虫。',
      search_bots: [
        {
          bot: 'OAI-SearchBot',
          category: 'search',
          allowed: true,
          matched_agent: 'OAI-SearchBot',
          line_number: 5,
          raw_rule_line: 'Allow: /guide',
          purpose_label: 'OpenAI 搜索检索与来源链接展示',
        },
        {
          bot: 'Googlebot',
          category: 'search',
          allowed: true,
          matched_agent: '*',
          line_number: 2,
          raw_rule_line: 'Allow: /',
          purpose_label: 'Google 搜索与 Search AI 功能索引',
        },
      ],
      training_bots: [
        {
          bot: 'GPTBot',
          category: 'training',
          allowed: false,
          matched_agent: 'GPTBot',
          line_number: 8,
          raw_rule_line: 'Disallow: /',
          purpose_label: 'OpenAI 生成式模型训练语料采集',
        },
      ],
      ...(overrides.robots_diagnosis || {}),
    },
    json_ld_diagnosis: {
      status: 'conflict_or_invalid',
      block_count: 1,
      invalid_block_count: 0,
      detected_types: ['Organization', 'Article'],
      syntax_errors: [],
      fact_conflicts: [
        {
          field: 'Article.headline',
          message: '第 1 块 Article.headline 与页面可见标题冲突。',
          json_ld_value: '2021 历史旧标题',
          expected_evidence: '<title>: 星河套件选型指南',
        },
      ],
      missing_fields: [
        {
          field: 'Article.datePublished',
          message: '第 1 块 Article 缺少 datePublished（首次发布日期）。',
        },
      ],
      recommended_script_html: '<script type="application/ld+json">\n{"@context":"https://schema.org","@type":"Organization","name":"星河科技"}\n</script>',
      deployment_notice: '请人工核对后交由网站管理员部署，言及不会自动修改客户站点。',
      manual_review_notes: ['未提供已确认的官方外部主页链接，已安全省略 Organization.sameAs。'],
      ...(overrides.json_ld_diagnosis || {}),
    },
    llms_txt_draft: null,
    ...overrides,
  };
}

function createHarness({
  clipboardImpl = undefined,
  fetchImpl = undefined,
  includeDownloadHelpers = true,
  downloadBlobImpl = undefined,
  urlApi = undefined,
  documentExtras = {},
} = {}) {
  const ids = [
    'projectSiteAuditSection',
    'siteAuditPrioritySelect',
    'siteAuditCollapseSummary',
    'siteAuditToggleButton',
    'siteAuditPanelBody',
    'siteAuditReloadButton',
    'siteAuditForm',
    'siteAuditUrlInput',
    'siteAuditSameAsInput',
    'siteAuditSubmitButton',
    'siteAuditMessage',
    'siteAuditHistoryWrap',
    'siteAuditHistoryList',
    'siteAuditEmptyState',
    'siteAuditResultWrap',
    'siteAuditSummaryBar',
    'siteAuditExportMdButton',
    'siteAuditExportJsonButton',
    'siteAuditCrawlDisclaimer',
    'siteAuditCrawlFacts',
    'siteAuditCrawlEvidence',
    'siteAuditRobotsNotice',
    'siteAuditSearchBotsTable',
    'siteAuditTrainingBotsTable',
    'siteAuditJsonLdFindings',
    'siteAuditSnippetWrap',
    'siteAuditSnippetNotice',
    'siteAuditCopyJsonLdButton',
    'siteAuditDownloadJsonLdButton',
    'siteAuditCopyJsonLdStatus',
    'siteAuditJsonLdCode',
    'siteAuditLlmsNotice',
    'siteAuditLlmsForm',
    'siteAuditLlmsEntriesInput',
    'siteAuditFillAuditedUrlButton',
    'siteAuditLlmsConfirmPublic',
    'siteAuditGenerateLlmsButton',
    'siteAuditCopyLlmsButton',
    'siteAuditDownloadLlmsButton',
    'siteAuditLlmsMessage',
    'siteAuditLlmsPreviewWrap',
    'siteAuditLlmsPreviewCode',
  ];

  const nodes = Object.fromEntries(ids.map((id) => [id, new MockElement(id)]));
  nodes.siteAuditHistoryWrap.hidden = true;
  nodes.siteAuditResultWrap.hidden = true;
  nodes.siteAuditSnippetWrap.hidden = true;
  nodes.siteAuditLlmsPreviewWrap.hidden = true;
  nodes.siteAuditCopyLlmsButton.hidden = true;
  nodes.siteAuditDownloadLlmsButton.hidden = true;

  const state = {
    session: {
      tenant: { id: 1, subdomain: 'ws-alpha' },
      user: { id: 100 },
    },
    selectedProject: null,
  };

  const apiCalls = [];
  const downloads = [];
  let baseHomeCalls = 0;
  let apiResponder = async () => ({ data: [], latest: null });

  const GEO = {
    state,
    tenantSubdomain: () => state.session?.tenant?.subdomain || '',
    authHeaders: () => ({ Authorization: 'Bearer test-token', 'X-Tenant': state.session?.tenant?.subdomain || '' }),
    ...(includeDownloadHelpers
      ? {
          downloadBlob: downloadBlobImpl || ((filename, blob) => {
            assert.equal(typeof filename, 'string', 'GEO.downloadBlob first argument must be filename string');
            assert.ok(blob && typeof blob === 'object', 'GEO.downloadBlob second argument must be Blob object');
            downloads.push({ filename, blob });
          }),
          downloadText: (filename, text) => {
            assert.equal(typeof filename, 'string', 'GEO.downloadText first argument must be filename string');
            assert.equal(typeof text, 'string', 'GEO.downloadText second argument must be text string');
            downloads.push({ filename, text });
          },
        }
      : {}),
    renderProjectHome: () => { baseHomeCalls++; },
    api: async (path, options = {}) => {
      apiCalls.push({ path, options });
      return apiResponder(path, options);
    },
  };

  const contextGlobals = {
    console,
    Date,
    JSON,
    Number,
    String,
    Boolean,
    Array,
    Object,
    Promise,
    encodeURIComponent,
    window: { GEO },
    document: {
      getElementById: (id) => nodes[id] || null,
      ...documentExtras,
    },
    ...(urlApi !== undefined ? { URL: urlApi } : {}),
    navigator: clipboardImpl === null ? {} : { clipboard: clipboardImpl },
    fetch: fetchImpl,
  };

  const ctx = createContext(contextGlobals);
  runInContext(scriptSource, ctx);

  return {
    nodes,
    state,
    GEO,
    apiCalls,
    downloads,
    baseHomeCalls: () => baseHomeCalls,
    setResponder: (fn) => { apiResponder = fn; },
    setNavigatorClipboard: (clip) => {
      contextGlobals.navigator = clip === null ? {} : { clipboard: clip };
    },
  };
}

test('workbench templates and routes wire geo-site-audit.js, four audit modules, and API endpoints', () => {
  assert.match(welcomeBlade, /<script src="\/geo-site-audit\.js\?v=\{\{\s*\\App\\Support\\PublicAssetVersion::for\('geo-site-audit\.js'\)\s*\}\}" defer><\/script>/);
  assert.match(projectBlade, /id="projectSiteAuditSection"/);
  assert.match(projectBlade, /id="siteAuditSearchBotsTable"/);
  assert.match(projectBlade, /id="siteAuditTrainingBotsTable"/);
  assert.match(projectBlade, /可选信息整理实验交付 · 不计入评分/);
  assert.match(routesPhp, /projects\/\{projectId\}\/site-audits/);
  assert.match(routesPhp, /projects\/\{projectId\}\/site-audits\/\{auditId\}\/llms-txt/);
  assert.match(routesPhp, /projects\/\{projectId\}\/site-audits\/\{auditId\}\/export\/\{format\?\}/);
});

test('double-click mutex blocks duplicate audit submissions while request is in flight', async () => {
  const h = createHarness();
  h.state.selectedProject = { id: 11, name: '星河项目', brand_url: 'https://brand.example.com' };
  await h.GEO.renderProjectHome(h.state.selectedProject);
  await Promise.resolve();
  h.apiCalls.length = 0;

  const pendingAudit = deferred();
  h.setResponder((path, options) => {
    if (path === '/api/v1/projects/11/site-audits' && options.method === 'POST') {
      return pendingAudit.promise;
    }
    return {};
  });

  h.nodes.siteAuditUrlInput.value = 'https://brand.example.com/guide';
  h.nodes.siteAuditSameAsInput.value = 'https://github.com/example-org/xinghe';

  const firstSubmit = h.nodes.siteAuditForm.dispatch('submit')[0];
  const secondSubmit = h.nodes.siteAuditForm.dispatch('submit')[0];

  assert.equal(await secondSubmit, false, 'Second concurrent click must be rejected immediately');
  assert.equal(h.apiCalls.length, 1, 'Exactly one POST request is sent');
  assert.equal(h.nodes.siteAuditSubmitButton.disabled, true);
  assert.match(h.nodes.siteAuditSubmitButton.textContent, /正在只读体检/);

  pendingAudit.resolve({ data: sampleAudit(), message: '已完成客户官网只读技术体检。' });
  assert.equal(await firstSubmit, true);
  assert.equal(h.nodes.siteAuditSubmitButton.disabled, false);
  assert.equal(h.nodes.siteAuditResultWrap.hidden, false);
});

test('renders search vs training bot tiers, separates JSON-LD conflicts from missing fields, guards clipboard, and exports llms.txt', async () => {
  const copiedTexts = [];
  const exportedUrls = [];
  const h = createHarness({
    clipboardImpl: {
      writeText: async (text) => { copiedTexts.push(text); },
    },
    fetchImpl: async (url, opts) => {
      exportedUrls.push({ url, headers: opts.headers });
      return {
        ok: true,
        status: 200,
        headers: { get: (k) => (k === 'Content-Disposition' ? 'attachment; filename="schema-701.jsonld.html"' : '') },
        blob: async () => ({ type: 'application/ld+json', text: async () => '<script></script>' }),
      };
    },
  });

  h.state.selectedProject = { id: 11, name: '星河项目', brand_url: 'https://brand.example.com' };
  h.setResponder(async (path, options = {}) => {
    if (path === '/api/v1/projects/11/site-audits' && !options.method) {
      const latest = sampleAudit();
      return { data: [latest], latest };
    }
    if (path === '/api/v1/projects/11/site-audits/701/llms-txt' && options.method === 'POST') {
      return {
        message: '已生成可选实验交付 llms.txt 草案。',
        data: {
          is_experimental: true,
          experimental_notice: '可选信息整理实验交付：不作为硬性评分项，不宣称可提升排名或收录。',
          entries: [{ url: 'https://www.brand.example.com/guide', title: '星河套件选型指南', section: '核心公开页面' }],
          markdown: '# 星河科技\n\n## 核心公开页面\n\n- [星河套件选型指南](https://www.brand.example.com/guide)\n',
        },
      };
    }
    return {};
  });

  h.GEO.renderProjectHome(h.state.selectedProject);
  await new Promise((r) => setImmediate(r));

  // Module 1: Crawl facts & disclaimer
  assert.match(h.nodes.siteAuditCrawlDisclaimer.textContent, /成功抓取不等于已被搜索引擎收录/);
  assert.match(h.nodes.siteAuditCrawlFacts.innerHTML, /自指规范/);
  assert.match(h.nodes.siteAuditCrawlEvidence.innerHTML, /2026-11-30T08:30:00\+08:00/);

  // Module 2: Search crawlers vs Training crawlers strictly separated
  assert.match(h.nodes.siteAuditSearchBotsTable.innerHTML, /OAI-SearchBot/);
  assert.match(h.nodes.siteAuditSearchBotsTable.innerHTML, /允许检索抓取/);
  assert.match(h.nodes.siteAuditTrainingBotsTable.innerHTML, /GPTBot/);
  assert.match(h.nodes.siteAuditTrainingBotsTable.innerHTML, /已限制训练采集/);
  assert.doesNotMatch(h.nodes.siteAuditTrainingBotsTable.innerHTML, /md-badge--danger/, 'Restricted training bot must not render as a danger error');
  assert.match(h.nodes.siteAuditRobotsNotice.innerHTML, /无需为提升搜索可见性而放行训练爬虫/);

  // Module 3: JSON-LD fact conflicts vs missing fields + snippet copy & download
  assert.match(h.nodes.siteAuditJsonLdFindings.innerHTML, /1 项事实冲突/);
  assert.match(h.nodes.siteAuditJsonLdFindings.innerHTML, /Article\.headline/);
  assert.match(h.nodes.siteAuditJsonLdFindings.innerHTML, /2021 历史旧标题/);
  assert.match(h.nodes.siteAuditJsonLdFindings.innerHTML, /1 项待补全/);
  assert.match(h.nodes.siteAuditJsonLdFindings.innerHTML, /Article\.datePublished/);
  assert.match(h.nodes.siteAuditJsonLdCode.textContent, /"@type":"Organization"/);

  // Clipboard success
  h.nodes.siteAuditCopyJsonLdButton.dispatch('click');
  await new Promise((r) => setImmediate(r));
  assert.equal(copiedTexts.length, 1);
  assert.match(h.nodes.siteAuditCopyJsonLdStatus.textContent, /已复制/);

  // Clipboard missing (LESSONS.md R10 boundary): must NEVER claim "已复制"
  h.setNavigatorClipboard(null);
  h.nodes.siteAuditCopyJsonLdButton.dispatch('click');
  await new Promise((r) => setImmediate(r));
  assert.doesNotMatch(h.nodes.siteAuditCopyJsonLdStatus.textContent, /已复制/);
  assert.match(h.nodes.siteAuditCopyJsonLdStatus.textContent, /手动复制/);

  // Authenticated snippet file export
  h.nodes.siteAuditDownloadJsonLdButton.dispatch('click');
  await new Promise((r) => setImmediate(r));
  assert.equal(exportedUrls[0].url, '/api/v1/projects/11/site-audits/701/export/jsonld');
  assert.equal(exportedUrls[0].headers.Authorization, 'Bearer test-token');
  assert.equal(h.downloads[0].filename, 'schema-701.jsonld.html');

  // Module 4: llms.txt requires explicit public confirmation checkbox
  h.nodes.siteAuditFillAuditedUrlButton.dispatch('click');
  assert.match(h.nodes.siteAuditLlmsEntriesInput.value, /https:\/\/www\.brand\.example\.com\/guide \| 星河套件选型指南/);
  h.nodes.siteAuditLlmsConfirmPublic.checked = false;
  assert.equal(await h.nodes.siteAuditLlmsForm.dispatch('submit')[0], false);
  assert.match(h.nodes.siteAuditLlmsMessage.textContent, /请先勾选确认/);

  h.nodes.siteAuditLlmsConfirmPublic.checked = true;
  assert.equal(await h.nodes.siteAuditLlmsForm.dispatch('submit')[0], true);
  assert.equal(h.nodes.siteAuditLlmsPreviewWrap.hidden, false);
  assert.match(h.nodes.siteAuditLlmsPreviewCode.textContent, /# 星河科技/);
  assert.match(h.nodes.siteAuditLlmsNotice.textContent, /可选信息整理实验交付/);
});

test('switching project or workspace discards late list and submit responses without cross-contamination', async () => {
  const h = createHarness();
  const slowProjectAList = deferred();
  const slowWorkspaceAlphaSubmit = deferred();

  h.setResponder((path, options = {}) => {
    if (path === '/api/v1/projects/11/site-audits' && !options.method) return slowProjectAList.promise;
    if (path === '/api/v1/projects/22/site-audits' && !options.method) return Promise.resolve({ data: [], latest: null });
    if (path === '/api/v1/projects/22/site-audits' && options.method === 'POST') return slowWorkspaceAlphaSubmit.promise;
    return Promise.resolve({ data: [], latest: null });
  });

  // 1. Start loading Project 11, then immediately switch to Project 22 before Project 11 resolves
  h.state.selectedProject = { id: 11, name: '项目甲', brand_url: 'https://alpha-project.example.com' };
  const p11Load = h.GEO.loadProjectSiteAudits(h.state.selectedProject);

  h.state.selectedProject = { id: 22, name: '项目乙', brand_url: 'https://beta-project.example.com' };
  await h.GEO.loadProjectSiteAudits(h.state.selectedProject);
  assert.equal(h.nodes.siteAuditUrlInput.value, 'https://beta-project.example.com');

  slowProjectAList.resolve({
    data: [sampleAudit({ id: 901, final_url: 'https://alpha-secret.example.com/' })],
    latest: sampleAudit({ id: 901, final_url: 'https://alpha-secret.example.com/' }),
  });
  assert.equal(await p11Load, false);
  assert.equal(h.nodes.siteAuditResultWrap.hidden, true, 'Late Project A list response must not render into Project B');
  assert.doesNotMatch(h.nodes.siteAuditSummaryBar.innerHTML, /alpha-secret/);

  // 2. Submit audit in Workspace Alpha, then switch tenant to Workspace Beta while POST is in flight
  h.nodes.siteAuditUrlInput.value = 'https://beta-project.example.com/landing';
  const alphaSubmit = h.nodes.siteAuditForm.dispatch('submit')[0];

  h.state.session.tenant = { id: 2, subdomain: 'ws-beta' };
  h.state.selectedProject = { id: 33, name: '乙工作区项目', brand_url: 'https://ws-beta.example.com' };
  await h.GEO.loadProjectSiteAudits(h.state.selectedProject);

  slowWorkspaceAlphaSubmit.resolve({
    data: sampleAudit({ id: 999, final_url: 'https://ws-alpha-leak.example.com/' }),
    message: '旧工作区结果',
  });

  assert.equal(await alphaSubmit, false);
  assert.equal(h.nodes.siteAuditResultWrap.hidden, true, 'Late Workspace Alpha POST response must be discarded');
  assert.doesNotMatch(h.nodes.siteAuditMessage.textContent, /旧工作区结果/);
  assert.doesNotMatch(h.nodes.siteAuditSummaryBar.innerHTML, /ws-alpha-leak/);
});

test('timeout blocked snapshot renders clear unreachable labels instead of HTTP dash or false noindex-clear', async () => {
  const h = createHarness();
  const timeoutAudit = sampleAudit({
    id: 702,
    http_status: null,
    verdict: 'blocked',
    crawl_facts: {
      requested_url: 'https://slow.example.com/',
      final_url: 'https://slow.example.com/',
      http_status: null,
      fetch_status: 'timeout',
      fetch_error_message: '目标页面在 15 秒内无响应。',
      redirect_chain: [],
      html_bytes: 0,
      first_paint_char_count: 0,
      h1_count: 0,
      readability_label: '目标页面在 15 秒内无响应或连接超时，未获取到网页正文',
      indexability: { has_noindex: false, has_nosnippet: false, status: 'unreachable_timeout' },
      canonical: { status: 'unavailable', label: '页面未响应，无法读取 Canonical' },
      sitemap: { exists: false, skipped_reason: '主页面连接超时，已跳过补充抓取' },
      evidence_snippets: { http_response: '连接超时（15 秒无响应）· https://slow.example.com/' },
    },
    robots_diagnosis: {
      target_path: '/',
      search_status: 'unreachable',
      training_status: 'unreachable',
      guidance: '主页面在 15 秒内连接超时，未能核验。',
      search_bots: [],
      training_bots: [],
    },
    json_ld_diagnosis: {
      status: 'skipped_unavailable_html',
      skip_reason: '目标页面连接超时，跳过 JSON-LD 核验。',
    },
  });

  h.setResponder((path) => {
    if (path === '/api/v1/projects/11/site-audits') {
      return Promise.resolve({ data: [timeoutAudit], latest: timeoutAudit });
    }
    return Promise.resolve({ data: [], latest: null });
  });

  h.state.selectedProject = { id: 11, name: '超时站点项目', brand_url: 'https://slow.example.com/' };
  await h.GEO.loadProjectSiteAudits(h.state.selectedProject);
  assert.equal(h.nodes.siteAuditResultWrap.hidden, false);
  assert.match(h.nodes.siteAuditCrawlFacts.innerHTML, /连接超时（未响应）/);
  assert.doesNotMatch(h.nodes.siteAuditCrawlFacts.innerHTML, /HTTP —/);
  assert.match(h.nodes.siteAuditCrawlFacts.innerHTML, /页面未响应（无法核验）/);
  assert.doesNotMatch(h.nodes.siteAuditCrawlFacts.innerHTML, /未检出 noindex \/ nosnippet/);
  assert.match(h.nodes.siteAuditCrawlFacts.innerHTML, /主页面超时，已跳过核验/);
});

test('site audit panel collapses cleanly when no audits exist and auto-expands when snapshots exist or user toggles', async () => {
  const h = createHarness();
  h.setResponder(() => Promise.resolve({ data: [], latest: null }));

  // 1. Project without brand_url and without audits starts collapsed with clear summary.
  h.state.selectedProject = { id: 31, name: '无官网项目', brand_url: '' };
  await h.GEO.loadProjectSiteAudits(h.state.selectedProject);
  assert.equal(h.nodes.siteAuditPanelBody.hidden, true);
  assert.equal(h.nodes.siteAuditToggleButton.textContent, '展开体检');
  assert.match(h.nodes.siteAuditCollapseSummary.textContent, /未配置官网/);

  // Clicking toggle expands it on demand.
  h.nodes.siteAuditToggleButton.dispatch('click');
  assert.equal(h.nodes.siteAuditPanelBody.hidden, false);
  assert.equal(h.nodes.siteAuditToggleButton.textContent, '收起');

  // 2. Project with brand_url but no audits starts collapsed with host summary.
  h.state.selectedProject = { id: 32, name: '有官网未体检项目', brand_url: 'https://portal.example.com/' };
  await h.GEO.loadProjectSiteAudits(h.state.selectedProject);
  assert.equal(h.nodes.siteAuditPanelBody.hidden, true);
  assert.match(h.nodes.siteAuditCollapseSummary.textContent, /portal\.example\.com.*尚未体检/);

  // 3. Project with existing audit snapshots auto-expands immediately.
  const existing = sampleAudit({ id: 709, project_id: 33, verdict: 'ready' });
  h.setResponder(() => Promise.resolve({ data: [existing], latest: existing }));
  h.state.selectedProject = { id: 33, name: '已体检官网项目', brand_url: 'https://brand.example.com/' };
  await h.GEO.loadProjectSiteAudits(h.state.selectedProject);
  assert.equal(h.nodes.siteAuditPanelBody.hidden, false);
  assert.equal(h.nodes.siteAuditToggleButton.textContent, '收起');
  assert.match(h.nodes.siteAuditCollapseSummary.textContent, /基础就绪.*1 份快照/);
});

test('site audit priority preference keeps reference-priority projects collapsed and persists PATCH preference', async () => {
  assert.match(projectBlade, /id="siteAuditPrioritySelect"/);
  assert.match(routesPhp, /projects\/\{projectId\}\/site-audits\/preference/);

  const h = createHarness();
  const existing = sampleAudit({ id: 710, project_id: 40, verdict: 'ready' });
  h.setResponder((path, opts = {}) => {
    if (path === '/api/v1/projects/40/site-audits/preference' && opts.method === 'PATCH') {
      const body = JSON.parse(opts.body || '{}');
      return Promise.resolve({
        message: '已切换官网体检权重。',
        data: { project_id: 40, site_audit_priority: body.site_audit_priority },
      });
    }
    return Promise.resolve({
      data: [existing],
      latest: existing,
      project: { id: 40, site_audit_priority: 'reference' },
    });
  });

  h.state.selectedProject = { id: 40, name: '第三方平台优先项目', brand_url: 'https://brand.example.com' };
  await h.GEO.loadProjectSiteAudits(h.state.selectedProject);

  // Even when snapshots exist, priority=reference keeps panel collapsed by default and displays reference label
  assert.equal(h.nodes.siteAuditPrioritySelect.value, 'reference');
  assert.equal(h.nodes.siteAuditPanelBody.hidden, true);
  assert.match(h.nodes.siteAuditCollapseSummary.textContent, /按需参考（平台生态优先）/);

  // Switching priority via select persists via PATCH
  h.nodes.siteAuditPrioritySelect.value = 'core';
  await h.GEO.updateSiteAuditPriority('core');
  const patchCall = h.apiCalls.find((c) => c.path === '/api/v1/projects/40/site-audits/preference' && c.options?.method === 'PATCH');
  assert.ok(patchCall, 'Must send PATCH preference request');
  assert.equal(JSON.parse(patchCall.options.body).site_audit_priority, 'core');
  assert.equal(h.nodes.siteAuditPrioritySelect.value, 'core');
});

test('renders GEO-04 x GEO-05 brand fact consistency conflicts inside JSON-LD module with zero inline styles', async () => {
  const h = createHarness();
  const auditWithFactDrift = sampleAudit({
    id: 715,
    project_id: 41,
    json_ld_diagnosis: {
      brand_fact_consistency: {
        status: 'conflicts_detected',
        active_cards_checked_count: 2,
        conflict_count: 1,
        high_severity_count: 1,
        stale_reference_count: 0,
        findings: [
          {
            code: 'forbidden_claim_present',
            severity: 'high',
            surface: 'jsonld',
            expected_fact: '青松智造 授权模式：按年订阅商业授权',
            observed_snippet: '…误写为终身免费版本…',
            message: '官网 JSON-LD 结构化数据出现禁用说法「终身免费」',
          },
        ],
      },
    },
  });
  h.setResponder(() => Promise.resolve({
    data: [auditWithFactDrift],
    latest: auditWithFactDrift,
    project: { id: 41, site_audit_priority: 'core' },
  }));

  h.state.selectedProject = { id: 41, name: '官网事实核查项目', brand_url: 'https://qingsong.example.com' };
  await h.GEO.loadProjectSiteAudits(h.state.selectedProject);

  const html = h.nodes.siteAuditJsonLdFindings.innerHTML;
  assert.match(html, /id="siteAuditBrandFactConsistencyBox"/);
  assert.match(html, /官网内容 × 品牌事实卡一致性核查/);
  assert.match(html, /1 项口径冲突/);
  assert.match(html, /终身免费/);
  assert.doesNotMatch(html, /\sstyle=/i);
});

test('R12: site audit export fails honestly when download helpers and URL.createObjectURL are unavailable, falls back to native ObjectURL when available, and guards clipboard rejection', async () => {
  // 1. Both GEO.downloadBlob/downloadText and native URL.createObjectURL are missing -> must return false, never claim "已导出"
  let fetchCalls = 0;
  const hMissing = createHarness({
    includeDownloadHelpers: false,
    urlApi: {},
    fetchImpl: async () => {
      fetchCalls++;
      return {
        ok: true,
        status: 200,
        headers: { get: () => 'attachment; filename="yanji-geo-site-audit-701.md"' },
        blob: async () => ({ text: async () => '# report' }),
      };
    },
  });
  const latest = sampleAudit({ id: 701, project_id: 42 });
  hMissing.setResponder(() => Promise.resolve({ data: [latest], latest }));
  hMissing.state.selectedProject = { id: 42, name: '下载边界项目', brand_url: 'https://brand.example.com' };
  await hMissing.GEO.loadProjectSiteAudits(hMissing.state.selectedProject);

  const missingResult = await hMissing.GEO.downloadSiteAuditExport('markdown', 'yanji-geo-site-audit-701.md');
  assert.equal(missingResult, false, 'Missing download interfaces must return false instead of false success');
  assert.equal(fetchCalls, 0, 'Should fail before issuing an unnecessary download fetch when no browser download interface exists');
  assert.equal(hMissing.nodes.siteAuditMessage.dataset.variant, 'danger');
  assert.doesNotMatch(hMissing.nodes.siteAuditMessage.textContent, /已导出/);
  assert.match(hMissing.nodes.siteAuditMessage.textContent, /不支持文件下载/);

  // 2. Download helper disappears mid-flight during fetch -> still must return false and never claim "已导出"
  const hMidFlight = createHarness({
    includeDownloadHelpers: true,
    urlApi: {},
    fetchImpl: async () => {
      delete hMidFlight.GEO.downloadBlob;
      delete hMidFlight.GEO.downloadText;
      return {
        ok: true,
        status: 200,
        headers: { get: () => 'attachment; filename="yanji-geo-site-audit-701.md"' },
        blob: async () => ({ text: async () => '# report' }),
      };
    },
  });
  hMidFlight.setResponder(() => Promise.resolve({ data: [latest], latest }));
  hMidFlight.state.selectedProject = { id: 42, name: '下载边界项目', brand_url: 'https://brand.example.com' };
  await hMidFlight.GEO.loadProjectSiteAudits(hMidFlight.state.selectedProject);

  const midFlightResult = await hMidFlight.GEO.downloadSiteAuditExport('markdown', 'yanji-geo-site-audit-701.md');
  assert.equal(midFlightResult, false, 'Mid-flight disappearance of download helpers must still return false');
  assert.equal(hMidFlight.nodes.siteAuditMessage.dataset.variant, 'danger');
  assert.doesNotMatch(hMidFlight.nodes.siteAuditMessage.textContent, /已导出/);

  // 3. GEO.downloadBlob/downloadText absent, but native URL.createObjectURL + anchor DOM exist -> downloads and revokes ObjectURL
  const createdLinks = [];
  const revokedUrls = [];
  const hNative = createHarness({
    includeDownloadHelpers: false,
    urlApi: {
      createObjectURL: () => 'blob:yanji-site-audit-701',
      revokeObjectURL: (u) => { revokedUrls.push(u); },
    },
    documentExtras: {
      createElement: (tag) => {
        const el = { tag, href: '', download: '', clicked: false, removed: false, click() { this.clicked = true; }, remove() { this.removed = true; } };
        createdLinks.push(el);
        return el;
      },
      body: { appendChild() {} },
    },
    fetchImpl: async () => ({
      ok: true,
      status: 200,
      headers: { get: () => 'attachment; filename="yanji-geo-site-audit-701.md"' },
      blob: async () => ({ size: 128, text: async () => '# report' }),
    }),
  });
  hNative.setResponder(() => Promise.resolve({ data: [latest], latest }));
  hNative.state.selectedProject = { id: 42, name: '原生回退项目', brand_url: 'https://brand.example.com' };
  await hNative.GEO.loadProjectSiteAudits(hNative.state.selectedProject);

  const nativeResult = await hNative.GEO.downloadSiteAuditExport('markdown', 'fallback.md');
  assert.equal(nativeResult, true);
  assert.equal(createdLinks.length, 1);
  assert.equal(createdLinks[0].download, 'yanji-geo-site-audit-701.md');
  assert.equal(createdLinks[0].href, 'blob:yanji-site-audit-701');
  assert.equal(createdLinks[0].clicked, true);
  assert.deepEqual(revokedUrls, ['blob:yanji-site-audit-701']);
  assert.equal(hNative.nodes.siteAuditMessage.dataset.variant, 'success');
  assert.match(hNative.nodes.siteAuditMessage.textContent, /已导出 yanji-geo-site-audit-701\.md/);

  // 4. GEO.downloadBlob throws -> explicit danger error, never claims "已导出"
  const hThrow = createHarness({
    downloadBlobImpl: () => { throw new Error('Simulated download failure'); },
    fetchImpl: async () => ({
      ok: true,
      status: 200,
      headers: { get: () => 'attachment; filename="yanji-geo-site-audit-701.md"' },
      blob: async () => ({ size: 128 }),
    }),
  });
  hThrow.setResponder(() => Promise.resolve({ data: [latest], latest }));
  hThrow.state.selectedProject = { id: 42, name: '异常导出项目', brand_url: 'https://brand.example.com' };
  await hThrow.GEO.loadProjectSiteAudits(hThrow.state.selectedProject);

  const throwResult = await hThrow.GEO.downloadSiteAuditExport('markdown', 'fallback.md');
  assert.equal(throwResult, false);
  assert.equal(hThrow.nodes.siteAuditMessage.dataset.variant, 'danger');
  assert.doesNotMatch(hThrow.nodes.siteAuditMessage.textContent, /已导出/);
  assert.match(hThrow.nodes.siteAuditMessage.textContent, /Simulated download failure/);

  // 5. navigator.clipboard.writeText rejects -> warning manual copy guidance, never claims "已复制"
  const hClipboardReject = createHarness({
    clipboardImpl: {
      writeText: async () => { throw new Error('NotAllowedError'); },
    },
  });
  hClipboardReject.setResponder(() => Promise.resolve({ data: [latest], latest }));
  hClipboardReject.state.selectedProject = { id: 42, name: '剪贴板拒绝项目', brand_url: 'https://brand.example.com' };
  await hClipboardReject.GEO.loadProjectSiteAudits(hClipboardReject.state.selectedProject);

  hClipboardReject.nodes.siteAuditCopyJsonLdButton.dispatch('click');
  await new Promise((r) => setImmediate(r));
  assert.equal(hClipboardReject.nodes.siteAuditCopyJsonLdStatus.dataset.variant, 'warning');
  assert.doesNotMatch(hClipboardReject.nodes.siteAuditCopyJsonLdStatus.textContent, /已复制/);
  assert.match(hClipboardReject.nodes.siteAuditCopyJsonLdStatus.textContent, /被拒绝.*手动复制/);
});

test('PR-2A: renders heavy-script/image blindspot badges and zero-coverage fact-card presence with zero inline styles', async () => {
  const h = createHarness();
  const auditBlindspot = sampleAudit({
    id: 720,
    project_id: 51,
    crawl_facts: {
      html_bytes: 235000,
      first_paint_char_count: 120,
      media_and_density: {
        visible_text_bytes: 360,
        text_to_html_ratio: 0.0015,
        img_total_count: 10,
        img_empty_alt_count: 9,
        img_missing_alt_ratio: 0.9,
        img_with_text_hint_count: 2,
        inline_script_bytes: 220000,
        script_tag_count: 3,
        script_to_html_ratio: 0.9362,
        blindspot_flags: ['heavy_html_low_text', 'image_heavy_low_alt'],
      },
    },
    json_ld_diagnosis: {
      brand_fact_consistency: {
        status: 'consistent',
        active_cards_checked_count: 2,
        conflict_count: 0,
        high_severity_count: 0,
        stale_reference_count: 0,
        findings: [],
        presence: {
          matched_cards_count: 0,
          missing_cards_count: 2,
          coverage_rate: 0.0,
          matched_cards: [],
          missing_cards: [
            {
              fact_card_id: 1,
              fact_type: 'qualification',
              subject: '青松智造',
              predicate: '质量认证',
              expected_value: 'ISO 9001 质量管理体系认证',
              reason_hint: '页面纯文本与 JSON-LD 均未检出该事实值或别名',
            },
            {
              fact_card_id: 2,
              fact_type: 'metric_claim',
              subject: '青松智造',
              predicate: '年交付产能',
              expected_value: '50000 套',
              reason_hint: '页面纯文本与 JSON-LD 均未检出期望数值与单位',
            },
          ],
        },
      },
    },
  });

  h.setResponder(() => Promise.resolve({ data: [auditBlindspot], latest: auditBlindspot }));
  h.state.selectedProject = { id: 51, name: '盲区检测项目', brand_url: 'https://blindspot.example.com' };
  await h.GEO.loadProjectSiteAudits(h.state.selectedProject);

  const factsHtml = h.nodes.siteAuditCrawlFacts.innerHTML;
  const evidenceHtml = h.nodes.siteAuditCrawlEvidence.innerHTML;
  const findingsHtml = h.nodes.siteAuditJsonLdFindings.innerHTML;

  assert.match(factsHtml, /HTML 正文信噪比与脚本占比/);
  assert.match(factsHtml, /0\.15%/);
  assert.match(factsHtml, /重脚本低文本盲区/);
  assert.match(factsHtml, /图片依赖度与空 alt 比例/);
  assert.match(factsHtml, /90\.0%/);
  assert.match(factsHtml, /图片化低 alt 盲区/);
  assert.match(evidenceHtml, /id="siteAuditBlindspotNote"/);
  assert.match(evidenceHtml, /AI 联网爬虫无法读取/);

  assert.match(findingsHtml, /id="siteAuditBrandFactPresenceBox"/);
  assert.match(findingsHtml, /纯文本命中 0 \/ 2 张（0\.0%）/);
  assert.match(findingsHtml, /md-badge--danger/);
  assert.match(findingsHtml, /id="siteAuditMissingFactCardsDetails"/);
  assert.match(findingsHtml, /ISO 9001 质量管理体系认证/);
  assert.match(findingsHtml, /50000 套/);
  assert.match(findingsHtml, /扫描图、详情长图或后台知识库/);

  assert.doesNotMatch(factsHtml, /\sstyle=/i);
  assert.doesNotMatch(evidenceHtml, /\sstyle=/i);
  assert.doesNotMatch(findingsHtml, /\sstyle=/i);
});

test('PR-2A: renders partial fact-card presence with surface labels and handles legacy snapshots cleanly', async () => {
  const h = createHarness();
  const auditPartial = sampleAudit({
    id: 721,
    project_id: 52,
    crawl_facts: {
      media_and_density: {
        visible_text_bytes: 12000,
        text_to_html_ratio: 0.42,
        img_total_count: 2,
        img_empty_alt_count: 0,
        img_missing_alt_ratio: 0.0,
        img_with_text_hint_count: 0,
        inline_script_bytes: 200,
        script_tag_count: 1,
        script_to_html_ratio: 0.007,
        blindspot_flags: [],
      },
    },
    json_ld_diagnosis: {
      brand_fact_consistency: {
        status: 'consistent',
        active_cards_checked_count: 3,
        conflict_count: 0,
        high_severity_count: 0,
        stale_reference_count: 0,
        findings: [],
        presence: {
          matched_cards_count: 2,
          missing_cards_count: 1,
          coverage_rate: 0.6667,
          matched_cards: [
            {
              fact_card_id: 1,
              fact_type: 'official_website',
              subject: '青松智造',
              predicate: '官方域名',
              expected_value: 'https://qingsong.example.com/',
              surface: 'page_and_jsonld',
            },
            {
              fact_card_id: 2,
              fact_type: 'pricing',
              subject: '青松智造',
              predicate: '年费起售价',
              expected_value: '19800 元/年',
              surface: 'page_text',
            },
          ],
          missing_cards: [
            {
              fact_card_id: 3,
              fact_type: 'qualification',
              subject: '青松智造',
              predicate: '信息安全认证',
              expected_value: 'ISO 27001',
              reason_hint: '页面纯文本与 JSON-LD 均未检出该事实值或别名',
            },
          ],
        },
      },
    },
  });

  h.setResponder(() => Promise.resolve({ data: [auditPartial], latest: auditPartial }));
  h.state.selectedProject = { id: 52, name: '部分命中项目', brand_url: 'https://qingsong.example.com' };
  await h.GEO.loadProjectSiteAudits(h.state.selectedProject);

  const findingsHtml = h.nodes.siteAuditJsonLdFindings.innerHTML;
  assert.match(findingsHtml, /纯文本命中 2 \/ 3 张（66\.7%）/);
  assert.match(findingsHtml, /md-badge--warning/);
  assert.match(findingsHtml, /id="siteAuditMatchedFactCardsDetails"/);
  assert.match(findingsHtml, /正文与 JSON-LD/);
  assert.match(findingsHtml, /页面正文/);
  assert.match(findingsHtml, /ISO 27001/);
  assert.doesNotMatch(h.nodes.siteAuditCrawlEvidence.innerHTML, /siteAuditBlindspotNote/);

  // Legacy snapshot lacking media_and_density & presence must render with zero errors.
  const legacyAudit = sampleAudit({
    id: 722,
    project_id: 53,
    json_ld_diagnosis: {
      brand_fact_consistency: {
        status: 'consistent',
        active_cards_checked_count: 1,
        conflict_count: 0,
        high_severity_count: 0,
        stale_reference_count: 0,
        findings: [],
      },
    },
  });
  h.setResponder(() => Promise.resolve({ data: [legacyAudit], latest: legacyAudit }));
  h.state.selectedProject = { id: 53, name: '旧快照兼容项目', brand_url: 'https://legacy.example.com' };
  await h.GEO.loadProjectSiteAudits(h.state.selectedProject);
  assert.equal(h.nodes.siteAuditResultWrap.hidden, false);
  assert.doesNotMatch(h.nodes.siteAuditCrawlFacts.innerHTML, /HTML 正文信噪比/);
  assert.doesNotMatch(h.nodes.siteAuditJsonLdFindings.innerHTML, /siteAuditBrandFactPresenceBox/);
});
