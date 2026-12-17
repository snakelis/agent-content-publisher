"""Word 导入、正文技术核对与保存前检查。"""

import json
import re
from pathlib import Path
from urllib.parse import parse_qs, urlencode, urlparse

from playwright.sync_api import sync_playwright

from style_checks import content_difference, source_styles, style_issues

BASE = Path(__file__).resolve().parent
PROFILE = BASE / "profile"
SHOTS = BASE / "shots"
FORBIDDEN = ("发表", "发布", "群发", "推送")
EXPECTED_ACCOUNT = None
BEFORE_MUTATION = None


def first_visible(locator):
    for item in locator.all():
        if item.is_visible():
            return item
    return None


# 只认编辑器设置区，不能把稿件正文中的文字或控件当作平台状态。
SETTINGS_JS = r"""() => {
  const body = '[contenteditable], .ProseMirror, #js_content, .rich_media_content';
  const controls = selector => [...document.querySelectorAll(selector)].filter(node => !node.closest(body));
  const visible = node => {
    const {width, height} = node.getBoundingClientRect();
    return width > 0 && height > 0 && getComputedStyle(node).visibility === 'visible';
  };
  const textOf = node => node && visible(node) ? node.innerText.replace(/\s/g, '') : '';
  const conditional = /^(?:赞赏[：:]?)?声明原创后才可开启$/;
  function state(selector, label, off, unavailable, enabled, original) {
    // 新编辑器将当前状态和隐藏模板分行；付费与赞赏共用依赖提示样式。
    const rows = selector === 'ori'
      ? controls('.js_original_apply_cell .js_edit_ori')
      : controls('.js_unorigin_pay_reward_area').filter(n => textOf(n).startsWith('赞赏'));
    const statuses = [...controls(`.js_${selector}_container`), ...rows].filter(visible);
    const switches = controls(`.js_${selector}_setting_checkbox`);
    const labels = switches.flatMap(n => [...(n.labels ?? [])]).filter(n => !n.closest(body));
    const [status] = statuses, [toggle] = switches;
    const text = textOf(status).replace(/^(原创声明|原创|赞赏)[：:]/, '$1');
    let confirmed = off.includes(text) ? 'off' : unavailable.includes(text) ? 'unavailable' : null;
    if (statuses.length > 1) return 'unknown';
    const unmarked = selector === 'ori' && confirmed === 'off';
    const hiddenCopies = unmarked && switches.length > 1 &&
                         switches.every(n => n.matches('input[type=checkbox]') && !visible(n));
    const related = [...statuses, ...switches, ...labels,
                     ...switches.map(n => n.parentElement?.closest('[aria-checked]')).filter(Boolean),
                     ...statuses.flatMap(n => [...n.querySelectorAll('input[type=checkbox], [aria-checked]')])];
    if ([...statuses, ...labels].some(n => enabled.includes(textOf(n)))) return 'enabled';
    // 仅忽略隐藏原创副本自身的勾选值；可见的美化开关不能当作模板。
    for (const node of related) {
      const aria = node.getAttribute('aria-checked');
      if (node.indeterminate || (aria !== null && aria !== 'false' && aria !== 'true')) return 'unknown';
      if (!node.checked && aria !== 'true') continue;
      const wrapper = node.parentElement?.closest('[role=switch], [role=checkbox], [aria-checked], .js_edit_ori');
      if (unmarked && (visible(node) || [...(node.labels ?? [])].some(visible) || (wrapper && visible(wrapper)))) return 'unknown';
      if (!hiddenCopies || !switches.includes(node)) return 'enabled';
    }
    if (selector === 'reward' && (conditional.test(text) || labels.some(n => conditional.test(textOf(n))))) {
      if (status && text !== label && !conditional.test(text)) return 'unknown';
      if (original !== 'off') return 'unknown';
      confirmed = 'unavailable';
    }
    if (status && !confirmed && text !== label) return 'unknown';
    if (!toggle) return confirmed ?? 'unknown';
    if (switches.length > 1) return hiddenCopies ? 'off' : 'unknown';
    if (toggle.matches('input[type=checkbox]')) {
      // 美化开关常隐藏原生 input；独立隐藏的模板不能作为关闭证据。
      if (confirmed || visible(toggle) || labels.some(visible)) return confirmed ?? 'off';
    } else if (visible(toggle) && toggle.matches('[role=switch], [role=checkbox]')
               && toggle.getAttribute('aria-checked') === 'false') return confirmed ?? 'off';
    return 'unknown';
  }
  const original = state('ori', '原创声明', ['未声明', '未声明原创', '不声明原创', '原创声明未声明', '原创未声明'],
                         ['未开通原创', '不支持原创', '不支持原创声明'], ['文字原创', '已声明原创', '原创已声明', '已声明']);
  const reward = state('reward', '赞赏', ['未开启赞赏', '赞赏未开启', '赞赏已关闭'],
                       ['未开通赞赏', '赞赏未开通', '不支持赞赏'], ['已开启赞赏', '赞赏已开启'], original);
  return [original, reward];
}"""


