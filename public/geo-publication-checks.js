/* GEO-08: Post-publication crawlability & brand fact drift check inside project home. */
(function () {
  const GEO = window.GEO;
  if (!GEO || !GEO.state) return;

  const { state, escapeHtml } = GEO;
  const apiFetch = typeof GEO.api === "function" ? GEO.api : null;
  if (!apiFetch) return;
  const byId = (id) => (typeof document !== "undefined" ? document.getElementById(id) : null);

  let activeScope = "";
  let activeProjectId = 0;
  let targetsRequestId = 0;
  let checksRequestId = 0;
  let backlinksRequestId = 0;
  let runningTargetKey = "";
  let creatingBriefForCheckId = 0;
  let quickImportBusy = false;
  let deletingExternalLinkId = 0;
  let targetsPayload = null;
  let checksList = [];
  let backlinksPayload = null;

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
    const tenantId = state.session?.tenant?.id ?? state.session?.tenant?.subdomain ?? state.tenant?.id ?? state.tenant?.subdomain ?? "";
    const userId = state.session?.user?.id ?? state.session?.user?.email ?? state.user?.id ?? state.user?.email ?? "";
    const projectId = Number(projectOverride?.id ?? state.selectedProject?.id ?? 0);
    return `${tenantId}|${userId}|${projectId}`;
  }

  function fmtDate(iso) {
    if (!iso) return "—";
    try {
      const d = new Date(iso);
      if (Number.isNaN(d.getTime())) return String(iso);
      const pad = (n) => String(n).padStart(2, "0");
      return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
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

  function backlinkStatusBadge(status, label) {
    const tone =
      status === "exact_answer_cited"
        ? "md-badge--success"
        : status === "exact_retrieval_cited"
          ? "md-badge--primary"
          : status === "domain_only_seen"
            ? "md-badge--warning"
            : "md-badge--neutral";
    return `<span class="md-badge ${tone}">${esc(label || status)}</span>`;
  }

  function renderBacklinksSection() {
    const summaryEl = byId("publicationBacklinksSummaryGrid");
    const platformEl = byId("publicationBacklinksPlatformBar");
    const emptyEl = byId("publicationBacklinksEmpty");
    const listEl = byId("publicationBacklinksList");
    if (!summaryEl && !emptyEl && !listEl) return;

    const payload = backlinksPayload;
    const summary = payload?.summary || null;
    const allItems = Array.isArray(payload?.items) ? payload.items : [];
    const byCat = Array.isArray(payload?.by_platform_category) ? payload.by_platform_category : [];

    if (summaryEl) {
      if (!summary) {
        summaryEl.innerHTML = "";
      } else {
        const rateText =
          summary.exact_citation_rate != null && Number.isFinite(Number(summary.exact_citation_rate))
            ? `${(Number(summary.exact_citation_rate) * 100).toFixed(1)}%`
            : "—";
        const funnel = summary.funnel || {
          answer_cited_count: summary.exact_answer_cited_count ?? 0,
          retrieval_only_count: summary.exact_retrieval_only_count ?? 0,
          pending_index_count: summary.not_yet_cited_count ?? 0,
          crawl_blocked_count: 0,
        };
        summaryEl.innerHTML = [
          `<div class="fc-kpi-card"><span class="fc-kpi-label">正文已引用</span><strong class="fc-kpi-value">${esc(funnel.answer_cited_count ?? 0)} 篇</strong><span class="fc-kpi-sub">总命中率 ${esc(rateText)} · 共 ${esc(summary.published_url_count ?? 0)} 篇公开链接</span></div>`,
          `<div class="fc-kpi-card"><span class="fc-kpi-label">检索已参考</span><strong class="fc-kpi-value">${esc(funnel.retrieval_only_count ?? 0)} 篇</strong><span class="fc-kpi-sub">精确命中 AI 联网检索参考（总命中 ${esc(summary.exact_cited_count ?? 0)} 篇）</span></div>`,
          `<div class="fc-kpi-card"><span class="fc-kpi-label">已发稿待收录</span><strong class="fc-kpi-value">${esc(funnel.pending_index_count ?? 0)} 篇</strong><span class="fc-kpi-sub">其中仅同域名出现 ${esc(summary.domain_only_seen_count ?? 0)} 篇（不计回链）</span></div>`,
          `<div class="fc-kpi-card"><span class="fc-kpi-label">抓取受限待复核</span><strong class="fc-kpi-value">${esc(funnel.crawl_blocked_count ?? 0)} 篇</strong><span class="fc-kpi-sub">已排除草稿 ${esc(summary.excluded_draft_count ?? 0)} 条 · 扫描回答 ${esc(summary.visibility_runs_scanned ?? 0)} 条</span></div>`,
        ].join("");
      }
    }

    if (platformEl) {
      if (!byCat.length) {
        platformEl.hidden = true;
        platformEl.innerHTML = "";
      } else {
        platformEl.hidden = false;
        platformEl.innerHTML = byCat
          .map(
            (c) =>
              `<span class="md-badge md-badge--neutral">${esc(c.category_label)}：已发 ${esc(c.published_count)} · 命中 ${esc(c.exact_cited_count)}</span>`,
          )
          .join("");
      }
    }

    const filterMode = String(byId("publicationBacklinksFilter")?.value || "all");
    const resolveItemStage = (item) => {
      if (item.funnel_stage) return item.funnel_stage;
      if (item.attribution_status === "exact_answer_cited") return "answer_cited";
      if (item.attribution_status === "exact_retrieval_cited") return "retrieval_only";
      const chk = item.latest_check?.check_status;
      if (chk === "unverifiable_blocked" || chk === "missing_or_error") return "crawl_blocked";
      return "pending_index";
    };
    const filtered = allItems.filter((item) => {
      const stage = resolveItemStage(item);
      const isCited = stage === "answer_cited" || stage === "retrieval_only";
      if (filterMode === "answer_cited") return stage === "answer_cited";
      if (filterMode === "retrieval_only") return stage === "retrieval_only";
      if (filterMode === "pending_index") return stage === "pending_index";
      if (filterMode === "crawl_blocked") return stage === "crawl_blocked";
      if (filterMode === "cited") return isCited;
      if (filterMode === "uncited") return !isCited;
      return true;
    });

    if (!emptyEl || !listEl) return;
    if (filtered.length === 0) {
      emptyEl.hidden = false;
      listEl.hidden = true;
      listEl.innerHTML = "";
      return;
    }

    emptyEl.hidden = true;
    listEl.hidden = false;
    listEl.innerHTML = filtered
      .map((item) => {
        const engines = Array.isArray(item.cited_engines) ? item.cited_engines : [];
        const questions = Array.isArray(item.cited_questions) ? item.cited_questions : [];
        const latest = item.latest_check || null;
        const platformTag =
          item.platform_label && item.platform_label !== "独立第三方站点" && item.platform_label !== "品牌官网"
            ? `${item.platform_category_label} · ${item.platform_label}`
            : item.platform_category_label || item.source_label || "公开链接";
        const speedText =
          item.days_to_first_citation != null
            ? ` · 发稿后 ${esc(item.days_to_first_citation)} 天首次被 AI 命中`
            : "";
        const engineText = engines.length ? ` · 命中引擎：${esc(engines.join("、"))}` : "";
        const domainOnlyText =
          item.attribution_status === "domain_only_seen" && Number(item.domain_only_run_count || 0) > 0
            ? `<div class="pc-card-meta">同域名 ${esc(item.host)} 在本项目样本中出现 ${esc(item.domain_only_run_count)} 次，但本篇具体链接暂未被 AI 命中。</div>`
            : "";
        const ba = item.before_after && typeof item.before_after === "object" ? item.before_after : null;
        let beforeAfterHtml = "";
        if (ba && ba.comparable && ba.before && ba.after) {
          const dExact = Number(ba.delta_exact_url_runs || 0);
          const dSign = dExact > 0 ? `+${dExact}` : String(dExact);
          const ratePart =
            ba.before.brand_mention_rate != null && ba.after.brand_mention_rate != null
              ? ` · 同问集品牌提及率 ${(Number(ba.before.brand_mention_rate) * 100).toFixed(1)}% → ${(Number(ba.after.brand_mention_rate) * 100).toFixed(1)}%`
              : "";
          beforeAfterHtml = `<div class="pc-card-meta" data-pc-before-after="1">同问集发稿前后对照：本篇命中 ${esc(ba.before.exact_url_runs_count ?? 0)} → ${esc(ba.after.exact_url_runs_count ?? 0)} 次（${esc(dSign)}）${esc(ratePart)} · <span class="pc-hint">仅反映样本相关性，非因果证明</span></div>`;
        }
        const questionsHtml = questions.length
          ? `<details class="pc-backlink-details"><summary>查看命中的 ${esc(questions.length)} 条监测问题样本</summary><ul class="pc-findings-list">${questions
              .map(
                (q) =>
                  `<li>[${esc(q.engine_label || "AI")} · ${esc(q.match_type === "answer_citation" ? "正文引用" : "检索参考")}] ${esc(q.question)}（${esc(fmtDate(q.observed_at))}）</li>`,
              )
              .join("")}</ul></details>`
          : "";

        const deleteExtBtn =
          item.source_type === "external_link"
            ? ` <button class="md-btn md-btn--ghost md-btn--sm" type="button" data-pc-delete-external-id="${esc(item.source_id)}" ${deletingExternalLinkId === Number(item.source_id) ? "disabled" : ""}>移除链接</button>`
            : "";

        return `<article class="pc-card" data-pc-backlink="${esc(item.source_type)}:${esc(item.source_id)}">
          <div class="pc-card-head">
            <div class="pc-card-badges">
              ${backlinkStatusBadge(item.attribution_status, item.attribution_status_label)}
              <span class="md-badge md-badge--neutral">${esc(platformTag)}</span>
              ${latest ? checkStatusBadge(latest.check_status, latest.check_status_label) : ""}
            </div>
            <div class="pc-hint">正文引用 ${esc(item.answer_citation_run_count ?? 0)} 次 · 检索命中 ${esc(item.retrieval_run_count ?? 0)} 次${deleteExtBtn}</div>
          </div>
          <div class="pc-card-title">${esc(item.article_title || item.url)}</div>
          <div class="pc-card-meta">公开链接：${renderSafeLink(item.url)}</div>
          <div class="pc-card-meta">发稿时间：${esc(fmtDate(item.published_at))}${engineText}${speedText}</div>
          ${beforeAfterHtml}
          ${domainOnlyText}
          ${questionsHtml}
        </article>`;
      })
      .join("");
  }

  async function loadProjectPublicationBacklinks(projectOverride) {
    const project = projectOverride || state.selectedProject;
    const projectId = Number(project?.id || 0);
    const reqScope = currentScope(project);
    if (!projectId) return;

    const myBacklinksReq = ++backlinksRequestId;
    try {
      const res = await apiFetch(`/api/v1/projects/${projectId}/publication-checks/backlinks`);
      if (myBacklinksReq !== backlinksRequestId || currentScope() !== reqScope) {
        return;
      }
      if (res && typeof res === "object" && Array.isArray(res.items)) {
        backlinksPayload = res;
        renderBacklinksSection();
      }
    } catch (err) {
      if (myBacklinksReq !== backlinksRequestId || currentScope() !== reqScope) return;
      showStatus(byId("publicationBacklinksMessage"), err?.message || "读取发稿回链追踪信息失败。", "error");
    }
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
      backlinksPayload = null;
      targetsRequestId++;
      checksRequestId++;
      backlinksRequestId++;
      runningTargetKey = "";
      creatingBriefForCheckId = 0;
      quickImportBusy = false;
      deletingExternalLinkId = 0;
      renderBacklinksSection();
      renderTargetsSection();
      renderHistorySection();
      showStatus(byId("publicationBacklinksMessage"), "", "neutral");
      showStatus(byId("publicationQuickImportMessage"), "", "neutral");
      showStatus(byId("publicationTargetsMessage"), "", "neutral");
      showStatus(byId("publicationHistoryMessage"), "", "neutral");
    }

    if (!projectId) return;

    void loadProjectPublicationBacklinks(project);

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

  async function submitQuickImportForm(event) {
    event?.preventDefault?.();
    const projectId = Number(state.selectedProject?.id || activeProjectId || 0);
    if (!projectId || quickImportBusy) return;

    const inputEl = byId("publicationQuickUrlsInput");
    const msgEl = byId("publicationQuickImportMessage");
    const btnEl = byId("publicationQuickImportBtn");
    const rawLines = String(inputEl?.value || "").trim();
    if (!rawLines) {
      showStatus(msgEl, "请先粘贴至少一条已公开发布的 http(s) 链接。", "error");
      return;
    }

    const reqScope = currentScope();
    quickImportBusy = true;
    if (btnEl) btnEl.disabled = true;
    showStatus(msgEl, "正在校验并批量登记公开链接…", "neutral");

    try {
      const res = await apiFetch(`/api/v1/projects/${projectId}/publication-checks/external-links/batch`, {
        method: "POST",
        body: JSON.stringify({ lines: rawLines }),
      });
      if (currentScope() !== reqScope) return;
      if (inputEl && Number(res?.data?.added_count || 0) > 0) {
        inputEl.value = "";
      }
      const rejected = Array.isArray(res?.data?.rejected) ? res.data.rejected : [];
      const rejectNote = rejected.length ? ` 驳回示例：第 ${rejected[0].line} 行 ${rejected[0].reason}` : "";
      showStatus(msgEl, `${res?.message || "已完成批量登记。"}${rejectNote}`, rejected.length ? "warning" : "success");
      await loadProjectPublicationChecks(state.selectedProject);
    } catch (err) {
      if (currentScope() !== reqScope) return;
      showStatus(msgEl, err?.message || "批量登记公开链接失败。", "error");
    } finally {
      if (currentScope() === reqScope) {
        quickImportBusy = false;
        if (btnEl) btnEl.disabled = false;
      } else {
        quickImportBusy = false;
      }
    }
  }

  async function deleteQuickExternalLink(linkId) {
    const projectId = Number(state.selectedProject?.id || activeProjectId || 0);
    const numericId = Number(linkId || 0);
    if (!projectId || !numericId || deletingExternalLinkId) return;

    const reqScope = currentScope();
    deletingExternalLinkId = numericId;
    renderBacklinksSection();

    try {
      const res = await apiFetch(`/api/v1/projects/${projectId}/publication-checks/external-links/${numericId}`, {
        method: "DELETE",
      });
      if (currentScope() !== reqScope) return;
      showStatus(byId("publicationBacklinksMessage"), res?.message || "已移除该公开链接。", "success");
      await loadProjectPublicationChecks(state.selectedProject);
    } catch (err) {
      if (currentScope() !== reqScope) return;
      showStatus(byId("publicationBacklinksMessage"), err?.message || "移除公开链接失败。", "error");
    } finally {
      if (currentScope() === reqScope) {
        deletingExternalLinkId = 0;
        renderBacklinksSection();
      } else {
        deletingExternalLinkId = 0;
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

    const quickForm = byId("publicationQuickImportForm");
    if (quickForm) {
      quickForm.addEventListener("submit", submitQuickImportForm);
    }

    const backlinksList = byId("publicationBacklinksList");
    if (backlinksList) {
      backlinksList.addEventListener("click", (e) => {
        const delBtn = e.target?.closest?.("[data-pc-delete-external-id]");
        if (!delBtn) return;
        const id = Number(delBtn.getAttribute("data-pc-delete-external-id") || 0);
        if (id > 0) {
          deleteQuickExternalLink(id);
        }
      });
    }

    const backlinksFilterEl = byId("publicationBacklinksFilter");
    if (backlinksFilterEl) {
      backlinksFilterEl.addEventListener("change", () => {
        renderBacklinksSection();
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

  if (typeof GEO.registerViewLoader === "function") {
    GEO.registerViewLoader("projects", () => {
      if (!state.selectedProject?.id) return null;
      return loadProjectPublicationChecks(state.selectedProject);
    });
  }

  GEO.loadProjectPublicationChecks = loadProjectPublicationChecks;
  GEO.loadProjectPublicationBacklinks = loadProjectPublicationBacklinks;
  GEO.submitQuickExternalLinks = submitQuickImportForm;
  GEO.deleteQuickExternalLink = deleteQuickExternalLink;
  GEO.runPublicationCheck = runPublicationCheck;
  GEO.createBriefFromPublicationCheck = createBriefFromCheck;

  bindEvents();
  if (state.selectedProject?.id) {
    loadProjectPublicationChecks(state.selectedProject);
  }
})();
