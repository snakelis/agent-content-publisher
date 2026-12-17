import json
import sys
import tempfile
import unittest
from contextlib import ExitStack
from pathlib import Path
from unittest.mock import Mock, patch

from playwright.sync_api import sync_playwright

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import wechat_import as legacy
from wechat import RECORDS_JS, article_id, execute, matching_publication
from runner import failure_code, failure_diagnostic
from style_checks import style_issues


class ImportTest(unittest.TestCase):
    def test_editor_must_confirm_both_settings_off_without_changing_them(self):
        status = '<div class="js_ori_container">未声明原创</div>'
        reward = '<input class="js_reward_setting_checkbox" type="checkbox">'
        original = '<input class="js_ori_setting_checkbox" type="checkbox">'
        with sync_playwright() as p:
            browser = p.chromium.launch(headless=True, args=['--no-sandbox'])
            try:
                page = browser.new_page()
                styled = '<label>赞赏' + reward.replace('input', 'input hidden') + '</label>'
                switch = '<span class="js_reward_setting_checkbox" role="switch" aria-checked="false">赞赏</span>'
                unavailable = '<div class="js_reward_container">未开通赞赏</div>'
                for html in [status + original + reward + '<div contenteditable>文字原创</div>',
                             status.replace('未声明原创', '未声明\n 原创') + styled,
                             original + switch, status + unavailable,
                             status.replace('未声明原创', '不支持原创声明') + unavailable,
                             status + unavailable.replace('未开通赞赏', '赞赏已关闭')]:
                    with self.subTest(html=html):
                        page.set_content(html)
                        legacy.verify_unmarked_settings(page)
                for html in [status, reward, status + reward * 2, status + reward.replace('input', 'input checked'),
                             status + reward + original.replace('input', 'input checked'),
                             status.replace('未声明原创', '文字原创') + reward,
                             status.replace('未声明原创', '未声明原创 已声明原创') + reward,
                             status + styled.replace('<label>', '<label hidden>'),
                             status + styled.replace('hidden', 'hidden checked'),
                             status + styled.replace('<label>', '<label aria-checked="true">'),
                             status + switch.replace('false', 'mixed'), status + switch.replace('false', 'true'),
                             status + unavailable + reward.replace('input', 'input checked'),
                             status + unavailable.replace('<div', '<div aria-checked="true"'),
                             status + unavailable.replace('</div>', '<input type="checkbox" checked></div>'),
                             status + styled.replace('<label>', '<label aria-checked="true">').replace('hidden', 'hidden aria-checked="false"'),
                             status + unavailable.replace('未开通赞赏', '赞赏已关闭 赞赏已开启') + reward,
                             status + '<div class="js_reward_setting_checkbox" aria-disabled="true">赞赏</div>',
                             status + reward + '<script>document.querySelector("input").indeterminate = true</script>',
                             '<div contenteditable>' + status + '</div>' + reward,
                             status + '<div id="js_content">' + reward + '</div>',
                             status + '<div class="ProseMirror">' + unavailable + '</div>']:
                    with self.subTest(html=html), patch.object(page, 'wait_for_timeout'):
                        page.set_content(html)
                        before = page.locator('input').evaluate_all('nodes => nodes.map(n => n.checked)')
                        with self.assertRaisesRegex(legacy.NeedsHuman, 'settings_failed'):
                            legacy.verify_unmarked_settings(page)
                        self.assertEqual(before, page.locator('input').evaluate_all('nodes => nodes.map(n => n.checked)'))
                page.set_content(status + '<script>setTimeout(() => document.body.insertAdjacentHTML("beforeend", '
                                 + json.dumps(reward) + '), 100)</script>')
                legacy.verify_unmarked_settings(page)
                page.set_content(status + reward + '<script>setTimeout(() => document.querySelector("input").checked = true, 100)</script>')
                with self.assertRaisesRegex(legacy.NeedsHuman, 'settings_failed:reward_enabled'):
                    legacy.verify_unmarked_settings(page)
            finally:
                browser.close()

    def test_editor_duplicate_hidden_original_and_conditional_reward(self):
        status = '<div class="js_ori_container">未声明</div>'
        checkbox = '<input hidden type="checkbox" class="js_ori_setting_checkbox">'
        checked = checkbox.replace('hidden', 'hidden checked')
        reward = '<div class="js_reward_container">声明原创后才可开启</div>'
        with sync_playwright() as p:
            browser = p.chromium.launch(headless=True, args=['--no-sandbox'])
            try:
                page = browser.new_page()
                for html in [status + checkbox + checked + reward,
                             status + checked + checkbox + reward + '<input hidden disabled type="checkbox" class="js_reward_setting_checkbox">',
                             status + checkbox.replace('hidden', 'hidden aria-checked="true"') + checkbox + reward,
                             status.replace('</div>', checked * 2 + '</div>') + reward,
                             status + checkbox * 2 + reward,
                             status + '<div hidden>' + checkbox.replace(' hidden', '') * 2 + '</div>' + reward,
                             status + checkbox * 2 + reward.replace('声明原创', '赞赏： 声明原创'),
                             status.replace('未声明', '原创：未声明') + '<label>原创' + checkbox * 2 + '</label>' + reward,
                             status + checkbox * 2 + '<label>声明原创后才可开启<input hidden disabled type="checkbox" class="js_reward_setting_checkbox"></label>']:
                    with self.subTest(html=html):
                        page.set_content(html)
                        before = page.locator('input').evaluate_all('nodes => nodes.map(n => n.checked)')
                        self.assertEqual(page.evaluate(legacy.SETTINGS_JS), ['off', 'unavailable'])
                        legacy.verify_unmarked_settings(page)
                        self.assertEqual(before, page.locator('input').evaluate_all('nodes => nodes.map(n => n.checked)'))
                for html, original, appreciation in [
                    (checkbox * 2 + reward, 'unknown', 'unknown'),
                    (status + checkbox.replace(' hidden', '') * 2 + reward, 'unknown', 'unknown'),
                    (status + checked + reward, 'enabled', 'unknown'),
                    (checkbox + checked + reward, 'enabled', 'unknown'),
                    (status * 2 + checkbox + checked + reward, 'unknown', 'unknown'),
                    (status + checked.replace(' hidden', '') + reward, 'unknown', 'unknown'),
                    (status + checkbox + checked.replace(' hidden', '') + reward, 'unknown', 'unknown'),
                    (status + checkbox + '<label>原创' + checked + '</label>' + reward, 'unknown', 'unknown'),
                    (status + checkbox + '<span role="switch" aria-checked="false">原创' + checked + '</span>' + reward, 'unknown', 'unknown'),
                    (status + checkbox + '<span role="switch" class="js_ori_setting_checkbox" aria-checked="true">原创</span>' + reward, 'unknown', 'unknown'),
                    (status + checkbox + checked + reward.replace('声明原创后才可开启', '赞赏已开启'), 'off', 'enabled'),
                    (status + checkbox + '<label>已声明原创' + checkbox + '</label>' + reward, 'enabled', 'unknown'),
                    (status.replace('未声明', '未开通原创') + reward, 'unavailable', 'unknown'),
                    (status + checkbox + '<label aria-checked="true">' + checkbox + '</label>' + reward, 'enabled', 'unknown'),
                    (status + checkbox + checkbox.replace('hidden', 'hidden aria-checked="mixed"') + reward, 'unknown', 'unknown'),
                    (status + checkbox * 2 + '<script>document.querySelectorAll("input")[1].indeterminate=true</script>' + reward, 'unknown', 'unknown'),
                    (status.replace('未声明', '已声明原创') + checkbox * 2 + reward, 'enabled', 'unknown'),
                    (status + checkbox * 2 + reward + '<input hidden checked type="checkbox" class="js_reward_setting_checkbox">', 'off', 'enabled'),
                    (status + checkbox * 2 + reward.replace('才可开启', '才可开启 已开启'), 'off', 'unknown'),
                    (status + checkbox * 2 + '<div contenteditable>' + reward + '</div>', 'off', 'unknown'),
                ]:
                    with self.subTest(html=html), patch.object(page, 'wait_for_timeout'):
                        page.set_content(html)
                        with self.assertRaises(legacy.NeedsHuman) as failure:
                            legacy.verify_unmarked_settings(page)
                        diagnostic = failure_diagnostic(failure.exception, 'draft', 'not_submitted')
                        self.assertEqual(diagnostic['error_code'], 'settings_failed')
                        self.assertEqual(diagnostic['settings'], {'original': original, 'reward': appreciation})
            finally:
                browser.close()

    def test_editor_uses_visible_original_row_and_only_the_reward_dependency(self):
        original = '''<div class="js_original_apply_cell">
            <div class="js_original_type"><div class="setting-group__switch js_edit_ori">
              <input hidden type="checkbox" class="js_ori_setting_checkbox">
              <div class="js_unset_original_title">未声明</div>
            </div></div>
            <div class="js_original_type" hidden><div class="setting-group__switch js_edit_ori">
              <input hidden type="checkbox" class="js_ori_setting_checkbox" checked>
              <div>已声明原创</div>
            </div></div>
          </div><div class="js_ori_container" hidden></div>'''
        reward = '<div class="js_unorigin_pay_reward_area"><div>赞赏</div><div>声明原创后才可开启</div></div>'
        pay = reward.replace('赞赏', '付费')
        switch = '<div hidden><input type="checkbox" class="js_reward_setting_checkbox"></div>'
        with sync_playwright() as p:
            browser = p.chromium.launch(headless=True, args=['--no-sandbox'])
            try:
                page = browser.new_page()
                page.set_content(original + pay + reward + switch)
                self.assertEqual(page.evaluate(legacy.SETTINGS_JS), ['off', 'unavailable'])
                legacy.verify_unmarked_settings(page)
                for html in [original + pay + switch, original + reward * 2 + switch,
                             original + pay + '<div contenteditable>' + reward + '</div>' + switch,
                             original.replace('未声明', '已声明原创') + reward + switch,
                             original.replace('input hidden', 'input checked hidden', 1) + reward + switch,
                             original.replace('class="js_original_type" hidden', 'class="js_original_type"') + reward + switch,
                             original + reward + switch.replace('input type', 'input checked type'),
                             original + reward + '<div class="js_reward_container">赞赏已开启</div>']:
                    with self.subTest(html=html), patch.object(page, 'wait_for_timeout'):
                        page.set_content(html)
                        with self.assertRaisesRegex(legacy.NeedsHuman, 'settings_failed'):
                            legacy.verify_unmarked_settings(page)
            finally:
                browser.close()

    def test_draft_save_requires_an_isolated_difference_and_a_verified_receipt(self):
        editor_url = 'https://mp.weixin.qq.com/cgi-bin/appmsg_edit?token=test'
        saved_url = editor_url + '&appmsgid=123'
        cases = [
            ('blocked', '正文标记有用内容缺失段落', 2, 'test', None, 0, False),
            ('normal', '正文标记有用内容缺失段落', 2, 'test', None, 1, True),
            ('review', '正文标记有用内容', 2, 'test', None, 1, True),
            ('unknown', '正文标记有用内容', 2, 'test', RuntimeError('readback failed'), 1, False),
            ('blank_readback', '正文标记有用内容', 2, 'test', None, 1, False),
            ('marker_only', '正文标记', 2, 'test', None, 0, False),
            ('missing_images', '正文标记有用内容', 1, 'test', None, 0, False),
            ('wrong_account', '正文标记有用内容', 2, 'other', None, 0, False),
            ('checkpoint_denied', '正文标记有用内容', 2, 'test', None, 0, False),
        ]
        for label, text, images, token, readback_error, clicks, saved in cases:
            with self.subTest(label=label), tempfile.TemporaryDirectory() as directory, ExitStack() as stack:
                root = Path(directory)
                (root / 'article.docx').touch()
                (root / 'meta.json').write_text(json.dumps({'title': '测试稿', 'cover_optional': True}))
                page = Mock(url=editor_url)
                probe = Mock(url=editor_url)
                context = Mock(pages=[page])
                context.new_page.return_value = probe
                save = Mock()
                box = Mock()
                box.input_value.return_value = '测试稿'
                page.query_selector_all.return_value = [box]
                events = []

                def emit(stage, **data):
                    events.append((stage, data))
                    if label == 'checkpoint_denied' and stage == 'save_draft':
                        raise RuntimeError('submission_cancelled')

                def click(**_):
                    self.assertEqual(events[-1][1]['step'], 'submission_intent')
                    page.url = saved_url

                save.click.side_effect = click
                playwright = stack.enter_context(patch.object(legacy, 'sync_playwright')).return_value.__enter__.return_value
                playwright.chromium.launch_persistent_context.return_value = context
                for name, value in {'SHOTS': root, 'emit': emit, 'verify_account': Mock(return_value=token),
                                    'source_styles': Mock(return_value={'excerpt': '正文标记', 'paragraphs': ['正文标记', '有用内容', '缺失段落'], 'imgs': 2}),
                                    'body_text': Mock(return_value='文档导入'), 'import_document': Mock(),
                                    'verify_unmarked_settings': Mock(side_effect=legacy.NeedsHuman('settings_failed') if label == 'blocked' else None),
                                    'shot': Mock(), 'dump_clickables': Mock(), 'check_verification': Mock(),
                                    'first_visible': Mock(return_value=save), 'open_saved_draft': Mock(side_effect=readback_error or (lambda *_: setattr(probe, 'url', saved_url))),
                                    'body_metrics': Mock(side_effect=lambda editor, _: {'body_text': '' if editor is probe and label == 'blank_readback' else text, 'imgs': images, 'content_tables': []})}.items():
                    stack.enter_context(patch.object(legacy, name, value))
                if label == 'blocked':
                    with self.assertRaisesRegex(legacy.NeedsHuman, 'settings_failed'):
                        legacy.create_draft(root)
                    self.assertEqual(events[-1][1]['error'], 'settings_failed')
                    self.assertNotIn('save_draft', [stage for stage, _ in events])
                elif label in ['wrong_account', 'checkpoint_denied']:
                    with self.assertRaisesRegex(RuntimeError, 'account_mismatch|submission_cancelled'):
                        legacy.create_draft(root)
                else:
                    self.assertEqual(legacy.create_draft(root), 0 if saved else 1, events)
                    summary = events[-1][1]
                    self.assertEqual(summary.get('needs_review', False), label == 'review')
                    self.assertEqual(summary.get('candidate_draft_id'), '123' if label in ['unknown', 'blank_readback'] else None)
                    if label == 'review':
                        self.assertEqual(summary['stages']['content_difference'], {'paragraph': 3, 'source_chars': 12, 'editor_chars': 8, 'paragraph_chars': 4, 'matched_through': 8})
                        self.assertNotIn(text, str(summary))
                self.assertEqual(save.click.call_count, clicks)

    def test_publication_record_distinguishes_published_ids_from_draft_ids(self):
        with sync_playwright() as p:
            browser = p.chromium.launch(headless=True, args=['--no-sandbox'])
            try:
                page = browser.new_page()
                page.set_content('''<div class="weui-desktop-mass__content" data-appmsgid="100">
                    <a class="weui-desktop-mass-appmsg__title" href="https://mp.weixin.qq.com/s/first">同标题</a>
                    <a class="weui-desktop-mass-appmsg__title" href="https://mp.weixin.qq.com/s/second">同标题</a></div>
                    <div class="publish_hover_content">
                    <a class="weui-desktop-mass-appmsg__title" href="https://mp.weixin.qq.com/s/example-article-a">示例甲</a>
                    <a href="https://mp.weixin.qq.com/cgi-bin/appmsg?appmsg_id=2000000002&amp;token=secret">详情</a></div>
                    <div class="publish_hover_content">
                    <a class="weui-desktop-mass-appmsg__title" href="https://mp.weixin.qq.com/s/example-article-b">示例乙</a>
                    <a href="https://mp.weixin.qq.com/cgi-bin/appmsg?appmsg_id=2000000003">详情</a></div>''')
                rows = page.locator('.weui-desktop-mass-appmsg__title').evaluate_all(RECORDS_JS)
                self.assertEqual([row['draft_ids'] for row in rows], [[], [], [], []])
                self.assertEqual(rows[2]['identity_sources'], [{'source': 'query:appmsg_id', 'value': '2000000002'}])
                self.assertEqual(rows[3]['identity_sources'], [{'source': 'query:appmsg_id', 'value': '2000000003'}])
                for row in rows:
                    row['id'] = article_id(row)
                for row, draft_id in zip(rows[2:], ['100000001', '100000002']):
                    self.assertEqual(matching_publication(rows, {'draft_id': draft_id, 'parameters': {'body_url': row['url']}}, require_draft=False)['id'], row['id'])
                    with self.assertRaisesRegex(RuntimeError, 'not_found'):
                        matching_publication(rows, {'draft_id': draft_id})
                self.assertNotIn('secret', json.dumps(rows[2]['identity_sources']))
            finally:
                browser.close()

    def test_body_metrics_exclude_hidden_editors_title_and_nested_wrappers(self):
        with sync_playwright() as p:
            browser = p.chromium.launch(headless=True, args=['--no-sandbox'])
            try:
                page = browser.new_page()
                page.set_content('''<div contenteditable="true" data-placeholder="标题">正文标记<img></div>
                  <div style="display:none"><div contenteditable="true">正文标记<img><table><tr><td></td></tr></table></div></div>
                  <div contenteditable="true"><div class="ProseMirror"><p>正文标记</p><img width="20" height="20">
                    <table><tr><td><table><tr><td>甲</td><td>乙</td></tr></table></td></tr></table>
                    <table style="background:#1368ae;height:4px"><tr><td style="padding:0;height:4px"></td></tr></table>
                    <p>正文结尾</p></div></div><iframe style="display:none" srcdoc='<div contenteditable="true">正文标记<img></div>'></iframe>''')
                expected = {'excerpt': '正文标记', 'paragraphs': ['正文标记', '甲', '乙', '正文结尾'], 'content_tables': [['甲', '乙']], 'imgs': 1}
                actual = legacy.body_metrics(page, expected['excerpt'])
                self.assertEqual(actual['imgs'], 1)
                self.assertEqual(actual['content_tables'], [['甲', '乙']])
                self.assertEqual(actual['empty_tables'], 0)
                self.assertEqual(style_issues(expected, actual), [])
                self.assertIn('import_images_missing', style_issues(expected | {'imgs': 2}, actual))
                self.assertIn('import_content_missing', style_issues(expected | {'paragraphs': ['正文标记', '被删除的正文']}, actual))
                self.assertIn('import_tables_missing', style_issues(expected | {'content_tables': [['甲', '丙']]}, actual))
                page.locator('.ProseMirror').evaluate("e => e.insertAdjacentHTML('beforeend', '<table><tr><td></td><td></td></tr></table>'.repeat(3))")
                self.assertIn('import_empty_tables', style_issues(expected, legacy.body_metrics(page, expected['excerpt'])))
            finally:
                browser.close()
    def test_document_input_is_scoped_and_success_uses_body_content_in_the_editor_frame(self):
        with tempfile.TemporaryDirectory() as directory, sync_playwright() as p:
            file = Path(directory) / 'article.docx'
            file.write_bytes(b'test-document')
            browser = p.chromium.launch(headless=True, args=['--no-sandbox'])
            try:
                page = browser.new_page()
                page.set_content('''<input id="decoy" type="file" accept="image/png">
                  <a aria-label="文档导入" onclick="document.querySelector('[role=dialog]').style.display='block'">导入</a>
                  <div role="dialog" style="display:none"><h2>文档导入</h2>
                  <input id="document" type="file" accept="application/vnd.openxmlformats-officedocument.wordprocessingml.document"
                    onchange="document.querySelector('iframe').contentDocument.body.textContent='正文中的唯一标志';this.parentElement.style.display='none'"></div><iframe></iframe>''')
                legacy.import_document(page, file, '正文中的唯一标志')
                self.assertEqual(page.locator('#decoy').evaluate('(e)=>e.files.length'), 0)
                self.assertEqual(page.locator('#document').evaluate('(e)=>e.files.length'), 1)
                page.reload()
                page.set_content('''<a aria-label="文档导入" onclick="document.querySelector('[role=dialog]').style.display='block'">导入</a>
                  <div role="dialog" style="display:none"><h2>文档导入</h2><p></p>
                  <input type="file" accept="application/msword" onchange="this.parentElement.querySelector('p').textContent='文档导入出错，请重试'"></div>''')
                with self.assertRaisesRegex(RuntimeError, '^document_import_failed$'):
                    legacy.import_document(page, file, '正文中的唯一标志')
            finally:
                browser.close()

    def test_failed_import_stops_before_title_cover_settings_and_save(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'article.docx').write_bytes(b'test-document')
            (root / 'meta.json').write_text(json.dumps({'title': '测试文章'}))
            page = Mock()
            page.url = 'https://mp.weixin.qq.com/cgi-bin/appmsg_edit?token=test'
            context = Mock(pages=[page])
            playwright = Mock()
            playwright.chromium.launch_persistent_context.return_value = context
            with patch.object(legacy, 'sync_playwright') as sync, \
                 patch.object(legacy, 'SHOTS', root), \
                 patch.object(legacy, 'source_styles', return_value={'excerpt': '正文'}), \
                 patch.object(legacy, 'verify_account'), patch.object(legacy, 'body_text', return_value='文档导入'), \
                 patch.object(legacy, 'shot'), patch.object(legacy, 'dump_clickables'), \
                 patch.object(legacy, 'import_document', side_effect=RuntimeError('document_import_failed')), \
                 patch.object(legacy, 'verify_unmarked_settings') as settings, patch.object(legacy, 'emit') as emit:
                sync.return_value.__enter__.return_value = playwright
                self.assertEqual(legacy.create_draft(root), 1)
                settings.assert_not_called()
                page.keyboard.type.assert_not_called()
                context.new_page.assert_not_called()
                emit.assert_any_call('summary', ok=False, error='document_import_failed', stages={'login': 'ok', 'enter_editor': 'ok', 'import': 'failed: document_import_failed'})
                context.close.assert_called_once()

    def test_settings_diagnostics_keep_only_known_reasons(self):
        for reason in ['original_unknown', 'reward_enabled', 'reward_unknown:private-text']:
            error = legacy.NeedsHuman('settings_failed:' + reason)
            error.settings = {'original': 'unknown', 'reward': 'private-text'}
            diagnostic = failure_diagnostic(error, 'draft', 'not_submitted')
            self.assertNotIn('settings', diagnostic)
            self.assertEqual(diagnostic['error_code'], 'settings_failed')
            self.assertEqual(diagnostic['reason'], 'settings_failed' if ':' in reason else reason)
            self.assertNotIn('private-text', str(diagnostic))

    def test_each_failed_stage_keeps_its_error_code(self):
        for code in ['document_import_failed', 'import_control_missing', 'import_not_confirmed', 'title_failed', 'cover_upload_failed', 'cover_select_failed', 'settings_failed', 'import_images_missing', 'import_empty_tables', 'import_styles_missing']:
            self.assertEqual(failure_code(RuntimeError(code)), code)

    def test_failure_diagnostics_keep_the_stage_but_strip_platform_credential_urls(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'cover.png').write_bytes(b'test-cover')
            def fail_import(job):
                legacy.emit('summary', ok=False, error='document_import_failed', stages={'import': 'failed: https://mp.weixin.qq.com/import?token=private-test-value Cookie: private-cookie'})
                return 1
            with patch.object(legacy, 'emit'), patch.object(legacy, 'verify_account'), patch.object(legacy, 'create_draft', side_effect=fail_import):
                with self.assertRaisesRegex(RuntimeError, '^document_import_failed$'):
                    execute({'kind': 'draft', 'account': {'name': '测试号', 'platform_identifier': 'gh_test'}, 'input': {'title': '测试稿'}}, root, root, Mock(), Mock())
            diagnostic = root / 'import-diagnostic.json'
            saved = diagnostic.read_text()
            self.assertNotIn('private-test-value', saved)
            self.assertNotIn('private-cookie', saved)
            self.assertEqual(json.loads(saved)['stages']['import'], 'failed: platform_unavailable')
            self.assertEqual(diagnostic.stat().st_mode & 0o777, 0o600)


if __name__ == '__main__':
    unittest.main()
