function validDraftUrl(value) {
  return typeof value === 'string' && /^https:\/\/zhuanlan\.zhihu\.com\/p\/\d+\/edit$/.test(value);
}

function validEditorUrl(value) {
  try {
    const url = new URL(value);
    return url.origin === 'https://zhuanlan.zhihu.com' && !url.username && !url.password
      && (url.pathname === '/write' || /^\/p\/\d+\/edit$/.test(url.pathname));
  } catch { return false; }
}

function validProfileUrl(value) {
  try {
    const url = new URL(value);
    return url.protocol === 'https:' && ['zhihu.com', 'www.zhihu.com'].includes(url.hostname)
      && /^\/people\/[^/]+\/?$/.test(url.pathname);
  } catch {
    return false;
  }
}

const zhihuAdapter = globalThis.YANJI_ADAPTERS.registerWorker({
  platform: 'zhihu',
  jobPrefix: 'zhihu-draft-job',
  startType: 'YANJI_START_DRAFT',
  readyType: 'YANJI_ZHIHU_READY',
  resultRuntimeType: 'YANJI_DRAFT_RESULT',
  errorCode: 'extension_error',
  removeWhenSourceGone: true,
  notifyOnExpired: true,
  validEditorUrl,
  validatePayload(payload) {
    if (!validProfileUrl(payload?.profileUrl)
      || typeof payload.title !== 'string' || !payload.title.trim() || payload.title.length > 100
      || typeof payload.body !== 'string' || !payload.body.trim() || payload.body.length > 60000
      || (payload.draftUrl != null && !validDraftUrl(payload.draftUrl))) {
      return false;
    }
    if (payload.replaceExisting && !payload.draftUrl) {
      return false;
    }
    return true;
  },
  editorUrlFor(payload) {
    return payload.draftUrl || 'https://zhuanlan.zhihu.com/write';
  },
  expiresAtFor(_payload, now) {
    return now + 120000;
  },
  async deliverJob({ tabId, job, removeJob, sendReceipt }) {
    try {
      const result = await chrome.tabs.sendMessage(tabId, { type: 'YANJI_FILL_DRAFT', payload: job.payload });
      if (!result) return;
      await sendReceipt(result);
      await removeJob();
    } catch {
      // No receiver yet: the editor content script will send READY when it loads.
    }
  },
});

function deliver(tabId) {
  return zhihuAdapter.deliver(tabId);
}
