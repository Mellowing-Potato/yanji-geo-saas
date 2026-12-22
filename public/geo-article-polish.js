/* ============================================================================
   GEO 内容工作台 M3 · 原生「轻改（GEO 友好化快改） vs 深改」双模式工作流（geo-article-polish.js）
   独立挂载于内容库文章详情抽屉，依赖 window.GEO。
   严守：
   - 明确费用提示（「将发起 1 次轻量模型调用，结果经你确认后才会保存」）；
   - 严格执行 claim → polish → seen 付费确认流，未知状态（pending=true）冻结绝不自动重发；
   - apply 仅持久化用户显式确认结果（0 次模型调用，已发布/已审文章保存新版本退回 draft）；
   - 深改入口仅零费用跳转预填 yao-geo-content-refiner（auto_execute=false，绝不静默提交）；
   - 请求序号与租户/账号/文章作用域防迟到覆盖，零内联 style。
   ============================================================================ */
(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO || typeof GEO.api !== "function" || typeof GEO.escapeHtml !== "function") return;

  const { api, state, elements, escapeHtml } = GEO;

  const EVIDENCE_LABELS = {
    M1_query_aligned_h1: "M1 问句对齐 H1",
    M2_direct_answer_lead: "M2 首屏直答导语",
    M3_key_facts_numbers: "M3 带单位实证数字",
    M4_definition_scope: "M4 清晰定义与边界",
    M5_comparison_table: "M5 结构化对比表",
    M6_ordered_steps: "M6 有序实施步骤",
    M7_attributed_quote: "M7 具名引语证言",
    M8_entity_fact_card: "M8 品牌实体事实卡",
  };

  let activeArticleId = "";
  let renderedSignature = "";
  let polishReqSeq = 0;
  let polishInFlight = false;
  let applyInFlight = false;
  let latestPreview = null;
  let internalDomMutating = false;

  function byId(id) {
    return document.getElementById(id);
  }

  function drawerBodyEl() {
    return elements?.clDrawerBody || byId("clDrawerBody");
  }

  function currentUserId() {
    return Number(state.session?.user?.id ?? state.user?.id ?? 0);
  }

  function currentTenantId() {
    return Number(state.session?.tenant?.id ?? state.user?.tenant_id ?? state.workspace?.id ?? 0);
  }

  function canEditArticle() {
    const role = String(state.session?.user?.role ?? state.user?.role ?? "").toLowerCase();
    return role !== "viewer";
  }

  function formatSigned(val, suffix = "") {
    const num = Number(val || 0);
    return num > 0 ? `+${num}${suffix}` : `${num}${suffix}`;
  }

  function showPolishStatus(text, variant = "neutral") {
    const el = byId("geoPolishStatusMsg");
    if (!el) return;
    if (!text) {
      el.hidden = true;
      el.textContent = "";
      el.className = "geo-readiness-status";
      return;
    }
    el.hidden = false;
    el.textContent = String(text);
    const toneClass = variant === "success"
      ? " is-success"
      : (variant === "danger" ? " is-danger" : "");
    el.className = `geo-readiness-status${toneClass}`;
  }

  function errorMessage(err, fallback) {
    if (typeof GEO.validationMessage === "function") {
      return GEO.validationMessage(err) || err?.message || fallback;
    }
    return err?.message || fallback;
  }

  function fallbackStorageKey(prefix, payload) {
    const raw = JSON.stringify([currentTenantId(), currentUserId(), prefix, payload]);
    let hash = 2166136261;
    for (let i = 0; i < raw.length; i++) {
      hash ^= raw.charCodeAt(i);
      hash = Math.imul(hash, 16777619);
    }
    return `yanji_paid_${prefix}_${(hash >>> 0).toString(16)}`;
  }

  function resolvePendingIdempotency(prefix, payload, opts = {}) {
    if (typeof GEO.pendingIdempotencyRequest === "function") {
      return GEO.pendingIdempotencyRequest(prefix, payload, opts);
    }
    const storageKey = fallbackStorageKey(prefix, payload);
    const ownerUserId = currentUserId();
    const ownerTenantId = currentTenantId();
    try {
      const raw = globalThis.sessionStorage?.getItem?.(storageKey);
      if (raw) {
        const parsed = JSON.parse(raw);
        if (
          parsed
          && typeof parsed.key === "string"
          && parsed.owner_user_id === ownerUserId
          && parsed.owner_tenant_id === ownerTenantId
        ) {
          return { key: parsed.key, storageKey, existing: true };
        }
      }
    } catch (_) {
      // ignore storage read error
    }
    if (opts.onlyExisting) return null;
    const key = `${prefix}-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
    try {
      globalThis.sessionStorage?.setItem?.(
        storageKey,
        JSON.stringify({ key, owner_user_id: ownerUserId, owner_tenant_id: ownerTenantId }),
      );
    } catch (_) {
      // ignore storage write error
    }
    return { key, storageKey, existing: false };
  }

  function clearPendingRequest(req) {
    if (!req) return;
    if (typeof GEO.clearPendingIdempotencyRequest === "function") {
      GEO.clearPendingIdempotencyRequest(req);
      return;
    }
    try {
      if (req.storageKey) globalThis.sessionStorage?.removeItem?.(req.storageKey);
    } catch (_) {
      // ignore
    }
  }

  function shouldRetainPendingRequest(err) {
    if (err?.responseParseFailed === true) return true;
    const body = err?.body;
    const data = err?.data;
    const action = String(body?.action ?? data?.action ?? "");
    if (
      body?.pending === true
      || data?.pending === true
      || [
        "idempotency_request_in_progress",
        "idempotency_result_pending",
        "idempotency_protection_unavailable",
      ].includes(action)
    ) {
      return true;
    }
    if (typeof GEO.retainPendingIdempotencyRequest === "function") {
      return Boolean(GEO.retainPendingIdempotencyRequest(err));
    }
    const status = Number(err?.status ?? err?.httpStatus);
    return !Number.isFinite(status)
      || status === 0
      || status === 202
      || status === 408
      || status === 425
      || status === 429
      || status >= 500;
  }

  function adoptClaimedPolishKey(request, claimedKey, ownerUserId, ownerTenantId) {
    if (!/^[A-Za-z0-9_.:-]{1,160}$/.test(String(claimedKey || ""))) {
      throw new Error("轻改请求认领编号无效，本次未发送。");
    }
    if (currentUserId() !== ownerUserId || currentTenantId() !== ownerTenantId) {
      throw new Error("账号或工作区已切换，本次未发送轻改请求。");
    }
    if (request.key === claimedKey) return;
    if (request.storageKey && globalThis.sessionStorage) {
      try {
        const saved = JSON.parse(globalThis.sessionStorage.getItem(request.storageKey) || "null");
        if (saved && saved.owner_user_id === ownerUserId && saved.owner_tenant_id === ownerTenantId) {
          saved.key = claimedKey;
          globalThis.sessionStorage.setItem(request.storageKey, JSON.stringify(saved));
        }
      } catch (_) {
        // fallback to in-memory adoption
      }
    }
    request.key = claimedKey;
  }

  function confirmedQuickPolishResult(body, expectedArticleId) {
    if (
      !body
      || body.object !== "article_quick_polish"
      || body.pending !== false
      || Number(body.article_id) !== Number(expectedArticleId)
      || typeof body?.polished?.body_markdown !== "string"
      || !body.polished.body_markdown.trim()
      || typeof body?.polished?.title !== "string"
      || !body.polished.title.trim()
    ) {
      throw Object.assign(
        new Error("服务端未返回可确认的轻改改写结果，本次回执保留待核验。"),
        { responseParseFailed: true },
      );
    }
    return body;
  }

  function resetArticlePolishState() {
    polishReqSeq += 1;
    activeArticleId = "";
    renderedSignature = "";
    polishInFlight = false;
    applyInFlight = false;
    latestPreview = null;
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

  function ensureDrawerPolishSection() {
    const body = drawerBodyEl();
    if (!body) return null;

    let sec = byId("clGeoPolishSec");
    if (sec) return sec;

    const previewEl = byId("clArticlePreview");
    const distEl = byId("clDistSec");
    if (!previewEl && !distEl) return null;
    if (typeof document.createElement !== "function") return null;

    internalDomMutating = true;
    try {
      sec = document.createElement("div");
      sec.id = "clGeoPolishSec";
      sec.className = "cl2-sec geo-polish-sec";
      const readinessEl = byId("clGeoReadinessSec");
      if (readinessEl && readinessEl.nextSibling && typeof body.insertBefore === "function") {
        body.insertBefore(sec, readinessEl.nextSibling);
      } else if (distEl && distEl.parentNode === body && typeof body.insertBefore === "function") {
        body.insertBefore(sec, distEl);
      } else if (typeof body.appendChild === "function") {
        body.appendChild(sec);
      }
    } finally {
      internalDomMutating = false;
    }

    return sec;
  }

  function currentFormPayload() {
    const depth = String(byId("geoPolishDepthSelect")?.value || "standard").trim() || "standard";
    const marketRaw = String(byId("geoPolishMarketSelect")?.value || "").trim();
    const instructionsRaw = String(byId("geoPolishInstructionsInput")?.value || "").trim();

    const payload = { depth };
    if (instructionsRaw) payload.custom_instructions = instructionsRaw;
    if (marketRaw) payload.target_market = marketRaw;
    return payload;
  }

  function detectUnconfirmedReceipt(articleId) {
    if (!articleId) return null;
    for (const depth of ["standard", "light", "deep"]) {
      try {
        const found = resolvePendingIdempotency(`article-polish-${articleId}`, { depth }, { onlyExisting: true });
        if (found && found.key) {
          return { depth, request: found };
        }
      } catch (_) {
        // session 未就绪或 sessionStorage 受限/损坏时降级跳过恢复提示，绝不打崩文章抽屉渲染
      }
    }
    return null;
  }

  function renderPreviewHtml(preview, article) {
    if (!preview || !preview.polished) return "";

    const cmp = preview.readiness_comparison || {};
    const beforeScore = Number(cmp.before?.overall_score ?? 0);
    const afterScore = Number(cmp.after?.overall_score ?? 0);
    const beforeGrade = String(cmp.before?.grade || "D");
    const afterGrade = String(cmp.after?.grade || "D");
    const scoreDelta = Number(cmp.delta?.overall_score ?? (afterScore - beforeScore));
    const directBefore = Number(cmp.before?.paragraph_readiness?.direct_ready_rate_pct ?? 0);
    const directAfter = Number(cmp.after?.paragraph_readiness?.direct_ready_rate_pct ?? 0);
    const directDelta = Number(cmp.delta?.direct_ready_rate_pct ?? (directAfter - directBefore));

    const beforeFactsCount = Number(preview.before_fact_consistency?.conflict_count ?? 0);
    const afterFactsCount = Number(preview.after_fact_consistency?.conflict_count ?? 0);
    const afterConflicts = Array.isArray(preview.after_fact_consistency?.conflicts)
      ? preview.after_fact_consistency.conflicts
      : [];

    const beforeBlocks = cmp.before?.evidence_blocks || {};
    const afterBlocks = cmp.after?.evidence_blocks || {};
    const blockItemsHtml = Object.entries(EVIDENCE_LABELS).map(([key, label]) => {
      const wasReady = Boolean(beforeBlocks[key]?.present);
      const nowReady = Boolean(afterBlocks[key]?.present);
      let stateTag = "未覆盖";
      let badgeTone = "neutral";
      if (!wasReady && nowReady) {
        stateTag = "本次新增";
        badgeTone = "success";
      } else if (wasReady && nowReady) {
        stateTag = "保持达标";
        badgeTone = "success";
      } else if (wasReady && !nowReady) {
        stateTag = "需留意回退";
        badgeTone = "warning";
      }
      return `<div class="geo-readiness-block${nowReady ? " is-ready" : ""}">
        <div class="geo-readiness-block-head">
          <span>${escapeHtml(label)}</span>
          <span class="md-badge md-badge--${badgeTone}">${escapeHtml(stateTag)}</span>
        </div>
      </div>`;
    }).join("");

    const changes = Array.isArray(preview.polished.changes_summary) ? preview.polished.changes_summary : [];
    const supplements = Array.isArray(preview.polished.supplement_checklist) ? preview.polished.supplement_checklist : [];

    const needsDraftRevertNotice = ["published", "approved", "pending"].includes(String(article?.status || ""));
    const revertNoticeHtml = needsDraftRevertNotice
      ? `<div class="geo-polish-warn">当前文章处于「${escapeHtml(String(article.status))}」状态；点击「保存为新版本」后将按内容治理规则自动退回草稿（draft）、清空旧审批戳并创建新版本快照，<strong>绝不会自动发布</strong>。</div>`
      : "";

    const factConflictHtml = afterFactsCount > 0
      ? `<div class="geo-polish-warn">
          <strong>事实卡冲突复核提醒（改写稿仍检出 ${escapeHtml(String(afterFactsCount))} 处冲突，请核对后再保存）：</strong>
          <ul class="geo-polish-list">
            ${afterConflicts.slice(0, 5).map((c) => `<li>${escapeHtml(c.remediation_suggestion || c.observed_claim || c.rule_code || "")}</li>`).join("")}
          </ul>
        </div>`
      : `<p class="geo-polish-note">品牌事实卡一致性复核：改写前冲突 ${escapeHtml(String(beforeFactsCount))} 处 → 改写后冲突 0 处。</p>`;

    return `<div class="geo-polish-preview" id="geoPolishPreviewCard">
      <div class="geo-polish-head">
        <strong>轻改前后对比预览（尚未写入文章库）</strong>
        <div class="geo-polish-actions">
          <span class="md-badge md-badge--neutral">原分 ${escapeHtml(String(beforeScore))} (${escapeHtml(beforeGrade)}) → 改后 ${escapeHtml(String(afterScore))} (${escapeHtml(afterGrade)})</span>
          <span class="md-badge md-badge--${scoreDelta >= 0 ? "success" : "warning"}">总分 ${escapeHtml(formatSigned(scoreDelta, " 分"))} · 直答率 ${escapeHtml(formatSigned(directDelta, "%"))}</span>
        </div>
      </div>

      ${factConflictHtml}

      <div class="geo-readiness-blocks">${blockItemsHtml}</div>

      ${changes.length > 0 ? `<div>
        <strong class="md-field-label">本次改动摘要</strong>
        <ul class="geo-polish-list">${changes.map((line) => `<li>${escapeHtml(line)}</li>`).join("")}</ul>
      </div>` : ""}

      ${supplements.length > 0 ? `<div>
        <strong class="md-field-label">建议作者人工核实补充（未编造）</strong>
        <ul class="geo-polish-list">${supplements.map((line) => `<li>${escapeHtml(line)}</li>`).join("")}</ul>
      </div>` : ""}

      <div class="geo-polish-diff-grid">
        <div class="geo-polish-diff-pane">
          <strong class="md-field-label">原文（v${escapeHtml(String(article?.version ?? 1))}）</strong>
          <div class="geo-polish-note">标题：${escapeHtml(article?.title || "")}</div>
          <pre class="geo-polish-pre">${escapeHtml(article?.body_markdown || "")}</pre>
        </div>
        <div class="geo-polish-diff-pane">
          <strong class="md-field-label">轻改预览稿</strong>
          <div class="geo-polish-note">标题：${escapeHtml(preview.polished.title || "")}</div>
          <div class="geo-polish-note">Meta 摘要：${escapeHtml(preview.polished.seo_description || preview.polished.summary || "—")}</div>
          <pre class="geo-polish-pre">${escapeHtml(preview.polished.body_markdown || "")}</pre>
        </div>
      </div>

      ${revertNoticeHtml}

      <div class="geo-polish-actions">
        <button class="md-btn md-btn--primary md-btn--sm" id="geoPolishApplyVersionBtn" type="button" data-polish-action="apply-new-version"${applyInFlight ? " disabled" : ""}>保存为新版本（0 模型费）</button>
        <button class="md-btn md-btn--secondary md-btn--sm" id="geoPolishApplyDraftBtn" type="button" data-polish-action="apply-new-draft"${applyInFlight ? " disabled" : ""}>另存为新草稿（0 模型费）</button>
        <button class="md-btn md-btn--ghost md-btn--sm" id="geoPolishDiscardBtn" type="button" data-polish-action="discard-preview"${applyInFlight ? " disabled" : ""}>放弃本次预览</button>
      </div>
    </div>`;
  }

  function renderDrawerPolishSection(article) {
    const sec = ensureDrawerPolishSection();
    if (!sec || !article?.id) return;

    internalDomMutating = true;
    try {
      const editable = canEditArticle();
      const unconfirmed = editable ? detectUnconfirmedReceipt(article.id) : null;
      const disabledAttr = !editable || polishInFlight || applyInFlight ? " disabled" : "";

      const recoveryHtml = unconfirmed
        ? `<div class="geo-polish-warn" id="geoPolishRecoveryBanner">
            检测到本文存在一笔尚未确认送达的轻改回执（力度：${escapeHtml(unconfirmed.depth)}）。点击下方「恢复上次未确认轻改」将复用原请求编号核对结果，不会重复发起二次扣费。
            <div class="geo-polish-actions">
              <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-polish-action="recover-unconfirmed" data-polish-depth="${escapeHtml(unconfirmed.depth)}"${disabledAttr}>恢复上次未确认轻改</button>
            </div>
          </div>`
        : "";

      sec.innerHTML = `<div class="geo-polish-card">
        <div class="geo-polish-head">
          <div>
            <strong>GEO 内容改写（轻改快改 vs 深改重构）</strong>
            <p class="geo-polish-note">轻改：<strong>将发起 1 次轻量模型调用，结果经你确认后才会保存</strong>（保留作者文风与观点，自动对齐生效品牌事实卡）。深改：零费用预填跳转「内容优化」15 模块证据页技能表单，不自动执行。</p>
          </div>
          <button class="md-btn md-btn--secondary md-btn--sm" id="geoPolishDeepRefineButton" type="button" data-polish-action="open-deep-refine"${!editable ? " disabled" : ""}>深改（预填内容优化技能）</button>
        </div>

        ${!editable ? `<p class="geo-polish-note">当前账号为只读角色（viewer），仅可查看文章体检详情，不能发起改写或保存版本。</p>` : ""}
        ${recoveryHtml}

        <div class="geo-polish-grid">
          <div class="md-field">
            <label class="md-field-label" for="geoPolishDepthSelect">轻改力度</label>
            <select class="md-input" id="geoPolishDepthSelect"${disabledAttr}>
              <option value="light">轻度微调（保原句 · 补导语与纠偏）</option>
              <option value="standard" selected>标准快改（推荐 · 补分段/步骤/对比）</option>
              <option value="deep">深度重组（系统重排结构与元数据）</option>
            </select>
          </div>
          <div class="md-field">
            <label class="md-field-label" for="geoPolishMarketSelect">目标市场口径</label>
            <select class="md-input" id="geoPolishMarketSelect"${disabledAttr}>
              <option value="">跟随项目实体档案默认</option>
              <option value="domestic">国内中文（domestic）</option>
              <option value="global">出海英文（global）</option>
              <option value="bilingual">中英双语（bilingual）</option>
            </select>
          </div>
          <div class="md-field">
            <label class="md-field-label" for="geoPolishInstructionsInput">补充改写偏好（选填）</label>
            <input class="md-input" id="geoPolishInstructionsInput" type="text" maxlength="1500" placeholder="例如：保留第一人称工程复盘语气"${disabledAttr}>
          </div>
        </div>

        <div class="geo-polish-actions">
          <button class="md-btn md-btn--primary md-btn--sm" id="geoPolishRunButton" type="button" data-polish-action="run-quick-polish"${disabledAttr}>${polishInFlight ? "轻改生成中…" : "轻改（GEO 友好化快改 · 1 次模型调用）"}</button>
        </div>

        <p class="geo-readiness-status" id="geoPolishStatusMsg" role="status" aria-live="polite" hidden></p>
        <div id="geoPolishPreviewHost">${latestPreview ? renderPreviewHtml(latestPreview, article) : ""}</div>
      </div>`;
    } finally {
      internalDomMutating = false;
    }
  }

  async function runQuickPolishForCurrentArticle(overridePayload = null) {
    const article = state.clDrawerArticle;
    const articleId = Number(article?.id || 0);
    if (!articleId) {
      showPolishStatus("未找到当前文章，无法发起轻改。", "danger");
      return null;
    }
    if (!canEditArticle()) {
      showPolishStatus("当前角色无文章编辑权限。", "danger");
      return null;
    }
    if (polishInFlight || applyInFlight) {
      return null;
    }

    const payload = overridePayload || currentFormPayload();
    const ownerUserId = currentUserId();
    const ownerTenantId = currentTenantId();
    const reqSeq = ++polishReqSeq;

    let pendingRequest = null;
    let claimReady = false;
    polishInFlight = true;
    const runBtn = byId("geoPolishRunButton");
    if (runBtn) {
      runBtn.disabled = true;
      runBtn.textContent = "轻改生成中…";
    }
    showPolishStatus("正在认领并执行 1 次轻量 GEO 改写（生成预览前不会修改原文章）…", "neutral");

    try {
      pendingRequest = resolvePendingIdempotency(`article-polish-${articleId}`, payload);
      const claim = await api(`/api/v1/articles/${encodeURIComponent(articleId)}/quick-polish/claim`, {
        method: "POST",
        body: {
          payload,
          request_key: pendingRequest.key,
        },
      });

      if (claim?.ok !== true || claim.object !== "article_quick_polish_claim") {
        throw new Error("轻改请求认领失败，本次未发送模型请求。");
      }

      adoptClaimedPolishKey(pendingRequest, claim.request_key, ownerUserId, ownerTenantId);
      claimReady = true;

      const body = await api(`/api/v1/articles/${encodeURIComponent(articleId)}/quick-polish`, {
        method: "POST",
        headers: {
          "X-Idempotency-Key": pendingRequest.key,
        },
        body: payload,
      });

      // 发送结果未知（HTTP 202 pending=true）：保留回执并冻结，绝不调 seen、绝不自动重发
      if (body?.pending === true || body?.action === "idempotency_result_pending") {
        showPolishStatus(
          body.message || "本次轻改发送状态未知，已冻结请求防止重复扣费；原文章未修改，也不会自动重发。",
          "danger",
        );
        return body;
      }

      const confirmed = confirmedQuickPolishResult(body, articleId);
      if (currentUserId() !== ownerUserId || currentTenantId() !== ownerTenantId) {
        throw Object.assign(
          new Error("工作区或账号已切换，原轻改回执保留待原账号核验。"),
          { responseParseFailed: true },
        );
      }

      let seen;
      try {
        seen = await api(`/api/v1/articles/${encodeURIComponent(articleId)}/quick-polish/seen`, {
          method: "POST",
          body: { request_key: pendingRequest.key },
        });
      } catch (seenErr) {
        seenErr.responseParseFailed = true;
        throw seenErr;
      }

      if (seen?.ok !== true || seen.object !== "article_quick_polish_seen") {
        throw Object.assign(
          new Error("轻改预览已返回，但送达确认尚未完成，已保留请求编号。"),
          { responseParseFailed: true },
        );
      }

      clearPendingRequest(pendingRequest);

      if (reqSeq !== polishReqSeq || String(state.clDrawerArticle?.id ?? "") !== String(articleId)) {
        return null;
      }

      latestPreview = confirmed;
      const previewHost = byId("geoPolishPreviewHost");
      if (previewHost) {
        internalDomMutating = true;
        try {
          previewHost.innerHTML = renderPreviewHtml(latestPreview, state.clDrawerArticle);
        } finally {
          internalDomMutating = false;
        }
      }
      const banner = byId("geoPolishRecoveryBanner");
      if (banner && typeof banner.remove === "function") banner.remove();

      showPolishStatus("轻改预览已生成（原文章尚未修改），请核对前后得分与正文后选择保存方式。", "success");
      return confirmed;
    } catch (err) {
      const retain = shouldRetainPendingRequest(err);
      if (pendingRequest && claimReady && !retain) {
        clearPendingRequest(pendingRequest);
      }
      if (reqSeq === polishReqSeq && String(state.clDrawerArticle?.id ?? "") === String(articleId)) {
        showPolishStatus(errorMessage(err, "轻改请求未完成，原文章未修改。"), "danger");
      }
      return null;
    } finally {
      polishInFlight = false;
      const btn = byId("geoPolishRunButton");
      if (btn) {
        btn.disabled = !canEditArticle();
        btn.textContent = "轻改（GEO 友好化快改 · 1 次模型调用）";
      }
    }
  }

  async function applyPolishedArticle(mode) {
    const article = state.clDrawerArticle;
    const articleId = Number(article?.id || 0);
    if (!articleId || !latestPreview?.polished) {
      showPolishStatus("当前没有可应用的轻改预览结果。", "danger");
      return null;
    }
    if (!canEditArticle() || applyInFlight || polishInFlight) {
      return null;
    }

    const validMode = mode === "new_draft" ? "new_draft" : "new_version";
    const ownerUserId = currentUserId();
    const ownerTenantId = currentTenantId();
    const reqSeq = ++polishReqSeq;
    applyInFlight = true;

    const verBtn = byId("geoPolishApplyVersionBtn");
    const draftBtn = byId("geoPolishApplyDraftBtn");
    if (verBtn) verBtn.disabled = true;
    if (draftBtn) draftBtn.disabled = true;

    showPolishStatus(
      validMode === "new_draft" ? "正在另存为同项目新草稿（0 模型调用）…" : "正在保存为当前文章新版本（0 模型调用）…",
      "neutral",
    );

    try {
      const polished = latestPreview.polished;
      const res = await api(`/api/v1/articles/${encodeURIComponent(articleId)}/quick-polish/apply`, {
        method: "POST",
        body: {
          mode: validMode,
          title: polished.title,
          body_markdown: polished.body_markdown,
          summary: polished.summary ?? null,
          seo_title: polished.seo_title ?? null,
          seo_description: polished.seo_description ?? null,
        },
      });

      if (
        reqSeq !== polishReqSeq
        || currentUserId() !== ownerUserId
        || currentTenantId() !== ownerTenantId
      ) {
        return null;
      }

      const savedArticle = res?.article;
      const statusSuccessText = validMode === "new_version"
        ? `已保存为新版本 v${savedArticle?.version ?? ""}（状态：${savedArticle?.status || "draft"}，0 次额外模型调用）。`
        : `已另存为同项目新草稿《${savedArticle?.title || polished.title}》（ID #${savedArticle?.id ?? "—"}，状态：draft）。`;

      if (
        validMode === "new_version"
        && savedArticle
        && !isDrawerClosed()
        && String(state.clDrawerArticle?.id ?? "") === String(articleId)
      ) {
        state.clDrawerArticle = savedArticle;
        latestPreview = null;
        applyInFlight = false;

        if (typeof GEO.clOpenDrawer === "function") {
          try {
            await GEO.clOpenDrawer(savedArticle);
          } catch (_) {
            // 抽屉重绘失败不覆盖已落库成功状态
          }
        }

        if (
          currentUserId() === ownerUserId
          && currentTenantId() === ownerTenantId
          && !isDrawerClosed()
          && String(state.clDrawerArticle?.id ?? "") === String(articleId)
        ) {
          const activeSaved = state.clDrawerArticle || savedArticle;
          activeArticleId = String(activeSaved.id);
          renderedSignature = `${activeSaved.id}:${activeSaved.version ?? ""}:${activeSaved.status ?? ""}`;
          renderDrawerPolishSection(activeSaved);
          showPolishStatus(statusSuccessText, "success");
          if (typeof GEO.loadArticleGeoReadiness === "function") {
            void GEO.loadArticleGeoReadiness(activeSaved, "");
          }
        }
      } else {
        showPolishStatus(statusSuccessText, "success");
      }

      if (typeof GEO.loadContentLibrary === "function") {
        void GEO.loadContentLibrary();
      }

      return res;
    } catch (err) {
      if (reqSeq === polishReqSeq) {
        showPolishStatus(errorMessage(err, "保存轻改结果失败，原文章未丢失。"), "danger");
      }
      return null;
    } finally {
      applyInFlight = false;
      const vBtn = byId("geoPolishApplyVersionBtn");
      const dBtn = byId("geoPolishApplyDraftBtn");
      if (vBtn) vBtn.disabled = false;
      if (dBtn) dBtn.disabled = false;
    }
  }

  function hasLoadedRefinerBriefFields() {
    const list = Array.isArray(state.skills) ? state.skills : [];
    return list.some(
      (item) => item?.id === "yao-geo-content-refiner"
        && Array.isArray(item.brief_fields)
        && item.brief_fields.length > 0,
    );
  }

  /**
   * 深改入口：零费用预填跳转 yao-geo-content-refiner（auto_execute=false，绝不自动提交扣费）。
   */
  async function openDeepRefineForCurrentArticle(articleOverride = null) {
    const article = articleOverride || state.clDrawerArticle;
    const articleId = Number(article?.id || 0);
    if (!articleId || !canEditArticle()) return false;

    const prefillDescriptor = {
      skill_id: "yao-geo-content-refiner",
      auto_execute: false,
      article_id: articleId,
      project_id: Number(article?.project_id || state.selectedProject?.id || 0) || null,
      title: String(article?.title || ""),
    };
    state.pendingSkillPrefill = prefillDescriptor;

    if (typeof GEO.clCloseDrawer === "function") {
      GEO.clCloseDrawer();
    }

    if (!hasLoadedRefinerBriefFields() && typeof GEO.loadSkills === "function") {
      try {
        await GEO.loadSkills();
      } catch (_) {
        // 技能目录拉取异常时交由宿主视图提示，绝不静默触发模型调用
      }
    }

    const refinerSkill = (Array.isArray(state.skills) ? state.skills : [])
      .find((item) => item?.id === "yao-geo-content-refiner")
      || { id: "yao-geo-content-refiner", name: "内容优化" };

    if (typeof GEO.selectRecommendedSkill === "function") {
      GEO.selectRecommendedSkill(refinerSkill);
    } else if (typeof GEO.openContentTools === "function") {
      await GEO.openContentTools(null, "yao-geo-content-refiner");
    } else if (typeof GEO.openWorkspaceView === "function") {
      GEO.openWorkspaceView("skill");
    }

    const prefillFields = () => {
      if (typeof document.querySelector !== "function") return;
      const articleInput = document.querySelector('#skillBriefForm [name="article_id"]');
      const titleInput = document.querySelector('#skillBriefForm [name="article_title"]');
      if (articleInput) {
        articleInput.value = String(articleId);
      }
      if (titleInput && !titleInput.value && article?.title) {
        titleInput.value = String(article.title);
      }
    };

    prefillFields();
    setTimeout(prefillFields, 0);

    return prefillDescriptor;
  }

  function syncDrawerPolishSection() {
    if (internalDomMutating) return;

    if (isDrawerLoadingOrClosed()) {
      resetArticlePolishState();
      return;
    }

    const article = state.clDrawerArticle;
    const previewEl = byId("clArticlePreview");
    if (!article || !article.id || !previewEl) {
      if (!article || !article.id) {
        resetArticlePolishState();
      }
      return;
    }

    if (String(article.id) !== activeArticleId) {
      activeArticleId = String(article.id);
      latestPreview = null;
      renderedSignature = "";
    }

    const sig = `${article.id}:${article.version ?? ""}:${article.status ?? ""}`;
    if (sig !== renderedSignature || !byId("clGeoPolishSec")) {
      renderedSignature = sig;
      renderDrawerPolishSection(article);
    }
  }

  function handleDrawerPolishClick(event) {
    const target = event?.target;
    if (!target || typeof target.closest !== "function") return;

    const btn = target.closest("[data-polish-action]");
    if (!btn) return;

    const action = btn.dataset?.polishAction;
    if (action === "run-quick-polish") {
      void runQuickPolishForCurrentArticle();
    } else if (action === "recover-unconfirmed") {
      const depth = String(btn.dataset?.polishDepth || "standard");
      const sel = byId("geoPolishDepthSelect");
      if (sel) sel.value = depth;
      void runQuickPolishForCurrentArticle({ depth });
    } else if (action === "open-deep-refine") {
      void openDeepRefineForCurrentArticle();
    } else if (action === "apply-new-version") {
      void applyPolishedArticle("new_version");
    } else if (action === "apply-new-draft") {
      void applyPolishedArticle("new_draft");
    } else if (action === "discard-preview") {
      latestPreview = null;
      const host = byId("geoPolishPreviewHost");
      if (host) host.innerHTML = "";
      showPolishStatus("已放弃本次轻改预览，原文章未作任何改动。", "neutral");
    }
  }

  const baseOpenDrawer = GEO.clOpenDrawer;
  if (typeof baseOpenDrawer === "function") {
    GEO.clOpenDrawer = async function wrappedGeoPolishOpenDrawer(article) {
      if (String(article?.id ?? "") !== activeArticleId) {
        resetArticlePolishState();
      }
      const res = await baseOpenDrawer.apply(this, arguments);
      syncDrawerPolishSection();
      return res;
    };
  }

  const baseCloseDrawer = GEO.clCloseDrawer;
  if (typeof baseCloseDrawer === "function") {
    GEO.clCloseDrawer = function wrappedGeoPolishCloseDrawer() {
      resetArticlePolishState();
      return baseCloseDrawer.apply(this, arguments);
    };
  }

  if (typeof GEO.registerViewLoader === "function") {
    GEO.registerViewLoader("content-library", () => {
      resetArticlePolishState();
      return Promise.resolve();
    });
  }

  function isIgnoredDrawerMutationTarget(node) {
    let cur = node;
    while (cur) {
      if (
        cur.id === "clGeoPolishSec"
        || cur.id === "clGeoReadinessSec"
        || cur.id === "clGeoPublishMetaSec"
        || cur.id === "clEditorGeoPreviewSec"
      ) {
        return true;
      }
      cur = cur.parentNode || null;
    }
    return false;
  }

  const drawerBody = drawerBodyEl();
  if (drawerBody && typeof drawerBody.addEventListener === "function") {
    drawerBody.addEventListener("click", handleDrawerPolishClick);
    if (typeof MutationObserver === "function") {
      const obs = new MutationObserver((records) => {
        if (Array.isArray(records) && records.length > 0 && records.every((r) => isIgnoredDrawerMutationTarget(r?.target))) {
          return;
        }
        syncDrawerPolishSection();
      });
      obs.observe(drawerBody, { childList: true, subtree: true });
    }
  }

  const closeBtn = elements?.clDrawerClose || byId("clDrawerClose");
  if (closeBtn && typeof closeBtn.addEventListener === "function") {
    closeBtn.addEventListener("click", () => {
      resetArticlePolishState();
    });
  }
  const drawerMask = elements?.clDrawerMask || byId("clDrawerMask");
  if (drawerMask && typeof drawerMask.addEventListener === "function") {
    drawerMask.addEventListener("click", (ev) => {
      if (ev?.target === drawerMask) {
        resetArticlePolishState();
      }
    });
  }

  syncDrawerPolishSection();

  Object.assign(GEO, {
    runQuickPolishForCurrentArticle,
    applyPolishedArticle,
    openDeepRefineForCurrentArticle,
    syncDrawerPolishSection,
    resetArticlePolishState,
  });
})();
