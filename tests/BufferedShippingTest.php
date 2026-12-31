<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Webimpian\LogCentral\Http\ApiRequestRecorder;
use Webimpian\LogCentral\Jobs\DrainBuffer;
use Webimpian\LogCentral\Jobs\ShipApiRequestBatch;
use Webimpian\LogCentral\Jobs\ShipLogBatch;
use Webimpian\LogCentral\Jobs\ShipWebRequestBatch;
use Webimpian\LogCentral\Logging\CentralLogHandler;
use Webimpian\LogCentral\Support\Buffer;

beforeEach(function () {
    config([
        'database.redis.default' => ['host' => '127.0.0.1', 'port' => 6379, 'database' => 15],
        'log-central.buffer' => 'default',
    ]);

    try {
        Redis::connection('default')->ping();
    } catch (Throwable $e) {
        $this->markTestSkipped('Buffered shipping needs a Redis server on 127.0.0.1:6379.');
    }

    Redis::connection('default')->flushdb();
});

function buffered(string $kind, string $app = 'test-app'): array
{
    return array_map(
        fn ($row) => json_decode($row, true),
        Redis::connection('default')->lrange("log-central:{$app}:{$kind}", 0, -1)
    );
}

it('collects log entries in Redis instead of queueing a job per request', function () {
    Queue::fake();

    Log::channel('payment_callback')->info('Callback received', ['password' => 'super-secret']);
    Log::channel('payment_callback')->warning('Retrying');
    CentralLogHandler::flush();

    Queue::assertNotPushed(ShipLogBatch::class);
    expect(array_column(buffered('logs'), 'message'))->toBe(['Callback received', 'Retrying']);
    expect(buffered('logs')[0]['context'])->toContain('"password":"[scrubbed]"');
});

it('collects API request records in their own buffer', function () {
    Queue::fake();

    Route::get('api/ping', fn () => response()->json(['ok' => true]));
    $this->getJson('api/ping')->assertSuccessful();
    ApiRequestRecorder::flush();

    Queue::assertNotPushed(ShipApiRequestBatch::class);
    expect(array_column(buffered('requests'), 'route'))->toBe(['api/ping']);
    expect(buffered('logs'))->toBe([]);
});

it('queues one delayed drain per window however many requests flush', function () {
    Queue::fake();

    foreach (range(1, 3) as $request) {
        Log::channel('payment_callback')->info("request {$request}");
        CentralLogHandler::flush();
    }

    Queue::assertPushed(DrainBuffer::class, 1);
    Queue::assertPushed(DrainBuffer::class, fn (DrainBuffer $job) => $job->kind === 'logs' && $job->delay === 60);
});

it('ships buffered entries in batches of at most 1,000', function () {
    Queue::fake();

    Buffer::push('logs', array_map(fn ($n) => ['message' => "line {$n}"], range(1, 2500)));
    (new DrainBuffer('logs', 'test-app'))->handle();

    $batches = Queue::pushed(ShipLogBatch::class)->map(fn (ShipLogBatch $job) => count($job->rows))->all();

    expect($batches)->toBe([1000, 1000, 500]);
    expect(buffered('logs'))->toBe([]);
});

it('drains API request records into API request batches', function () {
    Queue::fake();

    Buffer::push('requests', [['route' => 'api/a'], ['route' => 'api/b']]);
    (new DrainBuffer('requests', 'test-app'))->handle();

    Queue::assertPushed(ShipApiRequestBatch::class, fn (ShipApiRequestBatch $job) => array_column($job->rows, 'route') === ['api/a', 'api/b']);
    Queue::assertNotPushed(ShipLogBatch::class);
});

it('arms a new drain for entries that arrive after a drain has started', function () {
    Queue::fake();

    Buffer::push('logs', [['message' => 'before the drain']]);
    (new DrainBuffer('logs', 'test-app'))->handle();
    Buffer::push('logs', [['message' => 'after the drain']]);

    Queue::assertPushed(DrainBuffer::class, 2);
});

it('keeps each app\'s entries apart on a shared Redis', function () {
    Queue::fake();

    Buffer::push('logs', [['message' => 'from test-app']]);
    config(['log-central.app' => 'other-app']);
    Buffer::push('logs', [['message' => 'from other-app']]);

    (new DrainBuffer('logs', 'test-app'))->handle();

    Queue::assertPushed(ShipLogBatch::class, 1);
    Queue::assertPushed(ShipLogBatch::class, fn (ShipLogBatch $job) => array_column($job->rows, 'message') === ['from test-app']);
    expect(array_column(buffered('logs', 'other-app'), 'message'))->toBe(['from other-app']);
});

