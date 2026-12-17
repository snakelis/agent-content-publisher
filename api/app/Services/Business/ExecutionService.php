<?php

namespace App\Services\Business;

use App\Models\Business\Account;
use App\Models\Business\Article;
use App\Models\Business\Execution;
use App\Models\Business\Metric;
use App\Models\Business\Notification;
use App\Support\Business\BusinessException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExecutionService
{
    public const READS = ['reconcile_draft', 'reconcile_publish', 'history', 'article_metrics', 'account_metrics'];

    public const IMPORT_REVIEW = 'import_review_required';

    public const MANUAL_RETRY_ERRORS = ['editor_timeout', 'platform_unavailable', 'document_import_failed', 'import_control_missing', 'import_not_confirmed', 'title_failed', 'cover_upload_failed', 'cover_select_failed', 'settings_failed', 'import_images_missing', 'import_content_missing', 'import_tables_missing', 'import_empty_tables', 'import_styles_missing', 'import_invalid'];

    public const ERRORS = [
        'editor_timeout' => '编辑页超时，尚未提交。',
        'login_required' => '公众号登录已失效，请到账号页扫码。',
        'captcha' => '发表前遇到验证码，请在公众号人工发表后同步。',
        'document_import_failed' => '微信文档导入失败：平台提示“文档导入出错，请重试”，已停止后续操作，尚未保存草稿。',
        'import_control_missing' => '未找到唯一的微信文档上传入口，已停止导入，尚未保存草稿。',
        'import_not_confirmed' => '文档导入尚未确认完成：未在公众号正文中找到源稿内容，已停止后续操作。',
        'title_failed' => '正文已导入，但标题填写或回读核对失败，尚未保存草稿。',
        'cover_upload_failed' => '正文已导入，但封面上传到素材库未确认成功，尚未保存草稿。',
        'cover_select_failed' => '正文已导入，但封面选择或裁剪未完成，尚未保存草稿。',
        'settings_failed' => '无法确认原创声明和赞赏均已关闭，已停止操作，请人工核对。',
        'import_images_missing' => '源 Word 图片未在公众号正文中完整出现，已停止保存，请核对图片导入结果。',
        'import_content_missing' => '源 Word 正文未完整出现在公众号编辑区，已停止保存，请核对内容。',
        'import_tables_missing' => '源 Word 的有效表格内容未完整保留，已停止保存，请核对表格。',
        'import_empty_tables' => '公众号导入后新增多个空表格，已停止保存，请核对排版。',
        'import_styles_missing' => '源 Word 的标题、加粗等格式在公众号正文中全部丢失，已停止保存。',
        'import_invalid' => '导入核对未完成，已停止保存；请查看执行器诊断记录确认失败步骤。',
        'platform_unavailable' => '平台暂不可用，请检查执行器记录。',
        'metrics_not_ready' => '公众号尚未开放这篇文章的数据入口（新发表文章的数据通常在次日上午开放），请在后台统计可用后再次采集。',
        'metrics_identity_missing' => '已找到文章，但未取得内容分析的有效文章标识，尚未读取统计数据；请查看本次执行记录。',
        'identity_mismatch' => '实际登录公众号或文章身份不匹配，已停止操作。',
        'publication_identity_missing' => '已读取公众号发表列表，但没有本篇草稿与正式文章的可靠关联。请到公众号后台核对；若已发表，在文章详情的「重试发表结果核对」中填写正式正文链接。不会再次发表。',
        'not_found' => '未找到本篇可靠平台结果，请人工核对。',
        'result_unknown' => '尚未确认是否成功，仅可只读同步，不能再次提交。',
    ];

    public function enqueue(Account $account, string $kind, ?Article $a = null, array $extra = []): Execution
    {
        $query = Execution::where('account_id', $account->id)->where('kind', $kind)->whereIn('status', ['queued', 'leased', 'retry']);
        $a ? $query->where('article_id', $a->id) : $query->whereNull('article_id');
        if ($existing = $query->first()) {
            if ($existing->input['parameters'] === $extra) {
                return $existing;
            }
            throw new BusinessException('action_not_allowed', '同类操作正在进行，请等待现有结果。');
        }

        return Execution::create([
            'account_id' => $account->id, 'article_id' => $a?->id, 'kind' => $kind, 'available_at' => now(),
            'input' => ['revision' => $a?->revision, 'title' => $a?->title,
                'assets' => $a?->assets, 'draft_id' => $a?->draft_id, 'article_id' => $a?->platform_article_id,
                'body_url' => $a?->body_url, 'parameters' => $extra],
        ])->refresh();
    }

    public function tick(): array
    {
        $queued = 0;
        foreach (Account::orderBy('id')->get() as $account) {
            DB::transaction(function () use ($account, &$queued) {
                $account = Account::whereKey($account->id)->lockForUpdate()->firstOrFail();
                foreach (Execution::where('account_id', $account->id)->where('status', 'leased')->where('lease_expires_at', '<', now())->lockForUpdate()->get() as $expired) {
                    $expired->status = 'attention';
                    $expired->lease_hash = null;
                    $expired->save();
                    $this->fail($expired, $expired->phase === 'not_submitted' ? 'editor_timeout' : 'result_unknown', $expired->phase !== 'not_submitted');
                }
                if ($account->paused) {
                    return;
                }
                if (config('publisher.external_execution') && ($account->login['status'] ?? '') === 'ready'
                    && Carbon::parse($account->login['checked_at'] ?? '1970-01-01')->lte(now()->subHour())
                    && $account->last_worker_seen_at?->gte(now()->subSeconds(config('publisher.worker_timeout')))
                    && ! Execution::where('account_id', $account->id)->where('kind', 'login')->whereIn('status', ['queued', 'leased', 'retry'])->exists()) {
                    $this->enqueue($account, 'login', extra: ['check_only' => true]);
                }
                $due = Article::where('account_id', $account->id)->where('paused', false)->where('delivery_at', '<=', now())
                    ->where(fn ($q) => $q->where('state', 'waiting')->orWhere(fn ($q) => $q->where('state', 'draft')->where('settings->target', 'publish')))
                    ->orderBy('delivery_at')->orderBy('id')->lockForUpdate()->get([
                        'id', 'account_id', 'revision', 'title', 'settings', 'assets', 'draft_id', 'platform_article_id',
                        'body_url', 'state', 'action', 'started_at', 'issue',
                    ]);
                foreach ($due as $a) {
                    $this->startDelivery($account, $a);
                    $queued++;
                }
            });
        }
        Cache::put('publisher:scheduler_seen_at', now()->toISOString(), 300);

        return ['queued' => $queued];
    }

    public function startDelivery(Account $account, Article $a): Execution
    {
        if (($a->issue['code'] ?? null) === self::IMPORT_REVIEW) {
            throw new BusinessException('action_not_allowed', $a->issue['message']);
        }
        $kind = $a->draft_id ? 'publish' : 'draft';
        $e = $this->enqueue($account, $kind, $a);
        $a->state = 'running';
        $a->action = $kind === 'publish' ? 'publish' : 'import';
        $a->started_at ??= now();
        $a->issue = null;
        $a->save();
        app(ArticleService::class)->event($a, $kind === 'publish' ? '已排队发表公众号草稿，等待执行器接手。' : '已排队存公众号草稿，等待执行器接手。');

        return $e;
    }

    public function available(Account $account)
    {
        return Execution::where('account_id', $account->id)->whereIn('status', ['queued', 'retry'])->where('available_at', '<=', now())
            ->when($account->paused, fn ($q) => $q->whereIn('kind', [...self::READS, 'login']))
            ->where(function ($q) {
                $q->whereNull('article_id')->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('pub_articles')->whereColumn('pub_articles.id', 'pub_executions.article_id')->where(function ($sub) {
                    $sub->whereNull('deleted_at')->orWhereIn('pub_executions.kind', ['reconcile_draft', 'reconcile_publish']);
                })->where(fn ($sub) => $sub->whereNotIn('pub_executions.kind', ['draft', 'publish'])
                    ->orWhereNull('pub_articles.issue')->orWhere('pub_articles.issue->code', '!=', self::IMPORT_REVIEW)));
            })->orderByRaw("CASE WHEN kind = 'login' THEN 0 ELSE 1 END")->orderBy('available_at')->orderBy('id');
    }

    public function claim(Account $account, int $id, int $tokenId): array
    {
        return DB::transaction(function () use ($account, $id, $tokenId) {
            $account = Account::whereKey($account->id)->lockForUpdate()->firstOrFail();
            if (Execution::where('account_id', $account->id)->where('status', 'leased')->exists()) {
                throw new BusinessException('action_not_allowed', '当前公众号已有执行中的操作。');
            }
            $e = $this->available($account)->whereKey($id)->lockForUpdate()->firstOrFail();
            $lease = Str::random(64);
            $e->update(['status' => 'leased', 'attempt' => $e->attempt + 1, 'lease_hash' => hash('sha256', $lease), 'worker_token_id' => $tokenId, 'lease_expires_at' => now()->addSeconds(config('publisher.lease_seconds'))]);
            if ($e->article_id && in_array($e->kind, ['draft', 'publish'], true)) {
                Article::whereKey($e->article_id)->update(['state' => 'running', 'issue' => null]);
            }
            $input = $e->input;
            unset($input['settings']);
            $input['parameters'] = (object) ($input['parameters'] ?? []);
            $input['assets'] = collect($e->input['assets'] ?? [])->map(function ($asset, $kind) use ($e, $account) {
                unset($asset['path']);

                return $asset + ['download_url' => '/api/v1/worker/accounts/'.$account->id.'/executions/'.$e->id.'/assets/'.$kind];
            })->all();

            return ['id' => (int) $e->id, 'kind' => $e->kind, 'attempt' => $e->attempt, 'lease_token' => $lease, 'lease_expires_at' => $e->lease_expires_at->toISOString(), 'phase' => $e->phase, 'input' => $input,
                'account' => ['id' => (int) $account->id, 'name' => $account->name, 'platform_identifier' => $account->platform_identifier]];
        });
    }

    public function leased(Account $account, int $id, array $input, int $tokenId): Execution
    {
        $e = Execution::where('account_id', $account->id)->lockForUpdate()->findOrFail($id);
        if ($e->worker_token_id !== $tokenId || $e->attempt !== (int) ($input['attempt'] ?? 0)
            || ! is_string($input['lease_token'] ?? null) || ! hash_equals($e->lease_hash ?? '', hash('sha256', $input['lease_token']))) {
            throw new BusinessException('action_not_allowed', '执行凭条已失效，不能覆盖当前结果。');
        }

        return $e;
    }

    public function checkpoint(Account $account, int $id, array $input, int $tokenId): array
    {
        return DB::transaction(function () use ($account, $id, $input, $tokenId) {
            $account = Account::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $e = $this->leased($account, $id, $input, $tokenId);
            if ($e->status !== 'leased' || $e->lease_expires_at->isPast()) {
                throw new BusinessException('action_not_allowed', '执行租约已过期。');
            }
            if (! in_array($e->kind, ['draft', 'publish'], true)) {
                return ['permitted' => true];
            }
            $a = Article::withTrashed()->lockForUpdate()->findOrFail($e->article_id);
            if ($a->trashed() || $a->revision !== $e->input['revision'] || ($a->issue['code'] ?? null) === self::IMPORT_REVIEW) {
                $e->update(['status' => 'cancelled']);

                return ['permitted' => false, 'reason' => 'article_invalidated'];
            }
            if ($e->phase !== 'not_submitted') {
                return ['permitted' => false, 'reason' => 'submission_already_started'];
            }
            if ($account->paused || $a->paused) {
                $e->update(['status' => 'queued', 'lease_hash' => null]);
                $a->update(['state' => $a->draft_id ? 'draft' : 'waiting']);

                return ['permitted' => false, 'reason' => 'paused'];
            }
            if (isset($input['import_review'])) {
                abort_unless($e->kind === 'draft', 422);
                $e->input = array_replace($e->input, ['import_review' => $input['import_review']]);
            }
            $e->update(['phase' => 'submission_started', 'submitted_at' => now()]);

            return ['permitted' => true];
        });
    }

    public function result(Account $account, int $id, array $input, int $tokenId): Execution
    {
        return DB::transaction(function () use ($account, $id, $input, $tokenId) {
            $account = Account::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $e = $this->leased($account, $id, $input, $tokenId);
            $receipt = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
            if (($e->result['_receipt'] ?? null) === $receipt) {
                return $e;
            }
            if ($e->status !== 'leased' || $e->lease_expires_at->isPast()) {
                throw new BusinessException('action_not_allowed', '此执行已结束或过期，拒绝不同回执。');
            }
            $result = $input['result'] ?? [];
            $review = $e->input['import_review'] ?? $e->input['parameters']['import_review'] ?? null;
            $needsReview = $input['status'] === 'needs_review';
            if (! in_array($input['status'], ['succeeded', 'needs_review'], true)) {
                if ($e->phase === 'submission_started' && $input['phase'] === 'not_submitted') {
                    throw new BusinessException('submission_unknown', '已有提交迹象，不能回退为未提交。');
                }
                $e->result = ['_receipt' => $receipt];
                if ($e->kind === 'draft' && $review !== null && $e->phase === 'submission_started'
                    && $input['phase'] === 'unknown' && ($result['account_identifier'] ?? null) === $account->platform_identifier
                    && is_string($candidate = $result['unverified_draft_id'] ?? null) && preg_match('/^\d{1,32}$/D', $candidate)) {
                    $e->result += ['unverified_draft_id' => $candidate];
                }
                $this->fail($e, $input['error_code'] ?? 'platform_unavailable', $input['phase'] !== 'not_submitted' || $e->phase !== 'not_submitted');

                return $e->fresh();
            }
            if ($needsReview !== ($e->kind === 'draft' && $review !== null) || ($needsReview && $input['phase'] !== 'confirmed')) {
                throw ValidationException::withMessages(['status' => '存稿回执的人工确认标记必须与提交检查点一致。']);
            }
            if (($result['account_identifier'] ?? '') !== $account->platform_identifier) {
                throw ValidationException::withMessages(['result.account_identifier' => '必须核对实际登录公众号身份。']);
            }
            $a = $e->article_id ? Article::withTrashed()->lockForUpdate()->findOrFail($e->article_id) : null;
            if (in_array($e->kind, ['draft', 'publish'], true) && $e->phase !== 'submission_started' && ! ($e->kind === 'publish' && ($result['already_published'] ?? false) === true)) {
                throw new BusinessException('action_not_allowed', '缺少本次提交检查点，不能确认平台写入。');
            }
            $reviewIssue = null;
            if (in_array($e->kind, ['draft', 'reconcile_draft'], true)) {
                if (! is_string($result['draft_id'] ?? null) || ! preg_match('/^\d{1,32}$/', $result['draft_id']) || empty($result['drafted_at'])) {
                    throw ValidationException::withMessages(['result' => '存稿成功必须有平台草稿身份与实际时间。']);
                }
                if ($review !== null) {
                    if ($e->kind === 'reconcile_draft' && $result['draft_id'] !== ($e->input['draft_id'] ?? $e->input['parameters']['unverified_draft_id'] ?? null)) {
                        throw ValidationException::withMessages(['result.draft_id' => '只读核对必须匹配已知的草稿身份。']);
                    }
                    $reviewIssue = ['code' => self::IMPORT_REVIEW, 'retryable' => false,
                        'message' => "草稿已保留，待人工确认。源 Word 第 {$review['paragraph']} 个非空段落未按顺序完整匹配（含表格文字；源稿 {$review['source_chars']} 字符、编辑区 {$review['editor_chars']} 字符，均已去空白）。请到公众号草稿箱按完整标题和保存时间预览；无误后回系统确认并安排发表。",
                        'href' => '/business/articles/'.$a->id.'?account='.$a->account_id];
                }
                $a->draft_id = $result['draft_id'];
                $a->drafted_at = $this->time($result['drafted_at']);
                $a->state = $reviewIssue ? 'attention' : 'draft';
                $a->issue = $reviewIssue;
                $a->save();
                if (! $a->trashed() && $reviewIssue) {
                    app(NotificationService::class)->issue($account, $a, self::IMPORT_REVIEW, $reviewIssue['message']);
                } elseif (! $a->trashed() && $a->settings['target'] === 'draft') {
                    app(NotificationService::class)->completed($a);
                }
            } elseif (in_array($e->kind, ['publish', 'reconcile_publish'], true)) {
                $this->publication($a, $result, $e);
            } elseif ($e->kind === 'history') {
                $this->history($account, $e, $result);
            } elseif (in_array($e->kind, ['article_metrics', 'account_metrics'], true)) {
                $this->metrics($account, $a, $e, $result);
            } elseif ($e->kind === 'login') {
                if (($result['logged_in'] ?? null) !== true) {
                    throw ValidationException::withMessages(['result' => '登录成功必须有实际登录证据。']);
                }
                $account->update(['login' => ['status' => 'ready', 'checked_at' => now()->toISOString()]]);
                Notification::where('account_id', $account->id)->where('event_key', 'like', 'login:%')->whereIn('status', ['queued', 'failed'])->update(['status' => 'cancelled']);
                Execution::where('account_id', $account->id)->where('kind', '!=', 'login')->where('error_code', 'login_required')->where('phase', 'not_submitted')->where('status', 'attention')->update(['status' => 'queued', 'available_at' => now()]);
            }
            if ($a && ! $a->trashed()) {
                app(ArticleService::class)->event($a, $reviewIssue ? '异常草稿已确认保存，等待人工核对正文。' : '平台操作已确认：'.$e->kind.'。');
            }
            $e->update(['status' => $reviewIssue ? 'attention' : 'succeeded', 'phase' => 'confirmed', 'result' => ['_receipt' => $receipt] + $result,
                'error_code' => $reviewIssue['code'] ?? null, 'error' => $reviewIssue['message'] ?? null]);

            return $e;
        });
    }

    private function time(string $value): Carbon
    {
        if (! preg_match('/T.*(?:Z|[+-]\d\d:\d\d)$/', $value)) {
            throw ValidationException::withMessages(['result' => '实际时间必须包含时区。']);
        }
        try {
            return Carbon::parse($value)->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['result' => '平台实际时间无效。']);
        }
    }

    public function publicationKey(string $url): string
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'mp.weixin.qq.com' || isset($parts['user']) || isset($parts['port'])) {
            throw ValidationException::withMessages(['body_url' => '必须为可信微信公众号正文链接。']);
        }
        if (preg_match('~^/s/([A-Za-z0-9_-]+)$~', $parts['path'] ?? '', $m)) {
            return hash('sha256', '/s/'.$m[1]);
        }
        parse_str($parts['query'] ?? '', $query);
        if (($parts['path'] ?? '') === '/s' && isset($query['__biz'], $query['mid'], $query['idx']) && ctype_digit((string) $query['mid']) && ctype_digit((string) $query['idx'])) {
            return hash('sha256', $query['__biz'].':'.$query['mid'].':'.$query['idx']);
        }
        throw ValidationException::withMessages(['body_url' => '无法识别正文身份。']);
    }

    private function publication(Article $a, array $r, Execution $e): void
    {
        $draftId = $e->input['draft_id'];
        $requestedLink = $e->input['parameters']['body_url'] ?? null;
        $linkMatch = $e->kind === 'reconcile_publish' && $requestedLink && ($r['match_method'] ?? null) === 'link' && empty($r['draft_id']);
        if (! is_string($r['article_id'] ?? null) || ! preg_match('/^[A-Za-z0-9_:-]{1,128}$/', $r['article_id'])
            || ! is_string($r['body_url'] ?? null) || ! $draftId || (! $linkMatch && ($r['draft_id'] ?? null) !== $draftId)) {
            throw ValidationException::withMessages(['result' => '发表确认必须核对本篇草稿或明确提供的正文链接及文章身份。']);
        }
        $key = $this->publicationKey($r['body_url']);
        if (($requestedLink && $this->publicationKey($requestedLink) !== $key)
            || ($a->publication_key && $a->publication_key !== $key)
            || ($a->platform_article_id && $a->platform_article_id !== $r['article_id'])) {
            throw ValidationException::withMessages(['result' => '平台结果与本篇指定的文章身份不一致。']);
        }
        if (isset($r['published_at']) && ! is_string($r['published_at'])) {
            throw ValidationException::withMessages(['result' => '平台实际时间无效。']);
        }
        $at = isset($r['published_at']) ? $this->time($r['published_at']) : null;
        $date = $r['published_date'] ?? $at?->copy()->setTimezone('Asia/Shanghai')->toDateString();
        if (! is_string($date) || ! preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) || $date > now('Asia/Shanghai')->toDateString()
            || ($at && $date !== $at->copy()->setTimezone('Asia/Shanghai')->toDateString())) {
            throw ValidationException::withMessages(['result' => '发表确认必须有有效的平台实际日期，不能编造时间。']);
        }
        $conflict = Article::withTrashed()->where('account_id', $a->account_id)->whereKeyNot($a->id)->where(fn ($q) => $q->where('publication_key', $key)->orWhere('platform_article_id', $r['article_id']))->exists();
        if ($conflict) {
            throw new BusinessException('action_not_allowed', '平台结果已属于其他文章，不能重复登记。');
        }
        $a->update(['platform_article_id' => $r['article_id'], 'body_url' => $r['body_url'], 'publication_key' => $key, 'published_at' => $at, 'published_date' => $date, 'time_precision' => $at ? 'exact' : 'date', 'state' => 'published', 'issue' => null]);
        if (! $a->trashed()) {
            app(NotificationService::class)->completed($a);
        }
    }

    private function fail(Execution $e, string $code, bool $unknown): void
    {
        $code = array_key_exists($code, self::ERRORS) ? $code : 'platform_unavailable';
        $a = $e->article_id ? Article::withTrashed()->find($e->article_id) : null;
        $account = Account::findOrFail($e->account_id);
        $isReconcile = in_array($e->kind, ['reconcile_draft', 'reconcile_publish'], true);
        if ($isReconcile) {
            $e->checks++;
        }
        $retry = ! $unknown && ! $isReconcile && ! ($e->input['parameters']['check_only'] ?? false)
            && $code === 'editor_timeout' && $e->retries < 2 && ! $a?->trashed();
        if ($unknown && in_array($e->kind, ['draft', 'publish'], true)) {
            $e->phase = 'unknown';
            $e->status = 'attention';
            $extra = array_intersect_key($e->input, ['import_review' => true]) + array_intersect_key($e->result ?? [], ['unverified_draft_id' => true]);
            if ($e->kind === 'publish') {
                $extra['publication_submitted_at'] = $e->submitted_at?->toISOString() ?? now()->toISOString();
            }
            $check = $this->enqueue($account, $e->kind === 'draft' ? 'reconcile_draft' : 'reconcile_publish', $a, $extra);
            $check->update(['available_at' => now()->addMinute()]);
        } elseif ($isReconcile && $e->checks < ($e->kind === 'reconcile_publish' ? 5 : 3)
            && ! ($e->kind === 'reconcile_publish' && $code === 'publication_identity_missing')) {
            $e->status = 'retry';
            $e->available_at = now()->addMinute();
            if ($e->kind === 'reconcile_publish' && $e->checks >= 3) {
                $started = Carbon::parse($e->input['parameters']['publication_submitted_at'] ?? $e->created_at);
                $e->available_at = $started->addMinutes($e->checks === 3 ? 5 : 10)->max(now());
            }
        } else {
            $e->status = $retry ? 'retry' : 'attention';
            if ($retry) {
                $e->retries++;
                $e->available_at = now()->addMinute();
            }
        }
        $e->error_code = $unknown ? 'result_unknown' : $code;
        $e->error = self::ERRORS[$e->error_code];
        if ($e->kind === 'login' && $code === 'captcha') {
            $e->error = '登录核验遇到验证码或环境验证，请到公众号后台处理后重新检查登录。';
        }
        $e->save();
        if ($code === 'login_required' && ($account->login['status'] ?? '') !== 'expired') {
            $account->update(['login' => ['status' => 'expired', 'checked_at' => now()->toISOString(), 'error_code' => $code, 'error' => self::ERRORS[$code]]]);
        }
        if ($e->kind === 'login' && ! ($code === 'login_required' && ($e->input['parameters']['check_only'] ?? false))) {
            $account->update(['login' => ['status' => 'failed', 'checked_at' => now()->toISOString(), 'error_code' => $e->error_code, 'error' => $e->error]]);
        }
        if ($code === 'login_required' || $e->kind === 'login') {
            app(NotificationService::class)->issue($account, null, $code, $e->error);
        }
        if (in_array($e->kind, ['article_metrics', 'account_metrics'], true)) {
            Metric::firstOrCreate(['execution_id' => $e->id, 'target_key' => $a ? 'article:'.$a->id : 'account'], ['account_id' => $account->id, 'article_id' => $a?->id, 'collected_at' => now(), 'error' => $e->error]);

            return;
        }
        if ($a && ! $a->trashed() && in_array($e->kind, ['draft', 'publish', 'reconcile_draft', 'reconcile_publish'], true)) {
            $a->update(['state' => 'attention', 'issue' => ['code' => $e->error_code, 'message' => $e->error, 'retryable' => ! $unknown && ! $isReconcile && in_array($code, self::MANUAL_RETRY_ERRORS, true), 'href' => $code === 'login_required' ? '/business/accounts?account='.$a->account_id : '/business/articles/'.$a->id.'?account='.$a->account_id]]);
            app(ArticleService::class)->event($a, $e->error);
            app(NotificationService::class)->issue($account, $a, $e->error_code, $e->error);
        }
    }

    private function history(Account $account, Execution $e, array $result): void
    {
        if (! is_array($result['articles'] ?? null) || ($result['complete'] ?? false) !== true) {
            throw ValidationException::withMessages(['result' => '历史同步必须完整翻页并明确范围。']);
        }
        foreach ($result['articles'] as $row) {
            $key = $this->publicationKey($row['body_url'] ?? '');
            if (empty($row['article_id']) || empty($row['title']) || empty($row['published_date'])) {
                throw ValidationException::withMessages(['result' => '历史文章缺少可靠身份或日期。']);
            }
            $date = $row['published_date'];
            if (! preg_match('/^\d{4}-\d\d-\d\d$/', $date) || $date < $e->input['parameters']['from'] || $date > $e->input['parameters']['to']) {
                throw ValidationException::withMessages(['result' => '历史文章不在请求的完整日期范围内。']);
            }
            $existing = Article::withTrashed()->where('account_id', $account->id)->where(fn ($q) => $q->where('publication_key', $key)->orWhere('platform_article_id', $row['article_id']))->first();
            if ($existing) {
                continue;
            }
            Article::create(['account_id' => $account->id, 'actor' => 'system:history', 'source' => 'history', 'title' => mb_substr($row['title'], 0, 255), 'settings' => ['target' => 'publish', 'wait_minutes' => 0], 'state' => 'published', 'platform_article_id' => $row['article_id'], 'body_url' => $row['body_url'], 'publication_key' => $key, 'published_date' => $date, 'time_precision' => isset($row['published_at']) ? 'exact' : 'date', 'published_at' => isset($row['published_at']) ? $this->time($row['published_at']) : null]);
        }
    }

    private function metrics(Account $account, ?Article $a, Execution $e, array $r): void
    {
        if ($a && (($r['article_id'] ?? null) !== $a->platform_article_id || $this->publicationKey($r['body_url'] ?? '') !== $a->publication_key)) {
            throw ValidationException::withMessages(['result' => '采集结果的文章身份与本篇不匹配。']);
        }
        if (! is_array($r['values'] ?? null) || ! is_array($r['missing'] ?? null) || empty($r['collected_at']) || empty($r['period_label']) || ($r['source'] ?? '') !== 'wechat_backend') {
            throw ValidationException::withMessages(['result' => '指标需要实际概览、缺值、采集时间和统计口径。']);
        }
        $allowed = $a ? ['readers', 'likes', 'shares', 'favorites', 'comments'] : ['followers', 'original_articles', 'total_reads', 'reads_30d', 'yesterday_reads', 'yesterday_shares', 'yesterday_new_followers'];
        $values = [];
        foreach ($allowed as $key) {
            $v = $r['values'][$key] ?? null;
            if ($v !== null && (! is_int($v) || $v < 0)) {
                throw ValidationException::withMessages(['result.values' => '指标必须为非负整数或 null。']);
            }
            $values[$key] = $v;
        }
        Metric::firstOrCreate(['execution_id' => $e->id, 'target_key' => $a ? 'article:'.$a->id : 'account'], ['account_id' => $account->id, 'article_id' => $a?->id, 'collected_at' => $this->time($r['collected_at']), 'data' => ['values' => $values, 'period_label' => $r['period_label'], 'period_from' => $r['period_from'] ?? null, 'period_to' => $r['period_to'] ?? null, 'source' => 'wechat_backend'], 'missing' => $r['missing']]);
    }

    public function operation(Execution $e, bool $includeResult = true): array
    {
        $result = $includeResult ? $e->result : null;
        if (is_array($result)) {
            unset($result['_receipt'], $result['unverified_draft_id']);
        }

        $kinds = ['draft' => '保存草稿', 'publish' => '正式发表', 'login' => '账号登录', 'history' => '同步历史文章', 'article_metrics' => '文章数据采集', 'account_metrics' => '账号数据采集', 'reconcile_draft' => '核对草稿', 'reconcile_publish' => '核对发表'];
        $statuses = ['queued' => '排队中', 'leased' => '执行中', 'retry' => '等待重试', 'succeeded' => '已完成', 'attention' => '需要处理', 'cancelled' => '已取消'];
        $article = $e->article_id ? ($e->relationLoaded('article') ? $e->article : $e->article()->withTrashed()->first()) : null;

        return ['id' => (int) $e->id, 'kind' => $e->kind, 'kind_label' => $e->kind === 'login' && ($e->input['parameters']['check_only'] ?? false) ? '登录巡检' : ($kinds[$e->kind] ?? $e->kind),
            'status' => $e->status, 'status_label' => $statuses[$e->status] ?? $e->status,
            'phase' => $e->phase, 'attempt' => $e->attempt, 'error_code' => $e->error_code,
            'created_at' => $e->created_at?->toISOString(), 'updated_at' => $e->updated_at?->toISOString(),
            'article_title' => $article?->title, 'article_href' => $article && ! $article->trashed() ? '/business/articles/'.$article->id.'?account='.$e->account_id : null, 'article_id' => $e->article_id ? (int) $e->article_id : null, 'error' => $e->error, 'result' => $result, 'href' => '/api/v1/'.(request()->is('api/v1/agent/*') ? 'agent' : 'business').'/accounts/'.$e->account_id.'/operations/'.$e->id];
    }
}
