<?php
// GET api/download.php?id=<job>          → ZIP of the job's output/ (KMZ stored, not recompressed)
// GET api/download.php?id=<job>&f=<path> → one file of output/

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use BertaWeb\App;
use BertaWeb\InvalidRequest;
use BertaWeb\Names;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
try {
    if ('GET' !== $method) {
        throw new InvalidRequest("Method $method not allowed", 405);
    }
    $app = App::fromConfig();
    $id = Names::validateJobId(param('id'));
    $output = realpath($app->paths->job($id) . '/output');
    if (false === $output || null === $app->queue->status($id)) {
        throw new InvalidRequest("Job $id has no output", 404);
    }

    if (isset($_GET['f'])) {
        $file = realpath($output . '/' . (string) $_GET['f']);
        if (false === $file || !is_file($file) || !str_starts_with($file, $output . '/')) {
            throw new InvalidRequest('File not found', 404);
        }
        sendFile($file, basename($file), str_ends_with($file, '.kmz') ? 'application/vnd.google-earth.kmz' : 'text/plain');
    }

    $zipPath = $app->paths->tmp() . "/berta-$id-" . bin2hex(random_bytes(4)) . '.zip';
    $zip = new ZipArchive();
    if (true !== $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL)) {
        throw new RuntimeException('Cannot create the ZIP');
    }
    $count = 0;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($output, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        if ($file->isFile()) {
            $name = substr($file->getPathname(), strlen($output) + 1);
            $zip->addFile($file->getPathname(), $name);
            $zip->setCompressionName($name, ZipArchive::CM_STORE);
            $count++;
        }
    }
    if (0 === $count) {
        $zip->close();
        @unlink($zipPath);
        throw new InvalidRequest("Job $id produced no files", 404);
    }
    $zip->close();
    register_shutdown_function(static fn () => @unlink($zipPath));
    sendFile($zipPath, "berta-$id.zip", 'application/zip');
} catch (InvalidRequest $e) {
    respond(['error' => $e->getMessage()], $e->httpStatus);
} catch (Throwable $e) {
    error_log('berta-web: ' . $e);
    respond(['error' => 'Internal error: ' . $e->getMessage()], 500);
}

function sendFile(string $path, string $name, string $type): never
{
    header('Content-Type: ' . $type);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $name) . '"');
    header('Cache-Control: no-store');
    readfile($path);
    exit;
}