def verify_unmarked_settings(page):
    # 等待设置区渲染，连续两次确认；发现开启信号立即停止。
    previous = None
    attempts = 16
    for attempt in range(attempts):
        if attempt:
            page.wait_for_timeout(200)
        original, reward = page.evaluate(SETTINGS_JS)
        states = {'original': original, 'reward': reward}
        if 'enabled' in states.values():
            break
        if states == previous and all(value in ('off', 'unavailable') for value in states.values()):
            return
        if attempt == attempts - 1:
            for name, value in states.items():
                if value != previous[name]:
                    states[name] = 'unknown'
            break
        previous = states
    reason = 'enabled' if 'enabled' in states.values() else 'unknown'
    name = next(key for key, value in states.items() if value == reason)
    error = NeedsHuman(f'settings_failed:{name}_{reason}')
    error.settings = states
    raise error


def verify_account(page):
    if EXPECTED_ACCOUNT is None:
        return
    page.wait_for_function("document.querySelector('.acount_box-nickname')?.textContent.trim()", timeout=20000)
    actual = page.locator('.acount_box-nickname').first.inner_text().strip()
    if actual != EXPECTED_ACCOUNT:
        raise NeedsHuman('account_mismatch')


def emit(stage, **kw):
    print(json.dumps({"stage": stage, **kw}, ensure_ascii=False), flush=True)


def shot(page, name):
    try:
        page.screenshot(path=str(SHOTS / f"draft-{name}.png"))
    except Exception:
        pass


def dump_clickables(page, name):
    try:
        items = page.evaluate(
            """() => {
              const out = [];
              const els = document.querySelectorAll('a,button,[role=button],input,textarea,[contenteditable=true]');
              els.forEach(el => {
                const t = (el.innerText || el.value || el.getAttribute('placeholder') || el.getAttribute('title') || '').trim().slice(0, 40);
                const vis = !!(el.offsetWidth || el.offsetHeight);
                out.push({tag: el.tagName, type: el.getAttribute('type') || '', text: t, visible: vis,
                          cls: (el.className || '').toString().slice(0, 70)});
              });
              return out.slice(0, 500);
            }"""
        )
        (SHOTS / f"dom-{name}.json").write_text(json.dumps(items, ensure_ascii=False, indent=1), encoding="utf-8")
    except Exception as e:
        emit("dump_failed", where=name, error=str(e)[:200])


def guard(text):
    if any(w in text for w in FORBIDDEN):
        raise RuntimeError(f"refuse to click forbidden action: {text}")


def js_click_by_text(page, text):
    """JS 兜底点击：按可见文本找元素直接 .click()，绕过 Playwright 可见性/遮挡检查。
    用于 tooltip 图标、被浮层挡住的元素（文档导入等）。"""
    guard(text)
    return page.evaluate(
        """(t) => {
          const els = [...document.querySelectorAll('a,button,[role=button],span,div,label')];
          const el = els.find(e => (e.innerText || '').trim() === t)
                  || els.find(e => (e.innerText || '').includes(t) && (e.innerText || '').length < t.length + 12);
          if (!el) return false;
          el.click();
          return true;
        }""",
        text,
    )


def click_text(page, text, timeout=8000, exact=False):
    guard(text)
    loc = page.get_by_text(text, exact=exact).first
    try:
        loc.scroll_into_view_if_needed(timeout=3000)
        loc.click(timeout=timeout)
        return True
    except Exception:
        if js_click_by_text(page, text):
            return True
        raise




DIALOG_ROOTS = ".weui-desktop-dialog__wrp:visible, .dialog_wrp:visible, [role=dialog]:visible"


class NeedsHuman(RuntimeError):
    pass


def verification_required(page):
    # 验证控件或短验证页可作为依据，不能扫描正文关键词。
    return page.evaluate("""() => {
      const visible = node => !!(node.offsetWidth || node.offsetHeight);
      if ([...document.querySelectorAll('iframe[src*="captcha"], iframe[src*="verifycode"], iframe[id*="tcaptcha"], #tcaptcha_transform_dy, .geetest_panel')].some(visible)) return true;
      if (document.querySelector('[contenteditable="true"], .ProseMirror, #js_content')) return false;
      const text = (document.body?.innerText || '').trim();
      return text.length < 600 && /环境异常|请完成(?:安全)?验证|完成验证后|安全验证|拖动.*滑块|请输入验证码/.test(text);
    }""")


