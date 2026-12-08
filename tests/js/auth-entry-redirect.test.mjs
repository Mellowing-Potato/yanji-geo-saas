import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import { readEntrySource } from './helpers/entry-source.mjs';
const src=readEntrySource();
const extract=name=>{const start=src.indexOf(`  ${name==='bootstrap'?'async ':''}function ${name}(`);return src.slice(start,src.indexOf('\n  }',start)+4)};
let redirected='',visible='',message={textContent:''},status=401;const store=new Map();
const deps={window:{location:{href:'https://app.example.test/#result/47',replace:url=>redirected=url}},config:{accountLoginUrl:'https://account.example.test/login'},sessionStorage:{getItem:k=>store.get(k),setItem:(k,v)=>store.set(k,v),removeItem:k=>store.delete(k)},fetch:async()=>({status,ok:status===200,json:async()=>({})}),showState:s=>visible=s,elements:{errorMessage:message},persistSession:()=>{},state:{},syncAccountHeader:()=>{},applyManualPublishVisibility:()=>{},restoreWorkspaceProjects:async()=>{},setActiveWorkspaceView:()=>{},currentWorkspaceRoute:()=>'projects',loadSkills:async()=>{}};
deps.workspaceModulesReady = Promise.resolve();
const bootstrap=new Function(...Object.keys(deps),'let bootstrapPending=false, projectsReady=false;'+extract('accountLoginUrl')+extract('bootstrap')+';return bootstrap;')(...Object.values(deps));
await bootstrap();assert.equal(new URL(redirected).searchParams.get('redirect_to'),deps.window.location.href);assert.notEqual(visible,'signedOutState');
// Return to the homepage and click again within a minute: still sign in normally.
redirected='';await bootstrap();assert(redirected);assert.notEqual(visible,'errorState');
// Browsers can retain the old release's guard value. It must not block entry.
store.set('geo_auth_redirect_at',String(Date.now()));redirected='';await bootstrap();assert(redirected);assert(!store.has('geo_auth_redirect_at'));
status=200;await bootstrap();assert.equal(visible,'workspaceState');assert(!store.has('geo_auth_redirect_at'));
status=503;redirected='';await bootstrap();assert.equal(visible,'errorState');assert.equal(redirected,'');
store.clear();status=419;await bootstrap();assert(redirected);

// Desktop portable mode: fresh browser (401 on session-login) exchanges loopback
// session directly in-place on #connectingState without flashing /login -> /local-start.
{
  const fetchCalls = [];
  let desktopRedirected = '';
  let desktopVisible = '';
  let desktopResponses = [
    { status: 401, ok: false, json: async () => ({}) },
    { status: 200, ok: true, json: async () => ({ token: 'loopback-ok', user: { id: 1 }, tenant: { id: 1 } }) },
  ];
  const desktopDeps = {
    ...deps,
    window: { location: { href: 'http://127.0.0.1:8001/', replace: url => { desktopRedirected = url; } } },
    config: { desktopMode: true, accountLoginUrl: 'http://127.0.0.1:8001/login' },
    fetch: async (url, opts) => {
      fetchCalls.push({ url, opts });
      return desktopResponses.shift();
    },
    showState: s => { desktopVisible = s; },
  };
  const desktopBootstrap = new Function(
    ...Object.keys(desktopDeps),
    'let bootstrapPending=false, projectsReady=false;' + extract('accountLoginUrl') + extract('bootstrap') + ';return bootstrap;',
  )(...Object.values(desktopDeps));

  await desktopBootstrap();
  assert.equal(desktopRedirected, '', 'Desktop mode must enter workspace in-place without flashing /login -> /local-start');
  assert.equal(desktopVisible, 'workspaceState');
  assert.equal(fetchCalls.length, 2);
  assert.equal(fetchCalls[0].url, '/api/v1/auth/session-login');
  assert.equal(fetchCalls[1].url, '/api/v1/auth/local-start');
  assert.equal(fetchCalls[1].opts.body, '{}');
  assert.equal(fetchCalls[1].opts.headers['Content-Type'], 'application/json');

  // If loopback exchange is rejected (e.g. 403 proxy_detected), fall back to /login -> /local-start help page.
  fetchCalls.length = 0;
  desktopRedirected = '';
  desktopVisible = '';
  desktopResponses = [
    { status: 401, ok: false, json: async () => ({}) },
    { status: 403, ok: false, json: async () => ({ error_code: 'proxy_detected' }) },
  ];
  await desktopBootstrap();
  assert.match(desktopRedirected, /\/login\?redirect_to=/, 'Desktop mode 403 proxy_detected must fall back to /login -> /local-start help screen');
}

console.log('Anonymous redirect, deep-link return, repeat entry and stale guard recovery, connected session, desktop in-place local-start and service error checks passed.');
