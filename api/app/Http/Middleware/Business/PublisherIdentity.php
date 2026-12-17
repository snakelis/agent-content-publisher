<?php

namespace App\Http\Middleware\Business;

use App\Models\Business\Client;
use App\Support\Business\BusinessException;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Telescope\Telescope;

class PublisherIdentity
{
    public function handle(Request $request, Closure $next, string $kind = 'business')
    {
        if (class_exists(Telescope::class)) {
            Telescope::stopRecording();
        }
        $token = $request->user()?->currentAccessToken();
        if ($kind === 'business') {
            if ($token instanceof PersonalAccessToken) {
                throw new BusinessException('forbidden', '后台接口只接受登录会话。', 403);
            }
            $request->attributes->set('publisher_actor', 'user:'.$request->user()->id);
        } else {
            if (! $token instanceof PersonalAccessToken) {
                throw new BusinessException('forbidden', '此入口需要独立绑定凭据。', 403);
            }
            $client = Client::where('token_id', $token->id)->where('kind', $kind)->first();
            if (! $client || $client->revoked_at || $client->expires_at->isPast()
                || ! $token->can('publisher:'.$kind)) {
                throw new BusinessException('forbidden', '凭据类型、有效期或绑定不匹配。', 403);
            }
            $account = $request->route('account');
            if ($account !== null && (int) $account !== (int) $client->account_id) {
                throw new BusinessException('account_scope_mismatch', '凭据不能操作其他公众号。', 403);
            }
            $client->update(['last_request_at' => now()]);
            $request->attributes->set('publisher_client', $client);
            $request->attributes->set('publisher_actor', $kind.':'.$client->id);
        }
        $request->attributes->set('publisher_kind', $kind);

        $response = $next($request);
        if (isset($client)) {
            $data = json_decode($response->getContent() ?: '', true);
            $failed = $response->getStatusCode() >= 400 || ($data['result']['isError'] ?? false) || isset($data['error']);
            if ($failed) {
                $error = $data['result']['structuredContent'] ?? $data;
                $client->update(['last_error' => mb_substr(($error['code'] ?? 'request_failed').'：'.($error['message'] ?? '请求未完成，请核对协议或业务错误。'), 0, 255)]);
            }
        }

        return $response;
    }
}
