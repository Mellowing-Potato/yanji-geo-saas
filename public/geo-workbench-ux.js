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

  function localizeExecutionError(raw, execution = null) {
    const text = String(raw ?? "").trim();
    if (!text) return "";
    if (text === "Skill execution failed. Please review the brief and try again."
      || text === "Skill execution failed. Please try again or contact support.") {
      return "技能执行未完成，请核对输入信息与模型连接状态后重试。";
    }
    if (String(execution?.status || "").toLowerCase() === "billing_pending"
      && text.includes("结果未知，可手动重新执行")) {
      return "上游响应中断导致本次结果未知，系统未自动重发；请先核对供应商后台或「用量明细」，确认未产出有效结果后再手动重新执行。";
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

  let cachedTimelineScope = "";
  let cachedTimeline = null;
  let cachedTimelineSeq = 0;
  let timelineFetchSeq = 0;
  let activeDrawerStageIndex = null;

  function currentTimelineScope(projectIdOverride = null) {
    const pid = Number(projectIdOverride ?? state.selectedProject?.id ?? 0);
    return `${state.session?.tenant?.id ?? ""}:${state.session?.user?.id ?? ""}:${pid}`;
  }

  function formatShortTime(iso) {
    if (!iso) return "尚无记录";
    const d = new Date(iso);
    return Number.isFinite(d.getTime()) ? d.toLocaleString("zh-CN", { hour12: false }) : "尚无记录";
  }

  async function ensureProjectTimeline(projectId, force = false) {
    const pid = Number(projectId || 0);
    const apiCall = typeof GEO.api === "function" ? GEO.api : api;
    if (!pid || typeof apiCall !== "function") return null;
    const scope = currentTimelineScope(pid);
    if (!force && cachedTimelineScope === scope && Array.isArray(cachedTimeline)) {
      return cachedTimeline;
    }
    const seq = ++timelineFetchSeq;
    try {
      const data = await apiCall(`/api/v1/projects/${pid}/timeline`);
      if (seq !== timelineFetchSeq || currentTimelineScope() !== scope) return null;
      cachedTimelineScope = scope;
      cachedTimeline = Array.isArray(data) ? data : (Array.isArray(data?.data) ? data.data : []);
      cachedTimelineSeq = seq;
      return cachedTimeline;
    } catch (_) {
      return null;
    }
  }

  function enhanceStageDrawerWithResults(stageIndex, timeline) {
    const body = document.getElementById("projectStageDrawerBody");
    const mask = document.getElementById("projectStageDrawerMask");
    if (!body || !Array.isArray(timeline) || (mask && mask.hidden)) return;
    const stage = timeline.find((row) => Number(row.stage_index) === Number(stageIndex));
    if (!stage) return;

    // If stage isn't formally closed yet but has completed skill results, show latest output time clearly.
    const dds = body.querySelectorAll?.(".stage-times dd") || [];
    const dts = body.querySelectorAll?.(".stage-times dt") || [];
    if (dds.length >= 2 && !stage.completed_at && stage.latest_execution_at) {
      const nextTime = formatShortTime(stage.latest_execution_at);
      if (dts[1] && dts[1].textContent !== "最近产出时间") dts[1].textContent = "最近产出时间";
      if (dds[1].textContent !== nextTime) dds[1].textContent = nextTime;
    }

    const existing = body.querySelector?.(".stage-results-block");
    const results = Array.isArray(stage.recent_results) ? stage.recent_results : [];
    if (!results.length) {
      existing?.remove?.();
      return;
    }
    const stamp = `${stageIndex}:${cachedTimelineSeq}`;
    if (existing && existing.dataset?.stageResultsStamp === stamp) return;
    existing?.remove?.();

    const section = document.createElement("div");
    section.className = "stage-results-block";
    section.dataset.stageResultsStamp = stamp;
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
    const clearActiveDrawer = () => {
      activeDrawerStageIndex = null;
    };

    document.getElementById("pjStageRail")?.addEventListener("click", (event) => {
      const btn = event.target?.closest?.("[data-project-stage]");
      if (!btn) return;
      const stageIndex = Number(btn.dataset.projectStage);
      if (!Number.isFinite(stageIndex)) return;
      activeDrawerStageIndex = stageIndex;
      const pid = Number(state.selectedProject?.id || 0);
      if (!pid) return;
      const scope = currentTimelineScope(pid);
      if (cachedTimelineScope === scope && Array.isArray(cachedTimeline)) {
        enhanceStageDrawerWithResults(stageIndex, cachedTimeline);
      }
      void ensureProjectTimeline(pid, true).then((timeline) => {
        if (timeline && activeDrawerStageIndex === stageIndex && currentTimelineScope() === scope) {
          enhanceStageDrawerWithResults(stageIndex, timeline);
        }
      });
    });

    document.getElementById("projectStageDrawerClose")?.addEventListener("click", clearActiveDrawer);
    document.getElementById("projectStageDrawerMask")?.addEventListener("click", (event) => {
      if (event.target === event.currentTarget) clearActiveDrawer();
    });
    document.getElementById("projectStageDrawer")?.addEventListener("keydown", (event) => {
      if (event.key === "Escape") clearActiveDrawer();
    });

    const drawerBody = document.getElementById("projectStageDrawerBody");
    if (drawerBody && typeof MutationObserver === "function") {
      const observer = new MutationObserver(() => {
        if (activeDrawerStageIndex !== null && Array.isArray(cachedTimeline) && cachedTimelineScope === currentTimelineScope()) {
          enhanceStageDrawerWithResults(activeDrawerStageIndex, cachedTimeline);
        }
      });
      observer.observe(drawerBody, { childList: true });
    }

    document.getElementById("projectStageDrawer")?.addEventListener("click", (event) => {
      const openBtn = event.target?.closest?.("[data-stage-open-result]");
      if (!openBtn) return;
      const articleId = Number(openBtn.dataset.stageOpenResult);
      if (!articleId) return;
      clearActiveDrawer();
      GEO.closeProjectHomeStageDrawer?.();
      GEO.openResultPage?.(articleId);
    });

    const baseCloseDrawer = GEO.closeProjectHomeStageDrawer;
    if (typeof baseCloseDrawer === "function") {
      GEO.closeProjectHomeStageDrawer = function wrappedCloseStageDrawerForResults() {
        clearActiveDrawer();
        return baseCloseDrawer.apply(this, arguments);
      };
    }

    const baseRenderProjectHome = GEO.renderProjectHome;
    if (typeof baseRenderProjectHome === "function") {
      GEO.renderProjectHome = function wrappedRenderProjectHomeForTimeline(project) {
        const res = baseRenderProjectHome.apply(this, arguments);
        if (currentTimelineScope(project?.id) !== cachedTimelineScope) {
          cachedTimeline = null;
          cachedTimelineScope = "";
          activeDrawerStageIndex = null;
          document.getElementById("projectStageDrawerBody")?.querySelector?.(".stage-results-block")?.remove?.();
        }
        return res;
      };
    }

    const baseRenderStages = GEO.renderProjectHomeStages;
    if (typeof baseRenderStages === "function") {
      GEO.renderProjectHomeStages = function wrappedRenderStagesForResults() {
        const res = baseRenderStages.apply(this, arguments);
        if (activeDrawerStageIndex !== null && Array.isArray(cachedTimeline) && cachedTimelineScope === currentTimelineScope()) {
          enhanceStageDrawerWithResults(activeDrawerStageIndex, cachedTimeline);
        }
        return res;
      };
    }
  }

  // ═══════════════════════════════════════════════
  // 3. Beginner-friendly skill form guidance, article picker & collapsible optional inputs
  // ═══════════════════════════════════════════════

  let articlePickerSeq = 0;

  function isRealProjectArticleRow(row, projectId) {
    if (!row || (row.project_id != null && Number(row.project_id) !== Number(projectId))) return false;
    if (String(row.status || "").toLowerCase() === "recycled") return false;
    if (typeof GEO.clIsArticle === "function") return Boolean(GEO.clIsArticle(row));
    const ct = String(row.content_type || "").toLowerCase();
    if (ct === "report") return false;
    if (["explainer", "comparison", "ranking", "general"].includes(ct)) return true;
    return !["geo_analysis", "skill_execution"].includes(String(row.source_type || "").toLowerCase());
  }

  async function populateArticlePicker(select, articleInput, projectId, tenantId) {
    const seq = ++articlePickerSeq;
    const apiCall = typeof GEO.api === "function" ? GEO.api : api;
    let rows = [];
    if (Array.isArray(state.clAllArticles) && state.clAllArticles.some((r) => isRealProjectArticleRow(r, projectId))) {
      rows = state.clAllArticles.filter((r) => isRealProjectArticleRow(r, projectId));
    } else if (typeof apiCall === "function" && projectId > 0) {
      try {
        const body = await apiCall(`/api/v1/projects/${encodeURIComponent(projectId)}/articles?per_page=100`);
        const nowProjectId = Number(state.selectedProject?.id || 0);
        const nowTenantId = Number(state.session?.tenant?.id || 0);
        if (seq !== articlePickerSeq || nowProjectId !== projectId || (tenantId && nowTenantId && nowTenantId !== tenantId)) {
          return;
        }
        const raw = Array.isArray(body?.data) ? body.data : Array.isArray(body) ? body : [];
        rows = raw.filter((r) => isRealProjectArticleRow(r, projectId));
      } catch {
        return;
      }
    }

    if (!rows.length) {
      select.hidden = true;
      articleInput.hidden = false;
      return;
    }

    if (typeof select.replaceChildren === "function") select.replaceChildren();
    else select.innerHTML = "";

    const makeOption = (val, text) => {
      const opt = document.createElement("option");
      opt.value = String(val);
      opt.textContent = text;
      return opt;
    };
    select.appendChild(makeOption("", "请选择要优化的本项目文章…"));
    const idSet = new Set();
    for (const row of rows) {
      const idStr = String(row.id || "");
      if (!idStr || idSet.has(idStr)) continue;
      idSet.add(idStr);
      const title = String(row.title || "未命名文章").trim().slice(0, 60);
      select.appendChild(makeOption(idStr, `《${title}》 · #${idStr}`));
    }
    select.appendChild(makeOption("__manual__", "手动输入其他文章编号…"));
    select.hidden = false;

    const syncFromInput = () => {
      const cur = String(articleInput.value || "").trim();
      if (!cur) {
        select.value = "";
        articleInput.hidden = true;
      } else if (idSet.has(cur)) {
        select.value = cur;
        articleInput.hidden = true;
      } else {
        select.value = "__manual__";
        articleInput.hidden = false;
      }
    };
    syncFromInput();
    select._syncFromInput = syncFromInput;
  }

  function enhanceSkillArticleIdField(form) {
    const articleInput = form?.querySelector?.('[name="article_id"]');
    if (!articleInput || articleInput.dataset?.pickerEnhanced === "1") {
      const existingSelect = form?.querySelector?.("[data-article-id-picker]");
      if (existingSelect && typeof existingSelect._syncFromInput === "function") {
        existingSelect._syncFromInput();
      }
      return;
    }
    if (articleInput.dataset) articleInput.dataset.pickerEnhanced = "1";
    if (!articleInput.placeholder) {
      articleInput.placeholder = "输入本项目已有文章的数字编号，如 12";
    }
    const parent = articleInput.parentNode;
    if (!parent) return;

    const select = document.createElement("select");
    select.className = "skill-article-picker";
    if (select.dataset) select.dataset.articleIdPicker = "1";
    select.setAttribute?.("data-article-id-picker", "1");
    select.setAttribute?.("aria-label", "选择要优化的本项目文章");
    select.hidden = true;
    if (typeof parent.insertBefore === "function") {
      parent.insertBefore(select, articleInput);
    } else {
      parent.appendChild(select);
    }

    select.addEventListener("change", () => {
      if (select.value === "__manual__") {
        articleInput.hidden = false;
        articleInput.focus?.();
        return;
      }
      articleInput.hidden = true;
      articleInput.value = select.value;
    });
    articleInput.addEventListener?.("input", () => {
      if (typeof select._syncFromInput === "function" && select.value !== "__manual__") {
        select._syncFromInput();
      }
    });

    const projectId = Number(state.selectedProject?.id || 0);
    const tenantId = Number(state.session?.tenant?.id || 0);
    if (projectId > 0) {
      void populateArticlePicker(select, articleInput, projectId, tenantId);
    }
  }

  function bindBeginnerSkillStartHooks() {
    const quickBtn = document.getElementById("skillQuickIntentMinerButton");
    if (!quickBtn) return;
    quickBtn.addEventListener("click", async () => {
      const tenantId = Number(state.session?.tenant?.id || 0);
      const projectId = Number(state.selectedProject?.id || 0);
      if ((!Array.isArray(state.skills) || state.skills.length === 0) && typeof GEO.loadSkills === "function") {
        await GEO.loadSkills();
        if ((tenantId && Number(state.session?.tenant?.id || 0) !== tenantId)
          || (projectId && Number(state.selectedProject?.id || 0) !== projectId)) {
          return;
        }
      }
      if (typeof GEO.selectRecommendedSkill === "function") {
        GEO.selectRecommendedSkill({ id: "yao-geo-intent-miner", name: "意图挖掘" });
      }
    });
  }

  function enhanceSkillBriefForm() {
    const form = document.getElementById("skillBriefForm");
    if (!form) return;
    enhanceSkillArticleIdField(form);
    if (form.dataset?.uxEnhanced === "1") return;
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
      // 已升级按钮直接跳过：既防止 textContent 赋值在真实浏览器反复触发 childList 死循环，
      // 也避免 finalizeDesktopArticle 写入「定稿中…」时被观察回调覆盖回「确认定稿」。
      if (btn.dataset?.desktopFinalize === "1") continue;
      if (btn.dataset) btn.dataset.desktopFinalize = "1";
      if (btn.textContent !== "确认定稿") btn.textContent = "确认定稿";
      const nextTitle = "本机单人模式：一键提交并通过审核，立即开放发稿";
      if (btn.title !== nextTitle) btn.title = nextTitle;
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
        let enhancing = false;
        const observer = new MutationObserver(() => {
          if (enhancing) return;
          enhancing = true;
          try {
            enhanceDesktopArticleActions(host);
          } finally {
            enhancing = false;
          }
        });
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

  // ═══════════════════════════════════════════════
  // 6. Actionable recovery when quality gate blocks a draft (UX-P0-5)
  // ═══════════════════════════════════════════════

  const qualityDraftSaveBusy = new Set();
  const savedQualityDraftIds = new Map();

  function buildQualityRecoveryGuidance(report) {
    const checks = Array.isArray(report?.checks) ? report.checks : [];
    const failedNames = new Set(
      checks.filter((c) => c && c.passed === false).map((c) => String(c.name || "").trim()),
    );
    const lines = [];
    if (failedNames.has("publishable_article_2000_to_4000_chars")) {
      lines.push("请严格控制可发布正文总字数在 2200–3500 字之间，精简冗长段落、避免重复表述。");
    }
    if (failedNames.has("core_answer_80_to_120_chars")) {
      lines.push("请确保正文首段核心回答直接给出结论，并严格控制在 80–120 字之间。");
    }
    if (failedNames.has("article_body_complete_length")) {
      lines.push("请完整展开正文各核心小节，确保可发布正文篇幅充实完整。");
    }
    if (failedNames.has("brand_mentions_within_limit")) {
      lines.push("请减少品牌名称重复出现次数，保持客观克制表达。");
    }
    const missing = Array.isArray(report?.missing_required_sections)
      ? report.missing_required_sections.filter(Boolean)
      : [];
    if (missing.length) {
      lines.push(`请补全缺失章节：${missing.join("、")}。`);
    }
    if (!lines.length) {
      lines.push("请按质检未通过项补齐结构、控制篇幅并核对来源后重新生成。");
    }
    return lines.join("\n");
  }

  function isArticleProducingExecution(execution) {
    const skillId = String(execution?.skill_id || "").toLowerCase();
    if (/(?:explainer|comparison|ranking|article|writer)/.test(skillId)) return true;
    const skill = Array.isArray(state.skills)
      ? state.skills.find((item) => String(item?.id || "") === String(execution?.skill_id || ""))
      : null;
    return String(skill?.category || "").toLowerCase() === "geo-content-production";
  }

  function inferDraftContentType(skillId) {
    const id = String(skillId || "").toLowerCase();
    if (id.includes("explainer")) return "explainer";
    if (id.includes("comparison")) return "comparison";
    if (id.includes("ranking")) return "ranking";
    return "general";
  }

  function extractDraftTitle(execution, text) {
    const structuredTitle = String(execution?.structured?.title || execution?.structured?.article_title || "").trim();
    if (structuredTitle) return structuredTitle.slice(0, 500);
    const h1 = String(text || "").match(/^\s*#\s+([^\r\n]+)/m);
    if (h1 && h1[1].trim()) return h1[1].trim().slice(0, 500);
    return `${String(execution?.skill_name || "技能草稿").trim() || "技能草稿"}（待修改）`.slice(0, 500);
  }

  function resolveExecutionDraftText(execution) {
    if (typeof GEO.skillExecutionText === "function") {
      const resolved = String(GEO.skillExecutionText(execution) || "").trim();
      if (resolved) return resolved;
    }
    return String(execution?.structured?.publishable_article || execution?.result_text || "").trim();
  }

  function prefillQualityRetry(execution) {
    const form = document.getElementById("skillBriefForm");
    const queryField = document.getElementById("skillBriefQuery") || form?.querySelector?.("#skillBriefQuery");
    const details = form?.querySelector?.(".skill-optional-details");
    if (details) details.open = true;
    const guidance = buildQualityRecoveryGuidance(execution?.quality_report);
    if (queryField) {
      const existing = String(queryField.value || "").trim();
      queryField.value = !existing
        ? guidance
        : existing.includes(guidance)
          ? existing
          : `${existing}\n${guidance}`;
      queryField.focus?.();
      queryField.scrollIntoView?.({ behavior: "smooth", block: "center" });
    }
    const notice = "已在上方「补充说明」预填修正要求，核对后点击「开始执行」即可重新生成（不会自动扣费）。";
    GEO.setMessage?.(GEO.elements?.skillMessage, notice, "info");
    GEO.clToast?.(notice, "info");
  }

  async function saveQualityBlockedDraft(execution, button) {
    const execKey = String(execution?.id || "");
    if (savedQualityDraftIds.has(execKey)) {
      GEO.openWorkspaceView?.("content-library");
      return;
    }
    if (qualityDraftSaveBusy.has(execKey)) return;
    const apiCall = typeof GEO.api === "function" ? GEO.api : api;
    if (typeof apiCall !== "function") return;
    const projectId = Number(execution?.project_id || state.selectedProject?.id || 0);
    const text = resolveExecutionDraftText(execution);
    if (!projectId || !text) return;

    qualityDraftSaveBusy.add(execKey);
    const originalText = button ? button.textContent : "";
    if (button) {
      button.disabled = true;
      button.textContent = "正在转存草稿…";
    }
    try {
      const summary = String(execution?.structured?.summary || "").trim().slice(0, 2000);
      const created = await apiCall("/api/v1/articles", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          project_id: projectId,
          title: extractDraftTitle(execution, text),
          body_markdown: text,
          summary: summary || null,
          content_type: inferDraftContentType(execution?.skill_id),
          status: "draft",
          source_type: "draft",
          source_skill: String(execution?.skill_id || "").slice(0, 100) || null,
        }),
      });
      const articleId = created?.data?.id || created?.id || true;
      savedQualityDraftIds.set(execKey, articleId);
      if (button) {
        button.disabled = false;
        button.textContent = "去文章库编辑草稿";
      }
      const msg = "已转存为文章库草稿（尚未通过自动质检，请人工删改核验后再审核发布）。";
      GEO.setMessage?.(GEO.elements?.skillMessage, msg, "success");
      GEO.clToast?.(msg, "success");
    } catch (error) {
      if (button) {
        button.disabled = false;
        button.textContent = originalText || "转存为文章库草稿";
      }
      const errMsg = error?.message || "转存草稿失败，请稍后重试。";
      GEO.setMessage?.(GEO.elements?.skillMessage, errMsg, "danger");
      GEO.clToast?.(errMsg, "danger");
    } finally {
      qualityDraftSaveBusy.delete(execKey);
    }
  }

  function enhanceQualityBlockedResult(execution, containerOverride = null) {
    const container = containerOverride || document.getElementById("skillExecutionResult");
    if (!container || !execution) return;
    if (execution?.quality_report?.passed !== false) return;
    if (execution.can_rerender) return;
    const status = String(execution.status || "").toLowerCase();
    if (status === "billing_pending" || status === "queued" || status === "running" || status === "pending") return;

    let actionsHost = container.querySelector?.(".skill-next-actions");
    if (!actionsHost) {
      const card = document.createElement("div");
      card.className = "skill-next-card";
      const info = document.createElement("div");
      const label = document.createElement("span");
      label.className = "meta-label";
      label.textContent = "质量未通过处理";
      const title = document.createElement("strong");
      title.textContent = "可预填修正要求重新生成，或转存草稿人工修改";
      info.append(label, title);
      actionsHost = document.createElement("div");
      actionsHost.className = "skill-next-actions";
      card.append(info, actionsHost);
      container.appendChild(card);
    }
    const existingButtons = Array.from(actionsHost.querySelectorAll?.("button") || []);
    if (existingButtons.some((btn) => Boolean(btn.dataset?.qualityRecovery))) return;

    const prefillBtn = document.createElement("button");
    prefillBtn.type = "button";
    prefillBtn.className = "button secondary small";
    prefillBtn.dataset.qualityRecovery = "prefill";
    prefillBtn.textContent = "预填修正要求重生成";
    prefillBtn.addEventListener("click", () => prefillQualityRetry(execution));
    actionsHost.appendChild(prefillBtn);

    const draftText = resolveExecutionDraftText(execution);
    if (!execution.article_id && draftText && isArticleProducingExecution(execution)) {
      const saveBtn = document.createElement("button");
      saveBtn.type = "button";
      saveBtn.className = "button secondary small";
      saveBtn.dataset.qualityRecovery = "save-draft";
      saveBtn.textContent = savedQualityDraftIds.has(String(execution.id || ""))
        ? "去文章库编辑草稿"
        : "转存为文章库草稿";
      saveBtn.addEventListener("click", () => saveQualityBlockedDraft(execution, saveBtn));
      actionsHost.appendChild(saveBtn);
    }
  }

  function bindQualityRecoveryHooks() {
    const resultHost = document.getElementById("skillExecutionResult");
    if (!resultHost) return;
    if (typeof MutationObserver === "function") {
      const observer = new MutationObserver(() => {
        if (state.lastRenderedExecution) {
          enhanceQualityBlockedResult(state.lastRenderedExecution, resultHost);
        }
      });
      observer.observe(resultHost, { childList: true });
    }
    if (state.lastRenderedExecution) {
      enhanceQualityBlockedResult(state.lastRenderedExecution, resultHost);
    }
  }

  // ═══════════════════════════════════════════════
  // 6. Beginner manual draft article creation (0 model calls)
  // ═══════════════════════════════════════════════

  let manualDraftInFlight = false;

  function canWriteManualDraft() {
    return String(state.session?.user?.role || "").toLowerCase() !== "viewer";
  }

  function currentManualDraftScope(projectIdOverride = null) {
    const projectId = Number(projectIdOverride ?? state.selectedProject?.id ?? 0);
    return `${state.session?.tenant?.id ?? ""}:${state.session?.user?.id ?? ""}:${projectId}`;
  }

  function setManualDraftStatus(text, tone = "") {
    const statusEl = document.getElementById("clManualDraftStatus");
    if (!statusEl) return;
    statusEl.textContent = text || "";
    statusEl.hidden = !text;
    if (statusEl.dataset) {
      if (tone) statusEl.dataset.tone = tone;
      else delete statusEl.dataset.tone;
    }
  }

  function openManualDraftComposer() {
    if (!canWriteManualDraft()) {
      GEO.setMessage?.(GEO.elements?.clMessage, "当前账号为只读权限，不能新建文章草稿。", "warning");
      return false;
    }
    if (!Number(state.selectedProject?.id || 0)) {
      GEO.setMessage?.(GEO.elements?.clMessage, "请先创建或选择项目，再新建文章草稿。", "warning");
      return false;
    }
    const card = document.getElementById("clManualDraftCard");
    if (!card) return false;
    card.hidden = false;
    setManualDraftStatus("");
    const titleInput = document.getElementById("clManualDraftTitleInput");
    titleInput?.focus?.();
    return true;
  }

  async function submitManualDraftForm(event) {
    event?.preventDefault?.();
    if (manualDraftInFlight) return null;
    if (!canWriteManualDraft()) {
      setManualDraftStatus("当前账号为只读权限，不能新建文章草稿。", "warning");
      return null;
    }
    const projectId = Number(state.selectedProject?.id || 0);
    if (!projectId) {
      setManualDraftStatus("请先创建或选择项目，再保存文章草稿。", "warning");
      return null;
    }
    const titleInput = document.getElementById("clManualDraftTitleInput");
    const typeSelect = document.getElementById("clManualDraftTypeSelect");
    const bodyInput = document.getElementById("clManualDraftBodyInput");
    const submitBtn = document.getElementById("clManualDraftSubmit");
    const title = String(titleInput?.value ?? "").trim();
    if (!title) {
      setManualDraftStatus("请先填写文章标题。", "danger");
      titleInput?.focus?.();
      return null;
    }
    const contentType = ["general", "explainer", "comparison", "ranking"].includes(String(typeSelect?.value || ""))
      ? String(typeSelect.value)
      : "general";
    const bodyText = String(bodyInput?.value ?? "");
    const apiCall = typeof GEO.api === "function" ? GEO.api : api;
    if (typeof apiCall !== "function") return null;

    const scope = currentManualDraftScope(projectId);
    const originalText = submitBtn ? submitBtn.textContent : "";
    manualDraftInFlight = true;
    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.textContent = "保存中…";
    }
    setManualDraftStatus("正在保存草稿（不调用模型）…", "neutral");

    try {
      const res = await apiCall("/api/v1/articles", {
        method: "POST",
        body: {
          project_id: projectId,
          title,
          body_markdown: bodyText,
          content_type: contentType,
          status: "draft",
          source_type: "manual",
        },
      });
      if (currentManualDraftScope() !== scope) return null;

      if (titleInput) titleInput.value = "";
      if (bodyInput) bodyInput.value = "";
      if (typeSelect) typeSelect.value = "general";
      const card = document.getElementById("clManualDraftCard");
      if (card) card.hidden = true;
      setManualDraftStatus("");
      await GEO.loadContentLibrary?.();
      const notice = `已将《${title}》保存为草稿（不会自动公开发布）。现在可以直接编辑、GEO 体检或用于「内容优化」；在文章列表提交审核通过后，即可在「人工发布」中选用。`;
      GEO.setMessage?.(GEO.elements?.clMessage, notice, "success");
      GEO.clToast?.(notice, "success");
      return res?.data || res;
    } catch (error) {
      if (currentManualDraftScope() !== scope) return null;
      setManualDraftStatus(error?.message || "保存草稿失败，请稍后重试。", "danger");
      return null;
    } finally {
      manualDraftInFlight = false;
      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.textContent = originalText || "保存为草稿（不花模型费）";
      }
    }
  }

  function bindManualDraftComposerHooks() {
    const openBtn = document.getElementById("clCreateManualDraftButton");
    const emptyOpenBtn = document.getElementById("clEmptyCreateDraftButton");
    const cancelTop = document.getElementById("clManualDraftCancel");
    const cancelBottom = document.getElementById("clManualDraftCancelBottom");
    const form = document.getElementById("clManualDraftForm");
    const card = document.getElementById("clManualDraftCard");
    const hideCard = () => {
      if (card) card.hidden = true;
      setManualDraftStatus("");
    };
    openBtn?.addEventListener("click", () => openManualDraftComposer());
    emptyOpenBtn?.addEventListener("click", () => openManualDraftComposer());
    cancelTop?.addEventListener("click", hideCard);
    cancelBottom?.addEventListener("click", hideCard);
    form?.addEventListener("submit", submitManualDraftForm);
  }

  bindStageDrawerHooks();
  bindSkillFormEnhancer();
  bindBeginnerSkillStartHooks();
  bindProjectHomeFactMetricHooks();
  bindDesktopArticleFinalizeHooks();
  bindQualityRecoveryHooks();
  bindManualDraftComposerHooks();

  Object.assign(GEO, {
    localizeExecutionError,
    formatExcerptPlainText,
    renderMarkdownReportHtml,
    enhanceStageDrawerWithResults,
    enhanceSkillBriefForm,
    enhanceSkillArticleIdField,
    syncProjectHomeFactMetric,
    resetProjectHomeFactMetric,
    enhanceDesktopArticleActions,
    finalizeDesktopArticle,
    buildQualityRecoveryGuidance,
    enhanceQualityBlockedResult,
    openManualDraftComposer,
    submitManualDraftForm,
  });
})();
