<?php

namespace Webimpian\LogCentral\Performance;

use Throwable;
use Webimpian\LogCentral\Support\Buffer;
use Webimpian\LogCentral\Support\ErrorPayload;

// Requests read a local copy, so they never wait for Redis.
class Settings
{
    private const REFRESH_SECONDS = 60;

    private const PAUSE_SECONDS = 60;

    private const REMEMBER_SECONDS = 172800;

    private static ?array $current = null;

    public static function current(): array
    {
        return self::$current ??= self::read();
    }

    public static function on(): bool
    {
        $settings = self::current();

        return ($settings['enabled'] ?? false) === true && ($settings['paused_until'] ?? 0) < time();
    }

    public static function number(string $key, float $default): float
    {
        $value = self::current()[$key] ?? null;

        return is_numeric($value) ? (float) $value : $default;
    }

    public static function browser(string $key, $default = null)
    {
        return self::current()['browser'][$key] ?? $default;
    }

    public static function remember($response): void
    {
        $settings = is_array($response) ? ($response['settings']['performance'] ?? null) : null;

        if (! is_array($settings) || ! Buffer::enabled()) {
            return;
        }

        try {
            Buffer::quickConnection()->setex(self::key(), self::REMEMBER_SECONDS, (string) json_encode($settings));
        } catch (Throwable $e) {
            return;
        }
    }

    public static function refreshIfStale(): void
    {
        $file = self::file();
        clearstatcache(true, $file);
        $age = is_file($file) ? time() - (int) @filemtime($file) : PHP_INT_MAX;

        if ($age < self::REFRESH_SECONDS || ! is_writable(dirname($file)) || ! Buffer::enabled()) {
            return;
        }

        // Claimed first, so only one process refreshes.
        is_file($file) ? @touch($file) : self::write([]);

        try {
            $settings = json_decode((string) Buffer::quickConnection()->get(self::key()), true);
        } catch (Throwable $e) {
            self::pause();

            return;
        }

        self::write(is_array($settings) ? $settings : []);
    }

    public static function pause(): void
    {
        self::write(array_merge(self::current(), ['paused_until' => time() + self::PAUSE_SECONDS]));
    }

    public static function forget(): void
    {
        self::$current = null;
    }

    public static function file(): string
    {
        return storage_path('framework/cache/log-central-'.md5(ErrorPayload::appSlug()).'.json');
    }

    private static function read(): array
    {
        $settings = json_decode((string) @file_get_contents(self::file()), true);

        return is_array($settings) ? $settings : [];
    }

    private static function write(array $settings): void
    {
        self::$current = $settings;
        $temporary = self::file().'.'.bin2hex(random_bytes(4));

        if (@file_put_contents($temporary, json_encode($settings)) === false) {
            return;
        }

        @chmod($temporary, 0644);

        if (! @rename($temporary, self::file())) {
            @unlink($temporary);
        }
    }

    private static function key(): string
    {
        return 'log-central:'.ErrorPayload::appSlug().':settings';
    }
}
