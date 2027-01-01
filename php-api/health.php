<?php
require_once __DIR__ . '/bootstrap.php';
applyCorsHeaders();

try {
    $pdo = getDb();
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    $patients = (int)$pdo->query("SELECT COUNT(*) FROM `patients`")->fetchColumn();
    $opd = (int)$pdo->query("SELECT COUNT(*) FROM `opd_queue`")->fetchColumn();
    $rx = (int)$pdo->query("SELECT COUNT(*) FROM `prescriptions`")->fetchColumn();
    jsonResponse([
        'ok' => true,
        'backend' => 'hostinger-mysql-php8',
        'tables' => count($tables),
        'counts' => [
            'patients' => $patients,
            'opd_queue' => $opd,
            'prescriptions' => $rx,
        ],
    ]);
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
