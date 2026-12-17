import { Link, useLocation } from '@umijs/max';
import { Alert, Button, Card, Empty, Pagination, Select, Space, Spin, Tag, Typography } from 'antd';
import { useEffect, useState } from 'react';
import { request, requestPaginated } from '../../services/request';
import { demoEnabled, localTime } from '../../services/business/demo';
import type { ExecutionRecord } from '../../services/business/types';
import { useDemo } from './shared';

const kinds = { draft: '保存草稿', publish: '正式发表', article_metrics: '文章数据采集', account_metrics: '账号数据采集', history: '同步历史文章', login: '账号登录', reconcile_draft: '核对草稿', reconcile_publish: '核对发表' };
const statuses = { queued: '排队中', leased: '执行中', retry: '等待重试', succeeded: '已完成', attention: '需要处理', cancelled: '已取消' };
export default function ExecutionRecords() {
  const state = useDemo();
  const location = useLocation();
  const accountId = state.selectedAccountId;
  const selected = Number(new URLSearchParams(location.search).get('operation'));
  const [kind, setKind] = useState<string>();
  const [status, setStatus] = useState<string>();
  const [page, setPage] = useState(1);
  const [rows, setRows] = useState<ExecutionRecord[]>([]);
  const [focused, setFocused] = useState<ExecutionRecord>();
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [reload, setReload] = useState(0);
  useEffect(() => {
    if (demoEnabled) { setLoading(false); return; }
    let active = true;
    let pending = false;
    const load = async () => {
      if (pending) return;
      pending = true;
      try {
        const result = await requestPaginated<ExecutionRecord>(`/business/accounts/${accountId}/operations`, { params: { page, per_page: 15, kind, status } });
        const focus = selected && !result.data.some((op) => op.id === selected) ? await request<ExecutionRecord>(`/business/accounts/${accountId}/operations/${selected}`) : undefined;
        if (active) { setRows(result.data); setTotal(result.pagination?.total ?? result.data.length); setFocused(focus); setError(''); }
      } catch (e) { if (active) setError(e instanceof Error ? e.message : '执行记录读取失败'); }
      finally { pending = false; if (active) setLoading(false); }
    };
    setLoading(true); void load();
    const timer = window.setInterval(() => { if (!document.hidden) void load(); }, 10000);
    return () => { active = false; window.clearInterval(timer); };
  }, [accountId, selected, page, kind, status, reload]);
  const render = (op: ExecutionRecord) => <Card size="small" key={op.id} style={{ borderColor: selected === op.id ? '#4f46e5' : undefined }}>
    <Space wrap><strong>#{op.id} · {op.kind_label}</strong><Tag color={op.status === 'succeeded' ? 'success' : op.status === 'attention' ? 'warning' : 'processing'}>{op.status_label}</Tag></Space>
    <p>{op.article_href ? <Link to={op.article_href}>{op.article_title}</Link> : op.article_title ?? '账号操作'}</p>
    <Typography.Text type="secondary">提交 {localTime(Date.parse(op.created_at))} · 更新 {localTime(Date.parse(op.updated_at))}</Typography.Text>
    {op.error && <Alert showIcon type="warning" title={op.error} style={{ marginTop: 12 }} />}
  </Card>;
  return <Space orientation="vertical" style={{ width: '100%' }} size={16}>
    <Space wrap><Select aria-label="任务类型" placeholder="全部任务类型" allowClear value={kind} style={{ width: 180 }} options={Object.entries(kinds).map(([value, label]) => ({ value, label }))} onChange={(value) => { setKind(value); setPage(1); }} />
      <Select aria-label="任务状态" placeholder="全部状态" allowClear value={status} style={{ width: 150 }} options={Object.entries(statuses).map(([value, label]) => ({ value, label }))} onChange={(value) => { setStatus(value); setPage(1); }} />
      <Button onClick={() => setReload(reload + 1)}>刷新记录</Button></Space>
    <Typography.Text type="secondary">记录实际执行结果；采集失败不改变文章状态。需要再次操作时，请回到对应文章或账号。未知发表结果不能直接重发。</Typography.Text>
    {error && <Alert type="error" showIcon title={error} />}
    {loading ? <Spin /> : <>{focused && render(focused)}{rows.map(render)}{!rows.length && <Empty description={demoEnabled ? '演示模式不生成真实执行记录' : '没有符合条件的执行记录'} />}</>}
    <Pagination current={page} pageSize={15} total={total} showSizeChanger={false} onChange={setPage} />
  </Space>;
}
