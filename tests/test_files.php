<?php

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\Files;
use BertaWeb\Names;

$dir = sys_get_temp_dir() . '/berta-web-files-' . bin2hex(random_bytes(4));
mkdir($dir);
register_shutdown_function(static fn () => Files::deleteTree($dir));

// Atomic write leaves no temporary file behind and replaces the old content.
Files::writeAtomic("$dir/a.txt", 'one');
Files::writeAtomic("$dir/a.txt", 'two');
eq('two', file_get_contents("$dir/a.txt"), 'writeAtomic replaces the content');
eq(['a.txt'], array_values(array_diff(scandir($dir), ['.', '..'])), 'no temporary files left');

Files::writeJson("$dir/x.json", ['ruta' => 'a/b', 'ñ' => 1]);
eq(['ruta' => 'a/b', 'ñ' => 1], Files::readJson("$dir/x.json"), 'JSON round trip');
eq(null, Files::readJson("$dir/missing.json"), 'missing JSON is null');
file_put_contents("$dir/bad.json", '{');
throws(fn () => Files::readJson("$dir/bad.json"), RuntimeException::class, 'invalid JSON throws');

// deleteTree removes links without following them: a job's snapshot links to read-only SASSC files.
mkdir("$dir/keep");
file_put_contents("$dir/keep/precious.rdb", 'x');
mkdir("$dir/tree/sub", 0777, true);
file_put_contents("$dir/tree/sub/f", 'y');
symlink("$dir/keep/precious.rdb", "$dir/tree/sub/link.rdb");
symlink("$dir/keep", "$dir/tree/dirlink");
Files::deleteTree("$dir/tree");
check(!file_exists("$dir/tree"), 'tree deleted');
check(is_file("$dir/keep/precious.rdb"), 'link targets untouched');
Files::deleteTree("$dir/does-not-exist");
check(true, 'deleting a missing tree is fine');

// Job ids are valid and sort in creation order, also within one second.
$ids = [];
for ($i = 0; $i < 200; $i++) {
    $ids[] = Files::jobId();
}
$sorted = $ids;
sort($sorted);
eq($ids, $sorted, 'job ids sort in creation order');
check(count(array_filter($ids, fn ($id) => 1 === preg_match(Names::JOB_ID_PATTERN, $id))) === 200, 'job ids match the pattern');

mkdir("$dir/out/MULTI/s", 0777, true);
file_put_contents("$dir/out/MULTI/s/100.kmz", '12345');
file_put_contents("$dir/out/MULTI/s/sensores.txt", 'x');
eq([['path' => 'MULTI/s/100.kmz', 'size' => 5]], Files::listFiles("$dir/out", 'kmz'), 'listFiles finds the KMZ');

// The PHP that runs BERTA: never php-fpm.
eq(PHP_BINARY, BertaWeb\Config::defaultPhp('cli'), 'CLI: this PHP runs BERTA');
eq(PHP_BINDIR . '/php', BertaWeb\Config::defaultPhp('fpm-fcgi'), 'PHP-FPM: the CLI next to it runs BERTA');
eq(PHP_BINARY, BertaWeb\Config::fromArray([])->string('php'), 'default php in the CLI');

finish();
