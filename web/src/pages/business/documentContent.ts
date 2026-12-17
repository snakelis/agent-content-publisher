export type DocumentKey = 'rules' | 'integration' | 'architecture';
export type Documents = Record<DocumentKey, string>;
export interface DocumentSection {
  id: string;
  title: string;
  content: string;
}
export const headingId = (title: string) =>
  title
    .normalize('NFKC')
    .toLowerCase()
    .replace(/[^\p{L}\p{N}\s-]/gu, '')
    .trim()
    .replace(/\s+/g, '-');

export function documentSections(markdown: string): DocumentSection[] {
  const sections: DocumentSection[] = [];
  let current: DocumentSection = { id: 'introduction', title: '说明', content: '' };
  let fence = false;
  for (const line of markdown.replace(/\r\n/g, '\n').split('\n')) {
    if (/^\s*```/.test(line)) fence = !fence;
    const match = !fence && line.match(/^## (.+)$/);
    if (match) {
      if (current.content.trim()) sections.push(current);
      current = { id: headingId(match[1]), title: match[1], content: '' };
    } else current.content += `${line}\n`;
  }
  if (current.content.trim()) sections.push(current);
  return sections;
}

export function tableCells(line: string): string[] {
  const cells: string[] = [];
  let cell = '',
    code = false,
    escaped = false;
  for (const char of line
    .trim()
    .replace(/^\|/, '')
    .replace(/(?<!\\)\|$/, '')) {
    if (escaped) {
      cell += ['|', '\\', '`'].includes(char) ? char : `\\${char}`;
      escaped = false;
      continue;
    }
    if (char === '\\') {
      escaped = true;
      continue;
    }
    if (char === '`') code = !code;
    if (char === '|' && !code) {
      cells.push(cell.trim());
      cell = '';
    } else cell += char;
  }
  if (escaped) cell += '\\';
  cells.push(cell.trim());
  return cells;
}
export type MarkdownBlock =
  | { kind: 'heading'; level: number; text: string }
  | { kind: 'paragraph' | 'quote'; text: string }
  | { kind: 'list'; ordered: boolean; start: number; items: string[] }
  | { kind: 'table'; rows: string[][] }
  | { kind: 'code'; language: string; text: string }
  | { kind: 'rule' };

