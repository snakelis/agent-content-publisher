import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runInNewContext } from 'node:vm';
import test from 'node:test';
import ts from 'typescript';
import dayjs from 'dayjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../src/services/business');
const modules = new Map();
function load(name) {
  const path = resolve(root, name);
  if (modules.has(path)) return modules.get(path).exports;
  const module = { exports: {} };
  modules.set(path, module);
  runInNewContext(
    ts.transpileModule(readFileSync(path, 'utf8'), {
      compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
    }).outputText,
    {
      module,
      exports: module.exports,
      require: (dependency) =>
        dependency === 'dayjs' ? { __esModule: true, default: dayjs } : load(`${dependency}.ts`),
      process: { env: {} },
      structuredClone,
      Date,
      Set,
    },
    { filename: path },
  );
  return module.exports;
}
const { createDemoStore, latestMetrics, demoEnabled } = load('demo.ts');
const { MINUTE, DEMO_START, exampleWord, exampleCover } = load('fixtures.ts');
const input = (overrides = {}) => ({
  title: '一篇新的演示文章',
  word: { ...exampleWord },
  cover: { ...exampleCover },
  ...overrides,
});
const cleanStore = () => {
  const api = createDemoStore();
  for (const a of api.list(1)) api.remove(1, a.id);
  for (const a of api.list(2)) api.remove(2, a.id);
  return api;
};

test('正文异常草稿需人工确认，且只发表已保存的草稿', () => {
  const api = createDemoStore();
  const draft = api.list(1).find((a) => a.importReview);
  assert.ok(draft);
  api.advance(3);
  assert.equal(api.list(1).find((a) => a.id === draft.id).state, 'attention');
  const at = api.getSnapshot().now + MINUTE;
  assert.throws(() => api.schedulePublish(1, draft.id, at));
  assert.throws(() => api.sync(1, draft.id));
  assert.throws(() => api.confirmImport(1, draft.id, at, draft.draftId, draft.revision + 1));
  api.confirmImport(1, draft.id, at, draft.draftId, draft.revision);
  api.advance(4);
  const result = api.list(1).find((a) => a.id === draft.id);
  assert.equal(result.state, 'published');
  assert.equal(result.draftId, draft.draftId);
});

test('E01/E02 首次收稿完整、可防重；坏稿拒绝且失败更新不覆盖旧稿', () => {
  const api = cleanStore();
  const a = api.upload(1, input({ requestId: 'once' }));
  assert.equal(a.deliveryAt, DEMO_START + 15 * MINUTE);
  assert.equal(api.upload(1, input({ requestId: 'once' })).id, a.id);
  assert.equal(api.list(1).length, 1);
  const snapshot = JSON.stringify(api.getSnapshot());
  assert.throws(
    () => api.upload(1, input({ word: { name: '坏稿.docx', size: 30, damaged: true } }), a.id),
    /有效/,
  );
  assert.equal(JSON.stringify(api.getSnapshot()), snapshot);
  assert.throws(() => api.upload(1, input({ cover: { name: '封面.exe', size: 1 } })), /封面/);
  assert.throws(() => api.upload(1, input({ word: { name: '旧格式.doc', size: 100 } })), /Word/);
  assert.throws(() => api.upload(1, input({ word: { name: '超大.docx', size: 15 * 1024 * 1024 + 1 } })), /Word/);
  assert.throws(() => api.upload(1, input({ cover: { name: '超大.png', size: 8 * 1024 * 1024 + 1 } })), /封面/);
  assert.throws(() => api.upload(1, input({ title: ' ' })), /标题/);
  assert.throws(() => api.upload(1, input({ deliveryAt: Number.NaN })), /时间/);
});

test('E03/E04 本篇字段权威，局部修改保留时间，重交沿用原记录和时长', () => {
  const api = cleanStore();
  const a = api.upload(1, input());
  const oldTime = a.deliveryAt;
  api.advance(5);
  api.patch(1, a.id, { title: '只改标题', cover: { name: '新版.png', size: 100 } });
  assert.equal(api.getArticle(1, a.id).deliveryAt, oldTime);
  api.updateAccount(1, { waitMinutes: 30, target: 'publish' });
  api.advance(2);
  api.pause(1, a.id, true);
  api.upload(1, input({ title: '修改后的正文' }), a.id);
  const latest = api.getArticle(1, a.id);
  assert.equal(latest.id, a.id);
  assert.equal(latest.deliveryAt, DEMO_START + 22 * MINUTE);
  assert.equal(latest.waitMinutes, 15);
  assert.equal(latest.target, 'draft');
  for (const field of ['original', 'appreciation', 'author', 'appreciationAccount', 'originalityCategory']) {
    assert.equal(field in latest, false);
  }
  assert.equal(latest.paused, false);
  const explicit = DEMO_START + 35 * MINUTE;
  api.upload(1, input({ deliveryAt: explicit }), a.id);
  assert.equal(api.getArticle(1, a.id).deliveryAt, explicit);
});

