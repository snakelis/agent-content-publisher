import { publisherApi as demoApi, liveApi } from '../../services/business/api';
import { ApiOutlined, SendOutlined } from '@ant-design/icons';
import { Link, useLocation } from '@umijs/max';
import ExecutionRecords from './ExecutionRecords';
import {
  Alert,
  Button,
  Card,
  Descriptions,
  Empty,
  Input,
  Modal,
  Space,
  Switch,
  Tabs,
  Tag,
  Typography,
} from 'antd';
import { useEffect, useState } from 'react';
import { Can } from '../../components/Can';
import { localTime, noticeStatus, demoEnabled } from '../../services/business/demo';
import { PublisherShell, useDemo, useOperation } from './shared';
export default function OperationsPage() {
  const state = useDemo();
  const location = useLocation();
  const initialTab = new URLSearchParams(location.search).get('tab') ?? 'connections';
  const [activeTab, setActiveTab] = useState(initialTab);
  useEffect(() => setActiveTab(initialTab), [initialTab]);
  const run = useOperation();
  const [clientName, setClientName] = useState('');
  const account = state.accounts.find((a) => a.id === state.selectedAccountId)!;
  const clients = state.clients.filter((c) => c.accountId === account.id && c.kind !== 'worker');
  const notices = state.notices.filter((n) => n.accountId === account.id);
  return (
    <PublisherShell title="运维" subtitle="外部 AI、平台执行器与通知通道，分别查看实际运行情况。">
      <div className="publisher-channel-grid">
        <Card size="small" title="外部 AI 接入">
          <strong>{clients.filter((c) => c.active).length} 个启用的实例</strong>
          <p>每个实例独立绑定当前公众号</p>
        </Card>
        <Card size="small" title="平台执行器">
          <strong>{state.workerOnline ? (demoEnabled ? '执行器就绪（模拟）' : '执行器就绪') : '执行器离线'}</strong>
          <p>同号串行，单篇失败不堵后续</p>
        </Card>
        <Card size="small" title="消息通知">
          <strong>{demoEnabled ? (state.notificationFailure ? '已模拟通道异常' : '仅本地展示 · 未接钉钉') : state.externalExecution ? '以通知记录的实际结果为准' : '本地验证 · 未启用真实通知'}</strong>
          <p>通知与采集失败不改变文章状态</p>
        </Card>
      </div>
      {!demoEnabled && <Modal title="本次新签发的独立凭据" open={Boolean(state.issuedToken)} onCancel={() => liveApi.dismissToken()} footer={<Button type="primary" onClick={() => liveApi.dismissToken()}>已私下保存，关闭</Button>}><Alert type="warning" showIcon title="只显示这一次，请保存到外部 AI 或执行器的私有配置，不要放进文档。" /><Typography.Paragraph>{state.issuedToken?.name}</Typography.Paragraph><Input.Password readOnly value={state.issuedToken?.token} /><Typography.Paragraph copyable={{ text: state.issuedToken?.token ?? '' }}>复制凭据</Typography.Paragraph></Modal>}
      <Tabs
        activeKey={activeTab}
        onChange={setActiveTab}
        destroyOnHidden
        items={[
          { key: 'executions', label: '执行记录', children: <ExecutionRecords /> },
          {
            key: 'connections',
            label: 'AI 接入',
            children: (
              <Space orientation="vertical" size={24} style={{ width: '100%' }}>
                <Card className="publisher-onboarding">
                  <div className="publisher-onboarding-heading">
                    <ApiOutlined />
                    <div>
                      <Typography.Title level={3}>一句话，让 AI 知道如何接手</Typography.Title>
                      <Typography.Paragraph>
                        规范、绑定账号、历史内容、复盘和经验，从同一个入口读取。
                      </Typography.Paragraph>
                    </div>
                  </div>
                  <Can permission="business.process.view">
                    <Link className="publisher-onboarding-link" to="/business/process?tab=guide">
                      打开使用与接入指南，复制接入指令 →
                    </Link>
                  </Can>
                  <Typography.Paragraph type="secondary" className="publisher-section">
                    凭据与资料分开；新签发密钥仅返回一次，关闭后无法读取。首次接入以外部 AI 的实际回执为准。
                  </Typography.Paragraph>
                </Card>
                <div className="publisher-client-grid">
                  {clients.map((client) => (
                    <Card
                      key={client.id}
                      title={client.name}
                      extra={
                        <Tag color={client.active ? 'success' : 'default'}>
                          {client.active ? (demoEnabled ? '凭据启用（模拟）' : '凭据启用') : '已撤销或到期'}
                        </Tag>
                      }
                    >
                      <Descriptions
                        column={1}
                        size="small"
                        items={[
                          { key: 'account', label: '固定绑定', children: account.name },
                          {
                            key: 'request',
                            label: '最近请求',
                            children: client.lastAt
                              ? `${localTime(client.lastAt)}${demoEnabled ? "（模拟）" : ""}`
                              : '尚无请求记录，不推断在线状态',
                          },
                          {
                            key: 'upload',
                            label: '最近交稿',
                            children: client.lastDeliveryAt
                              ? localTime(client.lastDeliveryAt)
                              : '尚无交稿记录',
                          },
                          { key: 'error', label: '最近错误', children: client.error ?? '暂无记录' },
                        ]}
                      />
                      <Space className="publisher-section" wrap>
                        <Can permission="business.connection.manage">
                          <Button
                            danger={client.active}
                            onClick={() =>
                              run(
                                () => demoApi.updateClient(account.id, client.id, !client.active),
                                client.active ? '凭据已撤销' : demoEnabled ? '已模拟重新签发，真实旧令牌不能恢复' : '已重新签发，旧密钥失效',
                              )
                            }
                          >
                            {client.active ? '撤销凭据' : demoEnabled ? '重新签发（模拟）' : '重新签发'}
                          </Button>
                        </Can>
                        <Button
                          disabled={!client.active}
                          onClick={() =>
                            run(
                              () => demoApi.readBootstrap(account.id, client.id),
                              demoEnabled ? '已模拟首次读取，账号与能力已确认' : '后台已读取本号上下文；外部 AI 仍需独立验证接入',
                            )
                          }
                        >
                          {demoEnabled ? '模拟首次读取' : '检查账号资料'}
                        </Button>
                      </Space>
                    </Card>
                  ))}
                </div>
                <Can permission="business.connection.manage">
                  <Card title={demoEnabled ? "新增演示接入" : "新增 AI 接入"}>
                    <Space.Compact style={{ width: '100%', maxWidth: 520 }}>
                      <Input
                        aria-label="AI 接入名称"
                        placeholder="每个 AI 实例独立名称"
                        value={clientName}
                        onChange={(e) => setClientName(e.target.value)}
                      />
                      <Button
                        type="primary"
                        disabled={!clientName.trim()}
                        onClick={async () => {
                          const result = await run(
                            () => demoApi.createClient(account.id, clientName),
                            demoEnabled ? '已创建绑定当前号的演示凭据，不可用于真实请求' : '已创建绑定当前号的独立凭据',
                          );
                          if (result) setClientName('');
                        }}
                      >
                        {demoEnabled ? '创建示例凭据' : '签发独立凭据'}
                      </Button>
                    </Space.Compact>
                  </Card>
                </Can>
              </Space>
            ),
          },
          {
            key: 'runtime',
            label: '执行与通知',
            children: (
              <Space orientation="vertical" size={24} style={{ width: '100%' }}>
                <div className="publisher-client-grid">
                  <Card title="平台执行器">
                    <Space>
                      <span
                        className={`publisher-status-dot ${state.workerOnline ? '' : 'is-offline'}`}
                      />
                      <Typography.Text>
                        {state.workerOnline ? (demoEnabled ? '可用（模拟）' : '最近心跳正常') : '暂不可用'}
                      </Typography.Text>
                    </Space>
                    <Typography.Paragraph type="secondary" className="publisher-section">
                      同号串行，不同号独立；失败、重试等待或待人工不占住后续队列。
                    </Typography.Paragraph>
                    {demoEnabled && <Can permission="business.connection.manage">
                      <Switch
                        checked={state.workerOnline}
                        checkedChildren="演示在线"
                        unCheckedChildren="演示离线"
                        onChange={(workerOnline) =>
                          run(() => demoApi.setEnvironment({ workerOnline }))
                        }
                      />
                    </Can>}
                    {!demoEnabled && <><Typography.Paragraph type="secondary">API 版本：{state.apiRevision ?? "未上报"} · 调度最近执行：{state.schedulerSeenAt ? localTime(Date.parse(state.schedulerSeenAt)) : "尚无记录"} · 执行器版本：{state.workerRevision ?? "未上报"}</Typography.Paragraph><Can permission="business.connection.manage"><Button onClick={() => run(() => liveApi.createWorkerToken(account.id, account.name.slice(0, 70) + " 执行器"), "已签发独立执行器凭据")}>签发执行器凭据</Button></Can>{state.clients.filter((c) => c.accountId === account.id && c.kind === "worker").map((c) => <div className="publisher-section" key={c.id}><Space wrap><strong>{c.name}</strong><Tag>{c.active ? "有效" : "已撤销或到期"}</Tag><span>最近请求：{localTime(c.lastAt)}</span>{c.active && <Can permission="business.connection.manage"><Button danger size="small" onClick={() => run(() => liveApi.revokeWorkerToken(account.id, c.id), "执行器凭据已撤销")}>撤销</Button></Can>}</Space></div>)}</>}
                  </Card>
                  <Card title="账号登录">
                    <Tag color={account.loggedIn ? 'success' : 'warning'}>
                      {account.loggedIn ? (demoEnabled ? '可用（模拟）' : '登录可用') : '需要扫码'}
                    </Tag>
                    <Typography.Paragraph type="secondary" className="publisher-section">
                      扫码由公众号账号页负责，恢复后继续有效的未提交操作。
                    </Typography.Paragraph>
                    <Link to="/business/accounts">前往账号页 →</Link>
                  </Card>
                </div>
                <Card
                  title="通知记录"
                  extra={<Typography.Text type="secondary">发送重试不会重新发表</Typography.Text>}
                >
                  {!notices.length ? (
                    <Empty description="当前号没有通知记录" />
                  ) : (
                    notices.map((notice) => (
                      <div key={notice.key} className="publisher-notice">
                        <div className="publisher-review-heading">
                          <Space wrap>
                            <SendOutlined />
                            <strong>{notice.title}</strong>
                            <Tag
                              color={
                                notice.status === 'failed'
                                  ? 'warning'
                                  : notice.status === 'cancelled'
                                    ? 'default'
                                    : 'success'
                              }
                            >
                              {noticeStatus[notice.status]}
                            </Tag>
                          </Space>
                          <Typography.Text type="secondary">{localTime(notice.at)}</Typography.Text>
                        </div>
                        <Typography.Paragraph style={{ whiteSpace: 'pre-wrap' }}>
                          {notice.text}
                        </Typography.Paragraph>
                        <Space wrap>
                          <Link to={notice.href}>打开对应入口 →</Link>
                          <Typography.Text type="secondary">
                            发送 {notice.attempts} 次
                          </Typography.Text>
                          {notice.status === 'failed' && (
                            <Can permission="business.connection.manage">
                              <Button
                                size="small"
                                onClick={() =>
                                  run(
                                    () => demoApi.resend(account.id, notice.key),
                                    '已重试原通知，没有重新执行文章',
                                  )
                                }
                              >
                                重发这条通知
                              </Button>
                            </Can>
                          )}
                        </Space>
                      </div>
                    ))
                  )}
                </Card>
                <Alert
                  type="info"
                  showIcon
                  title={demoEnabled ? "全部通知仅在本地展示" : "通知独立处理"}
                  description="失败通知有限重试，内容过时后失效，不影响文章交付；实际送达以通知记录为准。"
                />
              </Space>
            ),
          },
        ]}
      />
    </PublisherShell>
  );
}
