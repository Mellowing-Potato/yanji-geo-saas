/* ============================================================================
   GEO 工作台 · AI 文生图配图面板与私有图片鉴权预览（geo-image-generate.js）

   负责素材库「图片库」标签页的 AI 配图生成表单与受鉴权私有图片加载：
     - 调用 POST /api/v1/materials/images/generate；
     - 严格防重点击锁 + 工作区/会话切换丢弃迟到响应；
     - 未配置生图模型时明确提示并引导前往「模型配置」，绝不伪造结果；
     - 通过带 Bearer 鉴权的 fetch + Blob URL 渲染生成的预览图与图片库缩略图，
       避免裸 <img src="/api/v1/..."> 因缺少 Authorization 头而 401 破图。
   ============================================================================ */
(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO) return;
  const { api, authHeaders, state, setMessage, validationMessage } = GEO;

  const panel = document.getElementById("matImageGeneratePanel");
  const openBtn = document.getElementById("matImageGenerateButton");
  const emptyOpenBtn = document.getElementById("matEmptyImageGenerateButton");
  const cancelBtn = document.getElementById("matCancelImageGenerateButton");
  const form = document.getElementById("matImageGenerateForm");
  const submitBtn = document.getElementById("matImageGenerateSubmit");
  const statusEl = document.getElementById("matImageGenerateStatus");
  const previewEl = document.getElementById("matImageGeneratePreview");
  const configLinkBtn = document.getElementById("matImageConfigLink");

  if (!panel || !form) return;

  const PRIVATE_IMAGE_PATH = /^\/api\/v1\/materials\/images\/\d+\/file$/;
  let activeRequest = null;
  let blobScope = "";
  const blobCache = new Map(); // apiPath -> objectUrl

  function currentScope() {
    const tenantId = state.session?.tenant?.id ?? "";
    const userId = state.session?.user?.id ?? "";
    return `${tenantId}:${userId}`;
  }

  function revokeAllBlobs() {
    for (const url of blobCache.values()) {
      try {
        URL.revokeObjectURL(url);
      } catch (_) {}
    }
    blobCache.clear();
  }

  function ensureBlobScope() {
    const scope = currentScope();
    if (blobScope && blobScope !== scope) {
      revokeAllBlobs();
    }
    blobScope = scope;
    return scope;
  }

  function isPrivateMaterialImageUrl(url) {
    return typeof url === "string" && PRIVATE_IMAGE_PATH.test(url.trim());
  }

  async function fetchAuthorizedImageBlobUrl(apiPath) {
    const scope = ensureBlobScope();
    if (!isPrivateMaterialImageUrl(apiPath)) return apiPath;
    if (blobCache.has(apiPath)) return blobCache.get(apiPath);
    if (typeof fetch !== "function" || typeof URL === "undefined" || typeof URL.createObjectURL !== "function") {
      return null;
    }
    const headers = typeof authHeaders === "function"
      ? authHeaders({ Accept: "image/*" })
      : { Accept: "image/*" };
    const response = await fetch(apiPath, {
      credentials: "include",
      cache: "no-store",
      headers,
    });
    if (!response.ok) return null;
    const blob = await response.blob();
    if (!blob || blob.size === 0) return null;
    if (currentScope() !== scope) return null;
    const objectUrl = URL.createObjectURL(blob);
    blobCache.set(apiPath, objectUrl);
    return objectUrl;
  }

  async function hydratePrivateImageElements(container, selector = "img.mat-thumb") {
    if (!container || typeof container.querySelectorAll !== "function") return;
    const scope = ensureBlobScope();
    const imgs = [...container.querySelectorAll(selector)];
    await Promise.all(imgs.map(async (img) => {
      const rawUrl = img.dataset?.privateImageUrl || img.getAttribute?.("src") || img.src || "";
      if (!isPrivateMaterialImageUrl(rawUrl)) return;
      if (img.dataset) img.dataset.privateImageUrl = rawUrl;
      try {
        const blobUrl = await fetchAuthorizedImageBlobUrl(rawUrl);
        if (blobUrl && currentScope() === scope) {
          img.src = blobUrl;
          if ("hidden" in img) img.hidden = false;
          const fallback = img.nextElementSibling;
          if (fallback && fallback.classList?.contains?.("cl2-img-ph")) {
            fallback.hidden = true;
          }
        }
      } catch (_) {
        // Keep alt text or fallback placeholder when image cannot be read.
      }
    }));
  }

  function formatMaterialImageSource(source) {
    const raw = String(source || "").trim();
    if (!raw) return "";
    const map = {
      ai_generated: "AI 生成",
      upload: "本地上传",
      manual: "手动录入",
    };
    return map[raw] || raw;
  }

  function renderMaterialImageRow(item, actionsHtml, escapeHtml) {
    const esc = typeof escapeHtml === "function" ? escapeHtml : (v) => String(v ?? "");
    const safe = safeDrawerImageUrl(item?.url);
    const alt = item?.alt || item?.title || "配图";
    const sourceLabel = formatMaterialImageSource(item?.source);
    if (safe?.kind === "private") {
      const thumb = `<img class="mat-thumb" data-private-image-url="${esc(safe.url)}" alt="${esc(alt)}" hidden>`;
      const urlCell = `<button type="button" class="md-btn md-btn--ghost md-btn--sm" data-private-image-open="${esc(safe.url)}">查看私有配图原图</button>`;
      return `<tr><td>${thumb}</td><td>${urlCell}</td><td>${esc(item?.title || "")}</td><td>${esc(sourceLabel)}</td>${actionsHtml}</tr>`;
    }
    if (safe?.kind === "external") {
      const thumb = `<img src="${esc(safe.url)}" alt="${esc(alt)}" class="mat-thumb">`;
      const urlCell = `<a href="${esc(safe.url)}" target="_blank" rel="noopener noreferrer">${esc(safe.url)}</a>`;
      return `<tr><td>${thumb}</td><td>${urlCell}</td><td>${esc(item?.title || "")}</td><td>${esc(sourceLabel)}</td>${actionsHtml}</tr>`;
    }
    return `<tr><td>—</td><td>${esc(item?.url || "—")}</td><td>${esc(item?.title || "")}</td><td>${esc(sourceLabel)}</td>${actionsHtml}</tr>`;
  }

  function safeDrawerImageUrl(rawUrl) {
    const trimmed = String(rawUrl || "").trim();
    if (!trimmed) return null;
    if (isPrivateMaterialImageUrl(trimmed)) return { kind: "private", url: trimmed };
    try {
      const parsed = new URL(trimmed);
      if (!["https:", "http:"].includes(parsed.protocol) || parsed.username || parsed.password) return null;
      return { kind: "external", url: parsed.href };
    } catch (_) {
      return null;
    }
  }

  async function renderDrawerImageGrid(grid, images, escapeHtml) {
    if (!grid) return;
    const esc = typeof escapeHtml === "function" ? escapeHtml : (v) => String(v ?? "");
    grid.innerHTML = images.map((img) => {
      const label = img.title || img.alt || "配图";
      const alt = img.alt || img.title || "文章配图";
      const cap = esc(img.title || img.alt || "");
      const safe = safeDrawerImageUrl(img.url);
      let media = `<div class="cl2-img-ph">${esc(label)}</div>`;
      if (safe?.kind === "private") {
        media = `<a class="cl2-img-link" href="${esc(safe.url)}" data-private-image-url="${esc(safe.url)}" target="_blank" rel="noopener">`
          + `<img class="cl2-img-thumb" data-private-image-url="${esc(safe.url)}" alt="${esc(alt)}" loading="lazy" hidden>`
          + `<div class="cl2-img-ph">${esc(label)}</div></a>`;
      } else if (safe?.kind === "external") {
        media = `<a class="cl2-img-link" href="${esc(safe.url)}" target="_blank" rel="noopener noreferrer">`
          + `<img class="cl2-img-thumb" src="${esc(safe.url)}" alt="${esc(alt)}" loading="lazy"></a>`;
      }
      return `<div class="cl2-img">${media}<div class="cl2-img-cap">${cap}</div></div>`;
    }).join("");

    grid.onclick = (event) => {
      const link = event.target?.closest?.("a.cl2-img-link[data-private-image-url]");
      if (!link) return;
      const href = link.dataset?.privateImageUrl || link.getAttribute?.("href") || "";
      if (!isPrivateMaterialImageUrl(href)) return;
      event.preventDefault();
      void fetchAuthorizedImageBlobUrl(href).then((blobUrl) => {
        if (blobUrl) window.open?.(blobUrl, "_blank", "noopener");
      });
    };

    await hydratePrivateImageElements(grid, "img.cl2-img-thumb");
  }

  async function hydratePrivateMaterialImages() {
    if (state.materialsType !== "image") return;
    const rows = document.getElementById("matRows");
    await hydratePrivateImageElements(rows, "img.mat-thumb");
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

  async function renderPreview(result) {
    if (!previewEl || !result?.data?.url) return;
    const scope = currentScope();
    const rawUrl = result.data.url;
    let displayUrl = rawUrl;
    if (isPrivateMaterialImageUrl(rawUrl)) {
      const blobUrl = await fetchAuthorizedImageBlobUrl(rawUrl);
      if (currentScope() !== scope) return;
      if (!blobUrl) return;
      displayUrl = blobUrl;
    }

    const figure = document.createElement("figure");
    figure.className = "mat-image-gen-figure";
    const img = document.createElement("img");
    img.className = "mat-image-gen-img";
    img.src = displayUrl;
    img.alt = result.data.alt || result.data.title || "AI 生成配图";
    const caption = document.createElement("figcaption");
    caption.className = "muted";
    const modelInfo = result.model ? `（模型：${result.model}）` : "";
    caption.textContent = `已保存至图片库：${result.data.title || "AI 配图"}${modelInfo}`;
    const downloadLink = document.createElement("a");
    downloadLink.className = "md-btn md-btn--secondary md-btn--sm";
    downloadLink.href = displayUrl;
    downloadLink.download = `yanji-geo-image-${result.data.id || "generated"}.png`;
    downloadLink.textContent = "下载原图";
    figure.appendChild(img);
    figure.appendChild(caption);
    figure.appendChild(downloadLink);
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
    setMessage(statusEl, "正在调用文生图模型生成配图（高清生图可能需要 30–120 秒，请勿重复点击）…");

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

      await renderPreview(result);
      if (!isCurrent()) return;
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
    if (emptyOpenBtn) emptyOpenBtn.hidden = !isImageTab;
    if (!isImageTab && !panel.hidden) panel.hidden = true;
  }

  // Clicking a private image preview button or legacy private link in #matRows opens it via authenticated Blob URL.
  document.getElementById("matRows")?.addEventListener("click", (event) => {
    const target = event.target?.closest?.("[data-private-image-open], a");
    if (!target) return;
    const href = target.dataset?.privateImageOpen || target.getAttribute?.("href") || "";
    if (!isPrivateMaterialImageUrl(href)) return;
    event.preventDefault();
    void fetchAuthorizedImageBlobUrl(href).then((blobUrl) => {
      if (blobUrl) window.open?.(blobUrl, "_blank", "noopener");
    });
  });

  openBtn?.addEventListener("click", () => togglePanel());
  emptyOpenBtn?.addEventListener("click", () => togglePanel(true));
  cancelBtn?.addEventListener("click", () => togglePanel(false));
  document.getElementById("matAddButton")?.addEventListener("click", () => togglePanel(false));
  document.getElementById("matGenerateButton")?.addEventListener("click", () => togglePanel(false));
  document.querySelectorAll("#matTabs [data-mat-tab]").forEach((tab) => {
    tab.addEventListener("click", () => {
      const targetTab = tab.dataset?.matTab;
      if (openBtn) openBtn.hidden = targetTab !== "image";
      if (emptyOpenBtn) emptyOpenBtn.hidden = targetTab !== "image";
      if (targetTab !== "image") togglePanel(false);
    });
  });
  const baseLoadMaterials = GEO.loadMaterials;
  if (typeof baseLoadMaterials === "function") {
    GEO.loadMaterials = async function wrappedLoadMaterials() {
      syncImageGenerateAvailability();
      const res = await baseLoadMaterials.apply(this, arguments);
      await hydratePrivateMaterialImages();
      return res;
    };
  }
  window.addEventListener?.("pagehide", revokeAllBlobs);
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
    isPrivateMaterialImageUrl,
    fetchAuthorizedImageBlobUrl,
    hydratePrivateImageElements,
    renderDrawerImageGrid,
    renderMaterialImageRow,
    formatMaterialImageSource,
    hydratePrivateMaterialImages,
  });
})();
