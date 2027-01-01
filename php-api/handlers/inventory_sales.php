<?php

return [
    'record' => static fn(PDO $pdo, array $args): string => dbInsert($pdo, 'inventory_sales', [
        'inventory_id' => $args['inventory_id'] ?? null,
        'inventory_name' => (string)$args['inventory_name'],
        'quantity' => (float)$args['quantity'],
        'rate' => (float)$args['rate'],
        'total_amount' => (float)$args['total_amount'],
        'notes' => $args['notes'] ?? null,
        'sale_date' => (string)$args['sale_date'],
    ]),

    'listByDate' => static function (PDO $pdo, array $args): array {
        $d = (string)($args['sale_date'] ?? '');
        $s1 = $pdo->prepare("SELECT * FROM `inventory_sales` WHERE `sale_date` = ? ORDER BY `_creationTime` DESC");
        $s1->execute([$d]);
        $direct = array_map(static fn($r) => decodeDoc($r, [], [], ['quantity', 'rate', 'total_amount']), $s1->fetchAll());

        $s2 = $pdo->prepare("SELECT * FROM `material_transactions` WHERE `transaction_date` = ? AND `transaction_type` = 'USAGE'");
        $s2->execute([$d]);
        $usages = array_map(static fn($u) => [
            '_id' => $u['_id'],
            'inventory_id' => $u['material_id'] ?? null,
            'inventory_name' => $u['material_name'],
            'quantity' => (float)$u['quantity'],
            'rate' => (float)$u['rate'],
            'total_amount' => (float)$u['total_cost'],
            'notes' => $u['notes'] ?? null,
            'sale_date' => $u['transaction_date'],
            'unit' => $u['unit'] ?: 'pcs',
            'subdivision' => $u['subdivision'],
            'source' => 'material_usage',
        ], $s2->fetchAll());

        return array_merge($direct, $usages);
    },

    'listAll' => static function (PDO $pdo): array {
        $direct = array_map(static fn($r) => decodeDoc($r, [], [], ['quantity', 'rate', 'total_amount']),
            $pdo->query("SELECT * FROM `inventory_sales` ORDER BY `_creationTime` DESC LIMIT 100")->fetchAll());
        $usages = array_map(static fn($u) => [
            '_id' => $u['_id'],
            'inventory_id' => $u['material_id'] ?? null,
            'inventory_name' => $u['material_name'],
            'quantity' => (float)$u['quantity'],
            'rate' => (float)$u['rate'],
            'total_amount' => (float)$u['total_cost'],
            'notes' => $u['notes'] ?? null,
            'sale_date' => $u['transaction_date'],
            'unit' => $u['unit'] ?: 'pcs',
            'subdivision' => $u['subdivision'],
            'source' => 'material_usage',
        ], $pdo->query("SELECT * FROM `material_transactions` WHERE `transaction_type` = 'USAGE' ORDER BY `_creationTime` DESC LIMIT 100")->fetchAll());
        $all = array_merge($direct, $usages);
        usort($all, static fn($a, $b) => strcmp($b['sale_date'], $a['sale_date']));
        return $all;
    },

    'listByDateRange' => static function (PDO $pdo, array $args): array {
        $s = (string)$args['start_date'];
        $e = (string)$args['end_date'];
        $s1 = $pdo->prepare("SELECT * FROM `inventory_sales` WHERE `sale_date` >= ? AND `sale_date` <= ? ORDER BY `sale_date` DESC");
        $s1->execute([$s, $e]);
        $direct = array_map(static fn($r) => decodeDoc($r, [], [], ['quantity', 'rate', 'total_amount']), $s1->fetchAll());

        $s2 = $pdo->prepare("SELECT * FROM `material_transactions` WHERE `transaction_type` = 'USAGE' AND `transaction_date` >= ? AND `transaction_date` <= ? ORDER BY `transaction_date` DESC");
        $s2->execute([$s, $e]);
        $usages = array_map(static fn($u) => [
            '_id' => $u['_id'],
            'inventory_id' => $u['material_id'] ?? null,
            'inventory_name' => $u['material_name'],
            'quantity' => (float)$u['quantity'],
            'rate' => (float)$u['rate'],
            'total_amount' => (float)$u['total_cost'],
            'notes' => $u['notes'] ?? null,
            'sale_date' => $u['transaction_date'],
            'unit' => $u['unit'] ?: 'pcs',
            'subdivision' => $u['subdivision'],
            'source' => 'material_usage',
        ], $s2->fetchAll());
        $all = array_merge($direct, $usages);
        usort($all, static fn($a, $b) => strcmp($b['sale_date'], $a['sale_date']));
        return $all;
    },
];
