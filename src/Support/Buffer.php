<?php

namespace Webimpian\LogCentral\Support;

use Illuminate\Redis\Connections\Connection;
use Throwable;
use Webimpian\LogCentral\Jobs\DrainBuffer;

class Buffer
{
    private const MAX_ENTRIES = 50000;

    private const PUSH = <<<'LUA'
for i = 3, #ARGV do
    redis.call('RPUSH', KEYS[1], ARGV[i])
end
redis.call('LTRIM', KEYS[1], -tonumber(ARGV[1]), -1)
if redis.call('SET', KEYS[2], 1, 'EX', ARGV[2], 'NX') then
    return 1
end
return 0
LUA;

    // Redis 5 has no LPOP with a count, so a take is LRANGE + LTRIM in one script.
    private const TAKE = <<<'LUA'
local rows = redis.call('LRANGE', KEYS[1], 0, tonumber(ARGV[1]) - 1)
redis.call('LTRIM', KEYS[1], #rows, -1)
return rows
LUA;

    public static function tryPush(string $kind, array $rows): bool
    {
        if (blank(config('log-central.buffer'))) {
            return false;
        }

        try {
            self::push($kind, $rows);

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function push(string $kind, array $rows): void
    {
        $app = ErrorPayload::appSlug();
        $key = self::key($app, $kind);
        $seconds = (int) config('log-central.buffer_seconds');
        $encoded = array_filter(array_map('json_encode', $rows));

        if (self::connection()->eval(self::PUSH, 2, $key, $key.':drain', self::MAX_ENTRIES, $seconds, ...$encoded) === 1) {
            dispatch(new DrainBuffer($kind, $app))->onQueue(config('log-central.queue'))->delay($seconds);
        }
    }

    public static function take(string $kind, string $app, int $count): array
    {
        $rows = self::connection()->eval(self::TAKE, 1, self::key($app, $kind), $count);

        return array_map(fn ($row) => json_decode($row, true), $rows);
    }

    public static function disarm(string $kind, string $app): void
    {
        self::connection()->del(self::key($app, $kind).':drain');
    }

    private static function key(string $app, string $kind): string
    {
        return "log-central:{$app}:{$kind}";
    }

    private static function connection(): Connection
    {
        return app('redis')->connection(config('log-central.buffer'));
    }
}
