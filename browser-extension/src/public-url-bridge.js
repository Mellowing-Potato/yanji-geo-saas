/* Page bridge for PUB-04 public-URL backfill on /manual-publish. */
(() => {
  'use strict';

  const runtime = globalThis.YANJI_RUNTIME;
  if (!runtime || !runtime.sourceUrl(location.href)) return;

  const channel = 'yanji-public-url-backfill';
  const post = (data) => window.postMessage({ channel, ...data }, location.origin);

  window.addEventListener('message', (event) => {
    if (!runtime.sourceUrl(location.href)) return;
    if (event.source !== window || event.origin !== location.origin) return;
    const message = event.data;
    if (!message || message.channel !== channel || !runtime.validRequestId(message.requestId)) return;

    if (message.type === 'PROBE') {
      const meta = runtime.instanceMeta();
      post({
        type: 'PROBE_RESULT',
        requestId: message.requestId,
        platform: 'public_url_backfill',
        version: meta.version,
        instanceOrigin: meta.instanceOrigin,
        instanceId: meta.instanceId,
        draftOnly: true,
      });
      return;
    }

    if (message.type === 'SCAN_PUBLIC_URLS') {
      chrome.runtime.sendMessage({
        type: 'YANJI_SCAN_PUBLIC_URLS',
        platform: message.platform,
      }).then((res) => {
        post({
          type: 'SCAN_RESULT',
          requestId: message.requestId,
          ok: !!res?.ok,
          code: res?.code || null,
          candidates: Array.isArray(res?.candidates) ? res.candidates : [],
          helperVersion: res?.helperVersion || runtime.version(),
          instanceOrigin: res?.instanceOrigin || globalThis.YANJI_INSTANCE?.origin || null,
        });
      }).catch(() => {
        post({
          type: 'SCAN_RESULT',
          requestId: message.requestId,
          ok: false,
          code: 'helper_error',
          candidates: [],
        });
      });
    }
  });
})();
