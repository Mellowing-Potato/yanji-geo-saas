/* ============================================================================
   GEO 工作台 · AI 文生图配图面板（geo-image-generate.js）

   负责素材库「图片库」标签页的 AI 配图生成表单：
     - 调用 POST /api/v1/materials/images/generate；
     - 严格防重点击锁 + 工作区/会话切换丢弃迟到响应；
     - 未配置生图模型时明确提示并引导前往「模型配置」，绝不伪造结果；
     - 生成成功后即时预览并刷新图片素材列表。
   ============================================================================ */
(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO) return;
  const { api, state, setMessage, validationMessage } = GEO;

  const panel = document.getElementById("matImageGeneratePanel");
  const openBtn = document.getElementById("matImageGenerateButton");
  const cancelBtn = document.getElementById("matCancelImageGenerateButton");
  const form = document.getElementById("matImageGenerateForm");
  const submitBtn = document.getElementById("matImageGenerateSubmit");
  const statusEl = document.getElementById("matImageGenerateStatus");
  const previewEl = document.getElementById("matImageGeneratePreview");
  const configLinkBtn = document.getElementById("matImageConfigLink");

  if (!panel || !form) return;

  let activeRequest = null;

  function currentScope() {
    const tenantId = state.session?.tenant?.id ?? "";
    const userId = state.session?.user?.id ?? "";
    return `${tenantId}:${userId}`;
  }

  function setBusy(busy) {
    form.setAttribute("aria-busy", String(busy));
    if (submitBtn) {
      submitBtn.disabled = busy;
      submitBtn.textContent = busy ? "正在生成配图…" : "生成并存入图片库";
    }
    if (form.elements?.prompt) form.elements.prompt.disabled = busy;
    if (form.elements?.size) form.elements.size.disabled = busy;
    if (form.elements?.title) form.elements.title.disabled = busy;
  }

  function clearPreview() {
    if (!previewEl) return;
    previewEl.hidden = true;
    if (typeof previewEl.replaceChildren === "function") previewEl.replaceChildren();
    else previewEl.textContent = "";
  }

  function renderPreview(result) {
    if (!previewEl || !result?.data?.url) return;
    const figure = document.createElement("figure");
    figure.className = "mat-image-gen-figure";
    const img = document.createElement("img");
    img.className = "mat-image-gen-img";
    img.src = result.data.url;
    img.alt = result.data.alt || result.data.title || "AI 生成配图";
    const caption = document.createElement("figcaption");
    caption.className = "muted";
    const modelInfo = result.model ? `（模型：${result.model}）` : "";
    caption.textContent = `已保存至图片库：${result.data.title || "AI 配图"}${modelInfo}`;
    figure.appendChild(img);
    figure.appendChild(caption);
    if (typeof previewEl.replaceChildren === "function") previewEl.replaceChildren(figure);
    else {
      previewEl.textContent = "";
      previewEl.appendChild(figure);
    }
    previewEl.hidden = false;
  }

  function togglePanel(show) {
    const targetOpen = typeof show === "boolean" ? show : panel.hidden;
    const fp = document.getElementById("matFormPanel");
    const gp = document.getElementById("matGeneratePanel");
    if (targetOpen) {
      if (fp) fp.hidden = true;
      if (gp) gp.hidden = true;
    }
    panel.hidden = !targetOpen;
    if (targetOpen) {
      setMessage(statusEl, "");
      if (configLinkBtn) configLinkBtn.hidden = true;
    }
  }

  async function submitImageGeneration(event) {
    event?.preventDefault?.();
    if (activeRequest) return;
    const prompt = String(form.elements?.prompt?.value || "").trim();
    if (prompt.length < 2) {
      setMessage(statusEl, "请输入至少 2 个字的画面描述。", "danger");
      return;
    }
    const size = String(form.elements?.size?.value || "1024x1024");
    const title = String(form.elements?.title?.value || "").trim();
    const scope = currentScope();
    const token = Symbol("image-generate");
    activeRequest = token;
    const isCurrent = () => activeRequest === token && currentScope() === scope;

    if (configLinkBtn) configLinkBtn.hidden = true;
    clearPreview();
    setBusy(true);
    setMessage(statusEl, "正在调用文生图模型生成配图（通常需要 10–30 秒，请勿重复点击）…");

    try {
      const payload = { prompt, size };
      if (title) payload.title = title;
      if (state.selectedProject?.id) payload.project_id = Number(state.selectedProject.id);

      const result = await api("/api/v1/materials/images/generate", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });
      if (!isCurrent()) return;

      renderPreview(result);
      setMessage(statusEl, result.message || "AI 配图已生成并保存到图片库。", "success");
      if (form.elements?.prompt) form.elements.prompt.value = "";
      if (form.elements?.title) form.elements.title.value = "";
      if (typeof GEO.loadMaterials === "function") {
        await GEO.loadMaterials();
      }
    } catch (error) {
      if (!isCurrent()) return;
      const code = error?.body?.code || error?.code || "";
      if (code === "image_model_not_configured" && configLinkBtn) {
        configLinkBtn.hidden = false;
      }
      setMessage(statusEl, validationMessage(error), "danger");
    } finally {
      if (activeRequest === token) {
        activeRequest = null;
        setBusy(false);
      }
    }
  }

  function syncImageGenerateAvailability() {
    const isImageTab = state.materialsType === "image";
    if (openBtn) openBtn.hidden = !isImageTab;
    if (!isImageTab && !panel.hidden) panel.hidden = true;
  }

  openBtn?.addEventListener("click", () => togglePanel());
  cancelBtn?.addEventListener("click", () => togglePanel(false));
  document.getElementById("matAddButton")?.addEventListener("click", () => togglePanel(false));
  document.getElementById("matGenerateButton")?.addEventListener("click", () => togglePanel(false));
  document.querySelectorAll("#matTabs [data-mat-tab]").forEach((tab) => {
    tab.addEventListener("click", () => {
      const targetTab = tab.dataset?.matTab;
      if (openBtn) openBtn.hidden = targetTab !== "image";
      if (targetTab !== "image") togglePanel(false);
    });
  });
  const baseLoadMaterials = GEO.loadMaterials;
  if (typeof baseLoadMaterials === "function") {
    GEO.loadMaterials = function wrappedLoadMaterials() {
      syncImageGenerateAvailability();
      return baseLoadMaterials.apply(this, arguments);
    };
  }
  syncImageGenerateAvailability();
  configLinkBtn?.addEventListener("click", () => {
    togglePanel(false);
    GEO.openWorkspaceView?.("aikeys");
  });
  form.addEventListener("submit", submitImageGeneration);

  Object.assign(GEO, {
    toggleImageGeneratePanel: togglePanel,
    submitImageGeneration,
    syncImageGenerateAvailability,
  });
})();
