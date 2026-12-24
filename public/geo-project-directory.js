(() => {
  "use strict";

  const GEO = globalThis.GEO;
  if (!GEO) return;

  let directorySettingsSeq = 0;

  function canDeleteProjects() {
    return ["admin", "platform_admin"].includes(GEO.state?.session?.user?.role);
  }

  async function openProjectSettingsById(projectId) {
    const context = GEO.recentProjectStorageKey();
    const seq = ++directorySettingsSeq;
    const messageEl = document.getElementById("projectDirectoryMessage");
    GEO.cancelProjectNavigation?.();
    GEO.setMessage?.(messageEl, "");
    try {
      await GEO.selectProject(projectId);
      if (
        seq !== directorySettingsSeq
        || context !== GEO.recentProjectStorageKey()
        || Number(GEO.state?.selectedProject?.id) !== Number(projectId)
      ) {
        return;
      }
      GEO.openWorkspaceView("projects/settings");
      const heading = document.getElementById("projectSettingsTitle");
      heading?.setAttribute("tabindex", "-1");
      heading?.focus();
    } catch (error) {
      if (seq !== directorySettingsSeq || context !== GEO.recentProjectStorageKey()) return;
      GEO.setMessage?.(messageEl, GEO.validationMessage?.(error) || error?.message || "无法打开该项目设置。", "danger");
    }
  }

  async function deleteProjectFromDirectory(project, button) {
    if (!project?.id || !canDeleteProjects()) return;
    const context = GEO.recentProjectStorageKey();
    const messageEl = document.getElementById("projectDirectoryMessage");
    const name = project.name || "未命名项目";

    await GEO.ensureTrashRetention?.();
    const days = GEO.trashRetentionDays?.() ?? 7;
    const confirmed = await GEO.confirmWorkspaceAction(
      `确定删除项目「${name}」吗？\n\n它会进全局回收站保留 ${days} 天，期内可恢复本地项目、文章、分析报告和自动化任务；已撤回的外站内容需要重新发布。超过保留期后无法恢复。`,
    );
    if (!confirmed || context !== GEO.recentProjectStorageKey()) return;

    await GEO.withBusyButton(button, "删除中...", async () => {
      GEO.setMessage?.(messageEl, `正在删除项目「${name}」...`);
      try {
        await GEO.api(`/api/v1/projects/${project.id}`, { method: "DELETE" });
        if (context !== GEO.recentProjectStorageKey()) return;

        const state = GEO.state;
        const wasSelected = Number(state.selectedProject?.id) === Number(project.id);
        state.projects = (state.projects || []).filter((item) => Number(item.id) !== Number(project.id));
        const trashNote = `已把项目「${name}」放进全局回收站，${GEO.trashRetentionDays?.() ?? days} 天内可以恢复。`;

        if (wasSelected) {
          state.selectedProject = null;
          state.selectedAnalysisId = null;
          state.selectedExecutionId = null;
          state.selectedArticleId = null;
          state.analyses = [];
          state.skillExecutions = [];
          state.articles = [];
          GEO.forgetRememberedProject?.();

          const nextProjectId = state.projects[0]?.id;
          await GEO.loadProjects(nextProjectId);
          if (context !== GEO.recentProjectStorageKey()) return;

          if (state.selectedProject) {
            GEO.openWorkspaceView("projects/list");
            GEO.setMessage?.(messageEl, trashNote, "success");
          } else {
            GEO.setMessage?.(GEO.elements?.createProjectMessage, `${trashNote}也可以创建新的项目。`, "success");
          }
        } else {
          GEO.renderProjects?.();
          GEO.setMessage?.(messageEl, trashNote, "success");
        }

        await GEO.loadProjectTrash?.();
      } catch (error) {
        if (context !== GEO.recentProjectStorageKey()) return;
        GEO.setMessage?.(messageEl, GEO.validationMessage?.(error) || "删除项目失败。", "danger");
      }
    });
  }

  function syncProjectTargetLabels(project) {
    const displayName = project ? (project.name || "未命名项目") : "";
    const settingsName = document.getElementById("projectSettingsName");
    const deleteTarget = document.getElementById("deleteProjectTarget");
    const deleteBtn = GEO.elements?.deleteProjectButton || document.getElementById("deleteProjectButton");
    if (settingsName) settingsName.textContent = project ? `当前正在设置项目：${displayName}` : "";
    if (deleteTarget) deleteTarget.textContent = project ? `当前操作对象：${displayName}` : "";
    if (deleteBtn) deleteBtn.textContent = project ? `将「${displayName}」移入回收站` : "删除项目";
  }

  function wrapDirectoryProjectCard(project, choiceButton) {
    const card = document.createElement("div");
    card.className = "project-directory-card";
    card.dataset.projectId = String(project.id);
    const selected = Number(GEO.state?.selectedProject?.id) === Number(project.id);
    card.dataset.selected = String(selected);

    const actions = document.createElement("div");
    actions.className = "project-directory-actions";

    const name = project.name || "未命名项目";
    const settingsBtn = document.createElement("button");
    settingsBtn.type = "button";
    settingsBtn.className = "md-btn md-btn--secondary md-btn--sm";
    settingsBtn.dataset.dirAction = "settings";
    settingsBtn.textContent = "设置";
    settingsBtn.setAttribute("aria-label", `打开项目「${name}」设置`);
    settingsBtn.addEventListener("click", () => openProjectSettingsById(project.id));
    actions.appendChild(settingsBtn);

    if (canDeleteProjects()) {
      const deleteBtn = document.createElement("button");
      deleteBtn.type = "button";
      deleteBtn.className = "md-btn md-btn--danger md-btn--sm";
      deleteBtn.dataset.dirAction = "delete";
      deleteBtn.textContent = "删除";
      deleteBtn.setAttribute("aria-label", `删除项目「${name}」`);
      deleteBtn.addEventListener("click", () => deleteProjectFromDirectory(project, deleteBtn));
      actions.appendChild(deleteBtn);
    }

    card.appendChild(choiceButton);
    card.appendChild(actions);
    return card;
  }

  globalThis.addEventListener?.("hashchange", () => {
    if (globalThis.location?.hash !== "#projects/list") {
      GEO.setMessage?.(document.getElementById("projectDirectoryMessage"), "");
    }
  });

  Object.assign(GEO, {
    canDeleteProjects,
    syncProjectTargetLabels,
    openProjectSettingsById,
    deleteProjectFromDirectory,
    wrapDirectoryProjectCard,
  });
})();
