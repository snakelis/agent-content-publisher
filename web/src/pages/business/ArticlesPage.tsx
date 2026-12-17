import { publisherApi as demoApi, liveApi } from '../../services/business/api';
import {
  ArrowLeftOutlined,
  ArrowRightOutlined,
  CheckCircleOutlined,
  FileTextOutlined,
  LinkOutlined,
  MoreOutlined,
} from '@ant-design/icons';
import { history, Link, useLocation } from '@umijs/max';
import {
  Alert,
  App,
  Button,
  Card,
  Checkbox,
  DatePicker,
  Descriptions,
  Dropdown,
  Drawer,
  Empty,
  Input,
  Modal,
  Pagination,
  Result,
  Space,
  Tabs,
  Tag,
  Timeline,
  Typography,
} from 'antd';
import type { Dayjs } from 'dayjs';
import { useEffect, useState } from 'react';
import { Can } from '../../components/Can';
import {
  articleStateName,
  editable,
  demoEnabled,
  latestMetrics,
  localTime,
} from '../../services/business/demo';
import { pickerTime, pickerTimestamp } from '../../services/business/time';
import { articlePath, bodyPath, sampleParagraphs } from '../../services/business/fixtures';
import type { Article } from '../../services/business/types';
import ArticleEditor from './ArticleEditor';
import { matchesFilter, nextAction, primaryTime, statusItems } from './presentation';
import {
  BodyLink,
  Cover,
  MetricHistory,
  MetricSummary,
  PublisherShell,
  PublisherDemoControl,
  StatusTag,
  useDemo,
  useOperation,
} from './shared';
const editPermission = 'business.article.update';
function NodeTimes({ article }: { article: Article }) {
  return (
    <div className="publisher-nodes">
      {[
        ['收稿', article.uploadedAt],
        ['开始执行', article.startedAt],
        ['存草稿', article.draftedAt],
        ['已发表', article.publishedAt],
      ].map(([name, time]) => (
        <div className={time ? 'is-reached' : ''} key={name}>
          <span className="publisher-node-dot" />
          <span>{name}</span>
          <small>
            {typeof time === 'number' ? localTime(time) : name === '已发表' && article.publishedDate ? `${article.publishedDate}（仅日期）` : article.word ? '尚未到达' : '未记录'}
          </small>
        </div>
      ))}
    </div>
  );
}
function useDelete() {
  const { modal } = App.useApp();
  const run = useOperation();
  return (a: Article, goBack = false) =>
    modal.confirm({
      title: '删除系统中的这篇文章？',
      content:
        a.startedAt || a.draftId || a.platformId
          ? '文章已经或可能进入公众号。系统记录将隐藏，必要稿件与审计保留；请自行到公众号核对并删除。系统操作无法撤回已经提交的发表。'
          : '尚未进入公众号。将清理本篇稿件与预览，只保留最小删除审计。',
      okText: '删除系统记录',
      cancelText: '保留',
      okButtonProps: { danger: true },
      onOk: async () => {
        const saved = await run(async () => { await demoApi.remove(a.accountId, a.id); return true; }, '系统记录已删除');
        if (saved && goBack) history.push('/business/articles');
      },
    });
}
function ArticleList() {
  const state = useDemo();
  const location = useLocation();
  const account = state.accounts.find((a) => a.id === state.selectedAccountId)!;
  const [tab, setTab] = useState('all');
  const [search, setSearch] = useState('');
  const [editor, setEditor] = useState(false);
  const [collapsed, setCollapsed] = useState(false);
  const [selected, setSelected] = useState<number[]>([]);
  const [historyOpen, setHistoryOpen] = useState(false);
  const [range, setRange] = useState<[Dayjs, Dayjs]>([
    pickerTime(state.now).subtract(7, 'day'),
    pickerTime(state.now),
  ]);
  const run = useOperation();
  const remove = useDelete();
  useEffect(() => {
    if (new URLSearchParams(location.search).get('compose') === '1') setEditor(true);
  }, [location.search]);
  useEffect(() => {
    if (demoEnabled) return;
    const timer = window.setTimeout(() => { void liveApi.setArticleQuery({ page: 1, state: tab === 'all' ? undefined : tab, search: search.trim() || undefined }).catch(() => {}); }, 250);
    return () => window.clearTimeout(timer);
  }, [tab, search, account.id]);
  const articles = demoApi.list(account.id);
  const tabs = [{ key: 'all', label: '全部' }, ...statusItems];
  const count = (key: string) => !demoEnabled && state.articleCounts ? state.articleCounts[key] ?? 0 : articles.filter((a) => matchesFilter(a, account, key)).length;
  const visible = articles.filter(
    (a) => demoEnabled ? matchesFilter(a, account, tab) && a.title.includes(search) : (state.articleQuery?.state === (tab === 'all' ? undefined : tab) && matchesFilter(a, account, tab) && a.title.includes(search)),
  );
  const batchIds = selected.filter((id) =>
    articles.some((a) => a.id === id && a.state === 'published'),
  );
  const metrics = latestMetrics(account.metrics);
  const changeTab = (key: string) => {
    setTab(key);
    setSelected([]);
  };
  return (
    <PublisherShell
      title="文章队列与记录"
      subtitle={`管理「${account.name}」的成稿、公众号草稿和发表结果。`}
      extra={
        <Can permission={editPermission}>
          <Button size="small" onClick={() => setHistoryOpen(true)}>
            同步历史文章
          </Button>
        </Can>
      }
    >
      <section className="publisher-pipeline" aria-label="文章状态对照">
        <div className="publisher-pipeline-heading">
          <div>
            <strong>文章状态对照</strong>
            <span>点击筛选，再次点击查看全部</span>
          </div>
          <Button
            type="text"
            size="small"
            aria-expanded={!collapsed}
            onClick={() => setCollapsed(!collapsed)}
          >
            {collapsed ? '展开状态说明' : '收起状态说明'}
          </Button>
        </div>
        {!collapsed && (
          <div className="publisher-pipeline-grid">
            {statusItems.map((item) => (
              <button
                key={item.key}
                type="button"
                className={`publisher-pipeline-item ${item.key === tab ? 'is-active' : ''} ${item.key === 'attention' ? 'is-attention' : ''}`}
                aria-pressed={tab === item.key}
                onClick={() => changeTab(tab === item.key ? 'all' : item.key)}
              >
                <div>
                  <span className={`publisher-status publisher-status-${item.key}`}>
                    <span aria-hidden="true">{item.symbol}</span>
                    {item.label}
                  </span>
                  <b>{count(item.key)}</b>
                </div>
                <small>{item.hint}</small>
              </button>
            ))}
          </div>
        )}
      </section>
      <Card className="publisher-list-card">
        <Tabs
          activeKey={tab}
          onChange={changeTab}
          items={tabs.map(({ key, label }) => ({
            key,
            label: (
              <span>
                {label}
                <b className="publisher-tab-count">{count(key)}</b>
              </span>
            ),
          }))}
          tabBarExtraContent={
            <Input
              aria-label="搜索文章"
              placeholder="搜索文章标题"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              allowClear
            />
          }
        />
        {batchIds.length > 0 && (
          <div className="publisher-batch">
            <Space wrap>
              <span>已选 {batchIds.length} 篇</span>
              <Can permission="business.data.collect">
                <Button
                  size="small"
                  onClick={() =>
                    run(() => demoApi.collect(account.id, batchIds), '已提交所选文章采集请求')
                  }
                >
                  采集所选概览
                </Button>
              </Can>
              <Button size="small" type="text" onClick={() => setSelected([])}>
                取消选择
              </Button>
            </Space>
          </div>
        )}
        <div className="publisher-table-heading" aria-hidden="true">
          <span>标题与交付文件</span>
          <span>当前状态</span>
          <span>计划 / 实际时间</span>
          <span>下一步</span>
          <span>操作</span>
        </div>
        {visible.length === 0 && <Empty description="当前筛选下没有文章" />}
        {visible.map((a) => {
          const time = primaryTime(a);
          return (
            <article className="publisher-article-row" key={a.id} data-article-id={a.id}>
              <div className="publisher-row-title">
                <Checkbox
                  aria-label={`选择文章 ${a.title}`}
                  disabled={a.state !== 'published'}
                  checked={batchIds.includes(a.id)}
                  onChange={(e) =>
                    setSelected(
                      e.target.checked ? [...selected, a.id] : selected.filter((id) => id !== a.id),
                    )
                  }
                />
                <div>
                  <Link className="publisher-article-title" to={articlePath(a.id, account.id)}>
                    {a.title}
                  </Link>
                  <div className="publisher-meta">
                    <span className="publisher-target">
                      {a.target === 'draft' ? '目标：草稿' : '目标：发表'}
                    </span>
                    <span>{a.word?.name ?? '平台历史 · 无系统原稿'}</span>
                  </div>
                </div>
              </div>
              <div className="publisher-row-status">
                <StatusTag article={a} account={account} />
                <small>稿件来源：{a.source}</small>
                {a.state === 'running' && <small>当前处理：执行器{a.executionStatus === 'queued' ? '（排队中）' : ''}</small>}
              </div>
              <div className="publisher-row-time">
                <strong>{time.at === undefined && time.date ? `${time.date}（仅日期）` : localTime(time.at)}</strong>
                <small>{time.label}</small>
              </div>
              <div
                className={`publisher-row-next ${a.state === 'attention' ? 'is-attention' : ''}`}
              >
                {nextAction(a, account)}
              </div>
              <div className="publisher-row-actions">
                {a.bodyUrl && (
                  <BodyLink className="publisher-body-link" href={a.bodyUrl}>
                    <LinkOutlined /> 查看正文
                  </BodyLink>
                )}
                {editable(a) && (
                  <Can permission={editPermission}>
                    <Button
                      size="small"
                      disabled={account.paused}
                      onClick={() =>
                        run(
                          () => demoApi.pause(account.id, a.id, !a.paused),
                          a.paused ? '本篇已恢复，沿用原时间' : '本篇已暂停',
                        )
                      }
                    >
                      {a.paused ? '恢复' : '暂停'}
                    </Button>
                  </Can>
                )}
                <Link className="publisher-detail-link" to={articlePath(a.id, account.id)}>
                  预览与详情
                </Link>
                <Can permission="business.article.delete">
                  <Dropdown
                    menu={{
                      items: [
                        {
                          key: 'delete',
                          label: '删除系统记录',
                          danger: true,
                          onClick: () => remove(a),
                        },
                      ],
                    }}
                  >
                    <Button
                      size="small"
                      aria-label={`更多操作 ${a.title}`}
                      type="text"
                      icon={<MoreOutlined />}
                    />
                  </Dropdown>
                </Can>
              </div>
              <NodeTimes article={a} />
              {a.metrics.length > 0 && (
                <div className="publisher-row-metrics">
                  {latestMetrics(a.metrics)
                    ? `阅读 ${(latestMetrics(a.metrics)!.readers?.toLocaleString() ?? '—')} · 点赞 ${latestMetrics(a.metrics)!.likes}`
                    : '尚无成功采集'}{' '}
                  · 最近采集 {localTime(a.metrics[0]?.at)}
                </div>
              )}
            </article>
          );
        })}
        <div className="publisher-list-footer">
          {visible.length} / {demoEnabled ? articles.length : state.articlePagination?.total ?? articles.length} 篇 · 计划时间表示开始执行，实际节点按结果记录
          {!demoEnabled && <Pagination current={state.articlePagination?.current_page ?? 1} pageSize={30} total={state.articlePagination?.total ?? 0} showSizeChanger={false} onChange={(page) => { setSelected([]); void liveApi.setArticleQuery({ page }).catch(() => {}); }} />}
        </div>
      </Card>
      <section className="publisher-overview-bar" aria-label="账号概览与复盘">
        <div className="publisher-overview-metrics">
          {[
            [demoEnabled ? '阅读' : '总关注', demoEnabled ? metrics?.readers : metrics?.values?.followers],
            [demoEnabled ? '点赞' : '昨日阅读', demoEnabled ? metrics?.likes : metrics?.values?.yesterday_reads],
            [demoEnabled ? '分享' : '昨日分享', demoEnabled ? metrics?.shares : metrics?.values?.yesterday_shares],
          ].map(([label, value]) => (
            <div key={label}>
              <span>{label}</span>
              <strong>{typeof value === 'number' ? value.toLocaleString() : '—'}</strong>
            </div>
          ))}
          <div>
            <span>最近成功采集</span>
            <small>{metrics ? localTime(metrics.at) : '尚未采集'}</small>
          </div>
        </div>
        <Space wrap>
          <Can permission="business.data.collect">
            <Button
              size="small"
              onClick={() => run(() => demoApi.collect(account.id, []), '已提交账号概览采集请求')}
            >
              按需采集概览
            </Button>
          </Can>
          <Can permission="business.account.view">
            <Link to="/business/accounts?tab=data">
              数据与复盘 <ArrowRightOutlined />
            </Link>
          </Can>
        </Space>
      </section>
      <ArticleEditor
        open={editor}
        onClose={() => {
          setEditor(false);
          if (location.search.includes('compose=')) history.replace('/business/articles');
        }}
        account={account}
      />
      <Modal
        title="按日期同步历史文章"
        open={historyOpen}
        onCancel={() => setHistoryOpen(false)}
        okText={demoEnabled ? "同步演示历史" : "开始同步"}
        onOk={async () => {
          const result = await run(
            async () => { await demoApi.syncHistory(
                account.id,
                pickerTimestamp(range[0].startOf('day')),
                pickerTimestamp(range[1].endOf('day')),
              ); return true; },
            '已提交历史同步请求，删除内容不会恢复',
          );
          if (result) setHistoryOpen(false);
        }}
      >
        <Space orientation="vertical" size={16}>
          <Typography.Paragraph>
            只依据平台身份匹配。没有原稿的历史文章会明确标注，不补造生产节点。
          </Typography.Paragraph>
          <DatePicker.RangePicker
            value={range}
            allowClear={false}
            onChange={(value) => {
              if (value?.[0] && value[1]) setRange([value[0], value[1]]);
            }}
          />
        </Space>
      </Modal>
    </PublisherShell>
  );
}
function ArticleDetail({
  id,
  accountId,
  body = false,
}: {
  id: number;
  accountId: number;
  body?: boolean;
}) {
  const state = useDemo();
  const run = useOperation();
  const remove = useDelete();
  const [editMode, setEditMode] = useState<'upload' | 'patch'>('patch');
  const [editing, setEditing] = useState(false);
  const [action, setAction] = useState<'publish' | 'sync' | 'confirm'>();
  const [publishAt, setPublishAt] = useState<Dayjs>();
  const [reviewed, setReviewed] = useState<{ draftId: string; revision: number }>();
  const [suppliedLink, setSuppliedLink] = useState('');
  const [delivering, setDelivering] = useState(false);
  const a = state.articles.find(
    (item) => item.id === id && item.accountId === accountId && !item.deletedAt,
  );
  const account = state.accounts.find((item) => item.id === accountId);
  useEffect(() => {
    if (!demoEnabled) void liveApi.loadArticle(accountId, id).catch(() => {});
  }, [accountId, id, a?.revision, a?.state]);
  if (!a || !account)
    return (
      <>
        <Result
          status="404"
          title="没有找到这篇文章"
          subTitle={demoEnabled ? "可能已经删除、属于其他公众号，或刷新后演示数据已经重置。" : "文章可能已删除或不属于当前公众号，请核对账号。"}
          extra={<Button onClick={() => history.push('/business/articles')}>返回文章列表</Button>}
        />
      </>
    );
  const canConfirm = a.importReview && !account.paused && !a.paused && (a.allowedActions?.includes('confirm_import') ?? demoEnabled);
  const canPublish = a.allowedActions?.includes('publish') ?? a.state === 'draft';
  const canSync = !a.importReview && (a.allowedActions?.includes('sync_publication') ??
    (a.state === 'draft' || (a.state === 'attention' && Boolean(a.draftId) && a.unknown !== 'save')));
  const openPublish = () => {
    setPublishAt(undefined);
    if (canConfirm && a.draftId) {
      setReviewed({ draftId: a.draftId, revision: a.revision });
      setAction('confirm');
    } else setAction('publish');
  };
  const confirmChanged = action === 'confirm' && (!canConfirm || reviewed?.draftId !== a.draftId || reviewed?.revision !== a.revision);
  if (body && a.state !== 'published')
    return (
      <>
        <Result status="info" title="还没有已确认的发表结果" />
      </>
    );
  const sameTitle = a.sameTitle ?? state.articles
    .filter(
      (old) =>
        old.accountId === a.accountId &&
        old.id !== a.id &&
        old.state === 'published' &&
        !old.deletedAt &&
        old.title === a.title,
    )
    .sort((x, y) => (y.publishedAt ?? 0) - (x.publishedAt ?? 0))[0];
  const reviews = state.reviews.filter(
    (r) => r.accountId === accountId && r.articleIds.includes(id),
  );
  const preview = !demoEnabled ? (
    <div className="publisher-manuscript"><Typography.Title level={2}>{a.title}</Typography.Title><Typography.Paragraph type="secondary">系统安全预览，排版以公众号实际效果为准。</Typography.Paragraph>{a.previewWarnings?.map((warning) => <Alert key={warning} type="warning" title={warning} />)}{a.previewHtml ? <div className="publisher-docx-preview" dangerouslySetInnerHTML={{ __html: a.previewHtml }} /> : <Empty description={a.word ? '正在读取稿件预览' : '历史文章没有系统原稿'} />}</div>
  ) : (
    <div className="publisher-manuscript">
      <div className="publisher-manuscript-label">
        {body ? '模拟公众号正文 · 无真实发表' : '系统预览 · 预置演示正文'}
      </div>
      <Typography.Title level={2}>{a.title}</Typography.Title>
      <Typography.Paragraph type="secondary">
        {account.name} · {body ? localTime(a.publishedAt) : '排版以公众号实际效果为准'}
      </Typography.Paragraph>
      <Cover article={a} large />
      <p className="publisher-lead">让工具服务于你，而不是让你忙着服务工具。</p>
      {sampleParagraphs.map((text, index) => (
        <section key={text}>
          {index < 3 && <h3>{['从问题开始', '把步骤变少', '留下自己的判断'][index]}</h3>}
          <p>{text}</p>
        </section>
      ))}
      <div className="publisher-manuscript-end">— 示例正文结束 —</div>
    </div>
  );
  return (
    <>
      {body && (
        <div className="publisher-body-return">
          <Button icon={<ArrowLeftOutlined />} onClick={() => history.push('/business/articles')}>
            返回文章
          </Button>
          <Tag>公众号正文示意 · 无真实发表</Tag>
        </div>
      )}
      {!body && (
        <div className="publisher-detail-heading">
          <Space wrap>
            <StatusTag article={a} account={account} />
            <Typography.Text>稿件来源：{a.source}</Typography.Text>
            {a.state === 'running' && <Tag color="processing">当前处理：执行器{a.executionStatus === 'queued' ? '（排队中）' : ''}</Tag>}
            <Tag>{a.target === 'draft' ? '目标：公众号草稿' : '目标：正式发表'}</Tag>
            {a.bodyUrl && (
              <BodyLink href={a.bodyUrl}>
                直接查看正文 <LinkOutlined />
              </BodyLink>
            )}
          </Space>
          {sameTitle && (
            <div className="publisher-same-title">
              本账号有同标题已发表文章：{sameTitle.publishedAt ? localTime(sameTitle.publishedAt) : sameTitle.publishedDate ?? '未记录'} ·{' '}
              <BodyLink href={sameTitle.bodyUrl ?? bodyPath(sameTitle.id, accountId)}>查看正文</BodyLink>
            </div>
          )}
          {a.reason && <Alert type="warning" showIcon title={a.importReview ? '待人工确认 · 公众号草稿已保留' : a.reason}
            description={a.importReview ? `${a.reason}${account.paused ? ' 当前账号已暂停，恢复后仍需人工确认。' : ''}` : undefined} style={{ marginTop: 12 }} />}
        </div>
      )}
      {body ? (
        <Card>{preview}</Card>
      ) : (
        <div className="publisher-detail-grid">
          <Card className="publisher-preview-card">
            <Tabs
              defaultActiveKey="preview"
              items={[
                { key: 'preview', label: '正文预览', children: preview },
                {
                  key: 'records',
                  label: '稿件与记录',
                  children: (
                    <Space orientation="vertical" size={24} style={{ width: '100%' }}>
                      <Descriptions
                        column={1}
                        title="当前稿件"
                        items={[
                          {
                            key: 'word',
                            label: 'Word',
                            children: a.word?.name ?? '历史文章，没有系统原稿',
                          },
                          {
                            key: 'cover',
                            label: '封面',
                            children: a.cover?.name ?? '没有系统封面文件',
                          },
                          { key: 'draft', label: '公众号草稿', children: a.draftId ?? '尚未确认' },
                          {
                            key: 'published',
                            label: '发表结果',
                            children: a.bodyUrl ? <BodyLink href={a.bodyUrl}>查看正文</BodyLink> : '尚未确认',
                          },
                        ]}
                      />
                      {a.word && (
                        <Button
                          icon={<FileTextOutlined />}
                          onClick={() => {
                            if (!demoEnabled && a.word?.downloadUrl) { window.location.assign(a.word.downloadUrl); return; }
                            const url = URL.createObjectURL(
                              new Blob(
                                [
                                  `演示稿件说明\n原文件名：${a.word?.name}\n${sampleParagraphs.join('\n\n')}\n演示没有保存实际 Word 二进制。`,
                                ],
                                { type: 'text/plain' },
                              ),
                            );
                            const link = document.createElement('a');
                            link.href = url;
                            link.download = '演示稿件说明.txt';
                            link.click();
                            URL.revokeObjectURL(url);
                          }}
                        >
                          {demoEnabled ? '下载演示稿件说明' : '下载 Word 原稿'}
                        </Button>
                      )}
                      <Timeline
                        items={a.logs.map((item, index) => ({
                          key: index,
                          children: (
                            <>
                              <Typography.Text type="secondary">
                                {localTime(item.at)}
                              </Typography.Text>
                              <p>{item.text}</p>
                            </>
                          ),
                        }))}
                      />
                    </Space>
                  ),
                },
                {
                  key: 'metrics',
                  label: '数据',
                  children: (
                    <Space orientation="vertical" size={24} style={{ width: '100%' }}>
                      <MetricSummary items={a.metrics} />
                      <Can permission="business.data.collect">
                        <Space wrap>
                          <Button
                            disabled={a.state !== 'published'}
                            onClick={() =>
                              run(
                                () => demoApi.collect(accountId, id ? [id] : []),
                                '已提交文章概览采集请求',
                              )
                            }
                          >
                            采集本篇概览
                          </Button>
                          {demoEnabled && <Button
                            disabled={a.state !== 'published'}
                            onClick={() =>
                              run(
                                () => demoApi.collect(accountId, [id], true),
                                '已模拟采集失败；文章状态和旧数据保留',
                              )
                            }
                          >
                            模拟采集失败
                          </Button>}
                        </Space>
                      </Can>
                      <MetricHistory items={a.metrics} />
                    </Space>
                  ),
                },
                {
                  key: 'reviews',
                  label: `关联复盘 ${reviews.length}`,
                  children: reviews.length ? (
                    reviews.map((r) => (
                      <Card key={r.id} title={r.title}>
                        <Typography.Paragraph style={{ whiteSpace: 'pre-wrap' }}>
                          {r.content}
                        </Typography.Paragraph>
                        <Link to="/business/accounts?tab=data">到账号页维护复盘</Link>
                      </Card>
                    ))
                  ) : (
                    <Empty
                      description={
                        <Link to="/business/accounts?tab=data">暂无关联复盘，可到账号页保存</Link>
                      }
                    />
                  ),
                },
              ]}
            />
          </Card>
          <aside className="publisher-detail-aside">
            <Card title="本篇执行依据" extra={<CheckCircleOutlined />}>
              <Descriptions
                column={1}
                size="small"
                items={[
                  {
                    key: 'target',
                    label: '交付目标',
                    children: a.target === 'draft' ? '公众号草稿' : '正式发表（不群发）',
                  },
                  {
                    key: 'lock',
                    label: '稿件',
                    children: editable(a) ? '尚未执行 · 可以修改' : '已锁定',
                  },
                  {
                    key: 'time',
                    label: a.state === 'draft' && a.target === 'publish' ? '计划发表' : '计划开始',
                    children:
                      a.uploadedAt || a.draftId ? localTime(a.deliveryAt) : '历史文章，未设置',
                  },
                  {
                    key: 'wait',
                    label: '计算等待',
                    children: `${a.waitMinutes} 分钟（已保存于本篇）`,
                  },
                ]}
              />
              <NodeTimes article={a} />
            </Card>
            <Card title="可用操作" className="publisher-action-card">
              <Space orientation="vertical" style={{ width: '100%' }}>
                {editable(a) && (
                  <Can permission={editPermission}>
                    <>
                      <Button
                        block
                        onClick={() => {
                          setEditMode('patch');
                          setEditing(true);
                        }}
                      >
                        修改标题、封面与设置
                      </Button>
                      <Button
                        block
                        onClick={() => {
                          setEditMode('upload');
                          setEditing(true);
                        }}
                      >
                        重新交付 Word
                      </Button>
                      <Button
                        block
                        onClick={() =>
                          run(
                            () => demoApi.pause(accountId, id, !a.paused),
                            a.paused ? '已恢复，沿用原时间' : '本篇已暂停',
                          )
                        }
                      >
                        {a.paused ? '恢复本篇' : '暂停，等待改稿'}
                      </Button>
                    </>
                  </Can>
                )}
                {a.state === 'waiting' && (
                  <Can permission="business.article.publish">
                    <Button
                      block
                      type="primary"
                      loading={delivering}
                      disabled={account.paused}
                      onClick={async () => {
                        if (delivering) return;
                        setDelivering(true);
                        try {
                          await run(
                            () => demoApi.deliver(accountId, id),
                            demoEnabled ? '已请求立即交付，后续由演示时钟推进' : '已加入执行队列，等待执行器存稿或发表',
                          );
                        } finally {
                          setDelivering(false);
                        }
                      }}
                    >
                      立即交付
                    </Button>
                  </Can>
                )}
                {a.state === 'running' && (
                  <Alert
                    type="info"
                    title={articleStateName(a, account)}
                    description={demoEnabled ? "稿件与配置已锁定，可在演示控制中快进查看结果。" : a.executionStatus === 'queued' ? '已加入执行队列，等待执行器接手，无须重复交付。' : "稿件与配置已锁定，执行器正在处理，完成后自动更新结果。"}
                  />
                )}
                {(canPublish || canConfirm) && (
                  <Can permission="business.article.publish">
                    <Button
                      block
                      type="primary"
                      onClick={openPublish}
                    >
                      {canConfirm ? '确认并安排发表' : '发表这篇草稿'}
                    </Button>
                  </Can>
                )}
                {canSync && (
                  <Can permission="business.article.publish">
                    <Button
                      block
                      onClick={() => {
                        setSuppliedLink('');
                        setAction('sync');
                      }}
                    >
                      {a.state === 'attention' ? '重试发表结果核对' : '手动发表后同步结果'}
                    </Button>
                  </Can>
                )}
                {a.state === 'attention' && (a.allowedActions?.includes('retry') ?? (!a.submittedAt && a.fault === 'editor_timeout')) && (
                  <Can permission="business.article.publish">
                    <Button
                      block
                      onClick={() => run(() => demoApi.retry(accountId, id), '已重新安排安全重试')}
                    >
                      {a.draftId ? '重试尚未提交的发表' : '重试尚未提交的存稿'}
                    </Button>
                  </Can>
                )}
                {a.reason?.includes('扫码') && <Link to="/business/accounts">去账号页扫码</Link>}
                <Can permission="business.article.delete">
                  <Button block danger onClick={() => remove(a, true)}>
                    删除系统记录
                  </Button>
                </Can>
              </Space>
            </Card>
          </aside>
        </div>
      )}
      {!body && (
        <div className="publisher-mobile-actions">
          <StatusTag article={a} account={account} />
          {editable(a) && (
            <Can permission={editPermission}>
              <Button
                size="small"
                onClick={() => run(() => demoApi.pause(accountId, id, !a.paused))}
              >
                {a.paused ? '恢复本篇' : '暂停本篇'}
              </Button>
              <Button
                size="small"
                onClick={() => {
                  setEditMode('patch');
                  setEditing(true);
                }}
              >
                改设置
              </Button>
            </Can>
          )}
          {(canPublish || canConfirm) && (
            <Can permission="business.article.publish">
              <Button
                size="small"
                type="primary"
                onClick={openPublish}
              >
                {canConfirm ? '确认并安排发表' : '发表草稿'}
              </Button>
            </Can>
          )}
          {canSync && (
            <Can permission="business.article.publish">
              <Button
                size="small"
                onClick={() => {
                  setSuppliedLink('');
                  setAction('sync');
                }}
              >
                只读同步
              </Button>
            </Can>
          )}
          {a.bodyUrl && <BodyLink href={a.bodyUrl}>查看正文</BodyLink>}
        </div>
      )}
      <ArticleEditor
        open={editing}
        onClose={() => setEditing(false)}
        account={account}
        article={a}
        mode={editMode}
      />
      <Modal
        title={action === 'confirm' ? '确认公众号草稿正文' : action === 'publish' ? '发表已有公众号草稿' : '只读核对发表结果'}
        open={Boolean(action)}
        onCancel={() => setAction(undefined)}
        okText={action === 'confirm' ? '已核对，安排发表' : action === 'publish' ? '安排发表' : '只读同步'}
        okButtonProps={{ disabled: confirmChanged }}
        onOk={async () => {
          if (confirmChanged) return;
          const result = await run(
            async () => {
              const at = publishAt ? pickerTimestamp(publishAt) : state.now;
              if (action === 'confirm' && reviewed) await demoApi.confirmImport(accountId, id, at, reviewed.draftId, reviewed.revision);
              else if (action === 'publish') await demoApi.schedulePublish(accountId, id, at);
              else await demoApi.sync(accountId, id, suppliedLink || undefined);
              return true;
            },
            action !== 'sync' ? '已按本篇时间安排发表' : demoEnabled ? '已核对模拟平台结果' : '已安排只读核对，请查看实际结果',
          );
          if (result) setAction(undefined);
        }}
      >
        {action !== 'sync' ? (
          <Space orientation="vertical" size={16}>
            {action === 'confirm' && <Alert type="warning" title={confirmChanged ? '当前草稿或账号状态已变化，请关闭后重新核对。' : `请先在公众号草稿箱核对「${a.title}」的正文。确认后将按所选时间发表该草稿。`} />}
            <Typography.Paragraph>
              使用现有草稿，不会重新导入 Word。留空表示立即开始，账号暂停时保持等待。
            </Typography.Paragraph>
            <DatePicker
              aria-label="草稿发表时间（北京时间）"
              defaultPickerValue={pickerTime(state.now)}
              showTime
              value={publishAt}
              onChange={(value) => setPublishAt(value ?? undefined)}
              placeholder="留空立即发表"
              format="YYYY-MM-DD HH:mm"
            />
          </Space>
        ) : (
          <Space orientation="vertical" size={16}>
            <Alert
              type="info"
              title="核对真实发表结果，不重复提交"
              description={demoEnabled ? "演示时请打开“演示控制”，选择本篇并模拟人工发表；这一步只创建模拟平台事实，系统不会因此自动改成已发表。" : "若已发表，请提供正式正文链接或直接核对。若结果未知，先人工检查公众号发表记录；本操作只读取平台结果，不会再次点击发表。"}
            />
            <Input
              aria-label="补充已确认正文链接"
              placeholder="可选：补充已确认的本篇正文链接"
              value={suppliedLink}
              onChange={(e) => setSuppliedLink(e.target.value)}
            />
            <Typography.Text type="secondary">
              {demoEnabled ? `本篇模拟链接：${bodyPath(id, accountId)}。` : "可选填已发表正文链接供核对。"}链接仍需匹配平台身份，不能只凭标题登记。
            </Typography.Text>
          </Space>
        )}
      </Modal>
    </>
  );
}
export default function ArticlesPage() {
  const state = useDemo();
  const location = useLocation();
  const match = location.pathname.match(/\/articles\/(\d+)(\/body)?$/);
  const accountId = Number(
    new URLSearchParams(location.search).get('account') ?? state.selectedAccountId,
  );
  if (match?.[2])
    return (
      <PublisherShell title="公众号正文示意">
        <ArticleDetail
          key={`${match[1]}:${accountId}`}
          id={Number(match[1])}
          accountId={accountId}
          body
        />
      </PublisherShell>
    );
  return (
    <>
      <ArticleList key={state.selectedAccountId} />
      <Drawer
        title="稿件预览"
        open={Boolean(match)}
        onClose={() => history.push('/business/articles')}
        size="min(920px, 100vw)"
        push={false}
        destroyOnHidden
        className="publisher-detail-drawer"
        extra={<PublisherDemoControl />}
      >
        {match && (
          <ArticleDetail
            key={`${match[1]}:${accountId}`}
            id={Number(match[1])}
            accountId={accountId}
          />
        )}
      </Drawer>
    </>
  );
}
