#!/usr/bin/env python3
"""在独立本地环境模拟 Codex 接入，调用真实 HTTP/MCP 和模拟平台执行器；不操作公众号。"""
import argparse
import base64
import hashlib
import io
import json
import struct
import subprocess
import sys
import tempfile
import uuid
import zipfile
import zlib
from datetime import datetime, timezone
from pathlib import Path

import requests

ROOT = Path(__file__).resolve().parents[1]


def manuscript(text='这是真实上传并由服务端解析的本地验收正文。'):
    output = io.BytesIO()
    with zipfile.ZipFile(output, 'w', zipfile.ZIP_DEFLATED) as archive:
        archive.writestr('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>')
        archive.writestr('word/document.xml', f'<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>{text}</w:t></w:r></w:p></w:body></w:document>')
    return output.getvalue()


def cover():
    def chunk(kind, data):
        return struct.pack('!I', len(data)) + kind + data + struct.pack('!I', zlib.crc32(kind + data) & 0xffffffff)
    pixels = b''.join(b'\0' + bytes([86, 112, 223]) * 120 for _ in range(80))
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('!IIBBBBB', 120, 80, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(pixels)) + chunk(b'IEND', b'')


class Agent:
    def __init__(self, config):
        self.base = config['base_url'].rstrip('/')
        if not self.base.startswith(('http://127.0.0.1:', 'http://localhost:')):
            raise ValueError('自动验证仅允许独立本地 HTTP 服务。')
        self.session = requests.Session()
        self.session.headers.update({'Authorization': 'Bearer ' + config['agent_token'], 'Accept': 'application/json'})
        self.account = None

    def call(self, method, path, payload=None, files=None, key=None, expected=200):
        headers = {'Idempotency-Key': key or str(uuid.uuid4())} if method != 'GET' else {}
        kwargs = {'data': payload, 'files': files} if files else {'json': payload}
        response = self.session.request(method, self.base + '/api/v1/agent/' + path, headers=headers, timeout=60, allow_redirects=False, **kwargs)
        assert response.status_code == expected, f"{method} {path}: HTTP {response.status_code}, {response.json().get('code')}"
        result = response.json()
        assert result['success'], result.get('code')
        return result['data']

    def path(self, suffix):
        return f'accounts/{self.account}{suffix}'

    def mcp(self, name, arguments):
        metadata = {'io.modelcontextprotocol/protocolVersion': '2026-07-28', 'io.modelcontextprotocol/clientInfo': {'name': 'Codex-local-verification', 'version': '1'}, 'io.modelcontextprotocol/clientCapabilities': {}}
        response = self.session.post(self.base + '/api/v1/agent/mcp', headers={'MCP-Protocol-Version': '2026-07-28', 'Mcp-Method': 'tools/call', 'Mcp-Name': name}, json={'jsonrpc': '2.0', 'id': str(uuid.uuid4()), 'method': 'tools/call', 'params': {'name': name, 'arguments': arguments, '_meta': metadata}}, timeout=60)
        assert response.status_code == 200, f'MCP {name}: HTTP {response.status_code}'
        result = response.json()
        assert 'result' in result, f'MCP {name}: protocol error'
        assert not result['result'].get('isError'), f'MCP {name}: {result["result"].get("structuredContent", {}).get("code")}'
        return result['result']['structuredContent']['data']


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--config', required=True, type=Path, help='含本地 base_url、agent_token 的私有 JSON')
    parser.add_argument('--worker-config', required=True, type=Path)
    parser.add_argument('--report', type=Path)
    args = parser.parse_args()
    config = json.loads(args.config.read_text())
    agent = Agent(config)
    checks = []
    bootstrap = agent.call('GET', 'bootstrap')
    assert bootstrap['contract_version'] == 'lightweight-1'
    agent.account = bootstrap['account']['id']
    assert agent.account == config['account_id']
    directory = agent.call('GET', 'documents')
    for doc in directory['documents']:
        full = agent.call('GET', 'documents/' + doc['id'])
        assert hashlib.sha256(full['content'].encode()).hexdigest() == full['version']
        assert full['rules_version'] == directory['rules_version']
    agent.call('GET', agent.path('/context'))
    experience = agent.call('GET', 'experience')
    assert agent.mcp('publisher_bootstrap', {})['account']['id'] == agent.account
    checks.append('独立凭据、绑定公众号、三份全文 SHA-256、上下文与 MCP 自举')
    title = '本地整体验收 · ' + datetime.now().strftime('%m%d-%H%M%S')
    word, image = manuscript(), cover()
    files = {'word': ('验收正文.docx', word, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'), 'cover': ('验收封面.png', image, 'image/png')}
    key = str(uuid.uuid4())
    first = agent.call('POST', agent.path('/articles'), {'title': title, 'target': 'draft'}, files, key, 201)
    repeated = agent.call('POST', agent.path('/articles'), {'title': title, 'target': 'draft'}, files, key, 201)
    assert repeated['id'] == first['id']
    path = agent.path(f'/articles/{first["id"]}')
    preview = agent.call('GET', path + '/preview')
    assert '本地验收正文' in preview['html']
    paused = agent.call('POST', path + '/actions', {'action': 'pause', 'expected_revision': first['revision']})['article']
    assert paused['state'] == 'paused'
    changed = agent.call('POST', path + '/manuscript', {'expected_revision': paused['revision']}, {'word': ('修订正文.docx', manuscript('原记录重新交稿后的正文。'), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')})
    assert changed['id'] == first['id'] and changed['state'] == 'waiting'
    assert '重新交稿后的正文' in agent.call('GET', path + '/preview')['html']
    checks.append('真实 DOCX 上传／解析、同键防重、暂停及原记录重交')
    now = datetime.now(timezone.utc).isoformat()
    changed = agent.call('POST', path + '/settings', {'expected_revision': changed['revision'], 'delivery_at': now, 'target': 'publish'})

    def tick():
        subprocess.run(['php', 'api/artisan', 'publisher:tick', '--no-notifications'], cwd=ROOT, check=True, capture_output=True)
    def worker():
        subprocess.run([sys.executable, str(ROOT / 'worker/runner.py'), '--config', str(args.worker_config), '--mock', '--once'], cwd=ROOT, check=True, capture_output=True)

    for _ in range(12):
        tick(); worker()
        final = agent.call('GET', path)
        if final['state'] == 'published':
            break
    assert final['state'] == 'published' and final['platform']['body_url']
    assert final['uploaded_at'] and final['drafted_at'] and final['published_at']
    checks.append('真实调度／领取／提交检查点／回执，模拟草稿到正式发表')
    collection = agent.mcp('publisher_collect', {'scope': 'articles', 'article_ids': [first['id']], 'idempotency_key': str(uuid.uuid4())})
    assert collection['operations']
    worker()
    metrics = agent.call('GET', path + '/metrics')
    assert metrics['latest']['data']['values']['readers'] == 0
    assert agent.call('GET', path)['state'] == 'published'
    agent.call('POST', agent.path('/collections'), {'scope': 'account'}, expected=202)
    worker()
    account_metrics = agent.call('GET', agent.path('/metrics'))
    assert account_metrics['latest']['data']['values']['followers'] == 0
    checks.append('外部 AI 显式触发单篇／账号采集，零值保留且不改变文章状态')
    review = agent.mcp('publisher_save_review', {'title': '本地验收复盘', 'content': '本地模拟数据仅用于验证链路；实际写稿方向仍由外部 AI 调整。', 'article_ids': [first['id']], 'idempotency_key': str(uuid.uuid4())})
    assert review['article_ids'] == [first['id']]
    saved = agent.mcp('publisher_update_experience', {'content': experience['content'] + '\n\n本地验收经验：交稿后按文章实际结果查询，不依赖内部任务。', 'expected_revision': experience['revision'], 'idempotency_key': str(uuid.uuid4())})
    assert saved['revision'] == experience['revision'] + 1
    checks.append('MCP 保存复盘、关联文章与共享经验维护')
    second = agent.mcp('publisher_submit_article', {'title': title, 'word': {'name': '第二篇.docx', 'content_base64': base64.b64encode(word).decode()}, 'cover': {'name': '封面.png', 'content_base64': base64.b64encode(image).decode()}, 'idempotency_key': str(uuid.uuid4())})
    assert second['id'] != first['id'] and second['hints']
    deleted = agent.mcp('publisher_delete_article', {'article_id': second['id'], 'expected_revision': second['revision'], 'idempotency_key': str(uuid.uuid4())})
    assert not deleted['platform_cleanup_required']
    response = agent.session.get(agent.base + '/api/v1/agent/' + agent.path(f'/articles/{second["id"]}'), timeout=30)
    assert response.status_code == 404
    checks.append('同标题新稿只提示、MCP 交稿和未执行删除')
    report = {'mode': 'local_simulation', 'checks': checks, 'article_id': first['id'], 'review_id': review['id'], 'real_platform_used': False, 'database': 'independent_mysql_8', 'contract': 'lightweight-1'}
    if args.report:
        args.report.write_text(json.dumps(report, ensure_ascii=False, indent=2))
    print(json.dumps(report, ensure_ascii=False, indent=2))


if __name__ == '__main__':
    main()
