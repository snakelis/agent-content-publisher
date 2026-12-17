"""微信浏览器适配：复用已验证导入，发表和采集以平台身份定位，无法确认就停止。"""
import hashlib
import json
import re
import time
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import parse_qs, urlencode, urlparse, urlunparse

from playwright.sync_api import Error as PlaywrightError, sync_playwright

import wechat_import as legacy
from runner import failure_code, navigation_interrupted, write_diagnostic, write_json
from wechat_data import SHANGHAI, home_data, published_time


VERIFY_NAME = legacy.verify_account


def wait_for_login(page, job_dir, qr):
    deadline, last_qr = time.monotonic() + 600, 0
    while time.monotonic() < deadline:
        if legacy.token_of(page.url):
            return
        try:
            legacy.check_verification(page)
            if legacy.token_of(page.url):
                return
            if time.monotonic() - last_qr >= 100:
                if last_qr:
                    page.reload(wait_until='domcontentloaded')
                    if legacy.token_of(page.url):
                        return
                image = page.locator('img.login__type__container__scan__qrcode').first
                image.wait_for(timeout=20000)
                path = job_dir / 'qr.png'
                image.screenshot(path=str(path))
                if path.stat().st_size > 2000:
                    qr(path)
                    last_qr = time.monotonic()
        except PlaywrightError as error:
            # 手机确认会触发导航，旧页面检测可以中断，不能因此判定登录失败。
            if legacy.token_of(page.url):
                return
            if not navigation_interrupted(error):
                raise
        page.wait_for_timeout(2000)
    raise RuntimeError('login_required')


def article_url(value):
    parsed = urlparse(value.replace('&amp;', '&'))
    if parsed.scheme != 'https' or parsed.hostname != 'mp.weixin.qq.com' or parsed.username or parsed.port:
        raise ValueError('identity_mismatch')
    query = parse_qs(parsed.query)
    if re.fullmatch('/s/[A-Za-z0-9_-]+', parsed.path):
        return urlunparse(('https', 'mp.weixin.qq.com', parsed.path, '', '', ''))
    if parsed.path == '/s' and all(query.get(k) for k in ['__biz', 'mid', 'idx']):
        return urlunparse(('https', 'mp.weixin.qq.com', '/s', '', urlencode({k: query[k][0] for k in ['__biz', 'mid', 'idx', 'sn'] if query.get(k)}), ''))
    raise ValueError('identity_mismatch')


def article_id(row):
    if row.get('msgid') and re.fullmatch(r'\d+(?:_\d+)?', str(row['msgid'])):
        return str(row['msgid'])
    query = parse_qs(urlparse(row['url']).query)
    if query.get('mid') and query.get('idx'):
        return query['mid'][0] + '_' + query['idx'][0]
    return 'url:' + hashlib.sha256(article_url(row['url']).encode()).hexdigest()


def article_identity(url):
    parsed = urlparse(article_url(url))
    query = parse_qs(parsed.query)
    return (parsed.path, tuple((k, query[k][0]) for k in ['__biz', 'mid', 'idx'] if query.get(k)))


def publication_date(text, now=None):
    now = now or datetime.now(SHANGHAI)
    try:
        at = published_time(text, now)
        return {'published_at': at, 'published_date': datetime.fromisoformat(at).astimezone(SHANGHAI).date().isoformat()}
    except ValueError:
        match = re.fullmatch(r'(?:(\d{4})[-年/])?(\d{1,2})[-月/](\d{1,2})日?', text.strip())
        if not match:
            raise
        year, month, day = match.groups()
        date = now.date().replace(year=int(year or now.year), month=int(month), day=int(day))
        if not year and date > now.date():
            date = date.replace(year=date.year - 1)
        if date > now.date():
            raise ValueError('future_publication_date')
        return {'published_date': date.isoformat()}


def verify_identifier(text, expected):
    label = r'(?:公众号\s*ID|原始\s*ID)' if expected.startswith('gh_') else r'(?:公众号\s*ID|微信号)'
    identifiers = re.findall(r'(?:^|\n)\s*' + label + r'\s*[:：]?\s*([A-Za-z0-9_-]+)(?=\s|$)', text, re.I)
    if identifiers != [expected]:
        raise RuntimeError('identity_mismatch')


