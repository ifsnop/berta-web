<?php
// Shared by every API endpoint: JSON answers, errors as {"error": "..."} with a 4xx/5xx code.

declare(strict_types=1);

require dirname(__DIR__, 2) . '/lib/autoload.php';

use BertaWeb\App;
use BertaWeb\BertaError;
use BertaWeb\InvalidRequest;

/** Sends a JSON answer and ends the request. */
function respond(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

/** The request body as JSON. @return array<string, mixed> */
function jsonBody(): array
{
    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) {
        throw new InvalidRequest('The request body must be a JSON object');
    }
    return $body;
}

/** Runs an endpoint: $handlers maps HTTP methods to callables that return the answer. */
function handle(array $handlers): never
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    try {
        if (!isset($handlers[$method])) {
            header('Allow: ' . implode(', ', array_keys($handlers)));
            throw new InvalidRequest("Method $method not allowed", 405);
        }
        $app = App::fromConfig();
        $result = $handlers[$method]($app);
        respond($result['body'] ?? $result, $result['status'] ?? 200);
    } catch (InvalidRequest $e) {
        respond(['error' => $e->getMessage()] + $e->details, $e->httpStatus);
    } catch (BertaError $e) {
        respond(['error' => 'BERTA: ' . $e->getMessage()], 502);
    } catch (Throwable $e) {
        error_log('berta-web: ' . $e);
        respond(['error' => 'Internal error: ' . $e->getMessage()], 500);
    }
}

/** A query parameter, required. */
function param(string $name): string
{
    $value = $_GET[$name] ?? null;
    if (!is_string($value) || '' === $value) {
        throw new InvalidRequest("Missing parameter: $name");
    }
    return $value;
}

/** An optional string field of a JSON body. */
function stringField(array $body, string $name): ?string
{
    if (!array_key_exists($name, $body) || null === $body[$name]) {
        return null;
    }
    if (!is_string($body[$name])) {
        throw new InvalidRequest("$name must be a string");
    }
    return $body[$name];
}
