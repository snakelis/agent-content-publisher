import { request, requestPaginated } from '../request';
import { demoApi, demoEnabled } from './demo';
import { requestKey } from './requestKey';
import type { Account, Article, ArticlePatch, Asset, Client, DemoState, Metrics, Review, UploadInput, ExecutionRecord } from './types';

type WireAccount = {
  id: number; name: string; platform_identifier: string; instructions: string; revision: number;
  defaults: { target: Account['target']; wait_minutes: number };
  paused: boolean; login: { status: string; qr_expires_at?: string; error?: string; checked_at?: string };
};
type WireMetric = { collected_at: string; data: { values: Record<string, number | null>; period_label: string } | null; error: string | null };
type WireArticle = {
  id: number; account_id: number; title: string; revision: number; source: string; target: Article['target']; wait_minutes: number;
  state: Article['state']; state_label?: string; action: 'import' | 'publish' | null; pause: { article: boolean; account: boolean };
  delivery_at: string | null; uploaded_at: string | null; started_at: string | null; drafted_at: string | null; published_at: string | null;
  published_date?: string; assets: { word: (Asset & { download_url: string }) | null; cover: (Asset & { download_url: string }) | null };
  platform: { draft_id: string | null; article_id: string | null; body_url: string | null };
  execution: { status: string; phase: string; submitted_at?: string; retry_at?: string; retries: number; checks: number } | null;
  issue: { code: string; message: string } | null; allowed_actions: string[];
  hints?: { code: string; article_id: number; title: string; published_at?: string; published_date?: string; body_url?: string }[];
  events: { created_at: string; message: string }[]; latest_metrics: WireMetric | null; latest_metric_attempt?: WireMetric | null;
};
type WireReview = { id: number; account_id: number; title: string; content: string; article_ids: number[]; source: string; revision: number; updated_at: string };
type WireClient = { id: number; account_id: number; name: string; kind: Client['kind']; expires_at: string; revoked_at: string | null; last_request_at: string | null; last_delivery_at: string | null; last_error: string | null };
type Runtime = { api_revision: string; worker: { online: boolean; revision: string | null }; scheduler_seen_at: string | null; external_execution: boolean };
const timestamp = (value?: string | null) => value ? Date.parse(value) : undefined;
const metric = (m: WireMetric): Metrics => ({ at: Date.parse(m.collected_at), readers: m.data?.values.readers ?? null, likes: m.data?.values.likes ?? null, shares: m.data?.values.shares ?? null, favorites: m.data?.values.favorites ?? null, values: m.data?.values, periodLabel: m.data?.period_label, error: m.error ?? undefined });
const asset = (a: WireArticle['assets']['word']): Asset | undefined => a ? { name: a.name, size: a.size, downloadUrl: a.download_url, preview: a.download_url } : undefined;
const article = (a: WireArticle): Article => ({
  id: a.id, accountId: a.account_id, title: a.title, revision: a.revision, source: ({ manual: '人工上传', ai: '外部 AI', history: '公众号历史' })[a.source] ?? a.source,
  target: a.target, waitMinutes: a.wait_minutes,
  state: a.state, stateLabel: a.state_label, action: a.action ?? 'import', paused: a.pause.article, deliveryAt: timestamp(a.delivery_at) ?? 0, uploadedAt: timestamp(a.uploaded_at),
  startedAt: timestamp(a.started_at), draftedAt: timestamp(a.drafted_at), publishedAt: timestamp(a.published_at), publishedDate: a.published_date, historical: a.source === 'history' && !a.uploaded_at,
  submittedAt: timestamp(a.execution?.submitted_at), draftId: a.platform.draft_id ?? undefined, platformId: a.platform.article_id ?? undefined, bodyUrl: a.platform.body_url ?? undefined,
  word: asset(a.assets.word), cover: asset(a.assets.cover), reason: a.issue?.message, allowedActions: a.allowed_actions, executionStatus: a.execution?.status,
  importReview: a.issue?.code === 'import_review_required',
  sameTitle: a.hints?.[0] ? { id: a.hints[0].article_id, title: a.hints[0].title, publishedAt: timestamp(a.hints[0].published_at), publishedDate: a.hints[0].published_date, bodyUrl: a.hints[0].body_url } : undefined,
  retries: a.execution?.retries ?? 0, checks: a.execution?.checks ?? 0, retryAt: timestamp(a.execution?.retry_at),
  unknown: a.execution?.phase === 'unknown' ? (a.platform.draft_id ? 'publish' : 'save') : undefined,
  fault: a.issue?.code === 'editor_timeout' ? 'editor_timeout' : a.issue?.code === 'login_required' ? 'login' : 'normal',
  logs: (a.events ?? []).map((e) => ({ at: Date.parse(e.created_at), text: e.message })),
  metrics: [a.latest_metric_attempt, a.latest_metrics].filter((m, i, all): m is WireMetric => Boolean(m) && (i === 0 || m !== all[0] && (m?.collected_at !== all[0]?.collected_at || Boolean(all[0]?.error)))).map(metric),
});
const empty: DemoState = { now: Date.now(), selectedAccountId: 0, accounts: [], articles: [], notices: [], reviews: [], clients: [], platform: [], experience: { content: '', at: Date.now(), source: '' }, workerOnline: false, notificationFailure: false, requests: {}, nextId: 0, loaded: false };

