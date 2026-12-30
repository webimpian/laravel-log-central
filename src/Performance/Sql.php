<?php

namespace Webimpian\LogCentral\Performance;

class Sql
{
    public const MAX_BYTES = 2000;

    public static function withoutValues(string $sql, string $driver): string
    {
        // Double quotes hold values on MySQL and column names everywhere else.
        $strings = in_array($driver, ['mysql', 'mariadb'], true)
            ? '/\'(?:[^\'\\\\]|\\\\.|\'\')*+(?:\'|$)|"(?:[^"\\\\]|\\\\.|"")*+(?:"|$)/s'
            : '/\'(?:[^\'\\\\]|\\\\.|\'\')*+(?:\'|$)/s';

        return trim((string) preg_replace(
            [$strings, '/\b(?:0x[0-9a-f]+|\d+(?:\.\d+)?)\b/i', '/\(\s*\?(?:\s*,\s*\?)+\s*\)/', '/(\(\?\))(?:\s*,\s*\(\?\))+/', '/\s+/'],
            ['?', '?', '(?)', '$1', ' '],
            $sql
        ));
    }
}
