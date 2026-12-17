import { demoEnabled } from '../../services/business/demo';
import { ArrowRightOutlined, PauseCircleOutlined, PlayCircleOutlined } from '@ant-design/icons';
import { history, Link, useLocation } from '@umijs/max';
import { Alert, Button, Card, Segmented, Select, Space, Tabs, Tag, Typography } from 'antd';
import { useEffect, useState } from 'react';
import { publisherApi as demoApi } from '../../services/business/api';
import { articlePath } from '../../services/business/fixtures';
import { PublisherShell, useDemo } from './shared';
import { IntegrationGuide, SharedExperience } from './Documentation';
const nodes = [
  {
    name: '接入与安排',
    role: '外部 AI',
    marker: '01',
    description: '识别绑定公众号，读取规范、历史与经验；外部自行管理选题、篇数、排期和定时任务。',
    input: '用户要求、账号资料、有效凭据',
    output: '选题、成稿与外部生产安排',
    actions: ['读取最新规范', '读取账号资料与共享经验'],
    href: '/business/operations',
  },
  {
    name: '交付成稿',
    role: '外部 AI / 用户',
    marker: '02',
    description: '上传显式标题、Word 和独立封面；正文图片放在 Word 内。',
    input: '完整材料与本篇选项',
    output: '收稿结果、文章身份、唯一交付时间',
    actions: ['交付新稿', '失败不计时、不覆盖有效稿'],
    href: '/business/articles',
  },
  {
    name: '预览与修改',
    role: '用户 / 外部 AI',
    marker: '03',
    description:
      '通知直达预览。未开始执行时可修改、暂停或重交 Word；聊天反馈本身不代表系统已暂停。',
    input: '当前稿件与实际时间',
    output: '最新稿件与本篇实际配置',
    actions: ['局部修改保留时间', '重交原记录并重算时间', '单篇或账号暂停'],
    href: '/business/articles',
  },
  {
    name: '到点提交',
    role: '系统后端',
    marker: '04',
    description: '按本篇唯一时间、目标和有效性执行；交稿后无需 AI 持续在线，通知失败不会卡住流程。',
    input: '有效且未暂停的文章',
    output: '本次执行身份与锁定配置',
    actions: ['自动到点', '用户要求立即交付', '同号串行、失败让出队列'],
    href: '/business/articles',
  },
  {
    name: '公众号草稿',
    role: '平台执行器',
    marker: '05',
    description: '导入并做最小技术检查。草稿目标到这里就完成；已有草稿后续发表不重新导入。',
    input: '锁定稿件与账号登录态',
    output: '可核对的公众号草稿身份',
    actions: ['确认保存结果', '草稿目标完成', '安排已有草稿发表'],
    href: '/business/articles',
  },
  {
    name: '发表与同步',
    role: '平台执行器 / 用户',
    marker: '06',
    description:
      '执行器发表并核对；用户也可在公众号人工发表，然后主动同步。未知结果只读查询，不重复提交。',
    input: '已确认的草稿与发表要求',
    output: '可信平台身份、正文链接、实际时间',
    actions: ['仅发表，不群发', '人工发表后只读同步', '同标题只提醒'],
    href: '/business/articles',
  },
  {
    name: '内容自查',
    role: '外部 AI',
    marker: '07',
    description:
      '外部 AI 根据正式正文链接检查内容与排版。验证码或打不开只说明未核验，不改变系统已发表事实。',
    input: '已确认发表结果',
    output: '外部自查结果与未核验项',
    actions: [
      '核对标题、封面、正文与图片',
      '人工清理有问题的公众号内容',
      '需要时删除后作为新文章交付',
    ],
    href: '/business/process?tab=guide&section=publish',
  },
  {
    name: '按需采集与复盘',
    role: '用户 / 外部 AI',
    marker: '08',
    description: '主动采集概览，系统保留成功历史；复盘留在账号内，选题和写作调整由外部 AI 应用。',
    input: '用户需要的数据范围',
    output: '概览、复盘与共享接入经验',
    actions: ['单篇、批量或账号采集', '关联文章保存复盘', '交接外部选题与定时任务'],
    href: '/business/accounts?tab=data',
  },
];
const paths = {
  normal: [0, 1, 2, 3, 4, 5, 6, 7],
  revision: [0, 1, 2, 1, 2, 3, 4, 5],
  manual: [1, 2, 3, 4, 5, 6, 7],
};
export default function ProcessPage() {
  const state = useDemo();
  const location = useLocation();
  const requestedTab = new URLSearchParams(location.search).get('tab');
  const tab =
    requestedTab === 'docs'
      ? 'guide'
      : requestedTab === 'guide' || requestedTab === 'experience'
        ? requestedTab
        : 'flow';
  const [selected, setSelected] = useState(2);
  const [scenario, setScenario] = useState<keyof typeof paths>('normal');
  const [cursor, setCursor] = useState(0);
  const [playing, setPlaying] = useState(false);
  const [role, setRole] = useState('全部');
  useEffect(() => {
    if (!playing) return;
    const timer = setInterval(
      () =>
        setCursor((value) => {
          const next = value + 1;
          if (next >= paths[scenario].length) {
            setPlaying(false);
            return value;
          }
          setSelected(paths[scenario][next]);
          return next;
        }),
      1400,
    );
    return () => clearInterval(timer);
  }, [playing, scenario]);
  const node = nodes[selected];
  const articles = demoApi.list(state.selectedAccountId);
  return (
    <PublisherShell
      title="系统流程"
      subtitle="查看完整规则、各方职责，以及外部 AI 的接入方法。"
      extra={<Tag color="cyan">协议 lightweight-1 · 完整流程</Tag>}
    >
      <Tabs
        activeKey={tab}
        onChange={(key) => {
          setPlaying(false);
          history.push(`/business/process?tab=${key}`);
        }}
        items={[
          {
            key: 'flow',
            label: '流程总览',
            children: (
              <>
                <div className="publisher-responsibility-grid">
                  {[
                    [
                      '01',
                      '外部 AI',
                      '选题、排期与成稿',
                      '运营安排在外部，标题、Word 与封面交给工作台。',
                    ],
                    [
                      '02',
                      '工作台',
                      '单篇时间与预览',
                      '接收稿件、通知预览，按本篇实际配置安排交付。',
                    ],
                    [
                      '03',
                      '平台执行器',
                      '存稿与正式发表',
                      '到点锁稿并操作公众号，确认结果，未知时只读核对。',
                    ],
                    [
                      '04',
                      '用户与外部 AI',
                      '同步、自查与复盘',
                      '人工发表后主动同步，内容自查与运营调整交给外部 AI。',
                    ],
                  ].map(([number, roleName, title, text]) => (
                    <section key={number}>
                      <span>
                        {number} · {roleName}
                      </span>
                      <h3>{title}</h3>
                      <p>{text}</p>
                    </section>
                  ))}
                </div>
                <Card className="publisher-flow-card">
                  <div className="publisher-flow-controls">
                    <Segmented
                      aria-label="查看职责"
                      value={role}
                      onChange={(value) => setRole(String(value))}
                      options={['全部', '外部 AI', '用户', '系统后端', '平台执行器']}
                    />
                    <Space wrap>
                      <Select
                        aria-label="播放场景"
                        value={scenario}
                        onChange={(value) => {
                          setScenario(value);
                          setCursor(0);
                          setSelected(paths[value][0]);
                          setPlaying(false);
                        }}
                        options={[
                          { value: 'normal', label: '正常交付' },
                          { value: 'revision', label: '预览反馈与重交' },
                          { value: 'manual', label: '草稿后人工发表' },
                        ]}
                      />
                      <Button
                        icon={playing ? <PauseCircleOutlined /> : <PlayCircleOutlined />}
                        onClick={() => {
                          if (cursor === paths[scenario].length - 1) {
                            setCursor(0);
                            setSelected(paths[scenario][0]);
                          }
                          setPlaying(!playing);
                        }}
                      >
                        {playing ? '暂停播放' : '播放流程'}
                      </Button>
                    </Space>
                  </div>
                  <div className="publisher-flow-map">
                    {nodes.map((item, index) => (
                      <button
                        key={item.marker}
                        className={`publisher-flow-node ${selected === index ? 'is-current' : ''} ${role !== '全部' && !item.role.includes(role) ? 'is-muted' : ''}`}
                        onClick={() => {
                          setSelected(index);
                          setPlaying(false);
                        }}
                        aria-pressed={selected === index}
                      >
                        <span>
                          {item.marker} <ArrowRightOutlined />
                        </span>
                        <strong>{item.name}</strong>
                        <small>{item.role}</small>
                      </button>
                    ))}
                  </div>
                  <div className="publisher-flow-detail">
                    <div>
                      <Typography.Text className="publisher-eyebrow">
                        {node.marker} / {node.role}
                      </Typography.Text>
                      <Typography.Title level={3}>{node.name}</Typography.Title>
                      <Typography.Paragraph>{node.description}</Typography.Paragraph>
                      <Space orientation="vertical">
                        <Typography.Text>
                          <strong>输入：</strong>
                          {node.input}
                        </Typography.Text>
                        <Typography.Text>
                          <strong>结果：</strong>
                          {node.output}
                        </Typography.Text>
                      </Space>
                    </div>
                    <div>
                      <Typography.Text type="secondary">这个节点可以做什么</Typography.Text>
                      <ul>
                        {node.actions.map((action) => (
                          <li key={action}>{action}</li>
                        ))}
                      </ul>
                      <Link to={node.href}>
                        打开对应入口 <ArrowRightOutlined />
                      </Link>
                    </div>
                  </div>
                </Card>
                <Card title="用一篇当前文章对照流程" className="publisher-section">
                  <Select
                    aria-label="对照当前文章"
                    style={{ width: '100%' }}
                    placeholder="选择文章，定位其实际阶段"
                    options={articles.map((a) => ({ value: a.id, label: a.title }))}
                    onChange={(id) => {
                      const a = articles.find((a) => a.id === id)!;
                      const step =
                        a.state === 'published'
                          ? 5
                          : a.state === 'draft'
                            ? 4
                            : a.state === 'running'
                              ? a.action === 'publish'
                                ? 5
                                : 3
                              : a.state === 'attention'
                                ? a.draftId
                                  ? 5
                                  : 3
                                : 2;
                      setSelected(step);
                      setPlaying(false);
                    }}
                  />
                  <Space wrap className="publisher-section">
                    {articles.slice(0, 3).map((a) => (
                      <Link key={a.id} to={articlePath(a.id, a.accountId)}>
                        {a.title.slice(0, 14)}…
                      </Link>
                    ))}
                  </Space>
                </Card>
                <Alert
                  type="info"
                  showIcon
                  className="publisher-section"
                  title="流程播放只解释规则，不执行文章"
                  description={demoEnabled ? "实际模拟交付由文章页与演示时钟推进。内容自查在外部 AI，采集由用户或 AI 主动发起。" : "实际交付由系统调度和执行器推进，内容自查由外部 AI 负责，采集由用户或 AI 主动发起。"}
                />
              </>
            ),
          },
          { key: 'guide', label: '使用与接入', children: <IntegrationGuide /> },
          { key: 'experience', label: '共享经验', children: <SharedExperience /> },
        ]}
      />
    </PublisherShell>
  );
}
