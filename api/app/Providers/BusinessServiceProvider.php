<?php

namespace App\Providers;

use App\Models\Business\Article;
use App\Policies\Business\ArticlePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/** 业务项目维护：在这里注册业务服务、Policy 和事件监听器。 */
class BusinessServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // $this->app->bind(...);
    }

    public function boot(): void
    {
        Gate::policy(Article::class, ArticlePolicy::class);
        $this->loadRoutesFrom(base_path('routes/publisher.php'));
    }
}
