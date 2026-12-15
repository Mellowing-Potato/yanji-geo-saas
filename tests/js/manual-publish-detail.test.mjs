import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const source = fs.readFileSync(path.resolve(here, '../../public/geo-manual-publish.js'), 'utf8');
const styles = fs.readFileSync(path.resolve(here, '../../public/geo-manual-publish.css'), 'utf8');

test('详情页从接口顶层读取允许的下一状态', () => {
  assert.match(source, /Array\.isArray\(j\.allowed_next\)\s*\?\s*j\.allowed_next\s*:\s*\[\]/);
  assert.doesNotMatch(source, /p\.allowed_next/);
});

test('同一发布单加载中会忽略重复详情请求并保持详情区高度', () => {
  assert.match(source, /if \(detailLoadingId === id\) return;/);
  assert.match(source, /host\.style\.minHeight = retainedHeight \+ 'px'/);
  assert.match(source, /\.finally\(function \(\) \{[\s\S]*detailLoadingId = null;/);
});

test('流转记录的起止状态都使用中文状态标签', () => {
  assert.match(source, /t\.from_status \? statusPill\(t\.from_status\) : '—'/);
  assert.match(source, /statusPill\(t\.to_status\)/);
});

test('完成表单的 hidden 属性不会被 grid 样式覆盖', () => {
  assert.match(styles, /\.mp \[hidden\]\s*\{\s*display:\s*none\s*!important;/);
});

test('异常结束与重新打开会先收集原因并写入流转记录', () => {
  assert.match(source, /var terminalStatuses = \['failed', 'skipped', 'cancelled'\]/);
  assert.match(source, /st === 'ready' && isReopen/);
  assert.match(source, /id="transitionReasonForm" hidden/);
  assert.match(source, /请填写原因，作为流转记录。/);
  assert.match(source, /if \(resultNote\) payload\.result_note = resultNote/);
});

test('草稿与待发态展示一键复制与顶部「开始发布（进入进行中）」快捷流转（不绕过待发风险闸门）', async () => {
  assert.match(source, /\['draft',\s*'ready',\s*'in_progress'\]\.indexOf\(p\.status\) !== -1/);
  assert.match(source, /id="quickStartPublishBtn"/);

  const fnStart = source.indexOf('  function startPublishFlow(');
  assert.ok(fnStart > 0, 'startPublishFlow helper must exist');
  const fnEnd = source.indexOf('  function doTransition(', fnStart);
  assert.ok(fnEnd > fnStart, 'startPublishFlow must precede doTransition');

  const calls = [];
  const msgNode = { textContent: '', className: '' };
  const btnNode = { disabled: false };
  let reloaded = 0;
  let detailShown = 0;

  const startFlow = new Function(
    '$', 'apiPost', 'loadList', 'showDetail', 'getRev', 'setRev',
    `var currentRevision = getRev();
     ${source.slice(fnStart, fnEnd).replace(/currentRevision/g, 'currentRevision')}
     return function(p, id) { currentRevision = getRev(); var res = startPublishFlow(p, id); return Promise.resolve(res).then(function () { setRev(currentRevision); }); };`,
  );

  let rev = 1;
  const run = startFlow(
    (sel) => (sel === '#quickStartPublishBtn' ? btnNode : sel === '#quickStartPublishMsg' ? msgNode : null),
    async (path, body) => {
      calls.push({ path, body });
      return { data: { revision: body.revision + 1 } };
    },
    () => { reloaded++; },
    () => { detailShown++; },
    () => rev,
    (v) => { rev = v; },
  );

  const pub = { id: 12, status: 'draft' };
  await run(pub, 12);
  await new Promise((r) => setTimeout(r, 10));
  assert.deepEqual(calls, [
    { path: '/api/v1/manual-publications/12/transition', body: { target_status: 'ready', revision: 1 } },
    { path: '/api/v1/manual-publications/12/transition', body: { target_status: 'in_progress', revision: 2 } },
  ]);
  assert.equal(reloaded, 1);
  assert.equal(detailShown, 1);

  // Ready publication goes directly to in_progress in 1 step
  calls.length = 0;
  btnNode.disabled = false;
  rev = 4;
  await run({ id: 15, status: 'ready' }, 15);
  await new Promise((r) => setTimeout(r, 10));
  assert.deepEqual(calls, [
    { path: '/api/v1/manual-publications/15/transition', body: { target_status: 'in_progress', revision: 4 } },
  ]);
});
