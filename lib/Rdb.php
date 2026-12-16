<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * Reads and changes single values of a SASSC radar definition (.rdb): lines like `secondaryMaximumRange: "250"`.
 * Only the line asked for changes; the rest of the file stays byte for byte the same.
 */
final class Rdb
{
    public const SECONDARY_RANGE = 'secondaryMaximumRange';
    public const PRIMARY_RANGE = 'primaryMaximumRange';
    public const SCREENING = 'screening';
    public const USAGE = 'usage';

    public static function get(string $content, string $key): ?string
    {
        return 1 === preg_match(self::pattern($key), $content, $m) ? $m[2] : null;
    }

    public static function set(string $content, string $key, string $value): string
    {
        if (str_contains($value, '"') || str_contains($value, "\n")) {
            throw new InvalidRequest("Invalid value for $key");
        }
        $count = preg_match_all(self::pattern($key), $content);
        if (1 !== $count) {
            throw new \RuntimeException("The .rdb has $count '$key' lines, expected one");
        }
        return (string) preg_replace_callback(self::pattern($key), static fn (array $m): string => $m[1] . '"' . $value . '"',
            $content, 1);
    }

    /** A range in NM as the .rdb writes it: "250", or "62.5". */
    public static function formatRange(float $nm): string
    {
        return floor($nm) === $nm ? (string) (int) $nm : rtrim(rtrim(sprintf('%.3f', $nm), '0'), '.');
    }

    private static function pattern(string $key): string
    {
        return '/^(\s*' . preg_quote($key, '/') . '\s*:\s*)"([^"\n]*)"/m';
    }
}
