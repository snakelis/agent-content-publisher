<?php

namespace App\Services\Business;

use App\Http\Requests\Business\PublisherRequest;
use Illuminate\Routing\Route;

class McpTools
{
    public const MAP = [
        'publisher_bootstrap' => ['GET', 'bootstrap', 'bootstrap'],
        'publisher_read_document' => ['GET', 'documents/{document}', 'document.get'],
        'publisher_read_context' => ['GET', 'accounts/{account}/context', 'account.context'],
        'publisher_update_account' => ['POST', 'accounts/{account}/settings', 'account.settings'],
        'publisher_list_articles' => ['GET', 'accounts/{account}/articles', 'article.list'],
        'publisher_get_article' => ['GET', 'accounts/{account}/articles/{article}', 'article.get'],
        'publisher_submit_article' => ['POST', 'accounts/{account}/articles', 'article.create'],
        'publisher_update_article' => ['POST', 'accounts/{account}/articles/{article}/settings', 'article.settings'],
        'publisher_resubmit_manuscript' => ['POST', 'accounts/{account}/articles/{article}/manuscript', 'article.manuscript'],
        'publisher_read_preview' => ['GET', 'accounts/{account}/articles/{article}/preview', 'article.preview'],
        'publisher_read_asset' => ['GET', 'accounts/{account}/articles/{article}/assets/{kind}', 'article.asset'],
        'publisher_article_action' => ['POST', 'accounts/{account}/articles/{article}/actions', 'article.action'],
        'publisher_delete_article' => ['DELETE', 'accounts/{account}/articles/{article}', 'article.delete'],
        'publisher_get_metrics' => ['GET', 'accounts/{account}/metrics', 'account.metrics'],
        'publisher_collect' => ['POST', 'accounts/{account}/collections', 'collection.create'],
        'publisher_sync_history' => ['POST', 'accounts/{account}/history-sync', 'history.create'],
        'publisher_list_operations' => ['GET', 'accounts/{account}/operations', 'operation.list'],
        'publisher_get_operation' => ['GET', 'accounts/{account}/operations/{execution}', 'operation.get'],
        'publisher_list_reviews' => ['GET', 'accounts/{account}/reviews', 'review.list'],
        'publisher_save_review' => ['POST', 'accounts/{account}/reviews', 'review.create'],
        'publisher_read_experience' => ['GET', 'experience', 'experience.get'],
        'publisher_update_experience' => ['PUT', 'experience', 'experience.update'],
    ];

    public function rules(string $method, string $op): array
    {
        $request = PublisherRequest::create('/', $method);
        $route = new Route([$method], '/', fn () => null);
        $route->defaults('operation', $op);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);

