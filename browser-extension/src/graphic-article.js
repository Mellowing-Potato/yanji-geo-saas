/* Shared rich-text DOM draft editor runner for the 5 PUB-02 graphic channels.
 * Strictly draft-only: enforces image boundary, account check, non-empty guard, readback hash,
 * and refuses to ever click any Publish button. */
(() => {
  'use strict';

  const registry = globalThis.YANJI_GRAPHIC_PLATFORMS;
  if (!registry) return;
  const spec = registry.matchPage(location.href);
  if (!spec) return;

  const keyUpper = spec.key.toUpperCase();
  let busy = false;

  const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
  const fail = (code) => { throw new Error(code); };
  const normalizeText = (text) => String(text || '').replace(/[\s\u00a0\u200b-\u200d\ufeff]+/gu, '');

  async function sha256(text) {
    const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text));
    return [...new Uint8Array(digest)].map((b) => b.toString(16).padStart(2, '0')).join('');
  }

  function firstMatch(selectors) {
    for (const sel of selectors) {
      const node = document.querySelector(sel);
      if (node) return node;
    }
    return null;
  }

  async function waitForMatch(selectors, timeoutMs = 8000) {
    const deadline = Date.now() + timeoutMs;
    while (Date.now() < deadline) {
      const node = firstMatch(selectors);
      if (node) return node;
      await pause(150);
    }
    return null;
  }

  function hasCaptcha() {
    return !!document.querySelector('iframe[src*="captcha"], [class*="captcha" i], [id*="captcha" i]');
  }

  function looksLoggedOut() {
    if (/login|passport|signin/i.test(location.pathname + location.hash)) return true;
    return !!document.querySelector('input[type="password"]');
  }

  function observedAccountName() {
    for (const sel of spec.accountSelectors) {
      const node = document.querySelector(sel);
      const text = node?.textContent?.trim();
      if (text) return text;
    }
    return null;
  }

  function resolveEditorSurface(node) {
    if (!node) return null;
    if (String(node.tagName || '').toUpperCase() === 'IFRAME') {
      const doc = node.contentDocument;
      return doc?.body ? { target: doc.body, doc, win: node.contentWindow || window } : null;
    }
    return { target: node, doc: document, win: window };
  }

  function setTitleValue(titleEl, value) {
    const proto = String(titleEl.tagName || '').toUpperCase() === 'TEXTAREA'
      ? HTMLTextAreaElement.prototype
      : HTMLInputElement.prototype;
    const setter = Object.getOwnPropertyDescriptor(proto, 'value')?.set;
    if (setter) {
      setter.call(titleEl, value);
    } else {
      titleEl.value = value;
    }
    titleEl.dispatchEvent(new Event('input', { bubbles: true }));
    titleEl.dispatchEvent(new Event('change', { bubbles: true }));
  }

  async function insertRichBody(surface, html, plainText) {
    const { target, doc, win } = surface;
    target.focus?.();
    if (win.getSelection && doc.createRange) {
      const sel = win.getSelection();
      const range = doc.createRange();
      range.selectNodeContents(target);
      sel.removeAllRanges();
      sel.addRange(range);
    }
    await pause(50);
    const data = new DataTransfer();
    data.setData('text/html', html);
    data.setData('text/plain', plainText);
    const pasteEvent = new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData: data });
    target.dispatchEvent(pasteEvent);
    if (!pasteEvent.defaultPrevented) {
      // Fallback for editors without custom paste handlers (e.g. UEditor iframe body).
      target.innerHTML = html;
      target.dispatchEvent(new Event('input', { bubbles: true }));
    }
  }

  function findSafeDraftButton() {
    const candidates = [...document.querySelectorAll('button, a[role="button"], [role="button"]')];
    for (const btn of candidates) {
      if (btn.disabled) continue;
      if (registry.isSafeDraftButton(btn.textContent, spec)) {
        return btn;
      }
    }
    return null;
  }

  function findSavedConfirmationText() {
    const bodyText = document.body?.textContent || '';
    const match = bodyText.match(spec.savedTipPattern);
    return match ? match[0] : null;
  }

  async function reportStage(stage, data = {}) {
    const resp = await chrome.runtime.sendMessage({
      type: 'YANJI_GRAPHIC_PROGRESS_' + keyUpper,
      data: { stage, ...data },
    });
    if (!resp?.ok) fail('receipt_not_confirmed');
  }

  async function run(payload) {
    if (busy) return;
    busy = true;
    try {
      if (payload.expiresAt <= Date.now()) fail('request_expired');
      if (hasCaptcha()) fail('human_verification_required');
      if (looksLoggedOut()) fail('login_required');

      const imageBoundary = globalThis.YANJI_IMAGE_BOUNDARY;
      if (!imageBoundary || typeof imageBoundary.inspectHtmlImages !== 'function') {
        fail('image_transfer_failed');
      }
      const dom = new DOMParser().parseFromString(payload.html, 'text/html');
      const inspection = imageBoundary.inspectHtmlImages(dom, { maxImages: 20 });
      if (!inspection.ok) fail(inspection.code);

      const currentAccount = observedAccountName();
      if (currentAccount && payload.accountName && currentAccount !== payload.accountName.trim()) {
        fail('account_mismatch');
      }

      const titleEl = await waitForMatch(spec.titleSelectors);
      const bodyRaw = await waitForMatch(spec.bodySelectors);
      const surface = resolveEditorSurface(bodyRaw);
      if (!titleEl || !surface) fail('editor_not_found');

      if ((titleEl.value || '').trim() || (surface.target.textContent || '').trim()) {
        fail('editor_not_empty');
      }

      const draftButton = findSafeDraftButton();
      if (!draftButton) fail('draft_save_not_found');

      await reportStage('filling');
      setTitleValue(titleEl, payload.title);
      await insertRichBody(surface, payload.html, payload.plainText);
      await pause(150);

      const readbackHash = await sha256(normalizeText(surface.target.textContent));
      if (titleEl.value !== payload.title || readbackHash !== payload.textHash) {
        fail('content_mismatch');
      }

      await reportStage('saving');
      draftButton.click();

      const deadline = Date.now() + 15000;
      let savedText = null;
      while (Date.now() < deadline) {
        await pause(250);
        savedText = findSavedConfirmationText();
        if (savedText) break;
      }
      if (!savedText) fail('filled_unconfirmed');

      const helperVersion = chrome.runtime.getManifest().version;
      await reportStage('saved', {
        title: titleEl.value,
        text_hash: readbackHash,
        helper_version: helperVersion,
        published: false,
        draft_label: savedText,
      });
      await chrome.runtime.sendMessage({
        type: 'YANJI_GRAPHIC_FINISH_' + keyUpper,
        result: { ok: true, saved: true, published: false, draftLabel: savedText },
      });
    } catch (error) {
      const known = [
        'request_expired', 'human_verification_required', 'login_required',
        'unsupported_content', 'too_many_images', 'image_transfer_failed',
        'account_mismatch', 'editor_not_found', 'editor_not_empty',
        'draft_save_not_found', 'receipt_not_confirmed', 'content_mismatch',
        'filled_unconfirmed',
      ];
      const code = known.includes(error.message) ? error.message : 'helper_error';
      await reportStage('error', { code }).catch(() => {});
      await chrome.runtime.sendMessage({
        type: 'YANJI_GRAPHIC_FINISH_' + keyUpper,
        result: { ok: false, saved: false, published: false, code },
      }).catch(() => {});
    } finally {
      busy = false;
    }
  }

  chrome.runtime.onMessage.addListener((message, _sender, sendResponse) => {
    if (message?.type !== 'YANJI_GRAPHIC_RUN' || message.platform !== spec.key) return false;
    run(message.payload).catch(() => {});
    sendResponse({ accepted: true });
    return false;
  });

  chrome.runtime.sendMessage({ type: 'YANJI_GRAPHIC_READY_' + keyUpper }).catch(() => {});
})();
