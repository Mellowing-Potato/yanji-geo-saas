(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO) return;
  const { api, elements, setMessage, state, validationMessage } = GEO;
  const endpoint = "/api/v1/ai-keys/magpie";
  const SLOT_LABELS = { text: "文本", vision: "视觉", image: "文生图", embedding: "向量" };
  const CATALOG_LABELS = { text: "对话模型", vision: "对话模型", image: "生图模型", embedding: "向量模型" };

  const editors = [...(elements.aikeyList?.querySelectorAll("[data-magpie-slot]") || [])].map((section) => {
    const form = section.querySelector(".model-magpie-form");
    return {
      section,
      form,
      slot: section.dataset.magpieSlot,
      fields: form.elements,
      actions: Object.fromEntries([...form.querySelectorAll("[data-magpie-action]")].map((button) => [button.dataset.magpieAction, button])),
      message: section.querySelector("[data-magpie-message]"),
      direct: section.querySelector("[data-use-direct]"),
      localConnect: section.querySelector("[data-magpie-local-connect]"),
      profile: null,
      binding: null,
      catalog: null,
      catalogFailed: false,
      pending: null,
      currentRequest: null,
      draftTouched: false,
      embeddingVerificationToken: null,
    };
  });
  if (!editors.length) return;

  let magpieSettingsOwner = "";
  let targets = [];
  let directActive = {};
  let loadSequence = 0;
  let localConnectAvailable = false;
  let localConnectRequest = null;

  function slotLabel(slot) {
    return SLOT_LABELS[slot] || "文本";
  }

  function catalogKindLabel(slot) {
    return CATALOG_LABELS[slot] || "模型";
  }

  function currentOwner() {
    return `${state.session?.tenant?.id ?? ""}:${state.session?.user?.id ?? ""}`;
  }

  function selectedTarget(editor) {
    return targets.find((target) => target.alias === editor.fields.target_alias.value);
  }

  function sameEndpoint(profile, target) {
    return profile?.target_alias === target?.alias && profile?.base_url === target?.base_url && profile?.auth_mode === target?.auth_mode;
  }

  function authorizedProfile(profile, target) {
    return Boolean(profile && target && sameEndpoint(profile, target) && profile.target_revision === target.revision);
  }

  function hasDraft(editor) {
    return !authorizedProfile(editor.profile, selectedTarget(editor))
      || editor.fields.api_key.value.trim() !== ""
      || editor.fields.model.value !== (editor.profile?.model || "");
  }

  function pickRecommendedModel(editor) {
    const records = (editor.catalog?.models || []).filter((record) => editor.slot !== "vision" || record.image_input === true);
    if (!records.length) return null;
    return records.find((record) => record.auto === true || record.id === "auto" || String(record.id).endsWith("/auto"))
      || records.find((record) => record.recommended === true)
      || records[0];
  }

  function formatModelLabel(record, includeTag = true) {
    const tag = includeTag && record.recommendation_tag ? `（${record.recommendation_tag}）` : "";
    return record.display_name && record.display_name !== record.id
      ? `${record.display_name}${tag} · ${record.id}`
      : `${record.id}${tag}`;
  }

  function showCatalog(editor, model) {
    const records = editor.catalog?.models || [];
    const option = (label, id) => new Option(label, id);
    const modelOption = (record) => {
      if (editor.slot !== "vision" || record.image_input === true) return option(formatModelLabel(record, true), record.id);
      const unavailable = option(`${formatModelLabel(record, false)} · ${record.image_input === false ? "不支持图片" : "图片能力未确认"}`, record.id);
      unavailable.disabled = true;
      return unavailable;
    };
    const options = records.map(modelOption);
    if (model && !records.some((record) => record.id === model)) {
      const savedModel = option(model, model);
      savedModel.disabled = Boolean(editor.catalog);
      options.unshift(savedModel);
    }
    editor.fields.model.replaceChildren(option("选择目录中的模型", ""), ...options);
    editor.fields.model.value = model;
    editor.fields.model.disabled = !editor.catalog?.models.length;
    const selected = records.find((record) => record.id === model);
    let detail = model;
    if (editor.catalog) {
      if (!records.length) detail = model ? `${model} · 当前目录为空，已保存的模型不可用。` : "当前目录为空。";
      else if (model && !selected) detail = `${model} · 已不在当前目录，请选择可用模型。`;
      else if (selected && editor.slot === "vision" && selected.image_input !== true) {
        detail = `${model} · ${selected.image_input === false ? "不支持图片" : "图片能力未确认"}。`;
      } else if (!model && editor.slot === "vision" && !records.some((record) => record.image_input === true)) {
        detail = "当前目录没有已确认支持图片输入的模型。";
      } else if (editor.slot === "image" && selected?.auto) {
        detail = `${model} · 由 Magpie 自动路由生图模型（共 ${Math.max(0, records.length - 1)} 个可选生图模型）。`;
      } else if (editor.slot === "text" && selected?.auto) {
        detail = `${model} · 推荐自动路由，由 Magpie 自动调度对话模型（共 ${Math.max(0, records.length - 1)} 个可选模型）。`;
      } else if (selected?.recommendation_tag) {
        detail = `${model} · ${selected.recommendation_tag}。`;
      }
    } else {
      detail = model ? `${model} · 等待读取目录。` : "";
    }
    editor.section.querySelector("[data-magpie-model-status]").textContent = detail;
  }

  function catalogContains(editor, model) {
    return Boolean(editor.catalog?.models.some((record) =>
      record.id === model && (editor.slot !== "vision" || record.image_input === true)));
  }

  function renderLocalConnectControls() {
    const busy = Boolean(localConnectRequest || editors.some((editor) => editor.pending));
    for (const editor of editors) {
      if (!editor.localConnect) continue;
      editor.localConnect.disabled = !localConnectAvailable || busy || magpieSettingsOwner !== currentOwner();
      editor.localConnect.textContent = localConnectRequest ? "正在连接本机 Magpie…" : "连接本机 Magpie";
    }
  }

  function render(editor) {
    const { section, form, fields, profile, binding, actions, direct, catalog, pending } = editor;
    const target = selectedTarget(editor);
    const savedEndpoint = Boolean(profile && sameEndpoint(profile, target));
    const authorizedEndpoint = authorizedProfile(profile, target);
    const gateway = target?.auth_mode === "gateway_key";
    const activeProfile = binding?.source_type === "profile";
    const usesProfile = activeProfile && profile && profile.id === binding.profile_id;
    const busy = Boolean(pending || localConnectRequest);
    const knownUnavailable = Boolean(catalog && !catalogContains(editor, profile?.model));
    const sourceLabel = activeProfile
      ? (usesProfile && profile.enabled && profile.model && !knownUnavailable && !editor.catalogFailed && targets.some((item) => authorizedProfile(profile, item))
        ? "当前使用 Magpie" : "当前选择 Magpie · 连接不可用")
      : binding?.source_type === "disabled" ? "当前模型已停用" : "当前选择第三方直连";
    section.querySelector("[data-active-model-source]").textContent = sourceLabel;
    direct.hidden = !activeProfile && binding?.source_type !== "disabled";
    direct.disabled = busy;

    // For embedding slot: stay silently on Direct API unless Magpie actually exposes embedding models or is configured/bound.
    if (editor.slot === "embedding") {
      const hasMagpieEmbedding = Boolean(activeProfile || profile?.model || catalog?.models?.length);
      const switcher = section.querySelector?.(".model-source-switcher");
      const sourcesBox = section.querySelector?.(".model-sources");
      if (switcher) switcher.hidden = !hasMagpieEmbedding;
      if (!hasMagpieEmbedding && sourcesBox) {
        sourcesBox.dataset.activePane = "direct";
        section.querySelectorAll?.("[data-source-tab]").forEach((tab) => {
          tab.setAttribute("aria-pressed", String(tab.dataset.sourceTab === "direct"));
        });
      }
    }

    form.hidden = targets.length === 0;
    section.querySelector("[data-magpie-authorization]").textContent = !targets.length
      ? (editor.localConnect ? "尚未连接本机 Magpie。请先启动 Magpie，再点击“连接本机 Magpie”。"
        : "当前工作区未获得 Magpie 部署授权。请联系部署者配置可信目标。")
      : profile && !targets.some((item) => authorizedProfile(profile, item))
        ? (editor.localConnect ? "已保存的连接授权已变更。请重新连接本机 Magpie，再保存连接并读取目录。"
          : "已保存的目标授权已变更。请选择部署者授权的目标并保存。")
        : (editor.localConnect
          ? (catalog
            ? (catalog.models.length ? `已连接${gateway ? " Magpie" : "本机 Magpie"}，请从目录选择并保存模型，或直接设为当前模型。`
              : "已连接 Magpie，当前模型目录为空。请在 Magpie 中配置模型后刷新目录。")
            : profile ? "已允许连接 Magpie。请点击“检测服务并读取目录”，确认可选模型。"
              : "已允许连接 Magpie。请点击“连接本机 Magpie”，检测服务并读取目录。")
          : "当前工作区已获得 Magpie 部署授权。");
    section.querySelector("[data-magpie-endpoint]").textContent = target?.base_url || "";
    section.querySelector("[data-magpie-key]").hidden = !gateway;
    fields.api_key.disabled = !gateway;
    fields.api_key.required = gateway && !(authorizedEndpoint && profile.key_preview);
    section.querySelector("[data-magpie-key-status]").textContent = authorizedEndpoint && profile.key_preview
      ? `已保存 ${profile.key_preview}。留空保留当前目标的 Key。`
      : "请填写部署授权目标对应的 Magpie Gateway Key。";

    const connectionChanged = !authorizedEndpoint || fields.api_key.value.trim() !== "";
    const mutating = localConnectRequest || (pending && pending !== "directory");
    form.setAttribute("aria-busy", String(busy));
    fields.target_alias.disabled = Boolean(mutating);
    if (gateway) fields.api_key.disabled = Boolean(mutating);
    fields.model.disabled = Boolean(mutating || connectionChanged || !catalog?.models.length);
    const chosenModel = fields.model.value;
    const unsupportedDraft = Boolean(chosenModel && chosenModel !== profile?.model && !catalogContains(editor, chosenModel));
    const canBulkApplyText = Boolean(
      editor.slot === "text" && target && authorizedEndpoint && profile?.enabled && !connectionChanged
      && chosenModel && catalogContains(editor, chosenModel),
    );
    const canSaveAndActivateModel = Boolean(
      !usesProfile && authorizedEndpoint && profile?.enabled && !connectionChanged
      && chosenModel && catalogContains(editor, chosenModel) && chosenModel !== profile?.model,
    );
    const needsEmbeddingProof = editor.slot === "embedding" && !editor.embeddingVerificationToken;
    actions.save.textContent = canBulkApplyText ? "保存并启用 Magpie" : "保存 Magpie 配置";
    actions.save.disabled = Boolean(
      busy || !target || unsupportedDraft
      || (canBulkApplyText ? (!hasDraft(editor) && usesProfile) : !hasDraft(editor)),
    );
    actions.directory.disabled = Boolean(busy || connectionChanged || !profile?.enabled);
    actions.directory.textContent = catalog ? "刷新模型目录" : "检测服务并读取目录";
    if (actions.test) {
      actions.test.hidden = !profile?.model || !profile.enabled || connectionChanged;
      actions.test.disabled = Boolean(busy || hasDraft(editor) || knownUnavailable);
    }
    actions.activate.hidden = canBulkApplyText || usesProfile || (!profile?.model && !canSaveAndActivateModel) || (profile && !profile.enabled);
    actions.activate.disabled = Boolean(
      busy || needsEmbeddingProof || (!canSaveAndActivateModel && (hasDraft(editor) || knownUnavailable)),
    );
    actions.activate.textContent = canSaveAndActivateModel
      ? `保存并设为${slotLabel(editor.slot)}模型`
      : `设为${slotLabel(editor.slot)}模型`;
    if (actions["apply-all"]) {
      actions["apply-all"].hidden = true;
      actions["apply-all"].disabled = true;
    }
    actions.toggle.hidden = !savedEndpoint;
    actions.toggle.textContent = profile?.enabled ? "停用 Magpie 连接" : "启用 Magpie 连接";
    actions.toggle.disabled = Boolean(busy || hasDraft(editor));
    renderLocalConnectControls();
    GEO.syncModelConfigUi?.();
  }

  function applyProfile(editor, profile, cachedCatalog = null) {
    editor.profile = profile;
    editor.catalog = cachedCatalog && Array.isArray(cachedCatalog.models) ? { models: cachedCatalog.models } : null;
    editor.catalogFailed = false;
    editor.draftTouched = false;
    editor.embeddingVerificationToken = null;
    editor.fields.api_key.value = "";
    editor.fields.target_alias.value = targets.some((target) => sameEndpoint(profile, target))
      ? profile.target_alias : targets[0]?.alias || "";
    showCatalog(editor, sameEndpoint(profile, selectedTarget(editor)) ? profile?.model || "" : "");
  }

  function clearEditor(editor) {
    editor.binding = null;
    editor.pending = null;
    editor.currentRequest = null;
    editor.fields.target_alias.replaceChildren();
    applyProfile(editor, null, null);
    render(editor);
    setMessage(editor.message, "");
  }

  function applySettings(body, preserveDrafts = false) {
    const previousTargets = targets;
    targets = body.targets || [];
    directActive = body.direct_active && typeof body.direct_active === "object" ? { ...body.direct_active } : {};
    localConnectAvailable = body.local_connect_available === true;
    const cachedCatalogs = body.cached_catalogs && typeof body.cached_catalogs === "object" ? body.cached_catalogs : {};
    for (const editor of editors) {
      if (editor.pending && editor.pending !== "directory") continue;
      const profile = (body.profiles || []).find((row) => row.slot === editor.slot) || null;
      const cachedCatalog = profile ? (cachedCatalogs[String(profile.id)] || null) : null;
      editor.binding = body.bindings?.[editor.slot] || null;
      const fields = editor.fields;
      const keepDraft = preserveDrafts && editor.draftTouched && hasDraft(editor);
      const draftModel = fields.model.value;
      const selectedAlias = fields.target_alias.value;
      fields.target_alias.replaceChildren(...targets.map((target) => new Option(target.alias, target.alias)));
      fields.target_alias.value = selectedAlias;
      const previousTarget = previousTargets.find((target) => target.alias === selectedAlias);
      const target = selectedTarget(editor);
      const targetChanged = !target || target.base_url !== previousTarget?.base_url
        || target.auth_mode !== previousTarget?.auth_mode || target.revision !== previousTarget?.revision;
      if (keepDraft) {
        if (targetChanged || editor.profile?.id !== profile?.id || editor.profile?.revision !== profile?.revision) {
          editor.catalog = cachedCatalog && Array.isArray(cachedCatalog.models) ? { models: cachedCatalog.models } : null;
          editor.catalogFailed = false;
          showCatalog(editor, draftModel);
        }
        render(editor);
        continue;
      }
      if (targetChanged || editor.profile?.id !== profile?.id || editor.profile?.revision !== profile?.revision) {
        editor.pending = null;
        editor.currentRequest = null;
        applyProfile(editor, profile, cachedCatalog);
        setMessage(editor.message, "");
      } else if (!editor.catalog && cachedCatalog && Array.isArray(cachedCatalog.models)) {
        editor.catalog = { models: cachedCatalog.models };
        showCatalog(editor, fields.model.value || profile?.model || "");
      }
      render(editor);
    }
    renderLocalConnectControls();
  }

  async function loadMagpieSettings() {
    if (localConnectRequest && magpieSettingsOwner === currentOwner()) return;
    const sequence = ++loadSequence;
    const identity = currentOwner();
    if (identity !== magpieSettingsOwner) {
      magpieSettingsOwner = identity;
      targets = [];
      directActive = {};
      localConnectAvailable = false;
      localConnectRequest = null;
      editors.forEach((editor) => {
        clearEditor(editor);
        editor.section.querySelector("[data-active-model-source]").textContent = "正在读取当前来源…";
        editor.section.querySelector("[data-magpie-authorization]").textContent = editor.localConnect ? "正在读取本机连接状态…" : "正在读取部署授权…";
      });
    }
    try {
      const body = await api(endpoint);
      if (sequence !== loadSequence || identity !== currentOwner()) return;
      applySettings(body);
    } catch (error) {
      if (sequence !== loadSequence || identity !== currentOwner()) return;
      const forbidden = error.status === 403;
      if (forbidden) { targets = []; localConnectAvailable = false; }
      for (const editor of editors) {
        if (forbidden) {
          clearEditor(editor);
          editor.section.querySelector("[data-active-model-source]").textContent = "";
        }
        editor.section.querySelector("[data-magpie-authorization]").textContent = "无法读取 Magpie 部署授权。";
        setMessage(editor.message, forbidden ? "当前角色不能管理模型配置。" : "无法加载 Magpie 配置，请刷新重试。", "danger");
      }
      renderLocalConnectControls();
    }
  }

  async function connectLocalMagpie(editor) {
    if (!localConnectAvailable || localConnectRequest || editors.some((item) => item.pending)
      || !magpieSettingsOwner || magpieSettingsOwner !== currentOwner()) return;
    const identity = magpieSettingsOwner;
    const keepDraft = editor.draftTouched && hasDraft(editor);
    const savedProfile = editor.profile;
    const request = Symbol("local-connect");
    const isCurrent = () => localConnectRequest === request && identity === currentOwner() && identity === magpieSettingsOwner;
    localConnectRequest = request;
    loadSequence++;
    editors.forEach((item) => {
      render(item);
      setMessage(item.message, "正在检测本机 Magpie 并建立连接授权…");
    });
    let directoryRequested = false;
    try {
      const result = await api(`${endpoint}/local-connect`, {
        method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ consent: true }),
      });
      if (!isCurrent()) return;
      if (result.service?.name !== "magpie" || typeof result.service?.version !== "string" || !result.service.version.trim()) {
        throw new Error("未能确认本机 Magpie 的服务身份，请刷新配置后再检查。");
      }
      applySettings(result, true);
      const version = result.service?.version ? ` ${result.service.version}` : "";
      editors.forEach((item) => setMessage(item.message,
        `检测到 Magpie${version}，已允许本机连接。尚未读取模型目录，请保存连接并读取目录确认可用模型。当前来源未切换。`, "success"));
      const local = result.local_target;
      if (!local || local.alias !== result.local_target_alias || !targets.some((item) => item.alias === local.alias && item.revision === local.revision)) {
        throw new Error("本机连接信息未确认，请刷新配置后再检查。");
      }
      if (keepDraft || (savedProfile && !authorizedProfile(savedProfile, local))) {
        setMessage(editor.message, `检测到 Magpie${version}。已保留你现有的连接和未保存内容，请处理后再选择本机连接并读取目录；当前来源未切换。`);
        return;
      }
      let profile = editor.profile;
      if (profile && (!authorizedProfile(profile, local) || !profile.enabled)) {
        setMessage(editor.message, "已允许本机连接。请先核对并启用已保存的连接，再读取目录；当前来源未切换。");
        return;
      }
      if (!profile) {
        setMessage(editor.message, "已检测到本机 Magpie，正在准备当前用途的连接…");
        profile = await api(`${endpoint}/profiles`, {
          method: "POST", headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ slot: editor.slot, target_alias: local.alias, model: null }),
        });
        if (!isCurrent()) return;
        applyProfile(editor, profile, null);
        render(editor);
      }
      setMessage(editor.message, `已检测到 Magpie${version}，正在读取模型目录…`);
      directoryRequested = true;
      const directory = await api(`${endpoint}/profiles/${encodeURIComponent(profile.id)}/directory`, {
        method: "POST", headers: { "Content-Type": "application/json" }, body: "{}",
      });
      if (!isCurrent()) return;
      if (directory.revision !== profile.revision) throw new Error("连接配置已变更，请刷新后读取目录。");
      editor.catalog = { models: directory.models || [] };
      editor.catalogFailed = false;
      const canAutoEnableText = editor.slot === "text"
        && !editor.fields.model.value
        && !editor.profile?.model
        && directActive.text === false
        && editor.binding?.source_type !== "disabled"
        && editor.catalog.models.length > 0;
      if (canAutoEnableText) {
        const recommended = pickRecommendedModel(editor);
        if (recommended) {
          showCatalog(editor, recommended.id);
          setMessage(editor.message, `检测到 Magpie${version}，正在自动识别并启用文本、识图、生图与向量能力…`);
          const applied = await api(`${endpoint}/apply-all`, {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({
              target_alias: local.alias,
              model: recommended.id,
              sync_slots: ["vision", "image", "embedding"],
            }),
          });
          if (!isCurrent()) return;
          const fetchedCatalog = editor.catalog;
          applySettings(applied, false);
          if (!editor.catalog && fetchedCatalog) {
            editor.catalog = fetchedCatalog;
            showCatalog(editor, editor.profile?.model || recommended.id);
          }
          const skippedEntries = Object.entries(applied.skipped || {});
          for (const [skippedSlot, reason] of skippedEntries) {
            const slotEditor = editors.find((item) => item.slot === skippedSlot);
            if (slotEditor && reason) setMessage(slotEditor.message, reason);
          }
          const suffix = skippedEntries.length
            ? `（${skippedEntries.map(([, reason]) => reason).join("；")}）`
            : "";
          setMessage(
            editor.message,
            `检测到 Magpie${version}，已自动选用 ${recommended.id}，${applied.message || "已启用 Magpie 模型。"}${suffix} 可在下方模型列表随时切换。`,
            "success",
          );
          return;
        }
      }
      showCatalog(editor, editor.fields.model.value);
      setMessage(editor.message, `检测到 Magpie${version}，目录包含 ${editor.catalog.models.length} 个${catalogKindLabel(editor.slot)}。请选择模型并启用；当前来源未切换。`, "success");
    } catch (error) {
      if (!isCurrent()) return;
      if (directoryRequested) {
        editor.catalog = null;
        editor.catalogFailed = true;
        showCatalog(editor, editor.fields.model.value);
      }
      editors.forEach((item) => setMessage(item.message,
        `${validationMessage(error)} 请确认 Magpie 已启动，刷新配置后再检查连接；当前来源未切换。`, "danger"));
    } finally {
      if (isCurrent()) {
        localConnectRequest = null;
        editors.forEach(render);
      }
    }
  }

  function connectionEdited(editor, targetChanged) {
    editor.draftTouched = true;
    editor.embeddingVerificationToken = null;
    const model = sameEndpoint(editor.profile, selectedTarget(editor)) ? editor.profile?.model || "" : "";
    if (targetChanged) editor.fields.api_key.value = "";
    if (editor.pending === "directory") {
      editor.pending = null;
      editor.currentRequest = null;
    }
    editor.catalog = null;
    editor.catalogFailed = false;
    showCatalog(editor, model);
    setMessage(editor.message, "");
    render(editor);
  }

  async function applyAllFromText(editor) {
    if (editor.pending || localConnectRequest || !magpieSettingsOwner || magpieSettingsOwner !== currentOwner()) return;
    const target = selectedTarget(editor);
    const chosenModel = editor.fields.model.value || editor.profile?.model || "";
    if (!target || !chosenModel) return;
    const identity = magpieSettingsOwner;
    const request = Symbol("apply-all");
    const secret = editor.fields.api_key.value.trim();
    const isCurrent = () => identity === currentOwner() && identity === magpieSettingsOwner && editor.currentRequest === request;
    loadSequence++;
    editor.pending = "apply-all";
    editor.currentRequest = request;
    render(editor);
    setMessage(editor.message, "正在自动识别并启用 Magpie 文本、识图、生图与向量能力…");
    try {
      const payload = {
        target_alias: target.alias,
        model: chosenModel,
        sync_slots: ["vision", "image", "embedding"],
      };
      if (secret && target.auth_mode === "gateway_key") payload.api_key = secret;
      const result = await api(`${endpoint}/apply-all`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });
      if (!isCurrent()) return;
      const keptCatalog = editor.catalog;
      editor.pending = null;
      editor.currentRequest = null;
      applySettings(result, false);
      if (!editor.catalog && keptCatalog) {
        editor.catalog = keptCatalog;
        showCatalog(editor, editor.profile?.model || chosenModel);
      }
      const skippedEntries = Object.entries(result.skipped || {});
      for (const [skippedSlot, reason] of skippedEntries) {
        const slotEditor = editors.find((item) => item.slot === skippedSlot);
        if (slotEditor && reason) setMessage(slotEditor.message, reason);
      }
      const suffix = skippedEntries.length
        ? `（${skippedEntries.map(([, reason]) => reason).join("；")}）`
        : "";
      setMessage(editor.message, `${result.message || "已启用 Magpie 模型。"}${suffix}`, "success");
    } catch (error) {
      if (!isCurrent()) return;
      const message = validationMessage(error);
      const safeMessage = secret ? message.replaceAll(secret, "••••") : message;
      setMessage(editor.message, safeMessage, "danger");
    } finally {
      if (isCurrent()) {
        editor.pending = null;
        editor.currentRequest = null;
        render(editor);
      }
    }
  }

  async function perform(editor, action) {
    if (action === "apply-all") return applyAllFromText(editor);
    if (editor.pending || localConnectRequest || !magpieSettingsOwner || magpieSettingsOwner !== currentOwner()) return;
    if (action === "save") {
      const target = selectedTarget(editor);
      const authorized = authorizedProfile(editor.profile, target);
      const connectionChanged = !authorized || editor.fields.api_key.value.trim() !== "";
      const chosenModel = editor.fields.model.value;
      const canBulkApplyText = Boolean(
        editor.slot === "text" && target && authorized && editor.profile?.enabled && !connectionChanged
        && chosenModel && catalogContains(editor, chosenModel),
      );
      if (canBulkApplyText) {
        if (!editor.form.reportValidity()) return;
        return applyAllFromText(editor);
      }
      if (!target || !hasDraft(editor) || !editor.form.reportValidity()) return;
    }
    const { fields, profile } = editor;
    const identity = magpieSettingsOwner;
    const request = Symbol(action);
    const target = selectedTarget(editor);
    const isCurrent = () => identity === currentOwner() && identity === magpieSettingsOwner
      && editor.currentRequest === request;

    // One-click save-and-activate when user picked a valid model from directory and clicked "保存并设为…模型".
    if (action === "activate" && profile && hasDraft(editor)
      && authorizedProfile(profile, target) && fields.api_key.value.trim() === ""
      && fields.model.value && catalogContains(editor, fields.model.value)) {
      loadSequence++;
      editor.pending = "activate";
      editor.currentRequest = request;
      render(editor);
      setMessage(editor.message, `正在保存并设为${slotLabel(editor.slot)}模型…`);
      try {
        const saved = await api(`${endpoint}/profiles/${encodeURIComponent(profile.id)}`, {
          method: "PATCH",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ target_alias: target.alias, revision: profile.revision, model: fields.model.value }),
        });
        if (!isCurrent()) return;
        const keptCatalog = editor.catalog;
        applyProfile(editor, saved, keptCatalog);
        const bindBody = { source_type: "profile", profile_id: saved.id, revision: saved.revision };
        if (editor.slot === "embedding" && editor.embeddingVerificationToken) {
          bindBody.verification_token = editor.embeddingVerificationToken;
        }
        const bound = await api(`${endpoint}/bindings/${editor.slot}`, {
          method: "PUT",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(bindBody),
        });
        if (!isCurrent()) return;
        editor.binding = bound;
        setMessage(editor.message, `已保存并启用 Magpie 作为${slotLabel(editor.slot)}模型。`, "success");
      } catch (error) {
        if (!isCurrent()) return;
        setMessage(editor.message, validationMessage(error), "danger");
      } finally {
        if (isCurrent()) {
          editor.pending = null;
          editor.currentRequest = null;
          render(editor);
        }
      }
      return;
    }

    const body = {};
    const profilePath = profile ? `${endpoint}/profiles/${encodeURIComponent(profile.id)}` : `${endpoint}/profiles`;
    let path = profilePath;
    let method = profile ? "PATCH" : "POST";
    let progress = "正在保存 Magpie 配置…";
    const secret = action === "save" ? fields.api_key.value.trim() : "";
    if (action === "save") {
      body.target_alias = target.alias;
      if (!profile) body.slot = editor.slot;
      if (profile) body.revision = profile.revision;
      if (secret && target.auth_mode === "gateway_key") body.api_key = secret;
      if (fields.model.value !== (profile?.model || "")) body.model = fields.model.value || null;
    } else if (action === "toggle") {
      progress = "正在更新 Magpie 连接状态…";
      Object.assign(body, { enabled: !profile.enabled, revision: profile.revision });
    } else if (action === "directory") {
      progress = "正在检测 Magpie 并读取目录…";
      path = `${profilePath}/directory`;
      method = "POST";
    } else if (action === "test") {
      progress = "正在测试 Magpie 连接…";
      path = `${profilePath}/test`;
      method = "POST";
    } else {
      progress = "正在切换当前来源…";
      path = `${endpoint}/bindings/${editor.slot}`;
      method = "PUT";
      body.source_type = action === "activate" ? "profile" : "legacy";
      if (action === "activate") {
        Object.assign(body, { profile_id: profile.id, revision: profile.revision });
        if (editor.slot === "embedding" && editor.embeddingVerificationToken) {
          body.verification_token = editor.embeddingVerificationToken;
        }
      }
    }

    if (action !== "directory" && action !== "test") loadSequence++;
    editor.pending = action;
    editor.currentRequest = request;
    render(editor);
    setMessage(editor.message, progress);
    try {
      const result = await api(path, { method, headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
      if (!isCurrent()) return;
      if (action === "directory") {
        if (result.revision !== profile.revision) {
          throw new Error("连接配置已变更，请刷新页面后读取目录。");
        }
        editor.catalog = { models: result.models || [] };
        editor.catalogFailed = false;
        showCatalog(editor, fields.model.value);
        setMessage(editor.message, `Magpie ${result.version} · 目录包含 ${editor.catalog.models.length} 个${catalogKindLabel(editor.slot)}。`, "success");
      } else if (action === "test") {
        if (result.verification_token) editor.embeddingVerificationToken = result.verification_token;
        setMessage(editor.message, result.message || "连接测试通过。", "success");
      } else if (action === "save" || action === "toggle") {
        const keptCatalog = action === "save" && sameEndpoint(result, selectedTarget(editor)) ? editor.catalog : null;
        applyProfile(editor, result, keptCatalog);
        setMessage(editor.message, action === "save"
          ? "Magpie 配置已保存。" : (result.enabled ? "Magpie 连接已启用。" : "Magpie 连接已停用。"), "success");
      } else {
        editor.binding = result;
        setMessage(editor.message, action === "activate" ? "当前来源已切换到 Magpie。" : "当前来源已切回第三方直连。", "success");
      }
    } catch (error) {
      if (!isCurrent()) return;
      if (action === "directory") {
        editor.catalog = null;
        editor.catalogFailed = true;
        showCatalog(editor, fields.model.value);
      }
      const message = validationMessage(error);
      const safeMessage = secret ? message.replaceAll(secret, "••••") : message;
      setMessage(editor.message, action === "directory" ? `${safeMessage} 请重新读取目录。` : safeMessage, "danger");
    } finally {
      if (isCurrent()) {
        editor.pending = null;
        editor.currentRequest = null;
        render(editor);
      }
    }
  }

  for (const editor of editors) {
    editor.localConnect?.addEventListener("click", () => connectLocalMagpie(editor));
    editor.form.addEventListener("submit", (event) => {
      event.preventDefault();
      if (!editor.actions.save.disabled) void perform(editor, "save");
    });
    editor.fields.target_alias.addEventListener("change", () => connectionEdited(editor, true));
    editor.fields.api_key.addEventListener("input", () => connectionEdited(editor, false));
    editor.fields.model.addEventListener("change", () => {
      editor.draftTouched = true;
      editor.embeddingVerificationToken = null;
      showCatalog(editor, editor.fields.model.value);
      render(editor);
    });
    for (const action of ["directory", "test", "activate", "apply-all", "toggle"]) {
      editor.actions[action]?.addEventListener("click", () => perform(editor, action));
    }
    editor.direct.addEventListener("click", () => perform(editor, "legacy"));
  }
  elements.reloadAiKeysButton?.addEventListener("click", loadMagpieSettings);
  GEO.registerViewLoader("aikeys", loadMagpieSettings);
})();
