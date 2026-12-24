/* ============================================================================
   GEO-05：品牌事实卡与幻觉确定性核查工作区
   独立挂载于主工作台项目主页（#projectFactCardsSection），依赖 window.GEO。
   严守：零额外模型调用、在途防重放互斥锁、切项目/工作区/账号丢弃迟到响应、
         外链严格 http(s) 校验、Blob 接口缺失显式报失败绝不误报成功、零内联样式。
   ============================================================================ */
(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO) return;

  const { state, api } = GEO;
  const byId = (id) => document.getElementById(id);

  let activeScope = "";
  let activeProjectId = 0;
  let cardsRequestId = 0;
  let auditsRequestId = 0;
  let auditDetailRequestId = 0;
  let exportRequestId = 0;
  let draftGenerateRequestId = 0;
  let penetrationRequestId = 0;

  let cardSubmitBusy = false;
  let cardActionBusy = false;
  let auditRunBusy = false;
  let exportBusy = false;
  let conflictSaveBusy = false;
  let draftGenerateBusy = false;

  let factCardsPayload = null;
  let auditHistory = [];
  let selectedAuditRun = null;
  let penetrationPayload = null;

  function esc(value) {
    if (typeof GEO.escapeHtml === "function") {
      return GEO.escapeHtml(value ?? "");
    }
    return String(value ?? "")
      .replaceAll("&", "&amp;")
      .replaceAll("<", "&lt;")
      .replaceAll(">", "&gt;")
      .replaceAll('"', "&quot;")
      .replaceAll("'", "&#39;");
  }

  function safeHttpUrl(raw) {
    const text = String(raw ?? "").trim();
    if (!text || /[\u0000-\u001F\u007F\s]/.test(text)) return null;
    try {
      const parsed = new URL(text);
      if (parsed.protocol !== "http:" && parsed.protocol !== "https:") return null;
      if (!parsed.hostname || parsed.username || parsed.password) return null;
      return parsed.toString();
    } catch {
      return null;
    }
  }

  function renderSafeLink(rawUrl, label = "") {
    const safe = safeHttpUrl(rawUrl);
    if (!safe) {
      return `<span class="fc-hint">[非公开 http(s) 链接已拦截]</span>`;
    }
    const display = String(label || safe).trim() || safe;
    return `<a class="md-link" href="${esc(safe)}" target="_blank" rel="noopener noreferrer">${esc(display)}</a>`;
  }

  function showStatus(node, text, variant = "neutral") {
    if (!node) return;
    if (typeof GEO.setMessage === "function") {
      GEO.setMessage(node, text, variant);
      return;
    }
    node.textContent = String(text || "");
    if (node.dataset) {
      if (text) node.dataset.variant = variant;
      else delete node.dataset.variant;
    }
  }

  function errorText(error, fallback) {
    if (typeof GEO.validationMessage === "function") {
      return GEO.validationMessage(error) || fallback;
    }
    return error?.message || fallback;
  }

  function fmtDate(value) {
    if (!value) return "—";
    if (typeof GEO.formatDate === "function") {
      return GEO.formatDate(value);
    }
    return String(value);
  }

  function fmtNum(value) {
    if (typeof GEO.formatNumber === "function") {
      return GEO.formatNumber(Number(value || 0));
    }
    return String(Number(value || 0));
  }

  function cleanExcerpt(raw) {
    if (typeof GEO.formatExcerptPlainText === "function") {
      return GEO.formatExcerptPlainText(raw);
    }
    let s = String(raw ?? "");
    if (!s) return "";
    s = s.replace(/!\[([^\]]*)\]\([^)]+\)/g, "$1");
    s = s.replace(/\[([^\]]+)\]\([^)]+\)/g, "$1");
    s = s.replace(/(?:\|\s*:?-{2,}:?\s*)+\|?/g, " ");
    s = s.replace(/\|\s*\|/g, "；");
    s = s.replace(/^\s*\|+|\|+\s*$/gm, "");
    s = s.replace(/\s*\|\s*/g, " · ");
    s = s.replace(/(?:^|\s)(?:-{3,}|\*{3,}|_{3,})(?=\s|$)/g, " ");
    s = s.replace(/(?:^|\s)#{1,6}\s+/g, " ");
    s = s.replace(/(?:^|\n)\s*>\s?/g, " ");
    s = s.replace(/`([^`]+)`/g, "$1");
    s = s.replace(/~~([^~]+)~~/g, "$1");
    s = s.replace(/\*\*|__/g, "");
    s = s.replace(/(^|\s)\*([^*\s][^*]*?)\*(?=\s|$|[，。！？、：；,.!?;:])/g, "$1$2");
    s = s.replace(/\s+-\s+(?=\S)/g, " · ");
    s = s.replace(/(?:[；·]\s*){2,}/g, "；");
    s = s.replace(/^[；·\s]+|[·\s]+$/g, "");
    return s.replace(/\s{2,}/g, " ").trim();
  }

  const RULE_CODE_LABELS = {
    brand_not_mentioned: "未提及品牌",
    forbidden_claim_matched: "命中禁用误述",
    official_domain_mismatch: "官网域名不一致",
    official_domain_matched: "官网域名一致",
    official_website_unparseable: "官网地址格式待核实",
    official_website_not_mentioned: "未提及官网",
    numeric_topic_not_mentioned: "未提及数值主题",
    numeric_value_mismatch: "数值 / 价格不一致",
    numeric_value_matched: "数值 / 价格一致",
    ambiguous_numeric_claim: "数值表述待核实",
    qualification_conflict: "资质声明冲突",
    qualification_expiry_mismatch: "资质有效期不一致",
    qualification_matched: "资质表述一致",
    qualification_needs_review: "资质表述待核实",
    qualification_not_mentioned: "未提及资质",
    fact_value_matched: "事实表述一致",
    semantic_review_recommended: "建议人工语义复核",
    fact_not_mentioned: "未提及该事实",
  };

  const HUMAN_STATUS_LABELS = {
    pending_review: "待人工确认",
    confirmed_hallucination: "已确认为幻觉",
    false_positive: "规则误报/非冲突",
    fact_outdated: "事实卡待更新",
    resolved: "已安排页面纠偏",
  };

  const DOC_STATUS_LABELS = {
    ready: "已就绪",
    indexed: "已入库",
    completed: "已完成",
    processing: "处理中",
    pending: "排队中",
    failed: "失败",
  };

  function ruleCodeLabel(code) {
    const key = String(code || "");
    return RULE_CODE_LABELS[key] || key || "规则核查";
  }

  function humanStatusLabel(status, fallbackLabel) {
    if (fallbackLabel) return String(fallbackLabel);
    const key = String(status || "pending_review");
    return HUMAN_STATUS_LABELS[key] || key;
  }

  function docStatusLabel(status) {
    const key = String(status || "");
    return DOC_STATUS_LABELS[key] || key;
  }

  function currentScope(projectOverride = null) {
    const tenantId = Number(state.tenant?.id || state.user?.tenant_id || 0);
    const userId = Number(state.user?.id || 0);
    const projectId = Number(projectOverride?.id || state.selectedProject?.id || 0);
    return `${tenantId}:${userId}:${projectId}`;
  }

  function isStaleScope(scope, reqId, latestReqId) {
    return scope !== currentScope() || reqId !== latestReqId;
  }

  const READY_DOC_STATUSES = new Set(["ready", "indexed", "completed"]);

  function readyKnowledgeDocuments() {
    const docs = Array.isArray(factCardsPayload?.knowledge_documents) ? factCardsPayload.knowledge_documents : [];
    return docs.filter((doc) => READY_DOC_STATUSES.has(String(doc?.status || "")));
  }

  function setBusyState() {
    const noProject = activeProjectId <= 0;
    const submitBtn = byId("factCardSubmitButton");
    const runBtn = byId("factAuditRunButton");
    const exportJsonBtn = byId("factCardsExportJsonButton");
    const exportMdBtn = byId("factCardsExportMdButton");
    const reloadBtn = byId("factCardsReloadButton");
    const aiGenBtn = byId("factCardAiGenerateButton");
    const penetrationReloadBtn = byId("factPenetrationReloadButton");

    if (submitBtn) submitBtn.disabled = noProject || cardSubmitBusy;
    if (runBtn) runBtn.disabled = noProject || auditRunBusy;
    if (exportJsonBtn) exportJsonBtn.disabled = noProject || exportBusy;
    if (exportMdBtn) exportMdBtn.disabled = noProject || exportBusy;
    if (reloadBtn) reloadBtn.disabled = noProject;
    if (aiGenBtn) aiGenBtn.disabled = noProject || draftGenerateBusy || readyKnowledgeDocuments().length === 0;
    if (penetrationReloadBtn) penetrationReloadBtn.disabled = noProject;
  }

  function resetCardForm() {
    const editId = byId("factCardEditingId");
    if (editId) editId.value = "";
    const cancelBtn = byId("factCardCancelEditButton");
    if (cancelBtn) cancelBtn.hidden = true;
    const submitBtn = byId("factCardSubmitButton");
    if (submitBtn) submitBtn.textContent = "保存事实卡草稿";
    const typeSel = byId("factCardTypeSelect");
    if (typeSel) typeSel.value = "official_website";
    const subjectInput = byId("factCardSubjectInput");
    if (subjectInput) subjectInput.value = factCardsPayload?.project?.brand_name || state.selectedProject?.brand_name || "";
    const predInput = byId("factCardPredicateInput");
    if (predInput) predInput.value = "";
    const valInput = byId("factCardValueInput");
    if (valInput) valInput.value = "";
    const numInput = byId("factCardNumericInput");
    if (numInput) numInput.value = "";
    const unitInput = byId("factCardUnitInput");
    if (unitInput) unitInput.value = "";
    const tierSel = byId("factCardEvidenceTierSelect");
    if (tierSel) tierSel.value = "self_reported";
    const urlInput = byId("factCardEvidenceUrlInput");
    if (urlInput) urlInput.value = "";
    const docSel = byId("factCardEvidenceDocSelect");
    if (docSel) docSel.value = "";
    const effInput = byId("factCardEffectiveFromInput");
    if (effInput) effInput.value = "";
    const expInput = byId("factCardExpiresAtInput");
    if (expInput) expInput.value = "";
    const localeInput = byId("factCardLocaleInput");
    if (localeInput) localeInput.value = "zh-CN";
    const aliasesInput = byId("factCardAliasesInput");
    if (aliasesInput) aliasesInput.value = "";
    const forbiddenInput = byId("factCardForbiddenClaimsInput");
    if (forbiddenInput) forbiddenInput.value = "";
    const excerptInput = byId("factCardExcerptInput");
    if (excerptInput) excerptInput.value = "";
    const pubCheck = byId("factCardPublicExportCheck");
    if (pubCheck) pubCheck.checked = false;
  }

  function populateCardFormForEdit(card) {
    if (!card) return;
    const editId = byId("factCardEditingId");
    if (editId) editId.value = String(card.id);
    const cancelBtn = byId("factCardCancelEditButton");
    if (cancelBtn) cancelBtn.hidden = false;
    const submitBtn = byId("factCardSubmitButton");
    if (submitBtn) submitBtn.textContent = `保存修改（当前 v${Number(card.version_number || 1)}）`;

    const setVal = (id, val) => {
      const node = byId(id);
      if (node) node.value = val ?? "";
    };
    setVal("factCardTypeSelect", card.fact_type || "custom");
    setVal("factCardSubjectInput", card.subject || "");
    setVal("factCardPredicateInput", card.predicate || "");
    setVal("factCardValueInput", card.fact_value || "");
    setVal("factCardNumericInput", card.numeric_value ?? "");
    setVal("factCardUnitInput", card.unit || "");
    setVal("factCardEvidenceTierSelect", card.evidence_tier || "none");
    setVal("factCardEvidenceUrlInput", card.evidence_url || "");
    setVal("factCardEvidenceDocSelect", card.evidence_document_id ? String(card.evidence_document_id) : "");
    setVal("factCardEffectiveFromInput", card.effective_from || "");
    setVal("factCardExpiresAtInput", card.expires_at || "");
    setVal("factCardLocaleInput", card.locale || "zh-CN");
    setVal("factCardAliasesInput", Array.isArray(card.aliases) ? card.aliases.join("\n") : "");
    setVal("factCardForbiddenClaimsInput", Array.isArray(card.forbidden_claims) ? card.forbidden_claims.join("\n") : "");
    setVal("factCardExcerptInput", card.evidence_excerpt || "");
    const pubCheck = byId("factCardPublicExportCheck");
    if (pubCheck) pubCheck.checked = Boolean(card.is_public_exportable);
    showStatus(byId("factCardFormMessage"), `正在编辑事实卡 #${card.id}，实质内容变更将自动递增版本号。`, "neutral");
  }

  function renderKnowledgeDocOptions() {
    const docs = Array.isArray(factCardsPayload?.knowledge_documents) ? factCardsPayload.knowledge_documents : [];
    const select = byId("factCardEvidenceDocSelect");
    if (select) {
      const current = select.value;
      const options = [`<option value="">不绑定知识库文档</option>`];
      docs.forEach((doc) => {
        options.push(`<option value="${esc(doc.id)}">#${esc(doc.id)} · ${esc(doc.title)}（${esc(docStatusLabel(doc.status))}）</option>`);
      });
      select.innerHTML = options.join("");
      if (current && docs.some((d) => String(d.id) === String(current))) {
        select.value = current;
      }
    }

    const aiSelect = byId("factCardAiDocSelect");
    if (aiSelect) {
      const currentAi = aiSelect.value;
      const readyDocs = readyKnowledgeDocuments();
      if (!readyDocs.length) {
        aiSelect.innerHTML = `<option value="">暂无已就绪知识库文档（请先上传 PDF / PPTX / DOCX / XLSX / CSV / Markdown / TXT）</option>`;
        aiSelect.value = "";
      } else {
        const aiOptions = readyDocs.map((doc) =>
          `<option value="${esc(doc.id)}">#${esc(doc.id)} · ${esc(doc.title)}（${esc(docStatusLabel(doc.status))}）</option>`
        );
        aiSelect.innerHTML = aiOptions.join("");
        if (currentAi && readyDocs.some((d) => String(d.id) === String(currentAi))) {
          aiSelect.value = currentAi;
        } else {
          aiSelect.value = String(readyDocs[0].id);
        }
      }
    }
  }

  function stateBadgeHtml(card) {
    const st = String(card.effective_state || card.review_status || "draft");
    if (st === "active") return `<span class="md-badge md-badge--success">生效真值</span>`;
    if (st === "needs_revalidation") return `<span class="md-badge md-badge--warning">来源撤除 · 待重新核验</span>`;
    if (st === "expired" || st === "expired_draft") return `<span class="md-badge md-badge--danger">已过期</span>`;
    if (st === "archived") return `<span class="md-badge md-badge--neutral">已归档</span>`;
    if (st === "scheduled") return `<span class="md-badge md-badge--neutral">待生效</span>`;
    return `<span class="md-badge md-badge--neutral">草稿</span>`;
  }

  function evidenceTierBadgeHtml(card) {
    if (card.evidence_tier === "third_party") {
      return `<span class="md-badge md-badge--primary">第三方独立证据</span>`;
    }
    if (card.evidence_tier === "self_reported") {
      return `<span class="md-badge md-badge--neutral">品牌自报证据</span>`;
    }
    return `<span class="md-badge md-badge--warning">无证据（仅草稿）</span>`;
  }

  function notifyProjectHomeFactMetric() {
    if (!activeProjectId || typeof GEO.syncProjectHomeFactMetric !== "function") return;
    const activeFacts = Number(factCardsPayload?.summary?.active_ground_truth_count || 0);
    let pendingConflicts = 0;
    if (selectedAuditRun && Array.isArray(selectedAuditRun.conflicts)) {
      pendingConflicts = selectedAuditRun.conflicts.filter((c) => (
        (c.verdict === "suspected_error" || c.verdict === "needs_verification")
        && (!c.human_status || c.human_status === "pending_review")
      )).length;
    } else if (auditHistory.length > 0) {
      pendingConflicts = Number(auditHistory[0]?.suspected_conflict_count || 0)
        + Number(auditHistory[0]?.needs_verification_count || 0);
    }
    GEO.syncProjectHomeFactMetric(activeProjectId, { activeFacts, pendingConflicts });
  }

  function renderSummaryAndCards() {
    const summaryGrid = byId("factCardsSummaryGrid");
    const emptyState = byId("factCardsEmptyState");
    const listWrap = byId("factCardsList");
    const summary = factCardsPayload?.summary || {};
    const allCards = Array.isArray(factCardsPayload?.data) ? factCardsPayload.data : [];

    if (summaryGrid) {
      summaryGrid.innerHTML = [
        `<div class="fc-kpi-card"><span class="fc-kpi-label">生效真值卡</span><strong class="fc-kpi-value">${fmtNum(summary.active_ground_truth_count)}</strong><span class="fc-kpi-sub">已审批 · 有有效证据 · 未过期</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">待复核 / 已过期</span><strong class="fc-kpi-value">${fmtNum((summary.needs_revalidation_count || 0) + (summary.expired_count || 0))}</strong><span class="fc-kpi-sub">待核验 ${fmtNum(summary.needs_revalidation_count)} · 过期 ${fmtNum(summary.expired_count)}</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">证据来源分层</span><strong class="fc-kpi-value">${fmtNum(summary.third_party_evidence_count)} / ${fmtNum(summary.self_reported_evidence_count)}</strong><span class="fc-kpi-sub">第三方独立 / 品牌自报</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">可公开导出卡</span><strong class="fc-kpi-value">${fmtNum(summary.public_exportable_count)}</strong><span class="fc-kpi-sub">仅含显式授权公开字段</span></div>`,
      ].join("");
    }

    const filter = byId("factCardsStatusFilter")?.value || "all";
    const visible = allCards.filter((card) => {
      if (filter === "all") return true;
      if (filter === "expired") return Boolean(card.is_expired);
      return String(card.effective_state || card.review_status) === filter;
    });

    if (!visible.length) {
      if (emptyState) emptyState.hidden = false;
      if (listWrap) {
        listWrap.hidden = true;
        listWrap.innerHTML = "";
      }
      return;
    }

    function formatFactValueWithUnit(value, unit) {
      const val = String(value || "").trim();
      const u = String(unit || "").trim();
      if (!u || !val) return esc(val);
      if (val.toLowerCase().includes(u.toLowerCase())) return esc(val);
      return `${esc(val)} ${esc(u)}`;
    }

    if (emptyState) emptyState.hidden = true;
    if (listWrap) {
      listWrap.hidden = false;
      listWrap.innerHTML = visible.map((card) => {
        const valueDisplay = formatFactValueWithUnit(card.fact_value, card.unit);
        const evidenceParts = [];
        if (card.evidence_url) {
          evidenceParts.push(`公开链接：${renderSafeLink(card.evidence_url)}`);
        }
        if (card.evidence_document_title) {
          const statusNote = card.evidence_source_status === "workspace_purged"
            ? "（原知识库已清空）"
            : (card.evidence_source_status === "source_deleted" ? "（原文档已删除）" : "");
          evidenceParts.push(`知识材料：${esc(card.evidence_document_title)} ${esc(card.evidence_document_version || "")}${esc(statusNote)}`);
        }
        const evidenceLine = evidenceParts.length ? evidenceParts.join(" · ") : "暂无证据来源";
        const expiryLine = card.expires_at ? `有效期至 ${esc(card.expires_at)}` : "长期有效";
        const publicTag = card.is_public_exportable
          ? `<span class="md-badge md-badge--primary">允许公开导出</span>`
          : `<span class="md-badge md-badge--neutral">私有</span>`;

        const canApprove = card.review_status !== "approved" && card.has_valid_evidence && !card.is_expired;
        return `<article class="fc-card" data-fact-card-id="${esc(card.id)}">
          <div class="fc-card-head">
            <div class="fc-card-badges">
              ${stateBadgeHtml(card)}
              ${evidenceTierBadgeHtml(card)}
              ${publicTag}
              <span class="fc-hint">#${esc(card.id)} · v${esc(card.version_number)} · ${esc(card.fact_type_label || card.fact_type)}</span>
            </div>
            <div class="fc-card-actions">
              <button class="md-btn md-btn--ghost md-btn--sm" type="button" data-fc-edit="${esc(card.id)}">编辑</button>
              ${canApprove ? `<button class="md-btn md-btn--primary md-btn--sm" type="button" data-fc-review="${esc(card.id)}" data-fc-action="approve">审批生效</button>` : ""}
              ${card.review_status !== "archived" ? `<button class="md-btn md-btn--secondary md-btn--sm" type="button" data-fc-review="${esc(card.id)}" data-fc-action="archive">归档</button>` : `<button class="md-btn md-btn--secondary md-btn--sm" type="button" data-fc-review="${esc(card.id)}" data-fc-action="reopen_draft">恢复草稿</button>`}
              <button class="md-btn md-btn--ghost md-btn--sm" type="button" data-fc-delete="${esc(card.id)}">删除</button>
            </div>
          </div>
          <div class="fc-card-claim"><strong>${esc(card.subject)}</strong> · ${esc(card.predicate)}：<span>${valueDisplay}</span></div>
          <div class="fc-card-meta">${evidenceLine} · ${expiryLine}</div>
          ${Array.isArray(card.forbidden_claims) && card.forbidden_claims.length ? `<div class="fc-card-meta">拦截误述：${esc(card.forbidden_claims.join(" / "))}</div>` : ""}
        </article>`;
      }).join("");
    }
  }

  function renderAuditHistory() {
    const wrap = byId("factAuditHistoryWrap");
    const list = byId("factAuditHistoryList");
    if (!wrap || !list) return;
    if (!auditHistory.length) {
      wrap.hidden = true;
      list.innerHTML = "";
      return;
    }
    wrap.hidden = false;
    list.innerHTML = auditHistory.map((item) => {
      const active = Number(selectedAuditRun?.id) === Number(item.id) ? " is-active" : "";
      return `<div class="fc-history-row${active}">
        <div class="fc-history-meta">
          <strong>核查 #${esc(item.id)}</strong>
          <span class="md-badge md-badge--danger">疑似错误 ${fmtNum(item.suspected_conflict_count)}</span>
          <span class="md-badge md-badge--warning">待核实 ${fmtNum(item.needs_verification_count)}</span>
          <span class="md-badge md-badge--neutral">未覆盖 ${fmtNum(item.not_mentioned_count)}</span>
          <span class="fc-hint">合格回答 ${fmtNum(item.checked_runs_count)} · 跳过 ${fmtNum(item.skipped_runs_count)} · ${esc(fmtDate(item.audited_at))}</span>
        </div>
        <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-fc-select-audit="${esc(item.id)}">查看详情</button>
      </div>`;
    }).join("");
  }

  function verdictBadgeHtml(verdict, label) {
    if (verdict === "suspected_error") return `<span class="md-badge md-badge--danger">${esc(label || "疑似错误")}</span>`;
    if (verdict === "needs_verification") return `<span class="md-badge md-badge--warning">${esc(label || "待核实")}</span>`;
    if (verdict === "consistent") return `<span class="md-badge md-badge--success">${esc(label || "规则一致")}</span>`;
    return `<span class="md-badge md-badge--neutral">${esc(label || "未提及")}</span>`;
  }

  function renderSelectedAuditRun() {
    const emptyState = byId("factAuditEmptyState");
    const resultWrap = byId("factAuditResultWrap");
    if (!selectedAuditRun) {
      if (emptyState) emptyState.hidden = false;
      if (resultWrap) resultWrap.hidden = true;
      return;
    }
    if (emptyState) emptyState.hidden = true;
    if (resultWrap) resultWrap.hidden = false;

    const disclaimersNode = byId("factAuditDisclaimers");
    const disclaimers = selectedAuditRun.summary_payload?.disclaimers || {};
    if (disclaimersNode) {
      const fullDisclaimer = [
        disclaimers.deterministic_boundary,
        disclaimers.no_false_error,
        disclaimers.remediation_boundary,
      ].filter(Boolean).join(" ");
      disclaimersNode.innerHTML = fullDisclaimer
        ? `<details class="fc-audit-details">
            <summary class="fc-audit-summary">
              <span><strong>核查说明：</strong>确定性规则比对（0 次额外模型调用 · 疑似错误须人工终审 · 未提及绝不判错）</span>
              <span class="fc-audit-toggle">展开边界声明</span>
            </summary>
            <div class="fc-audit-body">${esc(fullDisclaimer)}</div>
          </details>`
        : "";
    }

    const metricsGrid = byId("factAuditMetricsGrid");
    if (metricsGrid) {
      metricsGrid.innerHTML = [
        `<div class="fc-kpi-card"><span class="fc-kpi-label">纳入核查回答 / 跳过</span><strong class="fc-kpi-value">${fmtNum(selectedAuditRun.checked_runs_count)} / ${fmtNum(selectedAuditRun.skipped_runs_count)}</strong><span class="fc-kpi-sub">仅 completed 非空回答入分母</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">有效真值卡 / 跳过卡</span><strong class="fc-kpi-value">${fmtNum(selectedAuditRun.active_facts_count)} / ${fmtNum(selectedAuditRun.expired_or_unapproved_facts_count)}</strong><span class="fc-kpi-sub">草稿/过期/待核验不参与判错</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">疑似错误 / 待核实</span><strong class="fc-kpi-value">${fmtNum(selectedAuditRun.suspected_conflict_count)} / ${fmtNum(selectedAuditRun.needs_verification_count)}</strong><span class="fc-kpi-sub">须人工最终确认</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">规则一致 / 未覆盖</span><strong class="fc-kpi-value">${fmtNum(selectedAuditRun.consistent_count)} / ${fmtNum(selectedAuditRun.not_mentioned_count)}</strong><span class="fc-kpi-sub">未提及绝不判错</span></div>`,
      ].join("");
    }

    const list = byId("factConflictsList");
    if (!list) return;
    const filter = byId("factConflictVerdictFilter")?.value || "actionable";
    const allConflicts = Array.isArray(selectedAuditRun.conflicts) ? selectedAuditRun.conflicts : [];
    const visible = allConflicts.filter((c) => {
      if (filter === "all") return true;
      if (filter === "actionable") return c.verdict === "suspected_error" || c.verdict === "needs_verification";
      return c.verdict === filter;
    });

    if (!visible.length) {
      list.innerHTML = `<div class="md-empty md-empty--sm"><div class="md-empty-title">当前筛选条件下暂无核查明细</div><p>可切换上方筛选器查看全部规则核查结果。</p></div>`;
      return;
    }

    list.innerHTML = visible.map((c) => {
      const snap = c.expected_fact_snapshot || {};
      const runInfo = c.visibility_run || {};
      const targetLink = c.remediation_target_url ? renderSafeLink(c.remediation_target_url) : "未指定客户修订页";
      return `<article class="fc-conflict-card" data-conflict-id="${esc(c.id)}">
        <div class="fc-card-head">
          <div class="fc-card-badges">
            ${verdictBadgeHtml(c.verdict, c.verdict_label)}
            <span class="md-badge md-badge--neutral">${esc(humanStatusLabel(c.human_status, c.human_status_label))}</span>
            <span class="fc-hint">规则：${esc(ruleCodeLabel(c.rule_code))} · 事实 v${esc(c.fact_version_number)}</span>
          </div>
          <span class="fc-hint">${esc(runInfo.engine_label || runInfo.provider || "监测回答")} · #${esc(c.visibility_run_id || "—")}</span>
        </div>
        <div class="fc-card-claim"><strong>事实依据：</strong>${esc(snap.subject || "")} · ${esc(snap.predicate || "")} = ${(() => {
          const v = String(snap.fact_value || "").trim();
          const u = String(snap.unit || "").trim();
          return !u || !v || v.toLowerCase().includes(u.toLowerCase()) ? esc(v) : `${esc(v)} ${esc(u)}`;
        })()}</div>
        ${runInfo.question ? `<div class="fc-card-meta">提问：${esc(runInfo.question)}</div>` : ""}
        ${c.answer_excerpt ? `<blockquote class="fc-excerpt">${esc(cleanExcerpt(c.answer_excerpt))}</blockquote>` : ""}
        ${c.observed_claim ? `<div class="fc-card-meta">命中表述：<code>${esc(c.observed_claim)}</code></div>` : ""}
        ${c.remediation_suggestion ? `<div class="fc-card-meta">纠偏建议（目标页：${targetLink}）：${esc(c.remediation_suggestion)}</div>` : ""}
        <div class="fc-review-row">
          <select class="md-input fc-review-select" data-conflict-status="${esc(c.id)}">
            <option value="pending_review"${c.human_status === "pending_review" ? " selected" : ""}>待人工确认</option>
            <option value="confirmed_hallucination"${c.human_status === "confirmed_hallucination" ? " selected" : ""}>已确认为幻觉</option>
            <option value="false_positive"${c.human_status === "false_positive" ? " selected" : ""}>规则误报/非冲突</option>
            <option value="fact_outdated"${c.human_status === "fact_outdated" ? " selected" : ""}>事实卡待更新</option>
            <option value="resolved"${c.human_status === "resolved" ? " selected" : ""}>已安排页面纠偏</option>
          </select>
          <input class="md-input fc-review-note" type="text" maxlength="500" data-conflict-note="${esc(c.id)}" value="${esc(c.human_note || "")}" placeholder="人工复核备注（选填）">
          <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-fc-save-conflict="${esc(c.id)}">保存裁决</button>
        </div>
      </article>`;
    }).join("");
  }

  function formatRatePercent(rate) {
    if (rate === null || rate === undefined || Number.isNaN(Number(rate))) return "—";
    return `${(Number(rate) * 100).toFixed(1).replace(/\.0$/, "")}%`;
  }

  function penetrationBadgeHtml(code, label) {
    const text = esc(label || code || "待补证据");
    if (code === "conflict_on_public_or_ai") return `<span class="md-badge md-badge--danger">${text}</span>`;
    if (code === "missing_on_public_surfaces") return `<span class="md-badge md-badge--warning">${text}</span>`;
    if (code === "penetrated_to_ai") return `<span class="md-badge md-badge--success">${text}</span>`;
    if (code === "public_covered_ai_silent" || code === "ai_matched_without_public_evidence") {
      return `<span class="md-badge md-badge--primary">${text}</span>`;
    }
    return `<span class="md-badge md-badge--neutral">${text}</span>`;
  }

  function siteSurfaceLabel(surface) {
    if (surface === "page_and_jsonld") return "纯文本 + JSON-LD";
    if (surface === "jsonld") return "仅 JSON-LD";
    if (surface === "page_text") return "纯文本";
    return "已命中";
  }

  function renderFactPenetrationFunnel() {
    const disclaimerNode = byId("factPenetrationDisclaimer");
    const gridNode = byId("factPenetrationFunnelGrid");
    const sourcesNode = byId("factPenetrationSourcesBar");
    const emptyNode = byId("factPenetrationEmptyState");
    const listNode = byId("factPenetrationList");

    if (!penetrationPayload) {
      if (disclaimerNode) {
        disclaimerNode.hidden = true;
        disclaimerNode.textContent = "";
      }
      if (gridNode) gridNode.innerHTML = "";
      if (sourcesNode) sourcesNode.textContent = "";
      if (emptyNode) emptyNode.hidden = false;
      if (listNode) {
        listNode.hidden = true;
        listNode.innerHTML = "";
      }
      return;
    }

    const funnel = penetrationPayload.funnel || {};
    const sources = penetrationPayload.sources || {};
    const disclaimers = penetrationPayload.disclaimers || {};
    const siteSrc = sources.site_audit || {};
    const pubSrc = sources.publication_checks || {};
    const aiSrc = sources.fact_audit || {};

    if (disclaimerNode) {
      const text = [disclaimers.non_causal, disclaimers.evidence_boundary, disclaimers.unverifiable_boundary]
        .filter(Boolean)
        .join(" ");
      disclaimerNode.textContent = text;
      disclaimerNode.hidden = !text;
    }

    const siteSub = siteSrc.status === "evaluated"
      ? `命中 ${fmtNum(funnel.site_covered_count)} / ${fmtNum(funnel.active_cards_count)} 条${siteSrc.has_blindspot ? " · 检出页面盲区" : ""}`
      : (siteSrc.status === "legacy_snapshot" ? "旧快照待补跑（缺正向记录）" : "尚未体检");

    const pubSub = pubSrc.status === "evaluated"
      ? `命中 ${fmtNum(funnel.publication_covered_count)} / ${fmtNum(funnel.active_cards_count)} 条 · 可读 ${fmtNum(pubSrc.readable_with_presence_count)} 篇`
      : (pubSrc.status === "legacy_only"
        ? "旧快照待补跑（缺正向记录）"
        : (pubSrc.status === "unverifiable_only" ? `不可验证 ${fmtNum(pubSrc.unverifiable_blocked_count)} 篇（不计入缺失）` : "尚未复核"));

    const aiSub = aiSrc.status === "evaluated" && Number(aiSrc.checked_runs_count || 0) > 0
      ? `一致 ${fmtNum(funnel.ai_consistent_cards_count)} / ${fmtNum(funnel.active_cards_count)} 条 · 冲突 ${fmtNum(funnel.conflict_cards_count)} 条`
      : "尚未核查或无合格回答";

    if (gridNode) {
      gridNode.innerHTML = [
        `<div class="fc-kpi-card"><span class="fc-kpi-label">① 生效事实卡</span><strong class="fc-kpi-value">${fmtNum(funnel.active_cards_count)}</strong><span class="fc-kpi-sub">已排除草稿/过期/待核验 ${fmtNum(funnel.excluded_cards_count)} 条</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">② 官网纯文本覆盖率</span><strong class="fc-kpi-value">${esc(formatRatePercent(funnel.site_coverage_rate))}</strong><span class="fc-kpi-sub">${esc(siteSub)}</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">③ 已复核外链覆盖率</span><strong class="fc-kpi-value">${esc(formatRatePercent(funnel.publication_coverage_rate))}</strong><span class="fc-kpi-sub">${esc(pubSub)}</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">④ AI 回答一致率</span><strong class="fc-kpi-value">${esc(formatRatePercent(funnel.ai_consistent_rate))}</strong><span class="fc-kpi-sub">${esc(aiSub)}</span></div>`,
      ].join("");
    }

    if (sourcesNode) {
      const parts = [];
      if (siteSrc.status === "evaluated") {
        parts.push(`官网体检 #${fmtNum(siteSrc.audit_id)}${siteSrc.has_blindspot ? "（含图片/重脚本盲区）" : ""}`);
      } else if (siteSrc.status === "legacy_snapshot") {
        parts.push("官网体检：旧快照待补跑");
      } else {
        parts.push("官网体检：尚未体检");
      }

      if (pubSrc.status === "evaluated") {
        let p = `外链复核：可读含覆盖 ${fmtNum(pubSrc.readable_with_presence_count)} 篇`;
        if (Number(pubSrc.legacy_readable_count || 0) > 0) p += `，旧快照 ${fmtNum(pubSrc.legacy_readable_count)} 篇`;
        if (Number(pubSrc.unverifiable_blocked_count || 0) > 0) p += `，不可验证 ${fmtNum(pubSrc.unverifiable_blocked_count)} 篇（不计入缺失）`;
        parts.push(p);
      } else if (pubSrc.status === "legacy_only") {
        parts.push(`外链复核：旧快照待补跑（${fmtNum(pubSrc.legacy_readable_count)} 篇）`);
      } else if (pubSrc.status === "unverifiable_only") {
        parts.push(`外链复核：不可验证 ${fmtNum(pubSrc.unverifiable_blocked_count)} 篇（不计入缺失）`);
      } else {
        parts.push("外链复核：尚未复核");
      }

      if (aiSrc.status === "evaluated") {
        parts.push(`AI 幻觉核查 #${fmtNum(aiSrc.audit_run_id)}（合格回答 ${fmtNum(aiSrc.checked_runs_count)} 条）`);
      } else {
        parts.push("AI 幻觉核查：尚未核查");
      }
      sourcesNode.textContent = `观测来源：${parts.join(" · ")}`;
    }

    const filter = byId("factPenetrationFilter")?.value || "all";
    const allRows = Array.isArray(penetrationPayload.cards) ? penetrationPayload.cards : [];
    const visible = allRows.filter((row) => filter === "all" || row.bottleneck === filter);

    if (!visible.length) {
      if (emptyNode) emptyNode.hidden = false;
      if (listNode) {
        listNode.hidden = true;
        listNode.innerHTML = "";
      }
      return;
    }

    if (emptyNode) emptyNode.hidden = true;
    if (listNode) {
      listNode.hidden = false;
      listNode.innerHTML = visible.map((row) => {
        const site = row.site || {};
        const pub = row.publications || {};
        const ai = row.ai || {};

        const siteText = site.status === "matched"
          ? `已命中（${siteSurfaceLabel(site.surface)}）${site.conflict_count > 0 ? ` · 冲突 ${fmtNum(site.conflict_count)}` : ""}`
          : (site.status === "missing"
            ? `未写出${site.conflict_count > 0 ? ` · 冲突 ${fmtNum(site.conflict_count)}` : ""}`
            : (site.status === "legacy_snapshot" ? "旧快照待补跑" : "尚未体检"));

        const pubText = pub.status === "matched"
          ? `命中 ${fmtNum(pub.matched_count)}/${fmtNum(pub.readable_total)} 篇${pub.drift_count > 0 ? ` · 漂移 ${fmtNum(pub.drift_count)}` : ""}`
          : (pub.status === "missing"
            ? `0/${fmtNum(pub.readable_total)} 篇命中${pub.drift_count > 0 ? ` · 漂移 ${fmtNum(pub.drift_count)}` : ""}`
            : (pub.status === "legacy_only"
              ? "旧快照待补跑"
              : (pub.status === "unverifiable_only" ? "不可验证（不计入缺失）" : "尚未复核")));

        const aiText = ai.status === "consistent"
          ? `一致 ${fmtNum(ai.consistent_runs)} 条`
          : (ai.status === "conflict"
            ? `疑似错误 ${fmtNum(ai.suspected_error_runs)} / 确认 ${fmtNum(ai.confirmed_hallucination_runs)}`
            : (ai.status === "needs_verification"
              ? `待核实 ${fmtNum(ai.needs_verification_runs)} 条`
              : (ai.status === "not_mentioned"
                ? `未提及（未覆盖 ${fmtNum(ai.not_mentioned_runs)}）`
                : (ai.status === "no_runs" ? "无合格回答" : "尚未核查"))));

        const urls = Array.isArray(pub.matched_urls) ? pub.matched_urls : [];
        const urlsHtml = urls.length
          ? `<div class="fc-card-meta">命中外链：${urls.map((u) => renderSafeLink(u.url, u.page_title || u.url)).join(" · ")}</div>`
          : "";

        return `<article class="fc-card" data-penetration-card-id="${esc(row.id)}">
          <div class="fc-card-head">
            <div class="fc-card-badges">
              ${penetrationBadgeHtml(row.bottleneck, row.bottleneck_label)}
              <span class="fc-hint">#${esc(row.id)} · v${esc(row.version_number)} · ${esc(row.fact_type_label || row.fact_type)}</span>
            </div>
          </div>
          <div class="fc-card-claim"><strong>${esc(row.subject)}</strong> · ${esc(row.predicate)}：<span>${esc(row.fact_value)}</span></div>
          <div class="fc-card-meta">官网：${esc(siteText)} · 已复核外链：${esc(pubText)} · AI 最新抽检：${esc(aiText)}</div>
          ${urlsHtml}
          <div class="fc-hint">建议动作：${esc(row.next_action_hint || "")}</div>
        </article>`;
      }).join("");
    }
  }

  async function loadFactPenetrationFunnel(projectOverride = null) {
    const project = projectOverride || state.selectedProject;
    const projectId = Number(project?.id || 0);
    if (projectId <= 0) return null;

    const scope = currentScope(project);
    const reqId = ++penetrationRequestId;
    try {
      const res = await api(`/api/v1/projects/${projectId}/fact-cards/penetration-funnel`);
      if (isStaleScope(scope, reqId, penetrationRequestId)) return null;
      penetrationPayload = res || null;
      showStatus(byId("factPenetrationMessage"), "", "neutral");
      renderFactPenetrationFunnel();
      return penetrationPayload;
    } catch (error) {
      if (!isStaleScope(scope, reqId, penetrationRequestId)) {
        showStatus(byId("factPenetrationMessage"), errorText(error, "加载公网穿透漏斗失败。"), "danger");
      }
      return null;
    }
  }

  async function loadProjectFactCards(projectOverride = null) {
    const project = projectOverride || state.selectedProject;
    const projectId = Number(project?.id || 0);
    const scope = currentScope(project);

    if (scope !== activeScope) {
      activeScope = scope;
      activeProjectId = projectId;
      factCardsPayload = null;
      auditHistory = [];
      selectedAuditRun = null;
      penetrationPayload = null;
      cardsRequestId++;
      auditsRequestId++;
      auditDetailRequestId++;
      exportRequestId++;
      draftGenerateRequestId++;
      penetrationRequestId++;
      resetCardForm();
      renderKnowledgeDocOptions();
      renderSummaryAndCards();
      renderAuditHistory();
      renderSelectedAuditRun();
      renderFactPenetrationFunnel();
      showStatus(byId("factCardFormMessage"), "", "neutral");
      showStatus(byId("factCardAiMessage"), "", "neutral");
      showStatus(byId("factCardsExportMessage"), "", "neutral");
      showStatus(byId("factAuditMessage"), "", "neutral");
      showStatus(byId("factPenetrationMessage"), "", "neutral");
      const focusInput = byId("factCardAiFocusInput");
      if (focusInput) focusInput.value = "";
    }

    setBusyState();
    if (projectId <= 0) return null;

    void loadFactPenetrationFunnel(project);

    const reqId = ++cardsRequestId;
    const auditReqId = ++auditsRequestId;

    try {
      const [cardsRes, auditsRes] = await Promise.all([
        api(`/api/v1/projects/${projectId}/fact-cards`),
        api(`/api/v1/projects/${projectId}/fact-audits`),
      ]);

      if (isStaleScope(scope, reqId, cardsRequestId) || isStaleScope(scope, auditReqId, auditsRequestId)) {
        return null;
      }

      factCardsPayload = cardsRes || null;
      auditHistory = Array.isArray(auditsRes?.data) ? auditsRes.data : [];
      renderKnowledgeDocOptions();
      if (!byId("factCardEditingId")?.value) {
        const subjectInput = byId("factCardSubjectInput");
        if (subjectInput && !subjectInput.value) {
          subjectInput.value = factCardsPayload?.project?.brand_name || "";
        }
      }
      renderSummaryAndCards();
      renderAuditHistory();

      if (auditHistory.length && !selectedAuditRun) {
        await selectAuditRun(auditHistory[0].id);
      } else {
        renderSelectedAuditRun();
      }
      notifyProjectHomeFactMetric();
      return factCardsPayload;
    } catch (error) {
      if (!isStaleScope(scope, reqId, cardsRequestId)) {
        showStatus(byId("factCardFormMessage"), errorText(error, "加载品牌事实卡失败。"), "danger");
      }
      return null;
    } finally {
      setBusyState();
    }
  }

  async function selectAuditRun(auditRunId) {
    const projectId = activeProjectId;
    const id = Number(auditRunId || 0);
    if (projectId <= 0 || id <= 0) return null;

    const scope = currentScope();
    const reqId = ++auditDetailRequestId;
    try {
      const res = await api(`/api/v1/projects/${projectId}/fact-audits/${id}`);
      if (isStaleScope(scope, reqId, auditDetailRequestId)) return null;
      selectedAuditRun = res?.data || null;
      renderAuditHistory();
      renderSelectedAuditRun();
      notifyProjectHomeFactMetric();
      return selectedAuditRun;
    } catch (error) {
      if (!isStaleScope(scope, reqId, auditDetailRequestId)) {
        showStatus(byId("factAuditMessage"), errorText(error, "加载核查批次详情失败。"), "danger");
      }
      return null;
    }
  }

  async function submitFactCardAiDraftForm(event) {
    if (event?.preventDefault) event.preventDefault();
    if (draftGenerateBusy || activeProjectId <= 0) return false;

    const docId = Number(byId("factCardAiDocSelect")?.value || 0);
    if (docId <= 0) {
      showStatus(byId("factCardAiMessage"), "请先选择一篇已就绪的本项目知识库文档。", "danger");
      return false;
    }

    const scope = currentScope();
    const projectId = activeProjectId;
    const reqId = ++draftGenerateRequestId;
    const maxCards = Number(byId("factCardAiMaxSelect")?.value || 8) || 8;
    const focusHint = String(byId("factCardAiFocusInput")?.value || "").trim();

    draftGenerateBusy = true;
    setBusyState();
    showStatus(byId("factCardAiMessage"), "正在调用工作区对话模型抽取待审事实卡草稿（全部为草稿，不会自动审批）…", "neutral");

    try {
      const res = await api(`/api/v1/projects/${projectId}/fact-cards/generate-drafts`, {
        method: "POST",
        body: {
          document_id: docId,
          max_cards: maxCards,
          focus_hint: focusHint || null,
        },
      });
      if (isStaleScope(scope, reqId, draftGenerateRequestId)) return false;

      showStatus(byId("factCardAiMessage"), res?.message || "已抽取事实卡草稿，请逐条人工复核审批。", "success");
      const filterNode = byId("factCardsStatusFilter");
      if (filterNode && filterNode.value === "active") {
        filterNode.value = "draft";
      }
      await loadProjectFactCards();
      return true;
    } catch (error) {
      if (!isStaleScope(scope, reqId, draftGenerateRequestId)) {
        showStatus(byId("factCardAiMessage"), errorText(error, "AI 抽取事实卡草稿失败。"), "danger");
      }
      return false;
    } finally {
      draftGenerateBusy = false;
      setBusyState();
    }
  }

  async function submitFactCardForm(event) {
    if (event?.preventDefault) event.preventDefault();
    if (cardSubmitBusy || activeProjectId <= 0) return false;

    const scope = currentScope();
    const projectId = activeProjectId;
    const editingId = Number(byId("factCardEditingId")?.value || 0);
    const numRaw = String(byId("factCardNumericInput")?.value || "").trim();
    const docRaw = String(byId("factCardEvidenceDocSelect")?.value || "").trim();

    const body = {
      fact_type: String(byId("factCardTypeSelect")?.value || "custom"),
      subject: String(byId("factCardSubjectInput")?.value || "").trim(),
      predicate: String(byId("factCardPredicateInput")?.value || "").trim(),
      fact_value: String(byId("factCardValueInput")?.value || "").trim(),
      numeric_value: numRaw === "" ? null : Number(numRaw),
      unit: String(byId("factCardUnitInput")?.value || "").trim() || null,
      locale: String(byId("factCardLocaleInput")?.value || "zh-CN").trim() || "zh-CN",
      aliases: String(byId("factCardAliasesInput")?.value || ""),
      forbidden_claims: String(byId("factCardForbiddenClaimsInput")?.value || ""),
      evidence_tier: String(byId("factCardEvidenceTierSelect")?.value || "none"),
      evidence_url: String(byId("factCardEvidenceUrlInput")?.value || "").trim() || null,
      evidence_document_id: docRaw === "" ? null : Number(docRaw),
      evidence_excerpt: String(byId("factCardExcerptInput")?.value || "").trim() || null,
      effective_from: String(byId("factCardEffectiveFromInput")?.value || "").trim() || null,
      expires_at: String(byId("factCardExpiresAtInput")?.value || "").trim() || null,
      is_public_exportable: Boolean(byId("factCardPublicExportCheck")?.checked),
    };

    cardSubmitBusy = true;
    setBusyState();
    showStatus(byId("factCardFormMessage"), editingId > 0 ? "正在保存修改…" : "正在保存事实卡草稿…", "neutral");

    try {
      const res = editingId > 0
        ? await api(`/api/v1/projects/${projectId}/fact-cards/${editingId}`, { method: "PATCH", body })
        : await api(`/api/v1/projects/${projectId}/fact-cards`, { method: "POST", body });

      if (scope !== currentScope()) return false;
      resetCardForm();
      showStatus(byId("factCardFormMessage"), res?.message || "已保存品牌事实卡。", "success");
      await loadProjectFactCards();
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("factCardFormMessage"), errorText(error, "保存品牌事实卡失败。"), "danger");
      }
      return false;
    } finally {
      cardSubmitBusy = false;
      setBusyState();
    }
  }

  async function reviewFactCard(cardId, action) {
    if (cardActionBusy || activeProjectId <= 0) return false;
    const scope = currentScope();
    const projectId = activeProjectId;
    cardActionBusy = true;
    try {
      const res = await api(`/api/v1/projects/${projectId}/fact-cards/${Number(cardId)}/review`, {
        method: "POST",
        body: { action },
      });
      if (scope !== currentScope()) return false;
      showStatus(byId("factCardFormMessage"), res?.message || "已更新审批状态。", "success");
      await loadProjectFactCards();
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("factCardFormMessage"), errorText(error, "审批操作失败。"), "danger");
      }
      return false;
    } finally {
      cardActionBusy = false;
    }
  }

  async function deleteFactCard(cardId) {
    if (cardActionBusy || activeProjectId <= 0) return false;
    const scope = currentScope();
    const projectId = activeProjectId;
    cardActionBusy = true;
    try {
      const res = await api(`/api/v1/projects/${projectId}/fact-cards/${Number(cardId)}`, {
        method: "DELETE",
      });
      if (scope !== currentScope()) return false;
      if (Number(byId("factCardEditingId")?.value || 0) === Number(cardId)) {
        resetCardForm();
      }
      showStatus(byId("factCardFormMessage"), res?.message || "已删除品牌事实卡。", "success");
      await loadProjectFactCards();
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("factCardFormMessage"), errorText(error, "删除事实卡失败。"), "danger");
      }
      return false;
    } finally {
      cardActionBusy = false;
    }
  }

  async function submitFactAuditForm(event) {
    if (event?.preventDefault) event.preventDefault();
    if (auditRunBusy || activeProjectId <= 0) return false;

    const scope = currentScope();
    const projectId = activeProjectId;
    const body = {
      batch_id: String(byId("factAuditBatchInput")?.value || "").trim() || null,
      engine_key: String(byId("factAuditEngineInput")?.value || "").trim() || null,
    };

    auditRunBusy = true;
    setBusyState();
    showStatus(byId("factAuditMessage"), "正在执行确定性规则核查（0 次模型调用）…", "neutral");

    try {
      const res = await api(`/api/v1/projects/${projectId}/fact-audits`, { method: "POST", body });
      if (scope !== currentScope()) return false;
      selectedAuditRun = res?.data || null;
      showStatus(byId("factAuditMessage"), res?.message || "已完成确定性核查。", "success");
      await loadProjectFactCards();
      if (selectedAuditRun) {
        renderAuditHistory();
        renderSelectedAuditRun();
      }
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("factAuditMessage"), errorText(error, "执行幻觉核查失败。"), "danger");
      }
      return false;
    } finally {
      auditRunBusy = false;
      setBusyState();
    }
  }

  async function saveConflictReview(conflictId) {
    if (conflictSaveBusy || activeProjectId <= 0) return false;
    const scope = currentScope();
    const projectId = activeProjectId;
    const statusNode = document.querySelector?.(`[data-conflict-status="${Number(conflictId)}"]`);
    const noteNode = document.querySelector?.(`[data-conflict-note="${Number(conflictId)}"]`);
    const humanStatus = String(statusNode?.value || "pending_review");
    const humanNote = String(noteNode?.value || "").trim();

    conflictSaveBusy = true;
    try {
      const res = await api(`/api/v1/projects/${projectId}/fact-conflicts/${Number(conflictId)}`, {
        method: "PATCH",
        body: { human_status: humanStatus, human_note: humanNote || null },
      });
      if (scope !== currentScope()) return false;
      showStatus(byId("factAuditMessage"), res?.message || "已保存人工复核裁决。", "success");
      if (selectedAuditRun?.id) {
        await selectAuditRun(selectedAuditRun.id);
      }
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("factAuditMessage"), errorText(error, "保存人工复核失败。"), "danger");
      }
      return false;
    } finally {
      conflictSaveBusy = false;
    }
  }

  function triggerBrowserBlobDownload(filename, blob) {
    if (typeof URL === "undefined" || typeof URL.createObjectURL !== "function") {
      throw new Error("当前浏览器环境不支持文件下载接口，请更换标准桌面浏览器重试。");
    }
    const anchor = document.createElement?.("a");
    if (!anchor || typeof anchor.click !== "function") {
      throw new Error("当前浏览器无法创建下载链接。");
    }
    const objectUrl = URL.createObjectURL(blob);
    try {
      anchor.href = objectUrl;
      anchor.download = filename;
      document.body?.appendChild?.(anchor);
      anchor.click();
    } finally {
      anchor.remove?.();
      if (typeof URL.revokeObjectURL === "function") {
        setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
      }
    }
  }

  async function exportPublicFactCards(format) {
    if (exportBusy || activeProjectId <= 0) return false;
    if (format !== "json" && format !== "markdown") return false;

    const scope = currentScope();
    const projectId = activeProjectId;
    const reqId = ++exportRequestId;
    const statusNode = byId("factCardsExportMessage");

    exportBusy = true;
    setBusyState();
    showStatus(statusNode, "正在导出可公开品牌事实卡…", "neutral");

    try {
      if (typeof fetch !== "function") {
        throw new Error("当前环境缺少 fetch 下载能力。");
      }
      const headers = typeof GEO.authHeaders === "function"
        ? GEO.authHeaders({ Accept: "*/*" })
        : {};
      const response = await fetch(`/api/v1/projects/${projectId}/fact-cards/export/${format}`, {
        method: "GET",
        credentials: "same-origin",
        headers,
      });
      if (!response.ok) {
        throw new Error(`导出失败（HTTP ${response.status}）`);
      }
      const disposition = response.headers?.get?.("content-disposition") || "";
      const match = disposition.match(/filename="([^"]+)"/i);
      const ext = format === "markdown" ? "md" : "json";
      const filename = match?.[1] || `yanji-geo-brand-fact-cards-project-${projectId}.${ext}`;
      const blob = await response.blob();

      if (isStaleScope(scope, reqId, exportRequestId)) return false;
      triggerBrowserBlobDownload(filename, blob);
      showStatus(statusNode, `已导出公开事实卡 ${filename}（仅含允许公开且已审批未过期条目）。`, "success");
      return true;
    } catch (error) {
      if (!isStaleScope(scope, reqId, exportRequestId)) {
        showStatus(statusNode, errorText(error, "导出公开事实卡失败。"), "danger");
      }
      return false;
    } finally {
      exportBusy = false;
      setBusyState();
    }
  }

  function bindFactCardControls() {
    const section = byId("projectFactCardsSection");
    if (!section || section.dataset?.factCardsBound === "1") return;
    if (section.dataset) section.dataset.factCardsBound = "1";

    byId("factCardAiDraftForm")?.addEventListener("submit", submitFactCardAiDraftForm);
    byId("factCardForm")?.addEventListener("submit", submitFactCardForm);
    byId("factCardCancelEditButton")?.addEventListener("click", () => {
      resetCardForm();
      showStatus(byId("factCardFormMessage"), "已取消编辑。", "neutral");
    });
    byId("factCardsReloadButton")?.addEventListener("click", () => {
      void loadProjectFactCards();
    });
    byId("factCardsStatusFilter")?.addEventListener("change", () => {
      renderSummaryAndCards();
    });
    byId("factCardsExportJsonButton")?.addEventListener("click", () => {
      void exportPublicFactCards("json");
    });
    byId("factCardsExportMdButton")?.addEventListener("click", () => {
      void exportPublicFactCards("markdown");
    });
    byId("factCardsList")?.addEventListener("click", (event) => {
      const editBtn = event.target?.closest?.("[data-fc-edit]");
      if (editBtn) {
        const card = (factCardsPayload?.data || []).find((c) => String(c.id) === String(editBtn.dataset.fcEdit));
        populateCardFormForEdit(card);
        return;
      }
      const reviewBtn = event.target?.closest?.("[data-fc-review]");
      if (reviewBtn) {
        void reviewFactCard(reviewBtn.dataset.fcReview, reviewBtn.dataset.fcAction);
        return;
      }
      const deleteBtn = event.target?.closest?.("[data-fc-delete]");
      if (deleteBtn) {
        void deleteFactCard(deleteBtn.dataset.fcDelete);
      }
    });

    byId("factAuditForm")?.addEventListener("submit", submitFactAuditForm);
    byId("factAuditHistoryList")?.addEventListener("click", (event) => {
      const btn = event.target?.closest?.("[data-fc-select-audit]");
      if (btn) void selectAuditRun(btn.dataset.fcSelectAudit);
    });
    byId("factConflictVerdictFilter")?.addEventListener("change", () => {
      renderSelectedAuditRun();
    });
    byId("factConflictsList")?.addEventListener("click", (event) => {
      const btn = event.target?.closest?.("[data-fc-save-conflict]");
      if (btn) void saveConflictReview(btn.dataset.fcSaveConflict);
    });
    byId("factPenetrationReloadButton")?.addEventListener("click", () => {
      void loadFactPenetrationFunnel();
    });
    byId("factPenetrationFilter")?.addEventListener("change", () => {
      renderFactPenetrationFunnel();
    });
  }

  const baseRenderProjectHome = GEO.renderProjectHome;
  if (typeof baseRenderProjectHome === "function") {
    GEO.renderProjectHome = function wrappedFactCardsProjectHome(project) {
      const result = baseRenderProjectHome.apply(this, arguments);
      void loadProjectFactCards(project);
      return result;
    };
  }

  if (typeof GEO.registerViewLoader === "function") {
    GEO.registerViewLoader("projects", () => {
      bindFactCardControls();
      if (!state.selectedProject?.id) return null;
      return loadProjectFactCards(state.selectedProject);
    });
  }

  bindFactCardControls();
  if (state.selectedProject?.id) {
    void loadProjectFactCards(state.selectedProject);
  } else {
    setBusyState();
  }

  Object.assign(GEO, {
    loadProjectFactCards,
    loadFactPenetrationFunnel,
    submitFactCardAiDraftForm,
    submitFactCardForm,
    reviewFactCard,
    deleteFactCard,
    exportPublicFactCards,
    submitFactAuditForm,
    selectFactAuditRun: selectAuditRun,
    saveFactConflictReview: saveConflictReview,
    bindFactCardControls,
  });
})();
