<?php

namespace Webimpian\LogCentral\Performance;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Http\Response as LaravelResponse;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Webimpian\LogCentral\Support\Buffer;
use Webimpian\LogCentral\Support\ErrorPayload;
use Webimpian\LogCentral\Support\TraceId;

class BrowserTimings
{
    // No .js: web servers answer those themselves.
    private const PATH = '_lc/timings';

    private const MAX_BODY_BYTES = 8192;

    private const MAX_PER_MINUTE = 600;

    private const MAX_PER_IP = 30;

    private const COUNT = <<<'LUA'
local total = redis.call('INCR', KEYS[1])
if total == 1 then redis.call('EXPIRE', KEYS[1], 60) end
return total
LUA;

    public static function boot(Application $app): void
    {
        try {
            if ($app->runningInConsole() || ! Settings::on() || Settings::browser('enabled') !== true || ! Buffer::enabled()) {
                return;
            }

            self::listen($app);
        } catch (Throwable $e) {
            return;
        }
    }

    public static function listen(Application $app): void
    {
        $kernel = $app->make(Kernel::class);

        if (! method_exists($kernel, 'pushMiddleware')) {
            return;
        }

        $kernel->pushMiddleware(self::class);

        $app['events']->listen('Illuminate\Foundation\Http\Events\RequestHandled', static function ($event): void {
            try {
                self::addScript($event->request, $event->response);
            } catch (Throwable $e) {
                return;
            }
        });
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->path() !== self::PATH) {
            return $next($request);
        }

        Monitor::stop();

        if ($request->isMethod('GET')) {
            return new LaravelResponse((string) @file_get_contents(self::script()), 200, [
                'Content-Type' => 'text/javascript; charset=utf-8',
                'Cache-Control' => 'public, max-age=604800, immutable',
            ]);
        }

        try {
            $this->store($request);
        } catch (Throwable $e) {
        }

