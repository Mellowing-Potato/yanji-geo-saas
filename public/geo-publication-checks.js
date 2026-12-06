/* GEO-08: Post-publication crawlability & brand fact drift check inside project home. */
(function () {
  const GEO = window.GEO_WORKBENCH;
  if (!GEO || !GEO.state) return;

  const { state, byId, escapeHtml, apiFetch } = GEO;

  let activeScope = "";
  let activeProjectId = 0;
  let targetsRequestId = 0;
  let checksRequestId = 0;
  let runningTargetKey = "";
  let creatingBriefForCheckId = 0;
  let targetsPayload = null;
  let checksList = [];

  function esc(v) {
    if (typeof escapeHtml === "function") return escapeHtml(v ?? "");
    return String(v ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function safeHttpUrl(raw) {
    const text = String(raw || "").trim();
    if (!text || /[\u0000-\u001f\u007f\s]/.test(text)) return null;
    try {
      const parsed = new URL(text);
      if (parsed.protocol !== "http:" && parsed.protocol !== "https:") return null;
      if (parsed.username || parsed.password) return null;
      return parsed.href;
    } catch {
      return null;
    }
  }

  function renderSafeLink(raw, label) {
    const safe = safeHttpUrl(raw);
    if (!safe) return `<span class="pc-hint">[非公开 http(s) 链接已拦截]</span>`;
    return `<a class="md-link" href="${esc(safe)}" target="_blank" rel="noopener noreferrer">${esc(label || safe)}</a>`;
  }

  function currentScope(projectOverride) {
    const tenantId = state.tenant?.id ?? state.tenant?.subdomain ?? "";
    const userId = state.user?.id ?? state.user?.email ?? "";
    const projectId = Number(projectOverride?.id ?? state.selectedProject?.id ?? 0);
    return `${tenantId}|${userId}|${projectId}`;
  }

  function fmtDate(iso) {
    if (!iso) return "—";
    try {
      const d = new Date(iso);
      if (Number.isNaN(d.getTime())) return String(iso);
      return d.toISOString().replace("T", " ").slice(0, 16) + " UTC";
    } catch {
      return String(iso);
    }
  }

  function showStatus(el, text, tone = "neutral") {
    if (!el) return;
    el.textContent = text || "";
    el.dataset.tone = tone;
  }

  function checkStatusBadge(status, label) {
    const tone =
      status === "ok"
        ? "md-badge--success"
        : status === "drift_detected" || status === "unverifiable_blocked"
          ? "md-badge--warning"
          : status === "missing_or_error"
            ? "md-badge--danger"
            : "md-badge--neutral";
    return `<span class="md-badge ${tone}">${esc(label || status)}</span>`;
  }

  function canonicalLabel(status) {
    const map = {
      self: "canonical 自指规范",
      cross_page: "canonical 跨页/跨域偏离",
      missing: "未声明 canonical",
      invalid: "canonical 无效",
      not_applicable: "未解析 HTML",
    };
    return map[status] || status || "未知";
  }

  function renderTargetsSection() {
    const noticeEl = byId("publicationChecksDraftNotice");
    const emptyEl = byId("publicationTargetsEmpty");
    const listEl = byId("publicationTargetsList");
    if (!emptyEl || !listEl) return;

    const payload = targetsPayload;
    const targets = Array.isArray(payload?.targets) ? payload.targets : [];
    const excludedCount = Number(payload?.excluded_draft_count || 0);

    if (noticeEl) {
      if (payload && (excludedCount > 0 || payload.disclaimers?.draft_boundary)) {
        noticeEl.hidden = false;
        noticeEl.textContent = excludedCount > 0
          ? `已自动排除 ${excludedCount} 条草稿、未完成或无公开 URL 的记录。${payload.disclaimers?.draft_boundary || ""}`
          : String(payload.disclaimers?.draft_boundary || "");
      } else {
        noticeEl.hidden = true;
        noticeEl.textContent = "";
      }
    }

    if (targets.length === 0) {
      emptyEl.hidden = false;
      listEl.hidden = true;
      listEl.innerHTML = "";
      return;
    }

    emptyEl.hidden = true;
    listEl.hidden = false;
    listEl.innerHTML = targets
      .map((t) => {
        const key = `${t.source_type}:${t.source_id}`;
        const busy = runningTargetKey === key;
        const latest = t.latest_check || null;
        return `<article class="pc-card" data-pc-target="${esc(key)}">
          <div class="pc-card-head">
            <div class="pc-card-badges">
              <span class="md-badge md-badge--neutral">${esc(t.source_label || t.source_type)}</span>
              ${t.article_version ? `<span class="pc-hint">文章 v${esc(t.article_version)}</span>` : ""}
              ${latest ? checkStatusBadge(latest.check_status, latest.check_status_label) : `<span class="pc-hint">尚未复核</span>`}
            </div>
            <div class="pc-card-actions">
              <button class="md-btn md-btn--primary md-btn--sm" type="button" data-pc-run-type="${esc(t.source_type)}" data-pc-run-id="${esc(t.source_id)}" ${busy ? "disabled" : ""}>${busy ? "复核中…" : "执行只读复核"}</button>
            </div>
          </div>
          <div class="pc-card-title">${esc(t.article_title || t.url)}</div>
          <div class="pc-card-meta">公开链接：${renderSafeLink(t.url)}</div>
          ${latest ? `<div class="pc-card-meta">最近复核：${esc(fmtDate(latest.checked_at))} · HTTP ${esc(latest.http_status ?? "—")} · ${esc(latest.diff_summary?.summary_text || "")}</div>` : ""}
        </article>`;
      })
      .join("");
  }

  function renderHistorySection() {
    const emptyEl = byId("publicationHistoryEmpty");
    const listEl = byId("publicationHistoryList");
    if (!emptyEl || !listEl) return;

    if (!Array.isArray(checksList) || checksList.length === 0) {
      emptyEl.hidden = false;
      listEl.hidden = true;
      listEl.innerHTML = "";
      return;
    }

    emptyEl.hidden = true;
    listEl.hidden = false;
    listEl.innerHTML = checksList
      .map((chk) => {
        const diffItems = Array.isArray(chk.diff_summary?.items) ? chk.diff_summary.items : [];
        const factFindings = Array.isArray(chk.fact_drift_findings) ? chk.fact_drift_findings : [];
        const isUnverifiable = chk.check_status === "unverifiable_blocked";
        const canCreateBrief =
          !isUnverifiable &&
          !chk.remediation_brief_id &&
          (chk.check_status === "drift_detected" || chk.check_status === "missing_or_error" || diffItems.length > 0 || factFindings.length > 0);
        const briefBusy = creatingBriefForCheckId === Number(chk.id);

        const findingsList = [...diffItems, ...factFindings]
          .map((item) => `<li>${esc(item.message || "")}${item.observed_snippet ? ` — 「${esc(item.observed_snippet)}」` : ""}</li>`)
          .join("");

        return `<article class="pc-card" data-pc-check-id="${esc(chk.id)}">
          <div class="pc-card-head">
            <div class="pc-card-badges">
              ${checkStatusBadge(chk.check_status, chk.check_status_label)}
              <span class="md-badge md-badge--neutral">HTTP ${esc(chk.http_status ?? "—")}</span>
              ${chk.has_noindex ? `<span class="md-badge md-badge--danger">含 noindex</span>` : ""}
              ${chk.canonical_status && chk.canonical_status !== "not_applicable" ? `<span class="pc-hint">${esc(canonicalLabel(chk.canonical_status))}</span>` : ""}
              <span class="pc-hint">#${esc(chk.id)} · ${esc(fmtDate(chk.checked_at))}</span>
            </div>
            <div class="pc-card-actions">
              ${
                chk.remediation_brief_id
                  ? `<span class="md-badge md-badge--primary">已转 GEO-03 简报 #${esc(chk.remediation_brief_id)}</span>`
                  : canCreateBrief
                    ? `<button class="md-btn md-btn--secondary md-btn--sm" type="button" data-pc-to-brief="${esc(chk.id)}" ${briefBusy ? "disabled" : ""}>${briefBusy ? "创建中…" : "转入 GEO-03 待修复简报"}</button>`
                    : ""
              }
            </div>
          </div>
          <div class="pc-card-title">${esc(chk.page_title || chk.final_url || chk.requested_url)}</div>
          <div class="pc-card-meta">复核地址：${renderSafeLink(chk.final_url || chk.requested_url)} · 字数：${esc(chk.word_count ?? 0)}${chk.previous_check_id ? ` · 对照基线快照 #${esc(chk.previous_check_id)}` : ""}</div>
          ${
            isUnverifiable
              ? `<div class="pc-warn-box">${esc(chk.diff_summary?.summary_text || "目标站点受登录、频控或人机验证限制，标为「不可验证」，绝不误判为内容消失。")}</div>`
              : `<div class="pc-card-meta">${esc(chk.diff_summary?.summary_text || "")}</div>`
          }
          ${findingsList ? `<ul class="pc-findings-list">${findingsList}</ul>` : ""}
          ${chk.content_excerpt ? `<blockquote class="pc-excerpt">页面正文摘录：${esc(chk.content_excerpt)}</blockquote>` : ""}
          <div class="pc-hint">${esc(chk.disclaimer || "只读抓取成功不等于已被搜索引擎收录或被 AI 引用。")}</div>
        </article>`;
      })
      .join("");
  }

  async function loadProjectPublicationChecks(projectOverride = null) {
    const project = projectOverride || state.selectedProject;
    const projectId = Number(project?.id || 0);
    const scope = currentScope(project);

    if (scope !== activeScope) {
      activeScope = scope;
      activeProjectId = projectId;
      targetsPayload = null;
      checksList = [];
      targetsRequestId++;
      checksRequestId++;
      runningTargetKey = "";
      creatingBriefForCheckId = 0;
      renderTargetsSection();
      renderHistorySection();
      showStatus(byId("publicationTargetsMessage"), "", "neutral");
      showStatus(byId("publicationHistoryMessage"), "", "neutral");
    }

    if (!projectId) return;

    const myTargetsReq = ++targetsRequestId;
    const myChecksReq = ++checksRequestId;
    const reqScope = scope;

    try {
      const [targetsRes, checksRes] = await Promise.all([
        apiFetch(`/api/v1/projects/${projectId}/publication-checks/targets`),
        apiFetch(`/api/v1/projects/${projectId}/publication-checks`),
      ]);
      if (myTargetsReq !== targetsRequestId || myChecksReq !== checksRequestId || currentScope() !== reqScope) {
        return;
      }
      targetsPayload = targetsRes;
      checksList = Array.isArray(checksRes?.data) ? checksRes.data : [];
      renderTargetsSection();
      renderHistorySection();
    } catch (err) {
      if (myTargetsReq !== targetsRequestId || currentScope() !== reqScope) return;
      showStatus(byId("publicationTargetsMessage"), err?.message || "读取公开链接复核信息失败。", "error");
    }
  }

  async function runPublicationCheck(sourceType, sourceId) {
    const projectId = Number(state.selectedProject?.id || activeProjectId || 0);
    const key = `${sourceType}:${sourceId}`;
    if (!projectId || runningTargetKey) return;

    const reqScope = currentScope();
    runningTargetKey = key;
    renderTargetsSection();
    showStatus(byId("publicationTargetsMessage"), "正在通过安全出站执行只读复核…", "neutral");

    try {
      const res = await apiFetch(`/api/v1/projects/${projectId}/publication-checks`, {
        method: "POST",
        body: JSON.stringify({ source_type: sourceType, source_id: Number(sourceId) }),
      });
      if (currentScope() !== reqScope) return;
      showStatus(byId("publicationTargetsMessage"), res?.message || "已完成只读复核并保存不可变快照。", "success");
      await loadProjectPublicationChecks(state.selectedProject);
    } catch (err) {
      if (currentScope() !== reqScope) return;
      showStatus(byId("publicationTargetsMessage"), err?.message || "发布后复核未通过或被安全策略拦截。", "error");
    } finally {
      if (currentScope() === reqScope) {
        runningTargetKey = "";
        renderTargetsSection();
      }
    }
  }

  async function createBriefFromCheck(checkId) {
    const projectId = Number(state.selectedProject?.id || activeProjectId || 0);
    if (!projectId || creatingBriefForCheckId) return;

    const reqScope = currentScope();
    creatingBriefForCheckId = Number(checkId);
    renderHistorySection();
    showStatus(byId("publicationHistoryMessage"), "正在创建 GEO-03 待审翻新简报…", "neutral");

    try {
      const res = await apiFetch(`/api/v1/projects/${projectId}/publication-checks/${checkId}/remediation-brief`, {
        method: "POST",
        body: JSON.stringify({}),
      });
      if (currentScope() !== reqScope) return;
      showStatus(byId("publicationHistoryMessage"), res?.message || "已转入 GEO-03 待审简报。", "success");
      await loadProjectPublicationChecks(state.selectedProject);
      if (typeof GEO.loadProjectRemediation === "function") {
        GEO.loadProjectRemediation(state.selectedProject);
      }
    } catch (err) {
      if (currentScope() !== reqScope) return;
      showStatus(byId("publicationHistoryMessage"), err?.message || "转入 GEO-03 简报失败。", "error");
    } finally {
      if (currentScope() === reqScope) {
        creatingBriefForCheckId = 0;
        renderHistorySection();
      }
    }
  }

  function bindEvents() {
    const reloadBtn = byId("publicationChecksReloadButton");
    if (reloadBtn) {
      reloadBtn.addEventListener("click", () => {
        loadProjectPublicationChecks(state.selectedProject);
      });
    }

    const targetsList = byId("publicationTargetsList");
    if (targetsList) {
      targetsList.addEventListener("click", (e) => {
        const btn = e.target?.closest?.("[data-pc-run-type]");
        if (!btn) return;
        const type = btn.getAttribute("data-pc-run-type") || "";
        const id = Number(btn.getAttribute("data-pc-run-id") || 0);
        if (type && id > 0) {
          runPublicationCheck(type, id);
        }
      });
    }

    const historyList = byId("publicationHistoryList");
    if (historyList) {
      historyList.addEventListener("click", (e) => {
        const btn = e.target?.closest?.("[data-pc-to-brief]");
        if (!btn) return;
        const cid = Number(btn.getAttribute("data-pc-to-brief") || 0);
        if (cid > 0) {
          createBriefFromCheck(cid);
        }
      });
    }
  }

  const originalRenderProjectHome = GEO.renderProjectHome;
  if (typeof originalRenderProjectHome === "function") {
    GEO.renderProjectHome = function wrappedRenderProjectHomeWithPublicationChecks(...args) {
      const result = originalRenderProjectHome.apply(this, args);
      loadProjectPublicationChecks(state.selectedProject);
      return result;
    };
  }

  GEO.loadProjectPublicationChecks = loadProjectPublicationChecks;
  GEO.runPublicationCheck = runPublicationCheck;
  GEO.createBriefFromPublicationCheck = createBriefFromCheck;

  bindEvents();
  if (state.selectedProject?.id) {
    loadProjectPublicationChecks(state.selectedProject);
  }
})();
