<?php

namespace Webimpian\LogCentral\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;
use Webimpian\LogCentral\Jobs\Concerns\ShipsToLogCentral;

class ShipPerformanceBatch implements ShouldQueue
{
    use InteractsWithQueue, Queueable, ShipsToLogCentral;

    public array $rows;

    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    // Not worth a retry or a failed job in the app.
    public function handle(): void
    {
        try {
            $this->post(rtrim((string) config('log-central.url'), '/').'/performance', $this->rows);
        } catch (Throwable $e) {
            return;
        }
    }
}
