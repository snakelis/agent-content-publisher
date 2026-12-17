<?php

namespace App\Http\Resources\Business;

use App\Models\Business\Account;
use App\Models\Business\Article;
use App\Models\Business\ArticleEvent;
use App\Services\Business\ArticleService;
use App\Services\Business\ExecutionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ArticleResource extends JsonResource
{
    public static function actions(Article $a, Account $account): array
    {
        if ($a->trashed()) {
            return [];
        }
        $actions = ['delete'];
        if (($a->issue['code'] ?? null) === ExecutionService::IMPORT_REVIEW) {
            return $a->draft_id && ! $a->paused && ! $account->paused ? [...$actions, 'confirm_import'] : $actions;
        }
        if (! $a->started_at && in_array($a->state, ['waiting', 'paused'], true)) {
            $actions = [...$actions, 'update', 'resubmit', $a->paused ? 'resume' : 'pause'];
            if (! $a->paused && ! $account->paused) {
                $actions[] = 'deliver';
            }
        }
        if ($a->state === 'draft' && ! $account->paused) {
            $actions[] = 'publish';
        }
        if ($a->draft_id && in_array($a->state, ['draft', 'attention'], true)) {
            $actions[] = 'sync_publication';
        }
        if ($a->state === 'published') {
            $actions[] = 'collect';
        }
        if ($a->state === 'attention' && ! $account->paused && in_array($a->issue['code'] ?? null, ExecutionService::MANUAL_RETRY_ERRORS, true)) {
            $execution = $a->latestExecution;
            if ($execution && in_array($execution->kind, ['draft', 'publish'], true) && $execution->phase === 'not_submitted' && in_array($execution->status, ['attention', 'retry'], true)) {
                $actions[] = 'retry';
            }
        }

        return $actions;
    }

    public function toArray(Request $request): array
    {
        $a = $this->resource;
        $account = $a->account;
        $state = $a->state === 'waiting' && ($a->paused || $account->paused) ? 'paused' : $a->state;
        $prefix = $request->is('api/v1/agent/*') ? '/api/v1/agent' : '/api/v1/business';
        $base = $prefix.'/accounts/'.$a->account_id.'/articles/'.$a->id;
        $assets = [];
        foreach (['word', 'cover'] as $kind) {
            $asset = $a->assets[$kind] ?? null;
            $assets[$kind] = $asset ? array_intersect_key($asset, array_flip(['name', 'mime', 'size', 'sha256'])) + ['download_url' => $base.'/assets/'.$kind] : null;
        }
        $execution = $a->latestExecution;
        $actions = self::actions($a, $account);
        if (in_array('confirm_import', $actions, true)) {
            // 只复用本次响应的展示权限；写操作仍重新授权。
            if (! $request->attributes->has('publisher_can_confirm_import')) {
                $request->attributes->set('publisher_can_confirm_import', $request->attributes->get('publisher_kind') === 'business' && $request->user()?->can('business.article.publish'));
            }
            if (! $request->attributes->get('publisher_can_confirm_import')) {
                $actions = array_values(array_diff($actions, ['confirm_import']));
            }
        }
        $issue = $a->issue ? array_replace($a->issue, ['retryable' => in_array('retry', $actions, true)]) : null;
        $detail = $request->route('operation') !== 'article.list';
        $same = $detail ? Article::where('account_id', $a->account_id)->where('title', $a->title)->where('state', 'published')->whereKeyNot($a->id)->latest('published_at')->first(['id', 'title', 'published_at', 'published_date', 'body_url']) : null;
        $labels = ['waiting' => '等待提交公众号', 'paused' => '已暂停', 'running' => $a->action === 'publish' ? '正在发表' : '正在存草稿', 'draft' => '公众号草稿', 'published' => '已发表', 'attention' => '需要处理'];
        $review = ($issue['code'] ?? null) === ExecutionService::IMPORT_REVIEW;

        return [
            'id' => (int) $a->id, 'account_id' => (int) $a->account_id, 'revision' => $a->revision,
            'title' => $a->title, 'source' => $a->source, ...ArticleService::options($a->settings),
            'state' => $state, 'state_label' => $review ? '待人工确认' : $labels[$state], 'action' => $a->action,
            'pause' => ['article' => $a->paused, 'account' => $account->paused],
            'delivery_at' => $a->delivery_at?->toISOString(), 'uploaded_at' => $a->uploaded_at?->toISOString(),
            'started_at' => $a->started_at?->toISOString(), 'drafted_at' => $a->drafted_at?->toISOString(),
            'published_at' => $a->published_at?->toISOString(), 'published_date' => $a->published_date, 'time_precision' => $a->time_precision,
            'assets' => $assets,
            'platform' => ['draft_id' => $a->draft_id, 'article_id' => $a->platform_article_id, 'body_url' => $a->body_url, 'match_status' => $a->published_at || $a->published_date ? 'confirmed' : 'unknown'],
            'execution' => $execution ? ['id' => (int) $execution->id, 'kind' => $execution->kind, 'status' => $execution->status, 'phase' => $execution->phase, 'submitted_at' => $execution->submitted_at?->toISOString(), 'retry_at' => $execution->status === 'retry' ? $execution->available_at?->toISOString() : null, 'retries' => $execution->retries, 'checks' => $execution->checks] : null,
            'allowed_actions' => $actions, 'issue' => $issue,
            'blocked_actions' => $review ? ['publish' => $issue, 'retry' => $issue] : ($issue && ! $issue['retryable'] ? ['retry' => $issue] : []),
            'links' => ['preview' => '/business/articles/'.$a->id.'?account='.$a->account_id, 'body' => $a->body_url, 'events' => $base.'/events'],
            'hints' => $same ? [['code' => 'same_title', 'article_id' => (int) $same->id, 'published_date' => $same->published_date, 'title' => $same->title, 'published_at' => $same->published_at?->toISOString(), 'body_url' => $same->body_url]] : [],
            'latest_metrics' => $a->latestMetric, 'latest_metric_attempt' => $a->latestMetricAttempt,
            'events' => $detail ? ArticleEvent::where('article_id', $a->id)->latest('id')->limit(50)->get(['id', 'source', 'message', 'created_at'])->reverse()->values() : [],
        ];
    }
}
