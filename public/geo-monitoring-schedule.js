/* ============================================================================
   GEO-09：预算受控定时周期巡检与异动告警前端模块（public/geo-monitoring-schedule.js）

   红线契约：
   - Webhook 地址仅展示服务端脱敏值（webhook_url_masked），输入框永不回填明文；
   - 所有请求绑定 (tenantId, projectId, requestSeq)，切换项目/工作区时丢弃迟到响应；
   - 熔断状态显式提示原因，必须由人工排查后点击「已排查并重置熔断」才恢复。
   ============================================================================ */
(() => {
  const GEO = window.GEO;
  if (!GEO) return;

  let requestSeq = 0;
  let activeProjectId = 0;
  let busy = false;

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

  function statusLabel(schedule) {
    if (!schedule) return "默认关闭";
    if (schedule.status === "circuit_broken") return "已熔断暂停";
    if (schedule.enabled && schedule.status === "active") {
      return schedule.cadence === "biweekly" ? "运行中 · 双周" : "运行中 · 每周";
    }
    return "已暂停 / 手动";
  }

  function renderScheduleState(payload) {
    const schedule = payload?.schedule || {};
    const budget = payload?.budget_summary || {};
    const alerts = Array.isArray(payload?.alerts) ? payload.alerts : [];
    const questionSets = Array.isArray(payload?.question_sets) ? payload.question_sets : [];
    const unread = Number(payload?.unacknowledged_alerts_count || 0);

    const statusBadge = byId("msStatusBadge");
    if (statusBadge) statusBadge.textContent = statusLabel(schedule);

    const unreadBadge = byId("msUnreadBadge");
    if (unreadBadge) unreadBadge.textContent = `${unread} 条未处理告警`;

    const breakerBanner = byId("msCircuitBreakerBanner");
    const resetBreakerBtn = byId("msResetBreakerButton");
    const isBroken = schedule.status === "circuit_broken";
    if (breakerBanner) {
      breakerBanner.hidden = !isBroken;
      breakerBanner.textContent = isBroken
        ? `熔断已触发：${schedule.circuit_broken_reason || "存在未决未知监测尝试，已停止自动采样（绝不自动重发）。"}`
        : "";
    }
    if (resetBreakerBtn) resetBreakerBtn.hidden = !isBroken;

    const budgetLine = byId("msBudgetSummaryLine");
    if (budgetLine) {
      const used = Number(budget.used_today ?? 0);
      const max = Number(budget.daily_max_calls ?? 0);
      const unknown = Number(payload?.unresolved_unknown_runs_count ?? 0);
      const nextText = schedule.next_run_at ? ` · 下次预计 ${schedule.next_run_at}` : "";
      const webhookText = schedule.has_webhook && schedule.webhook_url_masked
        ? ` · 已配置脱敏 Webhook：${schedule.webhook_url_masked}`
        : " · 未配置外部 Webhook";
      budgetLine.textContent = `今日工作区监测预算：已用 ${used} / ${max} 次 · 本项目未决未知尝试：${unknown} 条${nextText}${webhookText}`;
    }

    const setVal = (id, val) => {
      const el = byId(id);
      if (el) el.value = String(val ?? "");
    };
    setVal("msEnabledSelect", schedule.enabled ? "1" : "0");
    setVal("msCadenceSelect", schedule.cadence || "weekly");
    setVal("msRunVisibilitySelect", schedule.run_visibility_sampling ? "1" : "0");
    setVal("msMaxCallsInput", schedule.max_calls_per_run ?? 30);
    setVal("msUnknownThresholdInput", schedule.circuit_breaker_unknown_threshold ?? 2);
    setVal("msRunPubChecksSelect", schedule.run_publication_drift_checks !== false ? "1" : "0");
    setVal("msMentionDropInput", schedule.mention_drop_threshold_pct ?? 15);
    setVal("msWebhookChannelSelect", schedule.webhook_channel || "");

    // 安全红线：绝不回填明文 Webhook URL，只通过 placeholder 提示已脱敏保存状态。
    const webhookInput = byId("msWebhookUrlInput");
    if (webhookInput) {
      webhookInput.value = "";
      webhookInput.placeholder = schedule.has_webhook && schedule.webhook_url_masked
        ? `已加密保存（${schedule.webhook_url_masked}）；留空保持不变`
        : "输入 https:// 机器人 Webhook 地址（加密保存）";
    }
    const clearWebhookBtn = byId("msClearWebhookButton");
    if (clearWebhookBtn) clearWebhookBtn.hidden = !schedule.has_webhook;

    const qsSelect = byId("msQuestionSetSelect");
    if (qsSelect) {
      const currentQsId = schedule.question_set_id ? String(schedule.question_set_id) : "";
      qsSelect.innerHTML = `<option value="">暂不绑定固定问集</option>${questionSets.map((qs) => (
        `<option value="${esc(qs.id)}">${esc(qs.name)}${qs.has_version ? "" : "（暂无版本）"}</option>`
      )).join("")}`;
      qsSelect.value = currentQsId;
    }

    const alertsList = byId("msAlertsList");
    if (alertsList) {
      if (alerts.length === 0) {
        alertsList.innerHTML = `<p class="hint">当前暂无异动告警（无异动时巡检保持静默）。</p>`;
      } else {
        alertsList.innerHTML = alerts.map((a) => {
          const acked = Boolean(a.acknowledged_at);
          const whLabel = a.webhook_status === "sent"
            ? "Webhook 已推送"
            : a.webhook_status === "blocked"
              ? "Webhook 被安全策略拦截"
              : a.webhook_status === "failed"
                ? `Webhook 失败：${a.webhook_error || "网络异常"}`
                : "仅站内告警";
          return `
            <article class="rm-card" data-ms-alert-id="${esc(a.id)}">
              <div class="rm-card-head">
                <strong>${esc(a.title)}</strong>
                <span class="md-badge ${acked ? "md-badge--neutral" : "md-badge--primary"}">${acked ? "已确认" : esc(a.severity || "medium")}</span>
              </div>
              <p class="hint">${esc(a.summary)}</p>
              <p class="hint">${esc(a.detected_at || "")} · ${esc(whLabel)}</p>
              ${acked ? "" : `<div class="work-resume-links"><button class="md-btn md-btn--secondary md-btn--sm" type="button" data-ms-ack-alert="${esc(a.id)}">标记已处理</button></div>`}
            </article>
          `;
        }).join("");
      }
    }
  }

  async function loadMonitoringSchedule() {
    const { tenantId, projectId } = currentIdentity();
    const statusMsg = byId("msStatusMessage");
    if (!projectId) {
      activeProjectId = 0;
      const list = byId("msAlertsList");
      if (list) list.innerHTML = "";
      setStatus(statusMsg, "请选择一个项目以查看定时周期巡检策略。", "neutral");
      return null;
    }

    const seq = ++requestSeq;
    activeProjectId = projectId;
    setStatus(statusMsg, "正在读取定时巡检策略与异动告警...", "neutral");

    try {
      const payload = await GEO.api(`/api/v1/projects/${projectId}/monitoring-schedule`);
      const now = currentIdentity();
      if (seq !== requestSeq || now.tenantId !== tenantId || now.projectId !== projectId) {
        return null;
      }
      renderScheduleState(payload);
      setStatus(statusMsg, "", "neutral");
      return payload;
    } catch (error) {
      const now = currentIdentity();
      if (seq !== requestSeq || now.tenantId !== tenantId || now.projectId !== projectId) {
        return null;
      }
      setStatus(statusMsg, error?.message || "读取定时巡检策略失败。", "danger");
      return null;
    }
  }

  async function saveMonitoringSchedule(extraFlags = {}) {
    if (busy) return false;
    const { tenantId, projectId } = currentIdentity();
    if (!projectId) return false;
    const statusMsg = byId("msStatusMessage");
    busy = true;
    setStatus(statusMsg, "正在保存定时巡检策略...", "neutral");

    const webhookUrl = String(byId("msWebhookUrlInput")?.value || "").trim();
    const qsVal = String(byId("msQuestionSetSelect")?.value || "").trim();
    const body = {
      enabled: byId("msEnabledSelect")?.value === "1",
      cadence: byId("msCadenceSelect")?.value || "weekly",
      run_visibility_sampling: byId("msRunVisibilitySelect")?.value === "1",
      question_set_id: qsVal ? Number(qsVal) : null,
      max_calls_per_run: Number(byId("msMaxCallsInput")?.value || 30),
      circuit_breaker_unknown_threshold: Number(byId("msUnknownThresholdInput")?.value || 2),
      run_publication_drift_checks: byId("msRunPubChecksSelect")?.value !== "0",
      mention_drop_threshold_pct: Number(byId("msMentionDropInput")?.value || 15),
      webhook_channel: byId("msWebhookChannelSelect")?.value || null,
      ...extraFlags,
    };
    if (webhookUrl && !extraFlags.clear_webhook) {
      body.webhook_url = webhookUrl;
    }

    try {
      await GEO.api(`/api/v1/projects/${projectId}/monitoring-schedule`, {
        method: "PUT",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(body),
      });
      const now = currentIdentity();
      if (now.tenantId !== tenantId || now.projectId !== projectId) return false;
      await loadMonitoringSchedule();
      setStatus(statusMsg, "定时巡检策略已保存。", "success");
      return true;
    } catch (error) {
      setStatus(statusMsg, error?.message || "保存定时巡检策略失败。", "danger");
      return false;
    } finally {
      busy = false;
    }
  }

  async function runMonitoringNow() {
    if (busy) return false;
    const { tenantId, projectId } = currentIdentity();
    if (!projectId) return false;
    const statusMsg = byId("msStatusMessage");
    busy = true;
    setStatus(statusMsg, "正在执行一次受控周期巡检（遵循预算冻结与未知熔断规则）...", "neutral");

    try {
      const resp = await GEO.api(`/api/v1/projects/${projectId}/monitoring-schedule/run-now`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({}),
      });
      const now = currentIdentity();
      if (now.tenantId !== tenantId || now.projectId !== projectId) return false;
      const summary = resp?.data?.summary || {};
      await loadMonitoringSchedule();
      setStatus(
        statusMsg,
        `本次受控巡检完成：入队采样 ${summary.visibility_sampling?.enqueued_runs ?? 0} 条，外链复核 ${summary.publication_drift_checks?.checked_count ?? 0} 条，新增异动告警 ${summary.alerts_created ?? 0} 条。`,
        "success",
      );
      return true;
    } catch (error) {
      setStatus(statusMsg, error?.message || "执行受控巡检失败。", "danger");
      return false;
    } finally {
      busy = false;
    }
  }

  async function acknowledgeAlert(alertId) {
    const { tenantId, projectId } = currentIdentity();
    if (!projectId || !alertId) return false;
    const statusMsg = byId("msStatusMessage");
    try {
      await GEO.api(`/api/v1/projects/${projectId}/monitoring-alerts/${Number(alertId)}/ack`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({}),
      });
      const now = currentIdentity();
      if (now.tenantId !== tenantId || now.projectId !== projectId) return false;
      await loadMonitoringSchedule();
      setStatus(statusMsg, "已标记该异动告警为已处理。", "success");
      return true;
    } catch (error) {
      setStatus(statusMsg, error?.message || "确认告警失败。", "danger");
      return false;
    }
  }

  function bindMonitoringScheduleEvents() {
    const section = byId("projectMonitoringScheduleSection");
    if (!section || section.dataset?.msBound === "1") return;
    if (section.dataset) section.dataset.msBound = "1";

    byId("msReloadButton")?.addEventListener("click", () => {
      void loadMonitoringSchedule();
    });
    byId("msRunNowButton")?.addEventListener("click", () => {
      void runMonitoringNow();
    });
    byId("msConfigForm")?.addEventListener("submit", (event) => {
      event.preventDefault();
      void saveMonitoringSchedule();
    });
    byId("msResetBreakerButton")?.addEventListener("click", () => {
      void saveMonitoringSchedule({ reset_circuit_breaker: true });
    });
    byId("msClearWebhookButton")?.addEventListener("click", () => {
      void saveMonitoringSchedule({ clear_webhook: true });
    });
    section.addEventListener("click", (event) => {
      const ackBtn = event.target?.closest?.("[data-ms-ack-alert]");
      if (ackBtn) {
        void acknowledgeAlert(ackBtn.dataset.msAckAlert);
      }
    });
  }

  if (typeof GEO.registerViewLoader === "function") {
    GEO.registerViewLoader("projects", () => {
      bindMonitoringScheduleEvents();
      return loadMonitoringSchedule();
    });
  }

  Object.assign(GEO, {
    loadProjectMonitoringSchedule: loadMonitoringSchedule,
    saveProjectMonitoringSchedule: saveMonitoringSchedule,
    runProjectMonitoringNow: runMonitoringNow,
    acknowledgeProjectMonitoringAlert: acknowledgeAlert,
  });

  if (typeof document !== "undefined") {
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", bindMonitoringScheduleEvents);
    } else {
      bindMonitoringScheduleEvents();
    }
  }
})();
