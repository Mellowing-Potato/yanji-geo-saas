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
    "publicationTargetsMessage",
    "publicationTargetsEmpty",
    "publicationTargetsList",
    "publicationHistoryMessage",
    "publicationHistoryEmpty",
    "publicationHistoryList",
  ];
  const elements = new Map(ids.map((id) => [id, makeElement(id)]));
  const remediationReloadCalls = [];

  const state = {
    tenant: { id: 1, subdomain: "alpha" },
    user: { id: 10, email: "admin@example.com" },
    selectedProject: null,
  };

  const GEO = {
    state,
    byId: (id) => elements.get(id) || null,
    escapeHtml: (v) =>
      String(v ?? "")
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#39;"),
    apiFetch: apiFetchImpl,
    renderProjectHome() {},
    loadProjectRemediation(project) {
      remediationReloadCalls.push(project?.id ?? null);
    },
  };

  const sandbox = {
    window: { GEO_WORKBENCH: GEO },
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
