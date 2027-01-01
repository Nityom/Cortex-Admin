<?php
/**
 * Repeatable, idempotent Convex Snapshot -> Hostinger MariaDB/MySQL Importer.
 *
 * Usage:
 *   DB_HOST=srv1947.hstgr.io php scripts/migrate-convex-to-mysql.php /path/to/convex-prod-data
 */

if ($argc < 2) {
    fwrite(STDERR, "Usage: php migrate-convex-to-mysql.php <unpacked-export-dir>\n");
    exit(1);
}

$exportDir = rtrim($argv[1], '/');
if (!is_dir($exportDir)) {
    fwrite(STDERR, "Export directory not found: {$exportDir}\n");
    exit(1);
}

$configFile = __DIR__ . '/../php-api/config.php';
$config = file_exists($configFile) ? require $configFile : [];

$host = getenv('DB_HOST') ?: ($config['db_host'] ?? 'srv1947.hstgr.io');
$port = getenv('DB_PORT') ?: ($config['db_port'] ?? 3306);
$dbName = getenv('DB_NAME') ?: ($config['db_name'] ?? 'u132569557_cortex_hms');
$dbUser = getenv('DB_USER') ?: ($config['db_user'] ?? 'u132569557_cortex_admin');
$dbPass = getenv('DB_PASS') ?: ($config['db_pass'] ?? '');

$dsn = "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4";
$pdo = new PDO($dsn, $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$jsonColumns = [
    'prescriptions' => ['treatment_plan', 'selected_teeth', 'medicines', 'treatment_done', 'vitals'],
    'bills' => ['items'],
    'payment_transaction_audit' => ['before_data', 'after_data'],
    'stockist_bills' => ['items'],
    'treatment_inventory_links' => ['items'],
    'opd_queue' => ['vitals'],
    'ipd_admissions' => ['dischargeSummary', 'vitals', 'doctorNotes', 'medications', 'investigations', 'procedures', 'nursingNotes', 'customCharges', 'advances', 'finalSettlement'],
    'ipd_bed_config' => ['wards'],
    'clinical_templates' => ['medicines', 'complaints', 'tests_requested', 'data'],
];

$boolColumns = [
    'users' => ['is_active'],
    'auth_otp_sessions' => ['used'],
    'password_reset_tokens' => ['used'],
    'auth_sessions' => ['revoked'],
    'patients' => ['visit_dates_initialized'],
    'inventory' => ['is_consumable', 'enabled'],
    'appointments' => ['is_offline', 'walk_in'],
    'stockist_bills' => ['has_physical_copy'],
    'stockist_payments' => ['noted_on_physical_copy'],
    'treatment_inventory_links' => ['enabled'],
    'clinical_templates' => ['is_preset'],
];

$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
$totalImported = 0;

foreach ($tables as $table) {
    $jsonlPath = "{$exportDir}/{$table}/documents.jsonl";
    if (!file_exists($jsonlPath)) {
        continue;
    }

    $lines = file($jsonlPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!$lines || count($lines) === 0) {
        echo sprintf("%-30s 0 rows\n", $table);
        continue;
    }

    $colsInfo = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll();
    $validCols = array_column($colsInfo, 'Field');

    $colSql = implode(', ', array_map(fn($c) => "`{$c}`", $validCols));
    $updateSql = implode(', ', array_map(
        fn($c) => "`{$c}` = VALUES(`{$c}`)",
        array_filter($validCols, fn($c) => $c !== '_id')
    ));

    $batchSize = 100;
    $batches = array_chunk($lines, $batchSize);
    $tableCount = 0;

    $pdo->beginTransaction();
    try {
        foreach ($batches as $batch) {
            $placeholders = [];
            $params = [];
            $rowPlaceholders = '(' . implode(', ', array_fill(0, count($validCols), '?')) . ')';

            foreach ($batch as $line) {
                $doc = json_decode($line, true);
                if (!is_array($doc) || empty($doc['_id'])) {
                    continue;
                }

                // Map reserved/renamed fields
                if ($table === 'payment_transaction_audit') {
                    if (array_key_exists('before', $doc)) $doc['before_data'] = $doc['before'];
                    if (array_key_exists('after', $doc)) $doc['after_data'] = $doc['after'];
                }

                // Strip bloated search_terms from patients if patient_search holds it
                if ($table === 'patients' && isset($doc['search_terms']) && strlen((string)$doc['search_terms']) > 60000) {
                    $doc['search_terms'] = null;
                }

                $placeholders[] = $rowPlaceholders;
                foreach ($validCols as $col) {
                    if ($col === '_creationTime') {
                        $val = isset($doc['_creationTime']) ? (int)round((float)$doc['_creationTime']) : (int)round(microtime(true) * 1000);
                        $params[] = $val;
                        continue;
                    }

                    $val = $doc[$col] ?? null;

                    if (in_array($col, $jsonColumns[$table] ?? [], true)) {
                        if ($val === null) {
                            $params[] = null;
                        } elseif (is_string($val)) {
                            $params[] = $val;
                        } else {
                            $params[] = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        }
                        continue;
                    }

                    if (in_array($col, $boolColumns[$table] ?? [], true)) {
                        $params[] = $val === null ? null : ($val ? 1 : 0);
                        continue;
                    }

                    if ($col === 'age' && is_numeric($val)) {
                        $num = (float)$val;
                        $params[] = ($num == (int)$num) ? (string)(int)$num : (string)$num;
                        continue;
                    }

                    if (is_array($val) || is_object($val)) {
                        $params[] = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    } elseif (is_bool($val)) {
                        $params[] = $val ? 1 : 0;
                    } else {
                        $params[] = $val;
                    }
                }
                $tableCount++;
            }

            if (!empty($placeholders)) {
                $sql = "INSERT INTO `{$table}` ({$colSql}) VALUES " . implode(', ', $placeholders)
                     . " ON DUPLICATE KEY UPDATE {$updateSql}";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fwrite(STDERR, "Failed importing {$table}: " . $e->getMessage() . "\n");
        exit(1);
    }

    $totalImported += $tableCount;
    echo sprintf("%-30s %d rows synced\n", $table, $tableCount);
}

echo "TOTAL SYNCED: {$totalImported} rows\n";
