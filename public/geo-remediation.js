/* ============================================================================
   GEO-03：趋势纠偏与内容翻新闭环工作区
   独立挂载于主工作台项目主页（#projectRemediationSection），依赖 window.GEO。
   严守：零自动模型调用、绝不自动公开发布、同口径对比与版本分段守卫、
         切项目/工作区/账号丢弃迟到响应、外链 http(s) 校验、零内联样式。
   ============================================================================ */
(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO) return;

  const { state, api } = GEO;
  const byId = (id) => document.getElementById(id);

  let activeScope = "";
  let activeProjectId = 0;
  let diffRequestId = 0;
  let briefsRequestId = 0;

  let briefCreateBusy = false;
  let briefActionBusy = false;
  let retestBusy = false;

  let diffPayload = null;
  let briefsList = [];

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
      return `<span class="rm-hint">[非公开 http(s) 链接已拦截]</span>`;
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

  const MENTION_CHANGE_LABELS = {
    gained: "新增提及",
    lost: "提及流失",
    retained: "保持提及",
    still_absent: "仍未提及",
    incomparable_segmented: "口径变化（已分段）",
  };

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

  const ARTICLE_STATUS_LABELS = {
    draft: "草稿",
    editing: "编辑中",
    pending: "待审核",
    approved: "已审核",
    published: "已发布",
    recycled: "回收站",
  };

  const BRIEF_STATUS_LABELS = {
    draft: "待人工确认",
    confirmed: "已确认待改文",
    in_refinement: "内容优化中",
    ready_for_retest: "待复测",
    retested: "已完成复测",
  };

  function mentionChangeLabel(code) {
    const key = String(code || "incomparable_segmented");
    return MENTION_CHANGE_LABELS[key] || key;
  }

  function ruleCodeLabel(code) {
    const key = String(code || "");
    return RULE_CODE_LABELS[key] || key || "规则核查";
  }

  function articleStatusLabel(status) {
    const key = String(status || "");
    return ARTICLE_STATUS_LABELS[key] || key;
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

  function syncControls() {
    const disabled = activeProjectId <= 0;
    const reloadBtn = byId("remediationReloadButton");
    const cmpBtn = byId("remediationCompareButton");
    if (reloadBtn) reloadBtn.disabled = disabled;
    if (cmpBtn) cmpBtn.disabled = disabled;
  }

  function renderBatchSelectors() {
    const batches = Array.isArray(diffPayload?.available_batches) ? diffPayload.available_batches : [];
    const baseSel = byId("remediationBaselineBatchSelect");
    const curSel = byId("remediationCurrentBatchSelect");
    const buildOptions = (placeholder, selectedId) => {
      const opts = [`<option value="">${esc(placeholder)}</option>`];
      batches.forEach((b) => {
        const sel = String(selectedId || "") === String(b.batch_id) ? " selected" : "";
        const label = `${b.batch_id} · 问集v${b.question_set_version_id || "?"} · ${b.config_version || "无配置版本"} · 合格 ${b.qualified_completed_count}`;
        opts.push(`<option value="${esc(b.batch_id)}"${sel}>${esc(label)}</option>`);
      });
      return opts.join("");
    };
    if (baseSel) baseSel.innerHTML = buildOptions("自动选取最新同口径上期批次", diffPayload?.baseline_batch?.batch_id || "");
    if (curSel) curSel.innerHTML = buildOptions("自动选取最新同口径本期批次", diffPayload?.current_batch?.batch_id || "");
  }

  function renderDiffSection() {
    renderBatchSelectors();
    const banner = byId("remediationIncomparableBanner");
    const emptyNode = byId("remediationInsightsEmpty");
    const listNode = byId("remediationInsightsList");
    const conflictsWrap = byId("remediationFactConflictsWrap");
    const conflictsList = byId("remediationFactConflictsList");

    const reasons = Array.isArray(diffPayload?.incomparable_reasons) ? diffPayload.incomparable_reasons : [];
    if (banner) {
      if (diffPayload?.mode === "period_diff" && diffPayload?.comparable === false && reasons.length) {
        banner.hidden = false;
        banner.textContent = `所选两期批次不可直接对比（已分段，绝不拼算假趋势）：${reasons.join(" ")}`;
      } else {
        banner.hidden = true;
        banner.textContent = "";
      }
    }

    const insights = Array.isArray(diffPayload?.insights) ? diffPayload.insights : [];
    if (!insights.length) {
      if (emptyNode) emptyNode.hidden = false;
      if (listNode) {
        listNode.hidden = true;
        listNode.innerHTML = "";
      }
    } else {
      if (emptyNode) emptyNode.hidden = true;
      if (listNode) {
        listNode.hidden = false;
        listNode.innerHTML = insights.map((item, idx) => {
          const curEx = item.current_evidence?.answer_excerpt || "";
          const baseEx = item.baseline_evidence?.answer_excerpt || "";
          const badgeTone = item.insight_type === "brand_mention_lost" || item.insight_type === "brand_citation_lost"
            ? "md-badge--danger"
            : "md-badge--warning";
          return `<article class="rm-card">
            <div class="rm-card-head">
              <div class="rm-card-badges">
                <span class="md-badge ${badgeTone}">${esc(item.insight_label || item.insight_type)}</span>
                <span class="rm-hint">问集版本 #${esc(item.question_set_version_id || "—")} · 配置 ${esc(item.config_version || "—")}</span>
              </div>
              <button class="md-btn md-btn--primary md-btn--sm" type="button" data-rm-draft-insight="${idx}">选定并起草简报</button>
            </div>
            <div class="rm-card-title">${esc(item.target_question)}</div>
            <div class="rm-card-meta">${esc(item.diagnosis_summary)}</div>
            ${baseEx ? `<blockquote class="rm-excerpt">上期回答摘录：${esc(cleanExcerpt(baseEx))}</blockquote>` : ""}
            ${curEx ? `<blockquote class="rm-excerpt">本期回答摘录：${esc(cleanExcerpt(curEx))}</blockquote>` : ""}
          </article>`;
        }).join("");
      }
    }

    const conflicts = Array.isArray(diffPayload?.fact_conflicts) ? diffPayload.fact_conflicts : [];
    if (conflictsWrap && conflictsList) {
      if (!conflicts.length) {
        conflictsWrap.hidden = true;
        conflictsList.innerHTML = "";
      } else {
        conflictsWrap.hidden = false;
        conflictsList.innerHTML = conflicts.map((c) => {
          const snap = c.expected_fact_snapshot || {};
          return `<article class="rm-card">
            <div class="rm-card-head">
              <div class="rm-card-badges">
                <span class="md-badge md-badge--danger">幻觉冲突 #${esc(c.id)}</span>
                <span class="rm-hint">事实 v${esc(c.fact_version_number)} · ${esc(ruleCodeLabel(c.rule_code))}</span>
              </div>
              <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-rm-draft-conflict="${esc(c.id)}">转为纠偏简报</button>
            </div>
            <div class="rm-card-title">${esc(snap.subject || "")} · ${esc(snap.predicate || "")}：${esc(snap.fact_value || "")}</div>
            ${c.answer_excerpt ? `<blockquote class="rm-excerpt">${esc(cleanExcerpt(c.answer_excerpt))}</blockquote>` : ""}
          </article>`;
        }).join("");
      }
    }
  }

  function briefStatusBadge(status, label) {
    const resolvedLabel = label || BRIEF_STATUS_LABELS[status] || "待人工确认";
    if (status === "retested") return `<span class="md-badge md-badge--success">${esc(resolvedLabel)}</span>`;
    if (status === "confirmed" || status === "in_refinement" || status === "ready_for_retest") {
      return `<span class="md-badge md-badge--primary">${esc(resolvedLabel)}</span>`;
    }
    return `<span class="md-badge md-badge--neutral">${esc(resolvedLabel)}</span>`;
  }

  function renderBriefsSection() {
    const emptyNode = byId("remediationBriefsEmpty");
    const listNode = byId("remediationBriefsList");
    if (!briefsList.length) {
      if (emptyNode) emptyNode.hidden = false;
      if (listNode) {
        listNode.hidden = true;
        listNode.innerHTML = "";
      }
      return;
    }

    if (emptyNode) emptyNode.hidden = true;
    if (!listNode) return;
    listNode.hidden = false;

    const articles = Array.isArray(diffPayload?.articles) ? diffPayload.articles : [];
    const batches = Array.isArray(diffPayload?.available_batches) ? diffPayload.available_batches : [];

    listNode.innerHTML = briefsList.map((brief) => {
      const articleOpts = [`<option value="">暂不关联文章</option>`].concat(
        articles.map((a) => {
          const sel = Number(brief.target_article_id) === Number(a.id) ? " selected" : "";
          return `<option value="${esc(a.id)}"${sel}>#${esc(a.id)} · ${esc(a.title)}（v${esc(a.version)} · ${esc(articleStatusLabel(a.status))}）</option>`;
        }),
      ).join("");

      const retestBatchOpts = [`<option value="">选择新一轮复测批次</option>`].concat(
        batches
          .filter((b) => String(b.batch_id) !== String(brief.current_batch_id || brief.baseline_batch_id || ""))
          .map((b) => `<option value="${esc(b.batch_id)}">${esc(b.batch_id)} · 问集v${esc(b.question_set_version_id || "?")} · ${esc(b.config_version || "无配置")}</option>`),
      ).join("");

      const retestsHtml = Array.isArray(brief.retests) && brief.retests.length
        ? `<div class="rm-retests-list">${brief.retests.map((rt) => {
            const cmpBadge = rt.comparable
              ? `<span class="md-badge md-badge--success">同口径可比</span>`
              : `<span class="md-badge md-badge--warning">口径变化 · 已分段</span>`;
            const changeLabel = mentionChangeLabel(rt.delta_summary?.mention_status_change || "incomparable_segmented");
            return `<div class="rm-retest-item">
              <div class="rm-card-badges">
                ${cmpBadge}
                <strong>复测批次 ${esc(rt.retest_batch_id)}</strong>
                <span class="rm-hint">提及变化：${esc(changeLabel)} · 文章版本：${rt.article_version_after ? `v${esc(rt.article_version_after)}` : "未登记"} · ${esc(fmtDate(rt.recorded_at))}</span>
              </div>
              <div class="rm-card-meta">${esc(rt.comparability_note || "")}</div>
              ${rt.after_snapshot?.answer_excerpt ? `<blockquote class="rm-excerpt">复测回答摘录：${esc(cleanExcerpt(rt.after_snapshot.answer_excerpt))}</blockquote>` : ""}
            </div>`;
          }).join("")}</div>`
        : "";

      return `<article class="rm-card" data-brief-id="${esc(brief.id)}">
        <div class="rm-card-head">
          <div class="rm-card-badges">
            ${briefStatusBadge(brief.status, brief.status_label)}
            <span class="md-badge md-badge--neutral">${esc(brief.insight_label || brief.insight_type)}</span>
            <span class="rm-hint">#${esc(brief.id)} · 问集v${esc(brief.question_set_version_id || "—")} · ${esc(brief.config_version || "—")}</span>
          </div>
          <div class="rm-card-actions">
            ${brief.status === "draft" ? `<button class="md-btn md-btn--primary md-btn--sm" type="button" data-rm-confirm="${esc(brief.id)}" data-rm-action="confirm">人工确认简报</button>` : ""}
            <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-rm-open-refiner="${esc(brief.id)}">预填内容优化技能</button>
            <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-rm-open-retest="${esc(brief.id)}">按同问集发起复测</button>
            <button class="md-btn md-btn--ghost md-btn--sm" type="button" data-rm-delete="${esc(brief.id)}">删除</button>
          </div>
        </div>
        <div class="rm-card-title">${esc(brief.title)}</div>
        <div class="rm-card-meta">目标问题：${esc(brief.target_question)}</div>
        <div class="rm-card-meta">${esc(brief.diagnosis_summary)}</div>
        ${brief.published_url ? `<div class="rm-card-meta">已登记公开链接：${renderSafeLink(brief.published_url)}</div>` : ""}
        <div class="rm-inline-row">
          <select class="md-input rm-inline-select" data-rm-article-select="${esc(brief.id)}">${articleOpts}</select>
          <input class="md-input rm-inline-input" type="number" min="1" data-rm-version-after="${esc(brief.id)}" value="${esc(brief.target_article_version_after ?? "")}" placeholder="修订后版本号（选填）">
          <input class="md-input rm-inline-input" type="text" data-rm-published-url="${esc(brief.id)}" value="${esc(safeHttpUrl(brief.published_url) || "")}" placeholder="真实公开 URL（选填，草稿勿填）">
          <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-rm-save-link="${esc(brief.id)}">保存文章关联</button>
        </div>
        <div class="rm-inline-row">
          <select class="md-input rm-inline-select" data-rm-retest-batch="${esc(brief.id)}">${retestBatchOpts}</select>
          <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-rm-record-retest="${esc(brief.id)}">绑定复测批次并冻结对照</button>
        </div>
        ${retestsHtml}
      </article>`;
    }).join("");
  }

  async function loadProjectRemediation(projectOverride = null, queryOverride = null) {
    const project = projectOverride || state.selectedProject;
    const projectId = Number(project?.id || 0);
    const scope = currentScope(project);

    if (scope !== activeScope) {
      activeScope = scope;
      activeProjectId = projectId;
      diffPayload = null;
      briefsList = [];
      diffRequestId++;
      briefsRequestId++;
      renderDiffSection();
      renderBriefsSection();
      showStatus(byId("remediationDiffMessage"), "", "neutral");
      showStatus(byId("remediationBriefsMessage"), "", "neutral");
    }

    syncControls();
    if (projectId <= 0) return null;

    const reqDiff = ++diffRequestId;
    const reqBriefs = ++briefsRequestId;
    const params = new URLSearchParams();
    if (queryOverride?.baseline_batch_id) params.set("baseline_batch_id", queryOverride.baseline_batch_id);
    if (queryOverride?.current_batch_id) params.set("current_batch_id", queryOverride.current_batch_id);
    const qs = params.toString() ? `?${params.toString()}` : "";

    try {
      const [diffRes, briefsRes] = await Promise.all([
        api(`/api/v1/projects/${projectId}/remediation/diff${qs}`),
        api(`/api/v1/projects/${projectId}/remediation/briefs`),
      ]);

      if (isStaleScope(scope, reqDiff, diffRequestId) || isStaleScope(scope, reqBriefs, briefsRequestId)) {
        return null;
      }

      diffPayload = diffRes || null;
      briefsList = Array.isArray(briefsRes?.data) ? briefsRes.data : [];
      renderDiffSection();
      renderBriefsSection();
      if (typeof GEO.syncProjectHomeFactMetric === "function") {
        const activeBriefs = briefsList.filter((b) => b.status !== "closed" && b.status !== "archived").length;
        GEO.syncProjectHomeFactMetric(activeProjectId, { activeBriefs });
      }
      return { diff: diffPayload, briefs: briefsList };
    } catch (error) {
      if (!isStaleScope(scope, reqDiff, diffRequestId)) {
        showStatus(byId("remediationDiffMessage"), errorText(error, "加载趋势纠偏闭环失败。"), "danger");
      }
      return null;
    } finally {
      syncControls();
    }
  }

  async function createBriefFromInsightIndex(index) {
    if (briefCreateBusy || activeProjectId <= 0) return false;
    const item = (diffPayload?.insights || [])[Number(index)];
    if (!item) return false;

    const scope = currentScope();
    const projectId = activeProjectId;
    briefCreateBusy = true;
    showStatus(byId("remediationBriefsMessage"), "正在创建待审纠偏简报…", "neutral");
    try {
      const res = await api(`/api/v1/projects/${projectId}/remediation/briefs`, {
        method: "POST",
        body: {
          source_type: item.source_type,
          insight_type: item.insight_type,
          question_set_id: item.question_set_id,
          question_set_version_id: item.question_set_version_id,
          config_version: item.config_version,
          question_item_key: item.question_item_key,
          target_question: item.target_question,
          baseline_batch_id: item.baseline_batch_id,
          current_batch_id: item.current_batch_id,
          engine_key: item.engine_key,
          diagnosis_summary: item.diagnosis_summary,
        },
      });
      if (scope !== currentScope()) return false;
      showStatus(byId("remediationBriefsMessage"), res?.message || "已创建待审简报。", "success");
      await loadProjectRemediation();
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("remediationBriefsMessage"), errorText(error, "创建纠偏简报失败。"), "danger");
      }
      return false;
    } finally {
      briefCreateBusy = false;
    }
  }

  async function createBriefFromFactConflict(conflictId) {
    if (briefCreateBusy || activeProjectId <= 0) return false;
    const scope = currentScope();
    const projectId = activeProjectId;
    briefCreateBusy = true;
    showStatus(byId("remediationBriefsMessage"), "正在从幻觉冲突卡生成待审简报…", "neutral");
    try {
      const res = await api(`/api/v1/projects/${projectId}/remediation/briefs`, {
        method: "POST",
        body: {
          source_type: "fact_conflict",
          insight_type: "hallucination_conflict",
          fact_conflict_id: Number(conflictId),
        },
      });
      if (scope !== currentScope()) return false;
      showStatus(byId("remediationBriefsMessage"), res?.message || "已从幻觉冲突卡生成待审简报。", "success");
      await loadProjectRemediation();
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("remediationBriefsMessage"), errorText(error, "从冲突卡创建简报失败。"), "danger");
      }
      return false;
    } finally {
      briefCreateBusy = false;
    }
  }

  async function transitionBriefStatus(briefId, action) {
    if (briefActionBusy || activeProjectId <= 0) return false;
    const scope = currentScope();
    const projectId = activeProjectId;
    briefActionBusy = true;
    try {
      const res = await api(`/api/v1/projects/${projectId}/remediation/briefs/${Number(briefId)}/confirm`, {
        method: "POST",
        body: { action },
      });
      if (scope !== currentScope()) return false;
      showStatus(byId("remediationBriefsMessage"), res?.message || "已更新简报状态。", "success");
      await loadProjectRemediation();
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("remediationBriefsMessage"), errorText(error, "更新简报状态失败。"), "danger");
      }
      return false;
    } finally {
      briefActionBusy = false;
    }
  }

  async function saveBriefArticleLink(briefId) {
    if (briefActionBusy || activeProjectId <= 0) return false;
    const scope = currentScope();
    const projectId = activeProjectId;
    const artSel = document.querySelector?.(`[data-rm-article-select="${Number(briefId)}"]`);
    const verInput = document.querySelector?.(`[data-rm-version-after="${Number(briefId)}"]`);
    const urlInput = document.querySelector?.(`[data-rm-published-url="${Number(briefId)}"]`);

    const body = {
      target_article_id: artSel?.value ? Number(artSel.value) : null,
      target_article_version_after: verInput?.value ? Number(verInput.value) : null,
      published_url: String(urlInput?.value || "").trim() || null,
    };

    briefActionBusy = true;
    try {
      const res = await api(`/api/v1/projects/${projectId}/remediation/briefs/${Number(briefId)}`, {
        method: "PATCH",
        body,
      });
      if (scope !== currentScope()) return false;
      showStatus(byId("remediationBriefsMessage"), res?.message || "已保存关联文章与版本。", "success");
      await loadProjectRemediation();
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("remediationBriefsMessage"), errorText(error, "保存文章关联失败。"), "danger");
      }
      return false;
    } finally {
      briefActionBusy = false;
    }
  }

  async function recordBriefRetest(briefId) {
    if (retestBusy || activeProjectId <= 0) return false;
    const scope = currentScope();
    const projectId = activeProjectId;
    const batchSel = document.querySelector?.(`[data-rm-retest-batch="${Number(briefId)}"]`);
    const retestBatchId = String(batchSel?.value || "").trim();
    if (!retestBatchId) {
      showStatus(byId("remediationBriefsMessage"), "请先在下拉框中选择新一轮监测复测批次。", "warning");
      return false;
    }

    retestBusy = true;
    try {
      const res = await api(`/api/v1/projects/${projectId}/remediation/briefs/${Number(briefId)}/retests`, {
        method: "POST",
        body: { retest_batch_id: retestBatchId },
      });
      if (scope !== currentScope()) return false;
      showStatus(byId("remediationBriefsMessage"), res?.message || "已冻结复测对照快照。", "success");
      await loadProjectRemediation();
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("remediationBriefsMessage"), errorText(error, "绑定复测批次失败。"), "danger");
      }
      return false;
    } finally {
      retestBusy = false;
    }
  }

  async function deleteBrief(briefId) {
    if (briefActionBusy || activeProjectId <= 0) return false;
    const scope = currentScope();
    const projectId = activeProjectId;
    briefActionBusy = true;
    try {
      const res = await api(`/api/v1/projects/${projectId}/remediation/briefs/${Number(briefId)}`, {
        method: "DELETE",
      });
      if (scope !== currentScope()) return false;
      showStatus(byId("remediationBriefsMessage"), res?.message || "已删除简报。", "success");
      await loadProjectRemediation();
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("remediationBriefsMessage"), errorText(error, "删除简报失败。"), "danger");
      }
      return false;
    } finally {
      briefActionBusy = false;
    }
  }

  /**
   * 仅预填现有「内容优化（yao-geo-content-refiner）」技能表单，绝不自动提交模型调用。
   */
  function openContentRefinerFromBrief(briefId) {
    const brief = briefsList.find((b) => Number(b.id) === Number(briefId));
    if (!brief) return false;
    if (typeof GEO.selectRecommendedSkill === "function") {
      GEO.selectRecommendedSkill({ id: "yao-geo-content-refiner", name: "内容优化" });
    } else if (typeof GEO.openWorkspaceView === "function") {
      GEO.openWorkspaceView("skill");
    }
    setTimeout(() => {
      const articleInput = document.querySelector?.('#skillBriefForm [name="article_id"]');
      const goalsInput = document.querySelector?.('#skillBriefForm [name="optimization_goals"]');
      if (articleInput && brief.target_article_id) {
        articleInput.value = String(brief.target_article_id);
      }
      if (goalsInput && brief.optimization_goals) {
        goalsInput.value = String(brief.optimization_goals);
      }
    }, 0);
    showStatus(byId("remediationBriefsMessage"), "已跳转并预填「内容优化」技能表单；请核对预算后手动点击运行。", "neutral");
    return true;
  }

  /**
   * 跳转既有 AI 可见性监测页预选原固定问集，由用户确认预算后手动发起新一轮复测。
   */
  function openCohortRetestPage(briefId) {
    const brief = briefsList.find((b) => Number(b.id) === Number(briefId));
    if (!brief || activeProjectId <= 0) return false;
    const target = new URL("/visibility", window.location.origin);
    target.searchParams.set("project_id", String(activeProjectId));
    if (brief.question_set_id) {
      target.searchParams.set("question_set_id", String(brief.question_set_id));
    }
    target.searchParams.set("retest_brief_id", String(brief.id));
    window.location.assign(target.toString());
    return true;
  }

  function bindRemediationControls() {
    const section = byId("projectRemediationSection");
    if (!section || section.dataset?.remediationBound === "1") return;
    if (section.dataset) section.dataset.remediationBound = "1";

    byId("remediationReloadButton")?.addEventListener("click", () => {
      void loadProjectRemediation();
    });
    byId("remediationDiffForm")?.addEventListener("submit", (event) => {
      if (event?.preventDefault) event.preventDefault();
      void loadProjectRemediation(null, {
        baseline_batch_id: String(byId("remediationBaselineBatchSelect")?.value || "").trim(),
        current_batch_id: String(byId("remediationCurrentBatchSelect")?.value || "").trim(),
      });
    });
    byId("remediationInsightsList")?.addEventListener("click", (event) => {
      const btn = event.target?.closest?.("[data-rm-draft-insight]");
      if (btn) void createBriefFromInsightIndex(btn.dataset.rmDraftInsight);
    });
    byId("remediationFactConflictsList")?.addEventListener("click", (event) => {
      const btn = event.target?.closest?.("[data-rm-draft-conflict]");
      if (btn) void createBriefFromFactConflict(btn.dataset.rmDraftConflict);
    });
    byId("remediationBriefsList")?.addEventListener("click", (event) => {
      const confirmBtn = event.target?.closest?.("[data-rm-confirm]");
      if (confirmBtn) {
        void transitionBriefStatus(confirmBtn.dataset.rmConfirm, confirmBtn.dataset.rmAction);
        return;
      }
      const refinerBtn = event.target?.closest?.("[data-rm-open-refiner]");
      if (refinerBtn) {
        openContentRefinerFromBrief(refinerBtn.dataset.rmOpenRefiner);
        return;
      }
      const retestNavBtn = event.target?.closest?.("[data-rm-open-retest]");
      if (retestNavBtn) {
        openCohortRetestPage(retestNavBtn.dataset.rmOpenRetest);
        return;
      }
      const saveBtn = event.target?.closest?.("[data-rm-save-link]");
      if (saveBtn) {
        void saveBriefArticleLink(saveBtn.dataset.rmSaveLink);
        return;
      }
      const recordRetestBtn = event.target?.closest?.("[data-rm-record-retest]");
      if (recordRetestBtn) {
        void recordBriefRetest(recordRetestBtn.dataset.rmRecordRetest);
        return;
      }
      const delBtn = event.target?.closest?.("[data-rm-delete]");
      if (delBtn) {
        void deleteBrief(delBtn.dataset.rmDelete);
      }
    });
  }

  const baseRenderProjectHome = GEO.renderProjectHome;
  if (typeof baseRenderProjectHome === "function") {
    GEO.renderProjectHome = function wrappedRemediationProjectHome(project) {
      const result = baseRenderProjectHome.apply(this, arguments);
      void loadProjectRemediation(project);
      return result;
    };
  }

  bindRemediationControls();
  if (state.selectedProject?.id) {
    void loadProjectRemediation(state.selectedProject);
  } else {
    syncControls();
  }

  Object.assign(GEO, {
    loadProjectRemediation,
    createBriefFromInsightIndex,
    createBriefFromFactConflict,
    transitionBriefStatus,
    saveBriefArticleLink,
    recordBriefRetest,
    openContentRefinerFromBrief,
    openCohortRetestPage,
    bindRemediationControls,
  });
})();
