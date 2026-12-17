import { request } from '../../services/request';
import { publisherApi as demoApi } from '../../services/business/api';
import {
  ArrowRightOutlined,
  CopyOutlined,
  DownloadOutlined,
  EditOutlined,
} from '@ant-design/icons';
import { Link, useLocation } from '@umijs/max';
import { Alert, App, Button, Card, Input, Space, Spin, Tag } from 'antd';
import { createElement, useEffect, useRef, useState } from 'react';
import { Can } from '../../components/Can';
import { localTime, demoEnabled } from '../../services/business/demo';
import { useDemo, useOperation } from './shared';
import {
  documentLink,
  documentationBundle,
  guideTopics,
  headingId,
  inlineParts,
  integrationPrompt,
  markdownBlocks,
  topicMarkdown,
} from './documentContent';
import type { Documents } from './documentContent';

declare const PUBLISHER_DOCS: Documents | null;

function InlineText({ text }: { text: string }) {
  return (
    <>
      {inlineParts(text).map((part, index) => {
        if (part.kind === 'code') return <code key={index}>{part.text}</code>;
        if (part.kind === 'strong') return <strong key={index}>{part.text}</strong>;
        if (part.kind === 'emphasis') return <em key={index}>{part.text}</em>;
        if (part.kind === 'link') {
          const href = documentLink(part.href);
          if (!href) return <span key={index}>{part.text}</span>;
          return href.startsWith('/business/') ? (
            <Link key={index} to={href}>
              {part.text}
            </Link>
          ) : (
            <a
              key={index}
              href={href}
              {...(href.startsWith('#') ? {} : { target: '_blank', rel: 'noopener noreferrer' })}
            >
              {part.text}
            </a>
          );
        }
        return <span key={index}>{part.text}</span>;
      })}
    </>
  );
}

