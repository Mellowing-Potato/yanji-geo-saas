#!/usr/bin/env node
import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const entrySrc = readFileSync(resolve(ROOT, 'public/geo-entry.js'), 'utf8');
const reportsSrc = readFileSync(resolve(ROOT, 'public/geo-entry-reports.js'), 'utf8');
const periodicSrc = readFileSync(resolve(ROOT, 'public/geo-periodic-report.js'), 'utf8');
const siteAuditSrc = readFileSync(resolve(ROOT, 'public/geo-site-audit.js'), 'utf8');
const factCardsSrc = readFileSync(resolve(ROOT, 'public/geo-fact-cards.js'), 'utf8');
const visibilitySrc = readFileSync(resolve(ROOT, 'public/geo-visibility.js'), 'utf8');
const imageGenSrc = readFileSync(resolve(ROOT, 'public/geo-image-generate.js'), 'utf8');
const pubDraftsSrc = readFileSync(resolve(ROOT, 'public/geo-publication-drafts.js'), 'utf8');

function extractSlice(src, startMarker, endMarker) {
  const start = src.indexOf(startMarker);
  assert.ok(start >= 0, `missing marker: ${startMarker}`);
  const end = src.indexOf(endMarker, start);
  assert.ok(end > start, `missing end marker: ${endMarker}`);
  return src.slice(start, end);
}

test('resolveDownloadFilename honors Content-Disposition and falls back to yanji-geo-*', async () => {
  const block = extractSlice(entrySrc, '  function resolveDownloadFilename(', '\n  function formatExtension(');
  const downloads = [];
  let nextResponse;
  const fns = new Function(
    'fetch', 'authHeaders', 'formatLabel', 'formatExtension', 'downloadText', 'downloadBlob', 'setMessage', 'elements',
    `${block}\nreturn { resolveDownloadFilename, downloadReport, downloadReportFormat };`,
  )(
    async () => nextResponse,
    (h) => h,
    (f) => f,
    (f) => (f === 'markdown' ? 'md' : f),
    (name, text) => downloads.push({ kind: 'text', name, text }),
    (name, blob) => downloads.push({ kind: 'blob', name, blob }),
    () => {},
    { analysisMessage: {} },
  );

  fns.downloadReport({ project_id: 5, id: 19 }, '# report');
  assert.equal(downloads.at(-1).name, 'yanji-geo-analysis-5-19.md');

  nextResponse = new Response('docx-bytes', {
    status: 200,
    headers: { 'Content-Disposition': 'attachment; filename="yanji-geo-acme-brand-graph.docx"' },
  });
  await fns.downloadReportFormat({ project_id: 5, id: 19 }, 'docx', '# fallback');
  assert.equal(downloads.at(-1).name, 'yanji-geo-acme-brand-graph.docx');

  nextResponse = new Response('pdf-bytes', { status: 200 });
  await fns.downloadReportFormat({ project_id: 5, id: 19 }, 'pdf', '# fallback');
  assert.equal(downloads.at(-1).name, 'yanji-geo-analysis-5-19.pdf');
});

test('downloadSkillFormat and downloadArticle honor Content-Disposition and default to yanji-geo-*', async () => {
  const resolveBlock = extractSlice(entrySrc, '  function resolveDownloadFilename(', '\n  function downloadReport(');
  const resolveDownloadFilename = new Function(`${resolveBlock}\nreturn resolveDownloadFilename;`)();
  const skillBlock = extractSlice(reportsSrc, '  function downloadSkillExecution(', '\n  // 🔴 2026-09-04');
  const articleBlock = extractSlice(reportsSrc, '  async function downloadArticle(', '\n  // ═══');

  const downloads = [];
  let nextResponse;
  const fns = new Function(
    'fetch', 'authHeaders', 'formatLabel', 'downloadText', 'downloadBlob', 'resolveDownloadFilename',
    'setMessage', 'elements', 'articleReadableBody', 'shouldUseReadableArticleBody', 'isArticleContentAsset',
    `${skillBlock}\n${articleBlock}\nreturn { downloadSkillExecution, downloadSkillFormat, downloadArticle };`,
  )(
    async () => nextResponse,
    (h) => h,
    (f) => f,
    (name, text) => downloads.push({ kind: 'text', name, text }),
    (name, blob) => downloads.push({ kind: 'blob', name, blob }),
    resolveDownloadFilename,
    () => {},
    { skillMessage: {}, assetMessage: {} },
    () => '',
    () => false,
    () => false,
  );

  fns.downloadSkillExecution({ id: 88 }, 'body');
  assert.equal(downloads.at(-1).name, 'yanji-geo-skill-execution-88.md');

  nextResponse = new Response('md-bytes', {
    status: 200,
    headers: { 'Content-Disposition': 'attachment; filename="yanji-geo-title-optimizer-report-acme.md"' },
  });
  await fns.downloadSkillFormat({ id: 88 }, 'markdown');
  assert.equal(downloads.at(-1).name, 'yanji-geo-title-optimizer-report-acme.md');

  nextResponse = new Response('docx-bytes', { status: 200 });
  await fns.downloadSkillFormat({ id: 88 }, 'docx');
  assert.equal(downloads.at(-1).name, 'yanji-geo-skill-execution-88.docx');

  nextResponse = new Response('# article', {
    status: 200,
    headers: { 'Content-Disposition': 'attachment; filename="yanji-geo-report-3-9.md"' },
  });
  await fns.downloadArticle({ id: 9, project_id: 3 });
  assert.equal(downloads.at(-1).name, 'yanji-geo-report-3-9.md');
});

test('all standalone frontend export modules default to yanji-geo-* while preserving llms.txt', () => {
  assert.match(periodicSrc, /yanji-geo-periodic-report-\$\{reportId\}/);
  assert.match(siteAuditSrc, /yanji-geo-site-audit-\$\{selectedAudit\?\.id \|\| "report"\}\.md/);
  assert.match(siteAuditSrc, /yanji-geo-site-audit-\$\{selectedAudit\?\.id \|\| "snapshot"\}\.json/);
  assert.match(siteAuditSrc, /yanji-geo-schema-\$\{selectedAudit\?\.id \|\| "snippet"\}\.jsonld\.html/);
  assert.match(siteAuditSrc, /downloadAuditExport\("llms", "llms\.txt"\)/);
  assert.match(factCardsSrc, /yanji-geo-brand-fact-cards-project-\$\{projectId\}/);
  assert.match(visibilitySrc, /yanji-geo-ai-visibility-report-' \+ runId/);
  assert.match(visibilitySrc, /yanji-geo-ai-visibility-cohort-' \+ batchId/);
  assert.match(imageGenSrc, /yanji-geo-image-\$\{result\.data\.id \|\| "generated"\}\.png/);
  assert.match(pubDraftsSrc, /'yanji-geo-' \+ rawTitle/);
});
