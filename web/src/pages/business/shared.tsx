import { publisherApi as demoApi, liveApi } from '../../services/business/api';
import {
  AppstoreOutlined,
  FileTextOutlined,
  PlusOutlined,
  SettingOutlined,
  UserOutlined,
  ReloadOutlined,
  ThunderboltOutlined,
} from '@ant-design/icons';
import { PageContainer } from '@ant-design/pro-components';
import { history, Link, useLocation, useModel } from '@umijs/max';
import {
  Alert,
  App,
  Button,
  Card,
  Descriptions,
  Drawer,
  Empty,
  Input,
  Spin,
  Result,
  Select,
  Space,
  Switch,
  Tag,
  Typography,
} from 'antd';
import { useEffect, useState, useSyncExternalStore } from 'react';
import type { ReactNode } from 'react';
import {
  demoEnabled,
  articleStateName,
  faultNames,
  latestMetrics,
  localTime,
} from '../../services/business/demo';
import { Can } from '../../components/Can';
import { businessComponents } from '../../business/components';
import { displayState, statusItems } from './presentation';
import type { Account, Article, Fault, Metrics } from '../../services/business/types';
export const useDemo = () =>
  useSyncExternalStore(demoApi.subscribe, demoApi.getSnapshot, demoApi.getSnapshot);
