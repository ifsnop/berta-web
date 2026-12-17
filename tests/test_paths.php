<?php
// Directories under data/: created on first use, and a clear error when the permissions are wrong (the usual
// mistake is installing as root, so PHP-FPM cannot write to data/).

declare(strict_types=1);

require __DIR__ . '/helpers.php';

$app = testApp();
$data = $app->paths->data();

eq("$data/projects", $app->paths->projects(), 'projects/ created on first use');
check($app->paths->queue() === "$data/jobs/queue" && is_dir("$data/jobs/queue"), 'nested directories created');

if (0 === posix_geteuid()) {
    echo "   (running as root: the permission checks cannot fail, skipped)\n";
    finish();
}

$user = posix_getpwuid(posix_geteuid())['name'];

// data/ not writable: tmp/ cannot be created.
chmod($data, 0555);
try {
    $app->paths->tmp();
    check(false, 'missing directory in a read-only data/: nothing was thrown');
} catch (RuntimeException $e) {
    $message = $e->getMessage();
    check(str_starts_with($message, "Cannot create directory $data/tmp: "), 'missing directory: says what it could not create');
    check(str_contains($message, "runs as user $user"), 'missing directory: names the user berta-web runs as');
    check(str_contains($message, "$data belongs to $user:") && str_contains($message, '(mode 555)'), 'missing directory: owner and mode of the existing parent');
    check(str_contains($message, 'docs/INSTALL.md'), 'missing directory: points to the installation guide');
}
chmod($data, 0775);

// A directory that exists but cannot be written to (made by hand by another user).
chmod("$data/projects", 0555);
throws(fn () => $app->paths->projects(), RuntimeException::class, 'existing read-only directory rejected',
    "Cannot write to directory $data/projects: berta-web runs as user $user, and $data/projects belongs to");
chmod("$data/projects", 0775);

finish();