def check_verification(page):
    # 只检查可见验证 UI，正文中的“扫码”不是验证提示。
    text = "\n".join(page.locator(DIALOG_ROOTS).all_inner_texts())
    if verification_required(page) or any(k in text for k in ("扫码", "扫描二维码", "管理员", "身份验证", "安全验证", "验证身份", "微信扫一扫", "验证码")):
        shot(page, "needs-human")
        raise NeedsHuman("needs_human NEED_HUMAN: verification required")


def publish_control_state(dlg):
    notify = dlg.locator(".mass_send__notify input[type=checkbox]")
    timer = dlg.locator(".weui-desktop-form__control-group").filter(
        has=dlg.page.get_by_text("定时发表", exact=True)
    ).locator("input[type=checkbox]")
    group = dlg.locator(".weui-desktop-form__control-group").filter(
        has=dlg.page.get_by_text("分组通知", exact=True)
    ).locator("input[type=checkbox]")
    if notify.count() != 1 or timer.count() != 1 or group.count() > 1:
        raise RuntimeError("publish controls not identified")
    # 关闭通知后，Vue 会卸载分组通知控件；不是第三个开关失踪。
    return {"notify": notify.is_checked(), "group": bool(group.count() and group.is_checked()),
            "timer": timer.is_checked()}


def token_of(url):
    q = parse_qs(urlparse(url).query)
    return (q.get("token") or [""])[0]


def body_text(page, n=4000):
    try:
        return page.inner_text("body")[:n]
    except Exception:
        return ""


def draft_id_from_url(url):
    query = parse_qs(urlparse(url).query)
    for key in ("appmsgid", "appmsg_id", "media_id"):
        value = query.get(key, [None])[0]
        if value:
            return str(value)
    return None


