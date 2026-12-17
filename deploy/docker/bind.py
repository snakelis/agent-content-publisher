"""仅绑定此 Compose 项目的模拟执行器。"""
import json
import os
import sys
from getpass import getpass
from pathlib import Path

import requests

from runner import ApiFailure, Worker

if not sys.stdin.isatty():
    sys.exit('请在交互式终端绑定执行器。')

config = {
    'api_url': 'http://mock-gateway.local/api/v1/worker',
    'allow_local_http': True,
    'token': getpass('执行器令牌：').strip(),
    'runtime_dir': '/runtime',
}
try:
    accounts = Worker(config, mock=True).api('accounts')
except (ApiFailure, requests.RequestException, ValueError):
    sys.exit('无法验证执行器凭据，请检查服务状态和令牌。')
if len(accounts) != 1 or accounts[0]['external_execution']:
    sys.exit('只允许绑定单个模拟账号。')

os.umask(0o077)
path = Path('/runtime/worker.json')
tmp = path.with_suffix('.tmp')
tmp.write_text(json.dumps(config))
tmp.replace(path)
print('已保存执行器凭据。如为更换凭据，请重启 worker。')
