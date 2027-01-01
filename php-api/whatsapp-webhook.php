<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/convex_sync.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    jsonResponse(['status' => 'error', 'errorMessage' => 'POST required'], 405);
}

$cfg = loadAppConfig();
$expectedSecret = (string)($cfg['sync_secret'] ?? getenv('SYNC_SECRET') ?: '');
$providedSecret = (string)($_SERVER['HTTP_X_SYNC_SECRET'] ?? '');

if ($expectedSecret === '' || $providedSecret === '' || !hash_equals($expectedSecret, $providedSecret)) {
    jsonResponse(['status' => 'error', 'errorMessage' => 'Unauthorized'], 401);
}

$raw = file_get_contents('php://input');
$body = json_decode($raw ?: '{}', true);
if (!is_array($body)) {
    jsonResponse(['status' => 'error', 'errorMessage' => 'Invalid JSON payload'], 400);
}

try {
    $result = handleConvexWebhookEvent(getDb(), $body);
    jsonResponse(['status' => 'success', 'value' => $result]);
} catch (Throwable $e) {
    jsonResponse([
        'status' => 'error',
        'errorMessage' => $e->getMessage(),
    ], 500);
}
