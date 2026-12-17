<?php

namespace App\Jobs\Business;

use App\Services\Business\NotificationService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendPublisherNotifications implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public int $uniqueFor = 1800;

    public function uniqueId(): string
    {
        return 'publisher-notifications';
    }

    public function handle(NotificationService $service): void
    {
        $service->sendPending();
    }
}
