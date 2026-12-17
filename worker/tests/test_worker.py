import hashlib
import io
import json
import sys
import tempfile
import unittest
from datetime import datetime
from pathlib import Path
from contextlib import redirect_stdout
from unittest.mock import Mock, MagicMock, patch

import requests
from playwright.sync_api import Error as PlaywrightError, sync_playwright

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from runner import Worker, account_lock, write_json, failure_code, failure_diagnostic
from wechat import article_url, article_id, matching_publication, metrics_from_text, publication_date, verify_identifier, wait_for_login, open_metrics_detail, wait_for_publication, publish, publication_match, submission_evidence_path, submission_link, published_records, RECORDS_JS, execute
import wechat_import as legacy
from wechat_data import SHANGHAI
from style_checks import style_issues


class WorkerTest(unittest.TestCase):
    def test_real_page_data_links_the_published_url_to_its_original_draft_without_a_supplied_link(self):
        link = 'https://mp.weixin.qq.com/s/known-published-body'
        data = [{'publish_info': {'draft_msgid': 100000006, 'msgid': 2000000005},
                 'appmsg_info': [{'content_url': link, 'is_deleted': False}]}]
        with sync_playwright() as p:
            browser = p.chromium.launch(headless=True, args=['--no-sandbox'])
            try:
                page = browser.new_page()
                page.set_content(f'<div class="publish_record_history"><div class="weui-desktop-mass__content"><div class="weui-desktop-mass__time">2026年12月7日 08:25</div>\n已发表\n<a class="weui-desktop-mass-appmsg__title" href="{link}"><span>同标题</span></a></div></div>')
                page.evaluate('(data) => { window.wx = {cgiData: {publish_list: data}}; }', data)
                def rows():
                    return page.locator('.weui-desktop-mass-appmsg__title').evaluate_all(RECORDS_JS)
                row = rows()[0]
                self.assertEqual(row['draft_ids'], ['100000006'])
                row.update({'url': article_url(row['url']), 'id': article_id(row)})
                content = {'title': '同标题', 'draft_id': '100000006'}
                self.assertEqual(matching_publication([row], content)['match_method'], 'draft')
                with self.assertRaisesRegex(RuntimeError, '^identity_mismatch$'):
                    matching_publication([row], content | {'draft_id': '100000005', 'body_url': link})
                with self.assertRaisesRegex(RuntimeError, '^identity_mismatch$'):
                    matching_publication([row, row], content)
                for changed in [data + [{'publish_info': {'draft_msgid': 100000005}, 'appmsg_info': [{'content_url': link}]}],
                                [{'publish_info': {'msgid': 100000006}, 'appmsg_info': [{'appmsgid': 100000006, 'content_url': link}]}],
                                [{'publish_info': {'draft_msgid': 100000006}, 'appmsg_info': [{'content_url': link, 'is_deleted': True}]}]]:
                    page.evaluate('(data) => { window.wx.cgiData.publish_list = data; }', changed)
                    candidate = rows()[0] | {'id': row['id']}
                    self.assertNotEqual(candidate['draft_ids'], ['100000006'])
                    with self.assertRaises(RuntimeError):
                        matching_publication([candidate], content)
            finally:
                browser.close()

    def test_title_search_only_pages_through_search_results_and_keeps_unpublished_rows_out(self):
        page = Mock()
        page.locator.return_value.inner_text.return_value = '共发表了 11 次'
        base = {'title': '完整标题', 'url': 'https://mp.weixin.qq.com/s/one', 'time': '2026年12月6日', 'published': True, 'draft_ids': ['100000006']}
        page.locator.return_value.evaluate_all.side_effect = [[base, base | {'published': False, 'url': 'https://mp.weixin.qq.com/s/reviewing'}], [base | {'url': 'https://mp.weixin.qq.com/s/two'}]]
        with patch('wechat.legacy.check_verification'):
            records = list(published_records(page, 'secret', title='完整标题'))
        self.assertEqual(len(records), 2)
        from urllib.parse import urlparse, parse_qs
        queries = [parse_qs(urlparse(call.args[0]).query) for call in page.goto.call_args_list]
        self.assertEqual([q['begin'] for q in queries], [['0'], ['10']])
        self.assertTrue(all(q['sub'] == ['search'] and q['query'] == ['完整标题'] for q in queries))
        page.reset_mock()
        page.locator.return_value.inner_text.return_value = '共发表了 0 次'
        page.locator.return_value.evaluate_all.side_effect = [[]]
        with patch('wechat.legacy.check_verification'):
            self.assertEqual(list(published_records(page, 'secret', title='未找到')), [])
        self.assertEqual(page.goto.call_count, 1)

    def test_hourly_login_check_never_generates_a_qr_or_waits_for_scan(self):
        claim = {'account': {'name': '测试公众号', 'platform_identifier': 'gh_test'},
                 'kind': 'login', 'input': {'parameters': {'check_only': True}}}
        for error in [None, RuntimeError('login_required'), RuntimeError('captcha')]:
            with self.subTest(error=error), tempfile.TemporaryDirectory() as root, patch('wechat.sync_playwright') as playwright, patch('wechat.verify', side_effect=error) as verify, patch('wechat.wait_for_login') as wait:
                directory = Path(root)
                qr, checkpoint = Mock(), Mock()
                with patch.object(legacy, 'verify_account'):
                    if error:
                        with self.assertRaisesRegex(RuntimeError, str(error)):
                            execute(claim, directory, directory / 'job', checkpoint, qr)
                    else:
                        self.assertTrue(execute(claim, directory, directory / 'job', checkpoint, qr)['logged_in'])
                verify.assert_called_once()
                wait.assert_not_called()
                qr.assert_not_called()
                checkpoint.assert_not_called()
                playwright.return_value.__enter__.return_value.chromium.launch_persistent_context.return_value.close.assert_called_once()

    def test_reconciliation_explains_missing_link_without_matching_a_title_or_published_appmsg_id(self):
        page = Mock()
        link = 'https://mp.weixin.qq.com/s/test-published-body'
        content = {'draft_id': '100000003', 'title': '标题 示例'}
        row = {'id': 'url:confirmed', 'url': link, 'title': '标题\u00a0示例', 'draft_ids': [],
               'identity_sources': [{'source': 'query:appmsg_id', 'value': '2000000004'}]}
        with tempfile.TemporaryDirectory() as directory, patch('wechat.published_records', return_value=[row]) as records:
            root = Path(directory)
            with self.assertRaisesRegex(RuntimeError, '^publication_identity_missing$'):
                publication_match(page, 'secret', content, root)
            result = json.loads((root / 'publication-diagnostic.json').read_text())
            self.assertEqual(result['outcome'], 'publication_identity_missing')
            self.assertEqual(result['matches'], 0)
            with self.assertRaisesRegex(RuntimeError, '^not_found$'):
                publication_match(page, 'secret', content, stage='precheck')
            manual = content | {'parameters': {'body_url': link}}
            self.assertEqual(publication_match(page, 'secret', manual, require_draft=False)['match_method'], 'link')
            records.return_value = [row | {'draft_ids': ['100000004']}]
            with self.assertRaisesRegex(RuntimeError, '^identity_mismatch$'):
                publication_match(page, 'secret', manual, require_draft=False)
            records.return_value = []
            with self.assertRaisesRegex(RuntimeError, '^not_found$'):
                publication_match(page, 'secret', content)
            records.return_value = [row]
            evidence = root / 'evidence.json'
            write_json(evidence, {'source': 'submission_redirect', 'body_url': 'https://mp.weixin.qq.com/s/not-listed-yet'})
            with self.assertRaisesRegex(RuntimeError, '^not_found$'):
                publication_match(page, 'secret', content, evidence_path=evidence)
            records.side_effect = RuntimeError('login_required')
            with self.assertRaisesRegex(RuntimeError, '^login_required$'):
                publication_match(page, 'secret', content)

    def test_publish_stops_before_click_or_checkpoint_if_settings_are_uncertain(self):
        page = Mock(url='https://mp.weixin.qq.com/cgi-bin/appmsg?token=test')
        checkpoint = Mock()
        with patch('wechat.publication_match', side_effect=RuntimeError('not_found')), \
             patch('wechat.legacy.open_saved_draft'), \
             patch('wechat.legacy.verify_unmarked_settings', side_effect=legacy.NeedsHuman('settings_failed')):
            with self.assertRaisesRegex(legacy.NeedsHuman, 'settings_failed'):
                publish(page, {}, {'title': '示例稿件', 'draft_id': '123'}, checkpoint, None, None)
        page.get_by_role.assert_not_called()
        checkpoint.assert_not_called()

    def test_publish_rechecks_settings_after_opening_confirmation_dialog(self):
        page = Mock(url='https://mp.weixin.qq.com/cgi-bin/appmsg?token=test')
        dialog = page.locator.return_value
        dialog.count.return_value = 0
        dialog.locator.return_value.count.return_value = 1
        dialog.locator.return_value.is_checked.return_value = False
        checkpoint = Mock()
        with patch('wechat.publication_match', side_effect=RuntimeError('not_found')), \
             patch('wechat.legacy.open_saved_draft'), patch('wechat.legacy.check_verification'), \
             patch('wechat.legacy.publish_control_state', return_value={}), \
             patch('wechat.legacy.verify_unmarked_settings', side_effect=[None, legacy.NeedsHuman('settings_failed:original_enabled')]):
            with self.assertRaisesRegex(legacy.NeedsHuman, 'settings_failed:original_enabled'):
                publish(page, {}, {'title': '示例稿件', 'draft_id': '123'}, checkpoint)
        page.get_by_role.return_value.click.assert_called_once()
        checkpoint.assert_not_called()

    def test_publication_ui_timeout_still_checks_list_without_resubmitting(self):
        page = Mock(url='https://mp.weixin.qq.com/cgi-bin/appmsg')
        dialog = page.locator.return_value
        dialog.count.return_value = 0
        dialog.locator.return_value.count.return_value = 1
        dialog.locator.return_value.is_checked.return_value = False
        page.get_by_text.return_value.count.return_value = 0
        content = {'title': '示例乙', 'draft_id': '100000002'}
        checkpoint = Mock()
        request = Mock(method='POST', url='https://mp.weixin.qq.com/cgi-bin/masssend?token=secret',
                       frame=page.main_frame, resource_type='xhr', redirected_from=None)
        payload = json.dumps({'base_resp': {'ret': 7, 'err_msg': 'secret'}, 'publish_id': 'unknown-id', 'token': 'secret'}).encode()
        request.response.return_value = Mock(status=200, body=Mock(return_value=payload))
        request.sizes.return_value = {'responseBodySize': len(payload)}

        def submit(**kwargs):
            observe = dict(call.args for call in page.on.call_args_list)['requestfinished']
            request.url = 'https://example.test/cgi-bin/masssend?token=secret'
            observe(request)
            request.response.assert_not_called()
            request.url = 'https://mp.weixin.qq.com/cgi-bin/masssend?token=secret'
            observe(request)
            request.sizes.return_value = {'responseBodySize': 32769}
            observe(request)
            request.response.return_value.body.assert_called_once()

        dialog.get_by_role.return_value.click.side_effect = submit
        with tempfile.TemporaryDirectory() as directory, patch('wechat.legacy.open_saved_draft'), patch('wechat.legacy.verify_unmarked_settings'), patch('wechat.legacy.check_verification'), patch('wechat.legacy.publish_control_state', return_value={}), patch('wechat.legacy.token_of', return_value='secret'), patch('wechat.published_records', side_effect=[[], []]) as records:
            evidence = Path(directory) / 'evidence.json'
            with self.assertRaisesRegex(RuntimeError, 'not_found'):
                publish(page, {}, content, checkpoint, Path(directory), evidence)
            self.assertEqual(records.call_count, 2)
            before = json.loads((Path(directory) / 'publication-precheck-diagnostic.json').read_text())
            after = json.loads((Path(directory) / 'publication-diagnostic.json').read_text())
            self.assertEqual(before['stage'], 'precheck')
            self.assertEqual(after['stage'], 'post_submission')
            self.assertEqual(after['ui_signal'], 'timeout')
            self.assertEqual(after['outcome'], 'not_found')
            self.assertEqual(after['async_responses'], [{'path': '/cgi-bin/masssend', 'status': 200, 'business_code': 7, 'field_types': {'publish_id': 'str'}}])
            self.assertNotIn('secret', json.dumps(after))
            self.assertNotIn('unknown-id', json.dumps(after))
            self.assertFalse(evidence.exists())
        checkpoint.assert_called_once()
        page.get_by_role.return_value.click.assert_called_once()
        dialog.get_by_role.return_value.click.assert_called_once()

    def test_submission_link_requires_a_unique_consistent_published_record(self):
        link = 'https://mp.weixin.qq.com/s/example-article-b'
        row = {'id': 'url:confirmed', 'url': link, 'draft_ids': [], 'published_date': '2026-12-05'}
        content = {'draft_id': '100000002'}
        self.assertEqual(matching_publication([row], content, submission_url=link)['match_method'], 'submission_link')
        for rows in [[row, row], [row | {'draft_ids': ['100000001']}]]:
            with self.assertRaisesRegex(RuntimeError, 'identity_mismatch'):
                matching_publication(rows, content, submission_url=link)
        with self.assertRaisesRegex(RuntimeError, 'identity_mismatch'):
            matching_publication([row], content | {'parameters': {'body_url': 'https://mp.weixin.qq.com/s/other'}}, submission_url=link)
        with self.assertRaisesRegex(RuntimeError, 'not_found'):
            matching_publication([row], content)

    def test_publication_submission_redirect_evidence_survives_read_only_retry(self):
        editor = 'https://mp.weixin.qq.com/cgi-bin/appmsg?action=edit&appmsgid=100000002&token=secret'
        link = 'https://mp.weixin.qq.com/s/example-article-b'
        page = Mock(url=editor)
        dialog = page.locator.return_value
        dialog.count.return_value = 0
        dialog.locator.return_value.count.return_value = 1
        dialog.locator.return_value.is_checked.return_value = False
        page.get_by_text.return_value.count.return_value = 0
        content = {'title': '示例乙', 'draft_id': '100000002', 'revision': 2, 'assets': {'word': {'sha256': 'a' * 64}}}
        binding = {'platform_identifier': 'gh_test'}
        row = {'id': 'url:confirmed', 'url': link, 'draft_ids': [], 'published_date': '2026-12-05'}
        checkpoint = Mock()
        with tempfile.TemporaryDirectory() as directory, patch('wechat.legacy.open_saved_draft'), patch('wechat.legacy.verify_unmarked_settings'), patch('wechat.legacy.check_verification'), patch('wechat.legacy.publish_control_state', return_value={}), patch('wechat.legacy.token_of', return_value='secret'), patch('wechat.published_records', side_effect=[[], [row], [row]]) as records:
            root = Path(directory)
            path = submission_evidence_path(root, binding, content)
            origin = Mock(method='POST', url=editor, redirected_from=None)
            request = Mock(method='GET', frame=page.main_frame, redirected_from=origin)
            request.is_navigation_request.return_value = True
            response = Mock(url=link, request=request, status=200)
            def submit(**kwargs):
                observe = page.on.call_args.args[1]
                observe(Mock(url=link, request=Mock(method='GET', frame=page.main_frame, redirected_from=None), status=200))
                self.assertFalse(path.exists())
                observe(response)
            dialog.get_by_role.return_value.click.side_effect = submit
            result = publish(page, binding, content, checkpoint, root, path)
            self.assertEqual(result['match_method'], 'submission_link')
            self.assertEqual(submission_link(path), link)
            self.assertNotIn('secret', path.read_text())
            self.assertEqual(path.stat().st_mode & 0o777, 0o600)
            self.assertEqual(json.loads((root / 'publication-diagnostic.json').read_text())['ui_signal'], 'timeout')
            self.assertEqual(publication_match(page, 'secret', content, root, evidence_path=path)['match_method'], 'submission_link')
            self.assertEqual(records.call_count, 3)
            for changed in [content | {'revision': 3}, content | {'draft_id': '100000001'}, content | {'assets': {'word': {'sha256': 'b' * 64}}}]:
                self.assertIsNone(submission_link(submission_evidence_path(root, binding, changed)))
            self.assertIsNone(submission_link(submission_evidence_path(root, {'platform_identifier': 'gh_other'}, content)))
        checkpoint.assert_called_once()
        dialog.get_by_role.return_value.click.assert_called_once()

    def test_publication_navigation_rechecks_without_clicking_again(self):
        page = Mock(url='https://mp.weixin.qq.com/cgi-bin/appmsgpublish')
        page.locator.return_value.count.return_value = 0
        with patch('wechat.legacy.check_verification', side_effect=[PlaywrightError('Execution context was destroyed, most likely because of a navigation.'), None]) as verify:
            wait_for_publication(page)
        self.assertEqual(verify.call_count, 2)
        page.get_by_role.assert_not_called()
        page.locator.return_value.get_by_role.assert_not_called()

    def test_publication_does_not_ignore_verification_or_closed_browser(self):
        for error in [PlaywrightError('Target page, context or browser has been closed'), legacy.NeedsHuman('verification required')]:
            with patch('wechat.legacy.check_verification', side_effect=error):
                with self.assertRaises(type(error)):
                    wait_for_publication(Mock())

    def test_publication_continue_click_is_not_repeated_after_navigation(self):
        page = Mock(url='https://mp.weixin.qq.com/cgi-bin/appmsg_edit')
        dialog = page.locator.return_value
        dialog.count.return_value = 1
        dialog.locator.return_value.inner_text.return_value = '未开启群发通知'
        dialog.get_by_role.return_value.click.side_effect = PlaywrightError('Execution context was destroyed, most likely because of a navigation.')
        page.wait_for_timeout.side_effect = lambda delay: setattr(page, 'url', 'https://mp.weixin.qq.com/cgi-bin/appmsgpublish')
        with patch('wechat.legacy.check_verification'), patch('wechat.legacy.publish_control_state', return_value={}):
            wait_for_publication(page)
        dialog.get_by_role.return_value.click.assert_called_once()

    def test_diagnostic_keeps_business_stack_and_omits_untrusted_error_text(self):
        try:
            raise PlaywrightError('Execution context was destroyed, token=secret Cookie: private https://example.test/?token=hidden')
        except PlaywrightError as error:
            diagnostic = failure_diagnostic(error, 'publish', 'submission_started')
        self.assertEqual(diagnostic['phase'], 'submission_started')
        self.assertEqual(diagnostic['reason'], 'navigation_context_destroyed')
        self.assertTrue(any(frame['function'] == 'test_diagnostic_keeps_business_stack_and_omits_untrusted_error_text' for frame in diagnostic['stack']))
        for secret in ['secret', 'private', 'hidden', 'https://']:
            self.assertNotIn(secret, json.dumps(diagnostic))

    def test_login_navigation_can_destroy_the_old_detection_context_without_failing(self):
        page = Mock()
        page.url = 'https://mp.weixin.qq.com/'
        page.wait_for_timeout.side_effect = lambda delay: setattr(page, 'url', 'https://mp.weixin.qq.com/cgi-bin/home?token=test')
        qr = Mock()
        with patch('wechat.legacy.check_verification', side_effect=PlaywrightError('Execution context was destroyed, most likely because of a navigation.')):
            wait_for_login(page, Path('/tmp'), qr)
        qr.assert_not_called()
        page.wait_for_timeout.assert_called_once_with(2000)

    def test_login_keeps_real_platform_and_verification_errors(self):
        for error in [PlaywrightError('net::ERR_CONNECTION_CLOSED'), legacy.NeedsHuman('verification required')]:
            page = Mock()
            page.url = 'https://mp.weixin.qq.com/'
            with patch('wechat.legacy.check_verification', side_effect=error):
                with self.assertRaises(type(error)):
                    wait_for_login(page, Path('/tmp'), Mock())

    def test_worker_recovers_from_initial_api_outage_without_logging_connection_details(self):
        with tempfile.TemporaryDirectory() as directory:
            worker = Worker({'api_url': 'http://127.0.0.1/api/v1/worker', 'token': 'test', 'runtime_dir': directory})
            worker.api = Mock(side_effect=[requests.ConnectionError('private-connection-details'), []])
            output = io.StringIO()
            with redirect_stdout(output):
                worker.cycle()
                worker.cycle()
            self.assertEqual(worker.api.call_count, 2)
            self.assertIn('api_unavailable', output.getvalue())
            self.assertNotIn('private-connection-details', output.getvalue())

    def test_local_http_requires_explicit_opt_in_and_never_accepts_public_http(self):
        config = {'api_url': 'http://example.local/api/v1/worker', 'token': 'test', 'runtime_dir': '/tmp/publisher-unit'}
        with self.assertRaises(ValueError):
            Worker(config)
        Worker(config | {'allow_local_http': True})
        with self.assertRaises(ValueError):
            Worker(config | {'allow_local_http': True, 'api_url': 'http://public.example/api/v1/worker'})

    def test_binding_checks_exact_original_id_or_wechat_alias_without_cross_matching(self):
        text = '账号名称\n测试号\n微信号\ndemoaccount3\n原始 ID\ngh_123456\n'
        verify_identifier(text, 'gh_123456')
        verify_identifier(text, 'demoaccount3')
        for wrong in ['demoaccount', 'gh_other', '测试号']:
            with self.assertRaisesRegex(RuntimeError, 'identity_mismatch'):
                verify_identifier(text, wrong)
        with self.assertRaisesRegex(RuntimeError, 'identity_mismatch'):
            verify_identifier('其他资料\ndemoaccount3\n', 'demoaccount3')

    def test_current_settings_page_labels_the_wechat_alias_as_public_account_id(self):
        text = '账号名称\n测试号\n公众号ID\ndemoaccount3\n'
        verify_identifier(text, 'demoaccount3')
        verify_identifier('公众号 ID：gh_123456\n', 'gh_123456')
        for wrong in ['demoaccount', 'other', 'gh_123456']:
            with self.assertRaisesRegex(RuntimeError, 'identity_mismatch'):
                verify_identifier(text, wrong)
        for ambiguous in [text + '公众号ID\nother\n', text + '微信号\nother\n']:
            with self.assertRaisesRegex(RuntimeError, 'identity_mismatch'):
                verify_identifier(ambiguous, 'demoaccount3')

    def test_platform_verification_and_login_are_not_reported_as_editor_timeout(self):
        self.assertEqual(failure_code(RuntimeError('needs_human NEED_HUMAN: verification required')), 'captcha')
        self.assertEqual(failure_code(RuntimeError('account_mismatch')), 'identity_mismatch')
        self.assertEqual(failure_code(RuntimeError('login_required')), 'login_required')
        self.assertEqual(failure_code(TimeoutError('editor not loaded')), 'editor_timeout')

    def test_api_base_rejects_credential_urls_untrusted_http_and_wrong_prefix(self):
        for url in ['http://public.example/api/v1/worker', 'https://token@example.com/api/v1/worker', 'https://example.com/api/v1/agent']:
            with self.assertRaises(ValueError):
                Worker({'api_url': url, 'token': 'test', 'runtime_dir': '/tmp/publisher-unit'})

    def test_download_checks_origin_redirect_length_and_sha(self):
        with tempfile.TemporaryDirectory() as directory:
            worker = Worker({'api_url': 'http://127.0.0.1:8012/api/v1/worker', 'token': 'test', 'runtime_dir': directory})
            worker.session = Mock()
            response = Mock(status_code=200)
            response.iter_content.return_value = [b'abc']
            worker.session.get.return_value.__enter__ = Mock(return_value=response)
            worker.session.get.return_value.__exit__ = Mock(return_value=False)
            asset = {'download_url': '/api/v1/worker/accounts/1/executions/1/assets/word', 'size': 3, 'sha256': hashlib.sha256(b'abc').hexdigest()}
            target = Path(directory) / 'article.docx'
            worker.download(asset, target, {'attempt': 1, 'lease_token': 'test'})
            self.assertEqual(target.read_bytes(), b'abc')
            response.status_code = 302
            with self.assertRaises(Exception):
                worker.download(asset, target, {'attempt': 1, 'lease_token': 'test'})
            self.assertFalse(target.exists())
            response.status_code = 200
            with self.assertRaises(ValueError):
                worker.download(asset | {'sha256': '0' * 64}, target, {'attempt': 1, 'lease_token': 'test'})
            with self.assertRaises(ValueError):
                worker.download(asset | {'download_url': 'https://untrusted.example/file'}, target, {'attempt': 1, 'lease_token': 'test'})

    def test_profile_lock_prevents_two_processes_using_same_account(self):
        with tempfile.TemporaryDirectory() as directory:
            with account_lock(Path(directory), 1):
                with self.assertRaises(RuntimeError):
                    with account_lock(Path(directory), 1):
                        pass
                with account_lock(Path(directory), 2):
                    pass

    def test_same_title_never_matches_without_platform_identity(self):
        rows = [{'title': '同标题', 'id': '2000000001_1', 'url': 'https://mp.weixin.qq.com/s/old', 'draft_ids': ['100']}]
        with self.assertRaisesRegex(RuntimeError, 'not_found'):
            matching_publication(rows, {'title': '同标题', 'draft_id': '101'})
        self.assertEqual(matching_publication(rows, {'draft_id': '100'})['id'], '2000000001_1')
        self.assertEqual(matching_publication(rows, {'body_url': 'https://mp.weixin.qq.com/s/old'}, require_draft=False)['id'], '2000000001_1')

    def test_manual_link_matches_only_unambiguous_consistent_identity(self):
        content = {'draft_id': '100', 'parameters': {'body_url': 'https://mp.weixin.qq.com/s/known'}}
        row = {'id': '123_1', 'url': 'https://mp.weixin.qq.com/s/known', 'draft_ids': [], 'published_date': '2026-12-05'}
        diagnostics = {}
        self.assertEqual(matching_publication([row], content, require_draft=False, diagnostic=diagnostics)['match_method'], 'link')
        self.assertEqual(diagnostics['matches'], 1)
        with self.assertRaisesRegex(RuntimeError, 'not_found'):
            matching_publication([row], content)
        for rows in [[row | {'draft_ids': ['101']}], [row, row], [row | {'url': 'https://mp.weixin.qq.com/s/other', 'draft_ids': ['100']}]]:
            with self.assertRaisesRegex(RuntimeError, 'identity_mismatch'):
                matching_publication(rows, content, require_draft=False)
        self.assertEqual(matching_publication([row | {'draft_ids': ['100']}], content)['match_method'], 'draft')

    def test_body_url_rejects_captcha_and_untrusted_sites(self):
        for url in ['https://mp.weixin.qq.com/mp/wappoc_appmsgcaptcha', 'https://mp.weixin.qq.com.evil.example/s/a', 'https://user@mp.weixin.qq.com/s/a', 'http://mp.weixin.qq.com/s/a']:
            with self.assertRaises(ValueError):
                article_url(url)
        self.assertEqual(article_id({'url': 'https://mp.weixin.qq.com/s?__biz=x&mid=2000000001&idx=1&token=secret'}), '2000000001_1')
        self.assertNotIn('token', article_url('https://mp.weixin.qq.com/s?__biz=x&mid=2000000001&idx=1&token=secret'))
        self.assertIn('sn=signature', article_url('https://mp.weixin.qq.com/s?__biz=x&mid=2000000001&idx=1&sn=signature&scene=1'))

    def test_metrics_do_not_parse_dates_percentages_or_other_article_values(self):
        values, missing = metrics_from_text('阅读人数\n0\n点赞人数\n2\n分享人数\n阅读渠道构成 30%\n收藏人数\n2026-12-01\n留言人数\n3 条\n')
        self.assertEqual(values['readers'], 0)
        self.assertEqual(values['likes'], 2)
        self.assertIsNone(values['shares'])
        self.assertIsNone(values['favorites'])
        self.assertIn('shares', missing)
        with self.assertRaises(RuntimeError):
            metrics_from_text('阅读次数\n10\n分享人数\n发表后30天\n')

    def test_live_analysis_short_labels_require_units_and_keep_unlabelled_likes_missing(self):
        values, missing = metrics_from_text('阅读\n1 人\n平均阅读时长\n4.02 分钟\n完读率\n100%\n新增关注\n0 人\n互动\n分享\n0 人\n0 人\n0 人\n留言\n0 条\n收藏\n0 人\n阅读人数\n2026/12/03')
        self.assertEqual(values['readers'], 1)
        self.assertEqual(values['shares'], 0)
        self.assertEqual(values['favorites'], 0)
        self.assertEqual(values['comments'], 0)
        self.assertIsNone(values['likes'])
        self.assertIn('likes', missing)

    def test_metrics_pending_is_not_misreported_as_wrong_account_and_never_clicks(self):
        page = Mock()
        titles = page.locator.return_value
        titles.evaluate_all.return_value = 0
        button = titles.nth.return_value.locator.return_value.locator.return_value.filter.return_value
        button.count.return_value = 1
        button.is_disabled.return_value = False
        button.get_attribute.return_value = 'weui-desktop-opr-btn_disabled'
        with self.assertRaisesRegex(RuntimeError, 'metrics_not_ready'):
            open_metrics_detail(page, 'test', {'url': 'https://mp.weixin.qq.com/s/known', 'published_date': '2026-12-04'})
        button.click.assert_not_called()
        self.assertEqual(failure_code(RuntimeError('metrics_not_ready')), 'metrics_not_ready')
        self.assertEqual(failure_code(RuntimeError('metrics_identity_missing')), 'metrics_identity_missing')

    def test_metrics_opens_only_the_matched_row_and_checks_popup_identity(self):
        page = Mock()
        titles = page.locator.return_value
        titles.evaluate_all.return_value = 2
        button = titles.nth.return_value.locator.return_value.locator.return_value.filter.return_value
        button.count.return_value = 1
        button.is_disabled.return_value = False
        button.get_attribute.return_value = ''
        detail = Mock()
        detail.url = 'https://mp.weixin.qq.com/misc/appmsganalysis?action=detailpage&msgid=2000000001_1&publish_date=2026-12-03'
        popup = MagicMock()
        popup.__enter__.return_value.value = detail
        page.expect_popup.return_value = popup
        # Playwright 的 event context 的 value 在退出后取得。
        popup.value = detail
        popup.__enter__.return_value.value = detail
        row = {'url': 'https://mp.weixin.qq.com/s/known', 'published_date': '2026-12-03', 'source_url': 'https://mp.weixin.qq.com/s/known', 'list_begin': 10}
        found, msgid = open_metrics_detail(page, 'test', row)
        self.assertEqual(msgid, '2000000001_1')
        self.assertIs(found, detail)
        titles.nth.assert_called_with(2)
        detail.url = detail.url.replace('2026-12-03', '2026-12-02')
        with self.assertRaisesRegex(RuntimeError, 'identity_mismatch'):
            open_metrics_detail(page, 'test', row)
        titles.evaluate_all.return_value = -1
        with self.assertRaisesRegex(RuntimeError, 'metrics_identity_missing'):
            open_metrics_detail(page, 'test', row)

    def test_historical_date_does_not_fabricate_midnight_time(self):
        date = publication_date('2026年12月1日', datetime(2026, 12, 4, tzinfo=SHANGHAI))
        self.assertEqual(date, {'published_date': '2026-12-01'})
        self.assertIn('published_at', publication_date('12月1日 18:13', datetime(2026, 12, 4, tzinfo=SHANGHAI)))

    def test_import_gate_stops_missing_images_and_empty_tables(self):
        self.assertTrue(style_issues({'imgs': 3, 'tables': 0}, {'imgs': 2, 'empty_tables': 5}))
        self.assertEqual(style_issues({'imgs': 0}, {'imgs': 0}), [])

    def test_receipts_are_private_and_checkpoint_not_called_for_read_operations(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'receipt.json'
            write_json(path, {'test': True})
            self.assertEqual(path.stat().st_mode & 0o777, 0o600)
            checkpoint = Mock()
            claim = {'id': 1, 'kind': 'account_metrics', 'account': {'platform_identifier': 'gh_test'}, 'input': {}}
            result = Worker.simulate(claim, checkpoint)
            checkpoint.assert_not_called()
            self.assertTrue(result['simulated'])
            claim['kind'] = 'draft'
            Worker.simulate(claim, checkpoint)
            checkpoint.assert_called_once()
            claim['kind'] = 'publish'
            claim['input'] = {'draft_id': '100', 'parameters': []}
            published = Worker.simulate(claim, Mock())
            self.assertEqual(published['draft_id'], '100')
            self.assertIn('body_url', published)


if __name__ == '__main__':
    unittest.main()
