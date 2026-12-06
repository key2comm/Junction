<?php

namespace App\Jobs;

use App\Models\AlertChannel;
use App\Services\AlertNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Settings → Alert channels → Test: posts a sample alert; the result is shown on the page. */
class TestAlertChannel implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $channelId) {}

    public function handle(AlertNotifier $notifier): void
    {
        if ($channel = AlertChannel::query()->find($this->channelId)) {
            $notifier->test($channel);
        }
    }
}
