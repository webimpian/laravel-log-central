<?php

namespace Webimpian\LogCentral\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Webimpian\LogCentral\Support\Buffer;

class DrainBuffer implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    // Log Central's ingest maximum per call (MAX_BATCH in its IngestController).
    private const BATCH = 1000;

    private const PERFORMANCE_BATCH = 200;

    public string $kind;

    public string $app;

    public function __construct(string $kind, string $app)
    {
        $this->kind = $kind;
        $this->app = $app;
    }

    public function handle(): void
    {
        // Disarm before taking: a later push queues the next drain, an earlier one is taken below.
        Buffer::disarm($this->kind, $this->app);

        $size = $this->kind === 'performance' ? self::PERFORMANCE_BATCH : self::BATCH;

        while ($rows = Buffer::take($this->kind, $this->app, $size)) {
            dispatch($this->job($rows))->onQueue(config('log-central.queue'));
        }
    }

    private function job(array $rows): ShouldQueue
    {
        switch ($this->kind) {
            case 'requests':
                return new ShipApiRequestBatch($rows);
            case 'web':
                return new ShipWebRequestBatch($rows);
            case 'performance':
                return new ShipPerformanceBatch($rows);
            default:
                return new ShipLogBatch($rows);
        }
    }
}