def verify(page, binding):
    legacy.EXPECTED_ACCOUNT = binding['name']
    token = legacy.token_of(page.url)
    if not token:
        raise RuntimeError('login_required')
    VERIFY_NAME(page)
    settings = page.context.new_page()
    try:
        settings.goto('https://mp.weixin.qq.com/cgi-bin/settingpage?' + urlencode({'t': 'setting/index', 'action': 'index', 'token': token, 'lang': 'zh_CN'}), wait_until='domcontentloaded', timeout=45000)
        settings.wait_for_function("/公众号\\s*ID|原始\\s*ID|微信号/i.test(document.body.innerText)", timeout=20000)
        text = settings.inner_text('body')
        verify_identifier(text, binding['platform_identifier'])
    finally:
        settings.close()
    return token


RECORDS_JS = r"""es => {
  let publications = window.wx?.cgiData?.publish_list || [];
  if (typeof publications === 'string') publications = JSON.parse(publications);
  if (!Array.isArray(publications)) throw new Error('invalid publication data');
  const identity = value => {
    const u = new URL(value.replaceAll('&amp;', '&'), location.href);
    if (u.protocol !== 'https:' || u.hostname !== 'mp.weixin.qq.com') return null;
    if (/^\/s\/[A-Za-z0-9_-]+$/.test(u.pathname)) return u.pathname;
    if (u.pathname === '/s' && ['__biz','mid','idx'].every(k => u.searchParams.get(k))) {
      return JSON.stringify(['__biz','mid','idx'].map(k => u.searchParams.get(k)));
    }
    return null;
  };
  const drafts = new Map();
  for (const publication of publications) {
    const draft = String(publication.publish_info?.draft_msgid || '');
    if (!/^[1-9]\d{0,31}$/.test(draft)) continue;
    for (const article of publication.appmsg_info || []) {
      if (article.is_deleted || typeof article.content_url !== 'string') continue;
      const key = identity(article.content_url);
      if (key) drafts.set(key, [...(drafts.get(key) || []), draft]);
    }
  }
  return es.map(e => {
  const record = e.closest('.publish_hover_content') || e.closest('.weui-desktop-mass__content');
  if (!record) return null;
  const single = record.querySelectorAll('.weui-desktop-mass-appmsg__title').length === 1;
  const detail = single && [...record.querySelectorAll('a[href]')].find(a => a.href.includes('action=detailpage'));
  const msgid = detail ? new URL(detail.href).searchParams.get('msgid') : null;
  const identities = new Map();
  const add = (source, value) => {
    if (value && /^\d{1,32}$/.test(value)) identities.set(source + ':' + value, {source, value});
  };
  for (const n of [record, ...record.querySelectorAll('[data-appid],[data-appmsgid],[data-appmsg-id]')]) {
    for (const k of ['data-appid','data-appmsgid','data-appmsg-id']) add('attribute:' + k, n.getAttribute(k));
  }
  for (const a of record.querySelectorAll('a[href]')) {
    const u = new URL(a.href, location.href);
    for (const key of ['appmsgid','appmsg_id','media_id']) add('query:' + key, u.searchParams.get(key));
  }
  return {title: e.querySelector('span')?.innerText || e.innerText, url:e.href || '',
    time:record.querySelector('.weui-desktop-mass__time')?.innerText || '',
    published:record.innerText.split('\n').some(s => s.trim() === '已发表'),
    draft_ids:[...new Set(drafts.get(identity(e.href || '')) || [])],
    identity_sources:single ? [...identities.values()] : [], msgid, detail_url:detail?.href || null};
  }).filter(Boolean);
}"""