export function BodyLink({ href, children, className }: { href: string; children: ReactNode; className?: string }) {
  return href.startsWith('/') && !href.startsWith('//') ? (
    <Link to={href} className={className}>{children}</Link>
  ) : (
    <a href={href} className={className} target="_blank" rel="noopener noreferrer">{children}</a>
  );
}
export function useOperation() {
  const { message } = App.useApp();
  return async <T,>(operation: () => T, success?: string): Promise<Awaited<T> | undefined> => {
    try {
      const result = await operation();
      if (success) void message.success(success);
      return result;
    } catch (error) {
      void message.error(error instanceof Error ? error.message : '操作未完成。');
      return undefined;
    }
  };
}
export function PublisherBoundary({ children }: { children: ReactNode }) {
  const state = useDemo();
  const location = useLocation();
  const { initialState } = useModel('@@initialState');
  const [name, setName] = useState('');
  const [identifier, setIdentifier] = useState('');
  const run = useOperation();
  const relevant = location.pathname.startsWith('/business/');
  const permissions = initialState?.permissions.join(',') ?? '';
  useEffect(() => {
    if (demoEnabled || !relevant || !initialState?.currentUser) return;
    const load = () => { void liveApi.refresh(permissions.split(',')).catch(() => {}); };
    load();
    const timer = window.setInterval(() => { if (!document.hidden) load(); }, 10000);
    return () => window.clearInterval(timer);
  }, [relevant, permissions, initialState?.currentUser?.user.id, location.pathname]);
  if (demoEnabled || !relevant) return children;
  if (!state.loaded) return <Spin fullscreen tip="正在加载内容工作台" />;
  if (state.error) return <Result status="warning" title="业务数据加载失败" subTitle={state.error} extra={<Button onClick={() => void liveApi.refresh().catch(() => {})}>重新加载</Button>} />;
  if (!state.accounts.length) return <Result title="先添加一个公众号" subTitle="填写公众号名称与平台原始 ID，接入凭据会绑定这个账号。">
    <Can permission="business.account.update"><Space orientation="vertical"><Input aria-label="公众号名称" placeholder="公众号名称" value={name} onChange={(e) => setName(e.target.value)} /><Input aria-label="公众号原始 ID" placeholder="公众号原始 ID，例如 gh_xxx" value={identifier} onChange={(e) => setIdentifier(e.target.value)} /><Button type="primary" disabled={!name.trim() || !identifier.trim()} onClick={() => run(() => liveApi.createAccount(name, identifier), '公众号已创建')}>创建公众号</Button></Space></Can>
  </Result>;
  return children;
}
export function StatusTag({ article, account }: { article: Article; account: Account }) {
  const status = displayState(article, account);
  const meta = statusItems.find((item) => item.key === status)!;
  return (
    <span className={`publisher-status publisher-status-${status}`}>
      <span aria-hidden="true">{meta.symbol}</span>
      {article.stateLabel && !demoEnabled ? article.stateLabel : articleStateName(article, account)}
    </span>
  );
}
export function Cover({ article, large = false }: { article?: Article; large?: boolean }) {
  return (
    <div
      className={`publisher-cover ${large ? 'publisher-cover-large' : ''}`}
      aria-label="文章封面"
    >
      {article?.cover?.preview ? (
        <img src={article.cover.preview} alt={article.title} />
      ) : (
        <>
          <span>示例封面</span>
          <strong>{large ? (article?.title ?? '文章封面预览') : '封面'}</strong>
          <i>仅用于页面演示</i>
        </>
      )}
    </div>
  );
}
export function MetricSummary({ items, account = false }: { items: Metrics[]; account?: boolean }) {
  const metric = latestMetrics(items);
  const values = account && !demoEnabled ? [['总关注', metric?.values?.followers], ['昨日阅读', metric?.values?.yesterday_reads], ['昨日分享', metric?.values?.yesterday_shares], ['昨日新增关注', metric?.values?.yesterday_new_followers]] : [['阅读', metric?.readers], ['点赞', metric?.likes], ['分享', metric?.shares], ['收藏', metric?.favorites]];
  return (
    <>
      <div className="publisher-metrics">
        {values.map(([label, value]) => (
          <div key={label}>
            <span>{label}</span>
            <strong>{value === undefined || value === null ? '—' : Number(value).toLocaleString()}</strong>
          </div>
        ))}
      </div>
      <Typography.Text type="secondary">
        {metric
          ? `最近成功采集 ${localTime(metric.at)} · ${demoEnabled ? '演示概览' : metric.periodLabel ?? '实际概览'}`
          : '尚未采集，读取页面不会自动采集'}
      </Typography.Text>
      {items[0]?.error && (
        <Alert type="warning" showIcon title={items[0].error} style={{ marginTop: 12 }} />
      )}
    </>
  );
}
export function MetricHistory({ items }: { items: Metrics[] }) {
  return items.length ? (
    <div className="publisher-records">
      {items.map((m, i) => (
        <div key={i}>
          <Space wrap>
            <Tag color={m.error ? 'warning' : 'success'}>{m.error ? '采集失败' : '采集成功'}</Tag>
            <span>{localTime(m.at)}</span>
            <span>
              {m.error ??
                (m.values && 'followers' in m.values ? `总关注 ${m.values.followers ?? '—'} · 昨日阅读 ${m.values.yesterday_reads ?? '—'} · 昨日分享 ${m.values.yesterday_shares ?? '—'} · ${m.periodLabel ?? ''}` : `阅读 ${m.readers ?? '—'} · 点赞 ${m.likes ?? '—'} · 分享 ${m.shares ?? '—'} · 收藏 ${m.favorites ?? '—'}`)}
            </span>
          </Space>
        </div>
      ))}
    </div>
  ) : (
    <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="还没有采集记录" />
  );
}
function DemoControls({ open, onClose }: { open: boolean; onClose: () => void }) {
  const state = useDemo();
  const run = useOperation();
  const [articleId, setArticleId] = useState<number>();
  const options = state.articles.filter((a) => a.accountId === state.selectedAccountId);
  const article = options.find((a) => a.id === articleId);
  return (
    <Drawer title="演示控制台" open={open} onClose={onClose} size="large">
      <Alert
        type="info"
        showIcon
        title="这里只改变内存中的假数据"
        description="快进、故障和平台回执都是模拟；刷新恢复初始样例。"
      />
      <Card title="模拟时钟" className="publisher-section">
        <Typography.Title level={3}>{localTime(state.now)}</Typography.Title>
        <Space wrap>
          <Button onClick={() => run(() => demoApi.advance(1))}>快进 1 分钟</Button>
          <Button
            onClick={() =>
              run(() => {
                const due = state.articles
                  .filter(
                    (a) =>
                      !a.deletedAt &&
                      !a.paused &&
                      a.deliveryAt > state.now &&
                      (a.state === 'waiting' || (a.state === 'draft' && a.target === 'publish')),
                  )
                  .map((a) => a.deliveryAt);
                demoApi.advance(due.length ? Math.ceil((Math.min(...due) - state.now) / 60000) : 1);
              })
            }
          >
            到下一交付点
          </Button>
          <Button onClick={() => run(() => demoApi.advance(15))}>快进 15 分钟</Button>
        </Space>
      </Card>
      <Card title="环境与通知" className="publisher-section">
        <Space orientation="vertical" size={16}>
          <Space>
            <Switch
              checked={state.workerOnline}
              onChange={(workerOnline) => run(() => demoApi.setEnvironment({ workerOnline }))}
            />
            执行器可用（模拟）
          </Space>
          <Space>
            <Switch
              checked={state.notificationFailure}
              onChange={(notificationFailure) =>
                run(() => demoApi.setEnvironment({ notificationFailure }))
              }
            />
            模拟通知发送失败
          </Space>
        </Space>
      </Card>
      <Card title="单篇场景" className="publisher-section">
        <Space orientation="vertical" style={{ width: '100%' }} size={16}>
          <Select
            aria-label="选择演示文章"
            placeholder="选择当前号文章"
            value={articleId}
            onChange={setArticleId}
            style={{ width: '100%' }}
            options={options.map((a) => ({
              value: a.id,
              label: `${
                a.deletedAt
                  ? '已删除'
                  : articleStateName(
                      a,
                      state.accounts.find((item) => item.id === a.accountId)!,
                    )
              } · ${a.title}`,
            }))}
          />
          {article && (
            <>
              <Select
                aria-label="模拟故障"
                value={article.fault}
                style={{ width: '100%' }}
                disabled={Boolean(article.deletedAt)}
                onChange={(fault: Fault) =>
                  run(
                    () => demoApi.injectFault(article.accountId, article.id, fault),
                    '已设置下次执行场景',
                  )
                }
                options={Object.entries(faultNames).map(([value, label]) => ({ value, label }))}
              />
              <Button
                block
                disabled={
                  Boolean(article.deletedAt) ||
                  !article.draftId ||
                  article.state === 'published' ||
                  article.state === 'running'
                }
                onClick={() =>
                  run(
                    () => demoApi.simulateManualPublication(article.accountId, article.id),
                    '已模拟公众号发表；系统状态尚未同步，请回文章点击同步',
                  )
                }
              >
                模拟在公众号人工发表
              </Button>
              <Button
                block
                disabled={!article.startedAt}
                onClick={() =>
                  run(
                    () => demoApi.receipt(article.accountId, article.id, article.revision),
                    '迟到回执已记录，删除记录不会恢复',
                  )
                }
              >
                注入迟到回执
              </Button>
              {article.deletedAt && (
                <Descriptions
                  column={1}
                  size="small"
                  items={[
                    { key: 'hidden', label: '删除事实', children: '已隐藏，普通列表与详情不可见' },
                    {
                      key: 'files',
                      label: '原稿处理',
                      children: article.word
                        ? '可能已进公众号，保留最新文件和必要审计'
                        : '未执行，文件已清理',
                    },
                    { key: 'log', label: '最近事实', children: article.logs.at(-1)?.text },
                  ]}
                />
              )}
            </>
          )}
        </Space>
      </Card>
      <Button
        danger
        icon={<ReloadOutlined />}
        onClick={() => {
          demoApi.reset();
          setArticleId(undefined);
          onClose();
          history.push('/business/articles');
        }}
      >
        重置全部演示数据
      </Button>
    </Drawer>
  );
}
export function PublisherShell({
  title,
  subtitle,
  extra,
  children,
}: {
  title: string;
  subtitle?: string;
  extra?: ReactNode;
  children: ReactNode;
}) {
  const state = useDemo();
  const location = useLocation();
  useEffect(() => {
    const id = Number(new URLSearchParams(location.search).get('account'));
    if (
      id &&
      state.accounts.some((a) => a.id === id) &&
      id !== demoApi.getSnapshot().selectedAccountId
    )
      demoApi.selectAccount(id);
  }, [location.search, state.accounts]);
  const account = state.accounts.find((a) => a.id === state.selectedAccountId)!;
  const icons = [<FileTextOutlined />, <UserOutlined />, <SettingOutlined />, <AppstoreOutlined />];
  return (
    <PageContainer title={false} pageHeaderRender={false} className="publisher">
      <header className="publisher-toolbar">
        <div className="publisher-toolbar-account">
          <span
            className={`publisher-status-dot ${account.loggedIn ? '' : 'is-offline'}`}
            aria-label={account.loggedIn ? '账号登录可用' : '账号需要扫码'}
          />
          <Select
            aria-label="当前公众号"
            value={account.id}
            onChange={(id) => {
              demoApi.selectAccount(id);
              if (/\/articles\/\d+/.test(location.pathname)) history.push('/business/articles');
              else history.replace(location.pathname);
            }}
            options={state.accounts.map((a) => ({ value: a.id, label: a.name }))}
            variant="borderless"
            popupMatchSelectWidth={false}
          />
          <span className="publisher-default-hint">
            新稿默认：{account.target === 'draft' ? '存草稿' : '正式发表'} · 等待{' '}
            {account.waitMinutes} 分钟
          </span>
          {account.paused && <Tag>账号已暂停</Tag>}
        </div>
        <Can permission="business.article.update">
          <Button
            type="primary"
            icon={<PlusOutlined />}
            onClick={() => history.push('/business/articles?compose=1')}
          >
            交付新稿
          </Button>
        </Can>
      </header>
      {demoEnabled ? <div className="publisher-demo-ribbon">
        <span>
          <strong>演示数据</strong> 无真实交付 · 演示时间 {localTime(state.now)}
        </span>
        <PublisherDemoControl />
      </div> : !state.externalExecution && <Alert type="info" showIcon title="当前为本地验证环境，真实公众号执行与通知未启用。" />}
      <div className="publisher-body">
        <div className="publisher-page-heading">
          <div>
            <Typography.Title level={2}>{title}</Typography.Title>
            {subtitle && <Typography.Paragraph type="secondary">{subtitle}</Typography.Paragraph>}
          </div>
          <Space wrap>{extra}</Space>
        </div>
        <RecentOperations />
      {children}
      </div>
      <nav className="publisher-mobile-nav" aria-label="业务导航">
        {Object.values(businessComponents).map((item, index) => (
          <Can permission={item.permission} key={item.routePath}>
            <Link
              to={item.routePath}
              aria-current={location.pathname.startsWith(item.routePath) ? 'page' : undefined}
            >
              {icons[index]}
              <span>{item.label}</span>
            </Link>
          </Can>
        ))}
      </nav>
    </PageContainer>
  );
}
export function RecentOperations() {
  const state = useDemo();
  if (demoEnabled || !state.recentOperationIds?.length) return null;
  const operations = (state.operations ?? []).filter((op) => state.recentOperationIds?.includes(op.id));
  return <Alert type={operations.some((op) => op.status === 'attention') ? 'warning' : 'info'} showIcon closable onClose={() => liveApi.dismissOperations()}
    title="本次执行进度" style={{ marginBottom: 16 }} description={<Space orientation="vertical">{operations.map((op) => <span key={op.id}>任务 #{op.id} · {op.kind_label ?? op.kind} · {op.status_label ?? op.status}{op.error ? `：${op.error}` : ''} <Link to={`/business/operations?tab=executions&operation=${op.id}&account=${state.selectedAccountId}`}>查看记录</Link></span>)}</Space>} />;
}

export function PublisherRuntime() {
  const state = useDemo();
  if (!demoEnabled) return null;
  return (
    <div className="publisher-sidebar-status">
      <strong>
        <span className={`publisher-status-dot ${state.workerOnline ? '' : 'is-offline'}`} />
        执行器{state.workerOnline ? '就绪' : '离线'}（模拟）
      </strong>
      <small>内存演示 · 刷新恢复样例</small>
    </div>
  );
}

export function PublisherArticleBadge() {
  const state = useDemo();
  const count = state.articles.filter(
    (a) => a.accountId === state.selectedAccountId && !a.deletedAt && a.state === 'attention',
  ).length;
  return demoEnabled && count ? (
    <span className="publisher-nav-count" aria-label={`${count} 篇需要处理`}>
      {count}
    </span>
  ) : null;
}

export function PublisherDemoControl() {
  const [open, setOpen] = useState(false);
  if (!demoEnabled) return null;
  return (
    <>
      <Button type="text" size="small" icon={<ThunderboltOutlined />} onClick={() => setOpen(true)}>
        演示控制
      </Button>
      <DemoControls open={open} onClose={() => setOpen(false)} />
    </>
  );
}
