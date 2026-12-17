<?php

namespace App\Console\Commands\Business;

use App\Jobs\Business\SendPublisherNotifications;
use App\Services\Business\ExecutionService;
use App\Services\Business\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class TickPublisher extends Command
{
    protected $signature = 'publisher:tick {--no-notifications : 仅推进文章，不发送通知}';

    protected $description = '按单篇时间推进交付、处理租约与有限重试，不执行公众号浏览器动作';

    public function handle(ExecutionService $service, NotificationService $notifications): int
    {
        $lock = Cache::lock('publisher:tick', 120);
        if (! $lock->get()) {
            $this->info('已有调度正在执行。');

            return self::SUCCESS;
        }
        try {
            $result = $service->tick();
            if (! $this->option('no-notifications')) {
                SendPublisherNotifications::dispatch();
            }
            $this->info('已安排 '.$result['queued'].' 项交付；通知由独立队列处理。');
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
