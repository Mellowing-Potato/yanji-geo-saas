/* Service-worker coordinator for PUB-04 user-confirmed public-URL backfill.
 * Keeps no broad "tabs" permission: only tracks tabs that explicitly announced a verified public article page. */
(() => {
  'use strict';

  const runtime = globalThis.YANJI_RUNTIME;
  const rules = globalThis.YANJI_PUBLIC_URL_RULES;
  const instance = globalThis.YANJI_INSTANCE;
  if (!runtime || !rules || !instance) return;

  const prefix = 'public-url-tab:' + instance.id + ':';

  async function recordPublicTab(message, sender) {
    if (!sender.tab?.id) return { ok: false };
    const candidate = message?.candidate;
    if (!candidate || typeof candidate.url !== 'string') return { ok: false };
    const checked = rules.classifyPublicUrl(candidate.url, candidate.platform);
    if (!checked.ok) return { ok: false };
    // Cross-check sender.url when available so a page cannot spoof another origin.
    if (sender.url) {
      const senderChecked = rules.classifyPublicUrl(sender.url, checked.platform);
      if (!senderChecked.ok) return { ok: false };
    }
    await chrome.storage.session.set({
      [prefix + sender.tab.id]: {
        instanceId: instance.id,
        tabId: sender.tab.id,
        platform: checked.platform,
        url: checked.url,
        title: String(candidate.title || '').trim().slice(0, 160),
        seenAt: Date.now(),
      },
    });
    return { ok: true };
  }

  async function scanPublicUrls(message, sender) {
    if (!sender.tab?.id || !sender.documentId || !runtime.sourceUrl(sender.url)) {
      return { ok: false, code: 'wrong_source', candidates: [] };
    }
    const platform = typeof message.platform === 'string' ? message.platform.trim() : '';
    if (!platform) return { ok: false, code: 'invalid_payload', candidates: [] };

    const all = await chrome.storage.session.get(null);
    const liveCandidates = [];
    const seenUrls = new Set();

    for (const [key, entry] of Object.entries(all)) {
      if (!key.startsWith(prefix) || entry?.instanceId !== instance.id || entry?.platform !== platform) continue;
      try {
        const reply = await chrome.tabs.sendMessage(entry.tabId, { type: 'YANJI_PUBLIC_PAGE_PING' });
        if (!reply?.ok || !reply.candidate) {
          await chrome.storage.session.remove(key);
          continue;
        }
        const checked = rules.classifyPublicUrl(reply.candidate.url, platform);
        if (!checked.ok || seenUrls.has(checked.url)) continue;
        seenUrls.add(checked.url);
        liveCandidates.push({
          platform: checked.platform,
          url: checked.url,
          title: String(reply.candidate.title || entry.title || '').trim().slice(0, 160),
        });
      } catch {
        await chrome.storage.session.remove(key);
      }
    }

    const meta = runtime.instanceMeta();
    return {
      ok: true,
      candidates: liveCandidates,
      helperVersion: meta.version,
      instanceOrigin: meta.instanceOrigin,
    };
  }

  chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
    if (message?.type === 'YANJI_PUBLIC_PAGE_ANNOUNCE') {
      recordPublicTab(message, sender).then(sendResponse).catch(() => sendResponse({ ok: false }));
      return true;
    }
    if (message?.type === 'YANJI_SCAN_PUBLIC_URLS') {
      scanPublicUrls(message, sender).then(sendResponse).catch(() => sendResponse({ ok: false, code: 'helper_error', candidates: [] }));
      return true;
    }
    return false;
  });

  chrome.tabs.onRemoved.addListener((tabId) => {
    chrome.storage.session.remove(prefix + tabId).catch(() => {});
  });
})();
