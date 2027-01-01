<?php

return [
    'list' => static function (PDO $pdo): array {
        $rows = $pdo->query("SELECT * FROM `inventory` WHERE `is_consumable` = 1 ORDER BY `_creationTime` DESC")->fetchAll();
        return array_map(static fn($r) => decodeDoc($r, [], ['is_consumable', 'enabled'], ['quantity', 'rate', 'min_stock_level', 'deduction_qty']), $rows);
    },
    'recordUsage' => static function (PDO $pdo, array $args): ?array {
        $id = (string)($args['id'] ?? '');
        $item = dbGet($pdo, 'inventory', $id);
        if (!$item) throw new RuntimeException('Consumable not found');
        if (empty($item['is_consumable'])) throw new RuntimeException('Item is not a consumable');
        $newQty = max(0.0, (float)$item['quantity'] - (float)$args['quantity']);
        dbPatch($pdo, 'inventory', $id, ['quantity' => $newQty]);
        return decodeDoc(dbGet($pdo, 'inventory', $id), [], ['is_consumable', 'enabled'], ['quantity', 'rate', 'min_stock_level', 'deduction_qty']);
    },
];
