<?php

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Webimpian\LogCentral\Jobs\DrainBuffer;
use Webimpian\LogCentral\Jobs\ShipLogBatch;
use Webimpian\LogCentral\Jobs\ShipPerformanceBatch;
use Webimpian\LogCentral\Performance\BrowserTimings;
use Webimpian\LogCentral\Performance\Monitor;
use Webimpian\LogCentral\Performance\Settings;
use Webimpian\LogCentral\Performance\Sql;

class TimedJob implements ShouldQueue
{
    use \Illuminate\Bus\Queueable, \Illuminate\Foundation\Bus\Dispatchable;

    public function handle(): void
    {
        DB::select('select 1 as n where 1 = ?', [1]);
    }
}

class FailingJob extends TimedJob
{
    public function handle(): void
    {
        throw new RuntimeException('no');
    }
}

function callMonitor(string $method, ...$arguments)
{
    $reflection = new ReflectionMethod(Monitor::class, $method);

    return $reflection->invoke(null, ...$arguments);
}

function chooseSettings(array $settings): void
{
    @mkdir(dirname(Settings::file()), 0755, true);
    file_put_contents(Settings::file(), json_encode($settings));
    Settings::forget();
}

function timings(): array
{
    return array_map(fn ($row) => json_decode($row, true), Redis::connection('default')->lrange('log-central:test-app:performance', 0, -1));
}

beforeEach(function () {
    config([
        'database.redis.default' => ['host' => '127.0.0.1', 'port' => 6379, 'database' => 15],
        'log-central.buffer' => 'default',
        'database.default' => 'testing',
        'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'queue.default' => 'sync',
        'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
    ]);

    try {
        Redis::connection('default')->ping();
    } catch (Throwable $e) {
        $this->markTestSkipped('Timings need a Redis server on 127.0.0.1:6379.');
    }

    Redis::connection('default')->flushdb();
    Monitor::stop();
    (new ReflectionProperty(Monitor::class, 'listening'))->setValue(null, false);
    chooseSettings(['enabled' => true, 'sample_rate' => 1, 'browser' => ['enabled' => true, 'sample_rate' => 1, 'paths' => 'shop/*']]);
});

afterEach(function () {
    Monitor::stop();
    @unlink(Settings::file());
    Settings::forget();
});

it('registers nothing and records nothing until Log Central switches it on', function () {
    @unlink(Settings::file());
    Settings::forget();
    $before = count(app('events')->getListeners(QueryExecuted::class));

    Monitor::boot(app());

    expect(count(app('events')->getListeners(QueryExecuted::class)))->toBe($before);
    expect(timings())->toBe([]);
});

it('records a request with its queries and calls, without their values', function () {
    Queue::fake([DrainBuffer::class]);
    Http::fake(['*' => Http::response(['ok' => true])]);
    callMonitor('listen', app());
    Monitor::begin('request', '');

    DB::select("select 'ali@example.com' as email where 1 = 1");
    $request = Request::create('https://shop.test/orders/55?token=abc', 'GET');
    callMonitor('finishRequest', $request, new Response('', 200));
    Monitor::flush();

    [$row] = timings();
    expect($row)->toMatchArray(['type' => 'request', 'name' => 'GET (no route)', 'status' => 200, 'failed' => false, 'query_count' => 1, 'host' => 'shop.test']);
    expect($row['spans'][0]['name'])->toBe('select ? as email where ? = ?');
    expect(json_encode($row))->not->toContain('ali@')->not->toContain('abc');
});

