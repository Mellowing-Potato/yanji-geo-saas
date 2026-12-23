/* ============================================================================
   GEO 内容工作台 M1 · 原生文章 GEO 就绪度确定性体检面板（geo-article-readiness.js）
   独立挂载于内容库文章详情抽屉、历史版本列表、文章编辑器与 GEO-04 官网体检详情卡。
   ============================================================================ */
(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO || typeof GEO.api !== "function" || typeof GEO.escapeHtml !== "function") return;

  const { api, state, elements, escapeHtml } = GEO;
  const fmtNum = typeof GEO.formatNumber === "function"
    ? (n) => GEO.formatNumber(n)
    : (n) => String(n ?? 0);

  const EVIDENCE_KEYS = [
    "M1_query_aligned_h1",
    "M2_direct_answer_lead",
    "M3_key_facts_numbers",
    "M4_definition_scope",
    "M5_comparison_table",
    "M6_ordered_steps",
    "M7_attributed_quote",
    "M8_entity_fact_card",
  ];

  const DIMENSION_KEYS = [
    "topic_alignment",
    "understandability",
    "citability_extractability",
    "technical_compliance",
  ];

  let readinessReqSeq = 0;
  let previewReqSeq = 0;
  let activeArticleId = "";
  let activeProjectId = "";
  let activeCompareVersionId = "";
  let loadedSignature = "";
  let latestPayload = null;
  let internalDomMutating = false;
  let siteAuditReadinessProjectId = "";
  let resultReadinessReqSeq = 0;
  let latestResultReadinessPayload = null;

  function byId(id) {
    return document.getElementById(id);
  }

  function drawerBodyEl() {
    return elements?.clDrawerBody || byId("clDrawerBody");
  }

  function gradeTone(grade) {
    const g = String(grade || "D").toUpperCase();
    if (g === "A" || g === "B") return "success";
    if (g === "C") return "warning";
    return "danger";
  }

  function severityTone(severity) {
    const s = String(severity || "").toLowerCase();
    if (s === "high") return "danger";
    if (s === "medium") return "warning";
    return "neutral";
  }

  function severityLabel(severity) {
    const s = String(severity || "").toLowerCase();
    if (s === "high") return "高优";
    if (s === "medium") return "建议";
    return "提示";
  }

  function formatSigned(val, suffix = "") {
    const num = Number(val || 0);
    if (num > 0) return `+${num}${suffix}`;
    return `${num}${suffix}`;
  }

  function resetArticleReadinessState() {
    readinessReqSeq += 1;
    previewReqSeq += 1;
    activeArticleId = "";
    activeProjectId = "";
    activeCompareVersionId = "";
    loadedSignature = "";
    latestPayload = null;
  }

  function resetSiteAuditReadinessState() {
    siteAuditReadinessProjectId = "";
    const box = byId("siteAuditContentReadinessBox");
    if (box && typeof box.remove === "function") {
      box.remove();
    }
  }

  function ensureDrawerReadinessSection() {
    const body = drawerBodyEl();
    if (!body) return null;

    let sec = byId("clGeoReadinessSec");
    if (sec) return sec;

    // 仅在文章详情抽屉（含 #clArticlePreview 或 #clDistSec）注入，不污染技能偏好抽屉或编辑表单
    const previewEl = byId("clArticlePreview");
    const distEl = byId("clDistSec");
    if (!previewEl && !distEl) return null;

    if (typeof document.createElement !== "function") return null;
    internalDomMutating = true;
    try {
      sec = document.createElement("div");
      sec.id = "clGeoReadinessSec";
      sec.className = "cl2-sec geo-readiness-sec";
      if (distEl && distEl.parentNode === body && typeof body.insertBefore === "function") {
        body.insertBefore(sec, distEl);
      } else if (typeof body.appendChild === "function") {
        body.appendChild(sec);
      }
    } finally {
      internalDomMutating = false;
    }
    return sec;
  }

  function buildPlainDiagnosticSummary(payload) {
    const readiness = payload?.readiness || {};
    const paragraphs = readiness.paragraphs || {};
    const eb = readiness.evidence_blocks || {};
    const fact = payload?.fact_card_consistency || null;
    const lines = [
      `文章 GEO 就绪度体检摘要（#${payload?.article_id ?? "预览"} · v${payload?.version ?? 1}）`,
      `综合得分：${readiness.overall_score ?? 0}/100（等级 ${readiness.grade || "D"}，硬封顶上限 ${readiness.readiness_cap ?? 100} 分，0 模型调用）`,
      `段落直接作答就绪率：${paragraphs.direct_ready_rate_pct ?? 0}%（${paragraphs.direct_ready_count ?? 0}/${paragraphs.total_count ?? 0} 段）`,
      `8 大证据块完成度：${eb.completed_count ?? 0}/${eb.total_count ?? 8}`,
    ];

    if (fact && typeof fact === "object") {
      lines.push(`品牌事实卡核查：已核对 ${fact.active_cards_checked_count ?? 0} 卡，检出 ${fact.conflict_count ?? 0} 项冲突`);
    }

    const cmp = payload?.version_comparison;
    if (cmp && cmp.delta) {
      lines.push(
        `对比历史版本 v${cmp.compared_version?.version ?? ""}：总分 ${formatSigned(cmp.delta.overall_score)}，就绪率 ${formatSigned(cmp.delta.direct_ready_rate_pct, "%")}，已解决问题 ${cmp.delta.issues_resolved_count ?? 0} 项`
      );
    }

    const issues = Array.isArray(readiness.issues) ? readiness.issues : [];
    if (issues.length > 0) {
      lines.push("优先优化建议：");
      issues.slice(0, 5).forEach((item, idx) => {
        lines.push(`${idx + 1}. [${severityLabel(item.severity)}] ${item.message || ""}`);
      });
    }

    return lines.join("\n");
  }

  function showCopyStatus(statusEl, message, tone, fallbackText = "") {
    if (!statusEl) return;
    internalDomMutating = true;
    try {
      if (!message) {
        statusEl.hidden = true;
        statusEl.className = "geo-readiness-status";
        statusEl.innerHTML = "";
        return;
      }
      statusEl.hidden = false;
      statusEl.className = `geo-readiness-status${tone === "success" ? " is-success" : (tone === "danger" ? " is-danger" : "")}`;
      const fallbackHtml = fallbackText
        ? `<textarea class="geo-readiness-fallback-copy" rows="4" readonly>${escapeHtml(fallbackText)}</textarea>`
        : "";
      statusEl.innerHTML = `<div>${escapeHtml(message)}</div>${fallbackHtml}`;
    } finally {
      internalDomMutating = false;
    }
  }

  async function copyReadinessSummarySafely(payloadOverride = null, statusId = "clGeoReadinessCopyStatus") {
    const targetPayload = payloadOverride || latestPayload;
    const statusEl = byId(statusId);
    const summaryText = buildPlainDiagnosticSummary(targetPayload);

    const clipboard = globalThis.navigator?.clipboard;
    if (!summaryText || typeof clipboard?.writeText !== "function") {
      showCopyStatus(
        statusEl,
        "当前环境不支持自动写入剪贴板，请手动选中下方体检摘要复制。",
        "danger",
        summaryText,
      );
      return false;
    }

    try {
      await clipboard.writeText(summaryText);
      showCopyStatus(statusEl, "已复制 GEO 就绪度体检摘要。", "success");
      return true;
    } catch {
      showCopyStatus(
        statusEl,
        "写入剪贴板失败或被浏览器拒绝，请手动选中下方体检摘要复制。",
        "danger",
        summaryText,
      );
      return false;
    }
  }

  function renderReadinessMarkup(payload, options = {}) {
    const readiness = payload?.readiness || {};
    const dims = readiness.dimensions || {};
    const paragraphs = readiness.paragraphs || {};
    const eb = readiness.evidence_blocks || {};
    const issues = Array.isArray(readiness.issues) ? readiness.issues : [];
    const fact = payload?.fact_card_consistency && typeof payload.fact_card_consistency === "object"
      ? payload.fact_card_consistency
      : null;
    const cmp = payload?.version_comparison && typeof payload.version_comparison === "object"
      ? payload.version_comparison
      : null;

    const score = Number(readiness.overall_score ?? 0);
    const grade = String(readiness.grade || "D");
    const cap = Number(readiness.readiness_cap ?? 100);
    const capApplied = Boolean(readiness.cap_applied);
    const directRate = Number(paragraphs.direct_ready_rate_pct ?? 0);
    const directCount = Number(paragraphs.direct_ready_count ?? 0);
    const totalParas = Number(paragraphs.total_count ?? 0);
    const completedBlocks = Number(eb.completed_count ?? 0);
    const totalBlocks = Number(eb.total_count ?? 8);

    let factKpiVal = "未绑定项目";
    let factKpiSub = "纯文本确定性核查";
    let factAlertHtml = "";

    if (fact) {
      const checked = Number(fact.active_cards_checked_count ?? 0);
      const conflicts = Number(fact.conflict_count ?? 0);
      const highCount = Number(fact.high_severity_count ?? 0);
      const findings = Array.isArray(fact.findings) ? fact.findings : [];

      if (fact.status === "no_active_fact_cards") {
        factKpiVal = "0 生效卡";
        factKpiSub = "审批品牌事实卡后自动联动";
      } else if (conflicts === 0) {
        factKpiVal = "0 冲突";
        factKpiSub = `已核对 ${fmtNum(checked)} 张生效事实卡`;
      } else {
        factKpiVal = `${fmtNum(conflicts)} 项冲突`;
        factKpiSub = `高风险 ${fmtNum(highCount)} 项 · 已核 ${fmtNum(checked)} 卡`;
      }

      if (findings.length > 0) {
        const alertCls = highCount > 0 ? "md-alert" : "md-alert md-alert--warning";
        factAlertHtml = `<div class="${alertCls}"><div class="md-alert-body">`
          + `<b>检出品牌事实卡口径不一致（GEO-05 确定性核查）</b>`
          + `<ul class="geo-readiness-issues">${findings.map((f) => (
            `<li class="geo-readiness-issue">`
            + `<span class="md-badge md-badge--${severityTone(f.severity)}">${escapeHtml(severityLabel(f.severity))}</span>`
            + `<span><strong>${escapeHtml(f.expected_fact || "")}</strong>：${escapeHtml(f.message || "")}`
            + `${f.observed_snippet ? ` <code>${escapeHtml(f.observed_snippet)}</code>` : ""}</span></li>`
          )).join("")}</ul></div></div>`;
      }
    }

    let deltaHtml = "";
    if (cmp && cmp.delta) {
      const d = cmp.delta;
      const verNum = cmp.compared_version?.version ?? cmp.compared_version?.id ?? "";
      deltaHtml = `<div class="geo-readiness-delta-box" id="clGeoVersionDeltaBox">`
        + `<div class="geo-readiness-delta-head">`
        + `<strong>版本前后对比：历史 v${escapeHtml(String(verNum))} → 当前 v${escapeHtml(String(payload?.version ?? ""))}</strong>`
        + `<button class="md-btn md-btn--secondary md-btn--sm" type="button" data-geo-action="clear-version-compare">退出版本对比</button>`
        + `</div>`
        + `<div class="geo-readiness-delta-metrics">`
        + `<span>总分变化：<strong>${escapeHtml(formatSigned(d.overall_score, " 分"))}</strong>（${escapeHtml(String(d.grade_before || "D"))} → ${escapeHtml(String(d.grade_after || grade))}）</span>`
        + `<span>段落直答率：<strong>${escapeHtml(formatSigned(d.direct_ready_rate_pct, "%"))}</strong></span>`
        + `<span>证据块净增：<strong>${escapeHtml(formatSigned(d.evidence_blocks?.completed_count_delta ?? 0, " 块"))}</strong></span>`
        + `<span>已修复问题：<strong>${escapeHtml(fmtNum(d.issues_resolved_count ?? 0))} 项</strong></span>`
        + `</div></div>`;
    }

    const dimsHtml = DIMENSION_KEYS.map((key) => {
      const dim = dims[key] || {};
      const dimScore = Math.max(0, Math.min(100, Number(dim.score ?? 0)));
      const weightPct = Math.round(Number(dim.weight ?? 0) * 100);
      return `<div class="geo-readiness-dim">`
        + `<div class="geo-readiness-dim-top">`
        + `<span>${escapeHtml(dim.label || key)}（${escapeHtml(String(weightPct))}%）</span>`
        + `<strong>${escapeHtml(String(dimScore))}</strong>`
        + `</div>`
        + `<progress class="geo-readiness-progress" max="100" value="${escapeHtml(String(dimScore))}"></progress>`
        + `</div>`;
    }).join("");

    const blocksHtml = EVIDENCE_KEYS.map((key) => {
      const blk = eb[key] || {};
      const present = Boolean(blk.present);
      return `<div class="geo-readiness-block${present ? " is-ready" : ""}">`
        + `<div class="geo-readiness-block-head">`
        + `<span>${escapeHtml(blk.label || key)}</span>`
        + `<span class="md-badge md-badge--${present ? "success" : "neutral"}">${present ? "已就绪" : "待补齐"}</span>`
        + `</div>`
        + `<div class="geo-readiness-block-detail">${escapeHtml(blk.detail || "")}</div>`
        + `</div>`;
    }).join("");

    const issuesHtml = issues.length === 0
      ? `<p class="cl2-hint">未检出明显结构或可引用性短板。</p>`
      : `<ul class="geo-readiness-issues">${issues.slice(0, 8).map((item) => (
        `<li class="geo-readiness-issue">`
        + `<span class="md-badge md-badge--${severityTone(item.severity)}">${escapeHtml(severityLabel(item.severity))}</span>`
        + `<span>${escapeHtml(item.message || "")}`
        + `${Array.isArray(item.evidence) && item.evidence.length > 0 ? ` <code>${escapeHtml(item.evidence.slice(0, 3).join(" / "))}</code>` : ""}</span>`
        + `</li>`
      )).join("")}</ul>`;

    const isPreview = Boolean(options.isPreview);
    const statusId = options.statusId || "clGeoReadinessCopyStatus";
    const headingText = isPreview ? "当前编辑稿 GEO 就绪度预览" : "GEO 就绪度确定性体检";
    const copyButtonHtml = isPreview
      ? ""
      : `<button class="md-btn md-btn--secondary md-btn--sm" type="button" data-geo-action="copy-readiness-summary">复制诊断摘要</button>`;

    return `<div class="geo-readiness-head">`
      + `<h4>${escapeHtml(headingText)}</h4>`
      + `<div class="geo-readiness-badges">`
      + `<span class="md-badge md-badge--${gradeTone(grade)}">${escapeHtml(grade)} 级 · ${escapeHtml(String(score))} / 100</span>`
      + `<span class="md-badge md-badge--neutral">0 模型调用</span>`
      + copyButtonHtml
      + `</div></div>`
      + (isPreview ? "" : `<div class="geo-readiness-status" id="${escapeHtml(statusId)}" hidden></div>`)
      + deltaHtml
      + `<div class="geo-readiness-kpis">`
      + `<div class="geo-readiness-kpi"><span class="geo-readiness-kpi-label">综合就绪分</span><span class="geo-readiness-kpi-val">${escapeHtml(String(score))} / 100</span><span class="geo-readiness-kpi-sub">${capApplied ? `受段落直答率硬封顶 ${escapeHtml(String(cap))} 分` : `封顶上限 ${escapeHtml(String(cap))} 分`}</span></div>`
      + `<div class="geo-readiness-kpi"><span class="geo-readiness-kpi-label">段落直接作答就绪率</span><span class="geo-readiness-kpi-val">${escapeHtml(String(directRate))}%</span><span class="geo-readiness-kpi-sub">${escapeHtml(fmtNum(directCount))} / ${escapeHtml(fmtNum(totalParas))} 段可直接抽取</span></div>`
      + `<div class="geo-readiness-kpi"><span class="geo-readiness-kpi-label">8 大证据块</span><span class="geo-readiness-kpi-val">${escapeHtml(fmtNum(completedBlocks))} / ${escapeHtml(fmtNum(totalBlocks))}</span><span class="geo-readiness-kpi-sub">FAQ 占比 ${escapeHtml(String(readiness.metrics?.faq_ratio_pct ?? 0))}%</span></div>`
      + `<div class="geo-readiness-kpi"><span class="geo-readiness-kpi-label">品牌事实卡一致性</span><span class="geo-readiness-kpi-val">${escapeHtml(factKpiVal)}</span><span class="geo-readiness-kpi-sub">${escapeHtml(factKpiSub)}</span></div>`
      + `</div>`
      + factAlertHtml
      + `<div class="geo-readiness-dims">${dimsHtml}</div>`
      + `<div class="geo-readiness-blocks">${blocksHtml}</div>`
      + issuesHtml;
  }

  function enhanceDrawerVersionRows() {
    const verSec = byId("clVerSec");
    if (!verSec || typeof verSec.querySelectorAll !== "function") return;
    const restoreButtons = verSec.querySelectorAll("[data-cl-restore-version]");
    if (!restoreButtons || !restoreButtons.length) return;

    internalDomMutating = true;
    try {
      restoreButtons.forEach((restoreBtn) => {
        const versionId = String(restoreBtn.dataset?.clRestoreVersion || "");
        if (!versionId) return;
        const parent = restoreBtn.parentNode;
        if (!parent || typeof parent.querySelector !== "function") return;

        let cmpBtn = parent.querySelector(`[data-geo-compare-version="${versionId}"]`);
        if (!cmpBtn && typeof document.createElement === "function") {
          parent.classList?.add?.("geo-ver-actions");
          cmpBtn = document.createElement("button");
          cmpBtn.type = "button";
          cmpBtn.className = "md-btn md-btn--secondary md-btn--sm";
          cmpBtn.dataset.geoCompareVersion = versionId;
          if (typeof parent.insertBefore === "function") {
            parent.insertBefore(cmpBtn, restoreBtn);
          } else if (typeof parent.appendChild === "function") {
            parent.appendChild(cmpBtn);
          }
        }
        if (cmpBtn) {
          const isActive = activeCompareVersionId === versionId;
          const nextLabel = isActive ? "退出对比" : "对比就绪度";
          const nextPressed = String(isActive);
          if (cmpBtn.textContent !== nextLabel) {
            cmpBtn.textContent = nextLabel;
          }
          if (typeof cmpBtn.getAttribute !== "function" || cmpBtn.getAttribute("aria-pressed") !== nextPressed) {
            cmpBtn.setAttribute?.("aria-pressed", nextPressed);
          }
        }
      });
    } finally {
      internalDomMutating = false;
    }
  }

  function enhanceDrawerEditorForm() {
    const form = byId("clArticleEditForm");
    if (!form || byId("clEditorGeoPreviewSec")) return;
    if (typeof document.createElement !== "function" || typeof form.appendChild !== "function") return;

    internalDomMutating = true;
    try {
      const wrap = document.createElement("div");
      wrap.id = "clEditorGeoPreviewSec";
      wrap.className = "span-2 geo-readiness-editor-bar";
      wrap.innerHTML = `<div class="geo-readiness-editor-actions">`
        + `<span class="cl2-hint">保存前可实时执行确定性 GEO 体检与品牌事实卡冲突扫描（0 模型调用）。</span>`
        + `<button class="md-btn md-btn--secondary md-btn--sm" type="button" data-geo-action="preview-editor-readiness">预览 GEO 就绪度</button>`
        + `</div>`
        + `<div id="clEditorGeoPreviewOutput" hidden></div>`;
      form.appendChild(wrap);
    } finally {
      internalDomMutating = false;
    }
  }

  async function loadArticleGeoReadiness(article, compareVersionId = "") {
    if (!article || !article.id) return null;

    const targetArticleId = String(article.id);
    const targetProjectId = String(article.project_id ?? state.selectedProject?.id ?? "");
    const compareId = compareVersionId ? String(compareVersionId) : "";

    const seq = ++readinessReqSeq;
    activeArticleId = targetArticleId;
    activeProjectId = targetProjectId;
    activeCompareVersionId = compareId;
    loadedSignature = `${targetArticleId}:${article.version ?? ""}:${compareId}`;

    enhanceDrawerVersionRows();

    const sec = ensureDrawerReadinessSection();
    if (sec) {
      internalDomMutating = true;
      try {
        sec.innerHTML = `<div class="geo-readiness-head"><h4>GEO 就绪度确定性体检</h4>`
          + `<span class="md-badge md-badge--neutral">0 模型调用</span></div>`
          + `<p class="cl2-hint">正在执行确定性 GEO 就绪度与品牌事实卡核查…</p>`;
      } finally {
        internalDomMutating = false;
      }
    }

    const qs = compareId ? `?compare_version_id=${encodeURIComponent(compareId)}` : "";
    try {
      const res = await api(`/api/v1/articles/${encodeURIComponent(targetArticleId)}/geo-readiness${qs}`);
      const currentDrawerId = String(state.clDrawerArticle?.id ?? "");
      const currentProjectId = String(state.clDrawerArticle?.project_id ?? state.selectedProject?.id ?? "");

      if (
        seq !== readinessReqSeq
        || (currentDrawerId && currentDrawerId !== targetArticleId)
        || (targetProjectId && currentProjectId && currentProjectId !== targetProjectId)
      ) {
        return null;
      }

      latestPayload = res;
      const targetSec = ensureDrawerReadinessSection() || sec;
      if (targetSec && targetSec.isConnected !== false) {
        internalDomMutating = true;
        try {
          targetSec.innerHTML = renderReadinessMarkup(res);
        } finally {
          internalDomMutating = false;
        }
      }
      enhanceDrawerVersionRows();
      return res;
    } catch (error) {
      const currentDrawerId = String(state.clDrawerArticle?.id ?? "");
      if (seq !== readinessReqSeq || (currentDrawerId && currentDrawerId !== targetArticleId)) {
        return null;
      }
      const targetSec = ensureDrawerReadinessSection() || sec;
      if (targetSec && targetSec.isConnected !== false) {
        internalDomMutating = true;
        try {
          targetSec.innerHTML = `<div class="geo-readiness-head"><h4>GEO 就绪度确定性体检</h4></div>`
            + `<p class="cl2-hint">体检加载失败：${escapeHtml(error?.message || "请稍后重试")}</p>`;
        } finally {
          internalDomMutating = false;
        }
      }
      return null;
    }
  }

  async function previewArticleGeoReadiness(inputOverride = null) {
    const form = byId("clArticleEditForm");
    const outputEl = byId("clEditorGeoPreviewOutput");

    let payload = inputOverride;
    if (!payload && form) {
      const titleInput = form.querySelector?.('[name="title"]');
      const bodyInput = form.querySelector?.('[name="body_markdown"]');
      const seoTitleInput = form.querySelector?.('[name="seo_title"]');
      const seoDescInput = form.querySelector?.('[name="seo_description"]');
      const canonicalInput = form.querySelector?.('[name="canonical_url"]');
      const currentArticle = state.clDrawerArticle || {};
      const currentSeo = currentArticle.seo && typeof currentArticle.seo === "object"
        ? currentArticle.seo
        : {};
      const resolvedSeoTitle = String(
        seoTitleInput?.value ?? currentArticle.seo_title ?? currentSeo.title ?? ""
      ).trim();
      const resolvedSeoDesc = String(
        seoDescInput?.value ?? currentArticle.seo_description ?? currentSeo.description ?? ""
      ).trim();
      const resolvedCanonical = String(
        canonicalInput?.value ?? currentArticle.canonical_url ?? currentSeo.canonical_url ?? ""
      ).trim();

      payload = {
        project_id: currentArticle.project_id || state.selectedProject?.id || undefined,
        title: String(titleInput?.value ?? currentArticle.title ?? "").trim(),
        body_markdown: String(bodyInput?.value ?? ""),
        ...(resolvedSeoTitle ? { seo_title: resolvedSeoTitle } : {}),
        ...(resolvedSeoDesc ? { seo_description: resolvedSeoDesc } : {}),
        ...(resolvedCanonical ? { canonical_url: resolvedCanonical } : {}),
      };
    }

    if (!payload || !String(payload.body_markdown || "").trim()) {
      if (outputEl) {
        internalDomMutating = true;
        try {
          outputEl.hidden = false;
          outputEl.innerHTML = `<p class="cl2-hint">请先输入正文内容后再预览 GEO 就绪度。</p>`;
        } finally {
          internalDomMutating = false;
        }
      }
      return null;
    }

    const seq = ++previewReqSeq;
    const expectedArticleId = String(state.clDrawerArticle?.id ?? "");
    const expectedProjectId = String(payload.project_id ?? state.selectedProject?.id ?? "");

    if (outputEl) {
      internalDomMutating = true;
      try {
        outputEl.hidden = false;
        outputEl.innerHTML = `<p class="cl2-hint">正在预览确定性 GEO 就绪度（0 模型调用）…</p>`;
      } finally {
        internalDomMutating = false;
      }
    }

    try {
      const res = await api("/api/v1/articles/geo-readiness/preview", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });

      const currentArticleId = String(state.clDrawerArticle?.id ?? "");
      const currentProjectId = String(state.clDrawerArticle?.project_id ?? state.selectedProject?.id ?? "");
      if (
        seq !== previewReqSeq
        || (expectedArticleId && currentArticleId && currentArticleId !== expectedArticleId)
        || (expectedProjectId && currentProjectId && currentProjectId !== expectedProjectId)
      ) {
        return null;
      }

      if (outputEl && outputEl.isConnected !== false) {
        internalDomMutating = true;
        try {
          outputEl.hidden = false;
          outputEl.innerHTML = renderReadinessMarkup(res, { isPreview: true });
        } finally {
          internalDomMutating = false;
        }
      }
      return res;
    } catch (error) {
      if (seq !== previewReqSeq) return null;
      if (outputEl && outputEl.isConnected !== false) {
        internalDomMutating = true;
        try {
          outputEl.hidden = false;
          outputEl.innerHTML = `<p class="cl2-hint">预览失败：${escapeHtml(error?.message || "请核对正文后重试")}</p>`;
        } finally {
          internalDomMutating = false;
        }
      }
      return null;
    }
  }

  function renderSiteAuditContentReadiness(audit) {
    const findingsEl = byId("siteAuditJsonLdFindings");
    if (!findingsEl) return;

    const existingBox = byId("siteAuditContentReadinessBox");
    if (existingBox && typeof existingBox.remove === "function") {
      existingBox.remove();
    }

    const cr = audit?.json_ld_diagnosis?.content_readiness;
    if (!cr || typeof cr !== "object" || cr.status !== "evaluated") {
      siteAuditReadinessProjectId = "";
      return;
    }

    siteAuditReadinessProjectId = String(audit?.project_id ?? state.selectedProject?.id ?? "");

    const score = Number(cr.overall_score ?? 0);
    const grade = String(cr.grade || "D");
    const cap = Number(cr.readiness_cap ?? 100);
    const directRate = Number(cr.paragraphs?.direct_ready_rate_pct ?? 0);
    const completedBlocks = Number(cr.evidence_blocks?.completed_count ?? 0);
    const totalBlocks = Number(cr.evidence_blocks?.total_count ?? 8);
    const dims = cr.dimensions || {};
    const topIssues = Array.isArray(cr.top_issues) ? cr.top_issues : [];

    const summaryLine = `四维分值：主题对齐 ${dims.topic_alignment?.score ?? 0} · 可理解度 ${dims.understandability?.score ?? 0} · 可引用与抽取度 ${dims.citability_extractability?.score ?? 0}（封顶 ${cap}） · 技术规范 ${dims.technical_compliance?.score ?? 0}`;
    const issuesListHtml = topIssues.length === 0
      ? `<p class="sa-hint">页面正文段落直答就绪率 ${escapeHtml(String(directRate))}%，已完成 ${escapeHtml(fmtNum(completedBlocks))}/${escapeHtml(fmtNum(totalBlocks))} 个证据块，未检出明显抽取短板。</p>`
      : `<ul class="sa-finding-list">${topIssues.slice(0, 5).map((item) => (
        `<li><strong>[${escapeHtml(severityLabel(item.severity))}]</strong> ${escapeHtml(item.message || "")}</li>`
      )).join("")}</ul>`;

    const markup = `<div class="sa-tier-head">`
      + `<h4>页面内容 GEO 可抽取度体检（零模型费 · 8 证据块 ${escapeHtml(fmtNum(completedBlocks))}/${escapeHtml(fmtNum(totalBlocks))}）</h4>`
      + `<span class="md-badge md-badge--${gradeTone(grade)}">${escapeHtml(grade)} 级 · ${escapeHtml(String(score))}/100 · 直答率 ${escapeHtml(String(directRate))}%</span>`
      + `</div>`
      + `<p class="sa-hint">${escapeHtml(summaryLine)}</p>`
      + issuesListHtml;

    if (typeof document.createElement === "function") {
      const box = document.createElement("div");
      box.id = "siteAuditContentReadinessBox";
      box.className = "sa-finding-group";
      box.innerHTML = markup;
      const stack = typeof findingsEl.querySelector === "function"
        ? findingsEl.querySelector(".sa-findings-stack")
        : null;
      const host = stack || findingsEl;
      if (typeof host.appendChild === "function") {
        host.appendChild(box);
        return;
      }
    }

    findingsEl.innerHTML += `<div class="sa-finding-group" id="siteAuditContentReadinessBox">${markup}</div>`;
  }

  function isDrawerLoadingOrClosed() {
    const mask = elements?.clDrawerMask || byId("clDrawerMask");
    if (mask && mask.hidden) return true;
    const body = drawerBodyEl();
    if (!body) return false;
    if (typeof body.querySelector === "function" && body.querySelector(".cl2-loading")) {
      return true;
    }
    return String(body.innerHTML || "").includes("cl2-loading");
  }

  function syncDrawerEnhancements() {
    if (internalDomMutating) return;

    if (isDrawerLoadingOrClosed()) {
      activeCompareVersionId = "";
      loadedSignature = "";
      return;
    }

    enhanceDrawerEditorForm();
    enhanceDrawerVersionRows();

    const article = state.clDrawerArticle;
    const previewEl = byId("clArticlePreview");
    if (!article || !article.id || !previewEl) {
      if (!article || !article.id) {
        activeCompareVersionId = "";
        loadedSignature = "";
      }
      return;
    }

    const articleChanged = String(article.id) !== activeArticleId;
    const compareId = articleChanged ? "" : activeCompareVersionId;
    const sig = `${article.id}:${article.version ?? ""}:${compareId}`;

    if (sig !== loadedSignature || !byId("clGeoReadinessSec")) {
      void loadArticleGeoReadiness(article, compareId);
    }
  }

  function handleDrawerClick(event) {
    const target = event?.target;
    if (!target || typeof target.closest !== "function") return;

    const cmpBtn = target.closest("[data-geo-compare-version]");
    if (cmpBtn) {
      const vid = String(cmpBtn.dataset?.geoCompareVersion || "");
      const article = state.clDrawerArticle;
      if (!article || !article.id || !vid) return;
      const nextCompare = activeCompareVersionId === vid ? "" : vid;
      void loadArticleGeoReadiness(article, nextCompare);
      return;
    }

    const actionBtn = target.closest("[data-geo-action]");
    if (!actionBtn) return;
    const action = actionBtn.dataset?.geoAction;
    if (action === "clear-version-compare" && state.clDrawerArticle?.id) {
      void loadArticleGeoReadiness(state.clDrawerArticle, "");
    } else if (action === "copy-readiness-summary") {
      void copyReadinessSummarySafely();
    } else if (action === "preview-editor-readiness") {
      void previewArticleGeoReadiness();
    }
  }

  const baseOpenDrawer = GEO.clOpenDrawer;
  if (typeof baseOpenDrawer === "function") {
    GEO.clOpenDrawer = async function wrappedGeoReadinessOpenDrawer(article, trigger) {
      if (String(article?.id ?? "") !== activeArticleId) {
        activeCompareVersionId = "";
        loadedSignature = "";
      }
      const res = await baseOpenDrawer.apply(this, arguments);
      syncDrawerEnhancements();
      return res;
    };
  }

  function resetResultReadinessSection() {
    resultReadinessReqSeq += 1;
    latestResultReadinessPayload = null;
    const sec = byId("resultGeoReadinessSec");
    if (sec) {
      sec.hidden = true;
      sec.innerHTML = "";
    }
  }

  function ensureResultReadinessSection() {
    let sec = byId("resultGeoReadinessSec");
    if (sec) return sec;
    const panel = byId("resultPanel");
    if (!panel || typeof document.createElement !== "function") return null;

    sec = document.createElement("section");
    sec.id = "resultGeoReadinessSec";
    sec.className = "cl2-sec geo-readiness-sec";
    sec.hidden = true;
    const anchor = byId("reportUseOptions");
    if (anchor && anchor.parentNode === panel && typeof panel.insertBefore === "function") {
      panel.insertBefore(sec, anchor);
    } else if (typeof panel.appendChild === "function") {
      panel.appendChild(sec);
    }
    sec.addEventListener?.("click", (event) => {
      const btn = event?.target?.closest?.('[data-geo-action="copy-readiness-summary"]');
      if (btn) {
        void copyReadinessSummarySafely(latestResultReadinessPayload, "resultGeoReadinessCopyStatus");
      }
    });
    return sec;
  }

  async function loadResultArticleGeoReadiness(article) {
    const targetArticleId = String(article?.id ?? "");
    const targetProjectId = String(article?.project_id ?? state.selectedProject?.id ?? "");
    if (!targetArticleId) {
      resetResultReadinessSection();
      return null;
    }

    const seq = ++resultReadinessReqSeq;
    latestResultReadinessPayload = null;
    const sec = ensureResultReadinessSection();
    if (sec) {
      sec.hidden = false;
      sec.innerHTML = `<div class="geo-readiness-head"><h4>GEO 就绪度确定性体检</h4>`
        + `<span class="md-badge md-badge--neutral">0 模型调用</span></div>`
        + `<p class="cl2-hint">正在执行确定性 GEO 就绪度与品牌事实卡核查…</p>`;
    }

    try {
      const res = await api(`/api/v1/articles/${encodeURIComponent(targetArticleId)}/geo-readiness`);
      const currentResultId = String(state.resultArticle?.id ?? "");
      const currentProjectId = String(state.resultArticle?.project_id ?? state.selectedProject?.id ?? "");
      if (
        seq !== resultReadinessReqSeq
        || (currentResultId && currentResultId !== targetArticleId)
        || (targetProjectId && currentProjectId && currentProjectId !== targetProjectId)
      ) {
        return null;
      }

      latestResultReadinessPayload = res;
      const mountSec = ensureResultReadinessSection() || sec;
      if (mountSec) {
        mountSec.hidden = false;
        mountSec.innerHTML = renderReadinessMarkup(res, { statusId: "resultGeoReadinessCopyStatus" });
      }
      return res;
    } catch (error) {
      const currentResultId = String(state.resultArticle?.id ?? "");
      if (seq !== resultReadinessReqSeq || (currentResultId && currentResultId !== targetArticleId)) {
        return null;
      }
      const mountSec = ensureResultReadinessSection() || sec;
      if (mountSec) {
        mountSec.hidden = false;
        mountSec.innerHTML = `<div class="geo-readiness-head"><h4>GEO 就绪度确定性体检</h4></div>`
          + `<p class="cl2-hint">体检加载失败：${escapeHtml(error?.message || "请稍后重试")}</p>`;
      }
      return null;
    }
  }

  const baseRenderResultPageLoaded = GEO.renderResultPageLoaded;
  if (typeof baseRenderResultPageLoaded === "function") {
    GEO.renderResultPageLoaded = function wrappedGeoReadinessResultPageLoaded(article) {
      const res = baseRenderResultPageLoaded.apply(this, arguments);
      if (article?.id && typeof GEO.clIsArticle === "function" && GEO.clIsArticle(article)) {
        void loadResultArticleGeoReadiness(article);
      } else {
        resetResultReadinessSection();
      }
      return res;
    };
  }

  const baseShowResultPageNotice = GEO.showResultPageNotice;
  if (typeof baseShowResultPageNotice === "function") {
    GEO.showResultPageNotice = function wrappedGeoReadinessShowResultPageNotice() {
      resetResultReadinessSection();
      return baseShowResultPageNotice.apply(this, arguments);
    };
  }

  const baseCloseDrawer = GEO.clCloseDrawer;
  if (typeof baseCloseDrawer === "function") {
    GEO.clCloseDrawer = function wrappedGeoReadinessCloseDrawer() {
      resetArticleReadinessState();
      return baseCloseDrawer.apply(this, arguments);
    };
  }

  if (typeof GEO.registerViewLoader === "function") {
    GEO.registerViewLoader("content-library", () => {
      resetArticleReadinessState();
      return Promise.resolve();
    });
    GEO.registerViewLoader("projects", () => {
      const currentPid = String(state.selectedProject?.id || "");
      if (!currentPid || currentPid !== siteAuditReadinessProjectId) {
        resetSiteAuditReadinessState();
      }
      return Promise.resolve();
    });
  }

  const drawerBody = drawerBodyEl();
  drawerBody?.addEventListener?.("click", handleDrawerClick);

  const drawerCloseBtn = elements?.clDrawerClose || byId("clDrawerClose");
  drawerCloseBtn?.addEventListener?.("click", () => {
    resetArticleReadinessState();
  });

  const drawerMask = elements?.clDrawerMask || byId("clDrawerMask");
  drawerMask?.addEventListener?.("click", (event) => {
    if (event?.target === drawerMask) {
      resetArticleReadinessState();
    }
  });

  document.addEventListener?.("keydown", (event) => {
    if (event?.key === "Escape") {
      resetArticleReadinessState();
    }
  });

  function isIgnoredDrawerMutationTarget(node) {
    let cur = node;
    while (cur) {
      if (
        cur.id === "clGeoReadinessSec"
        || cur.id === "clGeoPolishSec"
        || cur.id === "clGeoPublishMetaSec"
        || cur.id === "clEditorGeoPreviewSec"
        || cur.dataset?.geoCompareVersion
      ) {
        return true;
      }
      cur = cur.parentNode || null;
    }
    return false;
  }

  if (drawerBody && typeof MutationObserver === "function") {
    const observer = new MutationObserver((records) => {
      if (Array.isArray(records) && records.length > 0 && records.every((r) => isIgnoredDrawerMutationTarget(r?.target))) {
        return;
      }
      syncDrawerEnhancements();
    });
    observer.observe(drawerBody, { childList: true, subtree: true });
  }

  Object.assign(GEO, {
    loadArticleGeoReadiness,
    loadResultArticleGeoReadiness,
    resetResultReadinessSection,
    previewArticleGeoReadiness,
    renderSiteAuditContentReadiness,
    copyArticleReadinessSummary: copyReadinessSummarySafely,
    syncArticleReadinessDrawer: syncDrawerEnhancements,
  });
})();
