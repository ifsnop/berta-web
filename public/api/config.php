<?php
// GET api/config.php → the settings the interface needs:
//   {default_steps: {min, max, step}, default_grouping, max_level, poll_ms, old_job_days, upload_max_bytes}
// upload_max_bytes is the smallest of upload_max_mb and PHP's upload_max_filesize and post_max_size, so the page
// can refuse a file that would be rejected anyway before sending it.

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use BertaWeb\App;
use BertaWeb\Queue;

/** A php.ini size ('8M', '1G', '512K', '0') in bytes; 0 or less means no limit. */
function iniBytes(string $key): int
{
    $value = trim((string) ini_get($key));
    if (1 !== preg_match('/^(\d+)\s*([KMG]?)$/i', $value, $m)) {
        return 0;
    }
    $shift = ['' => 0, 'K' => 10, 'M' => 20, 'G' => 30][strtoupper($m[2])];
    return (int) $m[1] << $shift;
}

handle([
    'GET' => function (App $app): array {
        $limits = [$app->config->int('upload_max_mb') * 1024 * 1024];
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            if (iniBytes($key) > 0) {
                $limits[] = iniBytes($key);
            }
        }
        return [
            'default_steps' => Queue::parseSteps($app->config->string('default_steps')),
            'default_grouping' => $app->config->string('default_grouping'),
            'max_level' => Queue::MAX_LEVEL,
            'poll_ms' => $app->config->int('poll_ms'),
            'old_job_days' => $app->config->int('old_job_days'),
            'upload_max_bytes' => min($limits),
        ];
    },
]);