def lookup_draft(page, title, draft_id=None, *, confirm_absence=False):
    token = token_of(page.url)
    if not token:
        raise NeedsHuman("login_required")
    for action in ("action=list_card&", "action=list_ex&"):
        seen = set()
        for begin in range(0, 2000, 20):
            response = page.goto(
                f"https://mp.weixin.qq.com/cgi-bin/appmsg?{action}begin={begin}&count=20&type=77&token={token}&lang=zh_CN",
                timeout=60000, wait_until="domcontentloaded",
            )
            page.wait_for_timeout(3000)
            if confirm_absence:
                if not token_of(page.url):
                    raise NeedsHuman("login_required")
                if response is None or response.status != 200:
                    break
                query = parse_qs(urlparse(page.url).query)
                if query.get('action') != [action.removeprefix('action=').rstrip('&')] or query.get('begin') != [str(begin)]:
                    break
                verify_account(page)
                check_verification(page)
            snapshot = page.evaluate(
                r"""title => {
                  const normalize = value => (value || '').replace(/\s+/g, ' ').trim();
                  const expected = normalize(title);
                  const linked = [...document.querySelectorAll('a[href]')].map(anchor => {
                    const href = anchor.href || '';
                    const card = anchor.closest('li, .weui-desktop-card, .appmsg, .weui-desktop-mass-appmsg, [class*=appmsg]');
                    const titleNode = card?.querySelector('.weui-desktop-publish__cover__title, .weui-desktop-mass-appmsg__title');
                    const cardTitle = normalize(titleNode?.getAttribute('title') || titleNode?.innerText);
                    const anchorTitle = normalize(anchor.getAttribute('title') || anchor.innerText);
                    const params = new URL(href, location.href).searchParams;
                    const id = params.get('appmsgid') || params.get('appmsg_id') || params.get('media_id');
                    return id ? {id, href, titleMatches: cardTitle === expected || anchorTitle === expected} : null;
                  }).filter(Boolean);
                  const cards = [...document.querySelectorAll('[data-appid]')].map(card => {
                    const id = card.dataset.appid;
                    const titleNode = card.querySelector('.weui-desktop-publish__cover__title, .weui-desktop-mass-appmsg__title');
                    const cardTitle = normalize(titleNode?.getAttribute('title') || titleNode?.innerText);
                    return id ? {id, href: '', titleMatches: cardTitle === expected} : null;
                  }).filter(Boolean);
                  const entries = new Map();
                  for (const entry of [...linked, ...cards]) {
                    const previous = entries.get(entry.id);
                    entries.set(entry.id, {...entry, href: previous?.href || entry.href,
                      titleMatches: entry.titleMatches || !!previous?.titleMatches});
                  }
                  const visible = node => !!(node.offsetWidth || node.offsetHeight);
                  const empty = [...document.querySelectorAll('.weui-desktop-media__list .weui-desktop-media-tips, .weui-desktop-empty, .empty_tips, .no_data, [class*="empty"]')]
                    .some(node => visible(node) && /^(暂无(?:草稿|图文|素材)|没有(?:草稿|图文)|还没有.*(?:草稿|图文))/.test(node.innerText.trim()));
                  const pagination = [...document.querySelectorAll('.weui-desktop-pagination__num, .page_num')]
                    .filter(visible).map(node => node.innerText.match(/(\d+)\s*\/\s*(\d+)/)).find(Boolean);
                  const next = [...document.querySelectorAll('.weui-desktop-pagination__next, .page_next, [aria-label="下一页"]')].find(visible);
                  const nextDisabled = !!next && (next.hasAttribute('disabled') || next.getAttribute('aria-disabled') === 'true'
                    || /(?:^|[\s_-])disabled(?:$|[\s_-])/.test(next.className));
                  // 少量草稿时没有分页控件，用平台总数与已读卡片数交叉确认完整性。
                  const data = window.wx?.cgiData;
                  const total = data?.file_cnt?.draft_count;
                  const metadataTotal = Number(data?.type) === 77 && data.begin === Number(new URL(location.href).searchParams.get('begin'))
                    && data.count === 20 && data.query === '' && data.search_id === ''
                    && Number.isInteger(total) && total >= 0 && data.file_cnt.raw_draft_count === total
                    && Array.isArray(data.item) && data.item.length === entries.size ? total : null;
                  return {entries: [...entries.values()], empty, nextDisabled,
                    metadataTotal, pagination: pagination ? {current: Number(pagination[1]), total: Number(pagination[2])} : null};
                }""",
                title,
            )
            entries = snapshot['entries']
            for entry in entries:
                if confirm_absence and entry['id'] == str(draft_id) and not entry['titleMatches']:
                    raise NeedsHuman('saved_draft_title_mismatch')
                if (entry["id"] == str(draft_id) and not confirm_absence) or (entry["titleMatches"] and (not draft_id or entry["id"] == str(draft_id))):
                    href = entry["href"] or (
                        "https://mp.weixin.qq.com/cgi-bin/appmsg?" + urlencode({
                            "t": "media/appmsg_edit_v2", "action": "edit", "isNew": "0", "type": "77",
                            "appmsgid": entry["id"], "token": token, "lang": "zh_CN",
                        })
                    )
                    return {"id": entry["id"], "href": href}
            ids = {entry["id"] for entry in entries}
            if confirm_absence:
                pagination = snapshot['pagination']
                if pagination and (pagination['current'] != begin // 20 + 1 or pagination['total'] < pagination['current']):
                    break
                if ids & seen:
                    break
                total = snapshot['metadataTotal']
                checked = len(seen | ids)
                if total is not None and checked > total:
                    break
                final_page = pagination['current'] == pagination['total'] if pagination else (
                    snapshot['nextDisabled'] or total is not None and checked == total)
                if total is not None and final_page and checked != total:
                    break
                if (not ids and snapshot['empty'] and (not pagination or final_page)) or (ids and final_page):
                    emit('draft_list', begin=begin, checked=len(seen | ids), complete=True)
                    return None
                if not ids:
                    break
            if not ids or ids.issubset(seen):
                break
            seen.update(ids)
    if confirm_absence:
        raise NeedsHuman('saved_draft_list_unconfirmed')
    return None


def open_saved_draft(page, title, draft_id):
    found = lookup_draft(page, title, draft_id)
    if not found:
        raise NeedsHuman("saved_draft_not_found")
    href = urlparse(found['href'])
    if (href.scheme, href.netloc) != ('https', 'mp.weixin.qq.com'):
        raise NeedsHuman('saved_draft_not_found')
    page.goto(found["href"], timeout=90000, wait_until="domcontentloaded")
    page.wait_for_timeout(5000)
    check_verification(page)
    actual_title = page.evaluate("""() => {
      const title = [...document.querySelectorAll('#title, textarea[name="title"], input[name="title"], .js_title, textarea[placeholder*="标题"], input[placeholder*="标题"], [contenteditable][data-placeholder*="标题"]')].find(node => node.offsetWidth || node.offsetHeight);
      return title ? (title.value ?? title.textContent ?? '') : null;
    }""")
    if actual_title is None or re.sub(r"\s+", " ", title).strip() != re.sub(r"\s+", " ", actual_title).strip():
        raise NeedsHuman("saved_draft_title_mismatch")
    return page


def verify_saved_import(page, title, draft_id, token, expected, marker):
    open_saved_draft(page, title, draft_id)
    origin = urlparse(page.url)
    if ((origin.scheme, origin.netloc) != ('https', 'mp.weixin.qq.com')
            or draft_id_from_url(page.url) != draft_id or token_of(page.url) != token):
        raise RuntimeError('not_found')
    actual = body_metrics(page, marker)
    if len(actual['body_text']) <= len(marker) or set(style_issues(expected, actual)) - {'import_content_missing'}:
        raise RuntimeError('not_found')


def import_document(page, docx, marker):
    entry = page.locator('a[aria-label="文档导入"]').or_(page.get_by_text('文档导入', exact=True)).first
    entry.wait_for(state='attached', timeout=20000)
    entry.evaluate('(e) => e.click()')
    dialog = page.locator(DIALOG_ROOTS).filter(has=page.get_by_text('文档导入', exact=True)).last
    dialog.wait_for(timeout=15000)
    control = dialog.locator('input[type=file]')
    if control.count() != 1 or not re.search(r'word|officedocument|\.docx', control.get_attribute('accept') or '', re.I):
        raise RuntimeError('import_control_missing')
    control.set_input_files(str(docx))
    for _ in range(45):
        page.wait_for_timeout(1000)
        if dialog.is_visible() and re.search(r'文档导入出错|导入失败|不支持.*格式', dialog.inner_text()):
            raise RuntimeError('document_import_failed')
        check_verification(page)
        for frame in page.frames:
            try:
                text = ''.join(frame.locator('body').inner_text(timeout=2000).split())
                if marker and marker in text and not dialog.is_visible():
                    return
            except Exception:
                continue
    raise RuntimeError('import_not_confirmed')


def body_metrics(page, marker):
    candidates = []
    for frame in page.frames:
        if frame.parent_frame and not frame.frame_element().is_visible():
            continue
        candidates.extend(frame.evaluate(r"""marker => {
          const normalize = text => text.replace(/[\s\u200b\ufeff]+/g, '');
          const visible = node => {
            const style = getComputedStyle(node);
            if (style.display === 'none' || style.visibility !== 'visible' || style.opacity === '0' || node.hidden) return false;
            for (let parent = node.parentElement; parent; parent = parent.parentElement) {
              const s = getComputedStyle(parent);
              if (s.display === 'none' || s.visibility !== 'visible' || s.opacity === '0' || parent.hidden) return false;
            }
            return !!node.getClientRects().length;
          };
          let roots = [...document.querySelectorAll('[contenteditable="true"], .ProseMirror')]
            .filter(node => visible(node) && !node.closest('#title, .js_title, [data-placeholder*="标题"], [aria-label*="标题"]'));
          if (!roots.length && document.designMode === 'on' && visible(document.body)) roots = [document.body];
          roots = roots.filter(node => !roots.some(parent => parent !== node && parent.contains(node)));
          return roots.filter(root => marker && normalize(root.innerText).includes(marker)).map(root => {
            const nodes = selector => [...root.querySelectorAll(selector)].filter(visible);
            const tables = nodes('table');
            const cells = table => [...table.rows].flatMap(row => [...row.cells]).filter(visible);
            const content = table => cells(table).filter(cell => !cell.querySelector('table')).map(cell => normalize(cell.innerText)).filter(Boolean);
            const empty = table => !normalize(table.innerText) && ![...table.querySelectorAll('img,svg,video,canvas')].some(visible);
            const divider = table => {
              if (table.rows.length !== 1 || table.rows[0].cells.length !== 1 || table.querySelector('table')) return false;
              const cell = table.rows[0].cells[0];
              const painted = [table, cell].some(node => {
                const style = getComputedStyle(node);
                return style.backgroundColor !== 'rgba(0, 0, 0, 0)' || parseFloat(style.borderTopWidth) > 0 || parseFloat(style.borderBottomWidth) > 0;
              });
              return painted && table.getBoundingClientRect().height <= 12;
            };
            const actual = tables.map(content).filter(values => values.length > 1);
            return {body_text: normalize(root.innerText), content_tables: actual,
              h2: nodes('h2').length, h3: nodes('h3').length,
              h2_bar: tables.filter(t => t.rows.length === 1 && t.rows[0].cells.length === 1 && !empty(t)).length,
              tables: tables.length, strong: nodes('strong,b').length, lists: nodes('ul,ol').length, imgs: nodes('img').length,
              empty_tables: tables.filter(t => !t.querySelector('table') && empty(t) && !divider(t)).length,
              decoration_tables: tables.filter(t => empty(t) && divider(t)).length,
              styled: nodes('[style]').filter(n => /bold|[6-9]00/.test(n.style.fontWeight) || parseFloat(n.style.fontSize) > 16).length};
          });
        }""", marker))
    if len(candidates) != 1:
        raise RuntimeError('import_invalid')
    return candidates[0]


def create_draft(article_dir):
    art = Path(article_dir)
    meta = json.loads((art / "meta.json").read_text(encoding="utf-8")) if (art / "meta.json").exists() else {}
    title = meta.get("title", "")
    docx, cover = art / "article.docx", art / meta.get("cover", "cover.jpg")
    expected_styles = meta.get('style_expectations') or source_styles(docx)
    marker = ''.join((meta.get('marker') or expected_styles.get('excerpt') or '').split())
    SHOTS.mkdir(exist_ok=True)
    if not docx.exists() or not title:
        emit("summary", ok=False, error=f"article dir incomplete: {art}")
        return 1
    stages = {}

    with sync_playwright() as p:
        ctx = p.chromium.launch_persistent_context(
            str(PROFILE), headless=True, locale="zh-CN", timezone_id="Asia/Shanghai",
            viewport={"width": 1440, "height": 900}, args=["--no-sandbox"],
        )
        page = ctx.pages[0] if ctx.pages else ctx.new_page()

        # ---- 1. 登录 ----
        # 判据用 URL/token，不要用正文关键词：已登录首页的周报横幅含「微信扫码查看」
        # 等字样，曾导致误报 login_required。
        page.goto("https://mp.weixin.qq.com/", timeout=90000, wait_until="domcontentloaded")
        page.wait_for_timeout(5000)
        token = token_of(page.url)
        home_text = body_text(page, 2000)
        is_login_page = ("选择公众平台账号登录" in home_text or "微信扫一扫" in home_text) and not token
        if is_login_page or ("login" in page.url and not token):
            emit("summary", ok=False, error="needs_human NEED_HUMAN: login_required")
            ctx.close()
            return 1
        verify_account(page)
        stages["login"] = "ok"
        emit("login", ok=True, has_token=bool(token))
        shot(page, "01-home")
        dump_clickables(page, "01-home")

        if BEFORE_MUTATION:
            BEFORE_MUTATION()

        # ---- 2. 进入编辑器（直达 URL 优先） ----
        entered = False
        if token:
            editor_url = (
                "https://mp.weixin.qq.com/cgi-bin/appmsg?t=media/appmsg_edit_v2"
                f"&action=edit&isNew=1&type=10&token={token}&lang=zh_CN"
            )
            try:
                page.goto(editor_url, timeout=90000, wait_until="domcontentloaded")
                page.wait_for_timeout(6000)
                if "appmsg_edit" in page.url or "文档导入" in body_text(page):
                    entered = True
                    emit("enter_editor", via="direct_url")
            except Exception as e:
                emit("enter_editor", via="direct_url_failed", error=str(e)[:150])
        if not entered:
            page.goto("https://mp.weixin.qq.com/", timeout=90000, wait_until="domcontentloaded")
            page.wait_for_timeout(4000)
            # 首页「新的创作」真实入口文案（2026-11-24 实测）：文章/贴图/播客/转载/视频/直播
            for label in ("文章", "图文消息", "写新图文"):
                try:
                    click_text(page, label, timeout=6000)
                    entered = True
                    emit("enter_editor", via=f"click:{label}")
                    break
                except Exception:
                    continue
            page.wait_for_timeout(6000)
            if len(ctx.pages) > 1:
                page = ctx.pages[-1]
                page.wait_for_timeout(3000)
        if not entered:
            shot(page, "02-enter-failed")
            emit("summary", ok=False, error="cannot enter editor", stages=stages)
            ctx.close()
            return 1
        if not token:
            token = token_of(page.url)
        stages["enter_editor"] = "ok"
        shot(page, "02-editor")
        dump_clickables(page, "02-editor")

        # ---- 3. 文档导入 ----
        try:
            import_document(page, docx, marker)
            stages["import"] = "ok"
            emit("import", state=stages["import"])
            shot(page, "03-imported")
        except NeedsHuman as e:
            emit('summary', ok=False, error=str(e), stages=stages)
            ctx.close()
            return 5
        except Exception as e:
            stages["import"] = f"failed: {str(e)[:200]}"
            emit("import", ok=False, error=stages["import"])
            shot(page, "03-import-failed")
            code = str(e) if str(e) in ['document_import_failed', 'import_control_missing', 'import_not_confirmed'] else 'import_not_confirmed'
            emit('summary', ok=False, error=code, stages=stages)
            ctx.close()
            return 1

        # ---- 4. 标题（逐字键入 + 回读校验） ----
        try:
            box = None
            for sel in ("textarea[placeholder*='标题']", "input[placeholder*='标题']",
                        "[contenteditable][data-placeholder*='标题']"):
                # 必须选可见的：DOM 里有隐藏的同名元素（001 实测点到不可见元素超时）
                for el in page.query_selector_all(sel):
                    try:
                        if el.is_visible():
                            box = el
                            break
                    except Exception:
                        continue
                if box is not None:
                    break
            if box is None:
                raise RuntimeError("visible title input not found")
            try:
                box.click(timeout=5000)
            except Exception:
                box.evaluate("e => e.focus()")
            page.keyboard.type(title, delay=40)
            page.wait_for_timeout(800)
            val = ""
            try:
                val = box.input_value()
            except Exception:
                try:
                    val = box.inner_text()
                except Exception:
                    pass
            stages["title"] = "ok" if title in (val or "") or title in body_text(page, 3000) else f"unverified: readback={val[:30]!r}"
            emit("title", state=stages["title"])
        except Exception as e:
            stages["title"] = f"failed: {str(e)[:200]}"
            emit("title", ok=False, error=stages["title"])
        shot(page, "04-title")
        if stages['title'] != 'ok':
            emit('summary', ok=False, error='title_failed', stages=stages)
            ctx.close()
            return 1

        # ---- 5. 封面上传到素材库（条数 +1 校验） ----
        cover_count_before = cover_count_after = None
        if cover.exists() and token:
            lib = ctx.new_page()
            try:
                lib.goto(f"https://mp.weixin.qq.com/cgi-bin/filepage?type=2&begin=0&count=12&token={token}&lang=zh_CN",
                         timeout=90000, wait_until="domcontentloaded")
                lib.wait_for_timeout(5000)
                m = re.search(r"共\s*(\d+)\s*条|(\d+)\s*条记录|全部图片\((\d+)\)", body_text(lib))
                cover_count_before = next((g for g in (m.groups() if m else []) if g), None)
                dump_clickables(lib, "05-library")
                shot(lib, "05-library")
                finputs = lib.query_selector_all("input[type='file']")
                if not finputs:
                    # 有些版本要先点「上传」才出现 input
                    try:
                        click_text(lib, "上传", timeout=5000)
                        lib.wait_for_timeout(2000)
                        finputs = lib.query_selector_all("input[type='file']")
                    except Exception:
                        pass
                if not finputs:
                    raise RuntimeError("no file input in material library")
                finputs[-1].set_input_files(str(cover))
                lib.wait_for_timeout(8000)
                m = re.search(r"共\s*(\d+)\s*条|(\d+)\s*条记录|全部图片\((\d+)\)", body_text(lib))
                cover_count_after = next((g for g in (m.groups() if m else []) if g), None)
                stages["cover_upload"] = (
                    "ok" if (cover_count_before and cover_count_after
                             and int(cover_count_after) == int(cover_count_before) + 1)
                    else f"unverified: before={cover_count_before} after={cover_count_after}"
                )
                emit("cover_upload", state=stages["cover_upload"])
                shot(lib, "05-library-after")
            except Exception as e:
                stages["cover_upload"] = f"failed: {str(e)[:200]}"
                emit("cover_upload", ok=False, error=stages["cover_upload"])
            finally:
                lib.close()
        else:
            stages["cover_upload"] = "skipped: no cover file or no token"
            emit("cover_upload", state=stages["cover_upload"])

        if stages['cover_upload'] != 'ok' and not meta.get('cover_optional'):
            emit('summary', ok=False, error='cover_upload_failed', stages=stages)
            ctx.close()
            return 1

        if not cover.exists() and meta.get("cover_optional"):
            stages["cover_upload"] = stages["cover_select"] = "ok"
            emit("cover_select", state="optional_without_cover")
        else:
            # ---- 6. 编辑器里选封面（图片库第一张 = 刚上传的） ----
            try:
                page.bring_to_front()
                page.mouse.wheel(0, 5000)
                page.wait_for_timeout(1200)
                shot(page, "06-cover-area")
                dump_clickables(page, "06-cover-area")
                opened = False
                for label in ("从图片库选择", "从素材库选择", "选择封面", "封面"):
                    try:
                        click_text(page, label, timeout=5000)
                        opened = True
                        emit("cover_select", via=f"click:{label}")
                        break
                    except Exception:
                        continue
                if not opened:
                    # 兜底：点击封面占位区（带「封面」提示的可点击块）
                    el = page.query_selector("[class*='cover'], [class*='Cover']")
                    if el:
                        el.click()
                        opened = True
                        emit("cover_select", via="click:cover-block")
                if not opened:
                    raise RuntimeError("cover picker entry not found")
                page.wait_for_timeout(4000)
                shot(page, "06-cover-dialog")
                dump_clickables(page, "06-cover-dialog")
                picker = page.locator(".weui-desktop-dialog_img-picker:visible")
                picker.locator(".weui-desktop-img-picker__img-thumb").first.click(timeout=8000)
                picker.get_by_role("button", name="下一步", exact=True).click(timeout=8000)
                crop = page.locator(".weui-desktop-dialog__wrp:visible").filter(
                    has=page.get_by_role("heading", name="编辑封面", exact=True)
                )
                crop.wait_for(state="visible", timeout=8000)
                crop.get_by_role("button", name="确认", exact=True).click(timeout=8000)
                crop.wait_for(state="hidden", timeout=8000)
                if page.locator(DIALOG_ROOTS).count():
                    raise RuntimeError("cover dialog still open")
                shot(page, "06-cover-done")
                stages["cover_select"] = "ok"
                emit("cover_select", state="ok", dialog_closed=True)
            except NeedsHuman as e:
                emit("summary", ok=False, state="needs_human", error=str(e) if 'verification' in str(e).lower() else 'cover_select_failed', stages=stages)
                ctx.close()
                return 5
            except Exception as e:
                stages["cover_select"] = f"failed: {str(e)[:200]}"
                emit("cover_select", ok=False, error=stages["cover_select"])
                shot(page, "06-cover-failed")
                emit('summary', ok=False, error='cover_select_failed', stages=stages)
                ctx.close()
                return 1

        # ---- 7. 样式门（DOM 指标） ----
        issues = []
        difference = {}
        review = None
        try:
            metrics = body_metrics(page, marker)
            issues = style_issues(expected_styles, metrics, diagnostics=difference)
            if difference:
                stages['content_difference'] = difference
            metrics['body_chars'] = len(metrics.pop('body_text'))
            metrics['content_tables'] = len(metrics['content_tables'])
            stages["style_gate"] = metrics
            stages['style_validation'] = 'ok' if not issues else 'failed: ' + '；'.join(issues)
            emit("style_gate", metrics=metrics)
        except Exception:
            stages["style_gate"] = "failed: import_invalid"
            emit("style_gate", ok=False, error=stages["style_gate"])
        shot(page, "07-final")

        if (issues == ['import_content_missing'] and isinstance(stages.get('style_gate'), dict)
                and metrics['body_chars'] > len(marker) and not draft_id_from_url(page.url)):
            review = difference
        if any(value != 'ok' and not isinstance(value, dict)
               for key, value in stages.items() if key != 'style_validation' or not review):
            emit("summary", ok=False, error=issues[0] if isinstance(stages.get('style_gate'), dict) and issues else 'import_invalid', stages=stages)
            ctx.close()
            return 1
        save = next((first_visible(page.get_by_text(label, exact=True))
                     for label in ("保存为草稿", "保存草稿", "保存")
                     if first_visible(page.get_by_text(label, exact=True)) is not None), None)
        if save is None:
            emit("summary", ok=False, error="save_button_missing")
            ctx.close()
            return 1
        check_verification(page)
        if review:
            probe = ctx.new_page()
            probe.goto('https://mp.weixin.qq.com/', timeout=45000, wait_until='domcontentloaded')
            verified_token = verify_account(probe)
            origin = urlparse(page.url)
            if ((origin.scheme, origin.netloc) != ('https', 'mp.weixin.qq.com') or not verified_token
                    or verified_token != token_of(page.url) or draft_id_from_url(page.url)):
                raise NeedsHuman('account_mismatch')
            check_verification(page)
            current = body_metrics(page, marker)
            if (len(current['body_text']) <= len(marker)
                    or style_issues(expected_styles, current) != ['import_content_missing']
                    or content_difference(expected_styles, current) != review):
                raise RuntimeError('import_invalid')
        # ---- 8. 提交前只读核对，不修改平台设置 ----
        try:
            verify_unmarked_settings(page)
        except NeedsHuman:
            emit('summary', ok=False, error='settings_failed', stages=stages)
            ctx.close()
            raise
        emit('save_draft', step='submission_intent', import_review=review)
        save.click(timeout=5000)
        saved = True
        page.wait_for_timeout(3000)
        stages["save_draft"] = "ok" if saved else "button_not_found"
        draft_id = draft_id_from_url(page.url)
        if review:
            origin = urlparse(page.url)
            if ((origin.scheme, origin.netloc) != ('https', 'mp.weixin.qq.com') or token_of(page.url) != verified_token
                    or not draft_id or not re.fullmatch(r'[0-9]{1,32}', draft_id)):
                raise RuntimeError('platform_unavailable')
            try:
                check_verification(page)
                verify_saved_import(probe, title, draft_id, verified_token, expected_styles, marker)
            except Exception:
                stages['save_draft'] = 'unverified'
                emit('summary', ok=False, error='platform_unavailable', stages=stages, candidate_draft_id=draft_id)
                ctx.close()
                return 1
        if saved and draft_id:
            emit('save_draft', step='saved', draft_id=draft_id)
        if saved and not draft_id:
            stages["save_draft"] = "unverified: draft id missing"
        shot(page, "09-saved")

        ok_all = all(value == 'ok' or isinstance(value, dict) or (key == 'style_validation' and review)
                     for key, value in stages.items())
        emit("summary", ok=ok_all, stages=stages, note="draft only; publish was never clicked", draft_id=draft_id, needs_review=bool(review))
        ctx.close()
    return 0 if ok_all else 1
