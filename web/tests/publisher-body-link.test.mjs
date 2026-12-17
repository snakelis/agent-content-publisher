import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import test from 'node:test';
import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import * as jsxRuntime from 'react/jsx-runtime';
import ts from 'typescript';

const shared = readFileSync(new URL('../src/pages/business/shared.tsx', import.meta.url), 'utf8');
const source = ts.createSourceFile('shared.tsx', shared, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
const bodyLink = source.statements.find((node) => ts.isFunctionDeclaration(node) && node.name?.text === 'BodyLink');
const module = { exports: {} };
runInNewContext(ts.transpileModule(bodyLink.getText(source), {
  compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX },
}).outputText, {
  module, exports: module.exports,
  require: () => jsxRuntime,
  Link: ({ to, children, ...props }) => createElement('a', { ...props, href: to, 'data-internal': true }, children),
});
const { BodyLink } = module.exports;

test('公众号正文使用原始外链，新窗口打开且不交给站内路由', () => {
  const href = 'https://mp.weixin.qq.com/s/example-article-b';
  const html = renderToStaticMarkup(createElement(BodyLink, { href, className: 'publisher-body-link' }, '查看正文'));
  assert.ok(html.includes(`href="${href}"`));
  assert.ok(html.includes('target="_blank"'));
  assert.ok(html.includes('rel="noopener noreferrer"'));
  assert.ok(html.includes('class="publisher-body-link"'));
  assert.ok(!html.includes('data-internal'));
});

test('演示正文继续使用站内导航，保留演示内存', () => {
  const href = '/business/articles/3/body?account=1';
  const html = renderToStaticMarkup(createElement(BodyLink, { href }, '查看正文'));
  assert.ok(html.includes(`href="${href}"`));
  assert.ok(html.includes('data-internal="true"'));
  assert.ok(!html.includes('target="_blank"'));
});

test('仅有日期的历史保留日期精度，不伪造发表时间', () => {
  const code = readFileSync(new URL('../src/pages/business/presentation.ts', import.meta.url), 'utf8');
  const presentation = { exports: {} };
  runInNewContext(ts.transpileModule(code, { compilerOptions: { module: ts.ModuleKind.CommonJS } }).outputText,
    { module: presentation, exports: presentation.exports });
  const time = presentation.exports.primaryTime({ state: 'published', publishedDate: '2026-11-28' });
  assert.equal(time.at, undefined);
  assert.equal(time.date, '2026-11-28');
  assert.equal(time.label, '实际发表');
});
