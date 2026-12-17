<?php

use App\Http\Controllers\Business\McpController;
use App\Http\Controllers\Business\WorkerController;
use App\Http\Middleware\Business\PublisherIdentity;
use App\Support\Business\PublisherRoutes;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/agent')->name('api.v1.agent.')->middleware(['api', 'auth:sanctum'])->group(function () {
    PublisherRoutes::register('agent');
    Route::post('mcp', McpController::class)->middleware(PublisherIdentity::class.':agent')->name('mcp');
});
Route::prefix('api/v1/worker')->name('api.v1.worker.')->middleware(['api', 'auth:sanctum', PublisherIdentity::class.':worker'])->group(function () {
    $a = 'accounts/{account}';
    $e = $a.'/executions/{execution}';
    foreach ([['GET', 'accounts', 'accounts'], ['POST', $a.'/heartbeat', 'heartbeat'], ['GET', $a.'/executions', 'list'], ['POST', $e.'/claim', 'claim'], ['POST', $e.'/checkpoint', 'checkpoint'], ['POST', $e.'/result', 'result'], ['GET', $e.'/assets/{kind}', 'asset'], ['POST', $e.'/login-qr', 'qr']] as [$method, $path, $op]) {
        Route::match([$method], $path, [WorkerController::class, 'handle'])->defaults('operation', $op)->where(['account' => '[0-9]+', 'execution' => '[0-9]+', 'kind' => 'word|cover'])->name($op);
    }
});
