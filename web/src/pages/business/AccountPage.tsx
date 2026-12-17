import { publisherApi as demoApi, liveApi } from '../../services/business/api';
import { EditOutlined, PlusOutlined, QrcodeOutlined, SaveOutlined } from '@ant-design/icons';
import { useLocation } from '@umijs/max';
import {
  Alert,
  Button,
  Card,
  Empty,
  Form,
  Input,
  InputNumber,
  Modal,
  Radio,
  Select,
  Space,
  Switch,
  Tabs,
  Tag,
  Typography,
} from 'antd';
import { useEffect, useState } from 'react';
import { Can } from '../../components/Can';
import { localTime, demoEnabled } from '../../services/business/demo';
import type { Account, Review } from '../../services/business/types';
import { MetricHistory, MetricSummary, PublisherShell, useDemo, useOperation } from './shared';
function ReviewEditor({
  account,
  review,
  open,
  close,
}: {
  account: Account;
  review?: Review;
  open: boolean;
  close: () => void;
}) {
  const run = useOperation();
  const [form] = Form.useForm<{
    title: string;
    content: string;
    articleIds: number[];
  }>();
  return (
    <Modal
      title={review ? '编辑复盘' : '保存一次复盘'}
      open={open}
      destroyOnHidden
      onCancel={close}
      okText="保存复盘"
      onOk={() => {
        void form
          .validateFields()
          .then(async (values) => {
            const result = await run(async () => {
              await demoApi.saveReview(account.id, values, review?.id);
              return true;
            }, '复盘已保存，实际运营调整由外部 AI 完成');
            if (result) close();
          })
          .catch(() => {});
      }}
    >
      <Alert
        type="info"
        title="系统保存记录，外部 AI 应用结论"
        description="保存不会自动更改写作说明、选题或定时任务。"
      />
      <Form
        form={form}
        layout="vertical"
        className="publisher-section"
        initialValues={review ?? { title: '', content: '', articleIds: [] }}
        preserve={false}
      >
        <Form.Item name="title" label="复盘标题" rules={[{ required: true, whitespace: true }]}>
          <Input />
        </Form.Item>
        <Form.Item name="articleIds" label="关联本号文章">
          <Select
            mode="multiple"
            options={demoApi
              .list(account.id)
              .filter((a) => a.state === 'published')
              .map((a) => ({ value: a.id, label: a.title }))}
          />
        </Form.Item>
        <Form.Item
          name="content"
          label="观察、依据与建议"
          rules={[{ required: true, whitespace: true }]}
        >
          <Input.TextArea rows={7} />
        </Form.Item>
      </Form>
    </Modal>
  );
}
export default function AccountPage() {
  const state = useDemo();
  const location = useLocation();
  const run = useOperation();
  const account = state.accounts.find((a) => a.id === state.selectedAccountId)!;
  const [tab, setTab] = useState(new URLSearchParams(location.search).get('tab') ?? 'settings');
  useEffect(() => {
    const value = new URLSearchParams(location.search).get('tab');
    if (value) setTab(value);
  }, [location.search]);
  const [reviewOpen, setReviewOpen] = useState(false);
  const [newAccountOpen, setNewAccountOpen] = useState(false);
  const [newName, setNewName] = useState('');
  const [newIdentifier, setNewIdentifier] = useState('');
  const [review, setReview] = useState<Review>();
  const reviews = state.reviews.filter((r) => r.accountId === account.id);
  return (
    <PublisherShell title="账号" subtitle="集中管理写作说明、交付默认与公众号登录。" extra={!demoEnabled && <Can permission="business.account.update"><Button icon={<PlusOutlined />} onClick={() => setNewAccountOpen(true)}>添加公众号</Button></Can>}>
      <div className="publisher-account-header">
        <span className="publisher-account-avatar">{account.initials}</span>
        <div>
          <Typography.Title level={3}>{account.name}</Typography.Title>
          <Typography.Text type="secondary">{account.description}</Typography.Text>
        </div>
        <Tag color={account.paused ? 'default' : 'success'}>
          {account.paused ? '交付暂停' : '可接收并交付稿件'}
        </Tag>
      </div>
      <Tabs
        activeKey={tab}
        onChange={setTab}
        items={[
          {
            key: 'settings',
            label: '账号设置',
            children: (
              <div className="publisher-account-grid">
                <Card title="写作说明与交付默认" extra={<Tag>只赋值给新稿</Tag>}>
                  <Form
                    key={account.id}
                    layout="vertical"
                    initialValues={account}
                    onFinish={(
                      values: Pick<
                        Account,
                        'instructions' | 'waitMinutes' | 'target'
                      >,
                    ) =>
                      run(
                        () => demoApi.updateAccount(account.id, values),
                        '账号默认已更新，已有文章保持原值',
                      )
                    }
                  >
                    <Form.Item
                      name="instructions"
                      label="账号写作说明"
                      rules={[{ required: true, whitespace: true }]}
                    >
                      <Input.TextArea rows={5} />
                    </Form.Item>
                    <Form.Item name="target" label="新稿默认目标">
                      <Radio.Group
                        options={[
                          { value: 'draft', label: '公众号草稿' },
                          { value: 'publish', label: '正式发表（不群发）' },
                        ]}
                      />
                    </Form.Item>
                    <Form.Item
                      name="waitMinutes"
                      label="默认预览等待（分钟）"
                      rules={[{ required: true }]}
                    >
                      <InputNumber min={0} />
                    </Form.Item>
                    <Alert
                      type="info"
                      title="修改默认不会覆盖已收稿文章"
                      description="实际执行始终读取本篇保存的目标和时间。没有额外自动发表开关。"
                    />
                    <Can permission="business.account.update">
                      <Button
                        htmlType="submit"
                        type="primary"
                        icon={<SaveOutlined />}
                        className="publisher-section"
                      >
                        保存账号默认
                      </Button>
                    </Can>
                  </Form>
                </Card>
                <Space orientation="vertical" style={{ width: '100%' }} size={20}>
                  <Card title="交付开关">
                    <Space>
                      <Can permission="business.account.update">
                        <Switch
                          checked={!account.paused}
                          onChange={(enabled) =>
                            run(
                              () => demoApi.updateAccount(account.id, { paused: !enabled }),
                              enabled
                                ? '账号已恢复，保留每篇原时间与单篇暂停'
                                : '账号已暂停，仍可接收新稿',
                            )
                          }
                        />
                      </Can>
                      <Typography.Text>{account.paused ? '暂停执行' : '允许执行'}</Typography.Text>
                    </Space>
                    <Typography.Paragraph type="secondary" className="publisher-section">
                      暂停只影响当前号。已提交的结果继续核对，不承诺撤回；其他公众号独立执行。
                    </Typography.Paragraph>
                  </Card>
                  <Card title="公众号登录">
                    {demoEnabled ? <div className="publisher-qr-demo">
                      <QrcodeOutlined />
                      <span>扫码入口示意 · 无真实二维码</span>
                    </div> : account.loggedIn ? <Alert type="success" showIcon title="公众号登录成功" description="已核对绑定公众号，可以继续交付稿件。" /> : account.qrUrl ? <img src={account.qrUrl} alt="公众号登录二维码" style={{ maxWidth: 240, width: "100%" }} /> : <Typography.Paragraph type="secondary">发起扫码后将在此显示当前有效二维码。</Typography.Paragraph>}
                    {account.loginError && <Alert type="error" showIcon title="公众号登录需要处理" description={account.loginError} />}
                    <Space orientation="vertical" style={{ width: '100%' }}>
                      <Tag color={account.loggedIn ? 'success' : 'warning'}>
                        {account.loggedIn ? (demoEnabled ? '登录可用（模拟）' : '登录可用') : account.loginError ? '登录未完成' : account.loginStatus === 'waiting_scan' ? '等待手机扫码确认' : '需要扫码'}
                      </Tag>
                      <Can permission="business.account.update">
                        <Button
                          block
                          onClick={() =>
                            run(
                              () => demoApi.restoreLogin(account.id),
                              demoEnabled ? '已模拟登录恢复，有效且尚未提交的操作可继续' : account.loggedIn ? '已请求重新检查公众号登录，请稍候' : '已请求执行器获取二维码，请等待并扫码',
                            )
                          }
                        >
                          {demoEnabled ? '模拟扫码恢复登录' : account.loggedIn ? '重新检查登录' : '发起扫码登录'}
                        </Button>
                      </Can>
                      <Typography.Text type="secondary">
                        最近核验：{account.loginCheckedAt ? new Date(account.loginCheckedAt).toLocaleString('zh-CN', { timeZone: 'Asia/Shanghai', hour12: false }) : '尚未核验'}。允许执行且登录正常时每小时只读检查；失效或异常后暂停巡检，需在此处理。执行器在线不代表公众号登录有效。
                      </Typography.Text>
                    </Space>
                  </Card>
                </Space>
              </div>
            ),
          },
          {
            key: 'data',
            label: '数据与复盘',
            children: (
              <Space orientation="vertical" size={24} style={{ width: '100%' }}>
                <Card
                  title="账号数据概览"
                  extra={
                    <Can permission="business.data.collect">
                      <Space wrap>
                        <Button
                          onClick={() =>
                            run(() => demoApi.collect(account.id, []), '已提交账号概览采集请求')
                          }
                        >
                          采集账号概览
                        </Button>
                        {demoEnabled && <Button
                          onClick={() =>
                            run(
                              () => demoApi.collect(account.id, [], true),
                              '已模拟失败，保留最近成功数据',
                            )
                          }
                        >
                          模拟失败
                        </Button>}
                      </Space>
                    </Can>
                  }
                >
                  <MetricSummary items={account.metrics} account />
                  <details className="publisher-section">
                    <summary>查看采集历史</summary>
                    <MetricHistory items={account.metrics} />
                  </details>
                </Card>
                <Card
                  title="复盘记录"
                  extra={
                    <Can permission="business.review.update">
                      <Button
                        icon={<PlusOutlined />}
                        onClick={() => {
                          setReview(undefined);
                          setReviewOpen(true);
                        }}
                      >
                        保存复盘
                      </Button>
                    </Can>
                  }
                >
                  {reviews.length === 0 ? (
                    <Empty description="还没有复盘，按需保存即可" />
                  ) : (
                    reviews.map((item) => (
                      <div className="publisher-review" key={item.id}>
                        <FlexReview
                          title={item.title}
                          extra={
                            <Can permission="business.review.update">
                              <Button
                                type="text"
                                icon={<EditOutlined />}
                                onClick={() => {
                                  setReview(item);
                                  setReviewOpen(true);
                                }}
                              >
                                编辑
                              </Button>
                            </Can>
                          }
                        />
                        <Typography.Paragraph style={{ whiteSpace: 'pre-wrap' }}>
                          {item.content}
                        </Typography.Paragraph>
                        <Space wrap>
                          <Tag>{item.articleIds.length} 篇关联文章</Tag>
                          <Typography.Text type="secondary">
                            {item.source} · {localTime(item.at)}
                          </Typography.Text>
                        </Space>
                      </div>
                    ))
                  )}
                </Card>
              </Space>
            ),
          },
        ]}
      />
      <Modal title="添加公众号" open={newAccountOpen} onCancel={() => setNewAccountOpen(false)} onOk={async () => { const saved = await run(async () => { await liveApi.createAccount(newName, newIdentifier); return true; }, '公众号已创建'); if (saved) { setNewAccountOpen(false); setNewName(''); setNewIdentifier(''); } }} okButtonProps={{ disabled: !newName.trim() || !newIdentifier.trim() }}><Space orientation="vertical" style={{ width: '100%' }}><Input aria-label="新增公众号名称" placeholder="公众号名称" value={newName} onChange={(e) => setNewName(e.target.value)} /><Input aria-label="新增公众号原始 ID" placeholder="公众号原始 ID，例如 gh_xxx" value={newIdentifier} onChange={(e) => setNewIdentifier(e.target.value)} /></Space></Modal>
      <ReviewEditor
        key={`${account.id}:${review?.id ?? 'new'}:${reviewOpen}`}
        account={account}
        review={review}
        open={reviewOpen}
        close={() => setReviewOpen(false)}
      />
    </PublisherShell>
  );
}
function FlexReview({ title, extra }: { title: string; extra: React.ReactNode }) {
  return (
    <div className="publisher-review-heading">
      <Typography.Title level={4}>{title}</Typography.Title>
      {extra}
    </div>
  );
}
