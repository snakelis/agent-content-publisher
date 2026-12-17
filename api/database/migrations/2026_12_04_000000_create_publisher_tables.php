<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pub_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('platform')->default('wechat');
            $t->string('platform_identifier')->unique();
            $t->string('timezone')->default('Asia/Shanghai');
            $t->text('instructions')->nullable();
            $t->json('defaults');
            $t->boolean('paused')->default(false);
            $t->json('login')->nullable();
            $t->timestamp('last_worker_seen_at')->nullable();
            $t->unsignedInteger('revision')->default(1);
            $t->timestamps();
        });
        Schema::create('pub_articles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('pub_accounts');
            $t->string('title');
            $t->string('source');
            $t->string('actor');
            $t->unsignedInteger('revision')->default(1);
            $t->json('settings');
            $t->json('assets')->nullable();
            $t->json('preview')->nullable();
            $t->string('state')->default('waiting');
            $t->boolean('paused')->default(false);
            $t->string('action')->nullable();
            $t->timestamp('delivery_at')->nullable();
            $t->timestamp('uploaded_at')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('drafted_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->date('published_date')->nullable();
            $t->string('time_precision')->default('exact');
            $t->string('draft_id')->nullable();
            $t->string('platform_article_id')->nullable();
            $t->string('body_url', 1024)->nullable();
            $t->char('publication_key', 64)->nullable();
            $t->json('issue')->nullable();
            $t->softDeletes();
            $t->timestamps();
            $t->index(['account_id', 'state', 'delivery_at']);
            $t->unique(['account_id', 'publication_key']);
        });
        Schema::create('pub_executions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('pub_accounts');
            $t->foreignId('article_id')->nullable()->constrained('pub_articles');
            $t->string('kind');
            $t->string('status')->default('queued');
            $t->string('phase')->default('not_submitted');
            $t->json('input');
            $t->json('result')->nullable();
            $t->string('error_code')->nullable();
            $t->text('error')->nullable();
            $t->unsignedInteger('attempt')->default(0);
            $t->unsignedInteger('retries')->default(0);
            $t->unsignedInteger('checks')->default(0);
            $t->char('lease_hash', 64)->nullable();
            $t->unsignedBigInteger('worker_token_id')->nullable();
            $t->timestamp('lease_expires_at')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('available_at');
            $t->timestamps();
            $t->index(['account_id', 'status', 'available_at']);
        });
        Schema::create('pub_clients', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('pub_accounts');
            $t->foreignId('user_id')->constrained();
            $t->unsignedBigInteger('token_id')->nullable()->unique();
            $t->string('name');
            $t->string('kind')->default('agent');
            $t->timestamp('expires_at');
            $t->timestamp('revoked_at')->nullable();
            $t->timestamp('last_request_at')->nullable();
            $t->timestamp('last_delivery_at')->nullable();
            $t->string('last_error')->nullable();
            $t->timestamps();
        });
        Schema::create('pub_requests', function (Blueprint $t) {
            $t->id();
            $t->char('scope', 64);
            $t->uuid('request_key');
            $t->char('fingerprint', 64);
            $t->unsignedBigInteger('article_id')->nullable();
            $t->json('response')->nullable();
            $t->unsignedSmallInteger('http_status')->default(200);
            $t->timestamps();
            $t->unique(['scope', 'request_key']);
        });
        Schema::create('pub_metrics', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('pub_accounts');
            $t->foreignId('article_id')->nullable()->constrained('pub_articles');
            $t->foreignId('execution_id')->constrained('pub_executions');
            $t->string('target_key');
            $t->timestamp('collected_at');
            $t->json('data')->nullable();
            $t->json('missing')->nullable();
            $t->string('error')->nullable();
            $t->timestamps();
            $t->unique(['execution_id', 'target_key']);
        });
        Schema::create('pub_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('pub_accounts');
            $t->string('title');
            $t->longText('content');
            $t->string('source');
            $t->unsignedInteger('revision')->default(1);
            $t->timestamps();
        });
        Schema::create('pub_review_articles', function (Blueprint $t) {
            $t->foreignId('review_id')->constrained('pub_reviews');
            $t->foreignId('article_id')->constrained('pub_articles');
            $t->primary(['review_id', 'article_id']);
        });
        Schema::create('pub_experience', function (Blueprint $t) {
            $t->id();
            $t->longText('content');
            $t->unsignedInteger('revision')->default(1);
            $t->string('source');
            $t->timestamps();
        });
        Schema::create('pub_notifications', function (Blueprint $t) {
            $t->id();
            $t->string('event_key')->unique();
            $t->foreignId('account_id')->constrained('pub_accounts');
            $t->foreignId('article_id')->nullable()->constrained('pub_articles');
            $t->string('title');
            $t->text('text');
            $t->string('href', 1024);
            $t->string('status')->default('queued');
            $t->unsignedInteger('attempts')->default(0);
            $t->string('error')->nullable();
            $t->timestamp('next_attempt_at')->nullable();
            $t->timestamps();
        });
        Schema::create('pub_article_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('pub_accounts');
            $t->foreignId('article_id')->constrained('pub_articles');
            $t->string('source');
            $t->text('message');
            $t->json('facts')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['pub_article_events', 'pub_notifications', 'pub_experience', 'pub_review_articles', 'pub_reviews', 'pub_metrics', 'pub_requests', 'pub_clients', 'pub_executions', 'pub_articles', 'pub_accounts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
