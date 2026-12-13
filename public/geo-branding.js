/* ============================================================================
   GEO 工作台 · 自定义品牌标识（geo-branding.js）

   支持实例级（登录页 + 默认工作台）与工作区级（租户隔离覆盖）Logo 与品牌名称：
     - 图片仅允许 PNG / WebP / JPG（前端预校验 + 服务端魔数/尺寸强校验，拒绝 SVG）；
     - 响应按请求序号 + 当前会话工作区身份双核对，防止切工作区后迟到响应覆盖；
     - 工作区私有 Logo 经受保护 API 拉取并转为 ObjectURL，切换/卸载自动回收；
     - 顶栏「换 Logo」快捷入口直达设置面板，不修改只读程序包目录。
   ============================================================================ */
(() => {
  const GEO = window.GEO;
  if (!GEO) {
    console.error('[geo-branding] window.GEO 未就绪：请确认本文件在 geo-entry.js 之后加载');
    return;
  }

  const { api, authHeaders, setMessage, validationMessage, withBusyButton, state } = GEO;
  const brandEl = (id) => document.getElementById(id);

  const ALLOWED_MIMES = ['image/png', 'image/jpeg', 'image/webp'];
  const ALLOWED_EXT_RE = /\.(png|jpe?g|webp)$/i;
  const MAX_LOGO_BYTES = 2 * 1024 * 1024;
  const MAX_BRAND_NAME_LENGTH = 40;

  let brandingData = null;
  let activeScope = 'workspace';
  let loadRequestId = 0;
  let workspaceBlobUrl = null;
  let previewBlobUrl = null;
  let pendingLogoFile = null;
  let initializedSession = false;

  function sessionOwnerKey() {
    const tenantId = state?.session?.tenant?.id;
    const userId = state?.session?.user?.id;
    if (!tenantId && !userId) return '';
    return `${tenantId || ''}:${userId || ''}`;
  }

  function revokeUrl(url) {
    if (url && typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
      try {
        URL.revokeObjectURL(url);
      } catch {
        // 忽略回收异常
      }
    }
  }

  function clearPreviewBlob() {
    if (previewBlobUrl) {
      revokeUrl(previewBlobUrl);
      previewBlobUrl = null;
    }
  }

  function clearWorkspaceBlob() {
    if (workspaceBlobUrl) {
      revokeUrl(workspaceBlobUrl);
      workspaceBlobUrl = null;
    }
  }

  function canManageWorkspace() {
    return Boolean(brandingData?.permissions?.can_manage_workspace);
  }

  function canManageInstance() {
    return Boolean(brandingData?.permissions?.can_manage_instance);
  }

  function canManageCurrentScope() {
    return activeScope === 'instance' ? canManageInstance() : canManageWorkspace();
  }

  function chooseInitialScope(data) {
    if (data?.permissions?.can_manage_instance) {
      // 如果当前工作区已有独立覆盖且实例没设，优先落在 workspace；否则本机/超管默认落在 instance（连登录页一起换）。
      if (data?.workspace?.has_custom_logo || data?.workspace?.brand_name) {
        return 'workspace';
      }
      return 'instance';
    }
    return 'workspace';
  }

  function validateSelectedFile(file) {
    if (!file) return { ok: true };
    const mime = String(file.type || '').toLowerCase();
    const name = String(file.name || '');
    if (mime === 'image/svg+xml' || /\.svg$/i.test(name)) {
      return { ok: false, message: '不支持 SVG 文件，请上传 PNG、WebP 或 JPG 图片。' };
    }
    const mimeOk = mime ? ALLOWED_MIMES.includes(mime) : ALLOWED_EXT_RE.test(name);
    if (!mimeOk) {
      return { ok: false, message: '仅支持 PNG、WebP 或 JPG 图片，不支持其他文件格式。' };
    }
    if (typeof file.size === 'number' && file.size <= 0) {
      return { ok: false, message: '所选图片文件为空，请重新选择。' };
    }
    const maxBytes = Number(brandingData?.limits?.max_logo_bytes) || MAX_LOGO_BYTES;
    if (typeof file.size === 'number' && file.size > maxBytes) {
      return { ok: false, message: 'Logo 图片不能超过 2 MB，请压缩后再试。' };
    }
    return { ok: true };
  }

  function updateDocumentBrandText(brandName) {
    const clean = String(brandName || '').trim() || '言及';
    if (document.documentElement) {
      document.documentElement.dataset.brandName = clean;
    }
    if (typeof document.title === 'string' && document.title.includes('·')) {
      const prefix = document.title.split('·')[0].trim();
      document.title = `${prefix} · ${clean}`;
    } else if (typeof document.title === 'string' && document.title !== '') {
      document.title = `工作台 · ${clean}`;
    }
    document.querySelectorAll?.('[data-brand-name-text]')?.forEach((node) => {
      node.textContent = clean;
    });
  }

  function applyLogoNodes(src, brandName, isCustom) {
    const cleanName = String(brandName || '').trim() || '言及';
    document.querySelectorAll?.('img[data-brand-logo="true"]')?.forEach((img) => {
      const targetSrc = isCustom
        ? src
        : (img.dataset?.brandDefaultSrc || brandingData?.defaults?.compact_logo_url || '/brand/yanji/v1/yanji-compact.svg');
      img.src = targetSrc;
      img.alt = cleanName;
      if (isCustom) {
        img.classList?.add('yanji-logo--custom');
        img.removeAttribute?.('width');
        img.removeAttribute?.('height');
      } else {
        img.classList?.remove('yanji-logo--custom');
      }
    });
  }

  async function resolveWorkspaceLogoBlobUrl(logoUrl, requestId, ownerKey) {
    if (typeof fetch !== 'function' || typeof URL === 'undefined' || typeof URL.createObjectURL !== 'function') {
      throw new Error('当前浏览器环境不支持私有图片预览接口。');
    }
    const headers = typeof authHeaders === 'function' ? authHeaders({ Accept: 'image/*' }) : { Accept: 'image/*' };
    const response = await fetch(logoUrl, { credentials: 'include', cache: 'no-store', headers });
    if (requestId !== loadRequestId || (ownerKey && ownerKey !== sessionOwnerKey())) {
      return null;
    }
    if (!response.ok) {
      throw new Error('工作区自定义 Logo 读取失败。');
    }
    const blob = await response.blob();
    if (requestId !== loadRequestId || (ownerKey && ownerKey !== sessionOwnerKey())) {
      return null;
    }
    clearWorkspaceBlob();
    workspaceBlobUrl = URL.createObjectURL(blob);
    return workspaceBlobUrl;
  }

  async function applyEffectiveBranding(data, requestId, ownerKey) {
    const effective = data?.effective || {};
    const defaults = data?.defaults || {};
    const brandName = effective.brand_name || defaults.brand_name || '言及';

    updateDocumentBrandText(brandName);

    if (effective.logo_source === 'workspace' && effective.logo_url) {
      const blobUrl = await resolveWorkspaceLogoBlobUrl(effective.logo_url, requestId, ownerKey);
      if (blobUrl) {
        applyLogoNodes(blobUrl, brandName, true);
      }
    } else if (effective.logo_source === 'instance' && effective.logo_url) {
      clearWorkspaceBlob();
      applyLogoNodes(effective.logo_url, brandName, true);
    } else {
      clearWorkspaceBlob();
      applyLogoNodes(defaults.compact_logo_url || '/brand/yanji/v1/yanji-compact.svg', brandName, false);
    }
  }

  function renderPreview(data) {
    const previewImg = brandEl('brandPreviewImg');
    const previewTitle = brandEl('brandPreviewTitle');
    const previewSource = brandEl('brandEffectiveSource');
    const previewCaption = brandEl('brandPreviewCaption');
    const nameInput = brandEl('brandNameInput');

    const effective = data?.effective || {};
    const defaults = data?.defaults || {};
    const scopeState = activeScope === 'instance' ? (data?.instance || {}) : (data?.workspace || {});

    const typedName = String(nameInput?.value || '').trim();
    const displayName = typedName || effective.brand_name || defaults.brand_name || '言及';

    if (previewTitle) previewTitle.textContent = displayName;

    if (previewSource) {
      if (effective.logo_source === 'workspace' || data?.workspace?.brand_name) {
        previewSource.textContent = '工作区自定义';
        previewSource.className = 'md-badge md-badge--success';
      } else if (effective.logo_source === 'instance' || data?.instance?.brand_name) {
        previewSource.textContent = '实例自定义';
        previewSource.className = 'md-badge md-badge--success';
      } else {
        previewSource.textContent = '默认标识';
        previewSource.className = 'md-badge md-badge--neutral';
      }
    }

    if (previewImg) {
      if (previewBlobUrl) {
        previewImg.src = previewBlobUrl;
      } else if (activeScope === 'workspace' && data?.workspace?.has_custom_logo && workspaceBlobUrl) {
        previewImg.src = workspaceBlobUrl;
      } else if (activeScope === 'instance' && data?.instance?.has_custom_logo && data.instance.logo_url) {
        previewImg.src = data.instance.logo_url;
      } else if (effective.logo_source === 'workspace' && workspaceBlobUrl) {
        previewImg.src = workspaceBlobUrl;
      } else if (effective.logo_source === 'instance' && effective.logo_url) {
        previewImg.src = effective.logo_url;
      } else {
        previewImg.src = defaults.compact_logo_url || '/brand/yanji/v1/yanji-compact.svg';
      }
      previewImg.alt = `${displayName} Logo 预览`;
    }

    if (previewCaption) {
      if (pendingLogoFile) {
        previewCaption.textContent = `待保存新图片：${pendingLogoFile.name}（点击「保存品牌标识」后生效）`;
      } else if (scopeState.has_custom_logo || scopeState.brand_name) {
        previewCaption.textContent = activeScope === 'instance'
          ? '当前范围：整个实例（登录页、本机启动页与默认工作台同步生效）'
          : '当前范围：仅当前工作区（覆盖实例默认，与其他工作区隔离）';
      } else {
        previewCaption.textContent = '当前范围使用默认标识；上传 PNG / WebP / JPG 即可实时替换。';
      }
    }
  }

  function syncFormControls() {
    const scopeField = brandEl('brandScopeField');
    const scopeSelect = brandEl('brandScopeSelect');
    const nameInput = brandEl('brandNameInput');
    const logoInput = brandEl('brandLogoInput');
    const saveButton = brandEl('saveBrandSettings');
    const resetButton = brandEl('resetBrandSettings');
    const helpNode = brandEl('brandSettingsHelp');
    const topbarBtn = brandEl('topbarBrandEditButton');

    const manageWorkspace = canManageWorkspace();
    const manageInstance = canManageInstance();
    const canManageAny = manageWorkspace || manageInstance;

    if (topbarBtn) {
      topbarBtn.hidden = !canManageAny;
    }

    if (!manageInstance && activeScope === 'instance') {
      activeScope = 'workspace';
    }

    if (scopeField && scopeSelect) {
      const showScope = manageInstance && manageWorkspace;
      scopeField.hidden = !showScope;
      scopeSelect.disabled = !showScope;
      scopeSelect.value = activeScope;
    }

    const allowed = canManageCurrentScope();
    if (nameInput) {
      nameInput.disabled = !allowed;
      const scopeObj = activeScope === 'instance' ? brandingData?.instance : brandingData?.workspace;
      nameInput.value = scopeObj?.brand_name || '';
    }
    if (logoInput) {
      logoInput.disabled = !allowed;
    }
    if (saveButton) {
      saveButton.disabled = !allowed;
    }
    if (resetButton) {
      const scopeObj = activeScope === 'instance' ? brandingData?.instance : brandingData?.workspace;
      const hasCustomInScope = Boolean(scopeObj?.has_custom_logo || scopeObj?.brand_name);
      resetButton.disabled = !allowed || !hasCustomInScope;
    }
    if (helpNode && brandingData) {
      helpNode.textContent = allowed
        ? '上传 PNG / WebP / JPG（≤ 2 MB）即可替换品牌标识，文件保存在实例数据目录，升级不会丢失。'
        : '当前账号仅可查看当前品牌标识，无法修改。';
    }

    if (brandingData) {
      renderPreview(brandingData);
    }
  }

  async function loadBranding() {
    const requestId = ++loadRequestId;
    const ownerKey = sessionOwnerKey();
    try {
      const body = await api('/api/v1/branding');
      if (requestId !== loadRequestId || (ownerKey && ownerKey !== sessionOwnerKey())) {
        return true;
      }
      const data = body?.data;
      if (!data || typeof data !== 'object') {
        throw new Error('品牌标识配置返回格式无效。');
      }
      const isFirst = brandingData === null;
      brandingData = data;
      if (isFirst) {
        activeScope = chooseInitialScope(data);
      }
      await applyEffectiveBranding(data, requestId, ownerKey);
      if (requestId !== loadRequestId || (ownerKey && ownerKey !== sessionOwnerKey())) {
        return true;
      }
      syncFormControls();
      return true;
    } catch (error) {
      if (requestId !== loadRequestId) return true;
      const msgNode = brandEl('brandSettingsMessage');
      if (msgNode && brandEl('brandSettingsCard')) {
        setMessage(msgNode, '品牌标识暂时无法读取，请刷新后重试。', 'danger');
      }
      const topbarBtn = brandEl('topbarBrandEditButton');
      if (topbarBtn) topbarBtn.hidden = true;
      return false;
    }
  }

  function handleFileChange(event) {
    const input = event?.target || brandEl('brandLogoInput');
    const msgNode = brandEl('brandSettingsMessage');
    const fileHint = brandEl('brandLogoFileHint');
    const file = input?.files?.[0] || null;

    clearPreviewBlob();
    pendingLogoFile = null;

    if (!file) {
      if (fileHint) fileHint.textContent = '建议上传透明底横向图片（如 518×180 或 2 倍高清 PNG）。';
      if (brandingData) renderPreview(brandingData);
      return;
    }

    const check = validateSelectedFile(file);
    if (!check.ok) {
      if (input) input.value = '';
      if (msgNode) setMessage(msgNode, check.message, 'danger');
      if (brandingData) renderPreview(brandingData);
      return;
    }

    pendingLogoFile = file;
    if (msgNode) setMessage(msgNode, '');
    if (fileHint) {
      const kb = Math.max(1, Math.round(file.size / 1024));
      fileHint.textContent = `已选择：${file.name}（${kb} KB），点击「保存品牌标识」生效。`;
    }
    if (typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function') {
      previewBlobUrl = URL.createObjectURL(file);
    }
    if (brandingData) renderPreview(brandingData);
  }

  async function saveBrandSettings(event) {
    event.preventDefault();
    const msgNode = brandEl('brandSettingsMessage');
    const nameInput = brandEl('brandNameInput');
    const logoInput = brandEl('brandLogoInput');
    const saveButton = brandEl('saveBrandSettings');

    if (!canManageCurrentScope()) {
      if (msgNode) setMessage(msgNode, '当前账号不能修改此范围的品牌标识。', 'danger');
      return;
    }

    const rawName = String(nameInput?.value || '').trim();
    if (rawName.length > MAX_BRAND_NAME_LENGTH) {
      if (msgNode) setMessage(msgNode, `品牌名称不能超过 ${MAX_BRAND_NAME_LENGTH} 个字。`, 'danger');
      return;
    }

    if (pendingLogoFile) {
      const check = validateSelectedFile(pendingLogoFile);
      if (!check.ok) {
        if (msgNode) setMessage(msgNode, check.message, 'danger');
        return;
      }
    }

    const scopeObj = activeScope === 'instance' ? brandingData?.instance : brandingData?.workspace;
    const prevName = String(scopeObj?.brand_name || '');
    const nameChanged = rawName !== prevName;

    if (!pendingLogoFile && !nameChanged) {
      if (msgNode) setMessage(msgNode, '请先上传新 Logo 图片或修改品牌名称。', 'warning');
      return;
    }

    const formData = new FormData();
    if (rawName !== '') {
      formData.append('brand_name', rawName);
    } else if (prevName !== '') {
      formData.append('clear_brand_name', '1');
    }
    if (pendingLogoFile) {
      formData.append('logo', pendingLogoFile);
    }

    const endpoint = activeScope === 'instance' ? '/api/v1/platform/branding' : '/api/v1/branding/workspace';
    const requestId = ++loadRequestId;
    const ownerKey = sessionOwnerKey();

    const run = async () => {
      if (msgNode) setMessage(msgNode, '正在保存品牌标识…');
      try {
        const body = await api(endpoint, { method: 'POST', body: formData });
        if (requestId !== loadRequestId || (ownerKey && ownerKey !== sessionOwnerKey())) {
          return;
        }
        const data = body?.data;
        if (!data || typeof data !== 'object') {
          throw new Error('保存响应缺少品牌配置数据。');
        }
        brandingData = data;
        pendingLogoFile = null;
        clearPreviewBlob();
        if (logoInput) logoInput.value = '';
        await applyEffectiveBranding(data, requestId, ownerKey);
        syncFormControls();
        if (msgNode) setMessage(msgNode, body?.message || '品牌标识已保存。', 'success');
        GEO.toast?.(body?.message || '品牌标识已保存。', 'success');
      } catch (error) {
        if (requestId !== loadRequestId) return;
        const text = typeof validationMessage === 'function' ? validationMessage(error) : '';
        if (msgNode) setMessage(msgNode, text || '品牌标识保存失败，请稍后重试。', 'danger');
      }
    };

    if (typeof withBusyButton === 'function' && saveButton) {
      await withBusyButton(saveButton, '保存中…', run);
    } else {
      await run();
    }
  }

  async function resetBrandSettings() {
    const msgNode = brandEl('brandSettingsMessage');
    const logoInput = brandEl('brandLogoInput');
    const resetButton = brandEl('resetBrandSettings');

    if (!canManageCurrentScope()) {
      if (msgNode) setMessage(msgNode, '当前账号不能恢复此范围的品牌标识。', 'danger');
      return;
    }

    const scopeLabel = activeScope === 'instance' ? '整个实例（含登录页）' : '当前工作区';
    if (typeof GEO.confirmWorkspaceAction === 'function') {
      const ok = await GEO.confirmWorkspaceAction(`确定将${scopeLabel}的 Logo 和品牌名称恢复为默认「言及」吗？`);
      if (ok === false) return;
    }

    const endpoint = activeScope === 'instance' ? '/api/v1/platform/branding' : '/api/v1/branding/workspace';
    const requestId = ++loadRequestId;
    const ownerKey = sessionOwnerKey();

    const run = async () => {
      if (msgNode) setMessage(msgNode, '正在恢复默认标识…');
      try {
        const body = await api(endpoint, { method: 'DELETE' });
        if (requestId !== loadRequestId || (ownerKey && ownerKey !== sessionOwnerKey())) {
          return;
        }
        const data = body?.data;
        if (!data || typeof data !== 'object') {
          throw new Error('恢复默认响应缺少品牌配置数据。');
        }
        brandingData = data;
        pendingLogoFile = null;
        clearPreviewBlob();
        if (logoInput) logoInput.value = '';
        await applyEffectiveBranding(data, requestId, ownerKey);
        syncFormControls();
        if (msgNode) setMessage(msgNode, body?.message || '已恢复默认品牌标识。', 'success');
        GEO.toast?.(body?.message || '已恢复默认品牌标识。', 'success');
      } catch (error) {
        if (requestId !== loadRequestId) return;
        const text = typeof validationMessage === 'function' ? validationMessage(error) : '';
        if (msgNode) setMessage(msgNode, text || '恢复默认失败，请稍后重试。', 'danger');
      }
    };

    if (typeof withBusyButton === 'function' && resetButton) {
      await withBusyButton(resetButton, '恢复中…', run);
    } else {
      await run();
    }
  }

  function openBrandSettingsShortcut() {
    if (typeof GEO.setActiveWorkspaceView === 'function') {
      GEO.setActiveWorkspaceView('personal-settings', { updateHash: true });
    } else if (typeof GEO.openWorkspaceView === 'function') {
      GEO.openWorkspaceView('personal-settings');
    } else if (typeof window !== 'undefined' && window.location) {
      window.location.hash = '#personal-settings';
    }
    const card = brandEl('brandSettingsCard');
    card?.scrollIntoView?.({ behavior: 'smooth', block: 'start' });
    brandEl('brandLogoInput')?.focus?.();
  }

  function handleScopeChange() {
    const scopeSelect = brandEl('brandScopeSelect');
    if (!scopeSelect) return;
    activeScope = scopeSelect.value === 'instance' && canManageInstance() ? 'instance' : 'workspace';
    pendingLogoFile = null;
    clearPreviewBlob();
    const logoInput = brandEl('brandLogoInput');
    if (logoInput) logoInput.value = '';
    const msgNode = brandEl('brandSettingsMessage');
    if (msgNode) setMessage(msgNode, '');
    syncFormControls();
  }

  function watchWorkspaceSessionReady() {
    const workspace = brandEl('workspaceState');
    if (!workspace) return;
    const maybeLoad = () => {
      if (workspace.dataset?.sessionReady === 'true' && !initializedSession) {
        initializedSession = true;
        void loadBranding();
      }
    };
    maybeLoad();
    if (typeof MutationObserver === 'function') {
      const observer = new MutationObserver(() => {
        if (workspace.dataset?.sessionReady === 'true') {
          maybeLoad();
        } else {
          initializedSession = false;
        }
      });
      observer.observe(workspace, { attributes: true, attributeFilter: ['data-session-ready'] });
    }
  }

  brandEl('brandScopeSelect')?.addEventListener('change', handleScopeChange);
  brandEl('brandLogoInput')?.addEventListener('change', handleFileChange);
  brandEl('brandNameInput')?.addEventListener('input', () => {
    if (brandingData) renderPreview(brandingData);
  });
  brandEl('brandSettingsForm')?.addEventListener('submit', saveBrandSettings);
  brandEl('resetBrandSettings')?.addEventListener('click', resetBrandSettings);
  brandEl('topbarBrandEditButton')?.addEventListener('click', openBrandSettingsShortcut);

  if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
    window.addEventListener('beforeunload', () => {
      clearWorkspaceBlob();
      clearPreviewBlob();
    });
  }

  GEO.registerViewLoader?.('personal-settings', loadBranding);
  watchWorkspaceSessionReady();

  Object.assign(GEO, { loadBranding, openBrandSettingsShortcut });
})();
