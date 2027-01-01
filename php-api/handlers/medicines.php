<?php

$castMed = static fn(?array $r): ?array => decodeDoc($r, [], [], ['quantity', 'rate', 'cost_price', 'selling_price', 'low_stock_threshold', 'strips', 'quantity_per_strip']);

return [
    'create' => static fn(PDO $pdo, array $args): string => dbInsert($pdo, 'medicines', $args),
    'list' => static fn(PDO $pdo) => array_map($castMed, $pdo->query("SELECT * FROM `medicines` ORDER BY `_creationTime` DESC")->fetchAll()),
    'getById' => static fn(PDO $pdo, array $args): ?array => $castMed(dbGet($pdo, 'medicines', (string)($args['id'] ?? ''))),
    'update' => static function (PDO $pdo, array $args) use ($castMed): ?array {
        $id = (string)($args['id'] ?? '');
        unset($args['id']);
        dbPatch($pdo, 'medicines', $id, $args);
        return $castMed(dbGet($pdo, 'medicines', $id));
    },
    'remove' => static function (PDO $pdo, array $args): void {
        $pdo->prepare("DELETE FROM `medicines` WHERE `_id` = ?")->execute([(string)($args['id'] ?? '')]);
    },
    'listSalesByDate' => static function (PDO $pdo, array $args): array {
        $stmt = $pdo->prepare("SELECT * FROM `medicine_sales` WHERE `sale_date` >= ? AND `sale_date` <= ? ORDER BY `_creationTime` DESC");
        $stmt->execute([(string)$args['start_date'], (string)$args['end_date']]);
        return array_map(static fn($r) => decodeDoc($r, [], [], ['quantity', 'unit_price', 'unit_cost', 'total_amount']), $stmt->fetchAll());
    },
    'recordSale' => static function (PDO $pdo, array $args): string {
        $saleId = dbInsert($pdo, 'medicine_sales', $args);
        if (!empty($args['medicine_id'])) {
            $med = dbGet($pdo, 'medicines', (string)$args['medicine_id']);
            if ($med && $med['quantity'] !== null) {
                $newQty = max(0.0, (float)$med['quantity'] - (float)$args['quantity']);
                dbPatch($pdo, 'medicines', $med['_id'], ['quantity' => $newQty]);
            }
        }
        return $saleId;
    },
];
