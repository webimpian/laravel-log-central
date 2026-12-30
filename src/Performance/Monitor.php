<?php

namespace Webimpian\LogCentral\Performance;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Str;
use Throwable;
use Webimpian\LogCentral\Support\Buffer;
use Webimpian\LogCentral\Support\ErrorPayload;
use Webimpian\LogCentral\Support\TraceId;

// Must never throw into the app or slow it.
class Monitor
{
    private const MAX_SPANS = 200;

    private const MAX_ROWS = 50;

    private const MAX_ROW_BYTES = 16384;

    private const FLUSH_SECONDS = 10;

    private const SLOW_PUSH_SECONDS = 0.1;

    private const IGNORED_COMMANDS = [
        'queue:work', 'queue:listen', 'queue:restart', 'horizon', 'horizon:*', 'schedule:*', 'reverb:*', 'pulse:*',
        'octane:*', 'serve', 'tinker', 'test', 'list', 'help', 'log-central:*', 'package:discover', 'vendor:publish',
    ];

    private static bool $listening = false;

    private static bool $active = false;

    private static ?array $trace = null;

    private static array $spans = [];

    private static array $totals = [];

    private static array $rows = [];

    private static int $flushedAt = 0;

    private static int $checkedAt = 0;

    public static function boot(Application $app): void
    {
        try {
            if (! Buffer::enabled()) {
                return;
            }

            Buffer::prepareQuickConnection();

            if (! $app->runningInConsole()) {
                $app->terminating(static function (): void {
                    self::afterResponse();
                });
            } else {
                self::$checkedAt = time();
                $app['events']->listen('Illuminate\Queue\Events\Looping', static function (): void {
                    self::betweenJobs();
                });
            }

            if (! Settings::on()) {
                return;
            }

            self::listen($app);

            if (! $app->runningInConsole()) {
                self::begin('request', '', defined('LARAVEL_START') ? (float) LARAVEL_START : microtime(true));
            }
        } catch (Throwable $e) {
            self::stop();
        }
    }

    public static function begin(string $type, string $name, ?float $start = null, array $extra = []): void
    {
        self::$active = true;
        self::$trace = ['type' => $type, 'name' => $name, 'start' => $start ?? microtime(true)] + $extra;
        self::$spans = [];
        self::$totals = ['query' => [0, 0.0], 'http' => [0, 0.0]];
    }

    public static function span(string $type, string $name, float $durationMs, string $detail = ''): void
    {
        self::$totals[$type][0]++;
        self::$totals[$type][1] += $durationMs;

        if (count(self::$spans) < self::MAX_SPANS) {
            self::$spans[] = [$type, strlen($name) > Sql::MAX_BYTES ? substr($name, 0, Sql::MAX_BYTES) : $name, microtime(true), $durationMs, $detail];
        }
    }

    /**
     * Guzzle middleware for clients the app builds itself, which Laravel's events miss.
     */
    public static function guzzle(): callable
    {
        return static function (callable $handler): callable {
            return static function ($request, array $options) use ($handler) {
                if (self::$active) {
                    $next = $options['on_stats'] ?? null;
                    $options['on_stats'] = static function ($stats) use ($next): void {
                        self::quietly([self::class, 'guzzleSpan'])($stats);
                        $next && $next($stats);
                    };
                }

                return $handler($request, $options);
            };
        };
    }

    public static function guzzleSpan($stats): void
    {
        if (self::$active) {
            $request = $stats->getRequest();
            self::span('http', $request->getMethod().' '.$request->getUri()->getHost(), (float) $stats->getTransferTime() * 1000, $stats->hasResponse() ? (string) $stats->getResponse()->getStatusCode() : 'failed');
        }
    }

    public static function finish(bool $failed, int $status = 0): void
    {
        $trace = self::$trace;
        self::$trace = null;
        self::$active = false;

        if ($trace === null) {
            return;
        }

        $duration = max(0.0, (($trace['end'] ?? microtime(true)) - $trace['start']) * 1000);
        $rate = min(1.0, max(0.0, Settings::number('sample_rate', 0.1)));
        $sampled = mt_rand(1, 1000000) <= $rate * 1000000;
        $slow = $duration >= ($trace['type'] === 'request' ? Settings::number('slow_ms', 1000) : Settings::number('slow_job_ms', 30000));

        if ($sampled || $slow || $failed) {
            self::$rows[] = self::row($trace, $duration, $status, $failed, $sampled ? $rate : 0.0);
        }
    }

