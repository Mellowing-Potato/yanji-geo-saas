import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import vm from "node:vm";

const repoRoot = path.resolve(import.meta.dirname, "..", "..");
const read = (rel) => fs.readFileSync(path.join(repoRoot, rel), "utf8");

function makeElement(id = "") {
  const listeners = new Map();
  return {
    id,
    hidden: false,
    disabled: false,
    textContent: "",
    innerHTML: "",
    dataset: {},
    addEventListener(type, fn) {
      if (!listeners.has(type)) listeners.set(type, []);
      listeners.get(type).push(fn);
    },
    dispatch(type, event = {}) {
      for (const fn of listeners.get(type) || []) {
        fn(event);
      }
    },
  };
}

function createHarness(apiFetchImpl, { scriptOverride = null } = {}) {
  const ids = [
    "publicationChecksReloadButton",
    "publicationChecksDraftNotice",
    "publicationBacklinksSummaryGrid",
    "publicationBacklinksPlatformBar",
    "publicationBacklinksFilter",
    "publicationBacklinksMessage",
    "publicationBacklinksEmpty",
    "publicationBacklinksList",
    "publicationTargetsMessage",
    "publicationTargetsEmpty",
    "publicationTargetsList",
    "publicationHistoryMessage",
    "publicationHistoryEmpty",
    "publicationHistoryList",
    "publicationQuickImportForm",
    "publicationQuickUrlsInput",
    "publicationQuickImportBtn",
    "publicationQuickImportMessage",
  ];
  const elements = new Map(ids.map((id) => [id, makeElement(id)]));
  elements.get("publicationBacklinksFilter").value = "all";
  const remediationReloadCalls = [];

  const state = {
    tenant: { id: 1, subdomain: "alpha" },
    user: { id: 10, email: "admin@example.com" },
    selectedProject: null,
  };

  const GEO = {
    state,
    escapeHtml: (v) =>
      String(v ?? "")
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#39;"),
    api: apiFetchImpl,
    renderProjectHome() {},
    __viewLoaders: Object.create(null),
    registerViewLoader(view, loader) {
      (this.__viewLoaders[view] ||= []).push(loader);
    },
    loadProjectRemediation(project) {
      remediationReloadCalls.push(project?.id ?? null);
    },
  };

  const sandbox = {
    window: { GEO },
    document: { getElementById: (id) => elements.get(id) || null },
    URL,
    Date,
    Promise,
    console,
    setTimeout,
  };
  vm.createContext(sandbox);
  const source = scriptOverride ?? read("public/geo-publication-checks.js");
  vm.runInContext(source, sandbox, { filename: "public/geo-publication-checks.js" });

  return { GEO, state, elements, remediationReloadCalls };
}

