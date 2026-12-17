<?php

namespace Tests\Feature\Business;

use App\Models\Business\Account;
use App\Models\Business\Article;
use App\Models\Business\Client;
use App\Models\Business\Execution;
use App\Models\Business\Metric;
use App\Models\Business\Notification;
use App\Models\Business\RequestRecord;
use App\Models\Permission;
use App\Models\User;
use App\Services\Business\ExecutionService;
use App\Services\Business\NotificationService;
use App\Services\Business\WorkspaceService;
use App\Support\Business\BusinessException;
use Database\Seeders\Business\BusinessSeeder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

class PublisherTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(BusinessSeeder::class);
        $this->owner = User::factory()->create();
        $this->owner->givePermissionTo(Permission::where('name', 'like', 'business.%')->get());
        $this->account = Account::create(['name' => '测试公众号', 'platform_identifier' => 'gh_test', 'defaults' => ['target' => 'draft', 'wait_minutes' => 15]]);
        $this->actingAs($this->owner, 'web');
    }

    private function path(string $suffix = ''): string
    {
        return '/api/v1/business/accounts/'.$this->account->id.$suffix;
    }

    private function headers(?string $key = null): array
    {
        return ['Accept' => 'application/json', 'Idempotency-Key' => $key ?? (string) Str::uuid()];
    }

    private function word(string $text = '实际正文内容，包含足够的文字用于预览。'): UploadedFile
    {
        $file = tempnam(sys_get_temp_dir(), 'publisher-word-');
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::OVERWRITE | ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'.htmlspecialchars($text, ENT_XML1).'</w:t></w:r></w:p></w:body></w:document>');
        $zip->setMtimeName('[Content_Types].xml', 1700000000);
        $zip->setMtimeName('word/document.xml', 1700000000);
        $zip->close();
        $bytes = file_get_contents($file);
        unlink($file);

        return UploadedFile::fake()->createWithContent('正文.docx', $bytes);
    }

    private function cover(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('封面.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
    }

    private function upload(string $title = '同标题', array $extra = [], ?string $key = null)
    {
        return $this->post($this->path('/articles'), $extra + ['title' => $title, 'word' => $this->word(), 'cover' => $this->cover()], $this->headers($key));
    }

    private function created(array $extra = []): Article
    {
        $id = $this->upload(extra: $extra)->assertCreated()->json('data.id');

        return Article::findOrFail($id);
    }

    private function token(string $kind = 'agent', ?Account $account = null): array
    {
        $a = $account ?? $this->account;
        $token = $this->owner->createToken('test-'.$kind, ['publisher:'.$kind], now()->addDays(90));
        $client = Client::create(['account_id' => $a->id, 'user_id' => $this->owner->id, 'token_id' => $token->accessToken->id, 'name' => '示例客户端', 'kind' => $kind, 'expires_at' => now()->addDays(90)]);

        return [$client, $token->plainTextToken];
    }

    private function worker(Execution $e, array $result, string $status = 'succeeded', string $phase = 'confirmed'): Execution
    {
        [$client] = $this->token('worker');
        $service = app(ExecutionService::class);
        $lease = $service->claim($this->account, $e->id, $client->token_id);
        $credentials = ['attempt' => $lease['attempt'], 'lease_token' => $lease['lease_token']];
        if ($status === 'succeeded' && in_array($e->kind, ['draft', 'publish'], true) || $phase === 'unknown') {
            $this->assertTrue($service->checkpoint($this->account, $e->id, $credentials, $client->token_id)['permitted']);
        }

        return $service->result($this->account, $e->id, $credentials + ['status' => $status, 'phase' => $phase, 'result' => ['account_identifier' => $this->account->platform_identifier] + $result, 'error_code' => $status === 'succeeded' ? 'none' : ($result['error_code'] ?? 'editor_timeout')], $client->token_id);
    }

    public function test_real_docx_preview_idempotency_and_failed_replacement_preserve_manuscript(): void
    {
        $key = (string) Str::uuid();
        $one = $this->upload(key: $key)->assertCreated()->assertJsonPath('data.state', 'waiting')->assertJsonPath('data.wait_minutes', 15);
        $id = $one->json('data.id');
        $this->upload(key: $key)->assertCreated()->assertJsonPath('data.id', $id)->assertJsonPath('meta.idempotent_replay', true);
        $this->upload('不同载荷', key: $key)->assertConflict()->assertJsonPath('code', 'idempotency_conflict');
        $before = Article::findOrFail($id)->toArray();
        $this->post($this->path('/articles/'.$id.'/manuscript'), ['expected_revision' => 1, 'word' => UploadedFile::fake()->createWithContent('坏稿.docx', 'broken')], $this->headers())->assertUnprocessable();
        $this->assertEquals($before, Article::findOrFail($id)->toArray());
        $preview = $this->getJson($this->path('/articles/'.$id.'/preview'))->assertOk()->assertJsonPath('data.revision', 1)->json('data.html');
        $this->assertStringContainsString('实际正文内容', $preview);
        $this->assertCount(1, Article::all());
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_agent_accepts_python_docx_with_images_tables_and_numbering(): void
    {
        $this->app['auth']->forgetGuards();
        [, $token] = $this->token();
        $delivery = '2026-12-05T11:45:00+08:00';
        $word = UploadedFile::fake()->createWithContent('sample.docx', file_get_contents(base_path('tests/Fixtures/Business/python-docx-article.docx')));
        $response = $this->withToken($token)->post('/api/v1/agent/accounts/'.$this->account->id.'/articles', [
            'title' => '真实 DOCX 上传回归', 'word' => $word, 'cover' => $this->cover(),
            'target' => 'publish', 'delivery_at' => $delivery,
        ], $this->headers())->assertCreated()->assertJsonPath('data.state', 'waiting')->assertJsonPath('data.target', 'publish');
        $id = $response->json('data.id');
        $article = Article::findOrFail($id);
        $this->assertSame('2026-12-05 03:45:00', $article->delivery_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(2, $article->preview['image_count']);
        $this->assertSame(9, substr_count($article->preview['html'], '<table>'));
        $this->assertStringContainsString('<ol ', $article->preview['html']);
        foreach ($article->assets as $asset) {
            Storage::disk('local')->assertExists($asset['path']);
            $this->assertSame($asset['sha256'], hash('sha256', Storage::disk('local')->get($asset['path'])));
        }
        $this->withToken($token)->getJson('/api/v1/agent/accounts/'.$this->account->id.'/articles')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->assertSame(0, Execution::count());
    }

    public function test_failed_login_clears_qr_exposes_reason_and_a_verified_retry_becomes_ready(): void
    {
        $this->account->update(['login' => ['status' => 'waiting_scan', 'qr' => ['path' => 'publisher/login/expired.png', 'expires_at' => now()->addMinutes(3)->toISOString()]]]);
        $service = app(ExecutionService::class);
        $failed = $service->enqueue($this->account, 'login');
        $this->worker($failed, ['error_code' => 'platform_unavailable'], 'failed', 'not_submitted');
        $this->getJson($this->path())->assertOk()
            ->assertJsonPath('data.login.status', 'failed')
            ->assertJsonPath('data.login.error_code', 'platform_unavailable')
            ->assertJsonPath('data.login.error', ExecutionService::ERRORS['platform_unavailable'])
            ->assertJsonPath('data.login.qr_expires_at', null);
        $next = $service->enqueue($this->account, 'login');
        $this->assertNotSame($failed->id, $next->id);
        $this->worker($next, ['logged_in' => true]);
        $this->getJson($this->path())->assertOk()
            ->assertJsonPath('data.login.status', 'ready')
            ->assertJsonMissingPath('data.login.error')
            ->assertJsonPath('data.login.qr_expires_at', null);
        $this->assertSame('attention', $failed->fresh()->status);
    }

    public function test_hourly_login_check_is_read_only_deduplicated_and_requires_an_online_ready_account(): void
    {
        $this->freezeTime();
        config(['publisher.external_execution' => true]);
        $this->account->update(['login' => ['status' => 'ready', 'checked_at' => now()->subMinutes(59)->toISOString()], 'last_worker_seen_at' => now()]);
        $service = app(ExecutionService::class);
        $service->tick();
        $this->assertSame(0, Execution::count());
        $this->travel(1)->minutes();
        $this->account->update(['last_worker_seen_at' => now()]);
        $service->tick();
        $service->tick();
        $this->assertSame(1, Execution::count());
        $check = Execution::firstOrFail();
        $this->assertSame(['check_only' => true], $check->input['parameters']);
        $this->assertSame('登录巡检', $service->operation($check)['kind_label']);
        $this->worker($check, ['logged_in' => true]);
        $this->assertSame(now()->toISOString(), $this->account->fresh()->login['checked_at']);
        $this->travel(59)->minutes();
        $this->account->update(['last_worker_seen_at' => now()]);
        $service->tick();
        $this->assertSame(1, Execution::count());
        $this->travel(1)->minutes();
        $this->account->update(['last_worker_seen_at' => now(), 'paused' => true]);
        $service->tick();
        $this->account->update(['paused' => false, 'last_worker_seen_at' => now()->subMinutes(4)]);
        $service->tick();
        $this->account->update(['last_worker_seen_at' => now()]);
        config(['publisher.external_execution' => false]);
        $service->tick();
        $this->assertSame(1, Execution::count());
        config(['publisher.external_execution' => true]);
        $service->tick();
        $this->assertSame(2, Execution::count());
    }

    public function test_login_expiry_from_any_read_task_notifies_once_and_a_verified_login_cancels_it(): void
    {
        $this->freezeTime();
        $this->account->update(['login' => ['status' => 'ready', 'checked_at' => now()->toISOString()]]);
        $service = app(ExecutionService::class);
        foreach (['history', 'article_metrics', 'account_metrics', 'login'] as $kind) {
            $e = $service->enqueue($this->account, $kind, extra: $kind === 'login' ? ['check_only' => true] : []);
            $this->worker($e, ['error_code' => 'login_required'], 'failed', 'not_submitted');
        }
        $this->assertSame('expired', $this->account->fresh()->login['status']);
        $this->assertSame(1, Notification::where('event_key', 'like', 'login:%')->count());
        $notice = Notification::firstOrFail();
        $this->assertNull($notice->article_id);
        $this->assertSame('/business/accounts?account='.$this->account->id, $notice->href);
        config(['publisher.external_execution' => true]);
        $this->travel(2)->hours();
        $this->account->update(['last_worker_seen_at' => now()]);
        $service->tick();
        $this->assertSame(4, Execution::count());
        $recovery = $service->enqueue($this->account, 'login');
        $this->worker($recovery, ['logged_in' => true]);
        $this->assertSame('ready', $this->account->fresh()->login['status']);
        $this->assertSame('cancelled', $notice->fresh()->status);
        $this->assertSame(1, Execution::where('kind', 'login')->where('status', 'attention')->count());
    }

    public function test_login_captcha_stops_hourly_probes_and_has_an_account_action_notice(): void
    {
        $this->freezeTime();
        config(['publisher.external_execution' => true]);
        $this->account->update(['login' => ['status' => 'ready', 'checked_at' => now()->subHour()->toISOString()], 'last_worker_seen_at' => now()]);
        $service = app(ExecutionService::class);
        $service->tick();
        $check = Execution::firstOrFail();
        $this->worker($check, ['error_code' => 'captcha'], 'failed', 'not_submitted');
        $this->assertSame('failed', $this->account->fresh()->login['status']);
        $this->assertStringContainsString('登录核验', $this->account->fresh()->login['error']);
        $this->travel(2)->hours();
        $this->account->update(['last_worker_seen_at' => now()]);
        $service->tick();
        $this->assertSame(1, Execution::count());
        $notice = Notification::firstOrFail();
        $this->assertSame('公众号登录需要处理', $notice->title);
        $this->assertSame('/business/accounts?account='.$this->account->id, $notice->href);
        $this->account->update(['login' => ['status' => 'ready', 'checked_at' => now()->subHour()->toISOString()]]);
        $service->tick();
        $timedOut = Execution::latest('id')->firstOrFail();
        $this->worker($timedOut, ['error_code' => 'editor_timeout'], 'failed', 'not_submitted');
        $this->assertSame('attention', $timedOut->fresh()->status);
        $this->assertSame(0, $timedOut->fresh()->retries);
    }

    public function test_check_only_login_rejects_qr_upload_even_with_valid_worker_credentials(): void
    {
        $service = app(ExecutionService::class);
        $this->account->update(['login' => ['status' => 'ready', 'checked_at' => now()->toISOString()]]);
        $check = $service->enqueue($this->account, 'login', extra: ['check_only' => true]);
        [, $token] = $this->token('worker');
        $this->app['auth']->forgetGuards();
        $path = '/api/v1/worker/accounts/'.$this->account->id.'/executions/'.$check->id;
        $lease = $this->withToken($token)->postJson($path.'/claim')->assertOk()->json('data');
        $credentials = ['attempt' => $lease['attempt'], 'lease_token' => $lease['lease_token']];
        $this->withToken($token)->post($path.'/login-qr', $credentials + ['qr' => $this->cover()], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame('ready', $this->account->fresh()->login['status']);
        $this->assertArrayNotHasKey('qr', $this->account->fresh()->login);
    }

    public function test_publication_checks_include_five_and_ten_minutes_and_stop_after_five_reads(): void
    {
        $this->freezeTime();
        $this->travelTo(now()->startOfSecond());
        $service = app(ExecutionService::class);
        $a = $this->created(['target' => 'publish', 'wait_minutes' => 0]);
        $a->update(['draft_id' => '100000006', 'state' => 'draft']);
        $service->tick();
        $publish = Execution::where('kind', 'publish')->firstOrFail();
        $started = now()->copy();
        $this->worker($publish, [], 'unknown', 'unknown');
        $check = Execution::where('kind', 'reconcile_publish')->firstOrFail();
        $this->assertSame($started->toISOString(), $check->input['parameters']['publication_submitted_at']);
        foreach ([1, 2, 3, 5, 10] as $index => $minute) {
            $this->assertTrue($check->fresh()->available_at->equalTo($started->copy()->addMinutes($minute)));
            $this->travelTo($started->copy()->addMinutes($minute));
            $this->worker($check->fresh(), ['error_code' => $index === 4 ? 'editor_timeout' : 'not_found'], 'failed', 'not_submitted');
            $this->assertSame($index + 1, $check->fresh()->checks);
            $this->assertSame($index < 4 ? 'retry' : 'attention', $check->fresh()->status);
        }
        $this->assertSame(1, Execution::where('kind', 'publish')->count());
        $this->assertSame(1, Execution::where('kind', 'reconcile_publish')->count());
    }

    public function test_publication_can_finish_on_the_ten_minute_check_with_the_original_draft_identity(): void
    {
        $this->freezeTime();
        $this->travelTo(now()->startOfSecond());
        $a = $this->created(['target' => 'publish', 'wait_minutes' => 0]);
        $a->update(['draft_id' => '100000006', 'state' => 'draft']);
        $service = app(ExecutionService::class);
        $service->tick();
        $publish = Execution::where('kind', 'publish')->firstOrFail();
        $this->worker($publish, [], 'unknown', 'unknown');
        $check = Execution::where('kind', 'reconcile_publish')->firstOrFail();
        foreach ([1, 2, 3, 5] as $minute) {
            $this->travelTo($publish->fresh()->submitted_at->copy()->addMinutes($minute));
            $this->worker($check->fresh(), ['error_code' => 'not_found'], 'failed', 'not_submitted');
        }
        $this->travelTo($publish->fresh()->submitted_at->copy()->addMinutes(10));
        $this->worker($check->fresh(), ['match_method' => 'draft', 'draft_id' => '100000006', 'article_id' => '2000000005_1', 'body_url' => 'https://mp.weixin.qq.com/s/delayed-published', 'published_at' => now()->toISOString()]);
        $this->assertSame('published', $a->fresh()->state);
        $this->assertSame('succeeded', $check->fresh()->status);
        $service->tick();
        $this->assertSame(2, Execution::count());
        $this->assertDatabaseHas('pub_notifications', ['event_key' => 'published:'.$a->id]);
    }

    public function test_retired_settings_are_rejected_and_old_values_do_not_reach_clients_or_workers(): void
    {
        $legacy = ['original' => true, 'appreciation' => true, 'author' => '示例', 'originality_category' => '示例', 'appreciation_account' => '示例'];
        foreach ($legacy as $key => $value) {
            $this->upload(extra: [$key => $value])->assertUnprocessable();
        }
        $this->upload(extra: ['original' => false])->assertUnprocessable();
        $this->postJson($this->path('/settings'), ['expected_revision' => 1, 'defaults' => ['appreciation' => false]], $this->headers())->assertUnprocessable();
        $this->assertSame(0, Article::count());

        $defaults = $this->account->defaults;
        $this->account->update(['defaults' => $defaults + $legacy]);
        $this->getJson($this->path())->assertOk()->assertJsonPath('data.defaults', $defaults);
        $article = $this->created();
        $this->assertEquals($defaults, $article->settings);
        $article->update(['settings' => $defaults + $legacy]);
        $data = $this->getJson($this->path('/articles/'.$article->id))->assertOk()->json('data');
        $this->assertSame([], array_intersect_key($data, $legacy));

        $service = app(ExecutionService::class);
        $execution = $service->enqueue($this->account, 'draft', $article);
        $this->assertArrayNotHasKey('settings', $execution->input);
        $execution->update(['input' => $execution->input + ['settings' => $legacy]]);
        [$client] = $this->token('worker');
        $claim = $service->claim($this->account, $execution->id, $client->token_id);
        $this->assertArrayNotHasKey('settings', $claim['input']);
    }

    public function test_replays_do_not_expose_retired_settings_from_old_receipts(): void
    {
        $key = (string) Str::uuid();
        $this->upload(key: $key)->assertCreated();
        $record = RequestRecord::where('request_key', $key)->sole();
        $body = $record->response;
        $body['data']['author'] = '示例';
        $body['data']['original'] = true;
        $record->update(['response' => $body]);
        $this->upload(key: $key)->assertCreated()->assertJsonPath('meta.idempotent_replay', true)
            ->assertJsonMissingPath('data.author')->assertJsonMissingPath('data.original');
        $this->upload(extra: ['original' => true], key: $key)->assertUnprocessable();
        $this->assertSame(1, Article::count());
    }

    public function test_agent_and_mcp_reject_retired_options(): void
    {
        $article = $this->created();
        [, $token] = $this->token();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/agent/accounts/'.$this->account->id.'/articles/'.$article->id.'/settings', [
            'expected_revision' => 1, 'author' => null,
        ], $this->headers())->assertUnprocessable();
        $path = '/api/v1/agent/mcp';
        $headers = ['MCP-Protocol-Version' => '2025-11-25'];
        $tools = $this->withToken($token)->postJson($path, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $headers)->assertOk()->json('result.tools');
        $this->assertCount(22, $tools);
        foreach (['original', 'appreciation', 'author', 'originality_category', 'appreciation_account'] as $field) {
            $this->assertStringNotContainsString('"'.$field.'"', json_encode($tools));
        }
        $args = ['article_id' => $article->id, 'expected_revision' => 1, 'idempotency_key' => (string) Str::uuid(), 'original' => true];
        $this->withToken($token)->postJson($path, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
            'name' => 'publisher_update_article', 'arguments' => $args,
        ]], $headers)->assertOk()->assertJsonPath('error.code', -32602);
        $this->assertSame(1, $article->fresh()->revision);
    }

    public function test_account_defaults_do_not_override_existing_article_and_reupload_reuses_record(): void
    {
        $this->travelTo(now()->startOfSecond());
        $a = $this->created(['wait_minutes' => 12]);
        $old = $a->delivery_at->toISOString();
        $this->postJson($this->path('/settings'), ['expected_revision' => 1, 'defaults' => ['wait_minutes' => 30]], $this->headers())->assertOk();
        $this->postJson($this->path('/articles/'.$a->id.'/settings'), ['expected_revision' => 1, 'title' => '局部修改'], $this->headers())->assertOk()->assertJsonPath('data.delivery_at', $old);
        $this->travel(2)->minutes();
        $this->post($this->path('/articles/'.$a->id.'/manuscript'), ['expected_revision' => 2, 'word' => $this->word('重交后的内容')], $this->headers())->assertOk()->assertJsonPath('data.wait_minutes', 12)->assertJsonPath('data.id', $a->id);
        $this->assertEquals(now()->addMinutes(12)->toISOString(), $a->fresh()->delivery_at->toISOString());
        $this->postJson($this->path('/articles/'.$a->id.'/settings'), ['expected_revision' => 1, 'title' => '过期'], $this->headers())->assertConflict()->assertJsonPath('code', 'revision_conflict');
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_backend_requires_session_and_explicit_permissions(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        $this->getJson($this->path('/articles'))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson($this->path('/articles'))->assertUnauthorized();
        [$client, $token] = $this->token();
        $this->withToken($token)->getJson('/api/v1/agent/bootstrap')->assertOk()->assertJsonPath('data.account.id', $this->account->id)->assertJsonPath('data.contract_version', 'lightweight-1');
        $this->withToken($token)->getJson($this->path('/articles'))->assertForbidden();
        $other = Account::create(['name' => '另一个号', 'platform_identifier' => 'gh_other', 'defaults' => $this->account->defaults]);
        $this->withToken($token)->getJson('/api/v1/agent/accounts/'.$other->id.'/articles')->assertForbidden()->assertJsonPath('code', 'account_scope_mismatch');
        $client->update(['revoked_at' => now()]);
        $this->withToken($token)->getJson('/api/v1/agent/bootstrap')->assertForbidden();
    }

    public function test_same_title_can_publish_independently_and_failure_does_not_block_next_article(): void
    {
        $a = $this->created(['target' => 'publish', 'wait_minutes' => 0]);
        $b = $this->created(['target' => 'publish', 'wait_minutes' => 0]);
        $service = app(ExecutionService::class);
        $service->tick();
        $first = Execution::where('article_id', $a->id)->firstOrFail();
        $this->worker($first, ['error_code' => 'editor_timeout'], 'failed', 'not_submitted');
        $this->assertEquals('retry', $first->fresh()->status);
        $second = Execution::where('article_id', $b->id)->firstOrFail();
        $this->worker($second, ['draft_id' => '10002', 'drafted_at' => now()->toISOString()]);
        $service->tick();
        $publish = Execution::where('article_id', $b->id)->where('kind', 'publish')->firstOrFail();
        $this->worker($publish, ['match_method' => 'submission_link', 'draft_id' => '10002', 'article_id' => '2000000001_1', 'body_url' => 'https://mp.weixin.qq.com/s/test-body', 'published_at' => now()->toISOString()]);
        $this->assertEquals('published', $b->fresh()->state);
        $this->assertEquals('attention', $a->fresh()->state);
    }

    public function test_manual_publish_retry_stops_at_submission_checkpoint_and_link_reconciles_date_only(): void
    {
        $a = $this->created(['target' => 'publish', 'wait_minutes' => 0]);
        $service = app(ExecutionService::class);
        $service->tick();
        $this->worker(Execution::where('article_id', $a->id)->firstOrFail(), ['draft_id' => '10005', 'drafted_at' => now()->toISOString()]);
        $service->tick();
        $publish = Execution::where('article_id', $a->id)->where('kind', 'publish')->firstOrFail();
        $this->worker($publish, ['error_code' => 'platform_unavailable'], 'failed', 'not_submitted');
        $this->postJson($this->path('/articles/'.$a->id.'/actions'), ['action' => 'retry', 'expected_revision' => $a->fresh()->revision], $this->headers())->assertOk();
        $service->tick();
        $publish = Execution::where('article_id', $a->id)->where('kind', 'publish')->latest('id')->firstOrFail();
        $this->worker($publish, ['error_code' => 'platform_unavailable'], 'unknown', 'unknown');
        $this->postJson($this->path('/articles/'.$a->id.'/actions'), ['action' => 'retry', 'expected_revision' => $a->fresh()->revision], $this->headers())->assertConflict();
        $check = Execution::where('article_id', $a->id)->where('kind', 'reconcile_publish')->firstOrFail();
        $check->update(['available_at' => now()]);
        $check = $this->worker($check, ['error_code' => 'not_found'], 'failed', 'not_submitted');
        $this->assertSame('retry', $check->status);
        $check->update(['available_at' => now()]);
        $this->worker($check, ['error_code' => 'publication_identity_missing'], 'failed', 'not_submitted');
        $this->assertSame('attention', $check->fresh()->status);
        $this->assertSame(2, $check->fresh()->checks);
        $this->assertSame('publication_identity_missing', $a->fresh()->issue['code']);
        $this->assertStringContainsString('正式正文链接', $a->fresh()->issue['message']);
        $this->postJson($this->path('/articles/'.$a->id.'/actions'), ['action' => 'retry', 'expected_revision' => $a->fresh()->revision], $this->headers())->assertConflict();
        $link = 'https://mp.weixin.qq.com/s/confirmed-body';
        $this->postJson($this->path('/articles/'.$a->id.'/actions'), ['action' => 'sync_publication', 'expected_revision' => $a->fresh()->revision, 'body_url' => $link], $this->headers())->assertAccepted();
        $check = Execution::where('article_id', $a->id)->where('kind', 'reconcile_publish')->latest('id')->firstOrFail();
        $date = now('Asia/Shanghai')->subDay()->toDateString();
        $this->worker($check, ['match_method' => 'link', 'draft_id' => null, 'article_id' => '123_1', 'body_url' => $link, 'published_date' => $date]);
        $a->refresh();
        $this->assertSame('published', $a->state);
        $this->assertSame('10005', $a->draft_id);
        $this->assertNull($a->published_at);
        $this->assertSame($date, $a->published_date);
        $this->assertSame('date', $a->time_precision);
        $service->tick();
        $this->assertSame(2, Execution::where('article_id', $a->id)->where('kind', 'publish')->count());
    }

    public function test_link_only_receipt_requires_the_explicit_requested_link(): void
    {
        $a = $this->created(['wait_minutes' => 0]);
        $service = app(ExecutionService::class);
        $service->tick();
        $this->worker(Execution::where('article_id', $a->id)->firstOrFail(), ['draft_id' => '10006', 'drafted_at' => now()->toISOString()]);
        $check = $service->enqueue($this->account, 'reconcile_publish', $a->fresh(), ['body_url' => 'https://mp.weixin.qq.com/s/requested']);
        $this->expectException(ValidationException::class);
        $this->worker($check, ['match_method' => 'link', 'article_id' => '123_1', 'body_url' => 'https://mp.weixin.qq.com/s/wrong', 'published_at' => now()->toISOString()]);
    }

    public function test_publication_confirmation_does_not_claim_soft_deleted_identity(): void
    {
        $service = app(ExecutionService::class);
        $link = 'https://mp.weixin.qq.com/s/occupied';
        $history = $service->enqueue($this->account, 'history', extra: ['from' => now()->toDateString(), 'to' => now()->toDateString()]);
        $this->worker($history, ['complete' => true, 'articles' => [['article_id' => '2000000002_1', 'title' => '旧文章', 'body_url' => $link, 'published_date' => now('Asia/Shanghai')->toDateString()]]]);
        $deleted = Article::firstOrFail();
        $deleted->delete();
        $article = $this->created(['wait_minutes' => 0]);
        $service->tick();
        $this->worker(Execution::where('article_id', $article->id)->firstOrFail(), ['draft_id' => '100000001', 'drafted_at' => now()->toISOString()]);
        $check = $service->enqueue($this->account, 'reconcile_publish', $article->fresh(), ['body_url' => $link]);
        try {
            $this->worker($check, ['match_method' => 'link', 'article_id' => '2000000002_1', 'body_url' => $link, 'published_at' => now()->toISOString()]);
            $this->fail('不能认领软删除文章的平台身份。');
        } catch (BusinessException $error) {
            $this->assertSame('平台结果已属于其他文章，不能重复登记。', $error->getMessage());
        }
        $this->assertSoftDeleted('pub_articles', ['id' => $deleted->id]);
        $this->assertNull($article->fresh()->platform_article_id);
    }

    public function test_deliver_queues_immediately_and_duplicate_requests_never_restart_delivery(): void
    {
        $a = $this->created();
        $path = $this->path('/articles/'.$a->id.'/actions');
        $key = (string) Str::uuid();
        $input = ['expected_revision' => $a->revision, 'action' => 'deliver'];
        $response = $this->postJson($path, $input, $this->headers($key))->assertAccepted()
            ->assertJsonPath('data.article.state', 'running')->assertJsonPath('data.article.execution.status', 'queued')
            ->assertJsonPath('data.operation.kind', 'draft')->assertJsonPath('data.operation.status', 'queued');
        $this->assertNotContains('deliver', $response->json('data.article.allowed_actions'));
        $time = $a->fresh()->delivery_at->toISOString();
        $this->postJson($path, $input, $this->headers($key))->assertAccepted()->assertJsonPath('meta.idempotent_replay', true);
        $this->postJson($path, ['expected_revision' => $a->revision, 'action' => 'deliver'], $this->headers())->assertConflict();
        $this->assertSame(1, Execution::where('article_id', $a->id)->count());
        $this->assertSame(0, app(ExecutionService::class)->tick()['queued']);
        $this->assertSame($time, $a->fresh()->delivery_at->toISOString());
    }

    public function test_import_failures_report_the_actual_stage_without_claiming_missing_images(): void
    {
        foreach (['document_import_failed', 'cover_select_failed', 'import_images_missing', 'import_empty_tables'] as $code) {
            $a = $this->created(['wait_minutes' => 0]);
            app(ExecutionService::class)->tick();
            $e = Execution::where('article_id', $a->id)->where('kind', 'draft')->firstOrFail();
            $this->worker($e, ['error_code' => $code], 'failed', 'not_submitted');
            $a->refresh();
            $a->update(['issue' => array_replace($a->issue, ['retryable' => false])]);
            $this->getJson($this->path('/articles/'.$a->id))->assertOk()
                ->assertJsonPath('data.state', 'attention')->assertJsonPath('data.issue.code', $code)
                ->assertJsonPath('data.issue.message', ExecutionService::ERRORS[$code])
                ->assertJsonPath('data.issue.retryable', true)
                ->assertJsonPath('data.platform.draft_id', null)->assertJsonPath('data.execution.phase', 'not_submitted');
            $this->postJson($this->path('/articles/'.$a->id.'/actions'), ['action' => 'retry', 'expected_revision' => $a->revision], $this->headers())->assertOk();
            $this->assertSame('cancelled', $e->fresh()->status);
            $this->assertSame('waiting', $a->fresh()->state);
            app(ExecutionService::class)->tick();
            $this->assertSame(2, Execution::where('article_id', $a->id)->where('kind', 'draft')->count());
            $this->worker(Execution::where('article_id', $a->id)->latest('id')->firstOrFail(), ['draft_id' => (string) (10000 + $a->id), 'drafted_at' => now()->toISOString()]);
        }
    }

    public function test_submitted_unknown_cannot_retry_and_deleted_article_stays_hidden_after_late_result(): void
    {
        $a = $this->created(['wait_minutes' => 0]);
        $service = app(ExecutionService::class);
        $service->tick();
        $e = Execution::where('article_id', $a->id)->firstOrFail();
        $this->worker($e, [], 'unknown', 'unknown');
        $this->postJson($this->path('/articles/'.$a->id.'/actions'), ['expected_revision' => 1, 'action' => 'retry'], $this->headers())->assertConflict();
        $this->deleteJson($this->path('/articles/'.$a->id), ['expected_revision' => 1], $this->headers())->assertOk()->assertJsonPath('data.platform_cleanup_required', true);
        $reconcile = Execution::where('article_id', $a->id)->where('kind', 'reconcile_draft')->firstOrFail();
        $reconcile->update(['available_at' => now()]);
        $this->worker($reconcile, ['draft_id' => '10003', 'drafted_at' => now()->toISOString()]);
        $this->assertSoftDeleted('pub_articles', ['id' => $a->id]);
        $this->getJson($this->path('/articles/'.$a->id))->assertNotFound();
        $this->assertEquals('10003', Article::withTrashed()->find($a->id)->draft_id);
        $this->assertSame(0, Execution::where('article_id', $a->id)->where('kind', 'publish')->count());
    }

    private function importReviewLease(Article $a): array
    {
        $service = app(ExecutionService::class);
        $service->tick();
        $execution = Execution::where('article_id', $a->id)->where('kind', 'draft')->firstOrFail();
        [, $token] = $this->token('worker');
        $path = '/api/v1/worker/accounts/'.$this->account->id.'/executions/'.$execution->id;
        $this->app['auth']->forgetGuards();
        $lease = $this->withToken($token)->postJson($path.'/claim')->assertOk()->json('data');
        $credentials = ['attempt' => $lease['attempt'], 'lease_token' => $lease['lease_token']];
        $difference = ['paragraph' => 3, 'source_chars' => 100, 'editor_chars' => 84, 'paragraph_chars' => 18, 'matched_through' => 60];
        $this->postJson($path.'/checkpoint', $credentials + ['import_review' => []])->assertUnprocessable();
        $this->postJson($path.'/checkpoint', $credentials + ['import_review' => $difference])->assertOk()->assertJsonPath('data.permitted', true);
        $this->postJson($path.'/checkpoint', $credentials)->assertOk()->assertJsonPath('data.permitted', false);

        return [$path, $credentials];
    }

    private function restorePublisherSession(?User $user = null): void
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->actingAs($user ?? $this->owner, 'web');
    }

    public function test_import_review_blocks_both_targets_and_only_human_can_schedule_existing_draft(): void
    {
        $service = app(ExecutionService::class);
        foreach (['draft', 'publish'] as $target) {
            $a = $this->created(['wait_minutes' => 0, 'target' => $target]);
            $draftId = (string) (10000 + $a->id);
            [$workerPath, $credentials] = $this->importReviewLease($a);
            $receipt = $credentials + ['phase' => 'confirmed', 'result' => ['draft_id' => $draftId, 'drafted_at' => now()->toISOString(), 'account_identifier' => $this->account->platform_identifier]];
            $this->postJson($workerPath.'/result', $receipt + ['status' => 'succeeded'])->assertUnprocessable();
            $receipt['status'] = 'needs_review';
            $this->postJson($workerPath.'/result', $receipt)->assertOk()->assertJsonPath('data.status', 'attention')->assertJsonPath('data.phase', 'confirmed');
            $this->postJson($workerPath.'/result', $receipt)->assertOk();
            $this->postJson($workerPath.'/result', array_replace($receipt, ['result' => array_replace($receipt['result'], ['draft_id' => '10009'])]))->assertConflict();
            $this->restorePublisherSession();
            $notice = Notification::where('article_id', $a->id)->where('event_key', 'like', '%:import_review_required')->sole();
            $this->assertStringContainsString('第 3 个非空段落', $notice->text);
            $this->assertStringContainsString('公众号草稿箱', $notice->text);
            $this->assertSame('/business/articles/'.$a->id.'?account='.$this->account->id, $notice->href);
            $this->assertDatabaseMissing('pub_notifications', ['event_key' => 'draft:'.$a->id]);
            $path = $this->path('/articles/'.$a->id);
            $this->getJson($path)->assertOk()->assertJsonPath('data.state_label', '待人工确认')->assertJsonPath('data.platform.draft_id', $draftId)->assertJsonPath('data.allowed_actions', ['delete', 'confirm_import']);
            $this->assertSame(['queued' => 0], $service->tick());
            foreach (['publish', 'retry', 'sync_publication'] as $action) {
                $this->postJson($path.'/actions', ['action' => $action, 'expected_revision' => 1], $this->headers())->assertConflict();
            }
            if ($target === 'draft') {
                continue;
            }

            $input = ['action' => 'confirm_import', 'draft_id' => $draftId, 'expected_revision' => 1, 'delivery_at' => now()->addMinutes(2)->toISOString()];
            $this->postJson($path.'/actions', $input, $this->headers())->assertOk();
            $this->assertDatabaseHas('pub_article_events', ['article_id' => $a->id, 'source' => 'user:'.$this->owner->id, 'message' => '已人工确认正文差异，安排发表已有草稿。']);
            $this->assertSame('cancelled', $notice->fresh()->status);
            $this->assertSame(['queued' => 0], $service->tick());
            $this->travel(3)->minutes();
            $this->assertSame(['queued' => 1], $service->tick());
            $publish = Execution::where('article_id', $a->id)->where('kind', 'publish')->sole();
            $this->assertSame($draftId, $publish->input['draft_id']);
            $this->assertSame(1, Execution::where('article_id', $a->id)->where('kind', 'draft')->count());
        }
    }

    public function test_import_review_unknown_save_recovers_read_only_and_confirm_requires_permission_and_revision(): void
    {
        $a = $this->created(['wait_minutes' => 0, 'target' => 'publish']);
        [$workerPath, $credentials] = $this->importReviewLease($a);
        $this->postJson($workerPath.'/result', $credentials + ['status' => 'unknown', 'phase' => 'unknown', 'result' => ['account_identifier' => $this->account->platform_identifier, 'unverified_draft_id' => '10003']])->assertOk()->assertJsonPath('data.error_code', 'result_unknown');
        $this->restorePublisherSession();
        $this->assertNull($a->fresh()->draft_id);
        $check = Execution::where('article_id', $a->id)->where('kind', 'reconcile_draft')->sole();
        $this->assertSame('10003', $check->input['parameters']['unverified_draft_id']);
        $check->update(['available_at' => now()]);
        $this->worker($check, ['draft_id' => '10003', 'drafted_at' => now()->toISOString()]);

        $path = $this->path('/articles/'.$a->id.'/actions');
        $input = ['action' => 'confirm_import', 'draft_id' => '10003', 'expected_revision' => 1];
        $this->app['auth']->forgetGuards();
        $this->postJson($path, $input, $this->headers())->assertUnauthorized();
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('business.article.view');
        $this->restorePublisherSession($viewer);
        $this->postJson($path, $input, $this->headers())->assertForbidden();
        $this->restorePublisherSession();
        $other = Account::create(['name' => '其他号', 'platform_identifier' => 'gh_other', 'defaults' => $this->account->defaults]);
        $this->postJson('/api/v1/business/accounts/'.$other->id.'/articles/'.$a->id.'/actions', $input, $this->headers())->assertNotFound();
        $this->postJson($path, array_replace($input, ['expected_revision' => 0]), $this->headers())->assertUnprocessable();
        $this->postJson($path, array_replace($input, ['expected_revision' => 2]), $this->headers())->assertConflict()->assertJsonPath('code', 'revision_conflict');
        $this->postJson($path, array_replace($input, ['draft_id' => '999']), $this->headers())->assertConflict();
        $this->account->update(['paused' => true]);
        $this->postJson($path, $input, $this->headers())->assertConflict();
        $this->account->update(['paused' => false]);
        $this->assertSame(['queued' => 0], app(ExecutionService::class)->tick());

        [, $token] = $this->token();
        $this->app['auth']->forgetGuards();
        $agentPath = str_replace('/business/', '/agent/', $path);
        $this->withToken($token)->postJson($agentPath, $input, $this->headers())->assertForbidden();
        $this->postJson($agentPath, ['action' => 'publish', 'expected_revision' => 1], $this->headers())->assertConflict();
        $mcp = '/api/v1/agent/mcp';
        $args = ['article_id' => $a->id, 'expected_revision' => 1, 'idempotency_key' => (string) Str::uuid()];
        foreach (['publish', 'retry', 'confirm_import'] as $action) {
            $response = $this->postJson($mcp, ['jsonrpc' => '2.0', 'id' => 8, 'method' => 'tools/call', 'params' => ['name' => 'publisher_article_action', 'arguments' => $args + ['action' => $action]]], ['MCP-Protocol-Version' => '2025-11-25'])->assertOk();
            if ($action === 'confirm_import') {
                $response->assertJsonPath('error.code', -32602);
            } else {
                $response->assertJsonPath('result.isError', true)->assertJsonPath('result.structuredContent.code', 'action_not_allowed');
            }
        }
        $this->restorePublisherSession();
        $headers = $this->headers();
        $this->postJson($path, $input, $headers)->assertAccepted()->assertJsonPath('data.operation.kind', 'publish');
        $this->postJson($path, $input, $headers)->assertAccepted()->assertJsonPath('meta.idempotent_replay', true);
        $this->postJson($path, array_replace($input, ['draft_id' => '999']), $headers)->assertConflict()->assertJsonPath('code', 'idempotency_conflict');
        $this->assertSame(1, Execution::where('article_id', $a->id)->where('kind', 'publish')->count());
    }

    public function test_unstarted_deletion_cleans_files_and_replay_never_restores_article(): void
    {
        $key = (string) Str::uuid();
        $id = $this->upload(key: $key)->assertCreated()->json('data.id');
        $this->deleteJson($this->path('/articles/'.$id), ['expected_revision' => 1], $this->headers())->assertOk()->assertJsonPath('data.platform_cleanup_required', false);
        $this->upload(key: $key)->assertConflict()->assertJsonPath('code', 'article_deleted');
        $this->assertNull(Article::withTrashed()->find($id)->assets);
        // RefreshDatabase 的外层事务在测试结束才回滚，afterCommit 清理另由 HTTP 集成场景覆盖。
    }

    public function test_metrics_are_explicit_identity_checked_and_do_not_change_article_state(): void
    {
        $a = $this->created();
        $url = 'https://mp.weixin.qq.com/s/identity-A';
        $a->update(['state' => 'published', 'platform_article_id' => '2000000001_1', 'body_url' => $url, 'publication_key' => app(ExecutionService::class)->publicationKey($url), 'published_at' => now()]);
        $this->getJson($this->path('/articles/'.$a->id.'/metrics'))->assertOk()->assertJsonPath('data.latest', null);
        $this->assertSame(0, Execution::count());
        $e = app(ExecutionService::class)->enqueue($this->account, 'article_metrics', $a);
        $this->worker($e, ['article_id' => $a->platform_article_id, 'body_url' => $url, 'collected_at' => now()->toISOString(), 'values' => ['readers' => 0, 'likes' => 2], 'missing' => ['shares' => '后台未返回'], 'period_label' => '累计', 'source' => 'wechat_backend']);
        $this->assertSame(0, Metric::firstOrFail()->data['values']['readers']);
        $this->assertNull(Metric::firstOrFail()->data['values']['shares']);
        $this->assertEquals('published', $a->fresh()->state);
        $next = app(ExecutionService::class)->enqueue($this->account, 'article_metrics', $a);
        $this->worker($next, ['error_code' => 'platform_unavailable'], 'failed', 'not_submitted');
        $this->getJson($this->path('/articles/'.$a->id.'/metrics'))->assertOk()->assertJsonPath('data.latest.data.values.likes', 2);
        $this->assertEquals('published', $a->fresh()->state);
    }

    public function test_preview_notification_failure_is_bounded_and_never_prevents_delivery(): void
    {
        $a = $this->created();
        $n = Notification::where('article_id', $a->id)->firstOrFail();
        config(['publisher.external_execution' => true, 'publisher.dingtalk_webhook' => 'https://oapi.dingtalk.com/robot/send?access_token=test', 'publisher.dingtalk_secret' => 'test-only']);
        Http::fake(['*' => Http::response(['errcode' => 1])]);
        for ($i = 0; $i < 5; $i++) {
            app(NotificationService::class)->sendPending();
            $this->travel(1)->minutes();
        }
        $this->assertEquals(3, $n->fresh()->attempts);
        $this->assertEquals('waiting', $a->fresh()->state);
        $a->update(['delivery_at' => now()]);
        app(ExecutionService::class)->tick();
        $this->assertEquals('running', $a->fresh()->state);
    }

    public function test_account_pause_accepts_new_manuscripts_and_resume_keeps_individual_pause(): void
    {
        $this->account->update(['paused' => true]);
        $a = $this->created(['wait_minutes' => 0]);
        $this->postJson($this->path('/articles/'.$a->id.'/actions'), ['expected_revision' => 1, 'action' => 'pause'], $this->headers())->assertOk();
        $this->account->update(['paused' => false]);
        app(ExecutionService::class)->tick();
        $this->assertSame(0, Execution::count());
        $this->assertTrue($a->fresh()->paused);
    }

    public function test_agent_can_follow_documents_submit_and_maintain_experience_without_internal_tasks(): void
    {
        [, $token] = $this->token();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/agent/documents')->assertOk()->assertJsonCount(3, 'data.documents');
        foreach (['rules', 'integration', 'architecture'] as $doc) {
            $this->withToken($token)->getJson('/api/v1/agent/documents/'.$doc)->assertOk()->assertJsonStructure(['data' => ['content', 'version', 'rules_version']]);
        }
        $this->withToken($token)->post('/api/v1/agent/accounts/'.$this->account->id.'/articles', ['title' => '模拟接入成稿', 'word' => $this->word(), 'cover' => $this->cover()], $this->headers())->assertCreated()->assertJsonPath('data.source', 'ai');
        $this->withToken($token)->putJson('/api/v1/agent/experience', ['expected_revision' => 1, 'content' => '先读取真实绑定账号，再交稿。'], $this->headers())->assertOk()->assertJsonPath('data.revision', 2);
        $this->withToken($token)->getJson('/api/v1/agent/accounts/'.$this->account->id.'/context')->assertOk()->assertJsonCount(1, 'data.articles');
        $this->withToken($token)->postJson('/api/v1/agent/accounts/'.$this->account->id.'/settings', ['expected_revision' => 1, 'platform_identifier' => 'gh_hijack'], $this->headers())->assertOk();
        $this->assertEquals('gh_test', $this->account->fresh()->platform_identifier);
        $this->withToken($token)->getJson('/api/v1/agent/accounts/'.$this->account->id.'/clients')->assertNotFound();
    }

    public function test_mcp_both_protocols_route_tools_to_same_authenticated_services(): void
    {
        [, $token] = $this->token();
        $this->app['auth']->forgetGuards();
        $path = '/api/v1/agent/mcp';
        $this->withToken($token)->postJson($path, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => [], 'clientInfo' => ['name' => 'Codex', 'version' => 'test']]])->assertOk()->assertJsonPath('result.protocolVersion', '2025-11-25');
        $this->withToken($token)->postJson($path, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['MCP-Protocol-Version' => '2025-11-25'])->assertAccepted();
        $meta = ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => (object) []]];
        $headers = ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list'];
        $this->withToken($token)->postJson($path, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => $meta], $headers)->assertOk()->assertJsonPath('result.resultType', 'complete')->assertJsonCount(22, 'result.tools');
        $headers['Mcp-Method'] = 'tools/call';
        $headers['Mcp-Name'] = 'publisher_bootstrap';
        $this->withToken($token)->postJson($path, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => $meta + ['name' => 'publisher_bootstrap', 'arguments' => (object) []]], $headers)->assertOk()->assertJsonPath('result.structuredContent.data.account.id', $this->account->id)->assertJsonPath('result.isError', false);
        $headers['Mcp-Name'] = 'publisher_submit_article';
        $word = $this->word();
        $cover = $this->cover();
        $arguments = ['title' => 'MCP 成稿', 'idempotency_key' => (string) Str::uuid(), 'word' => ['name' => '正文.docx', 'content_base64' => base64_encode(file_get_contents($word->getRealPath()))], 'cover' => ['name' => '封面.png', 'content_base64' => base64_encode(file_get_contents($cover->getRealPath()))]];
        $response = $this->withToken($token)->postJson($path, ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => $meta + ['name' => 'publisher_submit_article', 'arguments' => $arguments]], $headers)->assertOk()->assertJsonPath('result.isError', false);
        $id = $response->json('result.structuredContent.data.id');
        $this->assertNotNull($id);
        $this->withToken($token)->postJson($path, ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => $meta + ['name' => 'publisher_submit_article', 'arguments' => $arguments]], $headers)->assertOk()->assertJsonPath('result.structuredContent.data.id', $id)->assertJsonPath('result.structuredContent.meta.idempotent_replay', true);
        $headers['Mcp-Name'] = 'wrong';
        $this->withToken($token)->postJson($path, ['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => $meta + ['name' => 'publisher_bootstrap']], $headers)->assertStatus(400)->assertJsonPath('error.code', -32020);
        $this->withToken($token)->postJson($path, ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/list', 'params' => $meta], ['Origin' => 'https://untrusted.example'])->assertForbidden();
        $this->withToken($token)->getJson($path)->assertStatus(405);
    }

    public function test_string_database_token_ids_preserve_worker_lease_checks(): void
    {
        $service = app(ExecutionService::class);
        $execution = $service->enqueue($this->account, 'login');
        [$client] = $this->token('worker');
        $tokenId = (int) $client->token_id;
        $claim = $service->claim($this->account, $execution->id, $tokenId);
        $credentials = ['attempt' => $claim['attempt'], 'lease_token' => $claim['lease_token']];
        $pdo = DB::connection()->getPdo();
        $previous = $pdo->getAttribute(\PDO::ATTR_STRINGIFY_FETCHES);
        $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);
        try {
            $loaded = $execution->fresh();
            $this->assertIsString($loaded->getRawOriginal('worker_token_id'));
            $this->assertSame($tokenId, $loaded->worker_token_id);
            $this->assertSame($execution->id, $service->leased($this->account, $execution->id, $credentials, $tokenId)->id);
            foreach ([
                [$credentials, $tokenId + 1],
                [array_replace($credentials, ['attempt' => $claim['attempt'] + 1]), $tokenId],
                [array_replace($credentials, ['lease_token' => 'incorrect-lease']), $tokenId],
            ] as [$input, $caller]) {
                try {
                    $service->leased($this->account, $execution->id, $input, $caller);
                    $this->fail('错误执行凭条必须被拒绝。');
                } catch (BusinessException $e) {
                    $this->assertSame('action_not_allowed', $e->businessCode);
                }
            }
            $execution->update(['lease_expires_at' => now()->subSecond()]);
            try {
                $service->checkpoint($this->account, $execution->id, $credentials, $tokenId);
                $this->fail('过期租约必须被拒绝。');
            } catch (BusinessException $e) {
                $this->assertSame('action_not_allowed', $e->businessCode);
            }
        } finally {
            $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, $previous);
        }
    }

    public function test_worker_http_cannot_read_content_or_cross_account_and_checkpoint_is_one_time(): void
    {
        $a = $this->created(['wait_minutes' => 0]);
        app(ExecutionService::class)->tick();
        $e = Execution::where('article_id', $a->id)->firstOrFail();
        [, $token] = $this->token('worker');
        $this->app['auth']->forgetGuards();
        $prefix = '/api/v1/worker/accounts/'.$this->account->id;
        $this->withToken($token)->getJson('/api/v1/agent/bootstrap')->assertForbidden();
        $lease = $this->withToken($token)->postJson($prefix.'/executions/'.$e->id.'/claim')->assertOk()->json('data');
        $this->assertArrayNotHasKey('path', $lease['input']['assets']['word']);
        $credentials = ['attempt' => $lease['attempt'], 'lease_token' => $lease['lease_token']];
        $this->withToken($token)->postJson($prefix.'/executions/'.$e->id.'/checkpoint', $credentials)->assertOk()->assertJsonPath('data.permitted', true);
        $this->withToken($token)->postJson($prefix.'/executions/'.$e->id.'/checkpoint', $credentials)->assertOk()->assertJsonPath('data.permitted', false);
        $this->withToken($token)->postJson($prefix.'/executions/'.$e->id.'/result', $credentials + ['status' => 'failed', 'phase' => 'not_submitted', 'error_code' => 'editor_timeout'])->assertConflict()->assertJsonPath('code', 'submission_unknown');
        $this->withToken($token)->postJson($prefix.'/executions/'.$e->id.'/result', $credentials + ['status' => 'unknown', 'phase' => 'unknown'])->assertOk();
    }

    public function test_history_sync_preserves_date_precision_and_never_restores_deleted_platform_identity(): void
    {
        $service = app(ExecutionService::class);
        $e = $service->enqueue($this->account, 'history', extra: ['from' => '2026-12-01', 'to' => '2026-12-01']);
        $row = ['article_id' => '2000000001_1', 'title' => '旧文章', 'body_url' => 'https://mp.weixin.qq.com/s/old-publication', 'published_date' => '2026-12-01'];
        $this->worker($e, ['complete' => true, 'articles' => [$row]]);
        $a = Article::firstOrFail();
        $this->assertNull($a->published_at);
        $this->assertNull($a->started_at);
        $this->assertEquals('date', $a->time_precision);
        $a->delete();
        $e2 = $service->enqueue($this->account, 'history', extra: ['from' => '2026-12-01', 'to' => '2026-12-01']);
        $this->worker($e2, ['complete' => true, 'articles' => [$row]]);
        $this->assertEquals(0, Article::count());
        $this->assertEquals(1, Article::withTrashed()->count());
    }

    public function test_article_list_sorts_by_publication_not_import_order_with_stable_pages(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 4)->setTime(12, 0));
        $make = fn (array $values) => Article::create($values + [
            'account_id' => $this->account->id, 'actor' => 'system:history', 'source' => 'history',
            'title' => '排序测试', 'settings' => $this->account->defaults, 'state' => 'published',
        ]);
        // 新到旧导入；12 月 3 日凌晨的 UTC 时间仍在 12 月 2 日。
        $newest = $make(['published_at' => '2026-12-04 04:01:00']);
        $midnight = $make(['published_at' => '2026-12-02 16:01:00', 'published_date' => '2026-12-03']);
        $dayOnly = $make(['published_date' => '2026-12-03', 'time_precision' => 'date']);
        $older = $make(['published_at' => '2026-12-02 15:59:00', 'published_date' => '2026-12-02']);
        $oldest = $make(['published_date' => '2026-11-28', 'time_precision' => 'date']);
        $sameDay = $make(['published_date' => '2026-11-28', 'time_precision' => 'date']);
        $waiting = $make(['source' => 'ai', 'state' => 'waiting']);
        $other = Account::create(['name' => '其他账号', 'platform_identifier' => 'gh_sort_other', 'defaults' => $this->account->defaults]);
        $make(['account_id' => $other->id, 'published_at' => '2026-12-05 00:00:00']);
        $deleted = $make(['published_at' => '2026-12-06 00:00:00']);
        $deleted->delete();

        $expected = [$waiting->id, $newest->id, $midnight->id, $dayOnly->id, $older->id, $sameDay->id, $oldest->id];
        $this->assertSame($expected, $this->getJson($this->path('/articles'))->assertOk()->json('data.*.id'));
        $pageIds = [];
        for ($page = 1; $page <= 4; $page++) {
            $response = $this->getJson($this->path('/articles?per_page=2&page='.$page))->assertOk()->assertJsonPath('meta.pagination.total', 7);
            array_push($pageIds, ...$response->json('data.*.id'));
        }
        $this->assertSame($expected, $pageIds);
        $this->assertSame(array_slice($expected, 1), $this->getJson($this->path('/articles?state=published'))->assertOk()->json('data.*.id'));
        $this->getJson($this->path('/articles/'.$dayOnly->id))->assertOk()
            ->assertJsonPath('data.published_at', null)->assertJsonPath('data.published_date', '2026-12-03');

        [, $token] = $this->token();
        $this->app['auth']->forgetGuards();
        $this->assertSame($expected, $this->withToken($token)->getJson('/api/v1/agent/accounts/'.$this->account->id.'/articles')->assertOk()->json('data.*.id'));
    }

    public function test_large_previews_do_not_enter_article_list_or_delivery_sort(): void
    {
        $preview = ['html' => str_repeat('x', 1536 * 1024), 'image_count' => 2];
        $published = $this->created();
        $published->update(['preview' => $preview, 'state' => 'published', 'published_at' => now()->subDay()]);
        $waiting = $this->created();
        $waiting->update(['preview' => $preview, 'delivery_at' => now()->subMinute()]);
        $originalBuffer = (int) DB::selectOne('SELECT @@session.sort_buffer_size AS size')->size;
        DB::statement('SET SESSION sort_buffer_size = 262144');
        try {
            $this->assertSame([$waiting->id, $published->id], $this->getJson($this->path('/articles?per_page=30'))->assertOk()->json('data.*.id'));
            $this->getJson($this->path('/articles/'.$waiting->id))->assertOk()->assertJsonPath('data.hints.0.article_id', $published->id);
            $this->assertSame($preview['html'], $this->getJson($this->path('/articles/'.$waiting->id.'/preview'))->assertOk()->json('data.html'));
            $this->assertSame(1, app(ExecutionService::class)->tick()['queued']);
            $this->assertSame('running', $waiting->fresh()->state);
            $this->assertSame($preview, $waiting->fresh()->preview);
        } finally {
            DB::statement('SET SESSION sort_buffer_size = '.$originalBuffer);
        }
    }

    public function test_onboarding_discovers_one_short_required_document_and_light_context(): void
    {
        [, $token] = $this->token();
        $this->app['auth']->forgetGuards();
        $response = $this->withToken($token)->getJson('/api/v1/agent/bootstrap')->assertOk();
        $docs = $response->json('data.document_catalog');
        $this->assertSame(['rules'], array_values(array_column(array_filter($docs, fn ($d) => $d['required']), 'id')));
        $rules = $this->withToken($token)->getJson('/api/v1/agent/documents/rules')->assertOk();
        $this->assertLessThan(5100, mb_strlen($rules->json('data.content')));
        $this->assertSame(hash('sha256', $docs[0]['version']), $response->json('data.required_version'));
        $this->assertArrayHasKey('worker', $response->json('data.platform'));
        $response->assertJsonPath('data.capabilities.0.allowed', true)->assertJsonPath('data.capabilities.0.method', 'POST');
        $section = $this->withToken($token)->getJson('/api/v1/agent/documents/integration?section='.urlencode('交付与后续操作的实际调用'))->assertOk();
        $this->assertStringContainsString('publisher_collect', $section->json('data.content'));
        $this->assertStringNotContainsString('模板：AI 交接', $section->json('data.content'));
        $this->withToken($token)->getJson('/api/v1/agent/documents/integration?outline=1')->assertOk()->assertJsonPath('data.content', '');
        $experience = app(WorkspaceService::class)->experience();
        $experience->update(['content' => str_repeat('经验文字', 2000)]);
        $this->withToken($token)->getJson('/api/v1/agent/experience?summary=1')->assertOk()->assertJsonPath('data.content', '')->assertJsonPath('data.characters', 8000);
        $part = $this->withToken($token)->getJson('/api/v1/agent/experience?offset=0&limit=300')->assertOk();
        $this->assertSame(300, mb_strlen($part->json('data.content')));
        for ($n = 0; $n < 7; $n++) {
            Article::create(['account_id' => $this->account->id, 'title' => '摘要'.$n, 'actor' => 'user:1', 'source' => 'manual', 'settings' => $this->account->defaults, 'preview' => ['html' => '不应出现在首次上下文']]);
        }
        $context = $this->withToken($token)->getJson('/api/v1/agent/accounts/'.$this->account->id.'/context')->assertOk()->assertJsonCount(5, 'data.articles')->assertJsonPath('data.has_more.articles', true);
        $context->assertJsonMissingPath('data.articles.0.events')->assertJsonMissingPath('data.articles.0.preview');
    }

    public function test_execution_list_is_paginated_scoped_and_does_not_expose_private_claims(): void
    {
        $a = $this->created();
        $service = app(ExecutionService::class);
        $e = $service->enqueue($this->account, 'article_metrics', $a);
        $e->update(['status' => 'attention', 'error_code' => 'metrics_not_ready', 'error' => ExecutionService::ERRORS['metrics_not_ready'], 'lease_hash' => 'private-lease', 'result' => ['_receipt' => 'private-receipt']]);
        $service->enqueue($this->account, 'account_metrics');
        $path = $this->path('/operations?kind=article_metrics&status=attention');
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $e->id)->assertJsonPath('data.0.article_title', $a->title)->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonMissingPath('data.0.lease_hash')->assertJsonMissingPath('data.0.input')->assertJsonMissingPath('data.0.result._receipt');
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('business.account.view');
        $this->app['auth']->forgetGuards();
        $this->actingAs($viewer, 'web')->getJson($path)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson($path)->assertUnauthorized();
        [, $token] = $this->token();
        $this->withToken($token)->getJson('/api/v1/agent/accounts/'.$this->account->id.'/operations')->assertOk()->assertJsonCount(2, 'data');
        $other = Account::create(['name' => '其他公众号', 'platform_identifier' => 'gh_operations_other', 'defaults' => $this->account->defaults]);
        $this->withToken($token)->getJson('/api/v1/agent/accounts/'.$other->id.'/operations')->assertForbidden();
    }

    public function test_article_list_keeps_failed_metric_separate_and_queries_do_not_grow_per_article(): void
    {
        $a = $this->created();
        $a->update(['state' => 'published']);
        $first = app(ExecutionService::class)->enqueue($this->account, 'article_metrics', $a);
        $first->update(['status' => 'succeeded']);
        $second = app(ExecutionService::class)->enqueue($this->account, 'article_metrics', $a);
        Metric::create(['account_id' => $this->account->id, 'article_id' => $a->id, 'execution_id' => $first->id, 'target_key' => 'article:'.$a->id, 'collected_at' => now()->subMinute(), 'data' => ['values' => ['readers' => 8]]]);
        Metric::create(['account_id' => $this->account->id, 'article_id' => $a->id, 'execution_id' => $second->id, 'target_key' => 'article:'.$a->id, 'collected_at' => now(), 'error' => '本次数据暂未开放']);
        DB::enableQueryLog();
        $one = $this->getJson($this->path('/articles'))->assertOk()->assertJsonPath('data.0.latest_metrics.data.values.readers', 8)->assertJsonPath('data.0.latest_metric_attempt.error', '本次数据暂未开放')->assertJsonPath('data.0.state', 'published');
        $count = count(DB::getQueryLog());
        for ($n = 0; $n < 12; $n++) {
            Article::create(['account_id' => $this->account->id, 'title' => '查询'.$n, 'actor' => 'user:1', 'source' => 'manual', 'settings' => $this->account->defaults]);
        }
        DB::flushQueryLog();
        $this->getJson($this->path('/articles'))->assertOk()->assertJsonCount(13, 'data');
        $this->assertLessThanOrEqual($count + 3, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    public function test_import_review_list_reuses_display_permission_only_within_the_current_request(): void
    {
        $attributes = ['account_id' => $this->account->id, 'title' => '待核对稿件', 'actor' => 'user:'.$this->owner->id,
            'source' => 'manual', 'settings' => $this->account->defaults, 'state' => 'attention',
            'draft_id' => '10003', 'issue' => ['code' => ExecutionService::IMPORT_REVIEW]];
        Article::create($attributes);
        DB::enableQueryLog();
        try {
            $this->getJson($this->path('/articles'))->assertOk()->assertJsonPath('data.0.allowed_actions', ['delete', 'confirm_import']);
            $count = count(DB::getQueryLog());
            for ($n = 0; $n < 12; $n++) {
                Article::create(array_replace($attributes, ['draft_id' => (string) (10004 + $n)]));
            }
            DB::flushQueryLog();
            $response = $this->getJson($this->path('/articles'))->assertOk()->assertJsonCount(13, 'data');
            $this->assertLessThanOrEqual($count + 3, count(DB::getQueryLog()));
            foreach ($response->json('data') as $row) {
                $this->assertContains('confirm_import', $row['allowed_actions']);
            }
        } finally {
            DB::disableQueryLog();
        }

        Permission::where('name', 'business.article.publish')->update(['is_enabled' => false]);
        $response = $this->getJson($this->path('/articles'))->assertOk();
        foreach ($response->json('data') as $row) {
            $this->assertNotContains('confirm_import', $row['allowed_actions']);
        }
        $this->app['auth']->forgetGuards();
        [, $token] = $this->token();
        $response = $this->withToken($token)->getJson('/api/v1/agent/accounts/'.$this->account->id.'/articles')->assertOk();
        foreach ($response->json('data') as $row) {
            $this->assertNotContains('confirm_import', $row['allowed_actions']);
        }
    }

    public function test_upload_directory_creation_failure_is_reported_without_creating_an_article(): void
    {
        Storage::disk('local')->put('publisher', '文件占用了目录位置');
        $this->upload()->assertStatus(503)->assertJsonPath('code', 'service_unavailable');
        $this->assertSame(0, Article::count());
        $this->assertSame(0, Execution::count());
        $this->assertSame(0, Notification::count());
        $this->assertSame(['publisher'], Storage::disk('local')->allFiles());
    }

    public function test_empty_docx_xml_returns_validation_error_and_preserves_existing_article(): void
    {
        $article = $this->created();
        $word = $this->word();
        $zip = new ZipArchive;
        $zip->open($word->getRealPath());
        $zip->addFromString('word/document.xml', '');
        $zip->close();
        $before = $article->toArray();
        $this->post($this->path('/articles/'.$article->id.'/manuscript'), [
            'expected_revision' => 1, 'word' => $word,
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('word');
        $this->assertEquals($before, $article->fresh()->toArray());
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $this->assertSame(0, Execution::count());
    }

    public function test_failed_private_storage_never_reports_success_or_starts_delivery(): void
    {
        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('putFileAs')->once()->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->upload()->assertStatus(503)->assertJsonPath('code', 'service_unavailable');
        $this->assertEquals(0, Article::count());
        $this->assertEquals(0, Notification::count());
    }

    public function test_offline_migration_dry_run_and_apply_preserve_deletions_and_do_not_copy_old_tasks(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'publisher-migration-');
        $bundle = ['format' => 'publisher-migration-1', 'accounts' => [['name' => '迁移演练账号', 'platform_identifier' => 'gh_import']], 'articles' => [['account_identifier' => 'gh_import', 'title' => '旧版已删除文章', 'article_id' => '2247484999_1', 'body_url' => 'https://mp.weixin.qq.com/s/imported-deleted', 'published_date' => '2026-12-01', 'deleted_at' => '2026-12-02T10:00:00Z']]];
        file_put_contents($file, json_encode($bundle));
        try {
            $this->artisan('publisher:import-history', ['--file' => $file])->assertSuccessful();
            $this->assertEquals(1, Account::count());
            $this->artisan('publisher:import-history', ['--file' => $file, '--apply' => true])->assertSuccessful();
            $this->assertEquals(2, Account::count());
            $this->assertEquals(0, Article::count());
            $this->assertEquals(1, Article::withTrashed()->count());
            $this->assertSame(0, Execution::count());
            $this->artisan('publisher:import-history', ['--file' => $file, '--apply' => true])->assertSuccessful();
            $this->assertEquals(1, Article::withTrashed()->count());
        } finally {
            unlink($file);
        }
    }
}