function MarkdownDocument({ text, copy }: { text: string; copy: (text: string) => void }) {
  return (
    <div className="publisher-markdown">
      {markdownBlocks(text).map((block, index) => {
        switch (block.kind) {
          case 'heading':
            return createElement(
              `h${block.level}`,
              { id: headingId(block.text), key: index },
              <InlineText text={block.text} />,
            );
          case 'paragraph':
            return (
              <p key={index}>
                <InlineText text={block.text} />
              </p>
            );
          case 'quote':
            return (
              <blockquote key={index}>
                <InlineText text={block.text} />
              </blockquote>
            );
          case 'rule':
            return <hr key={index} />;
          case 'list':
            return block.ordered ? (
              <ol key={index} start={block.start}>
                {block.items.map((item, i) => (
                  <li key={i}>
                    <InlineText text={item} />
                  </li>
                ))}
              </ol>
            ) : (
              <ul key={index}>
                {block.items.map((item, i) => (
                  <li key={i}>
                    <InlineText text={item} />
                  </li>
                ))}
              </ul>
            );
          case 'table':
            return (
              <div className="publisher-document-table" key={index}>
                <table>
                  <thead>
                    <tr>
                      {block.rows[0].map((cell, i) => (
                        <th key={i}>
                          <InlineText text={cell} />
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {block.rows.slice(1).map((row, i) => (
                      <tr key={i}>
                        {row.map((cell, j) => (
                          <td key={j}>
                            <InlineText text={cell} />
                          </td>
                        ))}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            );
          case 'code':
            return block.language.toLowerCase() === 'mermaid' ? (
              <div className="publisher-document-flow" key={index}>
                <div>
                  <strong>完整流程图</strong>
                  <p>交稿、预览、草稿、发表与回流，可在流程总览按节点查看。</p>
                </div>
                <Link to="/business/process?tab=flow">
                  查看交互流程 <ArrowRightOutlined />
                </Link>
              </div>
            ) : (
              <div className="publisher-document-code" key={index}>
                <div>
                  <span>
                    {block.language === 'text' || !block.language ? '可复制内容' : block.language}
                  </span>
                  <Button
                    type="text"
                    size="small"
                    icon={<CopyOutlined />}
                    onClick={() => copy(block.text)}
                  >
                    复制内容
                  </Button>
                </div>
                <pre>
                  <code>{block.text}</code>
                </pre>
              </div>
            );
        }
      })}
    </div>
  );
}

function useDocumentCopy() {
  const { message, modal } = App.useApp();
  return async (text: string) => {
    try {
      if (!navigator.clipboard?.writeText) throw new Error('clipboard unavailable');
      await navigator.clipboard.writeText(text);
      void message.success('已复制');
    } catch {
      modal.info({
        title: '请手动复制以下内容',
        width: 640,
        content: (
          <Input.TextArea
            aria-label="待复制内容"
            readOnly
            value={text}
            autoSize={{ minRows: 5, maxRows: 14 }}
          />
        ),
        okText: '关闭',
      });
    }
  };
}

function downloadDocument(text: string, name: string) {
  const url = URL.createObjectURL(new Blob([text], { type: 'text/markdown;charset=utf-8' }));
  const link = document.createElement('a');
  link.href = url;
  link.download = name;
  link.click();
  setTimeout(() => URL.revokeObjectURL(url), 0);
}

export function IntegrationGuide() {
  const state = useDemo();
  const location = useLocation();
  const copy = useDocumentCopy();
  const reading = useRef<HTMLElement>(null);
  const requested = new URLSearchParams(location.search).get('section');
  const topic = guideTopics.find((item) => item.key === requested) ?? guideTopics[0];
  const [documents, setDocuments] = useState<Documents>(PUBLISHER_DOCS ?? { rules: '', integration: '', architecture: '' });
  const [loading, setLoading] = useState(!demoEnabled);
  const [error, setError] = useState('');
  const [version, setVersion] = useState('');
  const account = state.accounts.find((item) => item.id === state.selectedAccountId)!;
  const needed = [...new Set([...(topic.references ?? []).map(([source]) => source), ...(topic.source ? [topic.source] : []), ...(topic.key === 'quick' ? ['integration' as const] : [])])];
  useEffect(() => {
    if (demoEnabled) return;
    let active = true;
    setLoading(true); setError('');
    void Promise.all(needed.map(async (key) => {
      const doc = await request<{ content: string; required_version: string }>(`/business/documents/${key}`);
      return { key, ...doc };
    })).then((items) => {
      if (!active) return;
      setDocuments((previous) => ({ ...previous, ...Object.fromEntries(items.map((item) => [item.key, item.content])) }));
      setVersion(items[0]?.required_version ?? '');
    }).catch((e: unknown) => { if (active) setError(e instanceof Error ? e.message : '资料读取失败'); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [topic.key]);
  const content = topicMarkdown(documents, topic.key);
  const bundle = async () => {
    const complete: Documents = demoEnabled ? documents : Object.fromEntries(await Promise.all((['rules', 'integration', 'architecture'] as const).map(async (key) => [key, (await request<{ content: string }>(`/business/documents/${key}`)).content]))) as Documents;
    return documentationBundle(complete, state.experience.content, demoEnabled);
  };
  const prompt = integrationPrompt(documents.integration, { origin: window.location.origin, demo: demoEnabled, account });
  useEffect(() => {
    if (location.hash) {
      let id: string;
      try {
        id = decodeURIComponent(location.hash.slice(1));
      } catch {
        return;
      }
      const frame = requestAnimationFrame(() =>
        document.getElementById(id)?.scrollIntoView({ block: 'start' }),
      );
      return () => cancelAnimationFrame(frame);
    }
    if (window.scrollY > 120) reading.current?.scrollIntoView({ block: 'start' });
  }, [topic.key, location.hash]);
  return (
    <div className="publisher-guide">
      <aside className="publisher-guide-nav" aria-label="使用与接入目录">
        {['开始使用', '操作指南', '完整资料'].map((group) => (
          <div key={group}>
            <h3>{group}</h3>
            {guideTopics
              .filter((item) => item.group === group)
              .map((item) => (
                <Link
                  key={item.key}
                  to={`/business/process?tab=guide&section=${item.key}`}
                  aria-current={topic.key === item.key ? 'page' : undefined}
                >
                  {item.title}
                </Link>
              ))}
          </div>
        ))}
        <p>页面与导出资料共用正式文档。</p>
      </aside>
      <article className="publisher-guide-reading" ref={reading}>
        <div className="publisher-guide-heading">
          <div>
            <span className="publisher-eyebrow">使用与接入</span>
            <h2>{topic.title}</h2>
          </div>
          <Button
            type="text"
            size="small"
            icon={<CopyOutlined />}
            onClick={() =>
              void copy(
                `${window.location.origin}/business/process?tab=guide&section=${topic.key}${location.hash}`,
              )
            }
          >
            复制本节链接
          </Button>
        </div>
        <div className="publisher-guide-tools">
          <Space wrap>
            <Button size="small" icon={<CopyOutlined />} onClick={() => void bundle().then(copy).catch((e: Error) => setError(e.message))}>
              复制完整资料
            </Button>
            <Button
              size="small"
              icon={<DownloadOutlined />}
              onClick={() => void bundle().then((text) => downloadDocument(text, '内容工作台-完整接入资料.md')).catch((e: Error) => setError(e.message))}
            >
              下载 Markdown
            </Button>
          </Space>
          <span>完整资料供人工查阅，不随接入指令复制</span>
        </div>
        {topic.key === 'quick' && (
          <>
            <Alert
              type="info"
              showIcon
              title={demoEnabled ? "真实 API / MCP 尚未接通" : "私下配置凭据，复制短指令即可接入"}
              description={demoEnabled ? "演示使用离线资料；接入指令不会连接真实服务。" : "指令只包含地址、认证与读取入口；AI 接通后自行读取必要规则，身份以实际凭据为准。"}
            />
            <section className="publisher-quick-start">
              <div className="publisher-quick-heading">
                <strong>复制一次，让外部 AI 接手</strong>
                <Tag>{demoEnabled ? "接入演示" : "HTTP / MCP"}</Tag>
              </div>
              <Space wrap className="publisher-section">
                <span>当前公众号：{account.name}</span>

              </Space>
              <p>只复制下方短指令。令牌单独保存在 AI 私密配置，实际 AI 实例与绑定由服务端返回。</p>
              <Space wrap>
                <Button
                  type="primary"
                  icon={<CopyOutlined />}
                  disabled={loading || !prompt}
                  onClick={() => void copy(prompt)}
                >
                  复制接入指令
                </Button>
                <Can permission="business.connection.view">
                  <Link to="/business/operations">
                    前往运维配置凭据 <ArrowRightOutlined />
                  </Link>
                </Can>
              </Space>
              <blockquote>{prompt}</blockquote>
            </section>
            <div className="publisher-guide-route">
              <span>确认公众号与能力</span>
              <ArrowRightOutlined />
              <span>读取规则与资料</span>
              <ArrowRightOutlined />
              <span>交稿并预览</span>
              <ArrowRightOutlined />
              <span>查询实际结果</span>
            </div>
          </>
        )}
        {error && <Alert type="error" showIcon title={error} />}
        {loading && <Spin tip="正在读取最新资料" />}
        {!loading && version && <Tag>运营规范版本 {version.slice(0, 8)}</Tag>}
        <MarkdownDocument text={content} copy={(text) => void copy(text)} />
        <footer className="publisher-guide-footer">
          <span>正式规则随系统版本维护；共享经验由人工或 AI 维护。</span>
          <Link to="/business/process?tab=experience">
            查看共享经验 <ArrowRightOutlined />
          </Link>
        </footer>
      </article>
    </div>
  );
}

export function SharedExperience() {
  const state = useDemo();
  const run = useOperation();
  const copy = useDocumentCopy();
  const [editing, setEditing] = useState(false);
  const [draft, setDraft] = useState('');
  const experience = state.experience;
  return (
    <Card
      className="publisher-experience"
      title={
        <div>
          <strong>共享 AI 接入经验</strong>
          <p>沉淀通用对接方法与已验证的处理办法，供下一位 AI 继续使用。</p>
        </div>
      }
      extra={
        !editing && (
          <Can permission="business.experience.update">
            <Button
              icon={<EditOutlined />}
              onClick={() => {
                setDraft(experience.content);
                setEditing(true);
              }}
            >
              编辑经验
            </Button>
          </Can>
        )
      }
    >
      <div className="publisher-experience-meta">
        <Tag>全系统通用</Tag>
        <span>来源：{experience.source}</span>
        <span>更新于 {localTime(experience.at)}</span>
        <Button
          size="small"
          type="text"
          icon={<CopyOutlined />}
          onClick={() => void copy(experience.content)}
        >
          复制已保存经验
        </Button>
      </div>
      <p className="publisher-experience-notice">
        请记录接入准备、交稿注意、异常处理和 AI
        交接经验。账号私有要求请放账号页，凭据请在运维单独管理；经验文字不改变正式规则或权限。
      </p>
      {editing ? (
        <>
          <Input.TextArea
            aria-label="共享 AI 接入经验"
            value={draft}
            onChange={(event) => setDraft(event.target.value)}
            autoSize={{ minRows: 14, maxRows: 30 }}
          />
          <div className="publisher-experience-actions">
            <span>支持 Markdown 标题、列表、表格和代码块；保存后供外部 AI 读取和交接。</span>
            <Space>
              <Button
                onClick={() => {
                  setDraft('');
                  setEditing(false);
                }}
              >
                取消编辑
              </Button>
              <Can permission="business.experience.update">
                <Button
                  type="primary"
                  onClick={async () => {
                    const saved = await run(async () => {
                      await demoApi.saveExperience(draft);
                      return true;
                    }, demoEnabled ? '通用接入经验已保存（模拟）' : '通用接入经验已保存');
                    if (saved) setEditing(false);
                  }}
                >
                  保存经验
                </Button>
              </Can>
            </Space>
          </div>
        </>
      ) : (
        <MarkdownDocument text={experience.content} copy={(text) => void copy(text)} />
      )}
    </Card>
  );
}
