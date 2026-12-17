import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runInNewContext } from 'node:vm';
import test from 'node:test';
import ts from 'typescript';

const project = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const module = { exports: {} };
runInNewContext(
  ts.transpileModule(
    readFileSync(resolve(project, 'web/src/pages/business/documentContent.ts'), 'utf8'),
    {
      compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
    },
  ).outputText,
  { module, exports: module.exports, URL },
);
const {
  documentSections,
  tableCells,
  markdownBlocks,
  inlineParts,
  documentLink,
  guideTopics,
  topicMarkdown,
  integrationPrompt,
  documentationBundle,
} = module.exports;
const documents = Object.fromEntries(
  [
    ['rules', '产品与流程'],
    ['integration', '外部AI接入'],
    ['architecture', '系统架构'],
  ].map(([key, name]) => [key, readFileSync(resolve(project, `doc/${name}.md`), 'utf8')]),
);
const plain = (value) => JSON.parse(JSON.stringify(value));

test('章节导航支持中文与 CRLF，代码块中的二级标题不成为目录', () => {
  const parts = documentSections(
    '# 文档\r\n\r\n## 交稿\r\n正文\r\n```text\r\n## 模板内容\r\n```\r\n\r\n## 同步\r\n说明',
  );
  assert.deepEqual(plain(parts.map((part) => part.title)), ['说明', '交稿', '同步']);
  assert.match(parts[1].content, /## 模板内容/);
  assert.equal(parts[2].id, '同步');
});

test('按场景的指南完整引用现有章节，不另造规则或丢失模板', () => {
  for (const topic of guideTopics) {
    assert.ok(topicMarkdown(documents, topic.key).trim(), topic.title);
    for (const [source, title] of topic.references ?? [])
      assert.ok(
        documentSections(documents[source]).some((part) => part.title === title),
        title,
      );
  }
  assert.match(topicMarkdown(documents, 'data'), /外部定时任务实际位置/);
  assert.match(topicMarkdown(documents, 'data'), /模板：AI 交接/);
  assert.equal(topicMarkdown(documents, 'rules'), documents.rules.replace(/^# .+\n/, '').trim());
});

test('表格保留行内代码和转义竖线，规范内真实表格与流程块可以识别', () => {
  assert.deepEqual(plain(tableCells('| 字段 | `A|B` | x\\|y |')), ['字段', '`A|B`', 'x|y']);
  assert.deepEqual(plain(tableCells(String.raw`| 路径 | C:\docs\稿件.docx |`)), [
    '路径',
    String.raw`C:\docs\稿件.docx`,
  ]);
  const blocks = markdownBlocks(documents.rules);
  assert.ok(blocks.filter((block) => block.kind === 'table').length >= 2);
  assert.equal(
    blocks.filter((block) => block.kind === 'code' && block.language === 'mermaid').length,
    0,
  );
  assert.ok(
    markdownBlocks(documents.integration).filter((block) => block.kind === 'code').length >= 5,
  );
});

test('列表、引用、模板与行内格式分别识别，纯文本不被当作 HTML', () => {
  const blocks = markdownBlocks(
    '## 示例\n\n1. 第一步\n   补充说明\n2. 第二步\n\n> 注意\n\n```text\n标题：\n```\n\n<script>alert(1)</script>',
  );
  assert.deepEqual(plain(blocks.find((block) => block.kind === 'list').items), [
    '第一步 补充说明',
    '第二步',
  ]);
  assert.equal(blocks.find((block) => block.kind === 'quote').text, '注意');
  assert.equal(blocks.find((block) => block.kind === 'code').text, '标题：');
  assert.equal(blocks.at(-1).text, '<script>alert(1)</script>');
  assert.deepEqual(
    plain(inlineParts('**重点** 与 `id`、[规则](产品与流程.md)')).map((part) => part.kind),
    ['strong', 'text', 'code', 'text', 'link'],
  );
});

test('只生成受控文档链接、锚点与 HTTP(S)，拒绝危险方案和任意内部路径', () => {
  assert.equal(
    documentLink('系统架构.md#共用业务能力'),
    '/business/process?tab=guide&section=architecture#共用业务能力',
  );
  assert.equal(documentLink('#状态'), '#状态');
  assert.equal(documentLink('https://example.invalid/guide'), 'https://example.invalid/guide');
  for (const value of [
    'javascript:alert(1)',
    'data:text/html,<script>',
    'file:///etc/passwd',
    '//example.invalid',
    '/api/v1/users',
    '__proto__',
    'constructor',
    '../secret.md',
  ])
    assert.equal(documentLink(value), undefined, value);
});

test('正式接入只复制短指令，身份来自令牌，唯一必读不超过预算', () => {
  const prompt = integrationPrompt(documents.integration, {
    origin: 'https://workbench.example.invalid', demo: false,
    account: { id: 8, name: '测试公众号' }, client: { id: 12, name: '示例客户端 A' },
  });
  assert.ok(prompt.length < 1000);
  assert.ok(prompt.length + documents.rules.length <= 6000);
  assert.match(prompt, /\/api\/v1\/agent\/bootstrap/);
  assert.match(prompt, /document_catalog/);
  assert.match(prompt, /required_version/);
  assert.match(prompt, /summary=true/);
  assert.match(prompt, /测试公众号/);
  assert.match(prompt, /首次接入只读验证/);
  assert.doesNotMatch(prompt, /示例客户端 A|ID 12|全部必读全文|当前仅为演示|\{\{[a-z_]+\}\}/);
  assert.ok(!prompt.includes(documents.architecture));
});

test('演示边界保留，完整资料下载独立提供而不充当接入指令', () => {
  const prompt = integrationPrompt(documents.integration, { origin: 'http://localhost:5192', account: { id: 23, name: '另一个公众号' } });
  assert.match(prompt, /当前仅为演示/);
  assert.doesNotMatch(prompt, /尚无启用实例|ID 未配置/);
  const bundle = documentationBundle(documents, '## 已保存经验\n明确核对真实结果');
  assert.ok(bundle.includes(documents.rules));
  assert.ok(bundle.includes(documents.architecture));
  assert.match(bundle, /明确核对真实结果/);
  assert.ok(bundle.length > prompt.length);
});
