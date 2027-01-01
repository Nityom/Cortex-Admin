<?php
require_once __DIR__ . '/bootstrap.php';
applyCorsHeaders();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    jsonResponse(['error' => 'Method not allowed'], 405);
}

$uploadDir = __DIR__ . '/uploads';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

$id = bin2hex(random_bytes(16));
$ext = 'bin';
if (!empty($_FILES['file']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
    $orig = $_FILES['file']['name'] ?? 'file';
    $parsedExt = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if ($parsedExt && preg_match('/^[a-z0-9]{1,8}$/', $parsedExt)) {
        $ext = $parsedExt;
    }
    $filename = $id . '.' . $ext;
    move_uploaded_file($_FILES['file']['tmp_name'], $uploadDir . '/' . $filename);
    jsonResponse(['storageId' => $filename]);
}

$raw = file_get_contents('php://input');
if ($raw === false || $raw === '') {
    jsonResponse(['error' => 'No file content'], 400);
}
$mime = $_SERVER['CONTENT_TYPE'] ?? '';
if (str_contains($mime, 'pdf')) $ext = 'pdf';
elseif (str_contains($mime, 'png')) $ext = 'png';
elseif (str_contains($mime, 'jpeg') || str_contains($mime, 'jpg')) $ext = 'jpg';
elseif (str_contains($mime, 'webp')) $ext = 'webp';

$filename = $id . '.' . $ext;
file_put_contents($uploadDir . '/' . $filename, $raw);
jsonResponse(['storageId' => $filename]);