def published_records(page, token, title=None):
    total = None
    begin = 0
    seen = set()
    while total is None or begin < total:
        query = {'sub': 'search' if title else 'list', 'begin': begin, 'count': 10, 'token': token, 'lang': 'zh_CN'}
        if title:
            query['query'] = title
        page.goto('https://mp.weixin.qq.com/cgi-bin/appmsgpublish?' + urlencode(query), wait_until='domcontentloaded', timeout=60000)
        legacy.check_verification(page)
        page.wait_for_function(r"/共发表了\s*\d+\s*次/.test(document.querySelector('.publish_desc')?.innerText || '')", timeout=20000)
        total = int(re.search(r'共发表了\s*(\d+)\s*次', page.locator('.publish_desc').inner_text()).group(1))
        if total > begin:
            page.locator('.publish_record_history .weui-desktop-mass-appmsg__title').first.wait_for(timeout=20000)
        rows = page.locator('.publish_record_history .weui-desktop-mass-appmsg__title').evaluate_all(RECORDS_JS)
        if total > begin and not rows:
            raise RuntimeError('platform_unavailable')
        page_keys = set()
        for row in rows:
            if not row['published']:
                continue
            row['source_url'] = row['url']
            row['list_begin'] = begin
            row['url'] = article_url(row['url'])
            if row['url'] in seen:
                raise RuntimeError('history_pagination_repeated')
            page_keys.add(row['url'])
            row['id'] = article_id(row)
            row.update(publication_date(row['time']))
            yield row
        seen.update(page_keys)
        begin += 10


def matching_publication(rows, content, require_draft=True, diagnostic=None, submission_url=None):
    links = [url for url in [content.get('body_url'), (content.get('parameters') or {}).get('body_url'), submission_url] if url]
    if len({article_identity(url) for url in links}) > 1:
        raise RuntimeError('identity_mismatch')
    expected_url = links[0] if links else None
    expected_id = content.get('article_id')
    draft_id = str(content.get('draft_id') or '')
    matches = []
    counts = {'candidates': 0, 'with_draft_id': 0, 'draft_matches': 0, 'link_matches': 0, 'id_matches': 0, 'conflicts': 0, 'matches': 0, 'require_draft': require_draft}
    for row in rows:
        ids = row.get('draft_ids', [])
        draft = bool(draft_id and draft_id in ids)
        link = bool(expected_url and article_identity(row['url']) == article_identity(expected_url))
        identity = bool(expected_id and row['id'] == expected_id)
        counts['candidates'] += 1
        counts['with_draft_id'] += bool(ids)
        counts['draft_matches'] += draft
        counts['link_matches'] += link
        counts['id_matches'] += identity
        if not (draft or link or identity):
            continue
        if (expected_url and not link) or (expected_id and not identity) or (draft_id and ids and (not draft or len(set(ids)) != 1)):
            counts['conflicts'] += 1
        elif draft or (submission_url and link) or not require_draft:
            matches.append(row | {'match_method': 'draft' if draft else 'submission_link' if submission_url and link else 'link' if link else 'identity'})
    counts['matches'] = len(matches)
    if diagnostic is not None:
        diagnostic.update(counts)
    if counts['conflicts']:
        raise RuntimeError('identity_mismatch')
    if len(matches) != 1:
        raise RuntimeError('not_found' if not matches else 'identity_mismatch')
    return matches[0]


def open_metrics_detail(page, token, row):
    # 通过已按正文身份匹配的那一行打开统计，不按标题猜文章或拼造 msgid。
    page.goto('https://mp.weixin.qq.com/cgi-bin/appmsgpublish?' + urlencode({'sub': 'list', 'begin': row.get('list_begin', 0), 'count': 10, 'token': token, 'lang': 'zh_CN'}), wait_until='domcontentloaded', timeout=45000)
    titles = page.locator('.publish_record_history .weui-desktop-mass-appmsg__title')
    titles.first.wait_for(timeout=20000)
    index = titles.evaluate_all('(es, href) => es.findIndex(e => e.href === href)', row.get('source_url', row['url']))
    if index < 0:
        raise RuntimeError('metrics_identity_missing')
    record = titles.nth(index).locator("xpath=ancestor::div[contains(concat(' ',normalize-space(@class),' '),' weui-desktop-mass__content ')][1]")
    record.hover(timeout=8000)
    button = record.locator('button').filter(has=page.locator('.weui-desktop-icon__rate'))
    if button.count() != 1:
        raise RuntimeError('metrics_identity_missing')
    if button.is_disabled() or 'disabled' in (button.get_attribute('class') or ''):
        raise RuntimeError('metrics_not_ready')
    with page.expect_popup(timeout=15000) as popup:
        button.click(timeout=8000)
    detail = popup.value
    detail.wait_for_load_state('domcontentloaded')
    parsed = urlparse(detail.url)
    query = parse_qs(parsed.query)
    msgid = (query.get('msgid') or [''])[0]
    if parsed.scheme != 'https' or parsed.hostname != 'mp.weixin.qq.com' or not re.fullmatch(r'\d+_\d+', msgid):
        raise RuntimeError('metrics_identity_missing')
    if query.get('publish_date') != [row['published_date']]:
        raise RuntimeError('identity_mismatch')
    return detail, msgid