test('E05 账号暂停仍接稿，单篇暂停独立，恢复保留原时间', () => {
  const api = cleanStore();
  api.updateAccount(1, { paused: true });
  const a = api.upload(1, input());
  const b = api.upload(1, input({ title: '第二篇' }));
  api.pause(1, a.id, true);
  api.advance(20);
  assert.equal(api.getArticle(1, b.id).state, 'waiting');
  api.updateAccount(1, { paused: false });
  assert.equal(api.getArticle(1, b.id).state, 'running');
  assert.equal(api.getArticle(1, a.id).state, 'paused');
  api.advance(1);
  api.pause(1, a.id, false);
  assert.equal(api.getArticle(1, a.id).deliveryAt, DEMO_START + 15 * MINUTE);
  assert.equal(api.getArticle(1, a.id).state, 'running');
});

test('E06/E07 到点执行锁稿，草稿完成，定时发表不重新导入', () => {
  const api = cleanStore();
  const a = api.upload(1, input());
  api.deliver(1, a.id);
  assert.equal(api.getArticle(1, a.id).state, 'running');
  assert.throws(() => api.patch(1, a.id, { title: '太晚了' }), /不能再修改/);
  assert.throws(() => api.upload(1, input(), a.id), /锁定/);
  api.advance(1);
  let current = api.getArticle(1, a.id);
  assert.equal(current.state, 'draft');
  const draftedAt = current.draftedAt;
  const draftId = current.draftId;
  api.schedulePublish(1, a.id, api.getSnapshot().now + 5 * MINUTE);
  assert.equal(api.getArticle(1, a.id).state, 'draft');
  api.advance(6);
  current = api.getArticle(1, a.id);
  assert.equal(current.state, 'published');
  assert.equal(current.draftId, draftId);
  assert.equal(current.draftedAt, draftedAt);
});

test('E08 直接发表只有最终完成通知，提交回执不等于发表成功', () => {
  const api = cleanStore();
  const a = api.upload(1, input({ target: 'publish' }));
  api.deliver(1, a.id);
  api.advance(1);
  assert.equal(api.getArticle(1, a.id).state, 'running');
  assert.equal(api.getArticle(1, a.id).publishedAt, undefined);
  api.advance(1);
  assert.equal(api.getArticle(1, a.id).state, 'published');
  const notices = api.getSnapshot().notices.filter((n) => n.articleId === a.id);
  assert.equal(notices.filter((n) => n.key.startsWith('draft:')).length, 0);
  assert.equal(notices.filter((n) => n.key.startsWith('published:')).length, 1);
});

test('E09 人工发表必须主动只读同步，补链核对身份；重复同步不重复通知', () => {
  const api = cleanStore();
  const a = api.upload(1, input());
  api.deliver(1, a.id);
  api.advance(1);
  assert.throws(() => api.sync(1, a.id), /尚未找到/);
  api.simulateManualPublication(1, a.id);
  assert.equal(api.getArticle(1, a.id).state, 'draft');
  assert.throws(() => api.sync(1, a.id, '/business/articles/999/body?account=2'), /匹配/);
  api.sync(1, a.id);
  api.sync(1, a.id);
  assert.equal(api.getArticle(1, a.id).state, 'published');
  assert.equal(api.getSnapshot().notices.filter((n) => n.key === `published:${a.id}`).length, 1);
});

