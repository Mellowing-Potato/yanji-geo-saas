/* ============================================================================
   GEO-06：一键客户周期战报（不可变快照冻结、同口径守卫与 HTML / CSV / JSON 私有导出）
   独立挂载于主工作台项目主页（#projectPeriodicReportSection），依赖 window.GEO。
   严守：零额外模型调用、在途防重放互斥锁、切项目/工作区/账号丢弃迟到响应、
         缺数标「缺数 / 无样本」不做 0% 伪装、Blob 接口缺失显式报失败绝不误报成功。
   ============================================================================ */
(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO) return;

  const { state, api } = GEO;
  const byId = (id) => document.getElementById(id);

  let activeScope = "";
  let activeProjectId = 0;
  let listRequestId = 0;
  let detailRequestId = 0;
  let exportRequestId = 0;
  let archiveRequestId = 0;
  let submitBusy = false;
  let exportBusy = false;
  let archiveBusy = false;

  let availableCohorts = [];
  let availableBatches = [];
  let selectedBatchIds = new Set();
  let reportHistory = [];
  let selectedReport = null;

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
      return `<span class="pr-hint">[非公开 http(s) 链接已拦截]</span>`;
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

  function fmtRate(rate, emptyLabel = "缺数 / 无样本") {
    if (rate === null || rate === undefined || rate === "") {
      return emptyLabel;
    }
    const num = Number(rate);
    if (!Number.isFinite(num)) return emptyLabel;
    return `${(num * 100).toFixed(1)}%`;
  }

  function fmtDeltaHtml(delta) {
    if (delta === null || delta === undefined || delta === "") {
      return `<span class="pr-hint">无样本</span>`;
    }
    const num = Number(delta);
    if (!Number.isFinite(num)) return `<span class="pr-hint">无样本</span>`;
    const pp = Math.round(num * 1000) / 10;
    const prefix = pp > 0 ? "+" : "";
    const cls = pp > 0 ? "pr-delta-up" : (pp < 0 ? "pr-delta-down" : "pr-hint");
    return `<span class="${cls}">${esc(`${prefix}${pp.toFixed(1)} pp`)}</span>`;
  }

  function defaultPeriodDates() {
    const now = new Date();
    const end = now.toISOString().slice(0, 10);
    const startObj = new Date(now.getTime() - 13 * 86400000);
    const start = startObj.toISOString().slice(0, 10);
    return { start, end };
  }

  function currentScope(projectOverride = undefined) {
    const project = projectOverride !== undefined ? projectOverride : state.selectedProject;
    const projectId = Number(project?.id || 0);
    if (!projectId) return "";
    const tenantId = state.session?.tenant?.id ?? null;
    const subdomain = state.session?.tenant?.subdomain || GEO.tenantSubdomain?.() || null;
    const userId = state.session?.user?.id ?? null;
    return JSON.stringify([tenantId, subdomain, userId, projectId]);
  }

  function isStaleScope(capturedScope, capturedId, currentId) {
    return capturedId !== currentId || capturedScope !== currentScope();
  }

  function syncPeriodicReportControls() {
    const hasProject = Number(state.selectedProject?.id || 0) > 0;
    const hasSelected = Number(selectedReport?.id || 0) > 0;

    const submitBtn = byId("periodicReportSubmitButton");
    const reloadBtn = byId("periodicReportReloadButton");
    const exportClientHtmlBtn = byId("periodicReportExportClientHtmlButton");
    const exportHtmlBtn = byId("periodicReportExportHtmlButton");
    const exportCsvBtn = byId("periodicReportExportCsvButton");
    const exportJsonBtn = byId("periodicReportExportJsonButton");

    if (submitBtn) {
      submitBtn.disabled = !hasProject || submitBusy || archiveBusy;
      submitBtn.textContent = submitBusy ? "正在冻结快照…" : "冻结快照并生成战报";
    }
    if (reloadBtn) reloadBtn.disabled = !hasProject || submitBusy || archiveBusy;
    if (exportClientHtmlBtn) exportClientHtmlBtn.disabled = !hasSelected || exportBusy;
    if (exportHtmlBtn) exportHtmlBtn.disabled = !hasSelected || exportBusy;
    if (exportCsvBtn) exportCsvBtn.disabled = !hasSelected || exportBusy;
    if (exportJsonBtn) exportJsonBtn.disabled = !hasSelected || exportBusy;
  }

  function renderCohortOptions() {
    const select = byId("periodicReportCohortSelect");
    if (!select) return;

    const previous = String(select.value || "");
    const options = [
      `<option value="">自动识别本周期唯一同口径切片（无样本标监测缺数）</option>`,
      ...availableCohorts.map((cohort) => {
        const key = String(cohort.cohort_key || "");
        const providerLabel = String(cohort.engine_label || cohort.provider_label || cohort.provider || "").trim();
        const modelLabel = String(cohort.model || "").trim();
        const engineDesc = providerLabel && modelLabel
          ? `${providerLabel}（${modelLabel}）`
          : (providerLabel || modelLabel || `配置 ${cohort.config_version}`);
        const cfgRaw = cohort.config_version ? String(cohort.config_version).trim() : "";
        const cfgShort = cfgRaw.length <= 16 ? cfgRaw : cfgRaw.slice(0, 8);
        const label = `${cohort.question_set_name || "固定问集"} · v${cohort.version_number ?? "?"} · ${engineDesc} · 合格 ${fmtNum(cohort.qualified_completed_count)}/${fmtNum(cohort.planned_count)}${cfgShort ? ` [${cfgShort}]` : ""}`;
        return `<option value="${esc(key)}">${esc(label)}</option>`;
      }),
    ];
    select.innerHTML = options.join("");
    if (previous && availableCohorts.some((c) => String(c.cohort_key) === previous)) {
      select.value = previous;
    } else {
      select.value = "";
    }
  }

  function renderBatchPicker() {
    const wrap = byId("periodicReportBatchPickerWrap");
    const listEl = byId("periodicReportBatchList");
    const hintEl = byId("periodicReportBatchSelectionHint");
    if (!wrap || !listEl) return;

    if (!Array.isArray(availableBatches) || availableBatches.length === 0) {
      wrap.hidden = true;
      listEl.innerHTML = "";
      selectedBatchIds.clear();
      return;
    }

    const selectedCohortKey = String(byId("periodicReportCohortSelect")?.value || "").trim();
    const visibleBatches = selectedCohortKey
      ? availableBatches.filter((b) => String(b.cohort_key || "") === selectedCohortKey)
      : availableBatches;

    const validActiveIds = new Set(
      visibleBatches.filter((b) => !b.is_archived).map((b) => String(b.batch_id)),
    );
    for (const id of Array.from(selectedBatchIds)) {
      if (!validActiveIds.has(id)) {
        selectedBatchIds.delete(id);
      }
    }

    if (visibleBatches.length === 0) {
      wrap.hidden = true;
      listEl.innerHTML = "";
      return;
    }

    wrap.hidden = false;
    if (hintEl) {
      hintEl.textContent = selectedBatchIds.size > 0
        ? `已选定 ${selectedBatchIds.size} 个监测批次（仅汇总勾选批次，不混入同日其他批次）。`
        : "不勾选则按上方日期范围汇总（已自动排除已归档的 0 样本故障测试批）；同日多轮监测可仅勾选本期批次。";
    }

    const activeBatches = visibleBatches.filter((b) => !b.is_archived);
    const archivedBatches = visibleBatches.filter((b) => b.is_archived);

    const renderRow = (batch) => {
      const batchId = String(batch.batch_id || "");
      const checked = selectedBatchIds.has(batchId);
      const qualified = Number(batch.qualified_completed_count || 0);
      const planned = Number(batch.planned_count || 0);
      const rateLabel = planned > 0 ? `${fmtNum(qualified)}/${fmtNum(planned)}（${fmtRate(batch.coverage_rate)}）` : "0/0";
      const statusBadge = batch.is_archived
        ? `<span class="md-badge md-badge--neutral">已归档（不计入战报）</span>`
        : (qualified > 0
          ? `<span class="md-badge md-badge--success">合格 ${esc(rateLabel)}</span>`
          : `<span class="md-badge md-badge--warning">0 样本 ${esc(rateLabel)}</span>`);
      const cohortTag = `${batch.question_set_name || "固定问集"} · v${batch.version_number ?? "?"} · ${batch.engine_label || batch.provider || "—"}`;
      const actionBtn = batch.is_archived
        ? `<button class="md-btn md-btn--ghost md-btn--sm" type="button" data-pr-restore-batch="${esc(batchId)}"${archiveBusy ? " disabled" : ""}>恢复</button>`
        : (batch.can_archive
          ? `<button class="md-btn md-btn--secondary md-btn--sm" type="button" data-pr-archive-batch="${esc(batchId)}"${archiveBusy ? " disabled" : ""}>归档测试批</button>`
          : "");
      const checkboxHtml = batch.is_archived
        ? `<span class="pr-batch-archived-mark" aria-hidden="true">—</span>`
        : `<input class="pr-batch-checkbox" type="checkbox" data-pr-batch-checkbox="${esc(batchId)}" data-pr-batch-cohort="${esc(batch.cohort_key || "")}"${checked ? " checked" : ""}${submitBusy || archiveBusy ? " disabled" : ""}>`;
      const reasonLine = batch.is_archived && batch.archive_reason
        ? `<span class="pr-hint">归档原因：${esc(batch.archive_reason)}</span>`
        : "";

      return `<div class="pr-batch-row${batch.is_archived ? " is-archived" : ""}${checked ? " is-selected" : ""}">
        <label class="pr-batch-main">
          ${checkboxHtml}
          <span class="pr-batch-info">
            <span class="pr-batch-meta">
              ${statusBadge}
              <span class="md-code">${esc(batchId)}</span>
              <span class="pr-history-time">${esc(fmtDate(batch.created_at))}</span>
              <span class="pr-hint">${esc(cohortTag)}</span>
            </span>
            ${reasonLine}
          </span>
        </label>
        ${actionBtn ? `<div class="pr-batch-actions">${actionBtn}</div>` : ""}
      </div>`;
    };

    const parts = [];
    if (activeBatches.length > 0) {
      parts.push(activeBatches.map(renderRow).join(""));
    } else {
      parts.push(`<p class="pr-hint">当前切片下暂无未归档监测批次。</p>`);
    }
    if (archivedBatches.length > 0) {
      parts.push(`<details class="pj-more-fields pr-archived-details">
        <summary class="pj-more-summary">
          <span class="pj-more-title">已归档 0 样本故障测试批（${esc(fmtNum(archivedBatches.length))} 批 · 保留审计留痕，不计入战报分母）</span>
        </summary>
        <div class="pr-archived-list">${archivedBatches.map(renderRow).join("")}</div>
      </details>`);
    }

    listEl.innerHTML = parts.join("");
  }

  function toggleBatchSelection(batchId, checked) {
    const id = String(batchId || "").trim();
    if (!id) return;
    const batch = availableBatches.find((b) => String(b.batch_id) === id && !b.is_archived);
    if (!batch) return;

    if (checked) {
      const targetCohort = String(batch.cohort_key || "");
      // 严禁跨口径混选批次：若新勾批次属于不同切片，自动切换仅保留同口径批次。
      for (const existingId of Array.from(selectedBatchIds)) {
        const existing = availableBatches.find((b) => String(b.batch_id) === existingId);
        if (existing && String(existing.cohort_key || "") !== targetCohort) {
          selectedBatchIds.delete(existingId);
        }
      }
      selectedBatchIds.add(id);
      const cohortSelect = byId("periodicReportCohortSelect");
      if (cohortSelect && targetCohort && availableCohorts.some((c) => String(c.cohort_key) === targetCohort)) {
        cohortSelect.value = targetCohort;
        renderBaselineOptions();
      }
    } else {
      selectedBatchIds.delete(id);
    }

    renderBatchPicker();
  }

  async function updateBatchArchiveState(batchId, archived) {
    if (archiveBusy) return false;
    const project = state.selectedProject;
    const projectId = Number(project?.id || 0);
    const id = String(batchId || "").trim();
    if (!projectId || !id) return false;

    const statusNode = byId("periodicReportBatchMessage") || byId("periodicReportMessage");
    const scope = currentScope(project);
    const reqId = ++archiveRequestId;
    archiveBusy = true;
    syncPeriodicReportControls();
    renderBatchPicker();
    showStatus(statusNode, archived ? `正在归档 0 样本测试批 ${id}…` : `正在恢复监测批次 ${id}…`);

    try {
      const response = await api(
        `/api/v1/projects/${encodeURIComponent(projectId)}/periodic-reports/batches/${encodeURIComponent(id)}/archive`,
        {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            archived: Boolean(archived),
            reason: archived ? "基建/代理/误配置导致 0 样本测试批" : "人工取消归档",
          }),
        },
      );
      if (isStaleScope(scope, reqId, archiveRequestId)) {
        return false;
      }
      archiveBusy = false;
      const data = response?.data || {};
      if (Array.isArray(data.available_cohorts)) {
        availableCohorts = data.available_cohorts;
      }
      if (Array.isArray(data.available_batches)) {
        availableBatches = data.available_batches;
      }
      if (archived) {
        selectedBatchIds.delete(id);
      }
      renderCohortOptions();
      renderBatchPicker();
      renderBaselineOptions();
      showStatus(statusNode, response?.message || (archived ? "已归档测试批。" : "已恢复批次。"), "success");
      syncPeriodicReportControls();
      return true;
    } catch (error) {
      if (isStaleScope(scope, reqId, archiveRequestId)) {
        return false;
      }
      archiveBusy = false;
      showStatus(statusNode, errorText(error, archived ? "归档测试批失败。" : "恢复批次失败。"), "danger");
      renderBatchPicker();
      syncPeriodicReportControls();
      return false;
    } finally {
      if (scope === currentScope() && archiveBusy) {
        archiveBusy = false;
        syncPeriodicReportControls();
      }
    }
  }

  function renderBaselineOptions() {
    const select = byId("periodicReportBaselineSelect");
    if (!select) return;

    const previous = String(select.value || "");
    const selectedCohortKey = String(byId("periodicReportCohortSelect")?.value || "");

    const options = [
      `<option value="">不对比上期（仅展示当期冻结数据）</option>`,
      ...reportHistory.map((rep) => {
        const repCohortKey = rep.question_set_version_id && rep.config_version
          ? `${rep.question_set_version_id}:${rep.config_version}`
          : "";
        let tag = repCohortKey ? `切片 #${rep.question_set_version_id}:${rep.config_version}` : "无同口径切片";
        if (selectedCohortKey) {
          tag = repCohortKey === selectedCohortKey ? "同口径可比" : "跨口径（将标不可比）";
        }
        const label = `#${rep.id} ${rep.title || "周期战报"}（${rep.period_start || ""}~${rep.period_end || ""} · ${tag}）`;
        return `<option value="${esc(rep.id)}">${esc(label)}</option>`;
      }),
    ];
    select.innerHTML = options.join("");
    if (previous && reportHistory.some((r) => String(r.id) === previous)) {
      select.value = previous;
    } else {
      select.value = "";
    }
  }

  function renderHistoryList() {
    const wrap = byId("periodicReportHistoryWrap");
    const listEl = byId("periodicReportHistoryList");
    if (!wrap || !listEl) return;

    if (!Array.isArray(reportHistory) || reportHistory.length === 0) {
      wrap.hidden = true;
      listEl.innerHTML = "";
      return;
    }

    wrap.hidden = false;
    listEl.innerHTML = reportHistory.map((item) => {
      const isSelected = Number(selectedReport?.id) === Number(item.id);
      const hasSamples = item.monitoring_status === "ready";
      const badgeTone = hasSamples ? "success" : "warning";
      const badgeText = hasSamples
        ? `合格样本 ${fmtNum(item.qualified_completed_count)}/${fmtNum(item.planned_count)}`
        : (item.monitoring_status_label || "监测缺数 / 无样本");
      const pubText = `真发布 ${fmtNum(item.verified_public_links_count)} · 草稿 ${fmtNum(item.draft_or_unpublished_count)}`;

      return `<div class="pr-history-row${isSelected ? " is-active" : ""}">
        <div class="pr-history-meta">
          <span class="md-badge md-badge--${badgeTone}">${esc(badgeText)}</span>
          <span class="md-code">#${esc(item.id)}</span>
          <span class="pr-history-title">${esc(item.title || "客户周期战报")}</span>
          <span class="md-badge md-badge--neutral">${esc(`${item.period_start || ""} ~ ${item.period_end || ""}`)}</span>
          <span class="pr-history-time">${esc(pubText)} · 冻结于 ${esc(fmtDate(item.generated_at))}</span>
        </div>
        <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-periodic-report-select="${esc(item.id)}"${isSelected ? " disabled" : ""}>${isSelected ? "当前查看" : "查看冻结战报"}</button>
      </div>`;
    }).join("");
  }

  function renderStratumBox(title, stratum) {
    const denom = stratum?.denominator || {};
    const entities = Array.isArray(stratum?.sov?.entities) ? stratum.sov.entities : [];
    const qualified = Number(denom.qualified_completed_count || 0);
    const planned = Number(denom.planned_count || 0);

    if (entities.length === 0) {
      return `<div class="pr-subbox"><h4>${esc(title)}</h4><p class="pr-hint">缺数 / 无样本。</p></div>`;
    }

    const totalMentionsRaw = stratum?.sov?.total_entity_mentions;
    const totalMentions = Number.isFinite(Number(totalMentionsRaw)) && totalMentionsRaw !== null && totalMentionsRaw !== ""
      ? Number(totalMentionsRaw)
      : entities.reduce((sum, ent) => sum + Number(ent?.mentioned_runs_count ?? ent?.mention_count ?? 0), 0);
    const isSmallSample = totalMentions > 0 && totalMentions < 3;
    const smallSampleHint = isSmallSample
      ? `<p class="pr-hint">小样本提示：本组仅检出 ${esc(fmtNum(totalMentions))} 次实体提及，样本 SOV 波动较大，请结合提及率综合判断。</p>`
      : "";

    const rows = entities.map((ent) => {
      const role = ent.entity_type === "brand" ? "本品牌" : "竞品";
      const mentionText = ent.configured
        ? fmtRate(ent.mention_rate, "无样本")
        : "未配置";
      const hits = Number(ent?.mentioned_runs_count ?? ent?.mention_count ?? 0);
      let sovText = ent.configured
        ? fmtRate(ent.sov, "无样本")
        : "未配置";
      if (ent.configured && isSmallSample && hits > 0 && Number(ent.sov) > 0) {
        sovText += `（${hits}/${totalMentions} 次命中 · 小样本）`;
      }
      const citText = Array.isArray(ent.domains) && ent.domains.length > 0
        ? fmtRate(ent.answer_citation_rate, "无样本")
        : "未确认域名";

      return `<tr>
        <td><strong>${esc(ent.name || "—")}</strong> <span class="md-badge md-badge--${ent.entity_type === "brand" ? "primary" : "neutral"}">${esc(role)}</span></td>
        <td>${esc(mentionText)}</td>
        <td>${esc(sovText)}</td>
        <td>${esc(citText)}</td>
      </tr>`;
    }).join("");

    return `<div class="pr-subbox">
      <h4>${esc(title)}</h4>
      <p class="pr-hint">计划 ${esc(fmtNum(planned))} · 合格联网回答 ${esc(fmtNum(qualified))}（样本回答声量，非市场份额）</p>
      ${smallSampleHint}
      <div class="md-tablewrap">
        <table class="md-table">
          <thead><tr><th>实体</th><th>提及率</th><th>样本 SOV</th><th>正文引用率</th></tr></thead>
          <tbody>${rows}</tbody>
        </table>
      </div>
    </div>`;
  }

  function renderSelectedReport(report) {
    selectedReport = report || null;
    const emptyEl = byId("periodicReportEmptyState");
    const resultWrap = byId("periodicReportResultWrap");
    const summaryBar = byId("periodicReportSummaryBar");
    const disclaimersEl = byId("periodicReportDisclaimers");
    const kpiGrid = byId("periodicReportKpiGrid");
    const compBox = byId("periodicReportComparisonBox");
    const sovWrap = byId("periodicReportSovWrap");
    const citWrap = byId("periodicReportCitationsWrap");
    const workWrap = byId("periodicReportWorkWrap");
    const notesWrap = byId("periodicReportNotesWrap");

    renderHistoryList();
    renderBaselineOptions();

    if (!selectedReport) {
      if (emptyEl) emptyEl.hidden = false;
      if (resultWrap) resultWrap.hidden = true;
      syncPeriodicReportControls();
      return;
    }

    if (emptyEl) emptyEl.hidden = true;
    if (resultWrap) resultWrap.hidden = false;

    const payload = selectedReport.snapshot_payload || {};
    const monitoring = payload.monitoring || {};
    const denom = monitoring.denominator || {};
    const cohort = monitoring.cohort || {};
    const work = payload.completed_work || {};
    const pubs = work.publications || {};
    const comparison = payload.comparison || {};
    const disclaimers = payload.disclaimers || {};

    if (summaryBar) {
      const hasData = monitoring.status === "ready";
      const statusLabel = monitoring.status_label || "监测缺数 / 无样本";
      const cohortBadge = cohort.question_set_version_id
        ? `问集 #${cohort.question_set_version_id}${cohort.model ? ` · ${cohort.model}` : ""}`
        : "未绑定固定问集切片";
      summaryBar.innerHTML = `<span class="md-badge md-badge--${hasData ? "success" : "warning"}">${esc(statusLabel)}</span>
        <strong>快照 #${esc(selectedReport.id)} · ${esc(selectedReport.title || "客户周期战报")}</strong>
        <span class="md-badge md-badge--neutral">${esc(`${selectedReport.period_start || ""} 至 ${selectedReport.period_end || ""}`)}</span>
        <span class="md-badge md-badge--neutral">${esc(cohortBadge)}</span>
        <span class="pr-history-time">冻结于 ${esc(fmtDate(selectedReport.generated_at))}</span>`;
    }

    if (disclaimersEl) {
      const auditMeta = [
        cohort.config_version ? `配置版本 ${cohort.config_version}` : "",
        cohort.entity_config_version ? `实体版本 ${cohort.entity_config_version}` : "",
      ].filter(Boolean).join(" · ");
      disclaimersEl.innerHTML = `<details class="pr-audit-details">
        <summary class="pr-audit-summary">
          <span><strong>统计口径：</strong>样本声量（SOV）非市场份额 · API 采样不等同消费端排名 · 缺数诚实标注</span>
          <span class="pr-audit-toggle">展开审计声明</span>
        </summary>
        <div class="pr-audit-body">
          ${auditMeta ? `<div><strong>同口径版本：</strong><span class="md-code">${esc(auditMeta)}</span></div>` : ""}
          <div><strong>统计口径声明：</strong>${esc(disclaimers.sov_scope || "样本回答声量（SOV）非市场份额。")} ${esc(disclaimers.api_sampling_boundary || "供应商联网 API 采样不等同消费端排名。")} ${esc(disclaimers.no_fabricated_effect || "")}</div>
        </div>
      </details>`;
    }

    if (kpiGrid) {
      const unbrandedBrand = (monitoring.strata?.unbranded?.sov?.entities || []).find((e) => e.entity_key === "brand") || {};
      const cards = [
        {
          label: "样本覆盖率（合格 / 计划）",
          value: denom.planned_count > 0
            ? `${fmtRate(denom.coverage_rate)}（${fmtNum(denom.qualified_completed_count)}/${fmtNum(denom.planned_count)}）`
            : "缺数 / 无样本",
          sub: denom.planned_count > 0
            ? `失败 ${fmtNum(denom.failed_count)} · 未知 ${fmtNum(denom.unknown_count)} · 未搜索 ${fmtNum(denom.no_search_count)}`
            : "不做 0% 伪装，不画虚构趋势曲线",
        },
        {
          label: "非品牌词 · 本品牌样本声量 SOV",
          value: fmtRate(unbrandedBrand.sov, "缺数 / 无样本"),
          sub: `非品牌词提及率：${fmtRate(unbrandedBrand.mention_rate, "无样本")}（非市场份额）`,
        },
        {
          label: "真实已公开链接 vs 草稿/未公开",
          value: `${fmtNum(pubs.verified_public_count || 0)} 条已公开`,
          sub: `草稿 / 未公开单列：${fmtNum(pubs.draft_or_unpublished_count || 0)} 条（绝不计入已发布）`,
        },
        {
          label: "已完成交付技能与官网体检",
          value: (() => {
            const se = work.skill_executions || {};
            const legacyAux = (Array.isArray(se.by_skill) ? se.by_skill : [])
              .filter((r) => {
                const sid = String(r?.skill_id || "").toLowerCase();
                return sid === "ai-visibility" || sid.startsWith("ai-assist-");
              })
              .reduce((sum, r) => sum + Number(r?.count || 0), 0);
            const deliveryCount = Math.max(0, Number(se.completed_count || 0) - legacyAux);
            return `技能 ${fmtNum(deliveryCount)} · 体检 ${fmtNum(work.site_audits?.total_count || 0)}`;
          })(),
          sub: `仅计交付技能（不含内部辅助） · 文章新增 ${fmtNum(work.articles?.created_count || 0)} / 修订 ${fmtNum(work.articles?.updated_count || 0)}`,
        },
      ];
      kpiGrid.innerHTML = cards.map((c) => `<div class="pr-kpi-card">
        <span class="pr-kpi-label">${esc(c.label)}</span>
        <strong class="pr-kpi-value">${esc(c.value)}</strong>
        <span class="pr-kpi-sub">${esc(c.sub)}</span>
      </div>`).join("");
    }

    if (compBox) {
      if (!comparison.has_baseline) {
        compBox.innerHTML = `<p class="pr-hint">未指定上期对比战报快照；本期仅呈现当期冻结实测数据。</p>`;
      } else if (!comparison.comparable) {
        compBox.innerHTML = `<div class="pr-warn-box">
          <strong>跨口径不可比（comparable: false）— 已阻断强行做减法</strong>
          <div>对照快照：${esc(comparison.baseline_title || `#${comparison.baseline_report_id}`)} · 原因：${esc(comparison.reason || "问集版本或模型配置不一致。")}</div>
        </div>`;
      } else {
        const d = comparison.deltas || {};
        compBox.innerHTML = `<div class="md-note"><strong>因果审慎提示：</strong>${esc(comparison.causality_disclaimer || "时间上同时变化，不证明单一动作因果。")}（对照上期：${esc(comparison.baseline_title || `#${comparison.baseline_report_id}`)}）</div>
        <div class="md-tablewrap">
          <table class="md-table">
            <thead><tr><th>同口径对比指标</th><th>上期值</th><th>本期值</th><th>变化（pp）</th></tr></thead>
            <tbody>
              <tr><td>样本覆盖率</td><td>${esc(fmtRate(d.denominator?.coverage_rate?.baseline, "无样本"))}</td><td>${esc(fmtRate(d.denominator?.coverage_rate?.current, "无样本"))}</td><td>${fmtDeltaHtml(d.denominator?.coverage_rate?.delta)}</td></tr>
              <tr><td>非品牌词 · 提及率</td><td>${esc(fmtRate(d.unbranded?.brand_mention_rate?.baseline, "无样本"))}</td><td>${esc(fmtRate(d.unbranded?.brand_mention_rate?.current, "无样本"))}</td><td>${fmtDeltaHtml(d.unbranded?.brand_mention_rate?.delta)}</td></tr>
              <tr><td>非品牌词 · 样本 SOV</td><td>${esc(fmtRate(d.unbranded?.brand_sov?.baseline, "无样本"))}</td><td>${esc(fmtRate(d.unbranded?.brand_sov?.current, "无样本"))}</td><td>${fmtDeltaHtml(d.unbranded?.brand_sov?.delta)}</td></tr>
              <tr><td>非品牌词 · 正文引用率</td><td>${esc(fmtRate(d.unbranded?.brand_answer_citation_rate?.baseline, "无样本"))}</td><td>${esc(fmtRate(d.unbranded?.brand_answer_citation_rate?.current, "无样本"))}</td><td>${fmtDeltaHtml(d.unbranded?.brand_answer_citation_rate?.delta)}</td></tr>
            </tbody>
          </table>
        </div>`;
      }
    }

    if (sovWrap) {
      sovWrap.innerHTML = [
        renderStratumBox("非品牌提示词（Unbranded）", monitoring.strata?.unbranded),
        renderStratumBox("含品牌提示词（Branded）", monitoring.strata?.branded),
      ].join("");
    }

    if (citWrap) {
      const boards = monitoring.citation_leaderboards || {};
      const retHosts = (boards.retrieval_hosts || []).slice(0, 6);
      const citHosts = (boards.answer_citation_hosts || []).slice(0, 6);
      const distCats = Array.isArray(payload.platform_distribution?.categories)
        ? payload.platform_distribution.categories
        : [];

      const distBoxHtml = distCats.length === 0
        ? ""
        : `<div class="pr-subbox">
          <h4>多平台第三方信源分布（共 ${esc(fmtNum(payload.platform_distribution?.total_source_hosts || 0))} 个域名）</h4>
          <div class="md-tablewrap">
            <table class="md-table">
              <thead><tr><th>平台类别</th><th>域名数</th><th>检索命中</th><th>正文引用</th><th>占比</th><th>代表站点</th></tr></thead>
              <tbody>${distCats.map((cat) => {
                const topText = (cat.top_hosts || []).map((h) => h.host).filter(Boolean).join("、") || "—";
                return `<tr>
                  <td><strong>${esc(cat.category_label || cat.category_key)}</strong></td>
                  <td>${esc(fmtNum(cat.host_count || 0))}</td>
                  <td>${esc(fmtNum(cat.retrieval_hit_sum || 0))}</td>
                  <td>${esc(fmtNum(cat.answer_citation_hit_sum || 0))}</td>
                  <td>${esc(fmtRate(cat.share_of_host_hits, "—"))}</td>
                  <td>${esc(topText)}</td>
                </tr>`;
              }).join("")}</tbody>
            </table>
          </div>
        </div>`;

      const retList = retHosts.length === 0
        ? `<p class="pr-hint">暂无联网检索参考域名记录。</p>`
        : `<ul class="pr-list">${retHosts.map((h) => `<li><code>${esc(h.host)}</code> · ${esc(h.owner_name || "第三方")} · 命中 ${esc(fmtNum(h.retrieval_run_count))} 次（${esc(fmtRate(h.retrieval_rate, "无样本"))}）</li>`).join("")}</ul>`;

      const citList = citHosts.length === 0
        ? `<p class="pr-hint">暂无已对齐显式正文引用域名（孤立 [1] 角标不冒充正文引用）。</p>`
        : `<ul class="pr-list">${citHosts.map((h) => `<li><code>${esc(h.host)}</code> · ${esc(h.owner_name || "第三方")} · 引用 ${esc(fmtNum(h.answer_citation_run_count))} 次（${esc(fmtRate(h.answer_citation_rate, "无样本"))}）</li>`).join("")}</ul>`;

      citWrap.innerHTML = `${distBoxHtml}<div class="pr-subbox"><h4>检索参考高频域名（Retrieval Sources）</h4>${retList}</div>
        <div class="pr-subbox"><h4>正文引用高频域名（Answer Citations）</h4>${citList}</div>`;
    }

    if (workWrap) {
      const verifiedLinks = Array.isArray(pubs.verified_public_links) ? pubs.verified_public_links : [];
      const draftItems = Array.isArray(pubs.draft_or_unpublished_items) ? pubs.draft_or_unpublished_items : [];

      const verifiedHtml = verifiedLinks.length === 0
        ? `<p class="pr-hint">本周期暂无已核验 http(s) 公开地址的真实已发布记录。</p>`
        : `<ul class="pr-list">${verifiedLinks.slice(0, 12).map((item) => `<li><strong>${esc(item.article_title || "")}</strong>（${esc(item.channel_or_platform || "")}）：${renderSafeLink(item.public_url)}</li>`).join("")}</ul>`;

      const draftHtml = draftItems.length === 0
        ? `<p class="pr-hint">本周期无待公开草稿分发单（本地未公开文章：${esc(fmtNum(work.articles?.draft_or_pending_count || 0))} 篇）。</p>`
        : `<ul class="pr-list">${draftItems.slice(0, 10).map((item) => `<li><strong>${esc(item.article_title || "")}</strong>（${esc(item.channel_or_platform || "")} · <span class="md-code">${esc(item.status || "draft")}</span>）：${esc(item.reason_label || "草稿/未公开，不计入已发布")}</li>`).join("")}</ul>`;

      const backlinks = payload.publication_backlinks || null;
      const factGov = payload.fact_governance || null;
      let governanceHtml = "";
      if (backlinks || factGov) {
        const blSum = backlinks?.summary || {};
        const blItems = Array.isArray(backlinks?.items) ? backlinks.items : [];
        const blCitedList = blItems.filter((it) => it.total_matched_run_count > 0).slice(0, 6);
        const blBox = backlinks
          ? `<div class="pr-subbox">
              <h4>官号与垂媒发稿回链追踪（命中 ${esc(fmtNum(blSum.exact_cited_count || 0))} / ${esc(fmtNum(blSum.published_url_count || 0))} 篇）</h4>
              <p class="pr-hint">正文直引 ${esc(fmtNum(blSum.exact_answer_cited_count || 0))} 篇 · 仅同域名未命中 ${esc(fmtNum(blSum.domain_only_seen_count || 0))} 篇 · 扫描回答 ${esc(fmtNum(blSum.visibility_runs_scanned || 0))} 条</p>
              ${blCitedList.length
                ? `<ul class="pr-list">${blCitedList.map((it) => `<li><strong>${esc(it.article_title || "")}</strong>（${esc(it.platform_label || it.platform_category_label || "")} · ${esc(it.attribution_status_label || "")}）：${renderSafeLink(it.url)}</li>`).join("")}</ul>`
                : `<p class="pr-hint">当前冻结快照暂无精确命中的发稿回链。</p>`}
            </div>`
          : "";
        const audit = factGov?.latest_audit || null;
        const fgBox = factGov
          ? `<div class="pr-subbox">
              <h4>品牌事实口径防漂移治理</h4>
              <p class="pr-hint">生效事实卡 ${esc(fmtNum(factGov.active_ground_truth_count || 0))} 条 · 草稿 ${esc(fmtNum(factGov.draft_count || 0))} 条 · 待重新核验 ${esc(fmtNum(factGov.needs_revalidation_count || 0))} 条</p>
              <p class="pr-hint">${audit
                ? `最近核查 ${esc(fmtNum(audit.checked_runs_count || 0))} 条回答 · 疑似冲突 ${esc(fmtNum(audit.suspected_conflict_count || 0))} 项 · 已确认幻觉 ${esc(fmtNum(audit.confirmed_hallucination_count || 0))} 项 · 已解决 ${esc(fmtNum(audit.resolved_count || 0))} 项`
                : "当前项目尚未执行品牌事实卡幻觉核查。"}</p>
            </div>`
          : "";
        governanceHtml = `<div class="pr-split-grid">${blBox}${fgBox}</div>`;
      }

      workWrap.innerHTML = `<div class="pr-split-grid">
        <div class="pr-subbox"><h4>真实已公开链接（${esc(fmtNum(pubs.verified_public_count || 0))}）</h4>${verifiedHtml}</div>
        <div class="pr-subbox"><h4>草稿 / 未公开单列（${esc(fmtNum(pubs.draft_or_unpublished_count || 0))}）</h4>${draftHtml}</div>
      </div>${governanceHtml}`;
    }

    if (notesWrap) {
      const notes = payload.notes || {};
      const summary = selectedReport.notes_summary ?? notes.summary ?? "";
      const limitations = selectedReport.notes_limitations ?? notes.limitations ?? "";
      const nextActions = selectedReport.notes_next_actions ?? notes.next_actions ?? "";

      notesWrap.innerHTML = `<div class="pr-subbox"><h4>本期行动总结</h4><p class="pr-note-text">${esc(summary || "未填写")}</p></div>
        <div class="pr-subbox"><h4>局限与环境补充</h4><p class="pr-note-text">${esc(limitations || "未填写")}</p></div>
        <div class="pr-subbox"><h4>下期行动计划</h4><p class="pr-note-text">${esc(nextActions || "未填写")}</p></div>`;
    }

    syncPeriodicReportControls();
  }

  function resetPeriodicReportViewForProject(project) {
    const nextProjectId = Number(project?.id || 0);
    const nextScope = currentScope(project);
    const scopeChanged = nextScope !== activeScope || nextProjectId !== activeProjectId;

    if (!scopeChanged) return;

    activeScope = nextScope;
    activeProjectId = nextProjectId;
    listRequestId++;
    detailRequestId++;
    exportRequestId++;
    archiveRequestId++;
    submitBusy = false;
    exportBusy = false;
    archiveBusy = false;
    availableCohorts = [];
    availableBatches = [];
    selectedBatchIds.clear();
    reportHistory = [];
    selectedReport = null;

    const defaults = defaultPeriodDates();
    const startInput = byId("periodicReportStartInput");
    const endInput = byId("periodicReportEndInput");
    const titleInput = byId("periodicReportTitleInput");
    const summaryInput = byId("periodicReportSummaryInput");
    const nextInput = byId("periodicReportNextActionsInput");
    const limitInput = byId("periodicReportLimitationsInput");

    if (startInput) startInput.value = defaults.start;
    if (endInput) endInput.value = defaults.end;
    if (titleInput) titleInput.value = "";
    if (summaryInput) summaryInput.value = "";
    if (nextInput) nextInput.value = "";
    if (limitInput) limitInput.value = "";

    renderCohortOptions();
    renderBatchPicker();
    renderBaselineOptions();
    showStatus(byId("periodicReportMessage"), "");
    showStatus(byId("periodicReportBatchMessage"), "");
    showStatus(byId("periodicReportExportMessage"), "");
    renderSelectedReport(null);
  }

  async function loadProjectPeriodicReports(projectOverride = undefined) {
    const project = projectOverride !== undefined ? projectOverride : state.selectedProject;
    const projectId = Number(project?.id || 0);
    if (!projectId) {
      resetPeriodicReportViewForProject(null);
      return false;
    }

    resetPeriodicReportViewForProject(project);
    const scope = currentScope(project);
    const reqId = ++listRequestId;

    try {
      const response = await api(`/api/v1/projects/${encodeURIComponent(projectId)}/periodic-reports`);
      if (isStaleScope(scope, reqId, listRequestId)) {
        return false;
      }
      availableCohorts = Array.isArray(response?.available_cohorts) ? response.available_cohorts : [];
      availableBatches = Array.isArray(response?.available_batches) ? response.available_batches : [];
      reportHistory = Array.isArray(response?.data) ? response.data : [];
      renderCohortOptions();
      renderBatchPicker();
      renderSelectedReport(response?.latest || null);
      return true;
    } catch (error) {
      if (isStaleScope(scope, reqId, listRequestId)) {
        return false;
      }
      availableCohorts = [];
      availableBatches = [];
      selectedBatchIds.clear();
      reportHistory = [];
      renderCohortOptions();
      renderBatchPicker();
      renderSelectedReport(null);
      showStatus(byId("periodicReportMessage"), errorText(error, "读取项目历史周期战报失败。"), "danger");
      return false;
    }
  }

  async function selectPeriodicReportSnapshot(reportId) {
    const projectId = Number(state.selectedProject?.id || 0);
    const numericId = Number(reportId || 0);
    if (!projectId || !numericId) return false;

    const scope = currentScope();
    const reqId = ++detailRequestId;
    showStatus(byId("periodicReportMessage"), `正在读取冻结战报快照 #${numericId}…`);

    try {
      const response = await api(`/api/v1/projects/${encodeURIComponent(projectId)}/periodic-reports/${encodeURIComponent(numericId)}`);
      if (isStaleScope(scope, reqId, detailRequestId)) {
        return false;
      }
      showStatus(byId("periodicReportMessage"), "");
      showStatus(byId("periodicReportExportMessage"), "");
      renderSelectedReport(response?.data || null);
      return true;
    } catch (error) {
      if (isStaleScope(scope, reqId, detailRequestId)) {
        return false;
      }
      showStatus(byId("periodicReportMessage"), errorText(error, "读取历史战报快照失败。"), "danger");
      return false;
    }
  }

  async function submitPeriodicReportForm(event) {
    event?.preventDefault?.();
    if (submitBusy) return false;

    const project = state.selectedProject;
    const projectId = Number(project?.id || 0);
    if (!projectId) {
      showStatus(byId("periodicReportMessage"), "请先选择一个项目后再生成周期战报。", "warning");
      return false;
    }

    const periodStart = String(byId("periodicReportStartInput")?.value || "").trim();
    const periodEnd = String(byId("periodicReportEndInput")?.value || "").trim();
    if (!periodStart || !periodEnd) {
      showStatus(byId("periodicReportMessage"), "请选择周期开始日期与结束日期。", "warning");
      return false;
    }
    if (periodEnd < periodStart) {
      showStatus(byId("periodicReportMessage"), "周期结束日期不能早于开始日期。", "warning");
      return false;
    }

    const cohortKey = String(byId("periodicReportCohortSelect")?.value || "").trim();
    const baselineRaw = String(byId("periodicReportBaselineSelect")?.value || "").trim();
    const title = String(byId("periodicReportTitleInput")?.value || "").trim();
    const notesSummary = String(byId("periodicReportSummaryInput")?.value || "").trim();
    const notesNextActions = String(byId("periodicReportNextActionsInput")?.value || "").trim();
    const notesLimitations = String(byId("periodicReportLimitationsInput")?.value || "").trim();

    const body = {
      period_start: periodStart,
      period_end: periodEnd,
    };
    if (title) body.title = title;
    if (cohortKey) body.cohort_key = cohortKey;
    if (selectedBatchIds.size > 0) body.batch_ids = Array.from(selectedBatchIds);
    if (baselineRaw) body.baseline_report_id = Number(baselineRaw);
    if (notesSummary) body.notes_summary = notesSummary;
    if (notesNextActions) body.notes_next_actions = notesNextActions;
    if (notesLimitations) body.notes_limitations = notesLimitations;

    const scope = currentScope(project);
    const reqId = ++detailRequestId;

    submitBusy = true;
    syncPeriodicReportControls();
    showStatus(byId("periodicReportMessage"), "正在确定性汇总本项目已入库记录并冻结周期快照（0 次模型调用）…");
    showStatus(byId("periodicReportExportMessage"), "");

    try {
      const response = await api(`/api/v1/projects/${encodeURIComponent(projectId)}/periodic-reports`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(body),
      });
      if (isStaleScope(scope, reqId, detailRequestId)) {
        return false;
      }
      submitBusy = false;
      const created = response?.data || null;
      if (created) {
        reportHistory = [created, ...reportHistory.filter((item) => Number(item.id) !== Number(created.id))];
        renderSelectedReport(created);
      }
      showStatus(byId("periodicReportMessage"), response?.message || "已冻结客户周期战报快照。", "success");
      syncPeriodicReportControls();
      return true;
    } catch (error) {
      if (isStaleScope(scope, reqId, detailRequestId)) {
        return false;
      }
      submitBusy = false;
      showStatus(byId("periodicReportMessage"), errorText(error, "生成客户周期战报失败。"), "danger");
      syncPeriodicReportControls();
      return false;
    } finally {
      if (scope === currentScope() && submitBusy) {
        submitBusy = false;
        syncPeriodicReportControls();
      }
    }
  }

  function triggerBrowserBlobDownload(filename, blob) {
    if (!blob || typeof blob !== "object") {
      throw new Error("未获取到有效的二进制导出对象（Blob 缺失）。");
    }

    if (typeof GEO.downloadBlob === "function") {
      GEO.downloadBlob(filename, blob);
      return;
    }

    const urlApi = typeof URL !== "undefined" ? URL : null;
    if (!urlApi || typeof urlApi.createObjectURL !== "function" || typeof document?.createElement !== "function" || typeof document?.body?.appendChild !== "function") {
      throw new Error("当前浏览器环境缺少 Blob 下载接口（URL.createObjectURL 不可用），无法导出文件。");
    }

    const objectUrl = urlApi.createObjectURL(blob);
    if (!objectUrl) {
      throw new Error("创建浏览器 Blob 下载地址失败，导出未完成。");
    }

    try {
      const link = document.createElement("a");
      link.href = objectUrl;
      link.download = filename;
      document.body.appendChild(link);
      link.click();
      link.remove?.();
    } finally {
      if (typeof urlApi.revokeObjectURL === "function") {
        urlApi.revokeObjectURL(objectUrl);
      }
    }
  }

  async function downloadPeriodicReportExport(format, options = {}) {
    if (exportBusy) return false;
    if (!["html", "csv", "json"].includes(format)) return false;
    const isClientHtml = format === "html" && options?.audience === "client";

    const projectId = Number(state.selectedProject?.id || 0);
    const reportId = Number(selectedReport?.id || 0);
    const statusNode = byId("periodicReportExportMessage") || byId("periodicReportMessage");
    if (!projectId || !reportId) {
      showStatus(statusNode, "请先选择或冻结生成一份周期战报快照。", "warning");
      return false;
    }

    if (typeof fetch !== "function") {
      showStatus(statusNode, "当前浏览器环境缺少受鉴权 fetch 接口，导出失败。", "danger");
      return false;
    }

    const hasCustomBlob = typeof GEO.downloadBlob === "function";
    const hasNativeBlob = typeof URL !== "undefined"
      && URL !== null
      && typeof URL.createObjectURL === "function"
      && typeof document?.createElement === "function"
      && typeof document?.body?.appendChild === "function";

    if (!hasCustomBlob && !hasNativeBlob) {
      showStatus(statusNode, "当前浏览器环境不支持 Blob 文件下载接口，导出失败。", "danger");
      return false;
    }

    const scope = currentScope();
    const reqId = ++exportRequestId;
    const ext = format;
    const fallbackName = isClientHtml
      ? `yanji-geo-client-periodic-report-${reportId}.${ext}`
      : `yanji-geo-periodic-report-${reportId}.${ext}`;
    const querySuffix = isClientHtml ? "?audience=client" : "";
    const url = `/api/v1/projects/${encodeURIComponent(projectId)}/periodic-reports/${encodeURIComponent(reportId)}/export/${encodeURIComponent(format)}${querySuffix}`;

    exportBusy = true;
    syncPeriodicReportControls();
    showStatus(statusNode, `正在导出${isClientHtml ? "客户版战报" : "冻结战报"}（${format.toUpperCase()}）…`);

    try {
      const headers = typeof GEO.authHeaders === "function" ? GEO.authHeaders() : {};
      const response = await fetch(url, {
        method: "GET",
        headers,
        credentials: "same-origin",
      });

      if (isStaleScope(scope, reqId, exportRequestId) || Number(selectedReport?.id) !== reportId) {
        return false;
      }

      if (!response || !response.ok) {
        let message = `导出失败（HTTP ${response?.status ?? "未知"}）`;
        try {
          const errJson = await response?.json?.();
          if (errJson?.message) message = errJson.message;
        } catch {
          // ignore non-json error body
        }
        throw new Error(message);
      }

      if (typeof response.blob !== "function") {
        throw new Error("当前响应不支持 Blob 二进制流读取，导出失败。");
      }

      const disposition = response.headers?.get?.("Content-Disposition") || "";
      const match = disposition.match(/filename="([^"]+)"/i);
      const filename = match?.[1] || fallbackName;
      const blob = await response.blob();

      if (isStaleScope(scope, reqId, exportRequestId) || Number(selectedReport?.id) !== reportId) {
        return false;
      }

      triggerBrowserBlobDownload(filename, blob);
      showStatus(statusNode, `已导出 ${filename}。`, "success");
      return true;
    } catch (error) {
      if (!isStaleScope(scope, reqId, exportRequestId)) {
        showStatus(statusNode, errorText(error, "导出周期战报文件失败。"), "danger");
      }
      return false;
    } finally {
      exportBusy = false;
      if (scope === currentScope()) {
        syncPeriodicReportControls();
      }
    }
  }

  function bindPeriodicReportControls() {
    const section = byId("projectPeriodicReportSection");
    if (!section || section.dataset?.periodicReportBound === "1") return;
    if (section.dataset) section.dataset.periodicReportBound = "1";

    byId("periodicReportForm")?.addEventListener("submit", submitPeriodicReportForm);
    byId("periodicReportReloadButton")?.addEventListener("click", () => {
      void loadProjectPeriodicReports();
    });
    byId("periodicReportCohortSelect")?.addEventListener("change", () => {
      renderBatchPicker();
      renderBaselineOptions();
    });
    byId("periodicReportBatchList")?.addEventListener("change", (event) => {
      const checkbox = event.target?.closest?.("[data-pr-batch-checkbox]")
        || (event.target?.dataset?.prBatchCheckbox ? event.target : null);
      if (checkbox) {
        toggleBatchSelection(checkbox.dataset.prBatchCheckbox, Boolean(checkbox.checked));
      }
    });
    byId("periodicReportBatchList")?.addEventListener("click", (event) => {
      const archiveBtn = event.target?.closest?.("[data-pr-archive-batch]");
      if (archiveBtn) {
        void updateBatchArchiveState(archiveBtn.dataset.prArchiveBatch, true);
        return;
      }
      const restoreBtn = event.target?.closest?.("[data-pr-restore-batch]");
      if (restoreBtn) {
        void updateBatchArchiveState(restoreBtn.dataset.prRestoreBatch, false);
      }
    });
    byId("periodicReportHistoryList")?.addEventListener("click", (event) => {
      const btn = event.target?.closest?.("[data-periodic-report-select]");
      if (btn) {
        void selectPeriodicReportSnapshot(btn.dataset.periodicReportSelect);
      }
    });

    byId("periodicReportExportClientHtmlButton")?.addEventListener("click", () => {
      void downloadPeriodicReportExport("html", { audience: "client" });
    });
    byId("periodicReportExportHtmlButton")?.addEventListener("click", () => {
      void downloadPeriodicReportExport("html");
    });
    byId("periodicReportExportCsvButton")?.addEventListener("click", () => {
      void downloadPeriodicReportExport("csv");
    });
    byId("periodicReportExportJsonButton")?.addEventListener("click", () => {
      void downloadPeriodicReportExport("json");
    });
  }

  const baseRenderProjectHome = GEO.renderProjectHome;
  if (typeof baseRenderProjectHome === "function") {
    GEO.renderProjectHome = function wrappedPeriodicReportProjectHome(project) {
      const result = baseRenderProjectHome.apply(this, arguments);
      void loadProjectPeriodicReports(project);
      return result;
    };
  }

  bindPeriodicReportControls();
  if (state.selectedProject?.id) {
    void loadProjectPeriodicReports(state.selectedProject);
  } else {
    const defaults = defaultPeriodDates();
    const startInput = byId("periodicReportStartInput");
    const endInput = byId("periodicReportEndInput");
    if (startInput && !startInput.value) startInput.value = defaults.start;
    if (endInput && !endInput.value) endInput.value = defaults.end;
    syncPeriodicReportControls();
  }

  Object.assign(GEO, {
    loadProjectPeriodicReports,
    selectPeriodicReportSnapshot,
    submitPeriodicReportForm,
    togglePeriodicReportBatch: toggleBatchSelection,
    updatePeriodicReportBatchArchive: updateBatchArchiveState,
    downloadPeriodicReportExport,
    renderSelectedPeriodicReport: renderSelectedReport,
    bindPeriodicReportControls,
  });
})();
