/* Read-only public article page detector for PUB-04 backfill.
 * Runs only on public article URL patterns; never reads cookies or page content,
 * never modifies DOM, and only reports sanitized public article URL + document title. */
(() => {
  'use strict';

  const rules = globalThis.YANJI_PUBLIC_URL_RULES;
  if (!rules) return;

  function currentCandidate() {
    const classified = rules.classifyPublicUrl(location.href);
    if (!classified.ok) return null;
    const canonicalEl = document.querySelector('link[rel="canonical"]');
    let canonical = classified.url;
    if (canonicalEl?.href) {
      const checked = rules.classifyPublicUrl(canonicalEl.href, classified.platform);
      if (checked.ok) canonical = checked.url;
    }
    return {
      platform: classified.platform,
      url: canonical,
      title: String(document.title || '').trim().slice(0, 160),
    };
  }

  const initial = currentCandidate();
  if (initial) {
    chrome.runtime.sendMessage({ type: 'YANJI_PUBLIC_PAGE_ANNOUNCE', candidate: initial }).catch(() => {});
  }

  chrome.runtime.onMessage.addListener((message, _sender, sendResponse) => {
    if (message?.type !== 'YANJI_PUBLIC_PAGE_PING') return false;
    const candidate = currentCandidate();
    sendResponse(candidate ? { ok: true, candidate } : { ok: false });
    return false;
  });
})();
