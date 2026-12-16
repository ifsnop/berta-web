<?php
// berta-web configuration. Copy to config.php (not in git) and adjust.
// Relative paths are relative to the berta-web root; absolute paths are used as they are.
// Another file can be used by setting the BERTA_WEB_CONFIG environment variable (the tests do).

declare(strict_types=1);

return [
    'berta'            => 'berta/main.php',          // BERTA's entry point (git submodule)
    'sassc'            => '/home/dtorres/radar_db',  // read-only SASSC data: .rdb files at depth 1 or 2
    'data'             => 'data',                    // projects/, jobs/, cache/, tmp/
    'php'              => null,                      // PHP CLI that runs BERTA; null = this PHP (PHP_BINDIR/php under PHP-FPM)
    'default_steps'    => '0,400,10',                // flight levels: min,max,step
    'default_grouping' => 'level',                   // single-radar output: 'level' or 'sensor'
    'old_job_days'     => 30,                        // ended jobs older than this are offered for deletion (never automatic)
    'cache_max_gb'     => 5,                         // the cleanup trims BERTA's cache above this size
    'poll_ms'          => 2000,                      // progress polling interval in the browser
    'upload_max_mb'    => 50,                        // maximum size of an uploaded screening
];
