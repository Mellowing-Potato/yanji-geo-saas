/* ============================================================================
   GEO 内容工作台 M4 · 文章级独立站 Publish Meta 与 Schema.org JSON-LD @graph 面板
   （public/geo-article-publish-meta.js）
   独立挂载于文章详情抽屉（#clDrawerBody）与发布管理页（#publishingPanel），依赖 window.GEO。
   严守：
   - 零模型费用只读拉取 GET /api/v1/articles/{article}/publish-meta；
   - 剪贴板复制诚实失败（AGENTS.md 审查要点 #7）：显式校验 typeof navigator?.clipboard?.writeText === "function"，
     接口缺失或 Promise reject 时必须展示失败提示与只读手动复制框，并返回 false，绝不误报已复制；
   - 请求序号与租户/账号/文章作用域防迟到覆盖，零内联 style。
   ============================================================================ */
(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO || typeof GEO.api !== "function" || typeof GEO.escapeHtml !== "function") return;

  const { api, state, elements, escapeHtml } = GEO;

  let activeArticleId = "";
  let loadedSignature = "";
  let metaReqSeq = 0;
  let resultMetaReqSeq = 0;
  let latestMetaPayload = null;
  let latestResultMetaPayload = null;
  let internalMutating = false;

  function byId(id) {
    return document.getElementById(id);
  }

  function drawerBodyEl() {
    return elements?.clDrawerBody || byId("clDrawerBody");
  }

  function currentTenantId() {
    return String(state.session?.tenant?.id ?? state.user?.tenant_id ?? state.workspace?.id ?? "0");
  }

  function currentUserId() {
    return String(state.session?.user?.id ?? state.user?.id ?? "0");
  }

  function articleScope(articleId) {
    return `${currentTenantId()}:${currentUserId()}:${String(articleId || "")}`;
  }

  function errorText(err, fallback) {
    const bodyMsg = err?.body?.message;
    if (typeof bodyMsg === "string" && bodyMsg.trim()) return bodyMsg.trim();
    if (typeof GEO.validationMessage === "function") {
      return GEO.validationMessage(err) || err?.message || fallback;
    }
    return err?.message || fallback;
  }

  function isDrawerClosed() {
    const mask = elements?.clDrawerMask || byId("clDrawerMask");
    return Boolean(mask && mask.hidden);
  }

  function isDrawerLoadingOrClosed() {
    if (isDrawerClosed()) return true;
    const body = drawerBodyEl();
    if (!body) return false;
    if (typeof body.querySelector === "function" && body.querySelector(".cl2-loading")) {
      return true;
    }
    return String(body.innerHTML || "").includes("cl2-loading");
  }

  function resetPublishMetaState() {
    metaReqSeq += 1;
    activeArticleId = "";
    loadedSignature = "";
    latestMetaPayload = null;
  }

  function showMetaStatus(text, variant = "neutral", prefix = "geoPubMeta") {
    const el = byId(`${prefix}StatusMsg`);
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

  function revealManualCopyFallback(text, label, prefix = "geoPubMeta") {
    const wrap = byId(`${prefix}ManualWrap`);
    const box = byId(`${prefix}ManualCopyBox`);
    const caption = byId(`${prefix}ManualCaption`);
    if (caption) {
      caption.textContent = `手动复制${label}（请全选下方文本框后按 Ctrl/Cmd + C）：`;
    }
    if (box) {
      box.value = String(text || "");
    }
    if (wrap) {
      wrap.hidden = false;
    }
    try {
      box?.focus?.();
      box?.select?.();
    } catch (_) {
      // ignore focus/select errors in headless/restricted environments
    }
  }

  function hideManualCopyFallback(prefix = "geoPubMeta") {
    const wrap = byId(`${prefix}ManualWrap`);
    if (wrap) wrap.hidden = true;
  }

  /**
   * 剪贴板诚实复制：显式核验 navigator?.clipboard?.writeText 可用性；
   * 缺失或抛错/reject 时展示失败提示 + 手动复制框并返回 false。
   */
  async function copyTextHonestly(text, label, prefix = "geoPubMeta") {
    const content = String(text ?? "");
    if (!content.trim()) {
      showMetaStatus(`当前没有可复制的${label}内容。`, "danger", prefix);
      return false;
    }

    const nav = globalThis.navigator || (typeof window !== "undefined" ? window.navigator : null);
    const clipboard = nav?.clipboard;
    if (!clipboard || typeof clipboard.writeText !== "function") {
      revealManualCopyFallback(content, label, prefix);
      showMetaStatus(`当前环境不支持剪贴板自动写入，未执行复制；请使用下方手动复制框复制${label}。`, "danger", prefix);
      return false;
    }

    try {
      await clipboard.writeText(content);
      hideManualCopyFallback(prefix);
      showMetaStatus(`已复制${label}到剪贴板。`, "success", prefix);
      return true;
    } catch (_) {
      revealManualCopyFallback(content, label, prefix);
      showMetaStatus(`剪贴板写入失败或权限被拒绝，未完成自动复制；请使用下方手动复制框复制${label}。`, "danger", prefix);
      return false;
    }
  }

  async function copyArticlePublishMeta(kind = "head", prefix = "geoPubMeta") {
    const sourcePayload = prefix === "resultPageMeta" ? latestResultMetaPayload : latestMetaPayload;
    const meta = sourcePayload?.publish_meta;
    if (!meta) {
      showMetaStatus("独立站发布元数据尚未加载完成，无法复制。", "danger", prefix);
      return false;
    }

    if (kind === "jsonld") {
      return copyTextHonestly(meta.json_ld_json || "", "Schema.org JSON-LD @graph", prefix);
    }
    return copyTextHonestly(meta.head_html_snippet || "", "独立站 <head> 元数据与 JSON-LD 片段", prefix);
  }

  function renderPublishMetaCardHtml(payload, prefix = "geoPubMeta") {
    const meta = payload?.publish_meta;
    if (!meta) return "";

    const schemaTypes = Array.isArray(meta.schema_types) ? meta.schema_types : [];
    const warnings = Array.isArray(meta.completeness_warnings) ? meta.completeness_warnings : [];
    const descInfo = meta.meta_description_info || {};

    const schemaBadges = schemaTypes.map(
      (type) => `<span class="md-badge md-badge--info">${escapeHtml(type)}</span>`,
    ).join(" ");

    const warningsHtml = warnings.length > 0
      ? `<div class="geo-polish-warn">
          <strong>完整性待补提醒（遵循零编造原则，以下缺项未捏造默认值）：</strong>
          <ul class="geo-polish-list">
            ${warnings.map((w) => `<li>${escapeHtml(w.message || w.code || "")}</li>`).join("")}
          </ul>
        </div>`
      : `<p class="geo-polish-note">元数据完整性核验通过：canonical_url、署名作者、实体档案与摘要均已就绪。</p>`;

    return `<div class="geo-pubmeta-card" id="${prefix}Card">
      <div class="geo-polish-head">
        <div>
          <strong>独立站元数据 &amp; Schema.org JSON-LD @graph</strong>
          <p class="geo-polish-note">仅供自有独立站 / 博客 <code class="md-code">&lt;head&gt;</code> 粘贴使用（国内三方渠道复制正文不受影响，不会混入 JSON-LD 脚本）。</p>
        </div>
        <div class="geo-polish-actions">
          <span class="md-badge md-badge--neutral">${escapeHtml(meta.lang || "zh-CN")}</span>
          <span class="md-badge md-badge--neutral">0 模型调用</span>
        </div>
      </div>

      <div class="geo-polish-actions">
        <span class="geo-polish-note">@graph 节点：</span>
        ${schemaBadges || '<span class="md-badge md-badge--neutral">无</span>'}
      </div>

      <div class="geo-pubmeta-kv-grid">
        <div><strong>SEO Title：</strong>${escapeHtml(meta.seo_title || "—")}</div>
        <div><strong>H1：</strong>${escapeHtml(meta.h1 || "—")}</div>
        <div><strong>Canonical URL：</strong>${meta.canonical_url ? escapeHtml(meta.canonical_url) : "未配置（未编造）"}</div>
        <div><strong>Meta Description：</strong>${meta.meta_description ? `${escapeHtml(meta.meta_description)}（等宽 ${escapeHtml(String(descInfo.zh_equiv_len ?? 0))} 字）` : "未配置（未编造）"}</div>
      </div>

      ${warningsHtml}

      <div class="geo-polish-actions">
        <button class="md-btn md-btn--primary md-btn--sm" id="${prefix}CopyHeadBtn" type="button" data-pubmeta-copy="head" data-pubmeta-prefix="${prefix}">复制 &lt;head&gt; 完整片段</button>
        <button class="md-btn md-btn--secondary md-btn--sm" id="${prefix}CopyJsonLdBtn" type="button" data-pubmeta-copy="jsonld" data-pubmeta-prefix="${prefix}">复制纯 JSON-LD @graph</button>
        <button class="md-btn md-btn--ghost md-btn--sm" id="${prefix}ReloadBtn" type="button" data-pubmeta-reload="${escapeHtml(String(payload.article_id || ""))}" data-pubmeta-prefix="${prefix}">刷新元数据</button>
      </div>

      <p class="geo-readiness-status" id="${prefix}StatusMsg" role="status" aria-live="polite" hidden></p>

      <div class="geo-pubmeta-manual-box" id="${prefix}ManualWrap" hidden>
        <label class="md-field-label" id="${prefix}ManualCaption" for="${prefix}ManualCopyBox">手动复制元数据片段：</label>
        <textarea class="md-input md-input--mono geo-pubmeta-textarea" id="${prefix}ManualCopyBox" rows="6" readonly></textarea>
      </div>

      <details>
        <summary class="geo-polish-note">展开查看完整 &lt;head&gt; 与 JSON-LD @graph 代码</summary>
        <pre class="geo-polish-pre">${escapeHtml(meta.head_html_snippet || "")}</pre>
      </details>
    </div>`;
  }

  function bindPublishMetaActions(container) {
    if (!container || container.dataset?.pubmetaBound === "1") return;
    if (container.dataset) container.dataset.pubmetaBound = "1";

    container.addEventListener("click", (event) => {
      const copyBtn = event.target?.closest?.("[data-pubmeta-copy]");
      if (copyBtn) {
        const kind = copyBtn.dataset.pubmetaCopy;
        const prefix = copyBtn.dataset.pubmetaPrefix || "geoPubMeta";
        void copyArticlePublishMeta(kind, prefix);
        return;
      }
      const reloadBtn = event.target?.closest?.("[data-pubmeta-reload]");
      if (reloadBtn) {
        const artId = Number(reloadBtn.dataset.pubmetaReload || state.clDrawerArticle?.id || 0);
        const prefix = reloadBtn.dataset.pubmetaPrefix || "geoPubMeta";
        if (artId > 0) {
          void loadArticlePublishMeta(artId, { force: true, targetPrefix: prefix });
        }
      }
    });
  }

  function ensureDrawerPublishMetaSection() {
    const body = drawerBodyEl();
    if (!body) return null;

    let sec = byId("clGeoPublishMetaSec");
    if (sec) return sec;

    const previewEl = byId("clArticlePreview");
    const distEl = byId("clDistSec");
    if (!previewEl && !distEl) return null;
    if (typeof document.createElement !== "function") return null;

    internalMutating = true;
    try {
      sec = document.createElement("div");
      sec.id = "clGeoPublishMetaSec";
      sec.className = "cl2-sec geo-pubmeta-sec";
      if (distEl && distEl.parentNode === body && typeof body.insertBefore === "function") {
        body.insertBefore(sec, distEl);
      } else if (typeof body.appendChild === "function") {
        body.appendChild(sec);
      }
      bindPublishMetaActions(sec);
    } finally {
      internalMutating = false;
    }

    return sec;
  }

  function ensurePublishingPanelHost() {
    let host = byId("publishingGeoMetaPanel");
    if (host) return host;
    const pubPanel = byId("publishingPanel");
    if (!pubPanel || typeof document.createElement !== "function") return null;

    host = document.createElement("div");
    host.id = "publishingGeoMetaPanel";
    host.className = "geo-pubmeta-sec";
    host.hidden = true;
    if (typeof pubPanel.appendChild === "function") {
      pubPanel.appendChild(host);
    }
    bindPublishMetaActions(host);
    return host;
  }

  function ensureResultPanelHost() {
    let host = byId("resultGeoPublishMetaSec");
    if (host) return host;
    const panel = byId("resultPanel");
    if (!panel || typeof document.createElement !== "function") return null;

    host = document.createElement("section");
    host.id = "resultGeoPublishMetaSec";
    host.className = "geo-pubmeta-sec";
    host.hidden = true;
    const anchor = byId("reportUseOptions");
    if (anchor && anchor.parentNode === panel && typeof panel.insertBefore === "function") {
      panel.insertBefore(host, anchor);
    } else if (typeof panel.appendChild === "function") {
      panel.appendChild(host);
    }
    bindPublishMetaActions(host);
    return host;
  }

  function resetResultPublishMetaSection() {
    resultMetaReqSeq += 1;
    latestResultMetaPayload = null;
    const host = byId("resultGeoPublishMetaSec");
    if (host) {
      host.hidden = true;
      host.innerHTML = "";
    }
  }

  function resolvePublishMetaHost(prefix) {
    if (prefix === "pubPageMeta") return ensurePublishingPanelHost();
    if (prefix === "resultPageMeta") return ensureResultPanelHost();
    return ensureDrawerPublishMetaSection();
  }

  async function loadArticlePublishMeta(articleOrId, options = {}) {
    const articleId = typeof articleOrId === "object" && articleOrId !== null
      ? Number(articleOrId.id || 0)
      : Number(articleOrId || state.clDrawerArticle?.id || 0);
    if (!articleId) return null;

    const prefix = options.targetPrefix || "geoPubMeta";
    const isResultTarget = prefix === "resultPageMeta";
    const versionPart = typeof articleOrId === "object" && articleOrId !== null
      ? String(articleOrId.version ?? "")
      : String(state.clDrawerArticle?.version ?? "");
    const signature = `${articleScope(articleId)}:${versionPart}`;

    if (!isResultTarget && !options.force && signature === loadedSignature && latestMetaPayload?.article_id === articleId) {
      const targetEl = resolvePublishMetaHost(prefix);
      if (targetEl) {
        internalMutating = true;
        try {
          targetEl.hidden = false;
          targetEl.innerHTML = renderPublishMetaCardHtml(latestMetaPayload, prefix);
        } finally {
          internalMutating = false;
        }
      }
      return latestMetaPayload;
    }

    const scope = articleScope(articleId);
    const reqId = isResultTarget ? ++resultMetaReqSeq : ++metaReqSeq;
    if (!isResultTarget) {
      activeArticleId = String(articleId);
      loadedSignature = signature;
    }

    const hostEl = resolvePublishMetaHost(prefix);
    if (hostEl) {
      internalMutating = true;
      try {
        hostEl.hidden = false;
        hostEl.innerHTML = '<div class="geo-pubmeta-card"><p class="geo-polish-note">正在生成独立站元数据与 JSON-LD @graph（0 模型调用）…</p></div>';
      } finally {
        internalMutating = false;
      }
    }

    try {
      const body = await api(`/api/v1/articles/${encodeURIComponent(articleId)}/publish-meta`);
      if (isResultTarget) {
        const currentResultId = String(state.resultArticle?.id ?? "");
        if (reqId !== resultMetaReqSeq || scope !== articleScope(articleId) || (currentResultId && currentResultId !== String(articleId))) {
          return null;
        }
        latestResultMetaPayload = body;
      } else {
        if (reqId !== metaReqSeq || scope !== articleScope(articleId)) {
          return null;
        }
        if (prefix === "geoPubMeta" && String(state.clDrawerArticle?.id ?? "") !== String(articleId)) {
          return null;
        }
        latestMetaPayload = body;
        loadedSignature = signature;
      }

      const mountTarget = resolvePublishMetaHost(prefix);
      if (mountTarget) {
        internalMutating = true;
        try {
          mountTarget.hidden = false;
          mountTarget.innerHTML = renderPublishMetaCardHtml(body, prefix);
        } finally {
          internalMutating = false;
        }
      }

      return body;
    } catch (err) {
      const isCurrent = isResultTarget
        ? (reqId === resultMetaReqSeq && scope === articleScope(articleId))
        : (reqId === metaReqSeq && scope === articleScope(articleId));
      if (isCurrent) {
        if (!isResultTarget) loadedSignature = "";
        const mountTarget = resolvePublishMetaHost(prefix);
        if (mountTarget) {
          internalMutating = true;
          try {
            mountTarget.hidden = false;
            mountTarget.innerHTML = `<div class="geo-pubmeta-card"><p class="geo-readiness-status is-danger">${escapeHtml(errorText(err, "加载独立站发布元数据失败。"))}</p></div>`;
          } finally {
            internalMutating = false;
          }
        }
      }
      return null;
    }
  }

  function syncDrawerPublishMetaSection() {
    if (internalMutating) return;

    if (isDrawerLoadingOrClosed()) {
      resetPublishMetaState();
      return;
    }

    const article = state.clDrawerArticle;
    const previewEl = byId("clArticlePreview");
    if (!article?.id || !previewEl) {
      if (!article?.id) resetPublishMetaState();
      return;
    }

    const sec = ensureDrawerPublishMetaSection();
    if (!sec) return;

    const sig = `${articleScope(article.id)}:${article.version ?? ""}`;
    if (sig !== loadedSignature || !sec.innerHTML.trim()) {
      void loadArticlePublishMeta(article, { targetPrefix: "geoPubMeta" });
    }
  }

  const baseClOpenDrawer = GEO.clOpenDrawer;
  if (typeof baseClOpenDrawer === "function") {
    GEO.clOpenDrawer = async function wrappedPublishMetaOpenDrawer(article) {
      const res = await baseClOpenDrawer.apply(this, arguments);
      syncDrawerPublishMetaSection();
      return res;
    };
  }

  const baseRenderResultPageLoaded = GEO.renderResultPageLoaded;
  if (typeof baseRenderResultPageLoaded === "function") {
    GEO.renderResultPageLoaded = function wrappedPublishMetaResultPageLoaded(article) {
      const res = baseRenderResultPageLoaded.apply(this, arguments);
      if (article?.id && typeof GEO.clIsArticle === "function" && GEO.clIsArticle(article)) {
        void loadArticlePublishMeta(article, { force: true, targetPrefix: "resultPageMeta" });
      } else {
        resetResultPublishMetaSection();
      }
      return res;
    };
  }

  const baseShowResultPageNotice = GEO.showResultPageNotice;
  if (typeof baseShowResultPageNotice === "function") {
    GEO.showResultPageNotice = function wrappedPublishMetaShowResultPageNotice() {
      resetResultPublishMetaSection();
      return baseShowResultPageNotice.apply(this, arguments);
    };
  }

  const baseClCloseDrawer = GEO.clCloseDrawer;
  if (typeof baseClCloseDrawer === "function") {
    GEO.clCloseDrawer = function wrappedPublishMetaCloseDrawer() {
      resetPublishMetaState();
      return baseClCloseDrawer.apply(this, arguments);
    };
  }

  const closeBtn = elements?.clDrawerClose || byId("clDrawerClose");
  closeBtn?.addEventListener?.("click", () => {
    resetPublishMetaState();
  });

  const maskEl = elements?.clDrawerMask || byId("clDrawerMask");
  maskEl?.addEventListener?.("click", (event) => {
    if (event.target === maskEl) {
      resetPublishMetaState();
    }
  });

  const bodyNode = drawerBodyEl();
  if (bodyNode && typeof MutationObserver === "function") {
    const observer = new MutationObserver((records) => {
      if (Array.isArray(records) && records.length > 0) {
        const allSelf = records.every((r) => {
          const added = Array.from(r?.addedNodes || []);
          const removed = Array.from(r?.removedNodes || []);
          const touched = [...added, ...removed];
          return touched.length > 0 && touched.every((n) => (
            n?.id === "clGeoPublishMetaSec" || n?.id === "clGeoReadinessSec" || n?.id === "clGeoPolishSec"
          ));
        });
        if (allSelf) return;
      }
      syncDrawerPublishMetaSection();
    });
    observer.observe(bodyNode, { childList: true, subtree: false });
  }

  if (typeof GEO.registerViewLoader === "function") {
    GEO.registerViewLoader("publishing", () => {
      const targetArticleId = Number(state.clPublishingReturnArticleId || state.clDrawerArticle?.id || 0);
      const host = ensurePublishingPanelHost();
      if (!targetArticleId) {
        if (host) {
          host.hidden = true;
          host.innerHTML = "";
        }
        return null;
      }
      return loadArticlePublishMeta(targetArticleId, { force: true, targetPrefix: "pubPageMeta" });
    });
  }

  syncDrawerPublishMetaSection();

  Object.assign(GEO, {
    loadArticlePublishMeta,
    resetResultPublishMetaSection,
    copyArticlePublishMeta,
    copyTextHonestly,
    syncDrawerPublishMetaSection,
  });
})();
