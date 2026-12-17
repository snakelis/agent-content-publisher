"""内容工作台执行器：独立凭据、账号进程锁、提交前检查和持久回执；默认不执行真实平台。"""
import argparse
import hashlib
import json
import os
import re
import threading
import time
import traceback
from contextlib import contextmanager
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import urljoin, urlparse

import requests


class ApiFailure(RuntimeError):
    def __init__(self, status, code):
        super().__init__(f"API {status}: {code}")
        self.status, self.code = status, code


def utcnow():
    return datetime.now(timezone.utc).isoformat()


def failure_code(error):
    text = str(error).lower()
    if 'verification' in text or 'captcha' in text:
        return 'captcha'
    if 'account_mismatch' in text or 'identity_mismatch' in text:
        return 'identity_mismatch'
    if 'login_required' in text or 'login token' in text:
        return 'login_required'
    if text == 'publication_identity_missing':
        return 'publication_identity_missing'
    if type(error).__name__ == 'TimeoutError':
        return 'editor_timeout'
    return next((code for code in ['metrics_not_ready', 'metrics_identity_missing', 'document_import_failed', 'import_control_missing', 'import_not_confirmed', 'title_failed', 'cover_upload_failed', 'cover_select_failed', 'settings_failed', 'import_images_missing', 'import_content_missing', 'import_tables_missing', 'import_empty_tables', 'import_styles_missing', 'import_invalid', 'not_found', 'editor_timeout'] if code in text), 'platform_unavailable')


def navigation_interrupted(error):
    return any(message in str(error) for message in ['Execution context was destroyed', 'Cannot find context with specified id'])


def failure_diagnostic(error, kind, phase):
    code = failure_code(error)
    reason = 'navigation_context_destroyed' if navigation_interrupted(error) else code
    details = {}
    if re.fullmatch(r'settings_failed:(original|reward)_(enabled|unknown)', str(error)):
        reason = str(error).split(':')[1]
        settings = getattr(error, 'settings', None)
        if isinstance(settings, dict) and all(settings.get(key) in ('off', 'unavailable', 'enabled', 'unknown') for key in ('original', 'reward')):
            details['settings'] = {key: settings[key] for key in ('original', 'reward')}
    if 'Target page, context or browser has been closed' in str(error):
        reason = 'browser_closed'
    frames = traceback.extract_tb(error.__traceback__)
    business = [frame for frame in frames if Path(frame.filename).name in ['runner.py', 'wechat.py', 'wechat_import.py', 'style_checks.py', 'wechat_data.py']]
    selected = business[-12:] + [frame for frame in frames[-4:] if frame not in business]
    return {'type': type(error).__name__, 'kind': kind, 'phase': phase, 'reason': reason, 'error_code': code, **details,
            'stack': [{'file': Path(frame.filename).name, 'line': frame.lineno, 'function': frame.name} for frame in selected]}


def write_json(path, value):
    path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
    temporary = path.with_suffix('.tmp')
    with temporary.open('w') as output:
        os.chmod(temporary, 0o600)
        json.dump(value, output, ensure_ascii=False)
        output.flush()
        os.fsync(output.fileno())
    temporary.replace(path)


def write_diagnostic(path, value):
    try:
        write_json(path, value)
    except Exception:
        pass


@contextmanager
def account_lock(root, account):
    import fcntl
    directory = root / 'accounts' / str(account)
    directory.mkdir(parents=True, exist_ok=True, mode=0o700)
    with (directory / '.lock').open('a') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise RuntimeError('account_profile_in_use')
        try:
            yield directory
        finally:
            fcntl.flock(lock, fcntl.LOCK_UN)


