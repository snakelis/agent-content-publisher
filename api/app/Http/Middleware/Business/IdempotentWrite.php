<?php

namespace App\Http\Middleware\Business;

use App\Models\Business\Account;
use App\Models\Business\Article;
use App\Models\Business\RequestRecord;
use App\Support\Business\BusinessException;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class IdempotentWrite
{
    private const RETIRED_FIELDS = ['original', 'appreciation', 'author', 'originality_category', 'appreciation_account'];

    public function handle(Request $request, Closure $next)
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }
        // 旧请求可能直接命中历史回执，不经过表单校验。
        foreach (self::RETIRED_FIELDS as $field) {
            if ($request->has($field) || $request->has('defaults.'.$field)) {
                throw new BusinessException('validation_error', '此版本不支持原创声明或赞赏，请移除相关字段。', 422);
            }
        }
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || ! Str::isUuid($key)) {
            throw new BusinessException('validation_error', '写操作必须携带 UUID Idempotency-Key。', 422);
        }
        $fields = $request->except(array_keys($request->allFiles()));
        $sort = function (array &$value) use (&$sort) {
            ksort($value);
            foreach ($value as &$item) {
                if (is_array($item)) {
                    $sort($item);
                }
            }
        };
        $sort($fields);
        $files = [];
        foreach ($request->allFiles() as $name => $file) {
            if ($file instanceof UploadedFile && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                throw new BusinessException('payload_too_large', '上传文件超过服务器限制。', 413);
            }
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                throw new BusinessException('validation_error', '文件上传不完整。', 422);
            }
            $files[$name] = [$file->getClientOriginalName(), hash_file('sha256', $file->getRealPath())];
        }
        ksort($files);
        $fingerprint = hash('sha256', json_encode([$fields, $files], JSON_THROW_ON_ERROR));
        $scope = hash('sha256', $request->attributes->get('publisher_actor').'|'.$request->method().'|'.$request->path());
        $filesToClean = (object) ['paths' => []];
        $request->attributes->set('publisher_files', $filesToClean);
        try {
            return DB::transaction(function () use ($request, $next, $key, $scope, $fingerprint) {
                if ($id = $request->route('account')) {
                    Account::whereKey($id)->lockForUpdate()->firstOrFail();
                }
                RequestRecord::insertOrIgnore(['scope' => $scope, 'request_key' => $key, 'fingerprint' => $fingerprint, 'created_at' => now(), 'updated_at' => now()]);
                $record = RequestRecord::where('scope', $scope)->where('request_key', $key)->lockForUpdate()->firstOrFail();
                if ($record->fingerprint !== $fingerprint) {
                    throw new BusinessException('idempotency_conflict', '同一请求键不能携带不同内容。');
                }
                if ($record->response !== null) {
                    if ($record->article_id && Article::withTrashed()->find($record->article_id)?->trashed()) {
                        throw new BusinessException('article_deleted', '原请求对应的文章已删除，不会恢复。');
                    }
                    $body = $this->redact($record->response);
                    $body['meta']['idempotent_replay'] = true;

                    return response()->json($body, $record->http_status)->header('Cache-Control', 'no-store, private');
                }
                $response = $next($request);
                if ($response->getStatusCode() >= 400) {
                    throw new HttpResponseException($response);
                }
                $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
                $articleId = $body['data']['article']['id'] ?? ($request->route('article') ? (int) $request->route('article') : null);
                if (in_array($request->route('operation'), ['article.create', 'article.manuscript', 'article.settings'], true)) {
                    $articleId = $body['data']['id'] ?? $articleId;
                }
                $record->update(['response' => $this->redact($body), 'http_status' => $response->getStatusCode(), 'article_id' => $articleId]);

                return $response;
            });
        } catch (Throwable $e) {
            foreach ($filesToClean->paths as $path) {
                Storage::disk('local')->delete($path);
            }
            if ($e instanceof HttpResponseException) {
                return $e->getResponse();
            }
            throw $e;
        }
    }

    private function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (in_array($key, ['token', 'lease_token', 'content_base64', ...self::RETIRED_FIELDS], true)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value);
            }
        }

        return $data;
    }
}