it('times calls of a Guzzle client the app builds itself, and leaves its answers and errors alone', function () {
    Queue::fake([DrainBuffer::class]);
    $request = new GuzzleHttp\Psr7\Request('GET', 'https://pay.test/orders/55?token=abc');
    $stack = GuzzleHttp\HandlerStack::create(new GuzzleHttp\Handler\MockHandler([
        new GuzzleHttp\Psr7\Response(200, [], 'before'),
        new GuzzleHttp\Psr7\Response(200, [], 'paid'),
        new GuzzleHttp\Exception\ConnectException('down', $request),
    ]));
    $stack->push(Monitor::guzzle());
    $client = new GuzzleHttp\Client(['handler' => $stack]);
    $seen = 0;

    expect((string) $client->send($request)->getBody())->toBe('before');

    Monitor::begin('request', 'GET /pay');
    expect((string) $client->send($request, ['on_stats' => function () use (&$seen) {
        $seen++;
    }])->getBody())->toBe('paid');
    expect(fn () => $client->send($request))->toThrow(GuzzleHttp\Exception\ConnectException::class, 'down');
    Monitor::finish(false, 200);
    Monitor::flush();

    [$row] = timings();
    expect($seen)->toBe(1)->and($row['http_count'])->toBe(2);
    expect(array_map(fn ($span) => [$span['name'], $span['detail']], $row['spans']))->toBe([['GET pay.test', '200'], ['GET pay.test', 'failed']]);
});

it('always keeps slow and failed ones, marked as outside the sample', function () {
    Queue::fake([DrainBuffer::class]);
    chooseSettings(['enabled' => true, 'sample_rate' => 0, 'slow_ms' => 500]);

    Monitor::begin('request', 'GET /fast');
    Monitor::finish(false, 200);
    Monitor::begin('request', 'GET /broken');
    Monitor::finish(true, 500);
    Monitor::begin('request', 'GET /slow', microtime(true) - 1);
    Monitor::finish(false, 200);
    Monitor::flush();

    expect(array_column(timings(), 'name'))->toBe(['GET /broken', 'GET /slow']);
    expect(array_column(timings(), 'sample_rate'))->toBe([0, 0]);
});

it('records jobs, and the failure still reaches the app', function () {
    callMonitor('listen', app());

    TimedJob::dispatch();
    expect(fn () => FailingJob::dispatch())->toThrow(RuntimeException::class, 'no');
    Queue::fake([DrainBuffer::class]);
    Monitor::flush();

    expect(array_map(fn ($row) => [$row['name'], $row['failed'], $row['query_count']], timings()))
        ->toBe([['TimedJob', false, 1], ['FailingJob', true, 0]]);
});

it('stores at most 200 steps and 16 KB per request, but counts them all', function () {
    Queue::fake([DrainBuffer::class]);
    Monitor::begin('request', 'GET /many');

    foreach (range(1, 1000) as $n) {
        Monitor::span('query', 'select '.str_repeat('x', 5000), 1.0, 'testing');
    }

    Monitor::finish(false, 200);
    Monitor::flush();

    [$row] = timings();
    expect($row['query_count'])->toBe(1000)->and(strlen(json_encode($row)))->toBeLessThan(20000);
});

it('never disturbs the app when Redis is down, and stops trying for a minute', function () {
    config(['database.redis.broken' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 0], 'log-central.buffer' => 'broken']);

    Monitor::begin('request', 'GET /a');
    Monitor::finish(false, 200);
    callMonitor('afterResponse');

    Settings::forget();
    expect(Settings::on())->toBeFalse();
    expect(Settings::current()['paused_until'])->toBeGreaterThan(time() + 50);
});

it('takes settings from an answer of Log Central, through Redis, to the local file', function () {
    @unlink(Settings::file());
    Settings::forget();
    Http::fake(['*' => Http::response(['accepted' => 1, 'settings' => ['performance' => ['enabled' => true, 'sample_rate' => 0.5]]])]);

    (new ShipLogBatch([['message' => 'x']]))->handle();
    expect(Settings::on())->toBeFalse();

    Settings::refreshIfStale();
    Settings::forget();
    expect(Settings::on())->toBeTrue()->and(Settings::number('sample_rate', 0))->toBe(0.5);
});

it('drops timings silently when Log Central is down', function ($response) {
    Http::fake(['*' => $response]);

    (new ShipPerformanceBatch([['name' => 'x']]))->handle();

    Http::assertSentCount(1);
})->with([
    'server error' => fn () => Http::response('', 503),
    'refused' => fn () => Http::response('', 422),
]);

