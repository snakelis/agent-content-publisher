<?php

namespace App\Support\Business;

use App\Http\Controllers\Business\PublisherController;
use App\Http\Middleware\Business\IdempotentWrite;
use App\Http\Middleware\Business\PublisherIdentity;
use Illuminate\Support\Facades\Route;

class PublisherRoutes
{
    public static function definitions(): array
    {
        $a = 'accounts/{account}';
        $b = $a.'/articles/{article}';

        return [
            ['GET', 'documents', 'document.list', 'business.process.view'],
            ['GET', 'documents/{document}', 'document.get', 'business.process.view'],
            ['GET', 'experience', 'experience.get', 'business.process.view'],
            ['PUT', 'experience', 'experience.update', 'business.experience.update'],
            ['GET', 'accounts', 'account.list', 'business.account.view'],
            ['GET', $a, 'account.get', 'business.account.view'],
            ['GET', $a.'/context', 'account.context', 'business.account.view'],
            ['POST', $a.'/settings', 'account.settings', 'business.account.update'],
            ['GET', $a.'/articles', 'article.list', 'business.article.view'],
            ['POST', $a.'/articles', 'article.create', 'business.article.update'],
            ['GET', $b, 'article.get', 'business.article.view'],
            ['POST', $b.'/settings', 'article.settings', 'business.article.update'],
            ['POST', $b.'/manuscript', 'article.manuscript', 'business.article.update'],
            ['DELETE', $b, 'article.delete', 'business.article.delete'],
            ['POST', $b.'/actions', 'article.action', 'business.article.view'],
            ['GET', $b.'/preview', 'article.preview', 'business.article.view'],
            ['GET', $b.'/assets/{kind}', 'article.asset', 'business.article.view'],
            ['GET', $b.'/events', 'article.events', 'business.article.view'],
            ['GET', $b.'/metrics', 'article.metrics', 'business.article.view'],
            ['GET', $a.'/metrics', 'account.metrics', 'business.account.view'],
            ['POST', $a.'/collections', 'collection.create', 'business.data.collect'],
            ['POST', $a.'/history-sync', 'history.create', 'business.article.update'],
            ['GET', $a.'/operations', 'operation.list', 'business.account.view'],
            ['GET', $a.'/operations/{execution}', 'operation.get', 'business.account.view'],
            ['GET', $a.'/reviews', 'review.list', 'business.account.view'],
            ['GET', $a.'/reviews/{review}', 'review.get', 'business.account.view'],
            ['POST', $a.'/reviews', 'review.create', 'business.review.update'],
            ['PUT', $a.'/reviews/{review}', 'review.update', 'business.review.update'],
            ['POST', 'accounts', 'account.create', 'business.account.update', true],
            ['GET', $a.'/clients', 'client.list', 'business.connection.view', true],
            ['POST', $a.'/clients', 'client.create', 'business.connection.manage', true],
            ['POST', $a.'/clients/{client}/rotate', 'client.rotate', 'business.connection.manage', true],
            ['DELETE', $a.'/clients/{client}', 'client.delete', 'business.connection.manage', true],
            ['POST', $a.'/worker-tokens', 'worker.create', 'business.connection.manage', true],
            ['DELETE', $a.'/worker-tokens/{client}', 'worker.delete', 'business.connection.manage', true],
            ['GET', $a.'/runtime', 'runtime', 'business.connection.view', true],
            ['GET', $a.'/notifications', 'notifications', 'business.connection.view', true],
            ['POST', $a.'/notifications/{notification}/retry', 'notification.retry', 'business.connection.manage', true],
            ['POST', $a.'/login', 'login.create', 'business.account.update', true],
            ['GET', $a.'/login', 'login.get', 'business.account.view', true],
            ['GET', $a.'/login/qr', 'login.qr', 'business.account.update', true],
        ];
    }

    public static function register(string $kind): void
    {
        Route::middleware([PublisherIdentity::class.':'.$kind, IdempotentWrite::class])->group(function () use ($kind) {
            foreach (self::definitions() as $definition) {
                [$method, $path, $op, $permission] = $definition;
                if ($kind === 'agent' && ($definition[4] ?? false)) {
                    continue;
                }
                $route = Route::match([$method], $path, [PublisherController::class, 'handle'])->defaults('operation', $op)->name('publisher.'.$op);
                $route->where(['account' => '[0-9]+', 'article' => '[0-9]+', 'execution' => '[0-9]+', 'client' => '[0-9]+', 'review' => '[0-9]+', 'notification' => '[0-9]+', 'kind' => 'word|cover']);
                if ($kind === 'business') {
                    $route->middleware('can:'.$permission);
                }
            }
            if ($kind === 'agent') {
                Route::get('bootstrap', [PublisherController::class, 'handle'])->defaults('operation', 'bootstrap')->name('publisher.bootstrap');
            }
        });
    }
}
