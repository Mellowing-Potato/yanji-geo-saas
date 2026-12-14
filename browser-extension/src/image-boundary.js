/* Shared image handling boundary for Yanji browser draft adapters.
 * Enforces HTTPS-only public image URLs, max image count, forbidden active elements,
 * and explicit per-adapter handling (transfer vs manual_placeholder) without silent drops. */
(() => {
  'use strict';

  const DEFAULT_MAX_IMAGES = 20;
  const MAX_URL_LENGTH = 2048;
  const FORBIDDEN_TAGS_SELECTOR = 'script,iframe,object,embed,form,input,svg';
  const FORBIDDEN_HTML_TAG_PATTERN = /<\s*(?:script|iframe|object|embed|form|input|svg)\b/i;

  function isPrivateOrLocalHost(hostname) {
    const host = String(hostname || '').trim().toLowerCase().replace(/\.$/, '');
    if (!host) return true;
    if (host === 'localhost' || host.endsWith('.localhost') || host.endsWith('.local') || host.endsWith('.internal')) {
      return true;
    }
    if (host.startsWith('[') || host.includes(':')) return true;
    // Block single-token integer/hex/octal IP encodings (e.g. 2130706433, 0x7f000001).
    if (/^(?:0x[0-9a-f]+|\d+)$/i.test(host)) return true;
    if (/^(?:127\.|0\.|10\.|192\.168\.|169\.254\.|172\.(?:1[6-9]|2\d|3[01])\.|100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.)/.test(host)) {
      return true;
    }
    // Block octal IPv4 octets like 0177.0.0.1
    if (/^\d+\.\d+\.\d+\.\d+$/.test(host) && host.split('.').some((octet) => octet.length > 1 && octet.startsWith('0'))) {
      return true;
    }
    return false;
  }

  function matchesHostSuffix(hostname, suffixes) {
    const host = String(hostname || '').toLowerCase();
    return suffixes.some((suffix) => {
      const clean = String(suffix || '').toLowerCase().replace(/^\./, '');
      return clean && (host === clean || host.endsWith('.' + clean));
    });
  }

  function validateImageUrl(src, options = {}) {
    const maxLength = options.maxUrlLength || MAX_URL_LENGTH;
    const allowedHostSuffixes = Array.isArray(options.allowedHostSuffixes) ? options.allowedHostSuffixes : [];
    if (typeof src !== 'string' || !src.trim()) {
      return { ok: false, reason: 'invalid_url' };
    }
    const trimmed = src.trim();
    if (trimmed.length > maxLength) {
      return { ok: false, reason: 'url_too_long' };
    }
    let url;
    try {
      url = new URL(trimmed);
    } catch {
      return { ok: false, reason: 'invalid_url' };
    }
    if (url.protocol !== 'https:') {
      return { ok: false, reason: 'unsafe_protocol' };
    }
    if (url.username || url.password) {
      return { ok: false, reason: 'credentials_forbidden' };
    }
    if (isPrivateOrLocalHost(url.hostname)) {
      return { ok: false, reason: 'private_host' };
    }
    return {
      ok: true,
      url: url.href,
      alreadyHosted: matchesHostSuffix(url.hostname, allowedHostSuffixes),
    };
  }

  function inspectHtmlImages(dom, options = {}) {
    const maxImages = options.maxImages || DEFAULT_MAX_IMAGES;
    if (dom.querySelector(FORBIDDEN_TAGS_SELECTOR)) {
      return { ok: false, code: 'unsupported_content' };
    }
    const nodes = [...dom.querySelectorAll('img')];
    if (nodes.length > maxImages) {
      return { ok: false, code: 'too_many_images', count: nodes.length, maxImages };
    }
    const items = [];
    const invalid = [];
    for (const node of nodes) {
      const src = node.getAttribute('src');
      const checked = validateImageUrl(src, options);
      if (!checked.ok) {
        invalid.push({ src: src || '', reason: checked.reason });
      } else {
        items.push({ node, src, url: checked.url, alreadyHosted: checked.alreadyHosted });
      }
    }
    if (invalid.length > 0) {
      return { ok: false, code: 'image_transfer_failed', invalid };
    }
    return { ok: true, images: items, total: items.length };
  }

  function parseMarkdownImageTarget(rawTarget) {
    const trimmed = String(rawTarget || '').trim();
    if (!trimmed) return '';
    if (trimmed.startsWith('<')) {
      const end = trimmed.indexOf('>');
      return end > 1 ? trimmed.slice(1, end).trim() : '';
    }
    return trimmed.split(/\s+/)[0] || '';
  }

  function preparePlainTextWithImages(body, options = {}) {
    const text = String(body ?? '');
    const maxImages = options.maxImages || DEFAULT_MAX_IMAGES;
    if (FORBIDDEN_HTML_TAG_PATTERN.test(text)) {
      return { ok: false, code: 'unsupported_content' };
    }

    const tokenPattern = /!\[([^\]]*)\]\(([^)\r\n]+)\)|<img\b([^>]*)>/gi;
    let total = 0;
    const invalid = [];

    const transformed = text.replace(tokenPattern, (match, mdAlt, mdTarget, htmlAttrs) => {
      total += 1;
      let alt = '';
      let src = '';
      if (htmlAttrs !== undefined) {
        const srcMatch = htmlAttrs.match(/\bsrc\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`]+))/i);
        const altMatch = htmlAttrs.match(/\balt\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`]+))/i);
        src = (srcMatch && (srcMatch[1] ?? srcMatch[2] ?? srcMatch[3])) || '';
        alt = (altMatch && (altMatch[1] ?? altMatch[2] ?? altMatch[3])) || '';
      } else {
        alt = String(mdAlt || '').trim();
        src = parseMarkdownImageTarget(mdTarget);
      }

      const checked = validateImageUrl(src, options);
      if (!checked.ok) {
        invalid.push({ src, reason: checked.reason });
        return match;
      }
      const cleanAlt = alt.trim();
      return cleanAlt ? '【图片：' + cleanAlt + '，请在平台补充】' : '【图片，请在平台补充】';
    });

    if (total > maxImages) {
      return { ok: false, code: 'too_many_images', count: total, maxImages };
    }
    if (invalid.length > 0) {
      return { ok: false, code: 'image_not_supported', invalid };
    }

    return {
      ok: true,
      body: transformed,
      imagePolicy: 'manual_placeholder',
      imageCount: total,
      manualImages: total,
      transferredImages: 0,
    };
  }

  globalThis.YANJI_IMAGE_BOUNDARY = Object.freeze({
    DEFAULT_MAX_IMAGES,
    FORBIDDEN_TAGS_SELECTOR,
    isPrivateOrLocalHost,
    validateImageUrl,
    inspectHtmlImages,
    preparePlainTextWithImages,
  });
})();