it('removes values from SQL', function (string $sql, string $driver, string $expected) {
    expect(Sql::withoutValues($sql, $driver))->toBe($expected);
})->with([
    ['select * from `users` where `email` = "a@b.my" and id in (1, 2, 3)', 'mysql', 'select * from `users` where `email` = ? and id in (?)'],
    ['select "name" from "users" where note = \'it\'\'s 5\'', 'pgsql', 'select "name" from "users" where note = ?'],
    ['insert into t (a, b) values (?, ?), (?, ?), (?, ?)', 'mysql', 'insert into t (a, b) values (?)'],
    ["select * from t where a = 'cut off secr", 'mysql', 'select * from t where a = ?'],
    ['select address2 from t1 where x = 0xFF and y = 1.5', 'mysql', 'select address2 from t1 where x = ? and y = ?'],
]);

function page(string $path = 'shop/ali', array $headers = [], string $html = '<html><body>Hi</body></html>'): array
{
    $request = Request::create("https://shop.test/{$path}", 'GET');
    $route = new \Illuminate\Routing\Route('GET', 'shop/{slug}', fn () => '');
    $request->setRouteResolver(fn () => $route);
    $response = new Response($html, 200, array_merge(['Content-Type' => 'text/html; charset=UTF-8'], $headers));
    $response->original = 'the view';
    (new ReflectionMethod(BrowserTimings::class, 'addScript'))->invoke(null, $request, $response);

    return [$response->getContent(), $response];
}

it('adds one script before the end of a chosen page', function () {
    [$html, $response] = page();

    expect($html)->toMatch('#^<html><body>Hi<script src="/_lc/timings\?\d+" data-p="/shop/\{slug\}" data-s="[0-9a-f]{16}" defer></script></body></html>$#');
    expect($response->original)->toBe('the view');
});

it('leaves every other page exactly as it was', function (string $path, array $headers, string $html) {
    expect(page($path, $headers, $html)[0])->toBe($html);
})->with([
    'not chosen' => ['checkout', [], '<body></body>'],
    'JSON' => ['shop/a', ['Content-Type' => 'application/json'], '{"a":"</body>"}'],
    'part of a page' => ['shop/a', [], '<div></div>'],
    'fixed length' => ['shop/a', ['Content-Length' => '13'], '<body></body>'],
    'policy without us' => ['shop/a', ['Content-Security-Policy' => "script-src 'nonce-x'"], '<body></body>'],
    'trial policy without us' => ['shop/a', ['Content-Security-Policy' => "script-src 'self'", 'Content-Security-Policy-Report-Only' => "script-src 'nonce-x'"], '<body></body>'],
    'policy without connections' => ['shop/a', ['Content-Security-Policy' => "script-src 'self'; connect-src https://a.test"], '<body></body>'],
]);

it('accepts timings only for pages it signed', function () {
    Queue::fake([DrainBuffer::class]);
    preg_match('/data-s="(\w+)"/', page()[0], $match);

    $send = function (array $data, array $server = []) {
        $request = Request::create('https://shop.test/_lc/timings', 'POST', [], [], [], $server + ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'Mozilla Chrome/140 Safari/537'], json_encode($data));

        return (new BrowserTimings)->handle($request, fn () => throw new RuntimeException('reached the app'))->getStatusCode();
    };

    $good = ['p' => '/shop/{slug}', 's' => $match[1], 'lcp' => 1200.4, 'cls' => 0.02, 'm' => 1, 'calls' => [['/livewire/update', 400]]];

    expect($send($good))->toBe(204)
        ->and($send(['s' => 'wrong'] + $good))->toBe(204)
        ->and($send($good, ['HTTP_SEC_FETCH_SITE' => 'cross-site']))->toBe(204)
        ->and($send(['lcp' => ['x'], 'calls' => 'x'] + $good))->toBe(204);

    expect(timings())->toHaveCount(2)
        ->and(timings()[0])->toMatchArray(['type' => 'browser', 'name' => '/shop/{slug}', 'lcp_ms' => 1200.4, 'device' => 'mobile', 'browser' => 'Chrome'])
        ->and(timings()[1]['lcp_ms'])->toBe(0);

    foreach (range(1, 60) as $n) {
        $send($good);
    }

    expect(count(timings()))->toBeLessThanOrEqual(30);
});
