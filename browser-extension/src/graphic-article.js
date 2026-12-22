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

  async function insertBody(surface, payload, preparedPlainText) {
    const { target, doc, win } = surface;
    const mode = spec.mode || 'rich_html';
    const isTextarea = String(target.tagName || '').toUpperCase() === 'TEXTAREA';

    if (isTextarea) {
      const textValue = mode === 'markdown' ? payload.markdown : preparedPlainText;
      target.focus?.();
      if (typeof target.closest === 'function' && !!target.closest('.CodeMirror')) {
        const data = new DataTransfer();
        data.setData('text/plain', textValue);
        const pasteEvent = new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData: data });
        target.dispatchEvent(pasteEvent);
        if (!pasteEvent.defaultPrevented) {
          setTitleValue(target, textValue);
        }
        return;
      }
      setTitleValue(target, textValue);
      return;
    }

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
    if (mode === 'rich_html') {
      data.setData('text/html', payload.html);
      data.setData('text/plain', payload.plainText);
    } else if (mode === 'markdown') {
      data.setData('text/plain', payload.markdown);
    } else {
      data.setData('text/plain', preparedPlainText);
    }
    const pasteEvent = new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData: data });
    target.dispatchEvent(pasteEvent);
    if (!pasteEvent.defaultPrevented) {
      if (mode === 'rich_html') {
        target.innerHTML = payload.html;
      } else {
        target.textContent = mode === 'markdown' ? payload.markdown : preparedPlainText;
      }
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

  function extractCleanText(node) {
    if (!node) return '';
    if (typeof node.cloneNode === 'function') {
      const clone = node.cloneNode(true);
      if (typeof clone.querySelectorAll === 'function') {
        for (const junk of clone.querySelectorAll('style, script')) {
          junk.remove?.();
        }
      }
      return clone.textContent || '';
    }
    return node.textContent || '';
  }

  function readDirectBody(surface) {
    const target = surface.target;
    if (String(target.tagName || '').toUpperCase() === 'TEXTAREA') {
      const val = target.value || '';
      if (val) return val;
      const cmEl = typeof target.closest === 'function' ? target.closest('.CodeMirror') : null;
      if (cmEl && cmEl.CodeMirror && typeof cmEl.CodeMirror.getValue === 'function') {
        return cmEl.CodeMirror.getValue() || '';
      }
      if (cmEl && typeof cmEl.querySelector === 'function') {
        const cmCode = cmEl.querySelector('.CodeMirror-code');
        if (cmCode && cmCode.textContent) return cmCode.textContent;
      }
      return '';
    }
    return target.textContent || '';
  }

  function readPreviewText() {
    if (!Array.isArray(spec.previewSelectors) || !spec.previewSelectors.length) return '';
    const preview = firstMatch(spec.previewSelectors);
    return preview ? extractCleanText(preview) : '';
  }

  async function verifyReadback(titleEl, surface, payload, expectedBodyHash) {
    const isCodeMirror = typeof surface.target.closest === 'function' && !!surface.target.closest('.CodeMirror');
    const deadline = Date.now() + (isCodeMirror ? 2500 : 300);
    while (true) {
      const titleOk = !titleEl || titleEl.value === payload.title;
      if (titleOk) {
        const directText = readDirectBody(surface);
        if (directText && (await sha256(normalizeText(directText))) === expectedBodyHash) {
          return true;
        }
        if ((spec.mode === 'markdown' || isCodeMirror) && typeof payload.renderedTextHash === 'string' && payload.renderedTextHash) {
          const previewText = readPreviewText();
          if (previewText && (await sha256(normalizeText(previewText))) === payload.renderedTextHash) {
            return true;
          }
        }
      }
      if (Date.now() >= deadline) return false;
      await pause(150);
    }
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
      if (!imageBoundary) fail('image_transfer_failed');

      const mode = spec.mode || 'rich_html';
      let preparedPlainText = payload.plainText || '';
      let expectedBodyHash = payload.textHash;

      if (mode === 'rich_html') {
        const dom = new DOMParser().parseFromString(payload.html, 'text/html');
        const inspection = imageBoundary.inspectHtmlImages(dom, { maxImages: 20 });
        if (!inspection.ok) fail(inspection.code);
      } else if (mode === 'markdown') {
        const mdCheck = imageBoundary.preparePlainTextWithImages(payload.markdown, { maxImages: 20 });
        if (!mdCheck.ok) {
          fail(mdCheck.code === 'image_not_supported' ? 'image_transfer_failed' : mdCheck.code);
        }
      } else {
        const plainCheck = imageBoundary.preparePlainTextWithImages(payload.plainText, { maxImages: 20 });
        if (!plainCheck.ok) {
          fail(plainCheck.code === 'image_not_supported' ? 'image_transfer_failed' : plainCheck.code);
        }
        preparedPlainText = plainCheck.body;
        if (plainCheck.imageCount > 0) {
          expectedBodyHash = await sha256(normalizeText(preparedPlainText));
        }
      }

      const currentAccount = observedAccountName();
      if (currentAccount && payload.accountName && currentAccount !== payload.accountName.trim()) {
        fail('account_mismatch');
      }

      if (Array.isArray(spec.openEditorSelectors) && !firstMatch(spec.bodySelectors)) {
        const opener = firstMatch(spec.openEditorSelectors);
        if (opener && !registry.FORBIDDEN_PUBLISH_PATTERN.test(opener.textContent || '')) {
          opener.click?.();
          await pause(200);
        }
      }

      const requiresTitle = spec.requiresTitle !== false;
      const titleEl = requiresTitle ? await waitForMatch(spec.titleSelectors) : null;
      const bodyRaw = await waitForMatch(spec.bodySelectors);
      const surface = resolveEditorSurface(bodyRaw);
      if ((requiresTitle && !titleEl) || !surface) fail('editor_not_found');

      const existingTitleVal = titleEl ? normalizeText(titleEl.value) : '';
      const existingBodyVal = normalizeText(readDirectBody(surface))
        || (spec.mode === 'markdown' ? normalizeText(readPreviewText()) : '');
      if (existingTitleVal || existingBodyVal) {
        fail('editor_not_empty');
      }

      const draftButton = findSafeDraftButton();
      if (!draftButton && !spec.autoSavesDraft) fail('draft_save_not_found');

      let filledStageSent = false;
      await reportStage('filling');
      filledStageSent = true;
      if (titleEl) setTitleValue(titleEl, payload.title);
      await insertBody(surface, payload, preparedPlainText);
      await pause(150);

      const readbackOk = await verifyReadback(titleEl, surface, payload, expectedBodyHash);
      if (!readbackOk) {
        fail('content_mismatch');
      }

      await reportStage('saving');
      if (draftButton) {
        draftButton.click();
      }

      const deadline = Date.now() + 15000;
      let savedText = null;
      while (Date.now() < deadline) {
        await pause(250);
        savedText = findSavedConfirmationText();
        if (savedText) break;
      }
      if (!savedText) fail('filled_unconfirmed');

      // Auto-saving editors (e.g. Juejin ByteMD) update /editor/drafts/new -> /editor/drafts/{id} shortly after save.
      if (spec.autoSavesDraft && /\/new(?:\/|$)/i.test(location.pathname)) {
        const urlDeadline = Date.now() + 1500;
        while (Date.now() < urlDeadline && /\/new(?:\/|$)/i.test(location.pathname)) {
          await pause(150);
        }
      }

      const draftUrl = typeof registry.sanitizeDraftUrl === 'function'
        ? registry.sanitizeDraftUrl(location.href, spec)
        : null;
      const helperVersion = chrome.runtime.getManifest().version;
      await reportStage('saved', {
        title: titleEl ? titleEl.value : payload.title,
        text_hash: payload.textHash,
        helper_version: helperVersion,
        published: false,
        draft_label: savedText,
        ...(draftUrl ? { draft_url: draftUrl } : {}),
      });
      await chrome.runtime.sendMessage({
        type: 'YANJI_GRAPHIC_FINISH_' + keyUpper,
        result: { ok: true, saved: true, published: false, draftLabel: savedText, ...(draftUrl ? { draftUrl } : {}) },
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
      const draftUrl = typeof registry.sanitizeDraftUrl === 'function'
        ? registry.sanitizeDraftUrl(location.href, spec)
        : null;
      await reportStage('error', { code, ...(draftUrl ? { draft_url: draftUrl } : {}) }).catch(() => {});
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
