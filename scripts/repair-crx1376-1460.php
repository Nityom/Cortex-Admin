<?php
/**
 * One-time data repair script for Hostinger MariaDB/MySQL:
 * - Moves Prathna Kambale (9834645332) from CRX1376 -> CRX1460
 * - Consolidates Deepa Fating (8390965239 / CRX1460) -> CRX1376
 * - Ensures reference_counter >= max existing CRX number
 *
 * Usage:
 *   php scripts/repair-crx1376-1460.php
 *   DB_HOST=srv1947.hstgr.io php scripts/repair-crx1376-1460.php
 */

require_once __DIR__ . '/../php-api/bootstrap.php';

$pdo = getDb();
$handlers = require __DIR__ . '/../php-api/handlers/patients.php';
$result = $handlers['repairCrx1376AndCrx1460']($pdo, []);

echo json_encode($result, JSON_PRETTY_PRINT) . PHP_EOL;
