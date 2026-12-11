import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/geo-monitoring-schedule.js', import.meta.url), 'utf8');

class FakeNode {
  constructor(id = '') {
    this.id = id;
    this.innerHTML = '';
    this.textContent = '';
    this.value = '';
    this.placeholder = '';
    this.hidden = false;
    this.dataset = {};
    this.listeners = new Map();
  }
  addEventListener(type, fn) {
    this.listeners.set(type, fn);
  }
}

function createHarness(apiImpl) {
  const ids = [
    'projectMonitoringScheduleSection',
    'msStatusBadge',
    'msUnreadBadge',
    'msCircuitBreakerBanner',
    'msBudgetSummaryLine',
    'msConfigForm',
    'msEnabledSelect',
    'msCadenceSelect',
    'msRunVisibilitySelect',
    'msQuestionSetSelect',
    'msMaxCallsInput',
    'msUnknownThresholdInput',
    'msRunPubChecksSelect',
    'msMentionDropInput',
    'msWebhookChannelSelect',
    'msWebhookUrlInput',
    'msSaveButton',
    'msResetBreakerButton',
    'msClearWebhookButton',
    'msStatusMessage',
    'msAlertsList',
    'msReloadButton',
    'msRunNowButton',
  ];
  const nodes = new Map(ids.map((id) => [id, new FakeNode(id)]));
  const requests = [];

  const GEO = {
    state: {
      session: { tenant: { id: 10 }, user: { id: 100 } },
      selectedProject: { id: 42 },
    },
    api: async (url, opts = {}) => {
      requests.push({ url, opts });
      return apiImpl(url, opts);
    },
    escapeHtml: (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])),
    setMessage: (node, text, variant = 'neutral') => {
      if (!node) return;
      node.textContent = text;
      node.dataset.variant = variant;
    },
    registerViewLoader: () => {},
  };

  const context = vm.createContext({
    window: { GEO },
    document: {
      readyState: 'complete',
      getElementById: (id) => nodes.get(id) || null,
    },
    console,
    Number,
    String,
    Boolean,
    Array,
    Object,
    JSON,
    Promise,
  });
  vm.runInContext(source, context);

  return { GEO, nodes, requests };
}

const brokenPayload = {
  project_id: 42,
  schedule: {
    enabled: true,
    cadence: 'weekly',
    status: 'circuit_broken',
    circuit_broken_reason: '存在 2 条未解决未知监测尝试，已自动熔断暂停。',
    run_visibility_sampling: true,
    question_set_id: 7,
    max_calls_per_run: 25,
    circuit_breaker_unknown_threshold: 2,
    run_publication_drift_checks: true,
    mention_drop_threshold_pct: 15,
    webhook_channel: 'feishu',
    has_webhook: true,
    webhook_url_masked: 'https://hooks.example.com/***',
    next_run_at: null,
  },
  budget_summary: { used_today: 6, daily_max_calls: 100 },
  unresolved_unknown_runs_count: 2,
  question_sets: [{ id: 7, name: '核心问集', has_version: true }],
  unacknowledged_alerts_count: 1,
  alerts: [
    {
      id: 901,
      alert_type: 'circuit_breaker_tripped',
      severity: 'high',
      title: '定时巡检已触发未知结果熔断暂停',
      summary: '存在 2 条未解决未知监测尝试。',
      webhook_status: 'sent',
      acknowledged_at: null,
      detected_at: '2026-12-11T17:30:00+08:00',
    },
  ],
};

// 1) 渲染熔断态、脱敏 Webhook（绝不回填明文）与告警列表（零内联样式）
{
  const h = createHarness(async () => brokenPayload);
  await h.GEO.loadProjectMonitoringSchedule();

  assert.equal(h.nodes.get('msStatusBadge').textContent, '已熔断暂停');
  assert.equal(h.nodes.get('msUnreadBadge').textContent, '1 条未处理告警');
  assert.equal(h.nodes.get('msCircuitBreakerBanner').hidden, false);
  assert.match(h.nodes.get('msCircuitBreakerBanner').textContent, /自动熔断暂停/);
  assert.equal(h.nodes.get('msResetBreakerButton').hidden, false);
  assert.equal(h.nodes.get('msClearWebhookButton').hidden, false);
  assert.equal(h.nodes.get('msWebhookUrlInput').value, '', 'Webhook 输入框绝不能回填明文');
  assert.match(h.nodes.get('msWebhookUrlInput').placeholder, /https:\/\/hooks\.example\.com\/\*\*\*/);
  assert.match(h.nodes.get('msAlertsList').innerHTML, /data-ms-ack-alert="901"/);
  assert.ok(!h.nodes.get('msAlertsList').innerHTML.includes('style='), '告警列表不得包含内联样式');
}

// 2) 切换项目/工作区时必须丢弃迟到响应
{
  let resolveSlow;
  const h = createHarness(() => new Promise((r) => { resolveSlow = r; }));
  const pending = h.GEO.loadProjectMonitoringSchedule();
  h.GEO.state.selectedProject = { id: 99 };
  h.GEO.state.session.tenant.id = 20;
  resolveSlow(brokenPayload);
  const res = await pending;
  assert.equal(res, null, '切换工作区或项目后迟到响应必须被丢弃');
  assert.equal(h.nodes.get('msAlertsList').innerHTML, '', '迟到响应不得污染新项目 DOM');
}

// 3) 确认告警调用正确端点
{
  const h = createHarness(async (url) => {
    if (String(url).includes('/ack')) return { alert: { id: 901 } };
    return brokenPayload;
  });
  await h.GEO.acknowledgeProjectMonitoringAlert(901);
  assert.ok(h.requests.some((r) => r.url === '/api/v1/projects/42/monitoring-alerts/901/ack' && r.opts.method === 'POST'));
}

console.log('GEO-09 periodic monitoring & alerts client tests passed.');