    public static function flush(): void
    {
        self::$flushedAt = time();

        if (self::$rows === []) {
            return;
        }

        $rows = self::$rows;
        self::$rows = [];
        self::push($rows);
    }

    public static function push(array $rows): void
    {
        $start = microtime(true);

        if (! Buffer::tryPush('performance', $rows) || microtime(true) - $start > self::SLOW_PUSH_SECONDS) {
            Settings::pause();
            self::stop();
        }
    }

    public static function stop(): void
    {
        self::$active = false;
        self::$trace = null;
        self::$spans = [];
        self::$rows = [];
    }

    private static function afterResponse(): void
    {
        try {
            if (self::$trace !== null && isset(self::$trace['request'])) {
                self::finishRequest(self::$trace['request'], self::$trace['response']);
            }

            self::flush();
            Settings::refreshIfStale();
        } catch (Throwable $e) {
            self::stop();
        }
    }

    private static function betweenJobs(): void
    {
        try {
            $now = time();

            if ($now - self::$flushedAt >= self::FLUSH_SECONDS) {
                self::flush();
            }

            if ($now - self::$checkedAt < self::FLUSH_SECONDS) {
                return;
            }

            self::$checkedAt = $now;
            Settings::refreshIfStale();
            Settings::forget();

            if (Settings::on() && Buffer::enabled()) {
                self::listen(app());
            }
        } catch (Throwable $e) {
            self::stop();
        }
    }

    private static function listen(Application $app): void
    {
        if (self::$listening) {
            return;
        }

        self::$listening = true;
        $events = $app['events'];

        // As text: older Laravel lacks some of these events.
        $events->listen('Illuminate\Database\Events\QueryExecuted', static function ($event): void {
            if (self::$active) {
                self::span('query', $event->sql, (float) $event->time, $event->connectionName);
            }
        });

        $events->listen('Illuminate\Http\Client\Events\ResponseReceived', self::quietly(static function ($event): void {
            $stats = $event->response->transferStats ?? null;

            if (self::$active && $stats !== null) {
                self::span('http', self::service($event->request), (float) $stats->getTransferTime() * 1000, (string) $event->response->status());
            }
        }));

        $events->listen('Illuminate\Http\Client\Events\ConnectionFailed', self::quietly(static function ($event): void {
            if (self::$active) {
                self::span('http', self::service($event->request), 0.0, 'failed');
            }
        }));

        if (! $app->runningInConsole()) {
            $events->listen('Illuminate\Foundation\Http\Events\RequestHandled', static function ($event): void {
                if (self::$trace !== null && self::$trace['type'] === 'request') {
                    self::$active = false;
                    self::$trace += ['end' => microtime(true), 'request' => $event->request, 'response' => $event->response];
                }
            });

            return;
        }

        self::listenForJobs($events);
        self::listenForCommands($events);

        register_shutdown_function(self::quietly([self::class, 'flush']));
    }

    private static function listenForJobs($events): void
    {
        $events->listen('Illuminate\Queue\Events\JobProcessing', self::quietly(static function ($event): void {
            $name = $event->job->resolveName();

            if (self::$trace !== null || ! Settings::on() || strpos($name, 'Webimpian\\LogCentral\\') === 0) {
                return;
            }

            TraceId::reset();
            self::begin('job', $name, null, ['job' => $event->job, 'queue' => (string) $event->job->getQueue(), 'wait_ms' => self::waited($event->job)]);
        }));

        $finish = static function (bool $threw): callable {
            return self::quietly(static function ($event) use ($threw): void {
                if (self::$trace !== null && (self::$trace['job'] ?? null) === $event->job) {
                    self::finish($threw || $event->job->hasFailed());
                    count(self::$rows) >= self::MAX_ROWS && self::flush();
                }
            });
        };

        $events->listen('Illuminate\Queue\Events\JobProcessed', $finish(false));
        $events->listen('Illuminate\Queue\Events\JobExceptionOccurred', $finish(true));
    }