        return $request->rules();
    }

    public function schema(string $method, string $op): array
    {
        $properties = [];
        $required = [];
        foreach ($this->rules($method, $op) as $field => $rules) {
            if (str_contains($field, '.')) {
                continue;
            }
            $strings = array_map('strval', $rules);
            $type = in_array('integer', $strings, true) ? 'integer' : (in_array('boolean', $strings, true) ? 'boolean' : (in_array('array', $strings, true) || collect($strings)->contains(fn ($v) => str_starts_with($v, 'array:')) ? ($field === 'defaults' ? 'object' : 'array') : 'string'));
            $property = ['type' => in_array('nullable', $strings, true) ? [$type, 'null'] : $type];
            foreach ($strings as $rule) {
                if (str_starts_with($rule, 'in:')) {
                    $property['enum'] = str_getcsv(substr($rule, 3));
                }
                if ($type === 'integer' && str_starts_with($rule, 'min:')) {
                    $property['minimum'] = (int) substr($rule, 4);
                }
            }
            if ($field === 'defaults') {
                $property = ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
                foreach ($this->rules($method, $op) as $child => $childRules) {
                    if (str_starts_with($child, 'defaults.')) {
                        $property['properties'][substr($child, 9)] = ['type' => in_array('boolean', $childRules, true) ? 'boolean' : (in_array('integer', $childRules, true) ? 'integer' : 'string')];
                    }
                }
            } elseif ($type === 'array') {
                $property['items'] = ['type' => 'integer', 'minimum' => 1];
            }
            if (in_array('file', $strings, true)) {
                $property = ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'content_base64' => ['type' => 'string']], 'required' => ['name', 'content_base64'], 'additionalProperties' => false];
            }
            $properties[$field] = $property;
            if (! in_array('sometimes', $strings, true) && (in_array('required', $strings, true) || in_array('present', $strings, true))) {
                $required[] = $field;
            }
        }

        if ($op === 'article.action') {
            $properties['action']['enum'] = array_values(array_diff($properties['action']['enum'], ['confirm_import']));
            unset($properties['draft_id']);
        }

        return ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
    }

    public function list(): array
    {
        $tools = [];
        foreach (self::MAP as $name => [$method, $path, $op]) {
            $schema = $this->schema($method, $op);
            if (str_contains($path, '{article}')) {
                $schema['properties']['article_id'] = ['type' => 'integer', 'minimum' => 1];
                $schema['required'][] = 'article_id';
            }
            foreach (['document' => ['type' => 'string', 'enum' => ['rules', 'integration', 'architecture']], 'kind' => ['type' => 'string', 'enum' => ['word', 'cover']], 'operation_id' => ['type' => 'integer', 'minimum' => 1]] as $param => $rule) {
                if (str_contains($path, '{'.($param === 'operation_id' ? 'execution' : $param).'}')) {
                    $schema['properties'][$param] = $rule;
                    $schema['required'][] = $param;
                }
            }
            if ($method !== 'GET') {
                $schema['properties']['idempotency_key'] = ['type' => 'string', 'format' => 'uuid'];
                $schema['required'][] = 'idempotency_key';
            }
            if ($name === 'publisher_get_article') {
                $schema['properties']['events_page'] = ['type' => 'integer', 'minimum' => 1];
            }
            if ($name === 'publisher_get_metrics') {
                $schema['properties']['scope'] = ['type' => 'string', 'enum' => ['account', 'articles']];
                $schema['properties']['article_id'] = ['type' => 'integer', 'minimum' => 1];
                $schema['required'][] = 'scope';
            }
            if (in_array($name, ['publisher_save_review', 'publisher_list_reviews'], true)) {
                $schema['properties']['review_id'] = ['type' => 'integer', 'minimum' => 1];
                $schema['properties']['expected_revision'] = ['type' => 'integer', 'minimum' => 1];
            }
            $tools[] = ['name' => $name, 'description' => $op.($name === 'publisher_article_action' ? '：仅处理 pause/resume/deliver/publish/sync_publication/retry；重交用 publisher_resubmit_manuscript，采集用 publisher_collect。' : '').'：遵循最新规则、绑定公众号和实际允许动作；写入需幂等键。', 'inputSchema' => $schema, 'annotations' => ['readOnlyHint' => $method === 'GET', 'destructiveHint' => $method === 'DELETE', 'idempotentHint' => true, 'openWorldHint' => false]];
        }

        return $tools;
    }

    public function valid(mixed $value, array $schema): bool
    {
        $types = (array) ($schema['type'] ?? []);
        if ($value === null) {
            return in_array('null', $types, true);
        }
        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            return false;
        }
        if (in_array('object', $types, true)) {
            if (! is_array($value) || ($value !== [] && array_is_list($value)) || array_diff($schema['required'] ?? [], array_keys($value)) || array_diff(array_keys($value), array_keys($schema['properties']))) {
                return false;
            }
            foreach ($value as $key => $item) {
                if (! $this->valid($item, $schema['properties'][$key])) {
                    return false;
                }
            }

            return true;
        }
        if (in_array('array', $types, true)) {
            return is_array($value) && array_is_list($value) && collect($value)->every(fn ($v) => $this->valid($v, $schema['items']));
        }

        return (in_array('string', $types, true) && is_string($value))
            || (in_array('boolean', $types, true) && is_bool($value))
            || (in_array('integer', $types, true) && is_int($value) && $value >= ($schema['minimum'] ?? PHP_INT_MIN));
    }
}
