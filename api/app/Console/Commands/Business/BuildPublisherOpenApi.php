<?php

namespace App\Console\Commands\Business;

use App\Services\Business\McpTools;
use App\Support\Business\PublisherRoutes;
use Illuminate\Console\Command;
use Symfony\Component\Yaml\Yaml;

class BuildPublisherOpenApi extends Command
{
    protected $signature = 'publisher:openapi {--output= : 默认补充 storage/app/openapi.yaml}';

    protected $description = '从实际业务路由和 Form Request 规则补充 OpenAPI，不维护第二套手写参数';

    public function handle(McpTools $tools): int
    {
        $file = $this->option('output') ?: storage_path('app/openapi.yaml');
        if (! is_file($file)) {
            $this->error('请先运行 composer openapi 生成框架基础文档。');

            return self::FAILURE;
        }
        $schema = Yaml::parseFile($file);
        $schema['info']['version'] = config('publisher.contract_version');
        $schema['components']['securitySchemes']['publisherToken'] = ['type' => 'http', 'scheme' => 'bearer', 'description' => '单账号内容或执行器 PAT，不能冒用后台 Cookie 接口。'];
        foreach (['business', 'agent'] as $prefix) {
            foreach (PublisherRoutes::definitions() as $row) {
                [$method, $path, $op, $permission] = $row;
                if ($prefix === 'agent' && ($row[4] ?? false)) {
                    continue;
                }
                $input = $tools->schema($method, $op);
                $parameters = [];
                foreach ($input['properties'] as $field => &$property) {
                    if (in_array($field, ['word', 'cover'], true)) {
                        $property = ['type' => 'string', 'format' => 'binary'];
                    }
                    if (is_array($property['type'] ?? null)) {
                        $property['type'] = array_values(array_diff($property['type'], ['null']))[0];
                        $property['nullable'] = true;
                    }
                    if ($method === 'GET') {
                        $parameters[] = ['in' => 'query', 'name' => $field, 'schema' => $property];
                    }
                }
                unset($property);
                preg_match_all('/\{([^}]+)\}/', $path, $matches);
                foreach ($matches[1] as $parameter) {
                    $parameters[] = ['in' => 'path', 'name' => $parameter, 'required' => true, 'schema' => ['type' => in_array($parameter, ['document', 'kind'], true) ? 'string' : 'integer']];
                }
                if ($method !== 'GET') {
                    $parameters[] = ['in' => 'header', 'name' => 'Idempotency-Key', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid']];
                }
                $response = ['description' => '统一业务信封；202 仅表示已接受，请按 operation 或文章读取实际结果。', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ApiSuccessEnvelope']]]];
                $operation = ['operationId' => $prefix.'_'.str_replace('.', '_', $op), 'tags' => ['Publisher'], 'summary' => $op,
                    'description' => $prefix === 'business' ? '后台权限：'.$permission.'；记录归属另由 Policy 核对。' : '单账号内容 AI 能力，来源与账号由凭据决定。',
                    'security' => [[$prefix === 'business' ? 'sanctumSession' : 'publisherToken' => []]], 'parameters' => $parameters,
                    'responses' => ['200' => $response, '201' => $response, '202' => $response, '401' => ['description' => '未认证'], '403' => ['description' => '无权限或账号不匹配'], '409' => ['description' => '实际状态、revision 或请求键冲突'], '422' => ['description' => '参数或文件无效']]];
                if ($method !== 'GET' && $input['properties']) {
                    $media = isset($input['properties']['word']) || isset($input['properties']['cover']) ? 'multipart/form-data' : 'application/json';
                    $operation['requestBody'] = ['required' => true, 'content' => [$media => ['schema' => $input]]];
                }
                if ($op === 'article.asset' || $op === 'login.qr') {
                    $operation['responses']['200'] = ['description' => '认证保护的原文件，私有缓存，无令牌 URL。', 'content' => ['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]]];
                }
                $schema['paths']['/'.$prefix.'/'.$path][strtolower($method)] = $operation;
            }
        }
        $schema['paths']['/agent/bootstrap']['get'] = ['operationId' => 'publisher_bootstrap', 'tags' => ['Publisher'], 'summary' => '只读身份、绑定账号、规则与能力发现', 'security' => [['publisherToken' => []]], 'responses' => ['200' => ['description' => '实际绑定与能力']]];
        $schema['paths']['/agent/mcp']['post'] = ['operationId' => 'publisher_mcp', 'tags' => ['Publisher'], 'summary' => '私有 Streamable HTTP JSON-RPC，支持 2026-07-28 与 2025-11-25', 'security' => [['publisherToken' => []]], 'responses' => ['200' => ['description' => 'JSON-RPC 工具结果，业务状态在 structuredContent 中'], '202' => ['description' => '已接受的无响应通知'], '400' => ['description' => '协议版本、头或消息不符合约定']]];
        file_put_contents($file, Yaml::dump($schema, 30, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE));
        $this->info('已从实际路由与校验规则补充内容工作台业务接口。');

        return self::SUCCESS;
    }
}
