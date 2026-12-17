import { articlePath, bodyPath, createFixtures, MINUTE } from './fixtures';
import type {
  Account,
  Article,
  ArticlePatch,
  Asset,
  DemoState,
  Fault,
  Metrics,
  Notice,
  Review,
  UploadInput,
} from './types';
export const demoEnabled = process.env.UMI_APP_DEMO === '1';
export const stateNames = {
  waiting: '等待提交公众号',
  paused: '已暂停',
  running: '正在存草稿',
  draft: '公众号草稿',
  published: '已发表',
  attention: '需要处理',
};
export const faultNames: Record<Fault, string> = {
  normal: '正常',
  editor_timeout: '编辑页超时（提交前）',
  save_unknown: '保存后结果未知',
  publish_unknown: '发表后结果未知',
  captcha: '发表前验证码',
  login: '登录过期',
  import_error: '导入缺图或空正文',
};
export const articleStateName = (a: Article, account: Account) =>
  a.importReview ? '待人工确认' : a.state === 'running'
    ? a.action === 'publish'
      ? '正在发表'
      : '正在存草稿'
    : a.state === 'waiting' && account.paused
      ? '已暂停'
      : stateNames[a.state];
export const editable = (a: Article) =>
  !a.deletedAt && !a.startedAt && (a.state === 'waiting' || a.state === 'paused');
export const localTime = (at?: number) =>
  at === undefined || at === 0
    ? '未记录'
    : new Date(at).toLocaleString('zh-CN', {
        timeZone: 'Asia/Shanghai',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
      });
