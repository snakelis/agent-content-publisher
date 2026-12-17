import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import test from 'node:test';
import ts from 'typescript';

const code = ts.transpileModule(
  readFileSync(new URL('../src/services/business/requestKey.ts', import.meta.url), 'utf8'),
  { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } },
).outputText;

function load(crypto) {
  const module = { exports: {} };
  runInNewContext(code, { module, exports: module.exports, crypto });
  return module.exports.requestKey;
}

test('HTTP 环境没有 randomUUID 时仍生成独立、可被后端接受的 UUID v4 请求键', () => {
  const key = load({ getRandomValues: (bytes) => webcrypto.getRandomValues(bytes) });
  const keys = Array.from({ length: 256 }, () => key());
  assert(keys.every((value) => /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(value)));
  assert.equal(new Set(keys).size, keys.length);
});

test('保留随机字节，仅设置 UUID 版本与变体位', () => {
  for (const [byte, expected] of [[0, '00000000-0000-4000-8000-000000000000'], [255, 'ffffffff-ffff-4fff-bfff-ffffffffffff']]) {
    const key = load({ getRandomValues: (bytes) => bytes.fill(byte) });
    assert.equal(key(), expected);
  }
});
