/* ============================================================================
   M2：项目级内容实体档案与 L1/L2 具名引语白名单工作区
   独立挂载于项目主页（#projectEntityProfileModule），依赖 window.GEO。
   严守：独立读写 content_entity_profile（不触碰监测口径哈希）、零模型调用、
         在途保存互斥锁、切项目/工作区/账号丢弃迟到响应、零内联样式。
   ============================================================================ */
(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO) return;

  const { state, api } = GEO;
  const byId = (id) => document.getElementById(id);

  const MAX_QUOTES = 20;
  const MARKET_LABELS = {
    domestic: "国内中文",
    global: "出海英文",
    bilingual: "中英双语",
  };

  let activeScope = "";
  let activeProjectId = 0;
  let loadRequestId = 0;
  let saveBusy = false;
  let quoteDrafts = [];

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
    if (!value) return "";
    if (typeof GEO.formatDate === "function") {
      return GEO.formatDate(value);
    }
    return String(value);
  }

  function scopeForProject(projectId) {
    const tenantPart = String(state.session?.tenant?.id ?? state.user?.tenant_id ?? state.workspace?.id ?? "0");
    const userPart = String(state.session?.user?.id ?? state.user?.id ?? "0");
    return `${tenantPart}:${userPart}:${Number(projectId || 0)}`;
  }

  function currentScope() {
    return scopeForProject(state.selectedProject?.id || activeProjectId);
  }

  function canEditProfile() {
    const role = String(state.session?.user?.role ?? state.user?.role ?? "").toLowerCase();
    return role !== "viewer";
  }

  function splitLinesOrCommas(raw) {
    return String(raw ?? "")
      .split(/[\r\n,，]+/)
      .map((item) => item.trim())
      .filter(Boolean);
  }

  function splitUrlLines(raw) {
    return String(raw ?? "")
      .split(/[\r\n,\s]+/)
      .map((item) => item.trim())
      .filter(Boolean);
  }

  function normalizeQuoteItem(item = {}) {
    const tier = item?.verification_tier === "L1_verified"
      ? "L1_verified"
      : "L2_draft_pending_confirm";
    return {
      speaker: String(item?.speaker ?? "").trim(),
      role: String(item?.role ?? "").trim(),
      organization: String(item?.organization ?? "").trim(),
      verification_tier: tier,
      source_url: String(item?.source_url ?? "").trim(),
      quote: String(item?.quote ?? "").trim(),
    };
  }

  function syncQuotesFromDom() {
    quoteDrafts = quoteDrafts.map((existing, idx) => {
      const speakerEl = byId(`epQuoteSpeaker_${idx}`);
      const roleEl = byId(`epQuoteRole_${idx}`);
      const orgEl = byId(`epQuoteOrg_${idx}`);
      const tierEl = byId(`epQuoteTier_${idx}`);
      const urlEl = byId(`epQuoteUrl_${idx}`);
      const quoteEl = byId(`epQuoteText_${idx}`);

      return normalizeQuoteItem({
        speaker: speakerEl ? speakerEl.value : existing.speaker,
        role: roleEl ? roleEl.value : existing.role,
        organization: orgEl ? orgEl.value : existing.organization,
        verification_tier: tierEl ? tierEl.value : existing.verification_tier,
        source_url: urlEl ? urlEl.value : existing.source_url,
        quote: quoteEl ? quoteEl.value : existing.quote,
      });
    });
  }

  function setBusyState() {
    const editable = canEditProfile() && activeProjectId > 0 && !saveBusy;
    const saveBtn = byId("epSaveButton");
    const addQuoteBtn = byId("epAddQuoteButton");
    const reloadBtn = byId("epReloadButton");

    if (saveBtn) saveBtn.disabled = !editable;
    if (addQuoteBtn) addQuoteBtn.disabled = !editable || quoteDrafts.length >= MAX_QUOTES;
    if (reloadBtn) reloadBtn.disabled = activeProjectId <= 0 || saveBusy;
  }

  function renderConfiguredBadge(profile) {
    const badge = byId("epConfiguredBadge");
    if (!badge) return;

    if (!profile) {
      badge.className = "md-badge md-badge--neutral";
      badge.textContent = "未选择项目";
      return;
    }

    const marketLabel = MARKET_LABELS[profile.target_market] || MARKET_LABELS.domestic;
    const quotes = Array.isArray(profile.attributed_quotes) ? profile.attributed_quotes : [];
    const l1Count = quotes.filter((q) => q?.verification_tier === "L1_verified").length;
    const l2Count = quotes.filter((q) => q?.verification_tier === "L2_draft_pending_confirm").length;

    if (profile.configured) {
      badge.className = "md-badge md-badge--success";
      const quotePart = quotes.length > 0 ? `L1 ${l1Count} / L2 ${l2Count}` : "L3 空引语保护";
      badge.textContent = `已配置 · ${marketLabel} · ${quotePart}`;
    } else {
      badge.className = "md-badge md-badge--neutral";
      badge.textContent = `默认口径 · ${marketLabel} · L3 空引语保护`;
    }
  }

  function renderQuotesList() {
    const listEl = byId("epQuotesList");
    if (!listEl) return;

    if (quoteDrafts.length === 0) {
      listEl.innerHTML = `<div class="md-empty md-empty--sm">
        <div class="md-empty-title">当前未登记具名引语（L3 空引语保护态）</div>
        <p>写作链路已自动启用反幻觉安全阀：正文严禁编造“某专家/某客户/某 CTO 表示”等虚构发言人。点击右上方「+ 新增具名引语」可添加 L1 已核实或 L2 待确认引语。</p>
      </div>`;
      setBusyState();
      return;
    }

    const disabledAttr = canEditProfile() && !saveBusy ? "" : " disabled";

    listEl.innerHTML = quoteDrafts.map((item, idx) => {
      const isL1 = item.verification_tier === "L1_verified";
      const badgeClass = isL1 ? "md-badge md-badge--success" : "md-badge md-badge--warning";
      const badgeLabel = isL1 ? "L1 已核实可直引" : "L2 待确认草拟";

      return `<div class="ep-quote-card" data-ep-quote-row="${idx}">
        <div class="ep-quote-head">
          <div class="fc-card-badges">
            <span class="md-badge md-badge--neutral">引语 #${idx + 1}</span>
            <span class="${badgeClass}">${esc(badgeLabel)}</span>
          </div>
          <button class="md-btn md-btn--ghost md-btn--sm" type="button" data-ep-remove-quote="${idx}"${disabledAttr}>移除</button>
        </div>
        <div class="fc-form-grid">
          <div class="md-field">
            <label class="md-field-label" for="epQuoteSpeaker_${idx}">发言人姓名 <span class="req">*</span></label>
            <input class="md-input" id="epQuoteSpeaker_${idx}" type="text" maxlength="120" value="${esc(item.speaker)}" placeholder="例如：林蔚"${disabledAttr}>
          </div>
          <div class="md-field">
            <label class="md-field-label" for="epQuoteRole_${idx}">职务 / 头衔</label>
            <input class="md-input" id="epQuoteRole_${idx}" type="text" maxlength="120" value="${esc(item.role)}" placeholder="例如：首席架构师"${disabledAttr}>
          </div>
          <div class="md-field">
            <label class="md-field-label" for="epQuoteOrg_${idx}">所属机构</label>
            <input class="md-input" id="epQuoteOrg_${idx}" type="text" maxlength="160" value="${esc(item.organization)}" placeholder="例如：青松数科"${disabledAttr}>
          </div>
          <div class="md-field">
            <label class="md-field-label" for="epQuoteTier_${idx}">核验等级</label>
            <select class="md-input" id="epQuoteTier_${idx}"${disabledAttr}>
              <option value="L1_verified"${isL1 ? " selected" : ""}>L1_verified（已核实公开引语）</option>
              <option value="L2_draft_pending_confirm"${!isL1 ? " selected" : ""}>L2_draft_pending_confirm（待确认草拟）</option>
            </select>
          </div>
        </div>
        <div class="ep-split-grid">
          <div class="md-field">
            <label class="md-field-label" for="epQuoteText_${idx}">引语原文（500 字内） <span class="req">*</span></label>
            <textarea class="md-input ep-textarea" id="epQuoteText_${idx}" rows="2" maxlength="500" placeholder="填写发言人真实公开或待确认原话"${disabledAttr}>${esc(item.quote)}</textarea>
          </div>
          <div class="md-field">
            <label class="md-field-label" for="epQuoteUrl_${idx}">公开出处 http(s) 链接（选填）</label>
            <input class="md-input md-input--mono" id="epQuoteUrl_${idx}" type="url" maxlength="1000" value="${esc(item.source_url)}" placeholder="https://example.com/interview"${disabledAttr}>
          </div>
        </div>
      </div>`;
    }).join("");

    setBusyState();
  }

  function applyProfileToForm(profile) {
    const data = profile && typeof profile === "object" ? profile : {};
    const contact = data.contact_point && typeof data.contact_point === "object" ? data.contact_point : {};

    const setVal = (id, val) => {
      const el = byId(id);
      if (el) el.value = val == null ? "" : String(val);
    };

    setVal("epLegalNameInput", data.legal_name || "");
    setVal("epTargetMarketSelect", data.target_market || "domestic");
    setVal("epCanonicalUrlInput", data.canonical_base_url || "");
    setVal("epBrandLogoInput", data.brand_logo || "");
    setVal("epAlternateNamesInput", Array.isArray(data.alternate_names) ? data.alternate_names.join(", ") : "");
    setVal("epOfficialSameAsInput", Array.isArray(data.official_same_as) ? data.official_same_as.join("\n") : "");
    setVal("epPricingSummaryInput", data.pricing_summary || "");

    setVal("epContactNameInput", contact.name || "");
    setVal("epContactRoleInput", contact.role || "");
    setVal("epContactEmailInput", contact.email || "");
    setVal("epContactPhoneInput", contact.phone || "");
    setVal("epContactLocationInput", contact.location || "");
    setVal("epContactUrlInput", contact.url || "");

    quoteDrafts = Array.isArray(data.attributed_quotes)
      ? data.attributed_quotes.slice(0, MAX_QUOTES).map(normalizeQuoteItem)
      : [];

    const metaEl = byId("epUpdatedMeta");
    if (metaEl) {
      metaEl.textContent = data.updated_at ? `上次更新：${fmtDate(data.updated_at)}` : "";
    }

    renderConfiguredBadge(data);
    renderQuotesList();
  }

  function resetFormForNoProject() {
    activeProjectId = 0;
    activeScope = "";
    quoteDrafts = [];
    applyProfileToForm(null);
    showStatus(byId("entityProfileMessage"), "", "neutral");
    setBusyState();
  }

  async function loadProjectEntityProfile(projectOverride = null) {
    bindEntityProfileControls();

    const project = projectOverride || state.selectedProject;
    const projectId = Number(project?.id || 0);
    if (!projectId) {
      resetFormForNoProject();
      return null;
    }

    activeProjectId = projectId;
    const scope = scopeForProject(projectId);
    activeScope = scope;
    const reqId = ++loadRequestId;

    setBusyState();
    showStatus(byId("entityProfileMessage"), "", "neutral");

    try {
      const res = await api(`/api/v1/projects/${projectId}/content-entity-profile`);
      if (reqId !== loadRequestId || scope !== currentScope()) {
        return null;
      }

      const profile = res?.data || {};
      applyProfileToForm(profile);
      return profile;
    } catch (error) {
      if (reqId === loadRequestId && scope === currentScope()) {
        showStatus(byId("entityProfileMessage"), errorText(error, "加载项目内容实体档案失败。"), "danger");
      }
      return null;
    } finally {
      if (reqId === loadRequestId) {
        setBusyState();
      }
    }
  }

  function addEntityProfileQuoteRow(initial = {}) {
    if (!canEditProfile() || saveBusy) return false;
    syncQuotesFromDom();
    if (quoteDrafts.length >= MAX_QUOTES) {
      showStatus(byId("entityProfileMessage"), `最多可配置 ${MAX_QUOTES} 条具名引语。`, "warning");
      return false;
    }

    quoteDrafts.push(normalizeQuoteItem({
      verification_tier: "L2_draft_pending_confirm",
      ...initial,
    }));
    renderQuotesList();
    return true;
  }

  function removeEntityProfileQuoteRow(index) {
    if (!canEditProfile() || saveBusy) return false;
    const idx = Number(index);
    if (!Number.isInteger(idx) || idx < 0 || idx >= quoteDrafts.length) return false;

    syncQuotesFromDom();
    quoteDrafts.splice(idx, 1);
    renderQuotesList();
    return true;
  }

  function collectPayloadFromForm() {
    syncQuotesFromDom();

    const readTrimmed = (id) => {
      const raw = String(byId(id)?.value ?? "").trim();
      return raw === "" ? null : raw;
    };

    const contactCandidate = {
      name: readTrimmed("epContactNameInput"),
      role: readTrimmed("epContactRoleInput"),
      email: readTrimmed("epContactEmailInput"),
      phone: readTrimmed("epContactPhoneInput"),
      location: readTrimmed("epContactLocationInput"),
      url: readTrimmed("epContactUrlInput"),
    };
    const hasContact = Object.values(contactCandidate).some((val) => val !== null);

    const quotesPayload = quoteDrafts
      .filter((q) => q.speaker !== "" || q.quote !== "" || q.source_url !== "")
      .map((q) => ({
        speaker: q.speaker,
        role: q.role || null,
        organization: q.organization || null,
        quote: q.quote,
        verification_tier: q.verification_tier,
        source_url: q.source_url || null,
      }));

    return {
      legal_name: readTrimmed("epLegalNameInput"),
      target_market: String(byId("epTargetMarketSelect")?.value || "domestic").trim() || "domestic",
      canonical_base_url: readTrimmed("epCanonicalUrlInput"),
      brand_logo: readTrimmed("epBrandLogoInput"),
      alternate_names: splitLinesOrCommas(byId("epAlternateNamesInput")?.value || ""),
      official_same_as: splitUrlLines(byId("epOfficialSameAsInput")?.value || ""),
      pricing_summary: readTrimmed("epPricingSummaryInput"),
      contact_point: hasContact ? contactCandidate : null,
      attributed_quotes: quotesPayload,
    };
  }

  async function submitEntityProfileForm(event) {
    event?.preventDefault?.();

    const projectId = Number(state.selectedProject?.id || activeProjectId || 0);
    if (!projectId) {
      showStatus(byId("entityProfileMessage"), "请先选择一个项目后再保存内容实体档案。", "warning");
      return false;
    }
    if (!canEditProfile()) {
      showStatus(byId("entityProfileMessage"), "当前角色仅支持只读查看内容实体档案。", "warning");
      return false;
    }
    if (saveBusy) {
      return false;
    }

    const body = collectPayloadFromForm();
    for (let i = 0; i < body.attributed_quotes.length; i++) {
      const q = body.attributed_quotes[i];
      if (!q.speaker || !q.quote) {
        showStatus(byId("entityProfileMessage"), `引语 #${i + 1} 的发言人姓名与引语原文均为必填。`, "warning");
        return false;
      }
    }

    const scope = scopeForProject(projectId);
    saveBusy = true;
    setBusyState();
    showStatus(byId("entityProfileMessage"), "正在保存内容实体档案…", "neutral");

    try {
      const res = await api(`/api/v1/projects/${projectId}/content-entity-profile`, {
        method: "PUT",
        body,
      });

      if (scope !== currentScope()) {
        return false;
      }

      if (res?.data) {
        applyProfileToForm(res.data);
      }
      showStatus(
        byId("entityProfileMessage"),
        res?.message || "已保存内容实体档案（未变更 AI 可见性监测口径哈希）。",
        "success",
      );
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("entityProfileMessage"), errorText(error, "保存内容实体档案失败。"), "danger");
      }
      return false;
    } finally {
      saveBusy = false;
      setBusyState();
    }
  }

  function bindEntityProfileControls() {
    const moduleEl = byId("projectEntityProfileModule");
    if (!moduleEl || moduleEl.dataset?.entityProfileBound === "1") return;
    if (moduleEl.dataset) moduleEl.dataset.entityProfileBound = "1";

    byId("entityProfileForm")?.addEventListener("submit", (event) => {
      void submitEntityProfileForm(event);
    });
    byId("epAddQuoteButton")?.addEventListener("click", () => {
      addEntityProfileQuoteRow();
    });
    byId("epReloadButton")?.addEventListener("click", () => {
      void loadProjectEntityProfile();
    });
    byId("epQuotesList")?.addEventListener("click", (event) => {
      const removeBtn = event.target?.closest?.("[data-ep-remove-quote]");
      if (removeBtn) {
        removeEntityProfileQuoteRow(removeBtn.dataset.epRemoveQuote);
      }
    });
    byId("epQuotesList")?.addEventListener("change", (event) => {
      const targetId = String(event.target?.id || "");
      if (targetId.startsWith("epQuoteTier_")) {
        syncQuotesFromDom();
        renderQuotesList();
      }
    });
  }

  const baseRenderProjectHome = GEO.renderProjectHome;
  if (typeof baseRenderProjectHome === "function") {
    GEO.renderProjectHome = function wrappedEntityProfileProjectHome(project) {
      const result = baseRenderProjectHome.apply(this, arguments);
      void loadProjectEntityProfile(project);
      return result;
    };
  }

  if (typeof GEO.registerViewLoader === "function") {
    GEO.registerViewLoader("projects", () => {
      bindEntityProfileControls();
      if (!state.selectedProject?.id) return null;
      return loadProjectEntityProfile(state.selectedProject);
    });
  }

  bindEntityProfileControls();
  if (state.selectedProject?.id) {
    void loadProjectEntityProfile(state.selectedProject);
  } else {
    setBusyState();
  }

  Object.assign(GEO, {
    loadProjectEntityProfile,
    submitEntityProfileForm,
    addEntityProfileQuoteRow,
    removeEntityProfileQuoteRow,
    bindEntityProfileControls,
  });
})();