class Worker:
    def __init__(self, config, mock=False):
        self.base = config['api_url'].rstrip('/')
        parsed = urlparse(self.base)
        local_http = parsed.hostname in ['127.0.0.1', 'localhost', '::1'] or (config.get('allow_local_http') is True and (parsed.hostname or '').endswith('.local'))
        if parsed.username or parsed.query or parsed.fragment or not (parsed.scheme == 'https' or parsed.scheme == 'http' and local_http):
            raise ValueError('执行器 API 必须为 HTTPS、本机 HTTP 或显式允许的 .local HTTP，地址不得包含凭据。')
        if not self.base.endswith('/api/v1/worker'):
            raise ValueError('API 地址必须以 /api/v1/worker 结尾。')
        self.origin = (parsed.scheme, parsed.netloc)
        self.token = config['token']
        self.root = Path(config['runtime_dir']).expanduser().resolve()
        self.mock = mock
        self.live_allowed = config.get('allow_live') is True
        self.revision = 'lightweight-1.' + hashlib.sha256(b''.join((Path(__file__).parent / name).read_bytes() for name in ['runner.py', 'wechat.py', 'wechat_import.py', 'wechat_data.py'])).hexdigest()[:12]
        self.session = requests.Session()
        self.session.headers.update({'Authorization': 'Bearer ' + self.token, 'Accept': 'application/json'})

    def api(self, path, method='GET', **kwargs):
        url = self.base + '/' + path.lstrip('/')
        response = self.session.request(method, url, timeout=(5, 45), allow_redirects=False, **kwargs)
        try:
            body = response.json()
        except ValueError:
            raise ApiFailure(response.status_code, 'invalid_response')
        if not 200 <= response.status_code < 300 or not body.get('success'):
            raise ApiFailure(response.status_code, body.get('code', 'request_failed'))
        return body['data']

    def download(self, asset, path, credentials):
        url = urljoin(self.base, asset['download_url'])
        parsed = urlparse(url)
        if (parsed.scheme, parsed.netloc) != self.origin:
            raise ValueError('asset_origin_mismatch')
        if not isinstance(asset['size'], int) or not 0 < asset['size'] <= 15 * 1024 * 1024 or not re.fullmatch('[a-f0-9]{64}', asset['sha256']):
            raise ValueError('asset_metadata_invalid')
        digest, size = hashlib.sha256(), 0
        try:
            with self.session.get(url, headers={'X-Publisher-Attempt': str(credentials['attempt']), 'X-Publisher-Lease': credentials['lease_token']}, stream=True, timeout=(5, 60), allow_redirects=False) as response:
                if response.status_code != 200:
                    raise ApiFailure(response.status_code, 'asset_download_failed')
                with path.open('wb') as output:
                    os.chmod(path, 0o600)
                    for chunk in response.iter_content(65536):
                        size += len(chunk)
                        if size > asset['size']:
                            raise ValueError('asset_size_mismatch')
                        digest.update(chunk)
                        output.write(chunk)
            if size != asset['size'] or digest.hexdigest() != asset['sha256']:
                raise ValueError('asset_hash_mismatch')
        except Exception:
            path.unlink(missing_ok=True)
            raise

    def flush(self, account):
        for path in sorted((self.root / 'receipts' / str(account)).glob('*.json')):
            receipt = json.loads(path.read_text())
            try:
                self.api(f"accounts/{account}/executions/{receipt['id']}/result", 'POST', json=receipt['payload'])
                path.unlink()
            except ApiFailure as error:
                if error.status in [403, 404, 409, 422]:
                    path.rename(path.with_suffix('.rejected'))
                    print(json.dumps({'event': 'receipt_rejected', 'execution': receipt['id'], 'code': error.code}), flush=True)
                else:
                    raise

    def run(self, account, execution, directory):
        claim = self.api(f"accounts/{account['id']}/executions/{execution['id']}/claim", 'POST', json={})
        credentials = {key: claim[key] for key in ['attempt', 'lease_token']}
        job_dir = directory / 'jobs' / f"{claim['id']}-{claim['attempt']}"
        job_dir.mkdir(parents=True, exist_ok=True, mode=0o700)
        state_path = job_dir / 'state.json'
        phase = {'phase': 'not_submitted'}
        write_json(state_path, phase)

        def checkpoint(import_review=None):
            if phase['phase'] != 'not_submitted':
                raise RuntimeError('submission_already_started')
            # 检查点响应也可能丢失；请求前先在本地留下可能提交的依据。
            phase['phase'] = 'submission_started'
            write_json(state_path, phase)
            payload = credentials | ({'import_review': import_review} if import_review else {})
            result = self.api(f"accounts/{account['id']}/executions/{claim['id']}/checkpoint", 'POST', json=payload)
            if result.get('permitted') is not True:
                raise RuntimeError('submission_cancelled')

        def qr(path):
            with path.open('rb') as image:
                self.api(f"accounts/{account['id']}/executions/{claim['id']}/login-qr", 'POST', data=credentials, files={'qr': ('qr.png', image, 'image/png')})

        stop = threading.Event()
        def heartbeat():
            while not stop.wait(30):
                try:
                    requests.post(self.base + f"/accounts/{account['id']}/heartbeat", headers={'Authorization': 'Bearer ' + self.token, 'Accept': 'application/json'}, json={'revision': self.revision, 'capabilities': ['draft', 'publish', 'reconcile_draft', 'reconcile_publish', 'history', 'article_metrics', 'account_metrics', 'login']}, timeout=(5, 10), allow_redirects=False)
                except requests.RequestException:
                    pass
        thread = threading.Thread(target=heartbeat, daemon=True)
        thread.start()
        try:
            if self.mock:
                result = self.simulate(claim, checkpoint)
            else:
                if not self.live_allowed or not account.get('external_execution'):
                    raise RuntimeError('external_execution_disabled')
                import_review = (claim['input'].get('parameters') or {}).get('import_review')
                for kind, asset in (claim['input'].get('assets') or {}).items():
                    if claim['kind'] == 'draft' or (claim['kind'] == 'reconcile_draft' and import_review and kind == 'word'):
                        extension = Path(asset['name']).suffix.lower() if kind == 'cover' else '.docx'
                        self.download(asset, job_dir / (('cover' if kind == 'cover' else 'article') + extension), credentials)
                from wechat import execute
                result = execute(claim, directory, job_dir, checkpoint, qr)
            status = 'needs_review' if result.pop('needs_review', False) else 'succeeded'
            if result.get('unverified_draft_id'):
                payload = credentials | {'status': 'unknown', 'phase': 'unknown', 'result': result}
            else:
                payload = credentials | {'status': status, 'phase': 'confirmed', 'result': result}
        except Exception as error:
            if str(error) == 'submission_cancelled':
                return
            try:
                write_diagnostic(job_dir / 'diagnostic.json', failure_diagnostic(error, claim['kind'], phase['phase']))
            except Exception:
                pass
            code = failure_code(error)
            unknown = phase['phase'] != 'not_submitted'
            payload = credentials | {'status': 'unknown' if unknown else 'failed', 'phase': 'unknown' if unknown else 'not_submitted', 'error_code': code}
        finally:
            stop.set()
            thread.join(timeout=1)
        path = self.root / 'receipts' / str(account['id']) / f"{claim['id']}-{claim['attempt']}.json"
        write_json(path, {'id': claim['id'], 'payload': payload})
        self.flush(account['id'])

    @staticmethod
    def simulate(claim, checkpoint):
        kind, account, content = claim['kind'], claim['account'], claim['input']
        common = {'account_identifier': account['platform_identifier'], 'simulated': True}
        if kind == 'login':
            return common | {'logged_in': True}
        if kind in ['draft', 'publish']:
            checkpoint()
        if kind in ['draft', 'reconcile_draft']:
            if kind == 'reconcile_draft' and not content.get('draft_id'):
                raise RuntimeError('not_found')
            return common | {'draft_id': content.get('draft_id') or str(100000000 + claim['id']), 'drafted_at': utcnow()}
        if kind in ['publish', 'reconcile_publish']:
            if kind == 'reconcile_publish' and not content.get('body_url') and not (content.get('parameters') or {}).get('body_url'):
                raise RuntimeError('not_found')
            return common | {'draft_id': content['draft_id'], 'article_id': content.get('article_id') or f"224748{claim['id']:04d}_1", 'body_url': content.get('body_url') or (content.get('parameters') or {}).get('body_url') or f"https://mp.weixin.qq.com/s/local-simulation-{claim['id']}", 'published_at': utcnow()}
        if kind == 'history':
            return common | {'complete': True, 'articles': []}
        if kind in ['article_metrics', 'account_metrics']:
            keys = ['readers', 'likes', 'shares', 'favorites', 'comments'] if kind == 'article_metrics' else ['followers', 'original_articles', 'total_reads', 'reads_30d', 'yesterday_reads', 'yesterday_shares', 'yesterday_new_followers']
            return common | {'article_id': content.get('article_id'), 'body_url': content.get('body_url'), 'collected_at': utcnow(), 'source': 'wechat_backend', 'period_label': '本地模拟数据', 'values': {key: 0 for key in keys}, 'missing': {}}
        raise ValueError('unsupported_execution')

    def cycle(self):
        try:
            accounts = self.api('accounts')
        except (ApiFailure, requests.RequestException) as error:
            print(json.dumps({'event': 'api_unavailable', 'type': type(error).__name__}), flush=True)
            return
        for account in accounts:
            try:
                with account_lock(self.root, account['id']) as directory:
                    heartbeat = {'revision': self.revision, 'capabilities': ['draft', 'publish', 'reconcile_draft', 'reconcile_publish', 'history', 'article_metrics', 'account_metrics', 'login']}
                    self.api(f"accounts/{account['id']}/heartbeat", 'POST', json=heartbeat)
                    self.flush(account['id'])
                    executions = self.api(f"accounts/{account['id']}/executions")
                    if executions:
                        self.run(account, executions[0], directory)
            except Exception as error:
                # 平台 URL、凭据和原始浏览器错误不进入标准输出。
                print(json.dumps({'event': 'account_error', 'account': account['id'], 'type': type(error).__name__}), flush=True)
        self.cleanup()

    def cleanup(self):
        cutoff = time.time() - 7 * 86400
        for path in self.root.glob('accounts/*/jobs/*/shots/*'):
            if path.is_file() and path.stat().st_mtime < cutoff:
                path.unlink()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--config', required=True, type=Path)
    parser.add_argument('--once', action='store_true')
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument('--mock', action='store_true')
    mode.add_argument('--live', action='store_true')
    args = parser.parse_args()
    config = json.loads(args.config.read_text())
    worker = Worker(config, mock=args.mock)
    while True:
        worker.cycle()
        if args.once:
            break
        time.sleep(5)


if __name__ == '__main__':
    main()
