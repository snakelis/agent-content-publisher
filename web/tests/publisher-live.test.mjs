import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import test from 'node:test';
import ts from 'typescript';

test('立即交付直接应用响应状态，完整刷新尚未完成时也已锁稿并保留来源', async () => {
  const account = { id: 1, name: '测试号', platform_identifier: 'gh_test', instructions: '', revision: 1, defaults: { target: 'draft', wait_minutes: 15 }, paused: false, login: { status: 'ready' } };
  let article = { id: 1, account_id: 1, title: '测试稿', source: 'ai', revision: 1, state: 'waiting', target: 'draft', wait_minutes: 15, pause: { article: false, account: false }, assets: { word: null, cover: null }, platform: {}, execution: null, events: [], allowed_actions: ['deliver'] };
  let release;
  let refreshing = false;
  let refreshingStarted;
  const started = new Promise((resolve) => { refreshingStarted = resolve; });
  const requestPaginated = async (path) => {
    if (path === '/business/accounts') {
      if (refreshing) { refreshingStarted(); await new Promise((resolve) => { release = resolve; }); }
      return { data: [account] };
    }
    return { data: path.endsWith('/articles') ? [article] : [] };
  };
  const request = async (path, options) => {
    if (path.endsWith('/actions')) {
      assert.equal(options.body.action, 'deliver');
      assert.equal(options.body.expected_revision, 1);
      assert.ok(options.headers['Idempotency-Key']);
      article = { ...article, revision: 2, state: 'running', execution: { status: 'queued', phase: 'not_submitted', retries: 0, checks: 0 }, allowed_actions: ['delete'] };
      refreshing = true;
      return { article };
    }
    return path.endsWith('/runtime') ? { worker: { online: true }, external_execution: true } : { history: [] };
  };
  const module = { exports: {} };
  runInNewContext(ts.transpileModule(readFileSync(new URL('../src/services/business/api.ts', import.meta.url), 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText, {
    module, exports: module.exports, FormData, Date, URLSearchParams,
    require: (name) => {
      if (name === '../request') return { request, requestPaginated };
      if (name === './demo') return { demoEnabled: false, demoApi: {} };
      if (name === './requestKey') return { requestKey: () => 'test-request-key' };
      throw new Error(name);
    },
  });
  const store = module.exports.createLiveStore();
  await store.refresh(['business.account.view', 'business.article.view']);
  const delivery = store.deliver(1, 1);
  await started;
  const current = store.getArticle(1, 1);
  assert.equal(current.state, 'running');
  assert.equal(current.executionStatus, 'queued');
  assert.equal(current.source, '外部 AI');
  assert.ok(!current.allowedActions.includes('deliver'));
  assert.equal(await Promise.race([delivery.then(() => 'accepted'), new Promise((resolve) => setTimeout(() => resolve('blocked'), 200))]), 'accepted');
  release();
});

function loadStore(request, requestPaginated, location) {
  const module = { exports: {} };
  runInNewContext(ts.transpileModule(readFileSync(new URL('../src/services/business/api.ts', import.meta.url), 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText, {
    module, exports: module.exports, FormData, Date, URLSearchParams, window: { location },
    require: (name) => {
      if (name === '../request') return { request, requestPaginated };
      if (name === './demo') return { demoEnabled: false, demoApi: {} };
      if (name === './requestKey') return { requestKey: () => 'test-request-key' };
      throw new Error(name);
    },
  });
  return module.exports.createLiveStore();
}
const account = { id: 1, name: '测试号', platform_identifier: 'gh_test', instructions: '', revision: 1, defaults: { target: 'draft', wait_minutes: 15 }, paused: false, login: { status: 'ready' } };

test('公众号登录核验时间独立于执行器在线，失效原因保留供账号页显示', async () => {
  const checked = '2026-12-07T02:24:11.000000Z';
  const login = { status: 'expired', checked_at: checked, error: '公众号登录已失效，请到账号页扫码。' };
  const store = loadStore(async () => ({ worker: { online: true }, external_execution: true, history: [] }), async () => ({ data: [{ ...account, login }] }), { pathname: '/business/accounts', search: '' });
  await store.refresh(['business.account.view']);
  const snapshot = store.getSnapshot();
  assert.equal(snapshot.workerOnline, true);
  assert.equal(snapshot.accounts[0].loggedIn, false);
  assert.equal(snapshot.accounts[0].loginCheckedAt, checked);
  assert.equal(snapshot.accounts[0].loginError, login.error);
});

test('按页面取数，文章列表保留服务端分页，运维不额外加载全部文章', async () => {
  const calls = [];
  const location = { pathname: '/business/articles', search: '' };
  const request = async (path) => { calls.push(path); return path.endsWith('/runtime') ? { worker: { online: true } } : { history: [] }; };
  const paginated = async (path, options) => {
    calls.push(path);
    if (path === '/business/accounts') return { data: [account] };
    if (path.endsWith('/articles')) {
      assert.equal(options.params.per_page, 30);
      return { data: [], pagination: { current_page: options.params.page, total: 90, per_page: 30 }, meta: { state_counts: { all: 90 } } };
    }
    return { data: [], pagination: { total: 0 } };
  };
  const store = loadStore(request, paginated, location);
  await store.refresh(['business.account.view', 'business.article.view', 'business.connection.view', 'business.process.view']);
  assert.ok(!calls.some((path) => /reviews|clients|notifications|experience/.test(path)));
  assert.ok(calls.some((path) => path.endsWith('/runtime')));
  await store.setArticleQuery({ page: 2, state: 'published' });
  assert.equal(store.getSnapshot().articlePagination.current_page, 2);
  assert.equal(store.getSnapshot().articleQuery.state, 'published');
  calls.length = 0; location.pathname = '/business/operations';
  await store.refresh();
  assert.ok(calls.some((path) => path.endsWith('/operations')));
  assert.ok(!calls.some((path) => /articles|reviews|experience/.test(path)));
});