// shortcut: 仅解析项目资料使用的常见 Markdown，出现复杂嵌套语法时再采用完整解析器。
export function markdownBlocks(markdown: string): MarkdownBlock[] {
  const lines = markdown.replace(/\r\n/g, '\n').split('\n');
  const blocks: MarkdownBlock[] = [];
  const isTable = (index: number) => {
    if (!lines[index]?.includes('|')) return false;
    const separator = tableCells(lines[index + 1] ?? '');
    return (
      tableCells(lines[index]).length === separator.length &&
      separator.every((cell) => /^:?-{3,}:?$/.test(cell))
    );
  };
  const isStart = (index: number) =>
    /^(#{1,6}\s|\s*```|\s*>|\s*[-*]\s|\s*\d+[.)]\s|\s*-{3,}\s*$)/.test(lines[index]) ||
    isTable(index);
  let i = 0;
  while (i < lines.length) {
    const line = lines[i];
    if (!line.trim()) {
      i++;
      continue;
    }
    const fence = line.match(/^\s*```([^\s`]*)\s*$/);
    if (fence) {
      const content: string[] = [];
      i++;
      while (i < lines.length && !/^\s*```\s*$/.test(lines[i])) content.push(lines[i++]);
      i++;
      blocks.push({ kind: 'code', language: fence[1], text: content.join('\n') });
      continue;
    }
    const heading = line.match(/^(#{1,6})\s+(.+)$/);
    if (heading) {
      blocks.push({ kind: 'heading', level: heading[1].length, text: heading[2] });
      i++;
      continue;
    }
    if (/^\s*-{3,}\s*$/.test(line)) {
      blocks.push({ kind: 'rule' });
      i++;
      continue;
    }
    if (isTable(i)) {
      const rows = [tableCells(line)];
      i += 2;
      while (i < lines.length && lines[i].trim() && lines[i].includes('|'))
        rows.push(tableCells(lines[i++]));
      blocks.push({ kind: 'table', rows });
      continue;
    }
    const list = line.match(/^\s*(?:([-*])|(\d+)[.)])\s+(.+)$/);
    if (list) {
      const items: string[] = [];
      while (i < lines.length) {
        const item = lines[i].match(/^\s*(?:([-*])|(\d+)[.)])\s+(.+)$/);
        if (!item || Boolean(item[2]) !== Boolean(list[2])) break;
        let text = item[3];
        i++;
        while (i < lines.length && lines[i].trim() && !isStart(i)) text += ` ${lines[i++].trim()}`;
        items.push(text);
      }
      blocks.push({ kind: 'list', ordered: Boolean(list[2]), start: Number(list[2] ?? 1), items });
      continue;
    }
    if (/^\s*>/.test(line)) {
      const content: string[] = [];
      while (i < lines.length && /^\s*>/.test(lines[i]))
        content.push(lines[i++].replace(/^\s*>\s?/, ''));
      blocks.push({ kind: 'quote', text: content.join('\n') });
      continue;
    }
    let text = line;
    i++;
    while (i < lines.length && lines[i].trim() && !isStart(i)) text += ` ${lines[i++].trim()}`;
    blocks.push({ kind: 'paragraph', text });
  }
  return blocks;
}

export type InlinePart =
  | { kind: 'text' | 'code' | 'strong' | 'emphasis'; text: string }
  | { kind: 'link'; text: string; href: string };
export function inlineParts(text: string): InlinePart[] {
  const expression = /(`[^`\n]+`|\*\*[^*\n]+\*\*|\[[^\]\n]+\]\([^)\n]+\)|\*[^*\n]+\*)/g;
  const parts: InlinePart[] = [];
  let cursor = 0;
  for (const match of text.matchAll(expression)) {
    if (match.index > cursor) parts.push({ kind: 'text', text: text.slice(cursor, match.index) });
    const value = match[0];
    if (value.startsWith('`')) parts.push({ kind: 'code', text: value.slice(1, -1) });
    else if (value.startsWith('**')) parts.push({ kind: 'strong', text: value.slice(2, -2) });
    else if (value.startsWith('*')) parts.push({ kind: 'emphasis', text: value.slice(1, -1) });
    else {
      const link = value.match(/^\[([^\]]+)\]\((.+)\)$/)!;
      parts.push({ kind: 'link', text: link[1], href: link[2] });
    }
    cursor = match.index + value.length;
  }
  if (cursor < text.length) parts.push({ kind: 'text', text: text.slice(cursor) });
  return parts;
}

