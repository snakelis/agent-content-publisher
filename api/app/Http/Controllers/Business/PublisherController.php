<?php

namespace App\Http\Controllers\Business;

use App\Http\Controllers\Controller;
use App\Http\Requests\Business\PublisherRequest;
use App\Http\Resources\Business\ArticleResource;
use App\Models\Business\Account;
use App\Models\Business\Article;
use App\Models\Business\ArticleEvent;
use App\Models\Business\Client;
use App\Models\Business\Execution;
use App\Models\Business\Notification;
use App\Models\Business\Review;
use App\Services\Business\ArticleService;
use App\Services\Business\ExecutionService;
use App\Services\Business\NotificationService;
use App\Services\Business\WorkspaceService;
use App\Support\Api\ApiResponse;
use App\Support\Business\BusinessException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;

class PublisherController extends Controller
{
    public function handle(PublisherRequest $r, WorkspaceService $workspace, ArticleService $articles, ExecutionService $execution)
    {
        $op = $r->route('operation');
        $in = $r->validated();
        $actor = $r->attributes->get('publisher_actor');
        $perPage = $r->integer('per_page', 30);
        if ($op === 'bootstrap') {
            return ApiResponse::success($workspace->bootstrap($r));
        }
        if (str_starts_with($op, 'document')) {
            $data = $workspace->documents($r);
            if ($id = $r->route('document')) {
                $doc = collect($data['documents'])->firstWhere('id', $id);
                abort_unless($doc, 404);

                $sections = preg_split('/(?=^## )/mu', $doc['content'], -1, PREG_SPLIT_NO_EMPTY);
                $outline = array_map(fn ($part) => ['title' => preg_match('/^## (.+)/u', $part, $m) ? trim($m[1]) : '说明', 'characters' => mb_strlen($part)], $sections);
                if ($r->filled('section')) {
                    $index = array_search($r->input('section'), array_column($outline, 'title'), true);
                    abort_if($index === false, 404);
                    $doc['content'] = $sections[$index];
                } elseif ($r->boolean('outline')) {
                    $doc['content'] = '';
                }

                return ApiResponse::success($doc + ['sections' => $outline, 'rules_version' => $data['rules_version'], 'required_version' => $data['required_version']]);
            }
            $data['documents'] = array_map(fn ($d) => array_diff_key($d, ['content' => true]), $data['documents']);

            return ApiResponse::success($data);
        }
        if (str_starts_with($op, 'experience')) {
            $experience = $workspace->experience();
            if ($op === 'experience.update') {
                $experience = $experience->newQuery()->whereKey($experience->id)->lockForUpdate()->firstOrFail();
                $articles->revision($experience, $in);
                $experience->update(['content' => $in['content'], 'source' => $actor, 'revision' => $experience->revision + 1]);
            }

            if ($op === 'experience.get' && ($r->boolean('summary') || $r->has('offset'))) {
                $length = mb_strlen($experience->content);
                $offset = $r->integer('offset', 0);
                $limit = $r->boolean('summary') ? 0 : $r->integer('limit', 2000);

                return ApiResponse::success(['revision' => $experience->revision, 'source' => $experience->source, 'updated_at' => $experience->updated_at,
                    'content' => mb_substr($experience->content, $offset, $limit), 'characters' => $length,
                    'next' => $offset + $limit < $length ? '/api/v1/agent/experience?offset='.($offset + $limit).'&limit=2000' : null]);
            }

            return ApiResponse::success($experience);
        }
        if ($op === 'account.list') {
            $q = Account::query()->when($r->attributes->get('publisher_client'), fn ($q, $c) => $q->whereKey($c->account_id));
            $page = $q->orderBy('id')->paginate($perPage);

            return ApiResponse::paginated($page, $page->getCollection()->map(fn ($a) => $workspace->account($a))->all());
        }
        if ($op === 'account.create') {
            $a = Account::create($in + ['defaults' => ['target' => 'draft', 'wait_minutes' => 15]]);

            return ApiResponse::success($workspace->account($a), status: 201);
        }
        $account = Account::findOrFail((int) $r->route('account'));
        $a = $r->route('article') ? $articles->resolve($account, (int) $r->route('article')) : null;
        if ($op === 'account.get') {
            return ApiResponse::success($workspace->account($account));
        }
        if ($op === 'account.context') {
            if ($r->attributes->get('publisher_kind') === 'business') {
                Gate::authorize('business.article.view');
            }

            return ApiResponse::success($workspace->context($account, $r));
        }
        if ($op === 'account.settings') {
            $articles->revision($account, $in);
            $defaults = $workspace->account($account)['defaults'];
            if (isset($in['defaults'])) {
                $defaults = ArticleService::options($defaults, $in['defaults']);
            }
            $account->update(array_intersect_key($in, array_flip(['instructions', 'paused'])) + ['defaults' => $defaults, 'revision' => $account->revision + 1]);

            return ApiResponse::success($workspace->account($account));
        }
        if ($op === 'article.list') {
            $q = Article::where('account_id', $account->id)->when($r->filled('search'), fn ($q) => $q->where('title', 'like', '%'.addcslashes($r->string('search'), '%_\\').'%'))->when($r->filled('source'), fn ($q) => $q->where('source', $r->input('source')));
            if ($state = $r->input('state')) {
                if ($state === 'paused') {
                    $q->where('state', 'waiting')->when(! $account->paused, fn ($q) => $q->where('paused', true));
                } else {
                    $q->where('state', $state)->when($state === 'waiting', fn ($q) => $q->where('paused', false)->whereRaw($account->paused ? '0=1' : '1=1'));
                }
            }
            // 仅日期的历史按北京时间日期边界参与排序，不补写实际发表时间。
            $page = $q->with(['account', 'latestExecution', 'latestMetric', 'latestMetricAttempt'])->orderByRaw('COALESCE(published_at, DATE_SUB(published_date, INTERVAL 8 HOUR), created_at) DESC')->latest('id')->paginate($perPage, [
                'id', 'account_id', 'revision', 'title', 'source', 'settings', 'state', 'action', 'paused',
                'delivery_at', 'uploaded_at', 'started_at', 'drafted_at', 'published_at', 'published_date', 'time_precision',
                'assets', 'draft_id', 'platform_article_id', 'body_url', 'issue', 'deleted_at',
            ]);

            $counts = [];
            foreach (Article::where('account_id', $account->id)->selectRaw('state, paused, COUNT(*) AS total')->groupBy('state', 'paused')->get() as $row) {
                $key = $row->state === 'waiting' && ($row->paused || $account->paused) ? 'paused' : $row->state;
                $counts[$key] = ($counts[$key] ?? 0) + (int) $row->total;
            }
            $counts['all'] = array_sum($counts);
            $response = ApiResponse::paginated($page, ArticleResource::collection($page->getCollection())->resolve($r));
            $payload = $response->getData(true);
            $payload['meta']['state_counts'] = $counts;

            return $response->setData($payload);
        }
        if (in_array($op, ['article.create', 'article.settings', 'article.manuscript'], true)) {
            $a = $articles->save($account, $r, $in, $a, $op === 'article.manuscript');

            return ApiResponse::success((new ArticleResource($a))->resolve($r), status: $op === 'article.create' ? 201 : 200);
        }
        if ($op === 'article.get') {
            return ApiResponse::success((new ArticleResource($a))->resolve($r));
        }
        if ($op === 'article.delete') {
            return ApiResponse::success($articles->delete($a, $in));
        }
        if ($op === 'article.action') {
            abort_if($in['action'] === 'confirm_import' && $r->attributes->get('publisher_kind') !== 'business', 403);
            if ($r->attributes->get('publisher_kind') === 'business') {
                Gate::authorize(in_array($in['action'], ['pause', 'resume'], true) ? 'business.article.update' : 'business.article.publish');
            }
            [$a, $e] = $articles->action($account, $a, $in);

            return ApiResponse::success(['article' => (new ArticleResource($a))->resolve($r), 'operation' => $e ? $execution->operation($e) : null], status: $e ? 202 : 200);
        }
        if ($op === 'article.preview') {
            abort_unless($a->preview, 404);

            return ApiResponse::success(array_intersect_key($a->preview, array_flip(['html', 'outline', 'excerpt', 'warnings', 'image_count'])) + ['revision' => $a->revision]);
        }
        if ($op === 'article.asset') {
            $kind = $r->route('kind');
            $asset = $a->assets[$kind] ?? null;
            abort_unless($asset && Storage::disk('local')->exists($asset['path']), 404);

            return Storage::disk('local')->download($asset['path'], $asset['name'], ['Content-Type' => $asset['mime'], 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
        }
        if ($op === 'article.events') {
            return ApiResponse::paginated(ArticleEvent::where('article_id', $a->id)->latest('id')->paginate($perPage));
        }
        if (in_array($op, ['article.metrics', 'account.metrics'], true)) {
            return ApiResponse::success($workspace->metrics($account, $a));
        }
        if ($op === 'collection.create') {
            $operations = [];
            if ($in['scope'] === 'articles') {
                foreach ($in['article_ids'] as $id) {
                    $article = $articles->resolve($account, $id);
                    if ($article->state !== 'published') {
                        throw new BusinessException('action_not_allowed', '只有已确认发表的文章可以采集。');
                    }
                    $operations[] = $execution->operation($execution->enqueue($account, 'article_metrics', $article));
                }
            } else {
                $operations[] = $execution->operation($execution->enqueue($account, 'account_metrics'));
            }

            return ApiResponse::success(['operations' => $operations], status: 202);
        }
        if ($op === 'history.create') {
            return ApiResponse::success(['operation' => $execution->operation($execution->enqueue($account, 'history', extra: $in))], status: 202);
        }
        if ($op === 'operation.list') {
            $q = Execution::where('account_id', $account->id)->with(['article' => fn ($q) => $q->withTrashed()]);
            $q->when($r->filled('kind'), fn ($q) => $q->where('kind', $r->input('kind')))
                ->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')));
            $page = $q->latest('id')->paginate($perPage);
            foreach ($page->getCollection() as $item) {
                if ($item->article) {
                    Gate::authorize('access', $item->article);
                }
            }

            return ApiResponse::paginated($page, $page->getCollection()->map(fn ($e) => $execution->operation($e, false))->all());
        }
        if ($op === 'operation.get') {
            $e = Execution::where('account_id', $account->id)->findOrFail((int) $r->route('execution'));
            if ($e->article_id) {
                $articles->resolve($account, $e->article_id);
            }

            return ApiResponse::success($execution->operation($e));
        }
        if (str_starts_with($op, 'review.')) {
            return $this->reviews($r, $account, $in, $workspace, $articles);
        }
        if (str_starts_with($op, 'client.') || str_starts_with($op, 'worker.')) {
            return $this->clients($r, $account, $in, $workspace);
        }
        if ($op === 'runtime') {
            return ApiResponse::success($workspace->runtime($account));
        }
        if ($op === 'notifications') {
            return ApiResponse::paginated(Notification::where('account_id', $account->id)->latest('id')->paginate($perPage));
        }
        if ($op === 'notification.retry') {
            $n = Notification::where('account_id', $account->id)->lockForUpdate()->findOrFail((int) $r->route('notification'));
            if ($n->status !== 'failed' || ! app(NotificationService::class)->valid($n)) {
                throw new BusinessException('action_not_allowed', '该通知已过时或不需要重发。');
            }
            $n->update(['status' => 'queued', 'next_attempt_at' => now()]);

            return ApiResponse::success($n, status: 202);
        }
        if ($op === 'login.create') {
            return ApiResponse::success(['operation' => $execution->operation($execution->enqueue($account, 'login'))], status: 202);
        }
        if ($op === 'login.get') {
            return ApiResponse::success(['login' => $workspace->account($account)['login'], 'operation' => Execution::where('account_id', $account->id)->where('kind', 'login')->latest('id')->first()?->only(['id', 'status', 'error'])]);
        }
        if ($op === 'login.qr') {
            $qr = $account->login['qr'] ?? null;
            abort_unless($qr && Carbon::parse($qr['expires_at'])->isFuture() && Storage::disk('local')->exists($qr['path']), 404);

            return response()->file(Storage::disk('local')->path($qr['path']), ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        }
        abort(404);
    }

    private function reviews(PublisherRequest $r, Account $a, array $in, WorkspaceService $workspace, ArticleService $articles)
    {
        $op = $r->route('operation');
        $review = $r->route('review') ? Review::where('account_id', $a->id)->lockForUpdate()->findOrFail((int) $r->route('review')) : null;
        if ($op === 'review.list') {
            $p = Review::where('account_id', $a->id)->latest('id')->paginate($r->integer('per_page', 30));

            return ApiResponse::paginated($p, $p->getCollection()->map(fn ($r) => $workspace->review($r))->all());
        }
        if ($op === 'review.get') {
            return ApiResponse::success($workspace->review($review));
        }
        if ($review) {
            $articles->revision($review, $in);
        }
        foreach ($in['article_ids'] as $id) {
            $articles->resolve($a, $id);
        }
        $review ??= new Review(['account_id' => $a->id, 'revision' => 0]);
        $review->fill(['title' => trim($in['title']), 'content' => $in['content'], 'revision' => $review->revision + 1, 'source' => $r->attributes->get('publisher_actor')])->save();
        DB::table('pub_review_articles')->where('review_id', $review->id)->delete();
        foreach ($in['article_ids'] as $id) {
            DB::table('pub_review_articles')->insert(['review_id' => $review->id, 'article_id' => $id]);
        }

        return ApiResponse::success($workspace->review($review), status: $op === 'review.create' ? 201 : 200);
    }

    private function clients(PublisherRequest $r, Account $a, array $in, WorkspaceService $workspace)
    {
        $op = $r->route('operation');
        $kind = str_starts_with($op, 'worker.') ? 'worker' : 'agent';
        if ($op === 'client.list') {
            $page = Client::where('account_id', $a->id)->latest('id')->paginate($r->integer('per_page', 30));

            return ApiResponse::paginated($page, $page->getCollection()->map(fn ($c) => $workspace->client($c))->all());
        }
        $c = $r->route('client') ? Client::where('account_id', $a->id)->where('kind', $kind)->lockForUpdate()->findOrFail((int) $r->route('client')) : null;
        if (str_ends_with($op, '.delete')) {
            PersonalAccessToken::whereKey($c->token_id)->delete();
            $c->update(['revoked_at' => now()]);

            return ApiResponse::success($workspace->client($c));
        }

        return ApiResponse::success($workspace->issue($r, $a, $kind, $in['name'] ?? $c->name, $c), status: 201)->header('Cache-Control', 'no-store, private');
    }
}
