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
    public const SECONDARY_CONE = 'secondaryConeOfSilence';
    public const PRIMARY_CONE = 'primaryConeOfSilence';
    public const TYPE = 'radarType';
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

    /** As set(), but a line the .rdb does not have is added at the end. */
    public static function put(string $content, string $key, string $value): string
    {
        if (null !== self::get($content, $key)) {
            return self::set($content, $key, $value);
        }
        $content .= '' === $content || str_ends_with($content, "\n") ? '' : "\n";
        return self::set($content . "$key: \"\"\n", $key, $value);
    }

    /** A range in NM, or an angle in degrees, as the .rdb writes it: "250", or "62.5". */
    public static function formatRange(float $nm): string
    {
        return floor($nm) === $nm ? (string) (int) $nm : rtrim(rtrim(sprintf('%.3f', $nm), '0'), '.');
    }

    private static function pattern(string $key): string
    {
        return '/^(\s*' . preg_quote($key, '/') . '\s*:\s*)"([^"\n]*)"/m';
    }
}