def metrics_from_text(text):
    labels = {'readers': ['阅读人数'], 'likes': ['点赞人数'], 'shares': ['分享人数'], 'favorites': ['收藏人数'], 'comments': ['留言人数', '留言数']}
    values, missing = {}, {}
    for field, names in labels.items():
        found = []
        for label in names:
            for match in re.finditer(r'(?:^|\n)\s*' + label + r'\s*[:：]?\s*\n?\s*([\d,]+)\s*(?:人|条)?\s*(?=\n|$)', text):
                found.append(int(match.group(1).replace(',', '')))
        short = {'readers': '阅读', 'likes': '点赞', 'shares': '分享', 'favorites': '收藏', 'comments': '留言'}[field]
        # 新版概览卡片使用短标签，必须带人数／条数单位，不能把图表日期当数字。
        for match in re.finditer(r'(?:^|\n)\s*' + short + r'\s*\n\s*([\d,]+)\s*(?:人|条)\s*(?=\n|$)', text):
            found.append(int(match.group(1).replace(',', '')))
        values[field] = found[0] if len(set(found)) == 1 else None
        if values[field] is None:
            missing[field] = '后台概览未提供唯一、可确认的该项数值'
    if all(v is None for v in values.values()):
        raise RuntimeError('platform_unavailable')
    return values, missing


def submission_evidence_path(directory, binding, content):
    scope = [binding['platform_identifier'], content['draft_id'], content['revision'],
             {key: value['sha256'] for key, value in (content.get('assets') or {}).items()}]
    return directory / 'publication-evidence' / (hashlib.sha256(json.dumps(scope, sort_keys=True).encode()).hexdigest() + '.json')


def submission_link(path):
    if path is None or not path.exists():
        return None
    evidence = json.loads(path.read_text())
    if evidence.get('source') != 'submission_redirect':
        raise RuntimeError('identity_mismatch')
    return article_url(evidence['body_url'])


def publication_match(page, token, content, job_dir=None, require_draft=True, stage='reconcile', evidence_path=None, diagnostic=None):
    diagnostic = (diagnostic or {}) | {'stage': stage}
    try:
        link = submission_link(evidence_path)
        diagnostic['submission_identity_source'] = 'submission_redirect' if link else None
        rows = list(published_records(page, token, title=content.get('title')))
        diagnostic['identity_sources'] = [{'body_key': hashlib.sha256(row['url'].encode()).hexdigest(),
                                           'fields': row.get('identity_sources', [])[:8]} for row in rows[:20]]
        try:
            result = matching_publication(rows, content, require_draft, diagnostic, submission_url=link)
        except RuntimeError as error:
            if (str(error) == 'not_found' and stage == 'reconcile' and require_draft and rows
                    and not diagnostic['with_draft_id'] and not link and not content.get('body_url')
                    and not content.get('article_id') and not (content.get('parameters') or {}).get('body_url')):
                raise RuntimeError('publication_identity_missing') from error
            raise
        diagnostic['outcome'] = 'matched'
        return result
    except Exception as error:
        diagnostic['outcome'] = failure_code(error)
        raise
    finally:
        if job_dir is not None:
            name = 'publication-precheck-diagnostic.json' if stage == 'precheck' else 'publication-diagnostic.json'
            write_diagnostic(job_dir / name, diagnostic)


