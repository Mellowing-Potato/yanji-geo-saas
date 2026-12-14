(() => {
  'use strict';
  const config = globalThis.YANJI_INSTANCE;
  const parseVersion = value => {
    if (typeof value !== 'string' || !/^\d+(?:\.\d+){0,3}$/.test(value)) return null;
    return value.split('.').map(Number);
  };
  const compareVersion = (left, right) => {
    const a = parseVersion(left);
    const b = parseVersion(right);
    if (!a || !b) return null;
    const len = Math.max(a.length, b.length);
    for (let i = 0; i < len; i++) {
      const diff = (a[i] || 0) - (b[i] || 0);
      if (diff !== 0) return diff > 0 ? 1 : -1;
    }
    return 0;
  };
  const version = () => {
    try {
      const manifestVersion = typeof chrome !== 'undefined' && chrome.runtime && typeof chrome.runtime.getManifest === 'function'
        ? chrome.runtime.getManifest()?.version
        : null;
      if (parseVersion(manifestVersion)) return manifestVersion;
    } catch {}
    return parseVersion(config?.version) ? config.version : null;
  };
  const validRequestId = value => /^[\w-]{20,80}$/.test(String(value ?? ''));
  const sourceUrl = value => {
    try {
      const url = new URL(value);
      return typeof config?.origin === 'string' && url.origin === config.origin
        && !url.username && !url.password && url.pathname === '/manual-publish';
    } catch { return false; }
  };
  const owns = job => job?.instanceId === config?.id && job?.sourceOrigin === config?.origin;
  const sourceAlive = async job => {
    if (!owns(job) || !job.sourceDocumentId) return false;
    try {
      const reply = await chrome.tabs.sendMessage(job.sourceTabId,
        { type: 'YANJI_SOURCE_PROBE', instanceId: config.id, sourceOrigin: config.origin },
        { documentId: job.sourceDocumentId });
      return reply?.ok === true && reply?.origin === config.origin;
    }
    catch { return false; }
  };
  const sendSource = async (job, message) => {
    if (!await sourceAlive(job)) return null;
    return chrome.tabs.sendMessage(job.sourceTabId, { ...message, instanceId: config.id, sourceOrigin: config.origin },
      { documentId: job.sourceDocumentId }).catch(() => null);
  };
  globalThis.YANJI_RUNTIME = Object.freeze({
    sourceUrl, owns, sourceAlive, sendSource, version, compareVersion, validRequestId,
    supportsMinVersion: (actual, minimum) => {
      const compared = compareVersion(actual, minimum);
      return compared !== null && compared >= 0;
    },
    instanceMeta: () => ({
      version: version(),
      instanceOrigin: config?.origin || null,
      instanceId: config?.id || null,
    }),
    stamp: sender => ({ instanceId: config.id, sourceOrigin: config.origin, sourceDocumentId: sender.documentId || null }),
    accepts: message => message?.instanceId === config?.id && message?.sourceOrigin === config?.origin,
  });
})();
