import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
const source = readFileSync(new URL('../../public/geo-visibility.js', import.meta.url), 'utf8');
const template = readFileSync(new URL('../../resources/views/visibility.blade.php', import.meta.url), 'utf8');
const ids = ['sec-list', 'sec-new', 'sec-detail'];
const events = {};
let focused = null;
const formState = { projectId: 901, questions: '尚未提交的问题', disabled: false };
const progress = { textContent: '整批 3 个问题，已完成 1 个。' };
const sections = Object.fromEntries(ids.map(id => [id, {
  hidden: false,
  querySelector() { return { focus() { focused = id; } }; },
  scrollIntoView() {},
  set innerHTML(_) { throw new Error('navigation must not remount contents'); },
}]));
const links = ids.map(id => ({
  attributes: { href: '#' + id },
  classList: { toggle() {} },
  getAttribute(name) { return this.attributes[name]; },
  setAttribute(name, value) { this.attributes[name] = value; },
  removeAttribute(name) { delete this.attributes[name]; },
  addEventListener(name, handler) { this[name] = handler; },
}));
const win = { location: { hash: '#sec-new' }, addEventListener(name, handler) { events[name] = handler; } };
const start = source.indexOf('  function showVisibilitySection(');
const end = source.indexOf('  /* ---------------- 首屏认证引导', start);
const helpers = new Function('$', '$$', 'window', `${source.slice(start, end)}; return { wireSectionNav, showVisibilitySection };`)(selector => sections[selector.slice(1)], () => links, win);
helpers.wireSectionNav();
assert.equal(sections['sec-new'].hidden, false, 'legacy incoming sec-new hash opens the form');
assert.equal(sections['sec-list'].hidden, true);
assert.equal(focused, null, 'initial render does not steal focus');
for (const id of ['sec-list', 'sec-detail', 'sec-new']) {
  win.location.hash = '#' + id;
  events.hashchange();
  assert.deepEqual(ids.filter(name => !sections[name].hidden), [id]);
  assert.equal(focused, id);
  assert.equal(links.find(link => link.attributes['aria-current'] === 'page').attributes.href, '#' + id);
}
helpers.showVisibilitySection('#unknown', false);
assert.equal(sections['sec-list'].hidden, false);
assert.deepEqual(formState, { projectId: 901, questions: '尚未提交的问题', disabled: false });
assert.equal(progress.textContent, '整批 3 个问题，已完成 1 个。');
assert.ok(template.indexOf('id="formMsg"') < template.indexOf('<section id="sec-list">'), 'shared batch progress stays outside hidden views');
const form = template.match(/<form id="newRunForm"[\s\S]*?<\/form>/)[0];
assert.match(form, /name="project_id" id="projectId" required disabled/);
assert.match(form, /name="questions" id="questions"[\s\S]*?required/);
for (const id of ['questionCount', 'questionSuggestions', 'suggestionList', 'submitBtn']) assert.ok(form.includes(`id="${id}"`));
assert.ok(template.indexOf('id="newRunForm"') < template.indexOf('id="cohortRunPanel"'), 'Quick monitoring form must sit above advanced cohort panels in #sec-new for beginners.');
assert.match(template, /id="cohortAdvancedDetails"/, 'Advanced cohort sampling and question set management must be tucked inside progressive disclosure.');
assert.match(template, /id="visibilityZeroRunsBanner"[^>]*hidden/, 'Zero-run beginner CTA banner must mount at top of #sec-list.');

// Zero-run banner toggles visibility accurately in renderList()
{
  const listStart = source.indexOf('  function renderList(');
  const listEnd = source.indexOf('  /* ---------------- 运行详情', listStart);
  assert.ok(listStart > 0 && listEnd > listStart, 'renderList exists');
  const zeroBanner = { hidden: true };
  const runBody = { innerHTML: '', querySelectorAll: () => [] };
  const pager = { innerHTML: '' };
  const renderList = new Function(
    '$', '$$', 'esc', 'fmtCohortRunMeta', 'statusPill', 'fmtSearchCount', 'fmtInt', 'fmtDur', 'fmtWhen', 'renderPager', 'openDetail',
    `${source.slice(listStart, listEnd)}; return renderList;`,
  )(
    (sel) => ({ '#runListBody': runBody, '#runListPager': pager, '#visibilityZeroRunsBanner': zeroBanner }[sel] || null),
    () => [],
    String, () => '', String, () => '1', String, () => '2s', String, () => {}, () => {},
  );
  renderList({ data: [] });
  assert.equal(zeroBanner.hidden, false, 'Zero runs must reveal beginner quick-start banner.');
  assert.match(runBody.innerHTML, /href="#sec-new"/, 'Empty history table must offer direct #sec-new CTA.');
  renderList({ data: [{ id: 1, question: '测试问题', status: 'completed' }] });
  assert.equal(zeroBanner.hidden, true, 'Existing runs must hide zero-run beginner banner.');
}

// A foreground detail selection opens its view; background polling never steals the current view.
const detailStart = source.indexOf('  function openDetail(');
const detailEnd = source.indexOf('  function renderDetail(', detailStart);
const host = { innerHTML: '' };
const openDetail = new Function('$', 'window', 'apiGet', 'stopPoll', 'loading', 'renderDetail', 'scheduleDetailPoll', 'errorState', `var activeRunId = null, detailRequestSeq = 0, detailSignature = ''; ${source.slice(detailStart, detailEnd)}; return openDetail;`)(() => host, win, async () => ({ data: { id: 991, is_terminal: true } }), () => {}, () => {}, () => {}, () => {}, () => {});
openDetail(991);
assert.equal(win.location.hash, '#sec-detail');
await Promise.resolve();
win.location.hash = '#sec-new';
openDetail(991, { background: true });
await Promise.resolve();
assert.equal(win.location.hash, '#sec-new');

// Visibility detail renders Markdown headings, lists, and GFM tables safely without allowing raw HTML injection.
const detailFnStart = source.indexOf('    function formatAnswerInline(');
const detailFnEnd = source.indexOf('    var answerHtml =', detailFnStart);
assert.ok(detailFnStart > 0 && detailFnEnd > detailFnStart, 'renderAnswerMarkdown helper must exist');
const esc = (s) => String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const renderAnswerMarkdown = new Function('esc', `${source.slice(detailFnStart, detailFnEnd)}; return renderAnswerMarkdown;`)(esc);
const mdHtml = renderAnswerMarkdown('### 一、核心对比\n\n| 项目 | 价格 |\n| :--- | :--- |\n| **甲** | 170万起 |\n\n- 要点 <script>alert(1)</script>');
assert.match(mdHtml, /<h3>一、核心对比<\/h3>/);
assert.match(mdHtml, /<table><thead><tr><th>项目<\/th><th>价格<\/th><\/tr><\/thead><tbody><tr><td><strong>甲<\/strong><\/td><td>170万起<\/td><\/tr><\/tbody><\/table>/);
assert.doesNotMatch(mdHtml, /<script>/);
assert.match(mdHtml, /&lt;script&gt;alert\(1\)&lt;\/script&gt;/);

// Standalone page nav exposes syncProjectSummary and visibility page updates sidebar cache from live projects.
const navSource = readFileSync(new URL('../../public/geo-page-navigation.js', import.meta.url), 'utf8');
assert.match(navSource, /syncProjectSummary:\s*function\s*\(project\)/);
assert.match(source, /window\.GEO_PAGE_NAV\.syncProjectSummary\(selectedProject\)/);

console.log('Monitoring navigation preserves mounted form/progress and legacy anchors; detail Markdown rendering and sidebar sync verified.');
