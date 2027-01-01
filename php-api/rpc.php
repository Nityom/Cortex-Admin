<?php
require_once __DIR__ . '/bootstrap.php';
applyCorsHeaders();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    jsonResponse(['status' => 'error', 'errorMessage' => 'POST required'], 405);
}

$raw = file_get_contents('php://input');
$body = json_decode($raw ?: '{}', true);
if (!is_array($body) || empty($body['path'])) {
    jsonResponse(['status' => 'error', 'errorMessage' => 'Missing RPC path'], 400);
}

$path = (string)$body['path'];
$args = is_array($body['args'] ?? null) ? $body['args'] : [];

$parts = explode(':', $path, 2);
if (count($parts) !== 2) {
    jsonResponse(['status' => 'error', 'errorMessage' => 'Invalid RPC path: ' . $path], 400);
}

[$module, $fn] = $parts;
$module = preg_replace('/[^a-zA-Z0-9_]/', '', $module);
$fn = preg_replace('/[^a-zA-Z0-9_]/', '', $fn);

$handlerFile = __DIR__ . '/handlers/' . $module . '.php';
if (!file_exists($handlerFile)) {
    jsonResponse(['status' => 'error', 'errorMessage' => "Unknown module: {$module}"], 404);
}

try {
    $pdo = getDb();
    $handlers = require $handlerFile;
    if (!is_array($handlers) || !isset($handlers[$fn]) || !is_callable($handlers[$fn])) {
        jsonResponse(['status' => 'error', 'errorMessage' => "Unknown function: {$module}:{$fn}"], 404);
    }
    $result = $handlers[$fn]($pdo, $args);
    jsonResponse(['status' => 'success', 'value' => $result]);
} catch (Throwable $e) {
    jsonResponse([
        'status' => 'error',
        'errorMessage' => $e->getMessage(),
    ], 400);
}
