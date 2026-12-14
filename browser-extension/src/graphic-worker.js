/* Service-worker adapters for the 5 first-batch graphic channels (PUB-02) on shared YANJI_ADAPTERS. */
(() => {
  'use strict';

  const registry = globalThis.YANJI_GRAPHIC_PLATFORMS;
  if (!registry || !globalThis.YANJI_ADAPTERS) return;

  for (const spec of Object.values(registry.PLATFORMS)) {
    const keyUpper = spec.key.toUpperCase();
    const progressType = 'YANJI_GRAPHIC_PROGRESS_' + keyUpper;
    const finishType = 'YANJI_GRAPHIC_FINISH_' + keyUpper;
    const stageType = 'YANJI_GRAPHIC_STAGE_' + keyUpper;

    globalThis.YANJI_ADAPTERS.registerWorker({
      platform: spec.key,
      jobPrefix: spec.key + '-draft-job',
      startType: 'YANJI_GRAPHIC_START_' + keyUpper,
      readyType: 'YANJI_GRAPHIC_READY_' + keyUpper,
      resultRuntimeType: 'YANJI_GRAPHIC_RESULT_' + keyUpper,
      errorCode: 'helper_error',
      removeWhenSourceGone: true,
      notifyOnExpired: true,
      validEditorUrl: spec.isEditorUrl,
      validatePayload(p) {
        if (!p || p.platform !== spec.key
          || !Number.isSafeInteger(p.deliveryId) || p.deliveryId <= 0
          || !/^[a-f0-9-]{36}$/.test(p.token || '')
          || typeof p.accountName !== 'string' || !p.accountName.trim()
          || !/^[a-f0-9]{64}$/.test(p.textHash || '')
          || !Number.isInteger(p.imageCount) || p.imageCount < 0 || p.imageCount > 20
          || !Number.isSafeInteger(p.expiresAt) || p.expiresAt <= Date.now() || p.expiresAt > Date.now() + 660000) {
          return false;
        }
        const requiresTitle = spec.requiresTitle !== false;
        if (requiresTitle && (typeof p.title !== 'string' || !p.title.trim() || p.title.length > spec.titleLimit)) {
          return false;
        }
        const mode = spec.mode || 'rich_html';
        if (mode === 'rich_html') {
          if (typeof p.html !== 'string' || !p.html.trim() || p.html.length > 300000) return false;
        } else if (mode === 'markdown') {
          if (typeof p.markdown !== 'string' || !p.markdown.trim() || p.markdown.length > 300000) return false;
        } else {
          if (typeof p.plainText !== 'string' || !p.plainText.trim() || p.plainText.length > 60000) return false;
        }
        if (spec.editorUrl === null && !spec.isEditorUrl(p.editorUrl)) {
          return false;
        }
        return true;
      },
      checkDuplicate(existing, payload) {
        return existing?.payload?.deliveryId === payload.deliveryId;
      },
      editorUrlFor(p) {
        return spec.editorUrl || p.editorUrl;
      },
      expiresAtFor(p) {
        return p.expiresAt;
      },
      initialPhase() {
        return 'prepared';
      },
      canDeliver(job) {
        return job.phase === 'prepared';
      },
      async deliverJob({ tabId, job }) {
        try {
          await chrome.tabs.sendMessage(tabId, {
            type: 'YANJI_GRAPHIC_RUN',
            platform: spec.key,
            payload: job.payload,
          });
        } catch {
          // Editor content script sends READY once mounted.
        }
      },
      onTargetTabClosed() {
        return { ok: false, saved: false, code: 'editor_closed', imagePolicy: 'transfer' };
      },
      extraMessages: {
        async [progressType](message, sender, ctx) {
          if (!sender.tab?.id || !spec.isEditorUrl(sender.url)) return { ok: false };
          const job = await ctx.readJob(sender.tab.id);
          if (!job || !ctx.runtime.owns(job) || job.expiresAt <= Date.now()) return { ok: false };
          const d = message.data || {};
          if (!['filling', 'saving', 'saved', 'error'].includes(d.stage)) return { ok: false };
          const result = await ctx.runtime.sendSource(job, {
            type: stageType,
            requestId: job.requestId,
            data: { ...d, delivery_id: job.payload.deliveryId, token: job.payload.token },
          });
          if (!result?.ok) return { ok: false };
          job.phase = d.stage;
          await ctx.saveJob(sender.tab.id, job);
          return { ok: true };
        },
        async [finishType](message, sender, ctx) {
          if (!sender.tab?.id || !spec.isEditorUrl(sender.url)) return { ok: false };
          const job = await ctx.readJob(sender.tab.id);
          if (!job || !ctx.runtime.owns(job)) return { ok: false };
          const ok = job.phase === 'saved' && message.result?.ok === true && message.result?.published === false;
          await ctx.sendReceipt(job, {
            ok,
            saved: ok,
            code: ok ? 'draft_saved' : (message.result?.code || 'helper_error'),
            draftLabel: typeof message.result?.draftLabel === 'string' ? message.result.draftLabel : null,
            imagePolicy: 'transfer',
          });
          await ctx.removeJob(sender.tab.id);
          return { ok: true };
        },
      },
    });
  }
})();
