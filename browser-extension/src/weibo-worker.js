(() => {
  'use strict';

  const editorUrl = (value) => {
    try {
      const u = new URL(value);
      return u.origin === 'https://card.weibo.com' && u.pathname === '/article/v5/editor';
    } catch { return false; }
  };
  const numeric = (value) => typeof value === 'string' && /^\d{1,24}$/.test(value);

  globalThis.YANJI_ADAPTERS.registerWorker({
    platform: 'weibo',
    jobPrefix: 'weibo-draft-job',
    startType: 'YANJI_WEIBO_START',
    readyType: 'YANJI_WEIBO_READY',
    resultRuntimeType: 'YANJI_WEIBO_RESULT',
    errorCode: 'helper_error',
    validEditorUrl: editorUrl,
    validatePayload(p) {
      return !!p && Number.isSafeInteger(p.deliveryId)
        && /^[a-f0-9-]{36}$/.test(p.token || '')
        && /^\d{4,24}$/.test(p.uid || '')
        && typeof p.title === 'string' && !!p.title.trim() && p.title.length <= 32
        && typeof p.html === 'string' && !!p.html.trim() && p.html.length <= 300000
        && ['create', 'verify'].includes(p.mode) && (p.mode !== 'verify' || numeric(p.draftId))
        && Number.isSafeInteger(p.expiresAt) && p.expiresAt > Date.now() && p.expiresAt <= Date.now() + 660000;
    },
    checkDuplicate(existing, payload) {
      return existing?.payload?.deliveryId === payload.deliveryId;
    },
    editorUrlFor(p) {
      return 'https://card.weibo.com/article/v5/editor#/draft' + (p.draftId ? '/' + p.draftId : '');
    },
    expiresAtFor(p) {
      return p.expiresAt;
    },
    initialPhase(p) {
      return p.mode === 'verify' ? 'verifying' : 'prepared';
    },
    canDeliver(job) {
      // A reload during a write never repeats it. Only a saved draft ID can be read back.
      return ['prepared', 'verifying'].includes(job.phase);
    },
    async deliverJob({ tabId, job }) {
      try {
        await chrome.tabs.sendMessage(tabId, { type: 'YANJI_WEIBO_RUN', payload: job.payload });
      } catch {
        /* The content script announces READY once the editor loads. */
      }
    },
    onTargetTabClosed(job) {
      return { ok: false, saved: false, code: 'editor_closed', draftId: job.payload.draftId, imagePolicy: 'transfer' };
    },
    extraMessages: {
      async YANJI_WEIBO_PROGRESS(message, sender, ctx) {
        if (!sender.tab?.id || !editorUrl(sender.url)) return { ok: false };
        const job = await ctx.readJob(sender.tab.id);
        if (!job || !ctx.runtime.owns(job) || job.expiresAt <= Date.now()) return { ok: false };
        const d = message.data || {};
        if (!['creating', 'created', 'saving', 'verifying', 'saved', 'error'].includes(d.stage)) return { ok: false };
        if (d.stage === 'created' && !numeric(d.draft_id)) return { ok: false };
        if (d.stage !== 'error' && d.uid !== job.payload.uid) return { ok: false };
        if (!['creating', 'created', 'error'].includes(d.stage) && d.draft_id !== job.payload.draftId) return { ok: false };
        // Keep a returned ID locally even if the source page disappears before its ACK.
        if (d.stage === 'created') {
          job.payload.draftId = d.draft_id;
          job.phase = 'created';
          await ctx.saveJob(sender.tab.id, job);
        }
        const result = await ctx.runtime.sendSource(job, {
          type: 'YANJI_WEIBO_STAGE',
          requestId: job.requestId,
          data: { ...d, delivery_id: job.payload.deliveryId, token: job.payload.token },
        });
        if (!result?.ok) return { ok: false };
        job.phase = d.stage;
        if (d.stage === 'verifying') {
          job.payload.mode = 'verify';
          job.payload.remote_images = d.images;
        }
        await ctx.saveJob(sender.tab.id, job);
        return { ok: true };
      },
      async YANJI_WEIBO_FINISH(message, sender, ctx) {
        if (!sender.tab?.id || !editorUrl(sender.url)) return { ok: false };
        const job = await ctx.readJob(sender.tab.id);
        if (!job || !ctx.runtime.owns(job)) return { ok: false };
        const ok = job.phase === 'saved' && message.result?.ok === true;
        await ctx.sendReceipt(job, {
          ok,
          saved: ok,
          code: ok ? 'draft_saved' : message.result?.code || 'helper_error',
          draftId: job.payload.draftId,
          imagePolicy: 'transfer',
        });
        await ctx.removeJob(sender.tab.id);
        return { ok: true };
      },
      async YANJI_WEIBO_REOPEN(_message, sender, ctx) {
        if (!sender.tab?.id || !editorUrl(sender.url)) return { ok: false };
        const job = await ctx.readJob(sender.tab.id);
        if (!ctx.runtime.owns(job) || !await ctx.runtime.sourceAlive(job) || job?.phase !== 'verifying' || !numeric(job.payload.draftId)) {
          return { ok: false };
        }
        // One full navigation avoids a hash-only SPA transition racing reload()
        // and restoring the editor's previously selected draft.
        await chrome.tabs.update(sender.tab.id, {
          url: 'https://card.weibo.com/article/v5/editor?yanjiDraftCheck='
            + job.payload.draftId + '#/draft/' + job.payload.draftId,
        });
        return { ok: true };
      },
    },
  });
})();