        return new LaravelResponse('', 204);
    }

    private static function addScript(Request $request, $response): void
    {
        if (! $response instanceof LaravelResponse || ! $request->isMethod('GET') || $response->getStatusCode() !== 200
            || mt_rand(1, 1000000) > (float) Settings::browser('sample_rate', 0.1) * 1000000
            || stripos((string) $response->headers->get('Content-Type'), 'text/html') === false
            || $response->headers->has('Content-Length') || $response->headers->has('ETag') || $response->headers->has('Content-Encoding')
            || $request->ajax() || $request->headers->has('X-Livewire') || $request->headers->has('X-Inertia')
            || ! self::pathAllowed($request)) {
            return;
        }

        $route = optional($request->route())->uri();
        $nonce = self::nonce();

        if ($route === null || ! self::policyAllows($response, $nonce)) {
            return;
        }

        $html = $response->getContent();
        $position = is_string($html) ? strripos($html, '</body>') : false;

        if ($position === false) {
            return;
        }

        $page = '/'.ltrim($route, '/');
        $tag = sprintf(
            '<script src="/%s?%d" data-p="%s" data-s="%s"%s defer></script>',
            self::PATH,
            (int) @filemtime(self::script()),
            e($page),
            self::sign($page),
            $nonce === '' ? '' : ' nonce="'.e($nonce).'"'
        );

        // setContent() replaces the original view, which later code may read.
        $original = $response->original ?? null;
        $response->setContent(substr_replace($html, $tag, $position, 0));
        $response->original = $original;
    }

    private static function pathAllowed(Request $request): bool
    {
        $paths = array_filter(array_map('trim', explode(',', (string) Settings::browser('paths', ''))));

        return $paths !== [] && Str::is(array_map(static function (string $path): string {
            return ltrim($path, '/') ?: '/';
        }, $paths), $request->path());
    }

    private static function policyAllows($response, string $nonce): bool
    {
        foreach (['Content-Security-Policy', 'Content-Security-Policy-Report-Only'] as $header) {
            $policy = (string) $response->headers->get($header);

            if (! self::sourceAllowed($policy, 'script-src', $nonce) || ! self::sourceAllowed($policy, 'connect-src', '')) {
                return false;
            }
        }

        return true;
    }

    private static function sourceAllowed(string $policy, string $directive, string $nonce): bool
    {
        if (! preg_match('/'.$directive.'(?:-elem)?\s([^;]*)/i', $policy, $match) && ! preg_match('/default-src\s([^;]*)/i', $policy, $match)) {
            return true;
        }

        if ($nonce !== '' && strpos($match[1], "'nonce-{$nonce}'") !== false) {
            return true;
        }

        return strpos($match[1], "'self'") !== false && strpos($match[1], "'strict-dynamic'") === false;
    }

    private static function nonce(): string
    {
        return method_exists(Vite::class, 'cspNonce') ? (string) app(Vite::class)->cspNonce() : '';
    }

    private function store(Request $request): void
    {
        $body = (string) $request->getContent();
        $site = $request->headers->get('Sec-Fetch-Site', 'same-origin');

        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES || $site !== 'same-origin' || ! $this->withinLimits((string) $request->ip())) {
            return;
        }

        $data = json_decode($body, true);

        if (! is_array($data) || ! is_string($data['p'] ?? null) || ! is_string($data['s'] ?? null) || ! hash_equals(self::sign($data['p']), $data['s'])) {
            return;
        }

        $spans = [];

        foreach (array_slice((array) ($data['calls'] ?? []), 0, 20) as $call) {
            if (is_array($call) && is_string($call[0] ?? null)) {
                $spans[] = ['type' => 'fetch', 'name' => mb_strcut($call[0], 0, 200), 'start_ms' => 0, 'duration_ms' => self::clamp($call[1] ?? 0), 'detail' => ''];
            }
        }

        $row = [
            'timestamp' => now('UTC')->format('Y-m-d H:i:s.v'),
            'app' => ErrorPayload::appSlug(),
            'environment' => (string) app()->environment(),
            'type' => 'browser',
            'name' => mb_strcut($data['p'], 0, 500),
            'trace_id' => TraceId::current(),
            'duration_ms' => self::clamp($data['load'] ?? 0),
            'sample_rate' => (float) Settings::browser('sample_rate', 0.1),
            'host' => $request->getHost(),
            'browser' => self::browserName((string) $request->userAgent()),
            'device' => ($data['m'] ?? 0) === 1 ? 'mobile' : 'desktop',
            'spans' => $spans,
        ];

        foreach (['ttfb', 'fcp', 'lcp', 'inp'] as $metric) {
            $row[$metric.'_ms'] = self::clamp($data[$metric] ?? 0);
        }

        $row['cls'] = min(10.0, round((float) (is_numeric($data['cls'] ?? null) ? max(0, $data['cls']) : 0), 4));

        Monitor::push([$row]);
    }

    private function withinLimits(string $ip): bool
    {
        $key = 'log-central:'.ErrorPayload::appSlug().':browser:'.(int) (time() / 60);
        $redis = Buffer::quickConnection();

        return $redis->eval(self::COUNT, 1, $key.':'.md5($ip)) <= self::MAX_PER_IP
            && $redis->eval(self::COUNT, 1, $key) <= self::MAX_PER_MINUTE;
    }

    private static function clamp($value): float
    {
        return is_numeric($value) ? round(min(600000.0, max(0.0, (float) $value)), 1) : 0.0;
    }

    private static function browserName(string $agent): string
    {
        foreach (['Edg' => 'Edge', 'OPR' => 'Opera', 'SamsungBrowser' => 'Samsung', 'Firefox' => 'Firefox', 'FxiOS' => 'Firefox', 'Chrome' => 'Chrome', 'CriOS' => 'Chrome', 'Safari' => 'Safari'] as $needle => $name) {
            if (strpos($agent, $needle) !== false) {
                return $name;
            }
        }

        return 'Other';
    }

    private static function sign(string $page): string
    {
        return substr(hash_hmac('sha256', 'log-central:'.$page, (string) config('app.key')), 0, 16);
    }

    private static function script(): string
    {
        return __DIR__.'/../../resources/browser.js';
    }
}