test('E10 编辑页重试最多两次，等待不占队列；未知只核查三次', () => {
  const api = cleanStore();
  const a = api.upload(1, input({ deliveryAt: DEMO_START, target: 'publish' }));
  const b = api.upload(1, input({ title: '后续正常稿', deliveryAt: DEMO_START }));
  api.injectFault(1, a.id, 'editor_timeout');
  api.advance(8);
  assert.equal(api.getArticle(1, b.id).state, 'draft');
  assert.equal(api.getArticle(1, a.id).retries, 2);
  assert.equal(api.getArticle(1, a.id).state, 'attention');
  const unknown = api.upload(1, input({ deliveryAt: api.getSnapshot().now, target: 'publish' }));
  api.injectFault(1, unknown.id, 'publish_unknown');
  api.advance(10);
  const current = api.getArticle(1, unknown.id);
  assert.equal(current.state, 'attention');
  assert.equal(current.checks, 3);
  assert.equal(current.publishedAt, undefined);
  assert.throws(() => api.retry(1, unknown.id), /不能安全重试/);
  assert.equal(current.logs.filter((l) => l.text.includes('只读核查：')).length, 3);
});

test('E10 登录只提醒一次，恢复后有效任务继续且不改变其他账号', () => {
  const api = cleanStore();
  const a = api.upload(1, input({ deliveryAt: DEMO_START }));
  const b = api.upload(1, input({ deliveryAt: DEMO_START }));
  const c = api.upload(2, input({ deliveryAt: DEMO_START }));
  api.injectFault(1, a.id, 'login');
  api.advance(5);
  assert.equal(api.getSnapshot().notices.filter((n) => n.key === 'login:1').length, 1);
  assert.equal(api.getArticle(2, c.id).state, 'draft');
  api.restoreLogin(1);
  api.advance(4);
  assert.equal(api.getArticle(1, a.id).state, 'draft');
  assert.equal(api.getArticle(1, b.id).state, 'draft');
});

test('E11 执行前删除清文件，执行中删除保留事实，迟到回执不恢复', () => {
  const api = cleanStore();
  const a = api.upload(1, input());
  api.remove(1, a.id);
  assert.equal(api.getSnapshot().articles.find((x) => x.id === a.id).word, undefined);
  const b = api.upload(1, input({ target: 'publish' }));
  api.deliver(1, b.id);
  api.remove(1, b.id);
  api.receipt(1, b.id, b.revision);
  api.advance(5);
  const hidden = api.getSnapshot().articles.find((x) => x.id === b.id);
  assert.ok(hidden.word);
  assert.ok(hidden.deletedAt);
  assert.ok(hidden.platformId);
  assert.equal(hidden.publishedAt, undefined);
  assert.throws(() => api.getArticle(1, b.id), /不存在/);
  assert.throws(() => api.receipt(1, b.id, 0), /本次执行/);
});

test('E12/E13 同标题独立发表，按平台身份同步，删除身份不重新导入', () => {
  const api = createDemoStore();
  const title = api.getArticle(1, 3).title;
  const a = api.upload(1, input({ title, target: 'publish' }));
  api.deliver(1, a.id);
  api.advance(2);
  assert.equal(api.getArticle(1, a.id).state, 'published');
  assert.notEqual(api.getArticle(1, a.id).platformId, api.getArticle(1, 3).platformId);
  api.remove(1, 3);
  api.remove(1, a.id);
  api.syncHistory(1, 0, api.getSnapshot().now);
  assert.ok(!api.list(1).some((x) => x.id === 3 || x.id === a.id));
  const count = api.list(1).length;
  api.syncHistory(1, 0, api.getSnapshot().now);
  assert.equal(api.list(1).length, count);
  const history = api.list(1).find((x) => x.platformId === 'demo-history-2');
  assert.ok(history);
  assert.equal(history.word, undefined);
  assert.equal(history.uploadedAt, undefined);
});

test('E14 采集显式触发；失败保留旧数据，不改变文章状态', () => {
  const api = createDemoStore();
  const a = api.getArticle(1, 3);
  const before = a.metrics.length;
  api.list(1);
  api.getArticle(1, 3);
  assert.equal(api.getArticle(1, 3).metrics.length, before);
  api.collect(1, [3, 6]);
  const success = latestMetrics(api.getArticle(1, 3).metrics);
  api.collect(1, [3], true);
  assert.equal(api.getArticle(1, 3).state, 'published');
  assert.equal(latestMetrics(api.getArticle(1, 3).metrics).readers, success.readers);
  api.collect(1, []);
  api.collect(1, [], true);
  assert.equal(api.getSnapshot().accounts[0].metrics.length, 2);
  assert.throws(() => api.collect(1, [1]), /已发表/);
});

