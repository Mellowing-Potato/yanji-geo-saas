(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO) return;
  const { api, elements, setMessage, state, validationMessage } = GEO;
  if (!elements?.aikeyList) return;

  const MANUAL_VALUE = "__manual__";
  const MASKED_API_KEY_SENTINEL = "****************";
  const OFFICIAL_DASHSCOPE_URLS = new Set([
    "",
    "https://dashscope.aliyuncs.com/compatible-mode/v1",
    "https://dashscope-intl.aliyuncs.com/compatible-mode/v1",
  ]);
  const SLOT_LABELS = { vision: "视觉", image: "文生图" };

  const forms = [...elements.aikeyList.querySelectorAll("[data-model-slot]")]
    .filter((form) => form.dataset.modelSlot !== "visibility");
  if (!forms.length) return;

  const controllers = new Map();

  function currentOwner() {
    return `${state.session?.tenant?.id ?? ""}:${state.session?.user?.id ?? ""}`;
  }

  const TOKEN_PLAN_KEY_PREFIX = ["sk", "sp", ""].join("-");

  function isTokenPlanKey(rawKey) {
    return rawKey.startsWith(TOKEN_PLAN_KEY_PREFIX) && rawKey.length >= 12;
  }

  function readRawKey(form) {
    const input = form.elements.api_key;
    if (!input) return "";
    const val = String(input.value || "").trim();
    if (!val || input.dataset?.masked === "true" || val === MASKED_API_KEY_SENTINEL) return "";
    return val;
  }

  function setUrlHelp(form, text) {
    const help = form.querySelector?.("[data-model-url-help]");
    if (!help) return;
    help.textContent = text || "";
    help.hidden = !text;
  }

  function clearSyncState(form) {
    delete form.dataset.syncSlotsJson;
    const wrap = form.querySelector?.("[data-direct-sync-wrap]");
    const label = form.querySelector?.("[data-direct-sync-label]");
    if (wrap) wrap.hidden = true;
    if (label) label.textContent = "";
  }

  function setOwnedMessage(form, text, tone = "") {
    const ctrl = controllers.get(form);
    const node = form.querySelector?.("[data-model-message]");
    if (ctrl) ctrl.ownsMessage = Boolean(text);
    setMessage(node, text, tone);
  }

  function clearOwnedMessage(form) {
    const ctrl = controllers.get(form);
    if (!ctrl?.ownsMessage) return;
    ctrl.ownsMessage = false;
    setMessage(form.querySelector?.("[data-model-message]"), "");
  }

  function syncModelInputVisibility(form) {
    const select = form.querySelector?.("[data-direct-model-select]");
    const modelInput = form.elements.model;
    if (!modelInput) return;
    const showManual = !select || select.hidden || select.value === MANUAL_VALUE;
    modelInput.hidden = !showManual;
    const label = modelInput.closest?.("label");
    if (label) {
      if (!showManual && select?.id) {
        label.htmlFor = select.id;
      } else if (modelInput.id) {
        label.htmlFor = modelInput.id;
      }
    }
  }

  function hideDiscoveredControls(form) {
    const select = form.querySelector?.("[data-direct-model-select]");
    if (select) {
      select.hidden = true;
      select.replaceChildren();
    }
    syncModelInputVisibility(form);
    clearSyncState(form);
  }

  function clearDiscoveryState(form) {
    const ctrl = controllers.get(form);
    if (ctrl) {
      ctrl.seq += 1;
      if (ctrl.timer) {
        clearTimeout(ctrl.timer);
        ctrl.timer = null;
      }
      ctrl.catalog = null;
      ctrl.lastAutoKey = "";
      ctrl.lastKeyLen = 0;
      ctrl.userEditedModel = false;
    }
    hideDiscoveredControls(form);
    setUrlHelp(form, "");
    clearOwnedMessage(form);
  }

  function optionLabel(record, recommendedId = "") {
    let tagText = record.recommendation_tag || "";
    if (recommendedId && record.id === recommendedId) {
      tagText = tagText ? tagText.replace(/^推荐/, "默认") : "默认";
    }
    const tag = tagText ? `（${tagText}）` : "";
    const base = record.display_name && record.display_name !== record.id
      ? `${record.display_name} · ${record.id}`
      : record.id;
    return `${base}${tag}`;
  }

  function applyGlobalSlotSync(form, recommendedSlots) {
    if (form.dataset.modelSlot !== "text") return;
    const wrap = form.querySelector?.("[data-direct-sync-wrap]");
    const checkbox = form.querySelector?.("[data-direct-sync-checkbox]");
    const label = form.querySelector?.("[data-direct-sync-label]");
    if (!wrap || !label || !recommendedSlots || typeof recommendedSlots !== "object") {
      clearSyncState(form);
      return;
    }

    const existing = new Set((state.aiKeys || []).map((row) => row.slot));
    const syncPayload = {};
    const parts = [];
    for (const slot of ["vision", "image"]) {
      const modelId = typeof recommendedSlots[slot] === "string" ? recommendedSlots[slot].trim() : "";
      if (!modelId || existing.has(slot)) continue;
      syncPayload[slot] = modelId;
      parts.push(`${SLOT_LABELS[slot]}：${modelId}`);
    }

    if (!parts.length) {
      clearSyncState(form);
      return;
    }

    form.dataset.syncSlotsJson = JSON.stringify(syncPayload);
    label.textContent = `同时为未配置的用途启用适配模型（${parts.join("，")}；不覆盖已有配置）`;
    if (checkbox) checkbox.checked = true;
    wrap.hidden = false;
  }

  function renderDiscoveredModels(form, body, ctrl) {
    const models = Array.isArray(body.models) ? body.models : [];
    const select = form.querySelector?.("[data-direct-model-select]");
    const nameHelp = form.querySelector?.("[data-model-name-help]");
    const currentModel = String(form.elements.model?.value || "").trim();
    const recommended = typeof body.recommended_model === "string" ? body.recommended_model.trim() : "";
    const saved = (state.aiKeys || []).find((row) => row.slot === form.dataset.modelSlot);
    const matchesSaved = Boolean(saved && saved.provider === body.provider && (saved.base_url || "") === (body.base_url || "")
      && saved.model && models.some((row) => row.id === saved.model));
    const keepCurrent = Boolean(currentModel && models.some((row) => row.id === currentModel)
      && (ctrl?.userEditedModel || matchesSaved));
    const targetModel = keepCurrent
      ? (matchesSaved && !ctrl?.userEditedModel ? saved.model : currentModel)
      : (recommended || models[0]?.id || currentModel);

    if (select && models.length) {
      const options = models.map((row) => new Option(optionLabel(row, recommended), row.id));
      options.push(new Option("手动输入其他模型 ID…", MANUAL_VALUE));
      select.replaceChildren(...options);
      select.value = models.some((row) => row.id === targetModel) ? targetModel : MANUAL_VALUE;
      select.hidden = false;
    } else if (select) {
      select.hidden = true;
    }
    syncModelInputVisibility(form);

    if (form.elements.model && targetModel) {
      form.elements.model.value = targetModel;
    }
    if (nameHelp) {
      nameHelp.textContent = models.length
        ? `已拉取 ${models.length} 个可用模型${recommended ? `，默认使用 ${recommended}` : ""}（可点击下拉切换其他模型）。`
        : "未在该端点发现当前用途的可用模型，可手动填写模型 ID。";
    }
  }

  function maybeAutoSwitchTokenPlan(form) {
    const rawKey = readRawKey(form);
    if (!isTokenPlanKey(rawKey)) return false;
    const providerEl = form.elements.provider;
    const baseUrlEl = form.elements.base_url;
    if (!providerEl || !baseUrlEl) return false;
    if (providerEl.value !== "dashscope" && providerEl.value !== "dashscope_token_plan") return false;

    const currentUrl = String(baseUrlEl.value || "").trim().replace(/\/+$/, "");
    const preset = state.aiPresets?.dashscope_token_plan;
    if (!preset?.base_url) return false;

    const hasTokenPlanOption = [...(providerEl.options || [])].some((opt) => opt.value === "dashscope_token_plan");
    if (providerEl.value === "dashscope" && OFFICIAL_DASHSCOPE_URLS.has(currentUrl) && hasTokenPlanOption) {
      providerEl.value = "dashscope_token_plan";
      baseUrlEl.value = preset.base_url;
      if (form.elements.json_mode) form.elements.json_mode.checked = Boolean(preset.json_mode);
      const customJson = form.querySelector?.("[data-custom-json]");
      if (customJson) customJson.hidden = true;
      GEO.syncModelFormActions?.(form);
      return true;
    }
    if (providerEl.value === "dashscope_token_plan" && OFFICIAL_DASHSCOPE_URLS.has(currentUrl)) {
      baseUrlEl.value = preset.base_url;
      GEO.syncModelFormActions?.(form);
      return true;
    }
    return false;
  }

  async function discover(form, { automatic = false } = {}) {
    const ctrl = controllers.get(form);
    if (!ctrl) return;
    if (ctrl.timer) {
      clearTimeout(ctrl.timer);
      ctrl.timer = null;
    }

    const rawKey = readRawKey(form);
    const saved = (state.aiKeys || []).find((row) => row.slot === form.dataset.modelSlot);
    const provider = String(form.elements.provider?.value || "");
    const baseUrl = String(form.elements.base_url?.value || "").trim();
    const canReuseSaved = Boolean(saved && saved.provider === provider && (saved.base_url || "") === baseUrl);
    const canReuseText = form.dataset.reuseSlot === "text";

    if (!rawKey && !canReuseSaved && !canReuseText) {
      if (!automatic) {
        setOwnedMessage(form, "请先填写 API Key 再读取可用模型。", "danger");
      }
      return;
    }

    const seq = ++ctrl.seq;
    const owner = currentOwner();
    const btn = form.querySelector?.("[data-discover-models]");
    if (btn) btn.disabled = true;
    setOwnedMessage(form, "正在自动适配地址并读取可用模型（不消耗 tokens）…");

    const payload = {
      slot: form.dataset.modelSlot,
      provider,
      base_url: baseUrl,
      api_key: rawKey,
    };
    if (!rawKey && canReuseText) payload.reuse_slot = "text";

    try {
      const body = await api("/api/v1/ai-keys/models", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });
      if (seq !== ctrl.seq || owner !== currentOwner()) return;

      if (body.provider && form.elements.provider) {
        const hasOption = [...(form.elements.provider.options || [])].some((opt) => opt.value === body.provider);
        if (hasOption) form.elements.provider.value = body.provider;
        const customJson = form.querySelector?.("[data-custom-json]");
        if (customJson) customJson.hidden = form.elements.provider.value !== "custom";
      }
      if (body.base_url && form.elements.base_url) {
        form.elements.base_url.value = body.base_url;
      }

      ctrl.catalog = Array.isArray(body.models) ? body.models : [];
      renderDiscoveredModels(form, body, ctrl);
      applyGlobalSlotSync(form, body.recommended_slots);
      GEO.syncModelFormActions?.(form);

      const count = ctrl.catalog.length;
      const adaptPrefix = body.adapted_reason
        ? `${body.adapted_reason} `
        : (body.auto_adapted ? `已自动适配接入地址（${body.base_url}）。 ` : "");
      const summary = count
        ? `${adaptPrefix}已读取 ${count} 个可用模型${body.recommended_model ? `，已默认选择 ${body.recommended_model}` : ""}；确认后点「保存配置」即可使用。`
        : `${adaptPrefix}端点已连通，但未发现当前用途的可用模型，请手动输入模型 ID。`;
      setOwnedMessage(form, summary, count ? "success" : "");
    } catch (error) {
      if (seq !== ctrl.seq || owner !== currentOwner()) return;
      if (automatic && error?.body?.error_code === "unsupported_catalog") {
        clearOwnedMessage(form);
        return;
      }
      setOwnedMessage(form, validationMessage(error), "danger");
    } finally {
      if (seq === ctrl.seq && btn) btn.disabled = false;
    }
  }

  function scheduleAutoDiscover(form, delayMs = 600) {
    const ctrl = controllers.get(form);
    if (!ctrl) return;
    const rawKey = readRawKey(form);
    const baseUrl = String(form.elements.base_url?.value || "").trim();
    if (!rawKey || !baseUrl) return;
    const shouldAuto = isTokenPlanKey(rawKey) || rawKey.length >= 16;
    if (!shouldAuto || rawKey === ctrl.lastAutoKey) return;

    ctrl.lastAutoKey = rawKey;
    if (ctrl.timer) clearTimeout(ctrl.timer);
    ctrl.timer = setTimeout(() => {
      ctrl.timer = null;
      discover(form, { automatic: true });
    }, delayMs);
  }

  for (const form of forms) {
    controllers.set(form, {
      seq: 0,
      timer: null,
      catalog: null,
      lastAutoKey: "",
      lastKeyLen: 0,
      userEditedModel: false,
      ownsMessage: false,
    });
    const discoverBtn = form.querySelector?.("[data-discover-models]");
    const select = form.querySelector?.("[data-direct-model-select]");

    discoverBtn?.addEventListener("click", () => {
      maybeAutoSwitchTokenPlan(form);
      discover(form, { automatic: false });
    });

    form.elements.api_key?.addEventListener("keydown", (event) => {
      const ctrl = controllers.get(form);
      if (!ctrl) return;
      if (event?.key === "Backspace" || event?.key === "Delete") {
        if (ctrl.timer) {
          clearTimeout(ctrl.timer);
          ctrl.timer = null;
        }
      }
    });

    form.elements.api_key?.addEventListener("input", (event) => {
      const ctrl = controllers.get(form);
      const rawKey = readRawKey(form);
      const isDeleting = Boolean(event?.inputType?.startsWith?.("delete"))
        || (ctrl && rawKey.length < ctrl.lastKeyLen);
      if (ctrl) ctrl.lastKeyLen = rawKey.length;

      if (isDeleting || !rawKey) {
        if (ctrl) {
          if (ctrl.timer) {
            clearTimeout(ctrl.timer);
            ctrl.timer = null;
          }
          ctrl.seq += 1;
          ctrl.lastAutoKey = "";
          const btn = form.querySelector?.("[data-discover-models]");
          if (btn) btn.disabled = false;
        }
        clearOwnedMessage(form);
        if (!rawKey) {
          hideDiscoveredControls(form);
          setUrlHelp(form, "");
        }
        return;
      }

      maybeAutoSwitchTokenPlan(form);
      const isPaste = event?.inputType === "insertFromPaste";
      scheduleAutoDiscover(form, isPaste ? 300 : 600);
    });

    form.elements.provider?.addEventListener("change", () => {
      clearDiscoveryState(form);
    });

    select?.addEventListener("change", () => {
      const ctrl = controllers.get(form);
      const value = String(select.value || "");
      if (value === MANUAL_VALUE) {
        syncModelInputVisibility(form);
        form.elements.model?.focus?.();
      } else if (value && form.elements.model) {
        form.elements.model.value = value;
        if (ctrl) ctrl.userEditedModel = true;
        syncModelInputVisibility(form);
      }
      GEO.syncModelFormActions?.(form);
    });

    form.elements.model?.addEventListener("input", () => {
      const ctrl = controllers.get(form);
      if (ctrl) ctrl.userEditedModel = true;
      if (!select || select.hidden || !ctrl?.catalog) return;
      const typed = String(form.elements.model.value || "").trim();
      select.value = ctrl.catalog.some((row) => row.id === typed) ? typed : MANUAL_VALUE;
    });
  }

  GEO.syncDirectModelDiscoveryUi = (resetSlot = null) => {
    for (const form of forms) {
      const slot = form.dataset.modelSlot;
      const shouldReset = resetSlot === null
        || (typeof resetSlot === "string" && resetSlot === slot)
        || (Array.isArray(resetSlot) && resetSlot.includes(slot));
      if (shouldReset) clearDiscoveryState(form);
    }
  };
})();
