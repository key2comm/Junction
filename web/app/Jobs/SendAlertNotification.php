<?php

namespace App\Jobs;

use App\Models\Alert;
use App\Services\AlertNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Posts one alert's news (opened or resolved) to the alert channels. */
class SendAlertNotification implements ShouldQueue
{
    use Queueable;

    // One try: a retry would post again to the channels that already got it.
    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $alertId, public string $event) {}

    public function handle(AlertNotifier $notifier): void
    {
        if ($alert = Alert::query()->find($this->alertId)) {
            $notifier->send($alert, $this->event);
        }
    }
}