export function createLiveStore() {
  let state: DemoState = { ...empty };
  let permissions = new Set<string>();
  let generation = 0;
  const listeners = new Set<() => void>();
  const emit = (patch: Partial<DemoState>) => { state = { ...state, ...patch }; listeners.forEach((fn) => fn()); };
  const base = (id: number) => `/business/accounts/${id}`;
  const current = (id: number) => {
    const a = state.articles.find((a) => a.id === id);
    if (!a) throw new Error('请重新加载文章。');
    return a;
  };
  const all = async <T,>(path: string): Promise<T[]> => {
    const items: T[] = [];
    for (let page = 1; ; page++) {
      const result = await requestPaginated<T>(path, { params: { page, per_page: 100 } });
      items.push(...result.data);
      if (!result.pagination?.has_more_pages) return items;
    }
  };
  let inFlight: Promise<void> | undefined;
  let refreshScope = '';
  let query = { page: 1, state: undefined as string | undefined, search: undefined as string | undefined };
  const mergeArticle = (wire: WireArticle) => {
    const next = article(wire);
    const cached = state.articles.find((a) => a.id === next.id && a.accountId === next.accountId);
    if (cached?.revision === next.revision) {
      next.previewHtml = cached.previewHtml; next.previewWarnings = cached.previewWarnings;
      next.logs = next.logs.length ? next.logs : cached.logs;
      next.sameTitle = next.sameTitle ?? cached.sameTitle;
      if (cached.metrics.length && next.metrics.length && cached.metrics[0].at === next.metrics[0].at) next.metrics = cached.metrics;
    }
    return next;
  };
  async function refresh(nextPermissions?: string[]): Promise<void> {
    if (nextPermissions) permissions = new Set(nextPermissions);
    const page = typeof window === 'undefined' ? '/business/articles' : window.location.pathname;
    const scope = `${page}:${state.selectedAccountId}:${JSON.stringify(query)}`;
    if (inFlight) return scope === refreshScope ? inFlight : inFlight.then(() => refresh());
    refreshScope = scope;
    const requestedQuery = { ...query };
    const sequence = ++generation;
    const requestAccount = state.selectedAccountId;
    inFlight = (async () => {
      try {
        const accounts = permissions.has('business.account.view') ? await all<WireAccount>('/business/accounts') : [];
        const requestedId = typeof window === 'undefined' ? 0 : Number(new URLSearchParams(window.location.search).get('account'));
        const selected = accounts.find((a) => a.id === (requestedId || state.selectedAccountId))?.id ?? accounts[0]?.id ?? 0;
        const result: Partial<DemoState> = { now: Date.now(), loaded: true, error: undefined, selectedAccountId: selected,
          accounts: accounts.map((a) => ({ id: a.id, name: a.name, initials: a.name.slice(0, 2), description: a.platform_identifier, platformIdentifier: a.platform_identifier, instructions: a.instructions, revision: a.revision,
            target: a.defaults.target, waitMinutes: a.defaults.wait_minutes,
            paused: a.paused, loggedIn: a.login?.status === 'ready', loginStatus: a.login?.status, loginError: a.login?.error, loginCheckedAt: a.login?.checked_at, qrUrl: a.login?.qr_expires_at && Date.parse(a.login.qr_expires_at) > Date.now() ? `/api/v1/business/accounts/${a.id}/login/qr` : undefined,
            metrics: state.accounts.find((old) => old.id === a.id)?.metrics ?? [] })) };
        const tasks: Promise<void>[] = [];
        if (selected) {
          if (permissions.has('business.account.view')) tasks.push((async () => {
            const runtime = await request<Runtime>(base(selected) + '/runtime');
            result.workerOnline = runtime.worker.online; result.workerRevision = runtime.worker.revision ?? undefined;
            result.apiRevision = runtime.api_revision; result.schedulerSeenAt = runtime.scheduler_seen_at ?? undefined; result.externalExecution = runtime.external_execution;
          })());
          if (permissions.has('business.article.view') && (page.includes('/articles') || page.includes('/accounts'))) tasks.push((async () => {
            const response = await requestPaginated<WireArticle>(base(selected) + '/articles', { params: { ...requestedQuery, per_page: 30 } });
            const rows = response.data.map(mergeArticle);
            const detailId = Number(page.match(/\/articles\/(\d+)/)?.[1]);
            const cachedDetail = state.articles.find((a) => a.id === detailId && a.accountId === selected);
            result.articles = cachedDetail && !rows.some((a) => a.id === detailId) ? [...rows, cachedDetail] : rows;
            result.articlePagination = response.pagination;
            result.articleCounts = response.meta?.state_counts as Record<string, number> | undefined;
            result.articleQuery = requestedQuery;
          })());
          if (permissions.has('business.account.view') && (page.includes('/accounts') || page.includes('/articles'))) tasks.push((async () => {
            const metrics = await request<{ history: WireMetric[] }>(base(selected) + '/metrics');
            result.accounts!.find((a) => a.id === selected)!.metrics = metrics.history.map(metric);
          })());
          if (permissions.has('business.account.view') && page.includes('/accounts')) tasks.push((async () => {
            const reviews = await requestPaginated<WireReview>(base(selected) + '/reviews', { params: { per_page: 100 } });
            result.reviews = reviews.data.map((r) => ({ id: r.id, accountId: r.account_id, title: r.title, content: r.content, articleIds: r.article_ids, revision: r.revision, source: r.source, at: Date.parse(r.updated_at) }));
          })());
          if (permissions.has('business.connection.view') && page.includes('/operations')) tasks.push((async () => {
            const [clients, notices] = await Promise.all([
              all<WireClient>(base(selected) + '/clients'),
              requestPaginated<DemoState['notices'][number] & { id: number; account_id: number; article_id?: number; created_at: string }>(base(selected) + '/notifications', { params: { per_page: 30 } }),
            ]);
            result.clients = clients.map((c) => ({ id: c.id, accountId: c.account_id, name: c.name, kind: c.kind, active: !c.revoked_at && Date.parse(c.expires_at) > Date.now(), expiresAt: Date.parse(c.expires_at), lastAt: timestamp(c.last_request_at), lastDeliveryAt: timestamp(c.last_delivery_at), error: c.last_error ?? undefined }));
            result.notices = notices.data.map((n) => ({ ...n, key: String(n.id), accountId: n.account_id, articleId: n.article_id, at: Date.parse(n.created_at) }));
          })());
          if (permissions.has('business.account.view') && (page.includes('/operations') || state.recentOperationIds?.length)) tasks.push((async () => {
            const response = await requestPaginated<ExecutionRecord>(base(selected) + '/operations', { params: { per_page: 10 } });
            result.operations = response.data; result.operationTotal = response.pagination?.total;
          })());
        }
        if (permissions.has('business.process.view') && page.includes('/process')) tasks.push((async () => {
          const experience = await request<{ content: string; source: string; revision: number; updated_at: string }>('/business/experience');
          result.experience = { content: experience.content, source: experience.source, at: Date.parse(experience.updated_at) }; result.experienceRevision = experience.revision;
        })());
        await Promise.all(tasks);
        if (sequence === generation && (!requestAccount || requestAccount === state.selectedAccountId)) emit(result);
      } catch (e) {
        if (sequence === generation) emit({ loaded: true, error: e instanceof Error ? e.message : '加载失败。' });
        throw e;
      }
    })().finally(() => { inFlight = undefined; });
    return inFlight;
  }
  const backgroundRefresh = () => {
    generation++;
    if (inFlight) void inFlight.catch(() => {}).then(() => refresh()).catch(() => {});
    else void refresh().catch(() => {});
  };
  function rememberOperations(result: unknown) {
    const value = result as { operations?: ExecutionRecord[]; operation?: ExecutionRecord };
    const operations = value.operations ?? (value.operation ? [value.operation] : []);
    if (operations.length) emit({ operations: [...operations, ...(state.operations ?? []).filter((old) => !operations.some((next) => next.id === old.id))], recentOperationIds: operations.map((op) => op.id) });
  }
  const write = async <T,>(path: string, body: unknown, method = 'POST') => {
    const result = await request<T>(path, { method, body, headers: { 'Idempotency-Key': requestKey() }, timeoutMs: body instanceof FormData ? 60000 : 10000 });
    rememberOperations(result);
    backgroundRefresh();
    return result;
  };
  function fields(input: ArticlePatch | UploadInput): Record<string, string | number | boolean> {
    const output: Record<string, string | number | boolean> = {};
    for (const [from, to] of Object.entries({ title: 'title', target: 'target', waitMinutes: 'wait_minutes' })) {
      const value = input[from as keyof typeof input];
      if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') output[to] = value;
    }
    if (input.deliveryAt !== undefined) output.delivery_at = new Date(input.deliveryAt).toISOString();
    return output;
  }
  function multipart(input: ArticlePatch | UploadInput, revision?: number) {
    const data = new FormData();
    for (const [k, v] of Object.entries(fields(input))) data.append(k, typeof v === 'boolean' ? (v ? '1' : '0') : String(v));
    if (revision) data.append('expected_revision', String(revision));
    if ('word' in input && input.word.file) data.append('word', input.word.file, input.word.name);
    if (input.cover?.file) data.append('cover', input.cover.file, input.cover.name);
    return data;
  }
  async function action(accountId: number, id: number, name: string, extra = {}) {
    const result = await request<{ article: WireArticle }>(base(accountId) + `/articles/${id}/actions`, {
      method: 'POST', body: { action: name, expected_revision: current(id).revision, ...extra }, headers: { 'Idempotency-Key': requestKey() },
    });
    rememberOperations(result);
    const next = mergeArticle(result.article);
    emit({ articles: state.articles.map((a) => a.id === id ? next : a) });
    backgroundRefresh();
    return result;
  }
  const unsupported = () => { throw new Error('此操作仅用于演示，真实环境不会注入模拟事实。'); };
  const api = {
    getSnapshot: () => state,
    subscribe: (fn: () => void) => { listeners.add(fn); return () => { listeners.delete(fn); }; },
    refresh,
    setArticleQuery: (next: Partial<typeof query>) => { query = { ...query, ...next }; return refresh(); },
    dismissOperations: () => emit({ recentOperationIds: [] }),
    selectAccount: (id: number) => { generation++; query = { page: 1, state: undefined, search: undefined }; emit({ selectedAccountId: id, articles: [], reviews: [], clients: [], notices: [], operations: [], recentOperationIds: [], articlePagination: undefined, articleCounts: undefined, articleQuery: undefined }); backgroundRefresh(); },
    list: (accountId: number) => state.articles.filter((a) => a.accountId === accountId && !a.deletedAt),
    getArticle: (_accountId: number, id: number) => current(id),
    async upload(accountId: number, input: UploadInput, existingId?: number) {
      if (!input.word.file) throw new Error('请选择真实的 DOCX 文件。');
      if (!existingId && !input.cover.file) throw new Error('请选择真实封面文件。');
      const a = await write<WireArticle>(base(accountId) + '/articles' + (existingId ? `/${existingId}/manuscript` : ''), multipart(input, existingId ? current(existingId).revision : undefined));
      const next = article(a); emit({ articles: [next, ...state.articles.filter((old) => old.id !== next.id)] });
      return next;
    },
    patch: async (accountId: number, id: number, patch: ArticlePatch) => { const wire = await write<WireArticle>(base(accountId) + `/articles/${id}/settings`, multipart(patch, current(id).revision)); const next = mergeArticle(wire); emit({ articles: state.articles.map((a) => a.id === id ? next : a) }); return next; },
    pause: (accountId: number, id: number, paused: boolean) => action(accountId, id, paused ? 'pause' : 'resume'),
    deliver: (accountId: number, id: number) => action(accountId, id, 'deliver'),
    schedulePublish: (accountId: number, id: number, at: number) => action(accountId, id, 'publish', { delivery_at: new Date(at).toISOString() }),
    confirmImport: (accountId: number, id: number, at: number, draftId: string, revision: number) => action(accountId, id, 'confirm_import', { delivery_at: new Date(at).toISOString(), draft_id: draftId, expected_revision: revision }),
    retry: (accountId: number, id: number) => action(accountId, id, 'retry'),
    remove: async (accountId: number, id: number) => { const result = await write(base(accountId) + `/articles/${id}`, { expected_revision: current(id).revision }, 'DELETE'); emit({ articles: state.articles.filter((a) => a.id !== id) }); return result; },
    sync: (accountId: number, id: number, bodyUrl?: string) => action(accountId, id, 'sync_publication', bodyUrl ? { body_url: bodyUrl } : {}),
    collect: (accountId: number, ids: number[], fail = false) => { if (fail) return unsupported(); return write(base(accountId) + '/collections', ids.length ? { scope: 'articles', article_ids: ids } : { scope: 'account' }); },
    syncHistory: (accountId: number, from: number, to: number) => write(base(accountId) + '/history-sync', { from: new Date(from).toLocaleDateString('sv-SE', { timeZone: 'Asia/Shanghai' }), to: new Date(to).toLocaleDateString('sv-SE', { timeZone: 'Asia/Shanghai' }) }),
    async updateAccount(id: number, patch: Partial<Account>) {
      const previous = state.accounts.find((a) => a.id === id)!;
      const defaults = fields(patch);
      delete defaults.title;
      return write(base(id) + '/settings', { expected_revision: previous.revision, ...(patch.instructions !== undefined ? { instructions: patch.instructions } : {}), ...(patch.paused !== undefined ? { paused: patch.paused } : {}), ...(Object.keys(defaults).length ? { defaults } : {}) });
    },
    restoreLogin: (id: number) => write(base(id) + '/login', {}),
    saveReview: (accountId: number, input: Pick<Review, 'title' | 'content' | 'articleIds'>, id?: number) => write(base(accountId) + '/reviews' + (id ? `/${id}` : ''), { title: input.title, content: input.content, article_ids: input.articleIds, ...(id ? { expected_revision: state.reviews.find((r) => r.id === id)?.revision } : {}) }, id ? 'PUT' : 'POST'),
    saveExperience: (content: string) => write('/business/experience', { content, expected_revision: state.experienceRevision }, 'PUT'),
    resend: (accountId: number, key: string) => write(base(accountId) + `/notifications/${key}/retry`, {}),
    async updateClient(accountId: number, id: number, active: boolean) {
      if (!active) return write(base(accountId) + `/clients/${id}`, {}, 'DELETE');
      const result = await write<{ token: string; client: WireClient }>(base(accountId) + `/clients/${id}/rotate`, {});
      emit({ issuedToken: { token: result.token, name: result.client.name } });
    },
    async createClient(accountId: number, name: string) {
      const result = await write<{ token: string; client: WireClient }>(base(accountId) + '/clients', { name });
      emit({ issuedToken: { token: result.token, name } });
      return result.client;
    },
    readBootstrap: (accountId: number, clientId: number) => { if (!state.clients.some((c) => c.id === clientId && c.accountId === accountId && c.active)) throw new Error('实例不属于当前公众号或已失效。'); return request(base(accountId) + '/context'); },
    async createAccount(name: string, platformIdentifier: string) { return write('/business/accounts', { name, platform_identifier: platformIdentifier }); },
    async createWorkerToken(accountId: number, name: string) {
      const result = await write<{ token: string }>(base(accountId) + '/worker-tokens', { name });
      emit({ issuedToken: { token: result.token, name } });
    },
    revokeWorkerToken: (accountId: number, id: number) => write(base(accountId) + `/worker-tokens/${id}`, {}, 'DELETE'),
    dismissToken: () => emit({ issuedToken: undefined }),
    async loadArticle(accountId: number, id: number) {
      const [wire, preview, metrics, reviews] = await Promise.all([
        request<WireArticle>(base(accountId) + `/articles/${id}`),
        request<{ html: string; warnings: string[] }>(base(accountId) + `/articles/${id}/preview`).catch(() => null),
        request<{ history: WireMetric[] }>(base(accountId) + `/articles/${id}/metrics`),
        permissions.has('business.account.view') ? requestPaginated<WireReview>(base(accountId) + '/reviews', { params: { per_page: 100 } }) : null,
      ]);
      if (reviews && state.selectedAccountId === accountId) emit({ reviews: reviews.data.map((r) => ({ id: r.id, accountId: r.account_id, title: r.title, content: r.content, articleIds: r.article_ids, revision: r.revision, source: r.source, at: Date.parse(r.updated_at) })) });
      const a = article(wire); a.previewHtml = preview?.html; a.previewWarnings = preview?.warnings; a.metrics = metrics.history.map(metric);
      if (state.selectedAccountId === accountId) emit({ articles: state.articles.some((item) => item.id === id) ? state.articles.map((item) => item.id === id ? a : item) : [...state.articles, a] });
    },
    reset: unsupported, injectFault: unsupported, advance: unsupported, setEnvironment: unsupported, simulateManualPublication: unsupported, receipt: unsupported,
  };
  return api;
}
export const liveApi = createLiveStore();
export const publisherApi = demoEnabled ? demoApi : liveApi;
