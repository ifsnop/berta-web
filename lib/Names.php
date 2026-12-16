<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * Names of projects, sensors and jobs. A valid name is also a safe file or directory name.
 */
final class Names
{
    public const PATTERN = '/^[a-z0-9][a-z0-9_.-]{0,63}$/D'; // D: '$' must not accept a trailing newline
    public const JOB_ID_PATTERN = '/^\d{8}-\d{6}-\d{6}-[0-9a-f]{4}$/D';

    public static function isValid(string $name): bool
    {
        return 1 === preg_match(self::PATTERN, $name);
    }

    /** Returns the name, or throws if it is not valid. A name may end in -psr. */
    public static function validate(string $name, string $what = 'name'): string
    {
        if (!self::isValid($name)) {
            throw new InvalidRequest(
                "Invalid $what: '$name' (lower-case letters, digits, '_', '.', '-'; up to 64; starting with a letter or digit)"
            );
        }
        return $name;
    }

    public static function validateJobId(string $id): string
    {
        if (1 !== preg_match(self::JOB_ID_PATTERN, $id)) {
            throw new InvalidRequest("Invalid job id: '$id'");
        }
        return $id;
    }

    /**
     * The sensor name BERTA derives from a screening's Site field (BERTA-INTERFACE §3): lower case,
     * spaces to '_', anything outside [a-z0-9_.-] to '_'.
     */
    public static function fromSite(string $site): string
    {
        $name = strtolower(trim($site));
        $name = str_replace(' ', '_', $name);
        return (string) preg_replace('/[^a-z0-9_.-]/', '_', $name);
    }
}
