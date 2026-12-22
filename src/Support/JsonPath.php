<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Support;

use GouveaTech\Testing\Exception\InvalidTestConfigurationException;

/**
 * Dot-notation paths into decoded JSON: `data.items.0.name`. A literal dot inside a key is written `\.` and a
 * literal backslash `\\`. The empty path is the whole document. Paths are data, never evaluated as code.
 */
final class JsonPath
{
    /** @return list<string> */
    public static function segments(string $path): array
    {
        if ($path === '') {
            return [];
        }

        $segments = [];
        $current = '';
        $length = strlen($path);
        for ($i = 0; $i < $length; $i++) {
            $char = $path[$i];
            if ($char === '\\') {
                $next = $path[$i + 1] ?? '';
                if ($next !== '.' && $next !== '\\') {
                    throw new InvalidTestConfigurationException('A JSON path escape must be \\. or \\\\.');
                }
                $current .= $next;
                $i++;
                continue;
            }
            if ($char === '.') {
                if ($current === '') {
                    throw new InvalidTestConfigurationException('A JSON path cannot contain an empty segment.');
                }
                $segments[] = $current;
                $current = '';
                continue;
            }
            $current .= $char;
        }
        if ($current === '') {
            throw new InvalidTestConfigurationException('A JSON path cannot end with a dot.');
        }
        $segments[] = $current;

        return $segments;
    }

    /** @return array{bool, mixed} whether the path exists, and its value (null when it does not) */
    public static function find(mixed $document, string $path): array
    {
        $value = $document;
        foreach (self::segments($path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                // JSON objects decode with string keys and lists with int keys; PHP normalizes "0" to 0.
                return [false, null];
            }
            $value = $value[$segment];
        }

        return [true, $value];
    }
}