export function documentLink(raw: string): string | undefined {
  if (/^#[^\s]*$/.test(raw)) return raw;
  if (/^https?:\/\//i.test(raw)) {
    try {
      const url = new URL(raw);
      return ['http:', 'https:'].includes(url.protocol) ? url.href : undefined;
    } catch {
      return undefined;
    }
  }
  const [file, anchor] = raw.replace(/^\.\//, '').split('#');
  const routes: Record<string, DocumentKey> = {
    '产品与流程.md': 'rules',
    '外部AI接入.md': 'integration',
    '系统架构.md': 'architecture',
  };
  if (!Object.hasOwn(routes, file)) return undefined;
  return `/business/process?tab=guide&section=${routes[file]}${anchor ? `#${anchor}` : ''}`;
}

export const guideTopics: {
  key: string;
  title: string;
  group: string;
  source?: DocumentKey;
  references?: [DocumentKey, string][];
}[] = [
  {
    key: 'quick',
    title: '快速接入',
    group: '开始使用',
    references: [
      ['integration', '一句话接入的目标'],
      ['integration', '首次配置与接入回执'],
      ['integration', '首次读取'],
      ['integration', '你负责的内容'],
    ],
  },
  {
    key: 'delivery',
    title: '交稿与预览',
    group: '操作指南',
    references: [
      ['rules', '二、收稿与预览'],
      ['integration', '交稿与用户反馈'],
      ['integration', '模板：逐篇交稿与结果记录'],
    ],
  },
  {
    key: 'revision',
    title: '修改、暂停与重交',
    group: '操作指南',
    references: [
      ['rules', '三、本篇字段与唯一交付时间'],
      ['rules', '五、状态与可用动作'],
    ],
  },
  {
    key: 'publish',
    title: '草稿、发表与同步',
    group: '操作指南',
    references: [
      ['rules', '四、公众号交付与发表'],
      ['integration', '结果、异常和内容自查'],
    ],
  },
  {
    key: 'exceptions',
    title: '异常与删除',
    group: '操作指南',
    references: [
      ['rules', '六、失败、队列和账号暂停'],
      ['rules', '七、内容问题与删除'],
      ['rules', '八、通知'],
      ['rules', '九、同标题提示'],
    ],
  },
  {
    key: 'data',
    title: '数据、复盘与 AI 交接',
    group: '操作指南',
    references: [
      ['rules', '十、数据、自查与复盘'],
      ['integration', '接入经验和交接'],
      ['integration', '模板：账号与运营要求'],
      ['integration', '模板：选题与生产安排'],
      ['integration', '模板：采集与复盘'],
      ['integration', '模板：AI 交接'],
    ],
  },
  { key: 'rules', title: '完整产品规则', group: '完整资料', source: 'rules' },
  { key: 'integration', title: '完整接入规范', group: '完整资料', source: 'integration' },
  { key: 'architecture', title: '架构与接口契约', group: '完整资料', source: 'architecture' },
];

export function topicMarkdown(documents: Documents, key: string): string {
  const topic = guideTopics.find((item) => item.key === key) ?? guideTopics[0];
  if (topic.source) return documents[topic.source].replace(/^# .+\n/, '').trim();
  return (topic.references ?? [])
    .map(([source, title]) => {
      const section = documentSections(documents[source]).find((item) => item.title === title);
      return section ? `## ${section.title}\n\n${section.content.trim()}` : '';
    })
    .join('\n\n');
}

export function integrationPrompt(
  markdown: string,
  context: {
    origin: string;
    account: { id: number; name: string };
    client?: { id: number; name: string };
    demo?: boolean;
  },
): string {
  const section = documentSections(markdown).find((item) => item.title === '模板：完整接入指令');
  const template = section?.content.match(/```text\r?\n([\s\S]*?)\r?\n```/)?.[1] ?? '';
  const values: Record<string, string> = {
    mode_notice: context.demo === false ? '' : '当前仅为演示，真实 HTTP API 与 MCP 尚未接通；只分析示例，不宣称已连接、交稿或发表。',
    system_url: context.origin,
    guide_url: `${context.origin}/business/process?tab=guide&section=quick`,
    account_name: JSON.stringify(context.account.name),
    account_id: String(context.account.id),
    client_name: context.client ? JSON.stringify(context.client.name) : '尚无启用实例，请在运维创建独立凭据',
    client_id: context.client ? String(context.client.id) : '未配置',
  };
  return template.replace(/\{\{([a-z_]+)\}\}/g, (placeholder, key: string) => values[key] ?? placeholder);
}
export function documentationBundle(documents: Documents, experience: string, demo = true): string {
  return [
    '# 内容工作台 · 完整接入资料',
    demo ? '**当前仅为演示资料：真实 HTTP API、MCP 和公众号执行尚未接通。凭据单独配置；本资料不包含账号私有内容。**' : '**凭据单独配置；以服务返回的规则版本、账号绑定和可用能力为准，本资料不含账号私有内容。**',
    documents.integration,
    documents.rules,
    documents.architecture,
    `# 共享 AI 接入经验\n\n${experience}`,
  ].join('\n\n---\n\n');
}
