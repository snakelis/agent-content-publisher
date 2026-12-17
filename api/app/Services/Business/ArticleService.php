<?php

namespace App\Services\Business;

use App\Http\Resources\Business\ArticleResource;
use App\Models\Business\Account;
use App\Models\Business\Article;
use App\Models\Business\ArticleEvent;
use App\Models\Business\Execution;
use App\Models\Business\Notification;
use App\Support\Business\BusinessException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ArticleService
{
    public function resolve(Account $account, int $id): Article
    {
        $article = Article::where('account_id', $account->id)->findOrFail($id);
        Gate::authorize('access', $article);

        return $article;
    }

    public function revision($record, array $input): void
    {
        if (($input['expected_revision'] ?? null) != $record->revision) {
            throw new BusinessException('revision_conflict', '记录已变化，请重新读取后操作。', meta: ['revision' => $record->revision]);
        }
    }

    public static function options(array $previous, array $input = []): array
    {
        return [
            'target' => $input['target'] ?? $previous['target'],
            'wait_minutes' => (int) ($input['wait_minutes'] ?? $previous['wait_minutes']),
        ];
    }

    public function save(Account $account, Request $request, array $input, ?Article $a = null, bool $manuscript = false): Article
    {
        $fresh = $a === null;
        if ($a) {
            $a = Article::whereKey($a->id)->lockForUpdate()->firstOrFail();
            $this->revision($a, $input);
            if (! in_array('update', ArticleResource::actions($a, $account), true)) {
                throw new BusinessException('action_not_allowed', '已经开始执行，不能修改；请按公众号清理及新稿交付处理。');
            }
        }
        $settings = self::options($a?->settings ?? $account->defaults, $input);
        if ($settings['target'] === 'publish' && $request->attributes->get('publisher_kind') === 'business') {
            abort_unless($request->user()->can('business.article.publish'), 403);
        }
        [$assets, $preview] = app(ManuscriptService::class)->prepare($request, $account->id, $a?->assets);
        $oldAssets = $a?->assets ?? [];
        $a ??= new Article(['account_id' => $account->id, 'source' => $request->attributes->get('publisher_client') ? 'ai' : 'manual', 'actor' => $request->attributes->get('publisher_actor'), 'revision' => 0]);
        $a->settings = $settings;
        $a->title = trim($input['title'] ?? $a->title);
        if ($a->title === '') {
            throw ValidationException::withMessages(['title' => '标题不能为空。']);
        }
        $a->assets = $assets;
        if ($preview !== null) {
            $a->preview = $preview;
        }
        $a->revision++;
        if ($fresh || $manuscript) {
            $a->uploaded_at = now();
            $a->delivery_at = isset($input['delivery_at']) ? Carbon::parse($input['delivery_at'])->utc() : now()->addMinutes($settings['wait_minutes']);
            $a->paused = false;
            $a->state = 'waiting';
        } elseif (isset($input['delivery_at'])) {
            $a->delivery_at = Carbon::parse($input['delivery_at'])->utc();
        }
        $a->save();
        $request->attributes->set('publisher_article_id', $a->id);
        Execution::where('article_id', $a->id)->whereIn('kind', ['draft', 'publish'])->whereIn('status', ['queued', 'retry'])->where('phase', 'not_submitted')->update(['status' => 'cancelled']);
        if ($fresh || $manuscript) {
            Notification::where('article_id', $a->id)->whereIn('status', ['queued', 'failed'])->update(['status' => 'cancelled']);
        }
        $this->event($a, $fresh ? '成稿收取成功。' : ($manuscript ? '原记录重新交稿，旧安排已失效。' : '本篇设置已更新。'));
        app(NotificationService::class)->preview($a, $fresh || $manuscript);
        foreach ($oldAssets as $kind => $asset) {
            if (($assets[$kind]['path'] ?? null) !== $asset['path']) {
                DB::afterCommit(fn () => app(ManuscriptService::class)->discard([$asset]));
            }
        }
        $request->attributes->get('publisher_client')?->update(['last_delivery_at' => now()]);

        return $a->fresh();
    }

    public function action(Account $account, Article $a, array $input): array
    {
        $a = Article::whereKey($a->id)->lockForUpdate()->firstOrFail();
        $this->revision($a, $input);
        $action = $input['action'];
        if (! in_array($action, ArticleResource::actions($a, $account), true)) {
            throw new BusinessException('action_not_allowed', $a->issue['message'] ?? '当前阶段不允许此操作。', meta: ['state' => $a->state, 'allowed_actions' => ArticleResource::actions($a, $account), 'href' => '/business/articles/'.$a->id.'?account='.$account->id]);
        }
        $operation = null;
        $facts = [];
        if (in_array($action, ['pause', 'resume'], true)) {
            $a->paused = $action === 'pause';
        } elseif ($action === 'deliver') {
            $a->delivery_at = now();
        } elseif (in_array($action, ['publish', 'confirm_import'], true)) {
            if ($action === 'confirm_import') {
                if ($a->draft_id !== $input['draft_id']) {
                    throw new BusinessException('revision_conflict', '待确认的草稿已变化，请重新核对。');
                }
                $facts = ['draft_id' => $a->draft_id, 'reviewed_revision' => $a->revision];
                $a->state = 'draft';
                $a->issue = null;
                Notification::where('article_id', $a->id)->where('event_key', 'like', '%:'.ExecutionService::IMPORT_REVIEW)->whereIn('status', ['queued', 'failed'])->update(['status' => 'cancelled']);
            }
            $a->settings = self::options($a->settings, ['target' => 'publish']);
            $a->delivery_at = isset($input['delivery_at']) ? Carbon::parse($input['delivery_at'])->utc() : now();
        } elseif ($action === 'sync_publication') {
            if (isset($input['body_url'])) {
                app(ExecutionService::class)->publicationKey($input['body_url']);
            }
            $operation = app(ExecutionService::class)->enqueue($account, 'reconcile_publish', $a, isset($input['body_url']) ? ['body_url' => $input['body_url']] : []);
        } elseif ($action === 'retry') {
            Execution::where('article_id', $a->id)->whereIn('kind', ['draft', 'publish'])->whereIn('status', ['retry', 'attention'])->where('phase', 'not_submitted')->update(['status' => 'cancelled']);
            $a->state = $a->draft_id ? 'draft' : 'waiting';
            $a->delivery_at = now();
            $a->issue = null;
        }
        if ($action !== 'sync_publication') {
            $a->revision++;
        }
        $a->save();
        $this->event($a, $action === 'confirm_import' ? '已人工确认正文差异，安排发表已有草稿。' : '已执行操作：'.$action.'。', $facts);
        if ($action === 'deliver' || (in_array($action, ['publish', 'confirm_import'], true) && $a->delivery_at->lte(now()))) {
            $operation = app(ExecutionService::class)->startDelivery($account, $a);
        }

        return [$a, $operation];
    }

    public function delete(Article $a, array $input): array
    {
        $a = Article::whereKey($a->id)->lockForUpdate()->firstOrFail();
        $this->revision($a, $input);
        $cleanup = $a->started_at !== null || $a->draft_id !== null || $a->platform_article_id !== null || $a->state === 'published';
        Execution::where('article_id', $a->id)->whereIn('kind', ['draft', 'publish'])->whereIn('status', ['queued', 'retry'])->where('phase', 'not_submitted')->update(['status' => 'cancelled']);
        Notification::where('article_id', $a->id)->whereIn('status', ['queued', 'failed'])->update(['status' => 'cancelled']);
        $this->event($a, '系统记录已删除。', ['stage' => $a->state, 'platform_cleanup_required' => $cleanup, 'draft_id' => $a->draft_id, 'article_id' => $a->platform_article_id]);
        if (! $cleanup) {
            $assets = $a->assets ?? [];
            $a->assets = null;
            $a->preview = null;
            DB::afterCommit(fn () => app(ManuscriptService::class)->discard($assets));
        }
        $a->revision++;
        $a->save();
        $a->delete();

        return ['id' => (int) $a->id, 'deleted_at' => $a->deleted_at->toISOString(), 'platform_cleanup_required' => $cleanup, 'message' => $cleanup ? '系统已隐藏，请人工核对并清理公众号草稿或正文。' : '未执行稿件与文件已删除。'];
    }

    public function event(Article $a, string $message, array $facts = []): void
    {
        ArticleEvent::create(['account_id' => $a->account_id, 'article_id' => $a->id, 'source' => request()->attributes->get('publisher_actor', 'system'), 'message' => $message, 'facts' => $facts]);
    }
}
