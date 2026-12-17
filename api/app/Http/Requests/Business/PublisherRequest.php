<?php

namespace App\Http\Requests\Business;

use App\Support\Business\BusinessException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PublisherRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['word' => 15, 'cover' => 8] as $field => $limit) {
            $file = $this->file($field);
            if ($file && (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($file->isValid() && $file->getSize() > $limit * 1024 * 1024))) {
                throw new BusinessException('payload_too_large', '文件超过允许大小。', 413);
            }
        }
    }

    public function rules(): array
    {
        $op = $this->route('operation');
        $common = [
            'expected_revision' => ['required', 'integer', 'min:1'],
            'reason' => ['sometimes', 'string', 'max:1000'],
        ];
        $article = [
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'target' => ['sometimes', Rule::in(['draft', 'publish'])],
            'wait_minutes' => ['sometimes', 'integer', 'min:0', 'max:525600'],
            'delivery_at' => ['sometimes', 'required', 'date', 'regex:/T.*(?:Z|[+-]\d\d:\d\d)$/'],
            'cover' => ['sometimes', 'file', 'max:8192'],
        ];
        $review = ['title' => ['required', 'string', 'max:255'], 'content' => ['required', 'string', 'max:200000'], 'article_ids' => ['present', 'array', 'max:100'], 'article_ids.*' => ['integer', 'distinct', 'min:1']];
        $rules = match ($op) {
            'article.create' => array_replace($article, ['title' => ['required', 'string', 'max:255'], 'word' => ['required', 'file', 'max:15360'], 'cover' => ['required', 'file', 'max:8192']]),
            'article.manuscript' => $article + $common + ['word' => ['required', 'file', 'max:15360']],
            'article.settings' => $article + $common,
            'article.delete' => $common,
            'article.action' => $common + ['action' => ['required', Rule::in(['pause', 'resume', 'deliver', 'publish', 'sync_publication', 'retry', 'confirm_import'])], 'delivery_at' => $article['delivery_at'], 'body_url' => ['sometimes', 'url:https', 'max:1024'], 'draft_id' => ['required_if:action,confirm_import', 'string', 'regex:/^\d{1,32}$/']],
            'account.create' => ['name' => ['required', 'string', 'max:255'], 'platform_identifier' => ['required', 'string', 'max:255', 'unique:pub_accounts,platform_identifier'], 'instructions' => ['sometimes', 'string', 'max:100000']],
            'account.settings' => $common + ['instructions' => ['sometimes', 'string', 'max:100000'], 'paused' => ['sometimes', 'boolean'], 'defaults' => ['sometimes', 'array:target,wait_minutes'], ...collect($article)->except(['title', 'delivery_at', 'cover'])->mapWithKeys(fn ($v, $k) => ['defaults.'.$k => $v])->all()],
            'collection.create' => ['scope' => ['required', Rule::in(['account', 'articles'])], 'article_ids' => ['required_if:scope,articles', 'array', 'min:1', 'max:100'], 'article_ids.*' => ['integer', 'distinct', 'min:1']],
            'history.create' => ['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']],
            'review.create' => $review,
            'review.update' => $review + $common,
            'experience.update' => ['content' => ['required', 'string', 'max:200000']] + $common,
            'client.create', 'worker.create' => ['name' => ['required', 'string', 'max:100']],
            default => [],
        };
        if ($this->isMethodSafe()) {
            $pagination = ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']];

            return match ($op) {
                'article.list' => $pagination + ['search' => ['sometimes', 'string', 'max:255'], 'state' => ['sometimes', Rule::in(['waiting', 'paused', 'running', 'draft', 'published', 'attention'])], 'source' => ['sometimes', Rule::in(['manual', 'ai', 'history'])]],
                'operation.list' => $pagination + ['kind' => ['sometimes', Rule::in(['draft', 'publish', 'login', 'history', 'article_metrics', 'account_metrics', 'reconcile_draft', 'reconcile_publish'])], 'status' => ['sometimes', Rule::in(['queued', 'leased', 'retry', 'attention', 'succeeded', 'cancelled'])]],
                'document.get' => ['section' => ['sometimes', 'string', 'max:200'], 'outline' => ['sometimes', 'boolean']],
                'experience.get' => ['summary' => ['sometimes', 'boolean'], 'offset' => ['sometimes', 'integer', 'min:0'], 'limit' => ['sometimes', 'integer', 'between:1,4000']],
                'account.list', 'review.list', 'client.list', 'notifications', 'article.events', 'article.metrics', 'account.metrics' => $pagination,
                default => [],
            };
        }

        return $rules;
    }
}
