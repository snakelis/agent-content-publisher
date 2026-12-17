<?php

namespace App\Policies\Business;

use App\Models\Business\Article;
use App\Models\User;

class ArticlePolicy
{
    public function access(User $user, Article $article): bool
    {
        $client = request()->attributes->get('publisher_client');

        return $client ? (int) $client->account_id === (int) $article->account_id : $user->can('business.article.view');
    }
}