test("workbench templates and routes mount #projectPublicationChecksSection cleanly with zero inline styles", () => {
  const welcome = read("resources/views/welcome.blade.php");
  const panel = read("resources/views/workbench/panels/project-workspace.blade.php");
  const routes = read("routes/api.php");
  const script = read("public/geo-publication-checks.js");

  assert.match(welcome, /src="\/geo-publication-checks\.js\?v=/);
  assert.match(panel, /id="projectPublicationChecksSection"/);
  assert.ok(panel.indexOf('id="projectRemediationSection"') < panel.indexOf('id="projectPublicationChecksSection"'));
  assert.ok(panel.indexOf('id="projectPublicationChecksSection"') < panel.indexOf('id="projectHomeActivityTitle"'));

  const sectionStart = panel.indexOf('id="projectPublicationChecksSection"');
  const sectionEnd = panel.indexOf('id="projectHomeActivityTitle"');
  const sectionMarkup = panel.slice(sectionStart, sectionEnd);
  assert.doesNotMatch(sectionMarkup, /\sstyle=/i, "GEO-08 Blade 面板不得包含内联 style");
  assert.doesNotMatch(script, /\sstyle=/i, "geo-publication-checks.js 不得写入内联 style");

  assert.match(routes, /projects\/\{projectId\}\/publication-checks\/targets/);
  assert.match(routes, /projects\/\{projectId\}\/publication-checks\/\{checkId\}\/remediation-brief/);
  assert.match(routes, /throttle:20,1/);
});

test("renders excluded-draft notice, unverifiable 403/captcha warning, blocks javascript: URLs, and refreshes GEO-03 on handoff", async () => {
  const apiCalls = [];
  const { GEO, state, elements, remediationReloadCalls } = createHarness(async (url, opts) => {
    apiCalls.push({ url, method: opts?.method || "GET" });
    if (url.endsWith("/publication-checks/targets")) {
      return {
        excluded_draft_count: 3,
        disclaimers: { draft_boundary: "草稿已自动排除。" },
        targets: [
          {
            source_type: "article_publication",
            source_id: 91,
            source_label: "渠道已发布",
            url: "javascript:alert(1)",
            article_title: "测试公开文",
            article_version: 2,
            latest_check: null,
          },
        ],
      };
    }
    if (url.endsWith("/publication-checks")) {
      return {
        data: [
          {
            id: 701,
            source_type: "article_publication",
            source_id: 91,
            requested_url: "https://docs.example.com/p1",
            final_url: "https://docs.example.com/p1",
            http_status: 403,
            check_status: "unverifiable_blocked",
            check_status_label: "不可验证（受登录/反爬限制）",
            has_noindex: false,
            canonical_status: "not_applicable",
            page_title: null,
            word_count: 0,
            diff_summary: { has_drift: false, unverifiable: true, items: [], summary_text: "返回 HTTP 403，标为不可验证，绝不误判为内容消失。" },
            fact_drift_findings: [],
            remediation_brief_id: null,
            checked_at: "2026-12-06T08:00:00Z",
          },
          {
            id: 702,
            source_type: "article_publication",
            source_id: 91,
            requested_url: "https://docs.example.com/p2",
            final_url: "https://docs.example.com/p2",
            http_status: 200,
            check_status: "drift_detected",
            check_status_label: "检出可抓取或事实漂移",
            has_noindex: true,
            canonical_status: "cross_page",
            page_title: "旧收费说明",
            word_count: 150,
            diff_summary: { has_drift: true, items: [{ code: "noindex_detected", message: "存在 noindex" }], summary_text: "存在 noindex" },
            fact_drift_findings: [{ code: "forbidden_claim_present", message: "命中禁用误述", observed_snippet: "按月付费" }],
            remediation_brief_id: null,
            checked_at: "2026-12-06T09:00:00Z",
          },
        ],
      };
    }
    if (url.endsWith("/publication-checks/702/remediation-brief")) {
      return { message: "已转入 GEO-03", data: { id: 888 } };
    }
    throw new Error("unexpected url: " + url);
  });

  state.selectedProject = { id: 42 };
  await GEO.loadProjectPublicationChecks(state.selectedProject);

  assert.equal(elements.get("publicationChecksDraftNotice").hidden, false);
  assert.match(elements.get("publicationChecksDraftNotice").textContent, /3 条草稿/);

  const targetsHtml = elements.get("publicationTargetsList").innerHTML;
  assert.doesNotMatch(targetsHtml, /javascript:/i);
  assert.match(targetsHtml, /非公开 http\(s\) 链接已拦截/);

  const historyHtml = elements.get("publicationHistoryList").innerHTML;
  assert.match(historyHtml, /不可验证（受登录\/反爬限制）/);
  assert.match(historyHtml, /绝不误判为内容消失/);
  assert.doesNotMatch(historyHtml, /data-pc-to-brief="701"/, "不可验证记录不得显示转入故障简报按钮");
  assert.match(historyHtml, /data-pc-to-brief="702"/, "检出漂移记录应显示转入 GEO-03 简报按钮");

  await GEO.createBriefFromPublicationCheck(702);
  assert.ok(apiCalls.some((c) => c.method === "POST" && c.url.endsWith("/publication-checks/702/remediation-brief")));
  assert.deepEqual(remediationReloadCalls, [42]);
});

test("in-flight run lock blocks duplicate double-click fetches", async () => {
  let resolvePost;
  let postCount = 0;
  const { GEO, state } = createHarness(async (url, opts) => {
    if (opts?.method === "POST") {
      postCount++;
      return new Promise((r) => {
        resolvePost = r;
      });
    }
    return url.endsWith("/targets") ? { targets: [], excluded_draft_count: 0 } : { data: [] };
  });

  state.selectedProject = { id: 12 };
  const p1 = GEO.runPublicationCheck("article_publication", 5);
  const p2 = GEO.runPublicationCheck("article_publication", 5);
  assert.equal(postCount, 1, "并发重复点击必须被互斥锁拦截");

  resolvePost({ message: "done", data: { id: 1 } });
  await Promise.all([p1, p2]);
});

test("late responses from previous project are discarded, proven by in-memory guard removal", async () => {
  async function runScenario(scriptOverride) {
    let resolveSlow;
    const { GEO, state, elements } = createHarness(async (url) => {
      if (url.includes("/projects/1/publication-checks/targets")) {
        return new Promise((r) => {
          resolveSlow = r;
        });
      }
      if (url.includes("/projects/1/publication-checks")) {
        return { data: [{ id: 1, check_status: "ok", page_title: "旧项目公开页", requested_url: "https://old.example.com", diff_summary: {} }] };
      }
      if (url.includes("/projects/2/publication-checks/targets")) {
        return { targets: [], excluded_draft_count: 0 };
      }
      return { data: [{ id: 2, check_status: "ok", page_title: "新项目公开页", requested_url: "https://new.example.com", diff_summary: {} }] };
    }, { scriptOverride });

    state.selectedProject = { id: 1 };
    const slowLoad = GEO.loadProjectPublicationChecks(state.selectedProject);

    state.selectedProject = { id: 2 };
    await GEO.loadProjectPublicationChecks(state.selectedProject);
    assert.match(elements.get("publicationHistoryList").innerHTML, /新项目公开页/);

    resolveSlow({ targets: [{ source_type: "article_publication", source_id: 1, url: "https://old.example.com", article_title: "旧项目目标" }], excluded_draft_count: 0 });
    await slowLoad;
    return elements.get("publicationHistoryList").innerHTML;
  }

  const guardedHtml = await runScenario(null);
  assert.match(guardedHtml, /新项目公开页/);
  assert.doesNotMatch(guardedHtml, /旧项目公开页/);

  const unguardedScript = read("public/geo-publication-checks.js").replace(
    "if (myTargetsReq !== targetsRequestId || myChecksReq !== checksRequestId || currentScope() !== reqScope) {",
    "if (false) {",
  );
  const brokenHtml = await runScenario(unguardedScript);
  assert.match(brokenHtml, /旧项目公开页/, "移除防迟到守卫后旧项目响应会污染当前项目，证明测试有效");
});

test("publication backlinks tracker renders KPIs, platform breakdown, safe links, filter, and discards stale-project responses", async () => {
  const routes = read("routes/api.php");
  assert.match(routes, /projects\/\{projectId\}\/publication-checks\/backlinks/);

  let resolveSlowBacklinks;
  const { GEO, state, elements } = createHarness(async (url) => {
    if (url.includes("/projects/1/publication-checks/backlinks")) {
      return new Promise((r) => {
        resolveSlowBacklinks = r;
      });
    }
    if (url.includes("/projects/2/publication-checks/backlinks")) {
      return {
        summary: {
          published_url_count: 2,
          excluded_draft_count: 1,
          visibility_runs_scanned: 10,
          exact_cited_count: 1,
          exact_answer_cited_count: 1,
          domain_only_seen_count: 1,
          exact_citation_rate: 0.5,
        },
        by_platform_category: [
          { category_key: "official_account_social", category_label: "官号与内容社区", published_count: 2, exact_cited_count: 1 },
        ],
        items: [
          {
            source_type: "manual_publication",
            source_id: 21,
            article_title: "公众号深度实测",
            url: "https://mp.weixin.qq.com/s/demo-cited",
            host: "mp.weixin.qq.com",
            platform_category: "official_account_social",
            platform_category_label: "官号与内容社区",
            platform_label: "微信公众号",
            published_at: "2026-12-08T00:00:00Z",
            attribution_status: "exact_answer_cited",
            attribution_status_label: "正文精确引用",
            answer_citation_run_count: 2,
            retrieval_run_count: 3,
            total_matched_run_count: 3,
            cited_engines: ["豆包", "通义千问"],
            days_to_first_citation: 2.5,
            cited_questions: [
              { run_id: 501, engine_label: "豆包", match_type: "answer_citation", question: "行业方案怎么选？", observed_at: "2026-12-10T12:00:00Z" },
            ],
          },
          {
            source_type: "manual_publication",
            source_id: 22,
            article_title: "知乎未命中专栏",
            url: "javascript:alert(9)",
            host: "zhuanlan.zhihu.com",
            platform_category: "official_account_social",
            platform_category_label: "官号与内容社区",
            platform_label: "知乎",
            published_at: "2026-12-09T00:00:00Z",
            attribution_status: "domain_only_seen",
            attribution_status_label: "仅同域名出现（本篇未命中）",
            answer_citation_run_count: 0,
            retrieval_run_count: 0,
            total_matched_run_count: 0,
            domain_only_run_count: 4,
            cited_engines: [],
            cited_questions: [],
          },
        ],
      };
    }
    return url.endsWith("/targets") ? { targets: [], excluded_draft_count: 0 } : { data: [] };
  });

  state.selectedProject = { id: 1 };
  const slowLoad = GEO.loadProjectPublicationChecks(state.selectedProject);

  state.selectedProject = { id: 2 };
  await GEO.loadProjectPublicationChecks(state.selectedProject);
  await new Promise((r) => setTimeout(r, 15));

  // 迟到项目 1 回链响应必须被丢弃
  resolveSlowBacklinks({
    summary: { published_url_count: 99 },
    by_platform_category: [],
    items: [{ source_type: "manual_publication", source_id: 99, article_title: "旧项目泄漏回链", url: "https://old.example.com", attribution_status: "exact_answer_cited" }],
  });
  await slowLoad;
  await new Promise((r) => setTimeout(r, 15));

  const summaryHtml = elements.get("publicationBacklinksSummaryGrid").innerHTML;
  const listHtml = elements.get("publicationBacklinksList").innerHTML;
  assert.match(summaryHtml, /2 篇/);
  assert.match(summaryHtml, /50\.0%/);
  assert.doesNotMatch(listHtml, /旧项目泄漏回链/);
  assert.match(listHtml, /公众号深度实测/);
  assert.match(listHtml, /发稿后 2\.5 天首次被 AI 命中/);
  assert.match(listHtml, /豆包、通义千问/);
  assert.match(listHtml, /非公开 http\(s\) 链接已拦截/);
  assert.doesNotMatch(listHtml, /\sstyle=/i);

  // 切换筛选至「仅已命中」后，未命中的知乎卡片不再渲染
  elements.get("publicationBacklinksFilter").value = "cited";
  elements.get("publicationBacklinksFilter").dispatch("change");
  const citedOnlyHtml = elements.get("publicationBacklinksList").innerHTML;
  assert.match(citedOnlyHtml, /公众号深度实测/);
  assert.doesNotMatch(citedOnlyHtml, /知乎未命中专栏/);
});

test("backlinks 4-state funnel filter, batch quick-import and delete external link work cleanly", async () => {
  const routes = read("routes/api.php");
  assert.match(routes, /publication-checks\/external-links\/batch/);
  assert.match(routes, /publication-checks\/external-links\/\{linkId\}/);

  const calls = [];
  const { GEO, state, elements } = createHarness(async (url, opts) => {
    calls.push({ url, method: opts?.method || "GET", body: opts?.body || null });
    if (url.includes("/external-links/batch") && opts?.method === "POST") {
      return {
        message: "已登记 1 条公开链接（重复跳过 0 条，格式驳回 0 条）。",
        data: { added_count: 1, skipped_duplicate_count: 0, rejected: [], total_external_links: 3 },
      };
    }
    if (url.includes("/external-links/55") && opts?.method === "DELETE") {
      return { message: "已移除该快捷登记的公开链接。", data: { deleted: true, total_external_links: 2 } };
    }
    if (url.endsWith("/backlinks")) {
      return {
        summary: {
          published_url_count: 3,
          excluded_draft_count: 0,
          visibility_runs_scanned: 8,
          exact_cited_count: 1,
          exact_answer_cited_count: 0,
          exact_retrieval_only_count: 1,
          domain_only_seen_count: 0,
          not_yet_cited_count: 2,
          exact_citation_rate: 0.3333,
          funnel: {
            answer_cited_count: 0,
            retrieval_only_count: 1,
            pending_index_count: 1,
            crawl_blocked_count: 1,
          },
        },
        by_platform_category: [],
        items: [
          {
            source_type: "external_link",
            source_id: 55,
            article_title: "垂媒检索命中文章",
            url: "https://media.example.cn/hit",
            host: "media.example.cn",
            platform_category_label: "垂媒与行业评测",
            platform_label: "华东垂媒",
            attribution_status: "exact_retrieval_cited",
            attribution_status_label: "检索精确命中",
            funnel_stage: "retrieval_only",
            answer_citation_run_count: 0,
            retrieval_run_count: 2,
            cited_engines: ["通义千问"],
            cited_questions: [],
            before_after: {
              comparable: true,
              question_set_version_id: 11,
              before: { batch_at: "2026-12-01T00:00:00Z", qualified_runs_count: 2, exact_url_runs_count: 0, brand_mention_rate: 0.0 },
              after: { batch_at: "2026-12-09T00:00:00Z", qualified_runs_count: 2, exact_url_runs_count: 2, brand_mention_rate: 0.5 },
              delta_exact_url_runs: 2,
              delta_brand_mention_rate: 0.5,
              non_causal_disclaimer: "仅反映样本相关性，非因果证明",
            },
          },
          {
            source_type: "external_link",
            source_id: 56,
            article_title: "403 抓取受限文章",
            url: "https://blocked.example.cn/post",
            host: "blocked.example.cn",
            platform_category_label: "其他第三方站点",
            platform_label: "独立第三方站点",
            attribution_status: "not_yet_cited",
            attribution_status_label: "暂未被 AI 命中",
            funnel_stage: "crawl_blocked",
            latest_check: { check_status: "unverifiable_blocked", check_status_label: "不可验证（受限）" },
            answer_citation_run_count: 0,
            retrieval_run_count: 0,
            cited_engines: [],
            cited_questions: [],
          },
        ],
      };
    }
    return url.endsWith("/targets") ? { targets: [], excluded_draft_count: 0 } : { data: [] };
  });

  state.selectedProject = { id: 8 };
  await GEO.loadProjectPublicationChecks(state.selectedProject);
  await new Promise((r) => setTimeout(r, 15));

  const kpiHtml = elements.get("publicationBacklinksSummaryGrid").innerHTML;
  assert.match(kpiHtml, /正文已引用/);
  assert.match(kpiHtml, /检索已参考/);
  assert.match(kpiHtml, /已发稿待收录/);
  assert.match(kpiHtml, /抓取受限待复核/);

  const allBacklinksHtml = elements.get("publicationBacklinksList").innerHTML;
  assert.match(allBacklinksHtml, /data-pc-before-after="1"/);
  assert.match(allBacklinksHtml, /本篇命中 0 → 2 次（\+2）/);
  assert.match(allBacklinksHtml, /同问集品牌提及率 0\.0% → 50\.0%/);
  assert.match(allBacklinksHtml, /仅反映样本相关性，非因果证明/);
  assert.doesNotMatch(allBacklinksHtml, /\sstyle=/i);

  // 按四态漏斗筛选「抓取受限待复核」
  elements.get("publicationBacklinksFilter").value = "crawl_blocked";
  elements.get("publicationBacklinksFilter").dispatch("change");
  const blockedOnlyHtml = elements.get("publicationBacklinksList").innerHTML;
  assert.match(blockedOnlyHtml, /403 抓取受限文章/);
  assert.doesNotMatch(blockedOnlyHtml, /垂媒检索命中文章/);

  // 批量快捷登记公开链接
  elements.get("publicationQuickUrlsInput").value = "https://zhihu.com/question/123 | 知乎测试";
  await GEO.submitQuickExternalLinks();
  assert.ok(calls.some((c) => c.method === "POST" && c.url.includes("/projects/8/publication-checks/external-links/batch")));

  // 移除快捷登记公开链接
  await GEO.deleteQuickExternalLink(55);
  assert.ok(calls.some((c) => c.method === "DELETE" && c.url.includes("/projects/8/publication-checks/external-links/55")));
});

test("publication checks and backlinks render timestamps in local time instead of raw UTC suffix", async () => {
  const iso = "2026-12-15T05:48:00Z";
  const d = new Date(iso);
  const pad = (n) => String(n).padStart(2, "0");
  const expectedLocal = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;

  const { GEO, state, elements } = createHarness(async (url) => {
    if (url.endsWith("/backlinks")) {
      return {
        summary: { published_url_count: 1, excluded_draft_count: 0, visibility_runs_scanned: 0, exact_cited_count: 0 },
        by_platform_category: [],
        items: [{
          source_type: "manual_publication",
          source_id: 1,
          article_title: "时区测试文章",
          url: "https://juejin.cn/post/123456",
          platform_category_label: "官号与内容社区",
          platform_label: "稀土掘金",
          published_at: iso,
          attribution_status: "not_yet_cited",
          attribution_status_label: "暂未被 AI 命中",
        }],
      };
    }
    return url.endsWith("/targets")
      ? { targets: [], excluded_draft_count: 0 }
      : { data: [{ id: 1, check_status: "ok", page_title: "时区测试", requested_url: "https://juejin.cn/post/123456", checked_at: iso, diff_summary: {} }] };
  });

  state.selectedProject = { id: 99 };
  await GEO.loadProjectPublicationChecks(state.selectedProject);
  await new Promise((r) => setTimeout(r, 15));

  const backlinksHtml = elements.get("publicationBacklinksList").innerHTML;
  const historyHtml = elements.get("publicationHistoryList").innerHTML;
  assert.match(backlinksHtml, new RegExp(expectedLocal));
  assert.doesNotMatch(backlinksHtml, /\bUTC\b/);
  assert.match(historyHtml, new RegExp(expectedLocal));
  assert.doesNotMatch(historyHtml, /\bUTC\b/);
});
