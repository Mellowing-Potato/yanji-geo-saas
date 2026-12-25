/* ============================================================================
   GEO-10：技能运营分层与三大高频运营微动作快捷预填（public/geo-micro-actions.js）

   红线契约：
   - 预填动作绝不自动调用 submit() / runSelectedSkill() / POST /api/v1/skills/execute*；
   - 仅把本项目已核实监测/冲突/信源数据填入现有技能表单，必须由用户人工确认后手动点击「开始执行」；
   - 请求绑定 (tenantId, projectId, requestSeq)，切换项目或工作区时丢弃迟到响应；
   - 复制确定性勘误包严格校验 navigator.clipboard?.writeText，缺失或拒绝时走手动复制提示，绝不误报已复制。
   ============================================================================ */
(() => {
  const GEO = window.GEO;
  if (!GEO) return;

  const TIER_FILTERS = [
    { key: "all", label: "全部分层" },
    { key: "high_frequency_ops", label: "高频运营动作（周/日级）" },
    { key: "strategic_report", label: "战略诊断大报告（月/季级）" },
  ];

  let requestSeq = 0;
  let cachedProjectId = null;
  let cachedPayload = null;
  let panelExpanded = false;
  let userToggledPanel = false;

  function countActionableItems(payload) {
    const actions = Array.isArray(payload?.actions) ? payload.actions : [];
    return actions.reduce((sum, action) => {
      if (action?.available !== true || !Array.isArray(action.items)) return sum;
      return sum + action.items.length;
    }, 0);
  }

  function syncMicroActionsCollapse(totalItems = 0, forceExpand = false) {
    const body = byId("skillMicroActionsBody");
    const toggle = byId("toggleMicroActionsButton");
    const badge = byId("skillMicroActionsCountBadge");
    if (forceExpand) {
      panelExpanded = true;
    } else if (!userToggledPanel) {
      panelExpanded = totalItems > 0;
    }
    if (body) body.hidden = !panelExpanded;
    if (toggle) {
      toggle.setAttribute?.("aria-expanded", String(Boolean(panelExpanded)));
      toggle.textContent = panelExpanded ? "收起" : "展开微动作";
    }
    if (badge) {
      badge.textContent = totalItems > 0 ? `${totalItems} 条待处理建议` : "暂无候选 · 按需展开";
    }
  }

  function byId(id) {
    return document.getElementById(id);
  }

  function esc(value) {
    if (typeof GEO.escapeHtml === "function") return GEO.escapeHtml(value);
    return String(value ?? "").replace(/[&<>"']/g, (ch) => ({
      "&": "&amp;",
      "<": "&lt;",
      ">": "&gt;",
      '"': "&quot;",
      "'": "&#39;",
    }[ch]));
  }

  function currentIdentity() {
    return {
      tenantId: Number(GEO.state?.session?.tenant?.id || 0),
      projectId: Number(GEO.state?.selectedProject?.id || 0),
    };
  }

  function setStatus(node, text, variant = "neutral") {
    if (!node) return;
    if (typeof GEO.setMessage === "function") {
      GEO.setMessage(node, text, variant);
      return;
    }
    node.textContent = text;
    if (node.dataset) node.dataset.variant = variant;
  }

  function renderTierFilters() {
    const container = byId("skillTierFilters");
    if (!container) return;
    const state = GEO.state || {};
    const activeTier = state.skillTier || "all";
    container.innerHTML = TIER_FILTERS.map((item) => `
      <button class="filter-chip" type="button" data-skill-tier="${esc(item.key)}" aria-pressed="${activeTier === item.key ? "true" : "false"}">
        ${esc(item.label)}
      </button>
    `).join("");
    container.querySelectorAll("[data-skill-tier]").forEach((btn) => {
      btn.addEventListener("click", () => {
        if (GEO.state) GEO.state.skillTier = btn.dataset.skillTier || "all";
        renderTierFilters();
        GEO.renderSkillWorkspace?.();
      });
    });
  }

  function findCandidateItem(actionKey, itemId) {
    const actions = Array.isArray(cachedPayload?.actions) ? cachedPayload.actions : [];
    const action = actions.find((a) => a?.action_key === actionKey);
    if (!action || !Array.isArray(action.items)) return null;
    return action.items.find((item) => String(item?.id) === String(itemId)) || null;
  }

  /**
   * 仅预填目标技能表单与补充说明，绝不触发任何模型提交。
   */
  function applyMicroActionPrefill(actionKey, itemId) {
    const item = findCandidateItem(actionKey, itemId);
    const prefill = item?.prefill;
    if (!item || !prefill || !prefill.skill_id) {
      setStatus(byId("skillMicroActionsMessage"), "未找到对应的微动作预填数据，请刷新后重试。", "warning");
      return false;
    }

    if (GEO.state) {
      GEO.state.skillTier = "all";
      GEO.state.skillStage = "all";
    }
    renderTierFilters();

    if (typeof GEO.selectRecommendedSkill === "function") {
      GEO.selectRecommendedSkill({
        id: prefill.skill_id,
        name: item.target_skill_name || prefill.skill_id,
      });
    } else if (typeof GEO.openWorkspaceView === "function") {
      GEO.openWorkspaceView("skill");
    }

    const fillNow = () => {
      const form = document.querySelector?.("#skillBriefForm");
      if (!form) return;
      const fields = prefill.fields && typeof prefill.fields === "object" ? prefill.fields : {};
      Object.entries(fields).forEach(([key, val]) => {
        const input = form.querySelector?.(`[name="${key}"]`);
        if (input && val !== undefined && val !== null) {
          input.value = String(val);
        }
      });
      const queryInput = form.querySelector?.('[name="query"]') || byId("skillBriefQuery");
      if (queryInput && prefill.query) {
        queryInput.value = String(prefill.query);
      }
      const briefMsg = byId("skillBriefMessage");
      setStatus(
        briefMsg,
        `已预填「${item.target_skill_name || prefill.skill_id}」（未发起模型调用、零费用）；请人工核对字段与事实来源后手动点击「开始执行」。`,
        "neutral",
      );
    };

    if (typeof queueMicrotask === "function") queueMicrotask(fillNow);
    else setTimeout(fillNow, 0);

    setStatus(
      byId("skillMicroActionsMessage"),
      `已预填「${item.title}」至「${item.target_skill_name || prefill.skill_id}」表单（零静默扣费），请核对后手动执行。`,
      "success",
    );
    return true;
  }

  /**
   * 复制零费用确定性事实勘误包；遵循 R10 边界：缺失或拒绝剪贴板接口时不得误报成功。
   */
  async function copyDeterministicPack(actionKey, itemId) {
    const item = findCandidateItem(actionKey, itemId);
    const copyText = item?.deterministic_pack?.copy_markdown;
    const statusNode = byId("skillMicroActionsMessage");
    if (!copyText) {
      setStatus(statusNode, "当前条目没有可复制的勘误内容。", "warning");
      return false;
    }
    const clipboard = globalThis.navigator?.clipboard;
    if (!clipboard || typeof clipboard.writeText !== "function") {
      setStatus(statusNode, "当前浏览器环境不支持自动复制剪贴板，请展开勘误包手动复制。", "warning");
      return false;
    }
    try {
      await clipboard.writeText(String(copyText));
      setStatus(statusNode, `已复制「${item.title}」零费用勘误包（FAQ + 官网段落 + JSON-LD）。`, "success");
      return true;
    } catch {
      setStatus(statusNode, "剪贴板写入被拒绝或失败，请展开勘误包手动复制。", "warning");
      return false;
    }
  }

  function renderActionCard(action) {
    const items = Array.isArray(action?.items) ? action.items : [];
    const available = action?.available === true && items.length > 0;
    const key = String(action?.action_key || "");

    const bodyHtml = !available
      ? `<p class="hint">${esc(action?.empty_reason || "当前项目暂无可用候选条目。")}</p>`
      : `<div class="rm-list">${items.map((item) => {
          const metaParts = [];
          if (Array.isArray(item.missing_engines) && item.missing_engines.length > 0) {
            metaParts.push(`缺失引擎：${item.missing_engines.join("、")}`);
          }
          if (Array.isArray(item.cited_domains) && item.cited_domains.length > 0) {
            metaParts.push(`引用线索：${item.cited_domains.slice(0, 3).join("、")}`);
          }
          if (item.expected_statement) {
            metaParts.push(`标准口径：${item.expected_statement}`);
          }
          if (item.target_platform_label) {
            metaParts.push(`目标平台：${item.target_platform_label}`);
          }
          const hasPack = Boolean(item?.deterministic_pack?.copy_markdown);
          return `
            <article class="rm-card" data-ma-item-id="${esc(item.id)}">
              <div class="rm-card-head">
                <strong>${esc(item.title || "")}</strong>
                <span class="md-badge md-badge--neutral">${esc(item.target_skill_name || "内容优化")}</span>
              </div>
              ${metaParts.length ? `<p class="hint">${esc(metaParts.join(" · "))}</p>` : ""}
              ${hasPack ? `<details class="pj-more-fields"><summary class="pj-more-summary"><span class="pj-more-title">查看零费用确定性勘误包（FAQ / 官网段落 / JSON-LD）</span></summary><div class="pj-more-body"><pre class="execution-output">${esc(item.deterministic_pack.copy_markdown)}</pre></div></details>` : ""}
              <div class="work-resume-links">
                <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-ma-prefill="${esc(key)}" data-ma-item="${esc(item.id)}">预填表单（不扣费）</button>
                ${hasPack ? `<button class="md-btn md-btn--secondary md-btn--sm" type="button" data-ma-copy-pack="${esc(key)}" data-ma-item="${esc(item.id)}">复制勘误包</button>` : ""}
              </div>
            </article>
          `;
        }).join("")}</div>`;

    return `
      <section class="rm-card" data-ma-action="${esc(key)}">
        <div class="rm-card-head">
          <strong>${esc(action?.title || key)}</strong>
          <span class="md-badge ${available ? "md-badge--primary" : "md-badge--neutral"}">${available ? `${items.length} 条可用` : "暂无候选"}</span>
        </div>
        <p class="hint">${esc(action?.summary || "")}</p>
        ${bodyHtml}
      </section>
    `;
  }

  function renderMicroActions(payload) {
    const grid = byId("skillMicroActionsGrid");
    const statusNode = byId("skillMicroActionsMessage");
    if (!grid) return;

    const actions = Array.isArray(payload?.actions) ? payload.actions : [];
    const totalItems = countActionableItems(payload);
    syncMicroActionsCollapse(totalItems);
    if (actions.length === 0) {
      grid.innerHTML = "";
      setStatus(statusNode, "当前项目暂无高频微动作候选数据。", "neutral");
      return;
    }

    grid.innerHTML = actions.map(renderActionCard).join("");
    setStatus(
      statusNode,
      payload?.zero_silent_spend_notice || "预填不发起模型调用，需人工核对表单后手动点击「开始执行」。",
      "neutral",
    );
  }

  async function loadMicroActionCandidates(force = false) {
    const { tenantId, projectId } = currentIdentity();
    const grid = byId("skillMicroActionsGrid");
    const statusNode = byId("skillMicroActionsMessage");
    renderTierFilters();

    if (!projectId) {
      cachedProjectId = null;
      cachedPayload = null;
      userToggledPanel = false;
      syncMicroActionsCollapse(0);
      if (grid) grid.innerHTML = "";
      setStatus(statusNode, "请先选择项目，系统将读取本项目监测与事实卡数据生成零费用预填建议。", "neutral");
      return null;
    }

    if (cachedProjectId !== projectId) {
      userToggledPanel = false;
    }

    if (!force && cachedProjectId === projectId && cachedPayload) {
      renderMicroActions(cachedPayload);
      return cachedPayload;
    }

    const seq = ++requestSeq;
    setStatus(statusNode, "正在汇总本项目高频运营微动作候选（只读、零模型费用）...", "neutral");

    try {
      const payload = await GEO.api(`/api/v1/projects/${projectId}/micro-actions/candidates`);
      const now = currentIdentity();
      if (seq !== requestSeq || now.tenantId !== tenantId || now.projectId !== projectId) {
        return null;
      }
      cachedProjectId = projectId;
      cachedPayload = payload;
      renderMicroActions(payload);
      return payload;
    } catch (error) {
      const now = currentIdentity();
      if (seq !== requestSeq || now.tenantId !== tenantId || now.projectId !== projectId) {
        return null;
      }
      cachedProjectId = null;
      cachedPayload = null;
      if (grid) grid.innerHTML = "";
      setStatus(statusNode, error?.message || "读取高频微动作候选失败。", "danger");
      return null;
    }
  }

  function bindMicroActionEvents() {
    const panel = byId("skillMicroActionsPanel");
    if (panel && panel.dataset?.maBound !== "1") {
      if (panel.dataset) panel.dataset.maBound = "1";
      panel.addEventListener("click", (event) => {
        const prefillBtn = event.target?.closest?.("[data-ma-prefill]");
        if (prefillBtn) {
          applyMicroActionPrefill(prefillBtn.dataset.maPrefill, prefillBtn.dataset.maItem);
          return;
        }
        const copyBtn = event.target?.closest?.("[data-ma-copy-pack]");
        if (copyBtn) {
          void copyDeterministicPack(copyBtn.dataset.maCopyPack, copyBtn.dataset.maItem);
        }
      });
    }
    const toggleBtn = byId("toggleMicroActionsButton");
    if (toggleBtn && toggleBtn.dataset?.maBound !== "1") {
      if (toggleBtn.dataset) toggleBtn.dataset.maBound = "1";
      toggleBtn.addEventListener("click", () => {
        userToggledPanel = true;
        panelExpanded = !panelExpanded;
        syncMicroActionsCollapse(countActionableItems(cachedPayload));
      });
    }
    const reloadBtn = byId("reloadMicroActionsButton");
    if (reloadBtn && reloadBtn.dataset?.maBound !== "1") {
      if (reloadBtn.dataset) reloadBtn.dataset.maBound = "1";
      reloadBtn.addEventListener("click", () => {
        userToggledPanel = true;
        syncMicroActionsCollapse(countActionableItems(cachedPayload), true);
        void loadMicroActionCandidates(true);
      });
    }
  }

  if (typeof GEO.registerViewLoader === "function") {
    GEO.registerViewLoader("skill", () => {
      bindMicroActionEvents();
      return loadMicroActionCandidates(false);
    });
  }

  Object.assign(GEO, {
    renderSkillTierFilters: renderTierFilters,
    loadMicroActionCandidates,
    applyMicroActionPrefill,
    copyDeterministicCorrectionPack: copyDeterministicPack,
  });

  if (typeof document !== "undefined") {
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", () => {
        bindMicroActionEvents();
        renderTierFilters();
      });
    } else {
      bindMicroActionEvents();
      renderTierFilters();
    }
  }
})();
