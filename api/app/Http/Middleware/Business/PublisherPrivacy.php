<?php

namespace App\Http\Middleware\Business;

use Closure;
use Illuminate\Http\Request;
use Laravel\Telescope\Telescope;

class PublisherPrivacy
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->is('api/v1/agent/*', 'api/v1/worker/*', 'api/v1/business/*') && class_exists(Telescope::class)) {
            // 在认证之前排除失败请求，避免 Bearer、MCP 文件和签发响应进入调试记录。
            Telescope::stopRecording();
        }

        return $next($request);
    }
}
