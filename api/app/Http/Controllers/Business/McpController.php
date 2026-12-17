<?php

namespace App\Http\Controllers\Business;

use App\Models\Business\Article;
use App\Services\Business\McpTools;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\StreamedResponse;

class McpController
{
    private const MODERN = '2026-07-28';

    private const LEGACY = '2025-11-25';

    public function __invoke(Request $request, McpTools $tools)
    {
        if (($origin = $request->header('Origin')) && ! in_array($origin, config('publisher.mcp_origins'), true)) {
            return response()->json(['error' => '不允许此 Origin。'], 403);
        }
        if (! str_contains($request->header('Content-Type', ''), 'application/json')) {
            return response()->json(['error' => '需要 application/json。'], 415);
        }
        try {
            $message = json_decode($request->getContent(), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error(null, -32700, 'Parse error');
        }
        if (! is_array($message) || array_is_list($message) || ($message['jsonrpc'] ?? '') !== '2.0' || ! is_string($message['method'] ?? null) || (array_key_exists('id', $message) && ! is_int($message['id']) && ! is_string($message['id']))) {
            return $this->error(null, -32600, 'Invalid Request');
        }
        $id = $message['id'] ?? null;
        $method = $message['method'];
        $params = $message['params'] ?? [];
        if (! is_array($params)) {
            return $this->error($id, -32602, 'Invalid params');
        }
        $version = $request->header('MCP-Protocol-Version') ?? ($params['_meta']['io.modelcontextprotocol/protocolVersion'] ?? ($method === 'initialize' ? self::LEGACY : self::MODERN));
        if (! in_array($version, [self::MODERN, self::LEGACY], true)) {
            return $this->error($id, -32022, 'Unsupported protocol version', 400, ['supported' => [self::MODERN, self::LEGACY], 'requested' => $version]);
        }
        $modern = $version === self::MODERN;
        if ($modern && (! $request->header('MCP-Protocol-Version') || $request->header('Mcp-Method') !== $method || ($method === 'tools/call' && $request->header('Mcp-Name') !== ($params['name'] ?? null)))) {
            return $this->error($id, -32020, 'Required MCP header missing or mismatched', 400);
        }
        if ($modern && (($params['_meta']['io.modelcontextprotocol/protocolVersion'] ?? '') !== $version || ! isset($params['_meta']['io.modelcontextprotocol/clientCapabilities']))) {
            return $this->error($id, -32602, 'Missing per-request protocol metadata', 400);
        }
        if (isset($params['_meta']['io.modelcontextprotocol/protocolVersion']) && $params['_meta']['io.modelcontextprotocol/protocolVersion'] !== $version) {
            return $this->error($id, -32020, 'Protocol header mismatch', 400);
        }
        if ($id === null) {
            return response('', 202);
        }
        $server = ['name' => 'publisher-lightweight', 'version' => config('publisher.contract_version')];
        if ($method === 'server/discover') {
            return $this->result($id, ['supportedVersions' => [self::MODERN, self::LEGACY], 'capabilities' => ['tools' => (object) []], 'instructions' => '先调用 publisher_bootstrap，按 document_catalog 只读 required 文档；经验先读 summary，上下文为轻量摘要，接口参数按需读 integration 章节。', 'ttlMs' => 60000, 'cacheScope' => 'private'], true);
        }
        if ($method === 'initialize' && ! $modern) {
            if (! in_array($params['protocolVersion'] ?? '', [self::LEGACY], true)) {
                return $this->error($id, -32602, 'Unsupported initialize version');
            }

            return $this->result($id, ['protocolVersion' => self::LEGACY, 'capabilities' => ['tools' => (object) []], 'serverInfo' => $server], false);
        }
        if ($method === 'ping') {
            return $this->result($id, [], $modern);
        }
        if ($method === 'tools/list') {
            return $this->result($id, ['tools' => $tools->list(), ...($modern ? ['ttlMs' => 60000, 'cacheScope' => 'private'] : [])], $modern);
        }
        if ($method !== 'tools/call') {
            return $this->error($id, -32601, 'Method not found', $modern ? 404 : 200);
        }
        $name = $params['name'] ?? null;
        $tool = is_string($name) ? collect($tools->list())->firstWhere('name', $name) : null;
        $args = $params['arguments'] ?? [];
        if (! $tool || ! $tools->valid($args, $tool['inputSchema'])) {
            return $this->error($id, -32602, 'Unknown tool or invalid arguments');
        }
        $tempFiles = [];
        try {
            [$httpMethod, $path] = McpTools::MAP[$name];
            if ($name === 'publisher_get_article' && isset($args['events_page'])) {
                $path .= '/events';
                $args['page'] = $args['events_page'];
                unset($args['events_page']);
            }
            if ($name === 'publisher_get_metrics' && $args['scope'] === 'articles') {
                if (! isset($args['article_id'])) {
                    return $this->error($id, -32602, 'article_id required');
                }
                $path = 'accounts/{account}/articles/{article}/metrics';
            }
            if (in_array($name, ['publisher_list_reviews', 'publisher_save_review'], true) && isset($args['review_id'])) {
                $path .= '/{review}';
                $httpMethod = $name === 'publisher_save_review' ? 'PUT' : 'GET';
            }
            $bound = $request->attributes->get('publisher_client')->account_id;
            foreach (['account' => $bound, 'article' => $args['article_id'] ?? null, 'execution' => $args['operation_id'] ?? null, 'document' => $args['document'] ?? null, 'kind' => $args['kind'] ?? null, 'review' => $args['review_id'] ?? null] as $parameter => $value) {
                $path = str_replace('{'.$parameter.'}', rawurlencode((string) $value), $path);
            }
            $files = [];
            foreach (['word', 'cover'] as $field) {
                if (isset($args[$field])) {
                    $data = base64_decode($args[$field]['content_base64'], true);
                    if ($data === false || strlen($data) > ($field === 'word' ? 15 : 8) * 1024 * 1024) {
                        return $this->error($id, -32602, 'Invalid file encoding or size');
                    }
                    $temp = tempnam(sys_get_temp_dir(), 'publisher-mcp-');
                    $tempFiles[] = $temp;
                    file_put_contents($temp, $data);
                    $files[$field] = new UploadedFile($temp, $args[$field]['name'], test: true);
                    unset($args[$field]);
                }
            }
            $key = $args['idempotency_key'] ?? null;
            foreach (['idempotency_key', 'article_id', 'operation_id', 'document', 'kind', 'review_id', 'scope'] as $field) {
                if ($field !== 'scope' || $name === 'publisher_get_metrics') {
                    unset($args[$field]);
                }
            }
            $sub = Request::create('/api/v1/agent/'.$path, $httpMethod, $args, files: $files);
            $sub->headers->set('Authorization', $request->header('Authorization'));
            $sub->headers->set('Accept', 'application/json');
            if ($key) {
                $sub->headers->set('Idempotency-Key', $key);
            }
            $sub->setUserResolver($request->getUserResolver());
            app()->instance('request', $sub);
            try {
                $response = Route::dispatch($sub);
            } catch (\Throwable $e) {
                $response = app(ExceptionHandler::class)->render($sub, $e);
            }
            if ($name === 'publisher_read_asset' && $response->getStatusCode() === 200 && $response instanceof StreamedResponse) {
                ob_start();
                $response->sendContent();
                $content = ob_get_clean();
                $article = Article::findOrFail((int) $sub->route('article'));
                $name = $article->assets[$sub->route('kind')]['name'];
                $body = ['success' => true, 'code' => 'ok', 'message' => 'OK', 'data' => ['name' => $name, 'mime' => $response->headers->get('Content-Type'), 'content_base64' => base64_encode($content)]];
            } else {
                $body = json_decode($response->getContent(), true);
            }
            $body ??= ['success' => false, 'code' => 'invalid_response', 'message' => '接口未返回有效数据。'];

            return $this->result($id, ['content' => [['type' => 'text', 'text' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]], 'structuredContent' => $body, 'isError' => ! ($body['success'] ?? false)], $modern);
        } finally {
            app()->instance('request', $request);
            foreach ($tempFiles as $file) {
                @unlink($file);
            }
        }
    }

    private function result(mixed $id, array $result, bool $modern)
    {
        if ($modern) {
            $result = ['resultType' => 'complete', ...$result, '_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => 'publisher-lightweight', 'version' => config('publisher.contract_version')]]];
        }

        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result ?: (object) []])->header('Cache-Control', 'private, no-store');
    }

    private function error(mixed $id, int $code, string $message, int $httpStatus = 200, array $data = [])
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message, ...($data ? ['data' => $data] : [])]], $httpStatus);
    }
}