it('drains the app it was queued for, not the app of the worker that runs it', function () {
    Queue::fake();

    Buffer::push('logs', [['message' => 'from test-app']]);
    $drain = Queue::pushed(DrainBuffer::class)->first();

    config(['log-central.app' => 'worker-app']);
    $drain->handle();

    Queue::assertPushed(ShipLogBatch::class, fn (ShipLogBatch $job) => array_column($job->rows, 'message') === ['from test-app']);
});

it('keeps only the newest 50,000 entries while nothing drains', function () {
    Queue::fake();

    foreach (array_chunk(range(1, 50010), 1000) as $chunk) {
        Buffer::push('logs', array_map(fn ($n) => ['n' => $n], $chunk));
    }

    $entries = buffered('logs');

    expect($entries)->toHaveCount(50000);
    expect($entries[0]['n'])->toBe(11);
});

it('falls back to a job per request when the buffer connection does not exist', function () {
    Queue::fake();
    config(['log-central.buffer' => 'missing']);

    Log::channel('payment_callback')->info('Callback received');
    CentralLogHandler::flush();

    Queue::assertPushed(ShipLogBatch::class, fn (ShipLogBatch $job) => array_column($job->rows, 'message') === ['Callback received']);
    Queue::assertNotPushed(DrainBuffer::class);
});

it('ships a job per request when no buffer is configured', function () {
    Queue::fake();
    config(['log-central.buffer' => null]);

    Log::channel('payment_callback')->info('Callback received');
    CentralLogHandler::flush();

    Queue::assertPushed(ShipLogBatch::class, 1);
    expect(buffered('logs'))->toBe([]);
});

it('records the visitor behind Cloudflare, not Cloudflare', function () {
    Queue::fake();
    $this->withServerVariables(['REMOTE_ADDR' => '141.101.76.19'])->get('wp-login.php', ['CF-Connecting-IP' => '203.0.113.7']);
    $this->withServerVariables(['REMOTE_ADDR' => '141.101.76.19'])->get('api/missing', ['CF-Connecting-IP' => '203.0.113.7']);
    ApiRequestRecorder::flush();

    expect(buffered('web')[0]['ip'])->toBe('203.0.113.7')->and(buffered('requests')[0]['ip'])->toBe('203.0.113.7');
});

it('collects refused web requests apart from API requests', function () {
    Queue::fake();
    Route::get('home', fn () => 'ok');
    Route::get('closed', fn () => abort(403));

    $this->get('wp-login.php', ['CF-IPCountry' => 'US', 'User-Agent' => 'scanner'])->assertNotFound();
    $this->get('closed')->assertForbidden();
    $this->get('home')->assertSuccessful();
    $this->get('api/missing')->assertNotFound();
    ApiRequestRecorder::flush();

    expect(array_column(buffered('web'), 'path'))->toBe(['wp-login.php', 'closed'])
        ->and(buffered('web')[0])->toMatchArray(['status' => 404, 'country' => 'US', 'user_agent' => 'scanner', 'ip' => '127.0.0.1', 'user_id' => ''])
        ->and(array_column(buffered('requests'), 'path'))->toBe(['api/missing']);

    (new DrainBuffer('web', 'test-app'))->handle();
    Queue::assertPushed(ShipWebRequestBatch::class, fn (ShipWebRequestBatch $job) => count($job->rows) === 2);

    Http::fake();
    (new ShipWebRequestBatch([['path' => 'wp-login.php']]))->handle();
    Http::assertSent(fn ($request) => $request->url() === 'https://logs.example.test/api/web-requests');
});

it('records no web requests when that is switched off or Redis is down', function (array $config) {
    config($config);
    Queue::fake();

    $this->get('wp-login.php')->assertNotFound();
    ApiRequestRecorder::flush();

    Queue::assertNothingPushed();
    expect(buffered('web'))->toBe([]);
})->with([
    'off' => [['log-central.web_requests' => '']],
    'Redis down' => [['log-central.buffer' => 'missing-connection']],
]);

it('buffers by default only when the queue is on Redis', function (array $config, bool $enabled) {
    config($config);

    expect(Buffer::enabled())->toBe($enabled);
})->with([
    'queue on Redis' => [['log-central.buffer' => null, 'queue.default' => 'redis'], true],
    'queue elsewhere' => [['log-central.buffer' => null, 'queue.default' => 'database'], false],
    'switched off' => [['log-central.buffer' => '', 'queue.default' => 'redis'], false],
    'set by hand' => [['log-central.buffer' => 'default', 'queue.default' => 'database'], true],
]);

it('uses the Redis connection of the queue by default', function () {
    config(['log-central.buffer' => null, 'queue.default' => 'redis', 'queue.connections.redis.connection' => 'default']);
    Queue::fake();

    Log::channel('payment_callback')->info('Callback received');
    CentralLogHandler::flush();

    expect(buffered('logs'))->toHaveCount(1);
    Queue::assertNotPushed(ShipLogBatch::class);
});