    private static function listenForCommands($events): void
    {
        $events->listen('Illuminate\Console\Events\CommandStarting', self::quietly(static function ($event): void {
            if (self::$trace === null && $event->command && ! Str::is(self::IGNORED_COMMANDS, $event->command)) {
                self::begin('command', $event->command);
            }
        }));

        $events->listen('Illuminate\Console\Events\CommandFinished', self::quietly(static function ($event): void {
            if (self::$trace !== null && self::$trace['type'] === 'command' && self::$trace['name'] === $event->command) {
                self::finish($event->exitCode !== 0, (int) $event->exitCode);
            }
        }));
    }

    private static function finishRequest($request, $response): void
    {
        $route = optional($request->route())->uri();
        self::$trace['name'] = $request->method().' '.($route === null ? '(no route)' : '/'.ltrim($route, '/'));
        self::$trace['host'] = $request->getHost();

        if ($request->headers->has('X-Livewire')) {
            self::$trace['name'] .= self::livewireComponent($request);
        }

        self::finish($response->getStatusCode() >= 500, $response->getStatusCode());
    }

    private static function livewireComponent($request): string
    {
        $component = $request->input('components.0');
        $snapshot = is_array($component) ? json_decode((string) ($component['snapshot'] ?? ''), true) : null;
        $name = $snapshot['memo']['name'] ?? '';
        $method = $component['calls'][0]['method'] ?? '';

        return is_string($name) && is_string($method) && $name !== ''
            ? ' '.mb_strcut($name.($method !== '' ? '@'.$method : ''), 0, 200)
            : '';
    }

    private static function row(array $trace, float $duration, int $status, bool $failed, float $sampleRate): array
    {
        $row = [
            'timestamp' => gmdate('Y-m-d H:i:s', (int) $trace['start']).sprintf('.%03d', (int) (fmod($trace['start'], 1) * 1000)),
            'app' => ErrorPayload::appSlug(),
            'environment' => (string) app()->environment(),
            'type' => $trace['type'],
            'name' => mb_strcut($trace['name'], 0, 500),
            'trace_id' => TraceId::current(),
            'duration_ms' => round($duration, 2),
            'status' => $status,
            'failed' => $failed,
            'sample_rate' => $sampleRate,
            'query_count' => self::$totals['query'][0],
            'query_ms' => round(self::$totals['query'][1], 2),
            'http_count' => self::$totals['http'][0],
            'http_ms' => round(self::$totals['http'][1], 2),
            'memory_mb' => round(($trace['type'] === 'job' ? memory_get_usage(true) : memory_get_peak_usage(true)) / 1048576, 2),
            'queue' => $trace['queue'] ?? '',
            'wait_ms' => $trace['wait_ms'] ?? 0,
            'host' => $trace['host'] ?? '',
            'hostname' => gethostname() ?: '',
            'spans' => [],
        ];

        $bytes = 0;

        foreach (self::$spans as [$type, $name, $end, $ms, $detail]) {
            $name = $type === 'query' ? Sql::withoutValues($name, (string) config("database.connections.{$detail}.driver")) : $name;
            $bytes += strlen($name) + 80;

            if ($bytes > self::MAX_ROW_BYTES) {
                break;
            }

            $row['spans'][] = [
                'type' => $type,
                'name' => $name,
                'start_ms' => round(max(0.0, ($end - $trace['start']) * 1000 - $ms), 2),
                'duration_ms' => round($ms, 2),
                'detail' => $detail,
            ];
        }

        return $row;
    }

    // Host only: paths and queries can hold private data.
    private static function service($request): string
    {
        return $request->method().' '.(parse_url($request->url(), PHP_URL_HOST) ?: 'unknown');
    }

    private static function waited($job): int
    {
        $payload = $job->payload();
        $pushed = $payload['pushedAt'] ?? $payload['createdAt'] ?? null;

        if (! is_numeric($pushed) || $job->attempts() > 1) {
            return 0;
        }

        return max(0, (int) ((microtime(true) - (float) $pushed - (float) ($payload['delay'] ?? 0)) * 1000));
    }

    private static function quietly(callable $callback): callable
    {
        return static function (...$arguments) use ($callback): void {
            try {
                $callback(...$arguments);
            } catch (Throwable $e) {
                self::stop();
            }
        };
    }
}