test('E15/E16 复盘关联与账号隔离、AI 独立凭据、共享经验不改变配置', () => {
  const api = createDemoStore();
  api.saveReview(1, { title: '本号复盘', content: '具体观察', articleIds: [3, 6] });
  assert.throws(
    () => api.saveReview(2, { title: '越权', content: '不能关联', articleIds: [3] }),
    /不属于/,
  );
  assert.throws(() => api.getArticle(2, 1), /不属于/);
  assert.throws(() => api.remove(2, 3), /不属于/);
  assert.throws(() => api.upload(2, input({ clientId: 1 })), /未授权/);
  api.updateClient(1, 1, false);
  assert.throws(() => api.upload(1, input({ clientId: 1 })), /撤销/);
  const config = JSON.stringify(api.getSnapshot().accounts);
  api.saveExperience('通用经验，注明来源');
  assert.equal(JSON.stringify(api.getSnapshot().accounts), config);
  const client = api.createClient(2, '另一实例');
  api.readBootstrap(2, client.id);
  assert.equal(api.getSnapshot().clients.find((c) => c.id === client.id).lastAt, DEMO_START);
  assert.equal(api.getSnapshot().clients.find((c) => c.id === 2).lastAt, undefined);
});

test('E17 通知有限重试、重交独立事件、过时预览失效；失败不挡执行', () => {
  const api = cleanStore();
  api.setEnvironment({ notificationFailure: true });
  const a = api.upload(1, input({ target: 'publish' }));
  const preview = api.getSnapshot().notices.find((n) => n.articleId === a.id);
  api.advance(5);
  assert.equal(api.getSnapshot().notices.find((n) => n.key === preview.key).attempts, 3);
  api.upload(1, input(), a.id);
  assert.equal(api.getSnapshot().notices.find((n) => n.key === preview.key).status, 'cancelled');
  api.deliver(1, a.id);
  api.advance(2);
  assert.equal(api.getArticle(1, a.id).state, 'published');
  const finalNotice = api.getSnapshot().notices.find((n) => n.key === `published:${a.id}`);
  api.setEnvironment({ notificationFailure: false });
  api.resend(1, finalNotice.key);
  assert.equal(
    api.getSnapshot().notices.find((n) => n.key === finalNotice.key).status,
    'delivered',
  );
  assert.equal(api.getSnapshot().platform.filter((p) => p.articleId === a.id).length, 1);
});

test('演示身份默认关闭，普通启动不会自行启用模拟认证', () => {
  assert.equal(demoEnabled, false);
});

test('局部修改更新待发通知而不另造一次交稿事件，重发校验账号', () => {
  const api = cleanStore();
  api.setEnvironment({ notificationFailure: true });
  const a = api.upload(1, input());
  const before = api.getSnapshot().notices.length;
  api.patch(1, a.id, { title: '修正标题', deliveryAt: DEMO_START + 30 * MINUTE });
  assert.equal(api.getSnapshot().notices.length, before);
  const notice = api.getSnapshot().notices.find((n) => n.articleId === a.id);
  assert.match(notice.text, /修正标题/);
  assert.throws(() => api.resend(2, notice.key), /当前账号/);
});

test('普通模式保留真实会话加载；只有显式演示配置才返回模拟身份', async () => {
  const path = resolve(root, '../../app.tsx');
  const output = ts.transpileModule(readFileSync(path, 'utf8'), {
    compilerOptions: {
      module: ts.ModuleKind.CommonJS,
      target: ts.ScriptTarget.ES2022,
      jsx: ts.JsxEmit.ReactJSX,
    },
  }).outputText;
  for (const enabled of [false, true]) {
    let requests = 0;
    const module = { exports: {} };
    const profile = { user: { id: 0 }, permissions: ['business.article.view'], menus: [] };
    runInNewContext(output, {
      module,
      exports: module.exports,
      require: (name) => {
        if (name === '@umijs/max')
          return { history: { location: { pathname: '/business/articles' } } };
        if (name === 'dayjs') return { __esModule: true, default: { locale() {} } };
        if (name === '../config/defaultSettings') return { __esModule: true, default: {} };
        if (name === './business/demoSession') return { demoProfile: () => profile };
        if (name === './services/business/demo') return { demoEnabled: enabled };
        if (name === './services/session')
          return {
            fetchCurrentUser: async () => {
              requests++;
              return undefined;
            },
          };
        return {};
      },
    });
    const initial = await module.exports.getInitialState();
    assert.equal(requests, enabled ? 0 : 1);
    assert.equal(Boolean(initial.currentUser), enabled);
    assert.equal(initial.permissions.length, enabled ? 1 : 0);
  }
});

