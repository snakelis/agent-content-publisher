<?php

namespace App\Services\Business;

use App\Models\Business\Account;
use App\Models\Business\Article;
use App\Models\Business\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Telescope\Telescope;
use RuntimeException;

class NotificationService
{
    public function preview(Article $a, bool $create = true): void
    {
        $account = Account::findOrFail($a->account_id);
        $key = 'preview:'.$a->id.':'.$a->revision;
        $text = $account->name."\n".$a->title."\n计划：".$a->delivery_at->copy()->timezone('Asia/Shanghai')->format('m月d日 H:i').' 开始'.($a->settings['target'] === 'publish' ? '正式发表' : '保存到公众号草稿');
        if (! $create) {
            Notification::where('article_id', $a->id)->where('event_key', 'like', 'preview:%')->whereIn('status', ['queued', 'failed'])->latest('id')->first()?->update(['event_key' => $key, 'text' => $text]);

            return;
        }
        $this->create($key, $account, $a, '新稿待预览', $text);
    }

    public function completed(Article $a): void
    {
        $published = $a->state === 'published';
        $key = ($published ? 'published:' : 'draft:').$a->id;
        Notification::where('article_id', $a->id)->where('event_key', '!=', $key)->whereIn('status', ['queued', 'failed'])->update(['status' => 'cancelled']);
        $this->create(($published ? 'published:' : 'draft:').$a->id, Account::findOrFail($a->account_id), $a, $published ? '文章已发表' : '已存公众号草稿', $a->title.($published ? "\n发表：".($a->published_at?->copy()->timezone('Asia/Shanghai')->format('m月d日 H:i') ?? $a->published_date)."\n正文：".$a->body_url : "\n草稿已确认保存，请按需前往公众号预览。"));
    }

    public function issue(Account $account, ?Article $a, string $code, string $message): void
    {
        $key = $code === 'login_required' ? 'login:'.$account->id.':'.hash('sha256', $account->login['checked_at'] ?? '') : ($a ? 'issue:'.$a->id.':'.$a->revision.':'.$a->action.':'.$code : 'account:'.$account->id.':'.$code.':'.hash('sha256', $account->login['checked_at'] ?? ''));
        $this->create($key, $account, $code === 'login_required' ? null : $a, $code === 'login_required' ? '公众号需要扫码' : ($a ? '文章需要处理' : '公众号登录需要处理'), $account->name."\n".($a ? $a->title."\n" : '').$message, $code === 'login_required' || ! $a ? '/business/accounts?account='.$account->id : null);
    }

    private function create(string $key, Account $account, ?Article $a, string $title, string $text, ?string $href = null): void
    {
        Notification::firstOrCreate(['event_key' => $key], ['account_id' => $account->id, 'article_id' => $a?->id, 'title' => $title, 'text' => $text, 'href' => $href ?? '/business/articles/'.$a?->id.'?account='.$account->id]);
    }

    public function valid(Notification $n): bool
    {
        if ($n->status === 'cancelled') {
            return false;
        }
        $account = Account::find($n->account_id);
        if (! $n->article_id) {
            return ($account?->login['status'] ?? '') !== 'ready';
        }
        $a = Article::find($n->article_id);
        if (! $a) {
            return false;
        }
        if (str_starts_with($n->event_key, 'preview:')) {
            return $n->event_key === 'preview:'.$a->id.':'.$a->revision && ! $a->started_at;
        }
        if (str_starts_with($n->event_key, 'issue:')) {
            return $a->state === 'attention' && str_ends_with($n->event_key, ':'.($a->issue['code'] ?? ''));
        }

        return str_starts_with($n->event_key, 'published:') ? $a->state === 'published' : $a->state === 'draft' && $a->settings['target'] === 'draft';
    }

    public function sendPending(): int
    {
        $sent = 0;
        foreach (Notification::where(fn ($q) => $q->where('status', 'queued')->orWhere(fn ($q) => $q->where('status', 'failed')->where('attempts', '<', 3)))->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))->orderBy('id')->limit(50)->get() as $pending) {
            DB::transaction(function () use ($pending, &$sent) {
                $n = Notification::whereKey($pending->id)->lockForUpdate()->firstOrFail();
                if (! in_array($n->status, ['queued', 'failed'], true) || ($n->status === 'failed' && $n->attempts >= 3)) {
                    return;
                }
                if (! $this->valid($n)) {
                    $n->update(['status' => 'cancelled']);

                    return;
                }
                $n->attempts++;
                try {
                    $this->send($n->title, $n->text."\n\n[打开内容工作台](".rtrim(config('app.frontend_url', config('app.url')), '/').$n->href.')');
                    $n->status = 'delivered';
                    $n->error = null;
                    $sent++;
                } catch (RuntimeException $e) {
                    $n->status = 'failed';
                    $n->error = $e->getMessage();
                    $n->next_attempt_at = now()->addMinute();
                }
                $n->save();
            });
        }

        return $sent;
    }

    public function send(string $title, string $text): void
    {
        if (! config('publisher.external_execution')) {
            throw new RuntimeException('本地环境未启用真实通知。');
        }
        $webhook = config('publisher.dingtalk_webhook');
        $secret = config('publisher.dingtalk_secret');
        $parts = is_string($webhook) ? parse_url($webhook) : [];
        if (! is_string($secret) || $secret === '' || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'oapi.dingtalk.com' || ($parts['path'] ?? '') !== '/robot/send') {
            throw new RuntimeException('钉钉机器人未配置或地址不正确。');
        }
        $timestamp = (string) (int) (microtime(true) * 1000);
        $sign = base64_encode(hash_hmac('sha256', $timestamp."\n".$secret, $secret, true));
        try {
            $send = fn () => Http::connectTimeout(5)->timeout(15)->withoutRedirecting()->post($webhook.'&'.http_build_query(['timestamp' => $timestamp, 'sign' => $sign]), ['msgtype' => 'markdown', 'markdown' => ['title' => $title, 'text' => $text]]);
            $response = class_exists(Telescope::class) ? Telescope::withoutRecording($send) : $send();
        } catch (\Throwable) {
            throw new RuntimeException('钉钉通知连接失败。');
        }
        if (! $response->successful() || $response->json('errcode') !== 0) {
            throw new RuntimeException('钉钉通知未确认送达。');
        }
    }
}
