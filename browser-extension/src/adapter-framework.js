/* Shared adapter framework for Yanji browser draft helpers (instance binding, version probe, normalized draft-only receipts). */
(() => {
  'use strict';

  const runtime = globalThis.YANJI_RUNTIME;
  const instance = globalThis.YANJI_INSTANCE;
  const registeredBridges = new Set();
  const registeredWorkers = new Map();
  let sourceProbeInstalled = false;

  function draftReceipt(platform, fields = {}) {
    const meta = runtime.instanceMeta();
    return {
      ...fields,
      platform,
      ok: !!fields.ok,
      code: fields.code || (fields.ok ? 'draft_saved' : 'helper_error'),
      saved: !!fields.saved,
      published: false,
      helperVersion: meta.version,
      instanceOrigin: meta.instanceOrigin,
    };
  }

  function mountBridge(adapter) {
    if (!runtime || !runtime.sourceUrl(location.href)) return null;
    if (registeredBridges.has(adapter.platform)) return null;
    registeredBridges.add(adapter.platform);

    const channel = adapter.channel;
    const pendingStages = new Map();
    const post = (data) => window.postMessage({ channel, ...data }, location.origin);

    window.addEventListener('message', (event) => {
      if (!runtime.sourceUrl(location.href)) return;
      if (event.source !== window || event.origin !== location.origin) return;
      const message = event.data;
      if (!message || message.channel !== channel) return;

      if (adapter.stageRuntimeType && message.type === 'STAGE_ACK') {
        const respond = pendingStages.get(message.stageId);
        if (respond) {
          pendingStages.delete(message.stageId);
          respond({ ok: message.ok === true });
        }
        return;
      }

      if (!runtime.validRequestId(message.requestId)) return;

      if (message.type === 'PROBE') {
        const meta = runtime.instanceMeta();
        post({
          type: 'PROBE_RESULT',
          requestId: message.requestId,
          platform: adapter.platform,
          version: meta.version,
          instanceOrigin: meta.instanceOrigin,
          instanceId: meta.instanceId,
          draftOnly: true,
        });
        return;
      }

      if (message.type !== adapter.startMessageType) return;
      if (typeof adapter.validateStartPayload === 'function' && !adapter.validateStartPayload(message.payload)) return;

      if (adapter.sendAck) {
        post({ type: 'ACK', requestId: message.requestId });
      }

      chrome.runtime.sendMessage({
        type: adapter.workerStartType,
        requestId: message.requestId,
        payload: message.payload,
      }).then((result) => {
        if (result?.ok) return;
        const receipt = draftReceipt(adapter.platform, {
          ok: false,
          saved: false,
          code: result?.code || adapter.errorCode || 'helper_error',
        });
        post({ type: 'RESULT', requestId: message.requestId, ...receipt });
      }).catch(() => {
        const receipt = draftReceipt(adapter.platform, {
          ok: false,
          saved: false,
          code: adapter.errorCode || 'helper_error',
        });
        post({ type: 'RESULT', requestId: message.requestId, ...receipt });
      });
    });

    const installSourceProbe = !sourceProbeInstalled;
    sourceProbeInstalled = true;

    chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
      if (sender.id !== chrome.runtime.id || !runtime.accepts(message)) return false;

      if (installSourceProbe && message?.type === 'YANJI_SOURCE_PROBE') {
        sendResponse({ ok: runtime.sourceUrl(location.href), origin: location.origin });
        return false;
      }

      if (adapter.stageRuntimeType && message?.type === adapter.stageRuntimeType) {
        const stageId = crypto.randomUUID();
        const timer = setTimeout(() => {
          pendingStages.delete(stageId);
          sendResponse({ ok: false });
        }, 20000);
        pendingStages.set(stageId, (result) => {
          clearTimeout(timer);
          sendResponse(result);
        });
        post({ type: 'STAGE', requestId: message.requestId, stageId, data: message.data });
        return true;
      }

      if (message?.type === adapter.resultRuntimeType) {
        const formatted = typeof adapter.formatResult === 'function'
          ? adapter.formatResult(message, (fields) => draftReceipt(adapter.platform, fields))
          : draftReceipt(adapter.platform, message.result || {});
        post({ type: 'RESULT', requestId: message.requestId, ...formatted });
      }
      return false;
    });

    return { platform: adapter.platform, channel };
  }

  function registerWorker(adapter) {
    const prefix = adapter.jobPrefix + ':' + instance.id + ':';
    const activeDeliveries = new Set();

    const jobKey = (tabId) => prefix + tabId;
    const readJob = async (tabId) => (await chrome.storage.session.get(jobKey(tabId)))[jobKey(tabId)];
    const saveJob = async (tabId, job) => chrome.storage.session.set({ [jobKey(tabId)]: job });
    const removeJob = async (tabId) => chrome.storage.session.remove(jobKey(tabId));

    const sendReceipt = async (job, result) => {
      const normalized = draftReceipt(adapter.platform, result || {});
      return runtime.sendSource(job, {
        type: adapter.resultRuntimeType,
        requestId: job.requestId,
        result: normalized,
      });
    };

    async function start(message, sender) {
      if (!sender.tab?.id || !sender.documentId || !runtime.sourceUrl(sender.url)) {
        return { ok: false, code: 'wrong_source' };
      }
      if (!runtime.validRequestId(message.requestId) || !adapter.validatePayload(message.payload)) {
        return { ok: false, code: 'invalid_payload' };
      }
      if (typeof adapter.checkDuplicate === 'function') {
        const all = await chrome.storage.session.get(null);
        const now = Date.now();
        for (const [key, existing] of Object.entries(all)) {
          if (!key.startsWith(prefix)) continue;
          if (!existing?.expiresAt || existing.expiresAt <= now) {
            await chrome.storage.session.remove(key);
          } else if (adapter.checkDuplicate(existing, message.payload)) {
            return { ok: false, code: 'already_running' };
          }
        }
      }
      const tab = await chrome.tabs.create({ url: adapter.editorUrlFor(message.payload) });
      const now = Date.now();
      const job = {
        ...runtime.stamp(sender),
        platform: adapter.platform,
        sourceTabId: sender.tab.id,
        requestId: message.requestId,
        payload: message.payload,
        expiresAt: adapter.expiresAtFor(message.payload, now),
        ...(typeof adapter.initialPhase === 'function' ? { phase: adapter.initialPhase(message.payload) } : {}),
      };
      await saveJob(tab.id, job);
      await deliver(tab.id);
      return { ok: true };
    }

    async function deliver(tabId) {
      if (activeDeliveries.has(tabId)) return;
      const job = await readJob(tabId);
      if (!job || !runtime.owns(job)) return;
      if (!await runtime.sourceAlive(job)) {
        if (adapter.removeWhenSourceGone) await removeJob(tabId);
        return;
      }
      if (!job.expiresAt || Date.now() >= job.expiresAt) {
        if (adapter.notifyOnExpired) {
          await removeJob(tabId);
          await sendReceipt(job, { ok: false, saved: false, code: 'request_expired' });
        }
        return;
      }
      if (typeof adapter.canDeliver === 'function' && !adapter.canDeliver(job)) return;

      activeDeliveries.add(tabId);
      try {
        await adapter.deliverJob({
          tabId,
          job,
          runtime,
          saveJob: (next) => saveJob(tabId, next),
          removeJob: () => removeJob(tabId),
          sendReceipt: (result) => sendReceipt(job, result),
        });
      } finally {
        activeDeliveries.delete(tabId);
      }
    }

    const extraContext = {
      prefix,
      jobKey,
      readJob,
      saveJob,
      removeJob,
      sendReceipt,
      deliver,
      runtime,
    };

    chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
      if (message?.type === adapter.startType) {
        start(message, sender)
          .then(sendResponse)
          .catch(() => sendResponse({ ok: false, code: adapter.errorCode || 'helper_error' }));
        return true;
      }
      if (message?.type === adapter.readyType && sender.tab?.id && adapter.validEditorUrl(sender.url)) {
        deliver(sender.tab.id).catch(() => {});
        return false;
      }
      const extraHandler = adapter.extraMessages && message?.type ? adapter.extraMessages[message.type] : null;
      if (typeof extraHandler === 'function') {
        const result = extraHandler(message, sender, extraContext);
        if (result && typeof result.then === 'function') {
          result
            .then(sendResponse)
            .catch(() => sendResponse({ ok: false, code: adapter.errorCode || 'helper_error' }));
          return true;
        }
      }
      return false;
    });

    chrome.tabs.onRemoved.addListener((tabId) => {
      (async () => {
        const targetJob = await readJob(tabId);
        if (targetJob && runtime.owns(targetJob)) {
          const closedResult = typeof adapter.onTargetTabClosed === 'function'
            ? adapter.onTargetTabClosed(targetJob)
            : { ok: false, saved: false, code: 'editor_closed' };
          await sendReceipt(targetJob, closedResult);
        }
        await removeJob(tabId);
        const all = await chrome.storage.session.get(null);
        const orphanKeys = Object.entries(all)
          .filter(([key, job]) => key.startsWith(prefix) && job?.sourceTabId === tabId)
          .map(([key]) => key);
        if (orphanKeys.length) await chrome.storage.session.remove(orphanKeys);
      })().catch(() => {});
    });

    const controller = { platform: adapter.platform, prefix, deliver, start };
    registeredWorkers.set(adapter.platform, controller);
    return controller;
  }

  globalThis.YANJI_ADAPTERS = Object.freeze({
    draftReceipt,
    mountBridge,
    registerWorker,
    registeredPlatforms: () => [...registeredWorkers.keys()],
  });
})();