test('日期选择器以北京时间读写，浏览器本地时区不改变唯一交付时刻', () => {
  const { pickerTime, pickerTimestamp } = load('time.ts');
  const at = Date.parse('2026-12-03T18:10:00+08:00');
  assert.equal(pickerTime(at).format('YYYY-MM-DD HH:mm'), '2026-12-03 18:10');
  assert.equal(pickerTimestamp(pickerTime(at)), at);
  assert.equal(
    pickerTimestamp(dayjs('2026-12-03T18:30:00')),
    Date.parse('2026-12-03T18:30:00+08:00'),
  );
});

test('删除取消所有未送达文章通知，历史同步按草稿身份补充人工发表事实', () => {
  const api = cleanStore();
  api.setEnvironment({ notificationFailure: true });
  const a = api.upload(1, input());
  api.deliver(1, a.id);
  api.advance(1);
  api.remove(1, a.id);
  assert.ok(
    api
      .getSnapshot()
      .notices.filter((n) => n.articleId === a.id)
      .every((n) => n.status === 'cancelled'),
  );
  const b = api.upload(1, input());
  api.deliver(1, b.id);
  api.advance(1);
  api.simulateManualPublication(1, b.id);
  api.syncHistory(1, 0, api.getSnapshot().now);
  assert.equal(api.getArticle(1, b.id).state, 'published');
});

test('撤销 AI 凭据后连同次请求重试也拒绝，请求身份不能改绑文章', () => {
  const api = cleanStore();
  const a = api.upload(1, input({ clientId: 1, requestId: 'same' }));
  const b = api.upload(1, input());
  assert.throws(() => api.upload(1, input({ clientId: 1, requestId: 'same' }), b.id), /另一篇/);
  api.updateClient(1, 1, false);
  assert.throws(() => api.upload(1, input({ clientId: 1, requestId: 'same' })), /撤销/);
  assert.equal(api.list(1).filter((x) => x.id === a.id).length, 1);
});

const { displayState, matchesFilter, nextAction, primaryTime, statusItems } = load(
  '../../pages/business/presentation.ts',
);
test('界面状态与筛选一致，账号暂停只改变尚未执行的展示，不丢执行中记录', () => {
  const api = createDemoStore();
  const account = { ...api.getSnapshot().accounts[0], paused: true };
  const waiting = api.getArticle(1, 1);
  assert.equal(displayState(waiting, account), 'paused');
  assert.equal(matchesFilter(waiting, account, 'waiting'), false);
  assert.equal(matchesFilter(waiting, account, 'paused'), true);
  assert.equal(displayState(api.getArticle(1, 2), account), 'draft');
  assert.equal(displayState(api.getArticle(1, 3), account), 'published');
  const list = [...api.list(1), { ...waiting, id: 99, state: 'running' }];
  const filteredIds = statusItems.flatMap((item) =>
    list.filter((a) => matchesFilter(a, account, item.key)).map((a) => a.id),
  );
  assert.equal(new Set(filteredIds).size, list.length);
  assert.equal(filteredIds.length, list.length);
});
test('需要处理展示实际原因，不将导入失败全部误报为发表结果未知', () => {
  const api = createDemoStore();
  const account = api.getSnapshot().accounts[0];
  const article = {
    ...api.getArticle(1, 1),
    state: 'attention',
    reason: '导入后发现正文缺图，尚未发表',
  };
  assert.equal(nextAction(article, account), article.reason);
  assert.match(nextAction({ ...article, reason: undefined }, account), /实际原因/);
});
test('列表区分草稿安排与实际发表，缺失节点不补造时间', () => {
  const api = createDemoStore();
  const draft = api.getArticle(1, 2);
  assert.equal(primaryTime(draft).at, draft.draftedAt);
  assert.equal(primaryTime({ ...draft, target: 'publish' }).at, draft.deliveryAt);
  const published = api.getArticle(1, 3);
  assert.equal(primaryTime(published).at, published.publishedAt);
  assert.equal(primaryTime({ ...published, publishedAt: undefined }).at, undefined);
});