export function createDemoStore(initial = createFixtures()) {
  let state = initial;
  const listeners = new Set<() => void>();
  const account = (id: number) => {
    const found = state.accounts.find((a) => a.id === id);
    if (!found) throw new Error('公众号不存在。');
    return found;
  };
  const article = (accountId: number, id: number, includeDeleted = false) => {
    account(accountId);
    const found = state.articles.find(
      (a) => a.id === id && a.accountId === accountId && (includeDeleted || !a.deletedAt),
    );
    if (!found) throw new Error('文章不存在或不属于当前公众号。');
    return found;
  };
  function commit<T>(operation: () => T): T {
    const previous = state;
    state = structuredClone(state);
    try {
      const result = operation();
      listeners.forEach((listener) => listener());
      return result;
    } catch (error) {
      state = previous;
      throw error;
    }
  }
  const log = (a: Article, text: string) => a.logs.push({ at: state.now, text });
  function notify(key: string, accountId: number, title: string, text: string, a?: Article, href?: string) {
    if (state.notices.some((n) => n.key === key)) return;
    state.notices.unshift({
      key,
      accountId,
      articleId: a?.id,
      at: state.now,
      title,
      text,
      href: href ?? (a ? articlePath(a.id, accountId) : `/business/accounts?account=${accountId}`),
      status: state.notificationFailure ? 'failed' : 'delivered',
      attempts: 1,
    });
  }
  function cancelPreview(a: Article) {
    state.notices
      .filter((n) => n.articleId === a.id && n.key.startsWith('preview:') && n.status === 'failed')
      .forEach((n) => {
        n.status = 'cancelled';
      });
  }
  function resolveNotices(matches: (notice: Notice) => boolean) {
    state.notices.filter((n) => matches(n) && !n.key.includes(':resolved:')).forEach((n) => {
      if (n.status === 'failed') n.status = 'cancelled';
      n.key += `:resolved:${state.now}`;
    });
  }
  const publicationFor = (a: Article) =>
    state.platform.find(
      (p) => p.accountId === a.accountId && (p.articleId === a.id || (a.draftId && p.draftId === a.draftId)),
    );
  function previewNotice(a: Article) {
    cancelPreview(a);
    notify(
      `preview:${a.id}:${a.revision}`,
      a.accountId,
      '新稿待预览',
      `${account(a.accountId).name}\n${a.title}\n计划：${localTime(a.deliveryAt)} 开始${a.target === 'publish' ? '正式发表' : '保存到公众号草稿'}`,
      a,
    );
  }
  function attention(a: Article, reason: string) {
    a.state = 'attention';
    a.reason = reason;
    log(a, reason);
    if (a.fault === 'login' || !account(a.accountId).loggedIn) {
      notify(
        `login:${a.accountId}`,
        a.accountId,
        '公众号需要扫码',
        '登录已失效，请到账号页扫码。尚未提交的有效文章将在恢复后继续。',
      );
    } else {
      notify(
        `issue:${a.id}:${a.revision}:${a.action}:${a.fault}`,
        a.accountId,
        '文章需要处理',
        `${a.title}\n${reason}`,
        a,
      );
    }
  }
  function publishResult(a: Article, platformId: string, publishedAt: number) {
    a.state = 'published';
    a.publishedAt = publishedAt;
    a.platformId = platformId;
    a.bodyUrl = bodyPath(a.id, a.accountId);
    a.reason = undefined;
    a.unknown = undefined;
    a.retryAt = undefined;
    cancelPreview(a);
    resolveNotices((n) => n.articleId === a.id && n.key.startsWith('issue:'));
    state.notices
      .filter((n) => n.articleId === a.id && n.status === 'failed' && !n.key.startsWith('published:'))
      .forEach((n) => {
        n.status = 'cancelled';
      });
    log(a, '已确认发表结果与正文链接（模拟）。');
    notify(
      `published:${a.id}`,
      a.accountId,
      '文章已发表',
      `${a.title}\n发表：${localTime(publishedAt)}\n正文为演示页面，尚未做内容自查。`,
      a,
      a.bodyUrl,
    );
  }
  function complete(a: Article) {
    const cfg = account(a.accountId);
    if (a.deletedAt) return;
    if (cfg.paused) {
      a.state = a.draftId ? 'draft' : 'waiting';
      return;
    }
    if (!cfg.loggedIn || a.fault === 'login') {
      cfg.loggedIn = false;
      attention(a, '公众号登录已失效，请到账号页扫码，恢复后继续尚未提交的操作。');
      return;
    }
    if (a.action === 'publish') {
      const existing = publicationFor(a);
      if (existing) {
        log(a, '本篇草稿已有发表结果，只读确认，不再次提交。');
        publishResult(a, existing.id, existing.publishedAt);
        return;
      }
    }
    if (a.fault === 'editor_timeout' && !a.submittedAt) {
      a.retryAt = a.retries < 2 ? state.now + MINUTE : undefined;
      attention(
        a,
        a.retryAt
          ? `编辑页超时，尚未提交。将在 1 分钟后进行第 ${a.retries + 1}/2 次重试。`
          : '编辑页超时，2 次自动重试已用完。可安全重试或删除重交。',
      );
      return;
    }
    if (a.fault === 'import_error' && a.action === 'import') {
      attention(a, '导入技术检查发现空正文或缺图，已停止。请核对公众号并删除重交。');
      return;
    }
    if (a.fault === 'captcha' && a.action === 'publish') {
      attention(a, '发表前遇到验证码，请在公众号人工发表，再回来同步结果。');
      return;
    }
    if (
      (a.fault === 'save_unknown' && a.action === 'import') ||
      (a.fault === 'publish_unknown' && a.action === 'publish')
    ) {
      a.submittedAt = state.now;
      a.unknown = a.action === 'import' ? 'save' : 'publish';
      a.checks = 0;
      attention(a, '尚未确认是否成功。只读核查最多 3 次，不会再次提交。');
      return;
    }
    a.submittedAt = state.now;
    if (a.action === 'import') {
      a.draftId = `demo-draft-${a.id}`;
      a.draftedAt = state.now;
      resolveNotices((n) => n.articleId === a.id && n.key.startsWith('issue:'));
      log(a, '公众号草稿已确认保存（模拟）。');
      if (a.target === 'publish') {
        a.action = 'publish';
        a.submittedAt = undefined;
        a.retries = 0;
      } else {
        a.state = 'draft';
        cancelPreview(a);
        notify(`draft:${a.id}`, a.accountId, '已存公众号草稿', `${a.title}\n本次交付目标已完成。`, a);
      }
    } else {
      const id = `demo-published-${a.id}`;
      if (!state.platform.some((p) => p.id === id))
        state.platform.push({
          id,
          accountId: a.accountId,
          articleId: a.id,
          draftId: a.draftId,
          title: a.title,
          publishedAt: state.now,
          bodyUrl: bodyPath(a.id, a.accountId),
        });
      publishResult(a, id, state.now);
    }
  }
  function dispatchDue() {
    for (const cfg of state.accounts) {
      if (
        cfg.paused ||
        state.articles.some((a) => a.accountId === cfg.id && a.state === 'running' && !a.deletedAt)
      )
        continue;
      const next = state.articles
        .filter(
          (a) =>
            a.accountId === cfg.id &&
            !a.deletedAt &&
            !a.paused &&
            a.deliveryAt <= state.now &&
            (a.state === 'waiting' || (a.state === 'draft' && a.target === 'publish')),
        )
        .sort((a, b) => a.deliveryAt - b.deliveryAt || a.id - b.id)[0];
      if (!next) continue;
      if (!state.workerOnline) {
        notify(
          'worker:offline',
          cfg.id,
          '执行器暂不可用',
          '请到运维查看，恢复后继续有效文章。',
          undefined,
          '/business/operations',
        );
        continue;
      }
      if (!cfg.loggedIn) {
        attention(next, '公众号登录已失效，请到账号页扫码。');
        continue;
      }
      next.state = 'running';
      next.startedAt ??= state.now;
      if (next.action !== (next.draftId ? 'publish' : 'import')) next.retries = 0;
      next.action = next.draftId ? 'publish' : 'import';
      next.submittedAt = undefined;
      next.reason = undefined;
      cancelPreview(next);
      log(next, next.action === 'publish' ? '开始发表已有草稿。' : '开始导入，稿件与配置已锁定。');
    }
  }
  function validateAsset(asset: Asset, kind: 'word' | 'cover') {
    if (
      !asset ||
      !Number.isFinite(asset.size) ||
      asset.size <= 0 ||
      asset.size > (kind === 'word' ? 15 : 8) * 1024 * 1024 ||
      asset.damaged ||
      !(kind === 'word' ? /\.docx$/i : /\.(png|jpe?g|webp)$/i).test(asset.name)
    )
      throw new Error(
        kind === 'word'
          ? '请提供有效的 Word 文件；演示可用样例文件。'
          : '请提供有效的 PNG、JPG 或 WebP 封面。',
      );
  }
  function validatePatch(patch: ArticlePatch) {
    if (patch.title !== undefined && !patch.title.trim()) throw new Error('标题不能为空。');
    if (patch.deliveryAt !== undefined && !Number.isFinite(patch.deliveryAt))
      throw new Error('请填写有效时间。');
    if (patch.waitMinutes !== undefined && (!Number.isFinite(patch.waitMinutes) || patch.waitMinutes < 0))
      throw new Error('等待时长不能小于 0。');
    if (patch.cover) validateAsset(patch.cover, 'cover');
  }
  function metrics(ids: number[]): Metrics {
    return {
      at: state.now,
      readers: 1200 + ids.reduce((sum, id) => sum + id * 29, 0),
      likes: 46 + ids.length,
      shares: 23,
      favorites: 35,
    };
  }
  return {
    getSnapshot: () => state,
    subscribe: (listener: () => void) => {
      listeners.add(listener);
      return () => {
        listeners.delete(listener);
      };
    },
    getArticle: (accountId: number, id: number) => article(accountId, id),
    list: (accountId: number) => {
      account(accountId);
      return state.articles.filter((a) => a.accountId === accountId && !a.deletedAt);
    },
    selectAccount: (id: number) =>
      commit(() => {
        account(id);
        state.selectedAccountId = id;
      }),
    reset: () => {
      state = createFixtures();
      listeners.forEach((listener) => listener());
    },
    upload: (accountId: number, input: UploadInput, existingId?: number) =>
      commit(() => {
        const cfg = account(accountId);
        const requestKey = input.requestId
          ? `${accountId}:${input.clientId ?? 'manual'}:${input.requestId}`
          : undefined;
        const client =
          input.clientId === undefined
            ? undefined
            : state.clients.find((c) => c.id === input.clientId && c.accountId === accountId && c.active);
        if (input.clientId !== undefined && !client) throw new Error('AI 凭据未授权当前公众号或已经撤销。');
        if (requestKey && state.requests[requestKey]) {
          if (existingId !== undefined && existingId !== state.requests[requestKey])
            throw new Error('同次请求不能指向另一篇文章。');
          return article(accountId, state.requests[requestKey]);
        }
        validateAsset(input.word, 'word');
        validateAsset(input.cover, 'cover');
        validatePatch(input);
        let a: Article;
        if (existingId !== undefined) {
          a = article(accountId, existingId);
          if (!editable(a)) throw new Error('当前阶段已锁定稿件，请人工清理公众号后删除重交。');
          cancelPreview(a);
          a.revision++;
          a.word = input.word;
          a.cover = input.cover;
          a.title = input.title.trim();
          a.target = input.target ?? a.target;
          a.waitMinutes = input.waitMinutes ?? a.waitMinutes;
          a.paused = false;
          a.state = 'waiting';
          a.uploadedAt = state.now;
        } else {
          a = {
            id: state.nextId++,
            accountId,
            title: input.title.trim(),
            word: input.word,
            cover: input.cover,
            source: client ? `${client.name} · 模拟交稿` : '人工 · 模拟上传',
            revision: 1,
            state: 'waiting',
            paused: false,
            action: 'import',
            target: input.target ?? cfg.target,
            waitMinutes: input.waitMinutes ?? cfg.waitMinutes,
            deliveryAt: 0,
            uploadedAt: state.now,
            fault: 'normal',
            retries: 0,
            checks: 0,
            logs: [],
            metrics: [],
          };
          state.articles.unshift(a);
        }
        a.deliveryAt = input.deliveryAt ?? state.now + a.waitMinutes * MINUTE;
        if (client) {
          client.lastAt = state.now;
          client.lastDeliveryAt = state.now;
          client.error = undefined;
        }
        if (requestKey) state.requests[requestKey] = a.id;
        log(a, existingId === undefined ? '系统收稿成功。' : 'Word 重新交付成功，沿用原记录，旧安排已失效。');
        previewNotice(a);
        return a;
      }),
    patch: (accountId: number, id: number, patch: ArticlePatch) =>
      commit(() => {
        const a = article(accountId, id);
        if (!editable(a)) throw new Error('已经开始公众号执行，不能再修改稿件与配置。');
        validatePatch(patch);
        Object.assign(a, patch);
        a.title = a.title.trim();
        a.revision++;
        log(a, '已更新本篇配置；未明确修改时保留原交付时间。');
        const pending = state.notices.find(
          (n) => n.articleId === a.id && n.key.startsWith('preview:') && n.status === 'failed',
        );
        if (pending)
          pending.text = `${account(a.accountId).name}\n${a.title}\n计划：${localTime(a.deliveryAt)} 开始${a.target === 'publish' ? '正式发表' : '保存到公众号草稿'}`;
      }),
    pause: (accountId: number, id: number, paused: boolean) =>
      commit(() => {
        const a = article(accountId, id);
        if (!editable(a)) throw new Error('此阶段不能暂停或恢复改稿。');
        a.paused = paused;
        a.state = paused ? 'paused' : 'waiting';
        log(a, paused ? '单篇已暂停。' : '单篇已恢复，保留原时间。');
        if (paused) cancelPreview(a);
        else dispatchDue();
      }),
    deliver: (accountId: number, id: number) =>
      commit(() => {
        const a = article(accountId, id);
        if (account(accountId).paused || a.paused || a.state !== 'waiting')
          throw new Error('请先解除暂停，并确认文章尚未开始执行。');
        a.deliveryAt = state.now;
        log(a, '用户要求立即交付。');
        dispatchDue();
      }),
    schedulePublish: (accountId: number, id: number, at: number) =>
      commit(() => {
        const a = article(accountId, id);
        if (a.state !== 'draft') throw new Error('只有已确认的公众号草稿可以安排发表。');
        if (!Number.isFinite(at)) throw new Error('时间无效。');
        a.target = 'publish';
        a.deliveryAt = at;
        log(a, `安排已有草稿于 ${localTime(at)} 开始发表。`);
        dispatchDue();
      }),
    confirmImport: (accountId: number, id: number, at: number, draftId: string, revision: number) =>
      commit(() => {
        const a = article(accountId, id);
        if (!a.importReview || a.draftId !== draftId || a.revision !== revision || a.paused || account(accountId).paused)
          throw new Error('当前不能确认，请重新核对草稿和账号状态。');
        if (!Number.isFinite(at)) throw new Error('时间无效。');
        a.importReview = false;
        a.reason = undefined;
        a.state = 'draft';
        a.revision++;
        a.target = 'publish';
        a.deliveryAt = at;
        resolveNotices((n) => n.articleId === a.id && n.key.startsWith('issue:'));
        log(a, '已人工确认正文差异，安排发表已有草稿。');
        dispatchDue();
      }),
    retry: (accountId: number, id: number) =>
      commit(() => {
        const a = article(accountId, id);
        if (a.state !== 'attention' || a.submittedAt || a.fault !== 'editor_timeout')
          throw new Error('当前结果不能安全重试，请按提示核对，不要重复提交。');
        a.state = 'waiting';
        a.retries = 0;
        a.retryAt = undefined;
        a.reason = undefined;
        a.fault = 'normal';
        resolveNotices((n) => n.articleId === a.id && n.key.startsWith('issue:'));
        dispatchDue();
      }),
    remove: (accountId: number, id: number) =>
      commit(() => {
        const a = article(accountId, id);
        a.deletedAt = state.now;
        a.retryAt = undefined;
        cancelPreview(a);
        state.notices
          .filter((n) => n.articleId === a.id && n.status === 'failed')
          .forEach((n) => {
            n.status = 'cancelled';
          });
        if (!a.startedAt && !a.platformId && !a.draftId) {
          a.word = undefined;
          a.cover = undefined;
        }
        log(a, '系统记录已删除；已提交的平台事实仍保留，不恢复业务记录。');
      }),
    injectFault: (accountId: number, id: number, fault: Fault) =>
      commit(() => {
        const a = article(accountId, id);
        if (a.state === 'published') throw new Error('已发表文章不再执行，不能注入发表故障。');
        a.fault = fault;
      }),
    advance: (minutes = 1) =>
      commit(() => {
        if (!Number.isInteger(minutes) || minutes < 0 || minutes > 1440)
          throw new Error('每次快进应在 0 到 1440 分钟以内。');
        dispatchDue();
        for (let i = 0; i < minutes; i++) {
          state.now += MINUTE;
          const running = state.articles.filter((a) => !a.deletedAt && a.state === 'running');
          for (const a of state.articles.filter((a) => a.state === 'attention')) {
            if (a.unknown && a.checks < 3 && state.workerOnline) {
              a.checks++;
              log(a, `第 ${a.checks}/3 次只读核查：尚未确认结果，未再次提交。`);
              if (a.checks === 3) {
                a.reason =
                  a.unknown === 'save'
                    ? '3 次只读核查仍未知。请核对并人工清理公众号，删除后重交。'
                    : '3 次只读核查仍未知。请人工核对，必要时人工发表后同步。';
                const pending = state.notices.find(
                  (n) => n.articleId === a.id && n.key.startsWith('issue:') && n.status === 'failed',
                );
                if (pending) pending.text = `${a.title}\n${a.reason}`;
              }
            }
            if (a.deletedAt) continue;
            if (
              a.retryAt !== undefined &&
              a.retryAt <= state.now &&
              !account(a.accountId).paused &&
              !a.paused
            ) {
              a.retryAt = undefined;
              a.retries++;
              a.state = 'waiting';
            }
          }
          if (state.workerOnline) running.forEach(complete);
          for (const n of state.notices.filter((n) => n.status === 'failed' && n.attempts < 3)) {
            n.attempts++;
            if (!state.notificationFailure) n.status = 'delivered';
          }
          dispatchDue();
        }
      }),
    updateAccount: (
      id: number,
      patch: Partial<
        Pick<Account, 'instructions' | 'waitMinutes' | 'target' | 'paused'>
      >,
    ) =>
      commit(() => {
        validatePatch(patch);
        Object.assign(account(id), patch);
        dispatchDue();
      }),
    restoreLogin: (id: number) =>
      commit(() => {
        const cfg = account(id);
        cfg.loggedIn = true;
        resolveNotices((n) => n.key === `login:${id}`);
        for (const a of state.articles.filter(
          (a) =>
            a.accountId === id &&
            !a.deletedAt &&
            a.state === 'attention' &&
            !a.unknown &&
            (a.fault === 'login' || a.reason?.includes('登录已失效')),
        )) {
          a.fault = 'normal';
          a.state = a.draftId ? 'draft' : a.paused ? 'paused' : 'waiting';
          a.reason = undefined;
        }
        dispatchDue();
      }),
    setEnvironment: (patch: Partial<Pick<DemoState, 'workerOnline' | 'notificationFailure'>>) =>
      commit(() => {
        if (patch.workerOnline && !state.workerOnline)
          resolveNotices((n) => n.key === 'worker:offline');
        Object.assign(state, patch);
        dispatchDue();
      }),
    simulateManualPublication: (accountId: number, id: number) =>
      commit(() => {
        const a = article(accountId, id);
        if (!a.draftId || a.state === 'published' || a.state === 'running' || a.unknown === 'save')
          throw new Error('请先确认草稿存在，且当前没有正在提交的操作。');
        if (!publicationFor(a))
          state.platform.push({
            id: `demo-manual-${id}`,
            accountId,
            articleId: id,
            draftId: a.draftId,
            title: a.title,
            publishedAt: state.now,
            bodyUrl: bodyPath(id, accountId),
          });
      }),
    sync: (accountId: number, id: number, suppliedLink?: string) =>
      commit(() => {
        const a = article(accountId, id);
        if (a.importReview) throw new Error('请先人工核对公众号草稿。');
        if (a.state === 'running') throw new Error('平台操作仍在执行，请等待结果。');
        const fact = publicationFor(a);
        if (!fact) throw new Error('尚未找到属于本篇草稿的已发表结果，请先在演示控制中模拟公众号人工发表。');
        if (suppliedLink !== undefined && suppliedLink !== fact.bodyUrl)
          throw new Error('链接未与本篇平台身份匹配，未登记。演示请使用本篇的模拟正文链接。');
        publishResult(a, fact.id, fact.publishedAt);
      }),
    receipt: (accountId: number, id: number, revision: number) =>
      commit(() => {
        const a = article(accountId, id, true);
        if (revision !== a.revision || !a.startedAt) throw new Error('回执不属于本次执行。');
        a.platformId ??= `demo-late-${id}`;
        log(a, '收到迟到的平台事实；删除标记保持不变，未重新执行。');
      }),
    collect: (accountId: number, ids: number[], fail = false) =>
      commit(() => {
        const cfg = account(accountId);
        const selected = ids.map((id) => article(accountId, id));
        if (selected.some((a) => a.state !== 'published')) throw new Error('仅对已发表文章采集数据。');
        if (ids.length === 0)
          cfg.metrics.unshift({
            ...metrics([accountId]),
            ...(fail ? { error: '模拟采集失败，旧成功数据保留。' } : {}),
          });
        else
          selected.forEach((a) =>
            a.metrics.unshift({
              ...metrics([a.id]),
              ...(fail ? { error: '模拟采集失败，旧成功数据保留。' } : {}),
            }),
          );
      }),
    syncHistory: (accountId: number, from: number, to: number) =>
      commit(() => {
        account(accountId);
        if (!Number.isFinite(from) || !Number.isFinite(to) || from > to)
          throw new Error('请选择有效日期范围。');
        let count = 0;
        for (const p of state.platform.filter(
          (p) => p.accountId === accountId && p.publishedAt >= from && p.publishedAt <= to,
        )) {
          const existing = state.articles.find(
            (a) =>
              a.accountId === accountId &&
              (a.platformId === p.id ||
                (p.articleId !== undefined && a.id === p.articleId) ||
                (p.draftId !== undefined && a.draftId === p.draftId)),
          );
          if (existing) {
            if (!existing.deletedAt && existing.state !== 'published' && existing.state !== 'running')
              publishResult(existing, p.id, p.publishedAt);
            continue;
          }
          const id = state.nextId++;
          state.articles.unshift({
            id,
            accountId,
            title: p.title,
            source: '平台历史 · 模拟同步',
            revision: 1,
            target: 'publish',
            waitMinutes: 0,
            deliveryAt: p.publishedAt,
            state: 'published',
            paused: false,
            action: 'publish',
            platformId: p.id,
            bodyUrl: bodyPath(id, accountId),
            publishedAt: p.publishedAt,
            fault: 'normal',
            retries: 0,
            checks: 0,
            logs: [{ at: state.now, text: '历史同步，无系统原稿和生产节点。' }],
            metrics: [],
          });
          count++;
        }
        return count;
      }),
    saveReview: (accountId: number, input: Pick<Review, 'title' | 'content' | 'articleIds'>, id?: number) =>
      commit(() => {
        account(accountId);
        if (!input.title.trim() || !input.content.trim()) throw new Error('请填写复盘标题与内容。');
        input.articleIds.forEach((articleId) => article(accountId, articleId));
        const existing =
          id === undefined ? undefined : state.reviews.find((r) => r.id === id && r.accountId === accountId);
        if (id !== undefined && !existing) throw new Error('复盘不存在或不属于当前账号。');
        if (existing) Object.assign(existing, input, { at: state.now, source: '人工 · 模拟维护' });
        else
          state.reviews.unshift({
            ...input,
            id: state.nextId++,
            accountId,
            at: state.now,
            source: '人工 · 模拟维护',
          });
      }),
    saveExperience: (content: string) =>
      commit(() => {
        if (!content.trim()) throw new Error('经验内容不能为空。');
        state.experience = { content, at: state.now, source: '人工 / AI · 模拟维护' };
      }),
    resend: (accountId: number, key: string) =>
      commit(() => {
        const n = state.notices.find((n) => n.accountId === accountId && n.key === key);
        if (!n || n.status !== 'failed') throw new Error('只有当前账号发送失败的通知可重发。');
        n.attempts++;
        n.status = state.notificationFailure ? 'failed' : 'delivered';
      }),
    updateClient: (accountId: number, id: number, active: boolean) =>
      commit(() => {
        const c = state.clients.find((c) => c.accountId === accountId && c.id === id);
        if (!c) throw new Error('接入不属于当前公众号。');
        c.active = active;
      }),
    createClient: (accountId: number, name: string) =>
      commit(() => {
        account(accountId);
        if (!name.trim()) throw new Error('请填写 AI 实例名称。');
        const client = { id: state.nextId++, accountId, name: name.trim(), active: true };
        state.clients.push(client);
        return client;
      }),
    readBootstrap: (accountId: number, clientId: number) =>
      commit(() => {
        const cfg = account(accountId);
        const client = state.clients.find((c) => c.id === clientId && c.accountId === accountId && c.active);
        if (!client) throw new Error('凭据未授权当前公众号。');
        client.lastAt = state.now;
        return {
          account: cfg,
          rulesVersion: 'design-2026-12-03',
          implemented: false,
          transport: '仅内存演示',
        };
      }),
  };
}
export const demoApi = createDemoStore();
export type DemoApi = ReturnType<typeof createDemoStore>;
export const latestMetrics = (list: Metrics[]) => list.find((m) => !m.error);
export const noticeStatus: Record<Notice['status'], string> = {
  delivered: '已送达（模拟）',
  failed: '发送失败',
  cancelled: '已失效',
  queued: '等待发送',
};
