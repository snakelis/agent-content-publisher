<?php

namespace App\Services\Business;

use App\Models\Business\Account;
use App\Models\Business\Article;
use App\Models\Business\Client;
use App\Models\Business\Execution;
use App\Models\Business\Experience;
use App\Models\Business\Metric;
use App\Models\Business\Review;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class WorkspaceService
{
    public const DOCUMENTS = ['rules' => ['产品与流程.md', '完整产品规则'], 'integration' => ['外部AI接入.md', '外部 AI 接入'], 'architecture' => ['系统架构.md', '架构与接口契约']];

    public function account(Account $a): array
    {
        return ['id' => (int) $a->id, 'name' => $a->name, 'platform' => $a->platform, 'platform_identifier' => $a->platform_identifier,
            'timezone' => $a->timezone, 'instructions' => $a->instructions ?? '', 'defaults' => ArticleService::options($a->defaults), 'paused' => $a->paused,
            'login' => array_intersect_key($a->login ?? ['status' => 'unknown'], array_flip(['status', 'checked_at', 'error_code', 'error'])) + ['qr_expires_at' => $a->login['qr']['expires_at'] ?? null], 'last_worker_seen_at' => $a->last_worker_seen_at?->toISOString(), 'revision' => $a->revision];
    }

    public function documents(Request $request): array
    {
        $prefix = '/api/v1/'.($request->is('api/v1/agent/*') ? 'agent' : 'business');
        $docs = [];
        foreach (self::DOCUMENTS as $id => [$file, $title]) {
            $content = file_get_contents(base_path('../doc/'.$file));
            $docs[] = ['id' => $id, 'title' => $title, 'content' => $content, 'version' => hash('sha256', $content), 'required' => $id === 'rules', 'characters' => mb_strlen($content), 'url' => $prefix.'/documents/'.$id];
        }
        $version = hash('sha256', implode("\n", array_map(fn ($d) => $d['id'].':'.$d['version'], $docs)));

        return ['contract_version' => config('publisher.contract_version'), 'rules_version' => $version, 'required_version' => hash('sha256', implode('\n', array_column(array_filter($docs, fn ($d) => $d['required']), 'version'))), 'documents' => $docs];
    }

    public function bootstrap(Request $request): array
    {
        $client = $request->attributes->get('publisher_client');
        $account = Account::findOrFail($client->account_id);
        $docs = $this->documents($request);

        return ['contract_version' => $docs['contract_version'], 'rules_version' => $docs['rules_version'],
            'required_version' => $docs['required_version'], 'document_catalog' => array_map(fn ($d) => array_diff_key($d, ['content' => true]), $docs['documents']),
            'platform' => $this->runtime($account),
            'client' => ['id' => (int) $client->id, 'name' => $client->name], 'account' => $this->account($account),
            'capabilities' => collect([
                'article.create' => ['POST', '/articles', 'publisher_submit_article'],
                'article.update' => ['POST', '/articles/{article}/settings', 'publisher_update_article'],
                'article.publish' => ['POST', '/articles/{article}/actions', 'publisher_article_action'],
                'article.delete' => ['DELETE', '/articles/{article}', 'publisher_delete_article'],
                'data.collect' => ['POST', '/collections', 'publisher_collect'],
                'history.sync' => ['POST', '/history-sync', 'publisher_sync_history'],
                'review.update' => ['POST', '/reviews', 'publisher_save_review'],
                'experience.update' => ['PUT', '/experience', 'publisher_update_experience'],
                'account.update' => ['POST', '/settings', 'publisher_update_account'],
            ])->map(fn ($route, $name) => ['name' => $name, 'implemented' => true, 'allowed' => true, 'reason' => null,
                'method' => $route[0], 'href' => $name === 'experience.update' ? '/api/v1/agent/experience' : '/api/v1/agent/accounts/'.$account->id.$route[1], 'mcp_tool' => $route[2]])->values()->all(),
            'documents' => '/api/v1/agent/documents', 'experience' => '/api/v1/agent/experience?summary=1', 'generated_at' => now()->toISOString()];
    }

    public function context(Account $a, Request $request): array
    {
        $articles = Article::where('account_id', $a->id)->latest('id')->limit(6)->get(['id', 'title', 'revision', 'state', 'delivery_at', 'published_at', 'published_date', 'body_url']);
        $reviews = Review::where('account_id', $a->id)->latest('id')->limit(4)->get(['id', 'title', 'revision', 'updated_at']);
        $prefix = '/api/v1/'.($request->is('api/v1/agent/*') ? 'agent' : 'business').'/accounts/'.$a->id;

        return ['account' => $this->account($a), 'articles' => $articles->take(5)->toArray(),
            'reviews' => $reviews->take(3)->toArray(), 'latest_metrics' => Metric::where('account_id', $a->id)->whereNull('article_id')->whereNull('error')->latest('collected_at')->first()?->data,
            'limits' => ['articles' => 5, 'reviews' => 3], 'has_more' => ['articles' => $articles->count() > 5, 'reviews' => $reviews->count() > 3], 'links' => ['articles' => $prefix.'/articles', 'reviews' => $prefix.'/reviews']];
    }

    public function experience(): Experience
    {
        return Experience::findOrFail(1);
    }

    public function review(Review $r): array
    {
        return ['id' => (int) $r->id, 'account_id' => (int) $r->account_id, 'title' => $r->title, 'content' => $r->content, 'source' => $r->source, 'revision' => $r->revision, 'article_ids' => DB::table('pub_review_articles')->where('review_id', $r->id)->pluck('article_id')->map(fn ($id) => (int) $id)->all(), 'created_at' => $r->created_at->toISOString(), 'updated_at' => $r->updated_at->toISOString()];
    }

    public function client(Client $c): array
    {
        return ['id' => (int) $c->id, 'account_id' => (int) $c->account_id, 'name' => $c->name, 'kind' => $c->kind, 'expires_at' => $c->expires_at->toISOString(), 'revoked_at' => $c->revoked_at?->toISOString(), 'last_request_at' => $c->last_request_at?->toISOString(), 'last_delivery_at' => $c->last_delivery_at?->toISOString(), 'last_error' => $c->last_error];
    }

    public function issue(Request $request, Account $a, string $kind, string $name, ?Client $existing = null): array
    {
        if ($existing) {
            $request->user()->tokens()->whereKey($existing->token_id)->delete();
            // 管理者可以重签他人创建的实例，旧密钥同样必须撤销。
            PersonalAccessToken::whereKey($existing->token_id)->delete();
        }
        $token = $request->user()->createToken('publisher-'.$kind, ['publisher:'.$kind], now()->addDays(90));
        $c = $existing ?? new Client(['account_id' => $a->id, 'name' => $name, 'kind' => $kind]);
        $c->fill(['user_id' => $request->user()->id, 'token_id' => $token->accessToken->id, 'expires_at' => now()->addDays(90), 'revoked_at' => null])->save();

        return ['client' => $this->client($c), 'token' => $token->plainTextToken, 'message' => '仅本次返回完整凭据，请私下保存；重试不会再次显示。'];
    }

    public function runtime(Account $a): array
    {
        $seen = $a->last_worker_seen_at;
        $worker = Cache::get('publisher:worker:'.$a->id);

        return ['contract_version' => config('publisher.contract_version'), 'api_revision' => trim(@file_get_contents(base_path('../REVISION')) ?: 'unknown'),
            'paused' => $a->paused, 'configuration_issues' => [],
            'scheduler_seen_at' => Cache::get('publisher:scheduler_seen_at'), 'worker' => ['online' => $seen && $seen->diffInSeconds(now(), true) < config('publisher.worker_timeout'), 'seen_at' => $seen?->toISOString(), 'revision' => $worker['revision'] ?? null, 'capabilities' => $worker['capabilities'] ?? []], 'login' => $this->account($a)['login'], 'external_execution' => (bool) config('publisher.external_execution')];
    }

    public function metrics(Account $a, ?Article $article): array
    {
        $q = Metric::where('account_id', $a->id)->when($article, fn ($q) => $q->where('article_id', $article->id), fn ($q) => $q->whereNull('article_id'));
        $history = (clone $q)->latest('collected_at')->paginate(request()->integer('per_page', 30));

        return ['latest' => (clone $q)->whereNull('error')->latest('collected_at')->first(), 'history' => $history->items(), 'pagination' => ['total' => $history->total(), 'current_page' => $history->currentPage(), 'last_page' => $history->lastPage()],
            'operations' => Execution::where('account_id', $a->id)->when($article, fn ($q) => $q->where('article_id', $article->id), fn ($q) => $q->whereNull('article_id'))->whereIn('kind', ['article_metrics', 'account_metrics'])->whereIn('status', ['queued', 'leased', 'retry'])->get()->map(fn ($e) => app(ExecutionService::class)->operation($e))];
    }
}