test('草稿保存和后续发表分别判断提交，发表前超时仍可安全重试', () => {
  const api = cleanStore();
  const a = api.upload(1, input());
  api.deliver(1, a.id);
  api.advance(1);
  const draft = api.getArticle(1, a.id).draftId;
  api.injectFault(1, a.id, 'editor_timeout');
  api.schedulePublish(1, a.id, api.getSnapshot().now);
  api.advance(5);
  assert.equal(api.getArticle(1, a.id).state, 'attention');
  assert.equal(api.getArticle(1, a.id).retries, 2);
  assert.equal(api.getArticle(1, a.id).submittedAt, undefined);
  assert.equal(api.getArticle(1, a.id).publishedAt, undefined);
  api.retry(1, a.id);
  api.advance(1);
  assert.equal(api.getArticle(1, a.id).state, 'published');
  assert.equal(api.getArticle(1, a.id).draftId, draft);
});

test('已人工发表的同一草稿在计划到点时只同步，不再次发表', () => {
  const api = cleanStore();
  const a = api.upload(1, input());
  api.deliver(1, a.id);
  api.advance(1);
  api.schedulePublish(1, a.id, api.getSnapshot().now + 3 * MINUTE);
  api.simulateManualPublication(1, a.id);
  const fact = api.getSnapshot().platform.find((p) => p.articleId === a.id);
  api.advance(5);
  assert.equal(api.getSnapshot().platform.filter((p) => p.articleId === a.id).length, 1);
  assert.equal(api.getArticle(1, a.id).platformId, fact.id);
  assert.equal(api.getArticle(1, a.id).publishedAt, fact.publishedAt);
});

test('删除未知结果只继续原有有限只读核查，不恢复、不提交、不发新通知', () => {
  const api = cleanStore();
  const a = api.upload(1, input({ target: 'publish' }));
  api.injectFault(1, a.id, 'publish_unknown');
  api.deliver(1, a.id);
  api.advance(2);
  assert.equal(api.getArticle(1, a.id).unknown, 'publish');
  api.remove(1, a.id);
  const before = api.getSnapshot().notices.length;
  api.setEnvironment({ workerOnline: false });
  api.advance(2);
  assert.equal(api.getSnapshot().articles.find((x) => x.id === a.id).checks, 0);
  api.setEnvironment({ workerOnline: true });
  api.advance(5);
  const hidden = api.getSnapshot().articles.find((x) => x.id === a.id);
  assert.equal(hidden.checks, 3);
  assert.ok(hidden.deletedAt);
  assert.equal(hidden.publishedAt, undefined);
  assert.equal(api.list(1).some((x) => x.id === a.id), false);
  assert.equal(api.getSnapshot().platform.filter((p) => p.articleId === a.id).length, 0);
  assert.equal(api.getSnapshot().notices.length, before);
});

test('扫码和执行器恢复后旧失败通知失效，扫码链接直达对应公众号', () => {
  const api = cleanStore();
  api.setEnvironment({ notificationFailure: true });
  const a = api.upload(2, input());
  api.injectFault(2, a.id, 'login');
  api.deliver(2, a.id);
  api.advance(1);
  const login = api.getSnapshot().notices.find((n) => n.key === 'login:2');
  assert.match(login.href, /account=2/);
  api.restoreLogin(2);
  const resolved = api.getSnapshot().notices.find((n) => n.key.startsWith('login:2'));
  assert.equal(resolved.status, 'cancelled');
  api.setEnvironment({ workerOnline: false });
  api.upload(1, input({ deliveryAt: api.getSnapshot().now }));
  api.advance(0);
  api.setEnvironment({ workerOnline: true, notificationFailure: false });
  api.advance(1);
  assert.equal(api.getSnapshot().notices.find((n) => n.key.startsWith('worker:offline')).status, 'cancelled');
  assert.equal(api.getArticle(2, a.id).state, 'draft');
});

test('草稿成功取消旧错误通知，未知结果核查结束后通知给出实际下一步', () => {
  const api = cleanStore();
  api.setEnvironment({ notificationFailure: true });
  const a = api.upload(1, input());
  api.injectFault(1, a.id, 'editor_timeout');
  api.deliver(1, a.id);
  api.advance(1);
  api.retry(1, a.id);
  api.advance(1);
  assert.equal(api.getArticle(1, a.id).state, 'draft');
  assert.ok(api.getSnapshot().notices.filter((n) => n.key.startsWith(`issue:${a.id}:`)).every((n) => n.status === 'cancelled'));
  const b = api.upload(1, input());
  api.injectFault(1, b.id, 'save_unknown');
  api.deliver(1, b.id);
  api.advance(4);
  const notice = api.getSnapshot().notices.find((n) => n.articleId === b.id && n.key.startsWith('issue:'));
  assert.match(notice.text, /3 次只读核查仍未知/);
  assert.match(notice.text, /删除后重交/);
});