def wait_for_publication(page):
    continued = False
    for _ in range(30):
        try:
            legacy.check_verification(page)
            double = page.locator('.double_check_dialog .weui-desktop-dialog__wrp:visible')
            if double.count() and not continued:
                if double.locator('.weui-desktop-msg').inner_text().strip() != '未开启群发通知' or any(legacy.publish_control_state(page.locator('.new_mass_send_dialog .weui-desktop-dialog__wrp')).values()):
                    raise RuntimeError('captcha')
                continued = True
                double.get_by_role('button', name='继续发表', exact=True).click(timeout=8000)
            if 'appmsgpublish' in page.url or page.get_by_text('发表成功', exact=False).count():
                return True
            try:
                if article_url(page.url) == page.url:
                    return True
            except ValueError:
                pass
        except PlaywrightError as error:
            if not navigation_interrupted(error):
                raise
        page.wait_for_timeout(1000)
    return False


def submission_response_summary(request, main_frame):
    parsed = urlparse(request.url)
    if (parsed.scheme != 'https' or parsed.netloc != 'mp.weixin.qq.com'
            or parsed.path not in {'/cgi-bin/appmsg', '/cgi-bin/masssend'}
            or request.method != 'POST' or request.resource_type not in {'xhr', 'fetch'}
            or request.redirected_from):
        return None
    try:
        if request.frame != main_frame:
            return None
        response = request.response()
        if not response or not 200 <= response.status < 300 or not 0 < request.sizes()['responseBodySize'] <= 32768:
            return None
        body = response.body()
        data = json.loads(body) if len(body) <= 32768 else None
    except (PlaywrightError, ValueError, RecursionError):
        return None
    if not isinstance(data, dict):
        return None
    base = data.get('base_resp')
    code = base.get('ret') if isinstance(base, dict) else data.get('ret')
    fields = {key: type(data[key]).__name__ for key in ('appmsg_id', 'appmsgid', 'media_id', 'publish_id', 'masssendid', 'msgid', 'data') if key in data}
    return {'path': parsed.path, 'status': response.status, 'business_code': code if type(code) is int and abs(code) <= 99999999 else None, 'field_types': fields}


def publish(page, binding, content, checkpoint, job_dir=None, evidence_path=None):
    token = legacy.token_of(page.url)
    check = page.context.new_page()
    try:
        try:
            existing = publication_match(check, token, content, job_dir, stage='precheck', evidence_path=evidence_path)
            return existing | {'already_published': True}
        except RuntimeError as error:
            if str(error) != 'not_found' or submission_link(evidence_path):
                raise
    finally:
        check.close()
    legacy.open_saved_draft(page, content['title'], content['draft_id'])
    legacy.verify_unmarked_settings(page)
    legacy.check_verification(page)
    if page.locator(legacy.DIALOG_ROOTS).count():
        raise RuntimeError('captcha')
    page.get_by_role('button', name='发表', exact=True).click(timeout=8000)
    dialog = page.locator('.new_mass_send_dialog .weui-desktop-dialog__wrp:visible')
    dialog.wait_for(timeout=15000)
    legacy.check_verification(page)
    notify = dialog.locator('.mass_send__notify input[type=checkbox]')
    if notify.count() != 1:
        raise RuntimeError('captcha')
    if notify.is_checked():
        dialog.locator('.mass_send__notify .weui-desktop-switch__box').click(timeout=5000)
    if any(legacy.publish_control_state(dialog).values()):
        raise RuntimeError('captcha')
    legacy.verify_unmarked_settings(page)
    editor_url = page.url
    checkpoint()
    diagnostic = {'stage': 'post_submission', 'ui_signal': 'not_observed', 'responses': [], 'async_responses': []}

    def observe_request_finished(request):
        if len(diagnostic['async_responses']) < 20:
            summary = submission_response_summary(request, page.main_frame)
            if summary is not None:
                diagnostic['async_responses'].append(summary)

    def observe_response(response):
        parsed = urlparse(response.url)
        request = response.request
        if (len(diagnostic['responses']) < 20 and request.method == 'POST'
                and parsed.scheme == 'https' and parsed.netloc == 'mp.weixin.qq.com'
                and re.fullmatch(r'/cgi-bin/[a-z_]{1,40}', parsed.path)):
            diagnostic['responses'].append({'path': parsed.path, 'status': response.status})
        if evidence_path is None or not request.is_navigation_request():
            return
        try:
            link = article_url(response.url)
        except ValueError:
            return
        if link != response.url or not request.redirected_from or not 200 <= response.status < 300 or request.frame != page.main_frame:
            return
        origin = request.redirected_from
        while True:
            source = urlparse(origin.url)
            if source.scheme != 'https' or source.netloc != 'mp.weixin.qq.com':
                return
            if not origin.redirected_from:
                break
            origin = origin.redirected_from
        if (source.path == '/cgi-bin/appmsg' and origin.method == 'POST' and origin.url == editor_url
                and legacy.draft_id_from_url(editor_url) == str(content['draft_id'])):
            previous = submission_link(evidence_path)
            if previous and article_identity(previous) != article_identity(link):
                write_json(evidence_path, {'source': 'conflict'})
                raise RuntimeError('identity_mismatch')
            write_json(evidence_path, {'source': 'submission_redirect', 'body_url': link})

    if job_dir is not None:
        page.on('requestfinished', observe_request_finished)
    page.on('response', observe_response)
    try:
        try:
            dialog.get_by_role('button', name='发表', exact=True).click(timeout=8000)
        except PlaywrightError as error:
            if not navigation_interrupted(error):
                raise
        diagnostic['ui_signal'] = 'observed' if wait_for_publication(page) else 'timeout'
    except Exception as error:
        diagnostic['outcome'] = failure_code(error)
        if job_dir is not None:
            write_diagnostic(job_dir / 'publication-diagnostic.json', diagnostic)
        raise
    finally:
        page.remove_listener('response', observe_response)
        if job_dir is not None:
            page.remove_listener('requestfinished', observe_request_finished)
    return publication_match(page, token, content, job_dir, stage='post_submission', evidence_path=evidence_path, diagnostic=diagnostic)


