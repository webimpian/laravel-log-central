<?php

namespace Webimpian\LogCentral\Support;

class Scrubber
{
    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function scrub(array $data): array
    {
        $sensitive = array_map('strtolower', config('log-central.scrub', []));

        $scrubbed = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitive(strtolower($key), $sensitive)) {
                $scrubbed[$key] = '[scrubbed]';

                continue;
            }

            if (is_string($value)) {
                $value = self::scrubJson($value);
            }

            $scrubbed[$key] = is_array($value) ? self::scrub($value) : $value;
        }

        return $scrubbed;
    }

    /**
     * Livewire posts its page state, typed passwords included, as a JSON string.
     */
    private static function scrubJson(string $value): string
    {
        if (! in_array(substr(ltrim($value), 0, 1), ['{', '['], true)) {
            return $value;
        }

        $decoded = json_decode($value, true);

        if (! is_array($decoded)) {
            return $value;
        }

        $scrubbed = self::scrub($decoded);

        if ($scrubbed === $decoded) {
            return $value;
        }

        return json_encode($scrubbed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[scrubbed]';
    }

    /**
     * @param  list<string>  $sensitive
     */
    private static function isSensitive(string $key, array $sensitive): bool
    {
        foreach ($sensitive as $needle) {
            if ($needle !== '' && str_contains($key, $needle)) {
                return true;
            }
        }

        return false;
    }
}
