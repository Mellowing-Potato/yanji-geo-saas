/* ============================================================================
   GEO 内容工作台 M4 · 结构化标题套件、站内防蚕食提示与零费用写作/草稿预填（geo-title-packages.js）
   独立挂载于标题素材库（#materialsPanel）与标题优化报告页（#resultPanel），依赖 window.GEO。
   严守：
   - 优先读取真实宿主 state.session.tenant.id 与 state.session.user.{id,role}；
   - 展示等宽字数（20–32 最佳）、PR 宣发腔/绝对词/否定转向提示及同项目非回收站文章防蚕食告警（>=65%）；
   - 「带入写科普 / 带入写对比 / 带入新建草稿」全程严守 auto_execute=false、0 次模型调用，
     自动带入 seo_title / seo_description / og_title / og_description；
   - 请求序号与租户/账号/项目作用域防迟到覆盖，零内联 style。
   ============================================================================ */
(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO || typeof GEO.api !== "function" || typeof GEO.escapeHtml !== "function") return;

  const { api, state, escapeHtml } = GEO;

  const EVIDENCE_SHORT_LABELS = {
    M1_query_aligned_h1: "M1 问句 H1",
    M2_direct_answer_lead: "M2 首屏直答",
    M3_key_facts_numbers: "M3 量化数字",
    M4_definition_scope: "M4 定义边界",
    M5_comparison_table: "M5 对比表",
    M6_ordered_steps: "M6 有序步骤",
    M7_attributed_quote: "M7 具名引语",
    M8_entity_fact_card: "M8 实体事实卡",
  };

  let loadSeq = 0;
  let matSyncGen = 0;
  let matSyncQueued = false;
  let pendingRowsMutation = false;
  let activePackages = [];
  let reportPackages = [];
  let draftSaveInFlight = false;

  function byId(id) {
    return document.getElementById(id);
  }

  function currentTenantId() {
    return String(state.session?.tenant?.id ?? state.user?.tenant_id ?? state.workspace?.id ?? "0");
  }

  function currentUserId() {
    return String(state.session?.user?.id ?? state.user?.id ?? "0");
  }

  function currentRole() {
    return String(state.session?.user?.role ?? state.user?.role ?? "").toLowerCase();
  }

  function canWriteContent() {
    return currentRole() !== "viewer";
  }

  function projectScope(projectId) {
    return `${currentTenantId()}:${currentUserId()}:${Number(projectId || 0)}`;
  }

  function errorText(err, fallback) {
    const bodyMsg = err?.body?.message;
    if (typeof bodyMsg === "string" && bodyMsg.trim()) return bodyMsg.trim();
    if (typeof GEO.validationMessage === "function") {
      return GEO.validationMessage(err) || err?.message || fallback;
    }
    return err?.message || fallback;
  }

  function showStatus(el, text, variant = "neutral") {
    if (!el) return;
    if (!text) {
      el.hidden = true;
      el.textContent = "";
      el.className = "geo-readiness-status";
      return;
    }
    el.hidden = false;
    el.textContent = String(text);
    const tone = variant === "success" ? " is-success" : (variant === "danger" ? " is-danger" : "");
    el.className = `geo-readiness-status${tone}`;
  }

  function lengthBadgeInfo(evalData) {
    const len = Number(evalData?.zh_equiv_len ?? 0);
    const status = String(evalData?.length_status || "");
    if (status === "optimal") {
      return { tone: "success", label: `等宽 ${len} 字 · 最佳区间` };
    }
    if (status === "acceptable") {
      return { tone: "neutral", label: `等宽 ${len} 字 · 可接受` };
    }
    if (status === "too_short") {
      return { tone: "warning", label: `等宽 ${len} 字 · 偏短（建议 20–32）` };
    }
    return { tone: "warning", label: `等宽 ${len} 字 · 偏长（建议 20–32）` };
  }

  function renderPackageCardHtml(pkg, sourceKind, idx) {
    const evalData = pkg?.geo_eval || {};
    const cannibal = evalData.cannibalization || {};
    const conflicts = Array.isArray(cannibal.conflicts) ? cannibal.conflicts : [];
    const hasConflict = Boolean(cannibal.has_conflict && conflicts.length > 0);
    const lenInfo = lengthBadgeInfo(evalData);
    const writable = canWriteContent();
    const disabledAttr = writable ? "" : " disabled";

    const weightedBadge = Number.isFinite(Number(evalData.weighted_score_100)) && evalData.editorial_scores_provided
      ? `<span class="md-badge md-badge--info">GEOLab 加权 ${escapeHtml(String(evalData.weighted_score_100))} 分</span>`
      : `<span class="md-badge md-badge--neutral">确定性体检 ${escapeHtml(String(evalData.deterministic_score ?? 0))} 分</span>`;

    const riskBadges = [];
    if (evalData.is_pr_tone) {
      riskBadges.push('<span class="md-badge md-badge--warning">宣发腔提醒</span>');
    }
    if (Array.isArray(evalData.vague_absolutes) && evalData.vague_absolutes.length > 0) {
      riskBadges.push(`<span class="md-badge md-badge--warning">含模糊绝对词（${escapeHtml(evalData.vague_absolutes.join("、"))}）</span>`);
    }
    if (Array.isArray(evalData.negative_pivots) && evalData.negative_pivots.length > 0) {
      riskBadges.push('<span class="md-badge md-badge--warning">含否定转向句式</span>');
    }

    const cannibalHtml = hasConflict
      ? `<div class="geo-polish-warn" data-tpkg-cannibal-alert="1">
          <strong>站内防关键词蚕食提醒：</strong>
          ${conflicts.map((c) => `与当前项目已有文章 <strong>#${escapeHtml(String(c.article_id))}《${escapeHtml(c.title || "")}》</strong> 高度重合（${escapeHtml(String(Math.round(Number(c.similarity || 0) * 100)))}% · 命中 ${escapeHtml(c.matched_field === "seo_title" ? "SEO Title" : "主标题")}）`).join("；")}。建议调整切入角度或直接轻改旧文。
        </div>`
      : "";

    const blocks = Array.isArray(pkg.required_evidence_blocks) ? pkg.required_evidence_blocks : [];
    const blockTags = blocks
      .map((code) => `<span class="md-badge md-badge--neutral">${escapeHtml(EVIDENCE_SHORT_LABELS[code] || code)}</span>`)
      .join(" ");

    const cannibalBadge = hasConflict
      ? '<span class="md-badge md-badge--warning">站内蚕食风险</span>'
      : (cannibal.checked === false
          ? '<span class="md-badge md-badge--neutral">待选项目查重</span>'
          : '<span class="md-badge md-badge--success">无站内撞题</span>');

    return `<div class="geo-tpkg-item${hasConflict ? " is-conflict" : ""}" data-tpkg-card="${escapeHtml(String(pkg.id || idx))}">
      <div class="geo-polish-head">
        <div>
          <strong>${escapeHtml(pkg.id ? `${pkg.id} · ` : "")}${escapeHtml(pkg.title || "")}</strong>
        </div>
        <div class="geo-polish-actions">
          <span class="md-badge md-badge--${lenInfo.tone}">${escapeHtml(lenInfo.label)}</span>
          ${weightedBadge}
          ${cannibalBadge}
          ${riskBadges.join(" ")}
        </div>
      </div>

      ${cannibalHtml}

      <div class="geo-tpkg-meta-grid">
        <div><strong>SEO Title：</strong>${escapeHtml(pkg.seo_title || pkg.title || "")}</div>
        <div><strong>H1：</strong>${escapeHtml(pkg.h1 || pkg.title || "")}</div>
        <div><strong>Meta Description：</strong>${escapeHtml(pkg.meta_description || "—")}</div>
        <div><strong>OG Title / Desc：</strong>${escapeHtml(pkg.og_title || "")} · ${escapeHtml((pkg.og_description || "").slice(0, 48))}${(pkg.og_description || "").length > 48 ? "…" : ""}</div>
      </div>

      ${blockTags ? `<div class="geo-polish-actions"><span class="geo-polish-note">建议证据块：</span>${blockTags}</div>` : ""}

      <div class="geo-polish-actions">
        <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-tpkg-source="${escapeHtml(sourceKind)}" data-tpkg-index="${idx}" data-tpkg-handoff="explainer"${disabledAttr}>带入写科普（0 模型费）</button>
        <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-tpkg-source="${escapeHtml(sourceKind)}" data-tpkg-index="${idx}" data-tpkg-handoff="comparison"${disabledAttr}>带入写对比（0 模型费）</button>
        <button class="md-btn md-btn--ghost md-btn--sm" type="button" data-tpkg-source="${escapeHtml(sourceKind)}" data-tpkg-index="${idx}" data-tpkg-handoff="new_draft"${disabledAttr}>带入新建草稿（0 模型费）</button>
      </div>
    </div>`;
  }

  function ensureMaterialsPackagesHost() {
    let host = byId("matTitlePackagesHost");
    if (host) return host;
    const matHost = byId("matHost");
    const parent = matHost?.parentNode;
    if (!matHost || !parent || typeof document.createElement !== "function") return null;

    host = document.createElement("div");
    host.id = "matTitlePackagesHost";
    host.className = "geo-tpkg-panel";
    if (typeof parent.appendChild === "function") {
      parent.appendChild(host);
    }
    bindPackageDelegation(host);
    return host;
  }

  function renderMaterialsPackagesPanel(packages, project) {
    const host = ensureMaterialsPackagesHost();
    if (!host) return;

    if (state.materialsType && state.materialsType !== "title") {
      host.hidden = true;
      host.innerHTML = "";
      return;
    }

    host.hidden = false;
    if (!Array.isArray(packages) || packages.length === 0) {
      host.innerHTML = "";
      return;
    }

    const projectHint = project?.id
      ? `已关联项目「${escapeHtml(project.name || `#${project.id}`)}」完成同项目非回收站文章防蚕食查重（0 次模型调用）`
      : "选择项目后可自动核对同项目已有文章防蚕食重合度（0 次模型调用）";

    host.innerHTML = `<div class="geo-polish-card">
      <div class="geo-polish-head">
        <div>
          <strong>标题套件体检与零费用写作交接</strong>
          <p class="geo-polish-note">${projectHint}。点击「带入写科普 / 带入写对比 / 带入新建草稿」仅预填标题与 SEO/OG 元数据，绝不自动发起扣费执行。</p>
        </div>
        <span class="md-badge md-badge--neutral">0 模型调用</span>
      </div>
      <p class="geo-readiness-status" id="matTitlePackagesStatus" role="status" aria-live="polite" hidden></p>
      <div class="geo-tpkg-list">
        ${packages.map((pkg, idx) => renderPackageCardHtml(pkg, "materials", idx)).join("")}
      </div>
    </div>`;
  }

  function clearMaterialsPackagesPanel() {
    loadSeq++;
    matSyncGen++;
    activePackages = [];
    const host = byId("matTitlePackagesHost");
    if (host) {
      host.hidden = true;
      host.innerHTML = "";
    }
  }

  async function loadMaterialTitlePackages(projectOverride = null) {
    if (state.materialsType && state.materialsType !== "title") {
      clearMaterialsPackagesPanel();
      return [];
    }

    matSyncGen++;
    const project = projectOverride || state.selectedProject || null;
    const projectId = Number(project?.id || 0);
    const scope = projectScope(projectId);
    const reqId = ++loadSeq;

    const query = projectId > 0 ? `?project_id=${encodeURIComponent(projectId)}` : "";
    try {
      const body = await api(`/api/v1/materials/titles${query}`);
      const activeProjectId = projectOverride?.id ?? state.selectedProject?.id ?? 0;
      if (reqId !== loadSeq || scope !== projectScope(activeProjectId)) {
        return null;
      }
      if (state.materialsType && state.materialsType !== "title") {
        clearMaterialsPackagesPanel();
        return null;
      }

      activePackages = Array.isArray(body?.packages) ? body.packages : [];
      renderMaterialsPackagesPanel(activePackages, project);
      return activePackages;
    } catch (err) {
      const activeProjectId = projectOverride?.id ?? state.selectedProject?.id ?? 0;
      if (
        reqId === loadSeq
        && scope === projectScope(activeProjectId)
        && (!state.materialsType || state.materialsType === "title")
      ) {
        const host = ensureMaterialsPackagesHost();
        if (host) {
          host.hidden = false;
          host.innerHTML = `<p class="geo-readiness-status is-danger">${escapeHtml(errorText(err, "加载标题套件防蚕食评估失败。"))}</p>`;
        }
      }
      return null;
    }
  }

  function parseReportPayload(raw) {
    let parsed = raw;
    if (typeof raw === "string") {
      if (typeof GEO.tryParseJsonValue === "function") {
        parsed = GEO.tryParseJsonValue(raw);
      } else {
        try {
          parsed = JSON.parse(raw);
        } catch (_) {
          parsed = null;
        }
      }
    }
    return parsed && typeof parsed === "object" && !Array.isArray(parsed) ? parsed : null;
  }

  function appendReportPackagesIfNeeded(baseHtml, rawData) {
    const html = String(baseHtml ?? "");
    if (html.includes('id="reportTitlePackagesHost"')) {
      return html;
    }
    const parsed = parseReportPayload(rawData);
    if (!parsed) return html;
    const extra = renderReportTitlePackagesHtml(parsed);
    return extra ? html + extra : html;
  }

  function renderReportTitlePackagesHtml(data) {
    const pkgs = Array.isArray(data?.title_packages)
      ? data.title_packages
      : (Array.isArray(data?.packages) ? data.packages : []);
    if (pkgs.length === 0) return "";

    reportPackages = pkgs;
    return `<section class="geo-tpkg-panel" id="reportTitlePackagesHost">
      <div class="geo-polish-card">
        <div class="geo-polish-head">
          <div>
            <strong>候选标题套件 &amp; 站内防蚕食交接（零模型费用）</strong>
            <p class="geo-polish-note">点击下方按钮可将所选标题连同 SEO Title / Meta Description / OpenGraph 元数据一键预填至写作技能或新草稿，不会自动提交扣费。</p>
          </div>
          <span class="md-badge md-badge--neutral">0 模型调用</span>
        </div>
        <div class="geo-tpkg-list">
          ${pkgs.map((pkg, idx) => renderPackageCardHtml(pkg, "report", idx)).join("")}
        </div>
      </div>
    </section>`;
  }

  function hasSkillWithBriefFields(skillId) {
    const skills = Array.isArray(state.skills) ? state.skills : [];
    return skills.some(
      (item) => item?.id === skillId && Array.isArray(item.brief_fields) && item.brief_fields.length > 0,
    );
  }

  function injectSkillMetaPrefillFields(formEl, pkg) {
    if (!formEl || typeof document.createElement !== "function") return;

    let bar = byId("skillTitlePackageMetaBar");
    if (!bar) {
      bar = document.createElement("div");
      bar.id = "skillTitlePackageMetaBar";
      bar.className = "geo-polish-card";
      if (typeof formEl.insertBefore === "function" && formEl.firstChild) {
        formEl.insertBefore(bar, formEl.firstChild);
      } else if (typeof formEl.appendChild === "function") {
        formEl.appendChild(bar);
      }
    }

    bar.innerHTML = `<div class="geo-polish-head">
      <strong>已从标题套件带入 SEO / OpenGraph 元数据（确认后由你手动发起执行）</strong>
      <span class="md-badge md-badge--success">auto_execute: false · 0 模型调用</span>
    </div>
    <div class="geo-polish-grid">
      <div class="md-field">
        <label class="md-field-label" for="skillPrefillSeoTitle">SEO Title</label>
        <input class="md-input" id="skillPrefillSeoTitle" name="seo_title" type="text" maxlength="255" value="${escapeHtml(pkg.seo_title || pkg.title || "")}">
      </div>
      <div class="md-field">
        <label class="md-field-label" for="skillPrefillSeoDesc">Meta Description</label>
        <input class="md-input" id="skillPrefillSeoDesc" name="seo_description" type="text" maxlength="500" value="${escapeHtml(pkg.meta_description || "")}">
      </div>
      <div class="md-field">
        <label class="md-field-label" for="skillPrefillOgTitle">OG Title</label>
        <input class="md-input" id="skillPrefillOgTitle" name="og_title" type="text" maxlength="255" value="${escapeHtml(pkg.og_title || pkg.seo_title || pkg.title || "")}">
      </div>
      <div class="md-field">
        <label class="md-field-label" for="skillPrefillOgDesc">OG Description</label>
        <input class="md-input" id="skillPrefillOgDesc" name="og_description" type="text" maxlength="1000" value="${escapeHtml(pkg.og_description || pkg.meta_description || "")}">
      </div>
    </div>`;
  }

  async function handoffToWritingSkill(pkg, targetMode) {
    if (!pkg || !canWriteContent()) return false;

    const skillId = targetMode === "comparison"
      ? "yao-geo-comparison-builder"
      : "yao-geo-explainer-builder";

    const descriptor = {
      skill_id: skillId,
      auto_execute: false,
      project_id: Number(state.selectedProject?.id || 0) || null,
      title: String(pkg.title || ""),
      h1: String(pkg.h1 || pkg.title || ""),
      seo_title: String(pkg.seo_title || pkg.title || ""),
      seo_description: String(pkg.meta_description || ""),
      og_title: String(pkg.og_title || pkg.seo_title || pkg.title || ""),
      og_description: String(pkg.og_description || pkg.meta_description || ""),
      required_evidence_blocks: Array.isArray(pkg.required_evidence_blocks) ? [...pkg.required_evidence_blocks] : [],
    };
    state.pendingSkillPrefill = descriptor;

    if (!hasSkillWithBriefFields(skillId) && typeof GEO.loadSkills === "function") {
      try {
        await GEO.loadSkills();
      } catch (_) {
        // 技能列表异常交由宿主展示，绝不触发执行请求
      }
    }

    const foundSkill = (Array.isArray(state.skills) ? state.skills : []).find((s) => s?.id === skillId)
      || { id: skillId, name: targetMode === "comparison" ? "对比型文章" : "解释型文章" };

    if (typeof GEO.selectRecommendedSkill === "function") {
      GEO.selectRecommendedSkill(foundSkill);
    } else if (typeof GEO.openContentTools === "function") {
      await GEO.openContentTools(null, skillId);
    } else if (typeof GEO.openWorkspaceView === "function") {
      GEO.openWorkspaceView("skill");
    }

    const applyFieldValues = () => {
      const formEl = byId("skillBriefForm");
      if (formEl) {
        injectSkillMetaPrefillFields(formEl, pkg);
      }
      if (typeof document.querySelector !== "function") return;
      const topicSelectors = [
        '#skillBriefForm [name="topic"]',
        '#skillBriefForm [name="core_question"]',
        '#skillBriefForm [name="comparison_topic"]',
        '#skillBriefForm [name="title"]',
        '#skillBriefForm [name="query"]',
        "#skillQueryInput",
      ];
      for (const sel of topicSelectors) {
        const input = document.querySelector(sel);
        if (input) input.value = descriptor.title;
      }
      const seoTitleEl = document.querySelector('#skillBriefForm [name="seo_title"]');
      const seoDescEl = document.querySelector('#skillBriefForm [name="seo_description"]');
      const ogTitleEl = document.querySelector('#skillBriefForm [name="og_title"]');
      const ogDescEl = document.querySelector('#skillBriefForm [name="og_description"]');
      if (seoTitleEl) seoTitleEl.value = descriptor.seo_title;
      if (seoDescEl) seoDescEl.value = descriptor.seo_description;
      if (ogTitleEl) ogTitleEl.value = descriptor.og_title;
      if (ogDescEl) ogDescEl.value = descriptor.og_description;
    };

    applyFieldValues();
    setTimeout(applyFieldValues, 0);

    return descriptor;
  }

  function ensureDraftComposerPanel() {
    let panel = byId("clTitlePackageDraftPanel");
    if (panel) return panel;

    const clPanel = byId("contentLibraryPanel");
    if (!clPanel || typeof document.createElement !== "function") return null;

    panel = document.createElement("div");
    panel.id = "clTitlePackageDraftPanel";
    panel.className = "geo-polish-card";
    panel.hidden = true;

    const anchor = clPanel.children?.[1] || null;
    if (anchor && typeof clPanel.insertBefore === "function") {
      clPanel.insertBefore(panel, anchor);
    } else if (typeof clPanel.appendChild === "function") {
      clPanel.appendChild(panel);
    }

    panel.addEventListener("submit", (event) => {
      if (event.target?.id === "clTitlePackageDraftForm" || event.currentTarget === panel) {
        void submitTitlePackageDraftForm(event);
      }
    });
    panel.addEventListener("click", (event) => {
      const closeBtn = event.target?.closest?.("[data-tpkg-close-draft]");
      if (closeBtn) {
        panel.hidden = true;
      }
    });

    return panel;
  }

  function openNewDraftFromPackage(pkg) {
    if (!pkg || !canWriteContent()) return false;

    const contentType = ["explainer", "comparison", "ranking"].includes(String(pkg.recommended_content_type || ""))
      ? String(pkg.recommended_content_type)
      : "explainer";
    const h1 = String(pkg.h1 || pkg.title || "").trim();
    const blocks = Array.isArray(pkg.required_evidence_blocks) ? pkg.required_evidence_blocks : [];
    const blockGuide = blocks.map((code) => `- [ ] ${EVIDENCE_SHORT_LABELS[code] || code}`).join("\n");
    const skeletonBody = `# ${h1}\n\n${pkg.meta_description ? `${pkg.meta_description}\n\n` : ""}## 核心要点与结构提纲\n\n${blockGuide}\n`;

    const prefill = {
      auto_execute: false,
      project_id: Number(state.selectedProject?.id || 0) || null,
      title: String(pkg.title || ""),
      content_type: contentType,
      seo_title: String(pkg.seo_title || pkg.title || ""),
      seo_description: String(pkg.meta_description || ""),
      og_title: String(pkg.og_title || pkg.seo_title || pkg.title || ""),
      og_description: String(pkg.og_description || pkg.meta_description || ""),
      body_markdown: skeletonBody,
    };
    state.pendingDraftPrefill = prefill;

    if (typeof GEO.openWorkspaceView === "function") {
      GEO.openWorkspaceView("content-library");
    }

    const panel = ensureDraftComposerPanel();
    if (panel) {
      panel.hidden = false;
      panel.innerHTML = `<div class="geo-polish-head">
        <div>
          <strong>从标题套件新建文章草稿（零模型调用 · 不会自动发布）</strong>
          <p class="geo-polish-note">已自动预填主标题、H1、SEO Title、Meta Description、OpenGraph 与建议证据块骨架，确认无误后点击保存草稿。</p>
        </div>
        <button class="md-btn md-btn--ghost md-btn--sm" type="button" data-tpkg-close-draft="1">收起</button>
      </div>
      <form id="clTitlePackageDraftForm" class="geo-tpkg-panel" novalidate>
        <div class="geo-polish-grid">
          <div class="md-field">
            <label class="md-field-label" for="tpkgDraftTitle">文章标题 <span class="req">*</span></label>
            <input class="md-input" id="tpkgDraftTitle" name="title" type="text" required maxlength="500" value="${escapeHtml(prefill.title)}">
          </div>
          <div class="md-field">
            <label class="md-field-label" for="tpkgDraftType">文章类型</label>
            <select class="md-input" id="tpkgDraftType" name="content_type">
              <option value="explainer"${contentType === "explainer" ? " selected" : ""}>科普文章（explainer）</option>
              <option value="comparison"${contentType === "comparison" ? " selected" : ""}>对比文章（comparison）</option>
              <option value="ranking"${contentType === "ranking" ? " selected" : ""}>榜单文章（ranking）</option>
              <option value="general">通用文章（general）</option>
            </select>
          </div>
          <div class="md-field">
            <label class="md-field-label" for="tpkgDraftSeoTitle">SEO Title</label>
            <input class="md-input" id="tpkgDraftSeoTitle" name="seo_title" type="text" maxlength="255" value="${escapeHtml(prefill.seo_title)}">
          </div>
          <div class="md-field">
            <label class="md-field-label" for="tpkgDraftSeoDesc">SEO Description</label>
            <input class="md-input" id="tpkgDraftSeoDesc" name="seo_description" type="text" maxlength="500" value="${escapeHtml(prefill.seo_description)}">
          </div>
          <div class="md-field">
            <label class="md-field-label" for="tpkgDraftOgTitle">OG Title</label>
            <input class="md-input" id="tpkgDraftOgTitle" name="og_title" type="text" maxlength="255" value="${escapeHtml(prefill.og_title)}">
          </div>
          <div class="md-field">
            <label class="md-field-label" for="tpkgDraftOgDesc">OG Description</label>
            <input class="md-input" id="tpkgDraftOgDesc" name="og_description" type="text" maxlength="1000" value="${escapeHtml(prefill.og_description)}">
          </div>
        </div>
        <div class="md-field">
          <label class="md-field-label" for="tpkgDraftBody">草稿正文（Markdown）</label>
          <textarea class="md-input geo-pubmeta-textarea" id="tpkgDraftBody" name="body_markdown" rows="6">${escapeHtml(prefill.body_markdown)}</textarea>
        </div>
        <div class="geo-polish-actions">
          <button class="md-btn md-btn--primary md-btn--sm" id="tpkgDraftSaveBtn" type="submit">保存为新草稿（0 模型调用）</button>
          <button class="md-btn md-btn--ghost md-btn--sm" type="button" data-tpkg-close-draft="1">取消</button>
        </div>
        <p class="geo-readiness-status" id="tpkgDraftStatusMsg" role="status" aria-live="polite" hidden></p>
      </form>`;
    }

    return prefill;
  }

  async function submitTitlePackageDraftForm(event) {
    event?.preventDefault?.();
    if (!canWriteContent() || draftSaveInFlight) return null;

    const projectId = Number(state.selectedProject?.id || state.pendingDraftPrefill?.project_id || 0);
    const statusEl = byId("tpkgDraftStatusMsg");
    if (!projectId) {
      showStatus(statusEl, "请先选择项目后再保存文章草稿。", "danger");
      return null;
    }

    const title = String(byId("tpkgDraftTitle")?.value ?? "").trim();
    if (!title) {
      showStatus(statusEl, "文章标题不能为空。", "danger");
      return null;
    }

    const payload = {
      project_id: projectId,
      title,
      content_type: String(byId("tpkgDraftType")?.value || "explainer"),
      status: "draft",
      source_type: "draft",
      seo_title: String(byId("tpkgDraftSeoTitle")?.value ?? "").trim() || null,
      seo_description: String(byId("tpkgDraftSeoDesc")?.value ?? "").trim().slice(0, 500) || null,
      summary: String(byId("tpkgDraftSeoDesc")?.value ?? "").trim().slice(0, 2000) || null,
      og_title: String(byId("tpkgDraftOgTitle")?.value ?? "").trim() || null,
      og_description: String(byId("tpkgDraftOgDesc")?.value ?? "").trim() || null,
      body_markdown: String(byId("tpkgDraftBody")?.value ?? ""),
    };

    const scope = projectScope(projectId);
    draftSaveInFlight = true;
    const saveBtn = byId("tpkgDraftSaveBtn");
    if (saveBtn) saveBtn.disabled = true;
    showStatus(statusEl, "正在保存草稿（0 次模型调用）…", "neutral");

    try {
      const res = await api("/api/v1/articles", {
        method: "POST",
        body: payload,
      });

      if (scope !== projectScope(state.selectedProject?.id || projectId)) {
        return null;
      }

      const created = res?.data || res;
      const panel = byId("clTitlePackageDraftPanel");
      if (panel) panel.hidden = true;

      if (typeof GEO.loadContentLibrary === "function") {
        await GEO.loadContentLibrary();
      }
      if (created?.id && typeof GEO.clOpenDrawer === "function") {
        await GEO.clOpenDrawer(created);
      }

      return created;
    } catch (err) {
      if (scope === projectScope(state.selectedProject?.id || projectId)) {
        showStatus(statusEl, errorText(err, "保存草稿失败。"), "danger");
      }
      return null;
    } finally {
      draftSaveInFlight = false;
      const btn = byId("tpkgDraftSaveBtn");
      if (btn) btn.disabled = false;
    }
  }

  async function handoffTitlePackage(pkg, handoffType) {
    if (!pkg || !canWriteContent()) return false;
    if (handoffType === "new_draft") {
      return openNewDraftFromPackage(pkg);
    }
    if (handoffType === "comparison") {
      return handoffToWritingSkill(pkg, "comparison");
    }
    return handoffToWritingSkill(pkg, "explainer");
  }

  function bindPackageDelegation(container) {
    if (!container || container.dataset?.tpkgBound === "1") return;
    if (container.dataset) container.dataset.tpkgBound = "1";

    container.addEventListener("click", (event) => {
      const btn = event.target?.closest?.("[data-tpkg-handoff]");
      if (!btn || btn.disabled) return;
      const source = btn.dataset.tpkgSource;
      const idx = Number(btn.dataset.tpkgIndex);
      const list = source === "report" ? reportPackages : activePackages;
      const pkg = Array.isArray(list) ? list[idx] : null;
      if (pkg) {
        void handoffTitlePackage(pkg, btn.dataset.tpkgHandoff);
      }
    });
  }

  function isNodeWithin(node, root) {
    if (!node || !root) return false;
    if (node === root) return true;
    if (typeof root.contains === "function") {
      return root.contains(node);
    }
    let cur = node.parentNode || null;
    while (cur) {
      if (cur === root) return true;
      cur = cur.parentNode || null;
    }
    return false;
  }

  function isMatHostTransientLoading(matHost) {
    if (!matHost || typeof matHost.querySelector !== "function") return false;
    const loadingNode = matHost.querySelector('[data-state="loading"]');
    const populatedNode = matHost.querySelector('[data-state="populated"]');
    return Boolean(loadingNode && !loadingNode.hidden && (!populatedNode || populatedNode.hidden));
  }

  function scheduleMaterialsPackagesSync(fromRows = false) {
    if (fromRows) pendingRowsMutation = true;
    if (matSyncQueued) return;
    matSyncQueued = true;
    const queuedGen = matSyncGen;

    const flush = () => {
      matSyncQueued = false;
      const sawRows = pendingRowsMutation;
      pendingRowsMutation = false;

      if (queuedGen !== matSyncGen) return;

      if (state.materialsType && state.materialsType !== "title") {
        clearMaterialsPackagesPanel();
        return;
      }

      const matHost = byId("matHost");
      if (!sawRows && isMatHostTransientLoading(matHost)) {
        return;
      }

      void loadMaterialTitlePackages();
    };

    if (typeof queueMicrotask === "function") {
      queueMicrotask(flush);
    } else {
      Promise.resolve().then(flush);
    }
  }

  function bindMaterialsAutoSync() {
    const matTabs = byId("matTabs");
    if (matTabs && matTabs.dataset?.tpkgTabsBound !== "1") {
      if (matTabs.dataset) matTabs.dataset.tpkgTabsBound = "1";
      matTabs.addEventListener("click", (event) => {
        const tab = event?.target?.closest?.("[data-mat-tab]");
        const nextType = tab?.dataset?.matTab || state.materialsType || "title";
        if (nextType !== "title") {
          clearMaterialsPackagesPanel();
          return;
        }
        scheduleMaterialsPackagesSync(false);
      });
    }

    const ObserverCtor = typeof MutationObserver === "function"
      ? MutationObserver
      : window.MutationObserver;
    if (typeof ObserverCtor !== "function") return;

    const matHost = byId("matHost");
    const matRows = byId("matRows");
    if (!matHost && !matRows) return;

    const observer = new ObserverCtor((records) => {
      const pkgHost = byId("matTitlePackagesHost");
      let relevant = false;
      let touchedRows = false;

      for (const rec of Array.isArray(records) ? records : []) {
        const target = rec?.target || null;
        if (!target) continue;
        if (pkgHost && isNodeWithin(target, pkgHost)) continue;

        const inRows = isNodeWithin(target, matRows);
        const inHost = isNodeWithin(target, matHost);
        if (!inRows && !inHost) continue;

        relevant = true;
        if (inRows) touchedRows = true;
      }

      if (!relevant) return;

      if (state.materialsType && state.materialsType !== "title") {
        clearMaterialsPackagesPanel();
        return;
      }
      scheduleMaterialsPackagesSync(touchedRows);
    });

    if (matHost) {
      observer.observe(matHost, {
        childList: true,
        subtree: true,
        attributes: true,
        attributeFilter: ["hidden", "data-state"],
      });
    }
    if (matRows && !isNodeWithin(matRows, matHost)) {
      observer.observe(matRows, {
        childList: true,
        subtree: true,
      });
    }
  }

  const baseLoadMaterials = GEO.loadMaterials;
  if (typeof baseLoadMaterials === "function") {
    GEO.loadMaterials = async function wrappedTitlePackagesLoadMaterials() {
      const res = await baseLoadMaterials.apply(this, arguments);
      await loadMaterialTitlePackages();
      return res;
    };
  }

  const baseRenderCompactTitleReport = GEO.renderCompactTitleReport;
  if (typeof baseRenderCompactTitleReport === "function") {
    GEO.renderCompactTitleReport = function wrappedCompactTitleReport(data) {
      const baseHtml = baseRenderCompactTitleReport.apply(this, arguments);
      return appendReportPackagesIfNeeded(baseHtml, data);
    };
  }

  const baseRenderStructuredReportHtml = GEO.renderStructuredReportHtml;
  if (typeof baseRenderStructuredReportHtml === "function") {
    GEO.renderStructuredReportHtml = function wrappedStructuredReportWithTitlePackages(data) {
      const baseHtml = baseRenderStructuredReportHtml.apply(this, arguments);
      return appendReportPackagesIfNeeded(baseHtml, data);
    };
  }

  const baseRenderProjectHome = GEO.renderProjectHome;
  if (typeof baseRenderProjectHome === "function") {
    GEO.renderProjectHome = function wrappedTitlePackagesProjectHome(project) {
      const res = baseRenderProjectHome.apply(this, arguments);
      if (!byId("materialsPanel")?.hidden && (!state.materialsType || state.materialsType === "title")) {
        void loadMaterialTitlePackages(project);
      }
      return res;
    };
  }

  if (typeof GEO.registerViewLoader === "function") {
    GEO.registerViewLoader("materials", () => loadMaterialTitlePackages());
  }

  bindMaterialsAutoSync();

  for (const container of [
    byId("resultPageBody") || GEO.elements?.resultPageBody,
    byId("assetResult") || GEO.elements?.assetResult,
    byId("skillExecutionResult") || GEO.elements?.skillExecutionResult,
  ]) {
    if (container) {
      bindPackageDelegation(container);
    }
  }

  Object.assign(GEO, {
    loadMaterialTitlePackages,
    handoffTitlePackage,
    openNewDraftFromPackage,
    submitTitlePackageDraftForm,
    renderReportTitlePackagesHtml,
  });
})();
