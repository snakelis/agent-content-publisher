<?php

namespace App\Http\Controllers\Business;

use App\Http\Controllers\Controller;
use App\Http\Requests\Business\WorkerRequest;
use App\Models\Business\Account;
use App\Services\Business\ExecutionService;
use App\Support\Api\ApiResponse;
use App\Support\Business\BusinessException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class WorkerController extends Controller
{
    public function handle(WorkerRequest $r, ExecutionService $service)
    {
        $client = $r->attributes->get('publisher_client');
        $a = Account::findOrFail($client->account_id);
        $op = $r->route('operation');
        if ($op === 'accounts') {
            return ApiResponse::success([['id' => (int) $a->id, 'name' => $a->name, 'platform_identifier' => $a->platform_identifier, 'external_execution' => (bool) config('publisher.external_execution')]]);
        }
        if ($op === 'heartbeat') {
            $input = $r->validated();
            $a->update(['last_worker_seen_at' => now()]);
            Cache::put('publisher:worker:'.$a->id, $input, 300);

            return ApiResponse::success(['server_time' => now()->toISOString(), 'external_execution' => (bool) config('publisher.external_execution')]);
        }
        if ($op === 'list') {
            return ApiResponse::success($service->available($a)->limit(50)->get(['id', 'kind', 'available_at']));
        }
        $id = (int) $r->route('execution');
        if ($op === 'claim') {
            return ApiResponse::success($service->claim($a, $id, $client->token_id))->header('Cache-Control', 'no-store, private');
        }
        $input = $r->validated();
        if ($op === 'checkpoint') {
            return ApiResponse::success($service->checkpoint($a, $id, $input, $client->token_id));
        }
        if ($op === 'result') {
            abort_if(app()->environment('production') && ($input['result']['simulated'] ?? false), 422);

            return ApiResponse::success($service->operation($service->result($a, $id, $input, $client->token_id)));
        }

        return DB::transaction(function () use ($r, $service, $a, $id, $input, $client, $op) {
            $e = $service->leased($a, $id, $input, $client->token_id);
            abort_unless($e->status === 'leased' && $e->lease_expires_at->isFuture(), 409);
            if ($op === 'asset') {
                $asset = $e->input['assets'][$r->route('kind')] ?? null;
                abort_unless($asset && Storage::disk('local')->exists($asset['path']), 404);

                return Storage::disk('local')->download($asset['path'], $asset['name'], ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
            }
            abort_unless($op === 'qr' && $e->kind === 'login' && ! ($e->input['parameters']['check_only'] ?? false) && $r->hasFile('qr'), 422);
            $path = $r->file('qr')->store('publisher/login/'.$a->id, 'local');
            if (! is_string($path) || $path === '') {
                throw new BusinessException('service_unavailable', '二维码未保存成功，请重新发起扫码。', 503);
            }
            $previous = $a->login['qr']['path'] ?? null;
            $a->update(['login' => ['status' => 'waiting_scan', 'qr' => ['path' => $path, 'expires_at' => now()->addMinutes(3)->toISOString()]]]);
            if ($previous) {
                DB::afterCommit(fn () => Storage::disk('local')->delete($previous));
            }

            return ApiResponse::success(['expires_at' => now()->addMinutes(3)->toISOString()]);
        });
    }
}