def execute(claim, directory, job_dir, checkpoint, qr):
    binding, content, kind = claim['account'], claim['input'], claim['kind']
    common = {'account_identifier': binding['platform_identifier']}
    profile = directory / 'profile'
    profile.mkdir(parents=True, exist_ok=True, mode=0o700)
    legacy.PROFILE = profile
    legacy.SHOTS = job_dir / 'shots'
    legacy.SHOTS.mkdir(parents=True, exist_ok=True)
    legacy.EXPECTED_ACCOUNT = binding['name']
    legacy.verify_account = lambda page: verify(page, binding)
    if kind == 'draft':
        summary = {}
        def capture(stage, **data):
            if stage == 'save_draft' and data.get('step') == 'submission_intent':
                checkpoint(data.get('import_review'))
            if stage == 'summary':
                summary.update(data)
                diagnostic = job_dir / 'import-diagnostic.json'
                safe = {'ok': bool(data.get('ok')), 'stages': {}}
                if data.get('error'):
                    safe['error'] = failure_code(RuntimeError(data['error']))
                for key, value in data.get('stages', {}).items():
                    safe['stages'][key] = ({name: count for name, count in value.items() if type(count) is int}
                                           if isinstance(value, dict) else 'ok' if value == 'ok' else 'failed: ' + failure_code(RuntimeError(value)))
                write_diagnostic(diagnostic, safe)
        legacy.emit = capture
        cover = next(job_dir.glob('cover.*'))
        meta = {'title': content['title'], 'cover': cover.name}
        (job_dir / 'meta.json').write_text(json.dumps(meta, ensure_ascii=False))
        code = legacy.create_draft(job_dir)
        if summary.get('candidate_draft_id'):
            return common | {'unverified_draft_id': summary['candidate_draft_id']}
        if code != 0 or not summary.get('ok') or not summary.get('draft_id'):
            if 'verification' in summary.get('error', '') or 'captcha' in summary.get('error', ''):
                raise RuntimeError('captcha')
            code = summary.get('error', '')
            if code in ['document_import_failed', 'import_control_missing', 'import_not_confirmed', 'title_failed', 'cover_upload_failed', 'cover_select_failed', 'settings_failed', 'import_images_missing', 'import_content_missing', 'import_tables_missing', 'import_empty_tables', 'import_styles_missing', 'import_invalid']:
                raise RuntimeError(code)
            raise RuntimeError('login_required' if 'login' in code else 'platform_unavailable')
        result = common | {'draft_id': str(summary['draft_id']), 'drafted_at': datetime.now(timezone.utc).isoformat()}
        return result | {'needs_review': True} if summary.get('needs_review') else result
    with sync_playwright() as p:
        context = p.chromium.launch_persistent_context(str(profile), headless=True, locale='zh-CN', timezone_id='Asia/Shanghai', viewport={'width': 1440, 'height': 1000}, args=['--no-sandbox'])
        try:
            page = context.pages[0] if context.pages else context.new_page()
            page.goto('https://mp.weixin.qq.com/', timeout=45000, wait_until='domcontentloaded')
            if kind == 'login':
                if not (content.get('parameters') or {}).get('check_only'):
                    wait_for_login(page, job_dir, qr)
                verify(page, binding)
                return common | {'logged_in': True}
            try:
                token = verify(page, binding)
            except Exception as error:
                if kind in ['publish', 'reconcile_publish']:
                    write_diagnostic(job_dir / 'publication-diagnostic.json', {'stage': 'account_verification', 'outcome': failure_code(error)})
                raise
            if kind == 'reconcile_draft':
                parameters = content.get('parameters') or {}
                draft_id = content.get('draft_id') or parameters.get('unverified_draft_id')
                if not draft_id:
                    raise RuntimeError('not_found')
                if parameters.get('import_review'):
                    expected = legacy.source_styles(job_dir / 'article.docx')
                    marker = ''.join((expected.get('excerpt') or '').split())
                    legacy.verify_saved_import(page, content['title'], draft_id, token, expected, marker)
                else:
                    legacy.open_saved_draft(page, content['title'], draft_id)
                return common | {'draft_id': draft_id, 'drafted_at': datetime.now(timezone.utc).isoformat()}
            if kind in ['publish', 'reconcile_publish']:
                manual_link = bool((content.get('parameters') or {}).get('body_url'))
                evidence_path = submission_evidence_path(directory, binding, content)
                row = publish(page, binding, content, checkpoint, job_dir, evidence_path) if kind == 'publish' else publication_match(page, token, content, job_dir, require_draft=not manual_link, evidence_path=evidence_path)
                return common | {'draft_id': content['draft_id'] if row['match_method'] in ['draft', 'submission_link'] else None, 'match_method': row['match_method'], 'article_id': row['id'], 'body_url': row['url'], 'published_date': row['published_date'], 'published_at': row.get('published_at'), 'already_published': row.get('already_published', False)}
            if kind == 'history':
                bounds = content['parameters']
                rows = [r for r in published_records(page, token) if bounds['from'] <= r['published_date'] <= bounds['to']]
                return common | {'complete': True, 'articles': [{'article_id': r['id'], 'title': r['title'], 'body_url': r['url'], **{k: r[k] for k in ['published_at', 'published_date'] if k in r}} for r in rows]}
            if kind == 'article_metrics':
                row = matching_publication(list(published_records(page, token)), content, require_draft=False)
                page, msgid = open_metrics_detail(page, token, row)
                legacy.check_verification(page)
                page.wait_for_function("document.body.innerText.includes('阅读人数')", timeout=20000)
                if parse_qs(urlparse(page.url).query).get('msgid') != [msgid]:
                    raise RuntimeError('identity_mismatch')
                text = page.inner_text('body')
                period = next((label for label in ['发表后30天', '累计', '发表以来'] if label in text), None)
                if not period:
                    raise RuntimeError('platform_unavailable')
                values, missing = metrics_from_text(text)
                return common | {'article_id': content['article_id'], 'body_url': content['body_url'], 'collected_at': datetime.now(timezone.utc).isoformat(), 'source': 'wechat_backend', 'period_label': period, 'values': values, 'missing': missing}
            if kind == 'account_metrics':
                data = home_data(page.inner_text('body'), binding['name'])
                return common | {'collected_at': datetime.now(timezone.utc).isoformat(), 'source': 'wechat_backend', 'period_label': '公众号首页概览（日期见口径）', 'period_from': data.get('data_date'), 'period_to': data.get('data_date'), 'values': {k: v for k, v in data.items() if isinstance(v, int)}, 'missing': data['missing']}
            raise ValueError('unsupported_execution')
        finally:
            context.close()
