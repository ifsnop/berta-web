<?php
// Small assertion helpers for the tests (no framework). Each test file ends with finish().

declare(strict_types=1);

require dirname(__DIR__) . '/lib/autoload.php';

use BertaWeb\App;
use BertaWeb\Config;
use BertaWeb\Files;

$GLOBALS['checks'] = 0;
$GLOBALS['failures'] = 0;

function check(bool $condition, string $what): void
{
    $GLOBALS['checks']++;
    if (!$condition) {
        $GLOBALS['failures']++;
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        $where = basename($trace[0]['file'] ?? '?') . ':' . ($trace[0]['line'] ?? '?');
        if (str_ends_with($where, 'helpers.php:' . ($trace[0]['line'] ?? '')) && isset($trace[1])) {
            $where = basename($trace[1]['file'] ?? '?') . ':' . ($trace[1]['line'] ?? '?');
        }
        echo "   ✗ $what ($where)\n";
    }
}

function eq(mixed $expected, mixed $actual, string $what): void
{
    $ok = $expected === $actual;
    check($ok, $ok ? $what : $what . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual));
}

/** Checks that $fn throws $class, optionally with a message containing $contains. */
function throws(callable $fn, string $class, string $what, ?string $contains = null): void
{
    try {
        $fn();
        check(false, "$what: nothing was thrown");
    } catch (\Throwable $e) {
        $ok = $e instanceof $class && (null === $contains || str_contains($e->getMessage(), $contains));
        check($ok, $ok ? $what : "$what: got " . get_class($e) . ': ' . $e->getMessage());
    }
}

/**
 * A fresh, temporary berta-web environment: its own config file (SASSC = BERTA's sample data, which is in git)
 * and data directory. BERTA_WEB_CONFIG points to it, so the worker and scripts started by a test use it too.
 *
 * @param array<string, mixed> $config
 */
function testApp(array $config = []): App
{
    $dir = sys_get_temp_dir() . '/berta-web-test-' . bin2hex(random_bytes(4));
    mkdir($dir);
    $values = array_merge(['sassc' => 'berta/spain.tsk', 'data' => "$dir/data"], $config);
    file_put_contents("$dir/config.php", '<?php return ' . var_export($values, true) . ";\n");
    putenv("BERTA_WEB_CONFIG=$dir/config.php");
    register_shutdown_function(static function () use ($dir): void {
        Files::deleteTree($dir);
    });
    return new App(Config::load("$dir/config.php"));
}

/** Starts a PHP script of this project in the background. @return resource */
function startPhp(string $script, array $args = [], string $stderr = '/dev/null')
{
    $command = array_merge([PHP_BINARY, Config::root() . '/' . $script], $args);
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'],
        2 => ['file', $stderr, 'a']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException("Cannot start $script");
    }
    return $process;
}

/** Waits until $condition() is true or $seconds pass. */
function waitFor(callable $condition, float $seconds): bool
{
    $until = microtime(true) + $seconds;
    while (microtime(true) < $until) {
        if ($condition()) {
            return true;
        }
        usleep(100000);
    }
    return (bool) $condition();
}

/** PIDs of BERTA processes whose command line contains $marker. @return list<int> */
function bertaPids(string $marker): array
{
    $pids = [];
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
        $cmdline = str_replace("\0", ' ', (string) @file_get_contents($file));
        if (str_contains($cmdline, 'main.php') && str_contains($cmdline, $marker)) {
            $pids[] = (int) basename(dirname($file));
        }
    }
    return $pids;
}

function finish(): void
{
    printf("   %d checks, %d failed\n", $GLOBALS['checks'], $GLOBALS['failures']);
    exit($GLOBALS['failures'] > 0 ? 1 : 0);
}
