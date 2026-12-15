/* ============================================================================
   GEO 工作台 · 报告 Markdown 排版、阶段抽屉结果直达与技能表单引导（geo-workbench-ux.js）

   独立增强模块（不增加热点文件行数）：
     1. 安全 XSS 防护的 Markdown 报告渲染器（标题、GFM 表格、列表、引用、代码块、粗体/行内代码）；
     2. 项目工作台阶段抽屉展示该阶段已完成的报告清单与直达链接，避免切换页面后“找不到结果”；
     3. 技能表单新手安心提示与选填高级项自动折叠（已预填值时自动展开，不破坏现有表单与脚本）。
   ============================================================================ */
(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO) return;
  const { api, state, escapeHtml } = GEO;

  // ═══════════════════════════════════════════════
  // 1. Safe Markdown renderer for non-JSON reports
  // ═══════════════════════════════════════════════

  function localizeExecutionError(raw) {
    const text = String(raw ?? "").trim();
    if (!text) return "";
    if (text === "Skill execution failed. Please review the brief and try again."
      || text === "Skill execution failed. Please try again or contact support.") {
      return "技能执行未完成，请核对输入信息与模型连接状态后重试。";
    }
    return text;
  }

  function formatExcerptPlainText(raw) {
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

  function formatInlineMarkdown(raw) {
    let text = escapeHtml(String(raw ?? ""));
    text = text.replace(/`([^`\n]+)`/g, "<code>$1</code>");
    text = text.replace(/\*\*([^*\n]+)\*\*/g, "<strong>$1</strong>");
    return text;
  }

  function splitTableRow(line) {
    let trimmed = line.trim();
    if (trimmed.startsWith("|")) trimmed = trimmed.slice(1);
    if (trimmed.endsWith("|")) trimmed = trimmed.slice(0, -1);
    return trimmed.split("|").map((cell) => cell.trim());
  }

  function isTableSeparator(line) {
    const trimmed = line.trim();
    if (!trimmed.includes("-") || !trimmed.includes("|")) return false;
    return /^\|?[\s:|\-]+\|?$/.test(trimmed) && splitTableRow(trimmed).every((cell) => /^:?-{2,}:?$/.test(cell));
  }

  function renderMarkdownReportHtml(markdown) {
    const source = String(markdown ?? "").replace(/\r\n?/g, "\n").trim();
    if (!source) return "";
    const lines = source.split("\n");
    const out = ['<div class="report-doc report-markdown-doc">'];
    let i = 0;

    while (i < lines.length) {
      const line = lines[i];
      const trimmed = line.trim();
      if (!trimmed) {
        i++;
        continue;
      }

      // Fenced code block
      if (trimmed.startsWith("```")) {
        const codeLines = [];
        i++;
        while (i < lines.length && !lines[i].trim().startsWith("```")) {
          codeLines.push(lines[i]);
          i++;
        }
        if (i < lines.length) i++;
        out.push(`<pre class="execution-output">${escapeHtml(codeLines.join("\n"))}</pre>`);
        continue;
      }

      // Horizontal rule
      if (/^(?:---+|\*\*\*+|___+)$/.test(trimmed)) {
        out.push("<hr>");
        i++;
        continue;
      }

      // Headings (# to ####)
      const heading = trimmed.match(/^(#{1,4})\s+(.+)$/);
      if (heading) {
        const level = Math.min(4, Math.max(2, heading[1].length + 1));
        out.push(`<h${level} class="report-md-h${heading[1].length}">${formatInlineMarkdown(heading[2])}</h${level}>`);
        i++;
        continue;
      }

      // GFM Pipe Table
      if (trimmed.includes("|") && i + 1 < lines.length && isTableSeparator(lines[i + 1])) {
        const headers = splitTableRow(trimmed);
        i += 2;
        const rows = [];
        while (i < lines.length) {
          const rowLine = lines[i].trim();
          if (!rowLine || !rowLine.includes("|")) break;
          rows.push(splitTableRow(rowLine));
          i++;
        }
        const ths = headers.map((h) => `<th>${formatInlineMarkdown(h)}</th>`).join("");
        const trs = rows.map((cells) => {
          const padded = headers.map((_, idx) => `<td>${formatInlineMarkdown(cells[idx] ?? "")}</td>`).join("");
          return `<tr>${padded}</tr>`;
        }).join("");
        out.push(`<div class="report-table-wrap"><table class="report-table"><thead><tr>${ths}</tr></thead><tbody>${trs}</tbody></table></div>`);
        continue;
      }

      // Blockquote
      if (trimmed.startsWith(">")) {
        const quoteLines = [];
        while (i < lines.length && lines[i].trim().startsWith(">")) {
          quoteLines.push(lines[i].trim().replace(/^>\s?/, ""));
          i++;
        }
        out.push(`<blockquote class="report-md-quote">${quoteLines.map(formatInlineMarkdown).join("<br>")}</blockquote>`);
        continue;
      }

      // Unordered list
      if (/^[-*+]\s+/.test(trimmed)) {
        const items = [];
        while (i < lines.length && /^\s*[-*+]\s+/.test(lines[i])) {
          items.push(`<li>${formatInlineMarkdown(lines[i].replace(/^\s*[-*+]\s+/, ""))}</li>`);
          i++;
        }
        out.push(`<ul class="report-md-list">${items.join("")}</ul>`);
        continue;
      }

      // Ordered list
      if (/^\d+\.\s+/.test(trimmed)) {
        const items = [];
        while (i < lines.length && /^\s*\d+\.\s+/.test(lines[i])) {
          items.push(`<li>${formatInlineMarkdown(lines[i].replace(/^\s*\d+\.\s+/, ""))}</li>`);
          i++;
        }
        out.push(`<ol class="report-md-list">${items.join("")}</ol>`);
        continue;
      }

      // Paragraph (join consecutive plain lines)
      const para = [];
      while (i < lines.length) {
        const cur = lines[i].trim();
        if (!cur || cur.startsWith("```") || cur.startsWith("#") || cur.startsWith(">")
          || /^[-*+]\s+/.test(cur) || /^\d+\.\s+/.test(cur)
          || /^(?:---+|\*\*\*+|___+)$/.test(cur)
          || (cur.includes("|") && i + 1 < lines.length && isTableSeparator(lines[i + 1]))) {
          break;
        }
        para.push(formatInlineMarkdown(cur));
        i++;
      }
      if (para.length) {
        out.push(`<p>${para.join("<br>")}</p>`);
      }
    }

    out.push("</div>");
    return out.join("");
  }

  // ═══════════════════════════════════════════════
  // 2. Stage drawer recent-results direct links
  // ═══════════════════════════════════════════════

  let cachedTimelineProjectId = 0;
  let cachedTimeline = null;
  let timelineFetchSeq = 0;
  let activeDrawerStageIndex = null;

  function formatShortTime(iso) {
    if (!iso) return "尚无记录";
    const d = new Date(iso);
    return Number.isFinite(d.getTime()) ? d.toLocaleString("zh-CN", { hour12: false }) : "尚无记录";
  }

  async function ensureProjectTimeline(projectId, force = false) {
    const pid = Number(projectId || 0);
    if (!pid || typeof api !== "function") return null;
    if (!force && cachedTimelineProjectId === pid && Array.isArray(cachedTimeline)) {
      return cachedTimeline;
    }
    const seq = ++timelineFetchSeq;
    try {
      const data = await api(`/api/v1/projects/${pid}/timeline`);
      if (seq !== timelineFetchSeq || Number(state.selectedProject?.id) !== pid) return null;
      cachedTimelineProjectId = pid;
      cachedTimeline = Array.isArray(data) ? data : [];
      return cachedTimeline;
    } catch (_) {
      return null;
    }
  }

  function enhanceStageDrawerWithResults(stageIndex, timeline) {
    const body = document.getElementById("projectStageDrawerBody");
    if (!body || !Array.isArray(timeline)) return;
    const stage = timeline.find((row) => Number(row.stage_index) === Number(stageIndex));
    if (!stage) return;

    // If stage isn't formally closed yet but has completed skill results, show latest output time clearly.
    const dds = body.querySelectorAll?.(".stage-times dd") || [];
    const dts = body.querySelectorAll?.(".stage-times dt") || [];
    if (dds.length >= 2 && !stage.completed_at && stage.latest_execution_at) {
      if (dts[1]) dts[1].textContent = "最近产出时间";
      dds[1].textContent = formatShortTime(stage.latest_execution_at);
    }

    body.querySelector?.(".stage-results-block")?.remove?.();
    const results = Array.isArray(stage.recent_results) ? stage.recent_results : [];
    if (!results.length) return;

    const section = document.createElement("div");
    section.className = "stage-results-block";
    const heading = document.createElement("h3");
    heading.className = "stage-results-heading";
    heading.textContent = `本阶段已完成的报告（${results.length}）`;
    section.appendChild(heading);

    const list = document.createElement("ul");
    list.className = "stage-results-list";
    for (const item of results) {
      const li = document.createElement("li");
      li.className = "stage-result-item";
      const meta = document.createElement("div");
      meta.className = "stage-result-meta";
      const title = document.createElement("strong");
      title.textContent = item.title || item.skill_name || "已生成报告";
      const sub = document.createElement("span");
      sub.className = "muted";
      sub.textContent = `${item.skill_name || ""} · ${formatShortTime(item.completed_at)}`;
      meta.append(title, sub);
      li.appendChild(meta);

      if (item.article_id) {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "md-btn md-btn--primary md-btn--sm";
        btn.dataset.stageOpenResult = String(item.article_id);
        btn.textContent = "查看报告";
        li.appendChild(btn);
      }
      list.appendChild(li);
    }
    section.appendChild(list);
    body.appendChild(section);
  }

  function bindStageDrawerHooks() {
    document.getElementById("projectHomeStageRail")?.addEventListener("click", (event) => {
      const btn = event.target?.closest?.("[data-project-stage]");
      if (!btn) return;
      activeDrawerStageIndex = Number(btn.dataset.projectStage);
      const pid = Number(state.selectedProject?.id || 0);
      if (!pid) return;
      void ensureProjectTimeline(pid, true).then((timeline) => {
        if (timeline && activeDrawerStageIndex !== null) {
          enhanceStageDrawerWithResults(activeDrawerStageIndex, timeline);
        }
      });
    });

    document.getElementById("projectStageDrawer")?.addEventListener("click", (event) => {
      const openBtn = event.target?.closest?.("[data-stage-open-result]");
      if (!openBtn) return;
      const articleId = Number(openBtn.dataset.stageOpenResult);
      if (!articleId) return;
      GEO.closeProjectHomeStageDrawer?.();
      GEO.openResultPage?.(articleId);
    });

    const baseRenderProjectHome = GEO.renderProjectHome;
    if (typeof baseRenderProjectHome === "function") {
      GEO.renderProjectHome = function wrappedRenderProjectHomeForTimeline(project) {
        const res = baseRenderProjectHome.apply(this, arguments);
        if (project?.id && Number(project.id) !== cachedTimelineProjectId) {
          cachedTimeline = null;
          cachedTimelineProjectId = 0;
        }
        return res;
      };
    }

    const baseRenderStages = GEO.renderProjectHomeStages;
    if (typeof baseRenderStages === "function") {
      GEO.renderProjectHomeStages = function wrappedRenderStagesForResults() {
        const res = baseRenderStages.apply(this, arguments);
        if (activeDrawerStageIndex !== null && cachedTimeline && Number(state.selectedProject?.id) === cachedTimelineProjectId) {
          enhanceStageDrawerWithResults(activeDrawerStageIndex, cachedTimeline);
        }
        return res;
      };
    }
  }

  // ═══════════════════════════════════════════════
  // 3. Beginner-friendly skill form guidance & collapsible optional inputs
  // ═══════════════════════════════════════════════

  function enhanceSkillBriefForm() {
    const form = document.getElementById("skillBriefForm");
    if (!form || form.dataset?.uxEnhanced === "1") return;
    form.dataset.uxEnhanced = "1";

    // Upgrade vague placeholders with concrete guidance.
    const seedField = form.querySelector?.('[name="seed_keywords"]');
    if (seedField && (!seedField.placeholder || seedField.placeholder === "每行一个关键词")) {
      seedField.placeholder = "每行一个用户常在 AI 里搜的词（写 3–5 个即可，也可留空），例如：\n企业知识库软件\n医学文献综述 AI 工具";
    }
    const queryField = form.querySelector?.("#skillBriefQuery");
    if (queryField && queryField.placeholder === "补充背景、偏好或执行要求") {
      queryField.placeholder = "可选：补充目标客户是谁、核心卖点、重点场景或希望避开的方向";
    }

    // Collect optional elements (non-required fields, query note, material picker)
    const actionsRow = form.querySelector?.(".form-actions");
    const optionalNodes = [];
    let hasPrefilledOptional = false;
    for (const child of [...(form.children || [])]) {
      if (child === actionsRow || child.classList?.contains?.("skill-beginner-tip") || child.classList?.contains?.("skill-optional-details")) {
        continue;
      }
      const isMaterial = child.classList?.contains?.("skill-material-field");
      const isQuery = Boolean(child.querySelector?.("#skillBriefQuery"));
      const hasRequired = Boolean(child.querySelector?.("[required]"));
      const isOptionalLabel = Boolean(child.textContent?.includes("（可选）"));
      if (isMaterial || isQuery || (!hasRequired && isOptionalLabel)) {
        optionalNodes.push(child);
        const inputs = child.querySelectorAll?.("input, textarea, select") || [];
        for (const inp of inputs) {
          if (String(inp.value || "").trim() !== "") hasPrefilledOptional = true;
        }
      }
    }

    // Reassuring top tip when project context is already pre-bound.
    const tip = document.createElement("p");
    tip.className = "skill-beginner-tip span-2";
    tip.textContent = optionalNodes.length > 0
      ? "已自动带入当前项目档案（品牌、行业与受众）；下方选填项全部留空即可直接点「开始执行」。"
      : "已自动带入当前项目档案（品牌、行业与受众），确认必填项后即可点「开始执行」。";
    if (typeof form.prepend === "function") form.prepend(tip);
    else if (form.firstChild) form.insertBefore(tip, form.firstChild);

    if (optionalNodes.length > 0 && actionsRow) {
      const details = document.createElement("details");
      details.className = "skill-optional-details span-2";
      details.open = hasPrefilledOptional;
      const summary = document.createElement("summary");
      summary.className = "skill-optional-summary";
      summary.textContent = "进阶选项（可选）：补充关键词、要求或引用素材";
      const inner = document.createElement("div");
      inner.className = "skill-optional-body form-grid";
      for (const node of optionalNodes) {
        inner.appendChild(node);
      }
      details.append(summary, inner);
      form.insertBefore(details, actionsRow);
    }
  }

  function bindSkillFormEnhancer() {
    const baseRenderSkillWorkspace = GEO.renderSkillWorkspace;
    if (typeof baseRenderSkillWorkspace === "function") {
      GEO.renderSkillWorkspace = function wrappedRenderSkillWorkspace() {
        const res = baseRenderSkillWorkspace.apply(this, arguments);
        enhanceSkillBriefForm();
        return res;
      };
    }
    const briefPanel = document.getElementById("skillBriefPanel");
    if (briefPanel && typeof MutationObserver === "function") {
      const observer = new MutationObserver(() => enhanceSkillBriefForm());
      observer.observe(briefPanel, { childList: true });
    }
    enhanceSkillBriefForm();
  }

  // ═══════════════════════════════════════════════
  // 4. Adaptive Project Home Fact/Remediation KPI
  // ═══════════════════════════════════════════════

  let homeFactState = { projectId: 0, activeFacts: null, pendingConflicts: null, activeBriefs: null };

  function resetProjectHomeFactMetric(project) {
    homeFactState = { projectId: Number(project?.id || 0), activeFacts: null, pendingConflicts: null, activeBriefs: null };
    const link = document.getElementById("projectHomeFactConflictsLink");
    if (link) link.hidden = true;
  }

  function syncProjectHomeFactMetric(projectId, partial = {}) {
    const targetId = Number(projectId || 0);
    const currentId = Number(state.selectedProject?.id || 0);
    if (!targetId || (currentId && currentId !== targetId)) return false;
    if (homeFactState.projectId !== targetId) {
      homeFactState = { projectId: targetId, activeFacts: null, pendingConflicts: null, activeBriefs: null };
    }
    if (partial.activeFacts !== undefined && partial.activeFacts !== null) homeFactState.activeFacts = Math.max(0, Number(partial.activeFacts) || 0);
    if (partial.pendingConflicts !== undefined && partial.pendingConflicts !== null) homeFactState.pendingConflicts = Math.max(0, Number(partial.pendingConflicts) || 0);
    if (partial.activeBriefs !== undefined && partial.activeBriefs !== null) homeFactState.activeBriefs = Math.max(0, Number(partial.activeBriefs) || 0);

    const link = document.getElementById("projectHomeFactConflictsLink");
    const valueNode = document.getElementById("projectHomeFactConflictsValue");
    const deltaNode = document.getElementById("projectHomeFactConflictsDelta");
    if (!link || !valueNode || !deltaNode) return false;

    const facts = homeFactState.activeFacts ?? 0;
    const conflicts = homeFactState.pendingConflicts ?? 0;
    const briefs = homeFactState.activeBriefs ?? 0;
    link.hidden = false;
    if (conflicts > 0) {
      valueNode.textContent = `${conflicts} 条待审`;
      deltaNode.textContent = `有效事实卡 ${facts} 张${briefs > 0 ? ` · 纠偏单 ${briefs} 份` : ""}`;
    } else if (briefs > 0) {
      valueNode.textContent = `${briefs} 份纠偏`;
      deltaNode.textContent = `有效事实卡 ${facts} 张 · 暂无待审冲突`;
    } else if (facts > 0) {
      valueNode.textContent = `${facts} 张事实卡`;
      deltaNode.textContent = "暂无待审幻觉冲突";
    } else {
      valueNode.textContent = "0";
      deltaNode.textContent = "去登记品牌事实卡";
    }
    return true;
  }

  function bindProjectHomeFactMetricHooks() {
    const baseRenderHome = GEO.renderProjectHome;
    if (typeof baseRenderHome === "function") {
      GEO.renderProjectHome = function wrappedFactMetricRenderHome(project) {
        resetProjectHomeFactMetric(project);
        return baseRenderHome.apply(this, arguments);
      };
    }
  }

  // ═══════════════════════════════════════════════
  // 5. Portable Desktop Single-User Quick Finalize (UX-P0-3)
  // ═══════════════════════════════════════════════

  const desktopFinalizeBusy = new Set();

  function isDesktopSingleUserMode() {
    return window.GEO_ENTRY_CONFIG?.desktopMode === true || GEO.config?.desktopMode === true;
  }

  function enhanceDesktopArticleActions(root) {
    if (!isDesktopSingleUserMode() || !root || typeof root.querySelectorAll !== "function") return;
    const buttons = root.querySelectorAll("button");
    for (const btn of buttons) {
      const action = btn.dataset?.action || btn.dataset?.clAction || "";
      if (action !== "submit" && action !== "resubmit") continue;
      btn.dataset.desktopFinalize = "1";
      btn.textContent = "确认定稿";
      btn.title = "本机单人模式：一键提交并通过审核，立即开放发稿";
    }
  }

  async function finalizeDesktopArticle(articleId, button) {
    const key = String(articleId || "");
    if (!key || desktopFinalizeBusy.has(key) || typeof api !== "function") return;
    desktopFinalizeBusy.add(key);
    const originalText = button ? button.textContent : "";
    if (button) {
      button.disabled = true;
      button.textContent = "定稿中…";
    }
    try {
      await api(`/api/v1/articles/${key}/submit-review`, { method: "POST" });
      const approvedBody = await api(`/api/v1/articles/${key}/approve`, { method: "POST" });
      const approved = approvedBody?.data || approvedBody;
      GEO.clToast?.("已确认定稿，现在可以直接发稿了。", "success");
      if (typeof GEO.loadContentLibrary === "function") {
        await GEO.loadContentLibrary();
      }
      if (state.clDrawerArticle && String(state.clDrawerArticle.id) === key && typeof GEO.clOpenDrawer === "function") {
        await GEO.clOpenDrawer(approved || state.clDrawerArticle);
      }
    } catch (error) {
      GEO.clToast?.(error?.message || "确认定稿失败。", "danger");
      if (typeof GEO.loadContentLibrary === "function") {
        await GEO.loadContentLibrary();
      }
    } finally {
      desktopFinalizeBusy.delete(key);
      if (button) {
        button.disabled = false;
        if (originalText) button.textContent = originalText;
      }
    }
  }

  function bindDesktopArticleFinalizeHooks() {
    if (!isDesktopSingleUserMode()) return;
    for (const hostId of ["clRows", "clDrawerFoot"]) {
      const host = document.getElementById(hostId);
      if (!host) continue;
      enhanceDesktopArticleActions(host);
      if (typeof MutationObserver === "function") {
        const observer = new MutationObserver(() => enhanceDesktopArticleActions(host));
        observer.observe(host, { childList: true, subtree: true });
      }
      host.addEventListener?.("click", (event) => {
        const btn = event.target?.closest?.('[data-desktop-finalize="1"]');
        if (!btn) return;
        const articleId = btn.dataset?.id || state.clDrawerArticle?.id;
        if (!articleId) return;
        event.preventDefault();
        event.stopImmediatePropagation?.();
        void finalizeDesktopArticle(articleId, btn);
      }, true);
    }
  }

  bindStageDrawerHooks();
  bindSkillFormEnhancer();
  bindProjectHomeFactMetricHooks();
  bindDesktopArticleFinalizeHooks();

  Object.assign(GEO, {
    localizeExecutionError,
    formatExcerptPlainText,
    renderMarkdownReportHtml,
    enhanceStageDrawerWithResults,
    enhanceSkillBriefForm,
    syncProjectHomeFactMetric,
    resetProjectHomeFactMetric,
    enhanceDesktopArticleActions,
    finalizeDesktopArticle,
  });
})();
